<?php

namespace Ushahidi\Addons\Reporting\Services;

use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Jobs\SendAlertJob;

/**
 * Turns detection results into alert episodes and deliveries.
 *
 * One event stays open per rule and district while the spike lasts, so a
 * lasting spike is announced once. After it ends, a new one is announced only
 * when `cooldown_days` have passed since the previous one started.
 */
class AlertRunner
{
    const MAX_ATTEMPTS = 3;
    const RETRY_AFTER = 600;                 // seconds
    const STALE_AFTER = 2 * SpikeDetector::DAY; // older alerts are no longer worth retrying

    private $detector;

    public function __construct(SpikeDetector $detector)
    {
        $this->detector = $detector;
    }

    /** @return array{new: int, closed: int, retried: int} */
    public function run(int $now): array
    {
        $done = ['new' => 0, 'closed' => 0, 'retried' => 0];
        $done['retried'] = $this->retry($now);

        $rules = DB::table('alert_rules')->where('active', 1)->get();

        // switched off or deleted rules leave nothing open
        $done['closed'] += DB::table('alert_events')->whereNull('ended_at')
            ->whereNotIn('rule_id', $rules->pluck('id')->all())->update(['ended_at' => $now]);

        foreach ($rules as $rule) {
            $results = $this->detector->evaluate($rule, $now);
            $open = [];
            foreach (DB::table('alert_events')->where('rule_id', $rule->id)->whereNull('ended_at')->get() as $event) {
                $key = $event->county . "\0" . $event->district;
                $found = $results[$key] ?? null;
                if ($found && $found['spike']) {
                    $open[$key] = true;
                    DB::table('alert_events')->where('id', $event->id)->update([
                        'last_seen_at' => $now,
                        'report_count' => max((int) $event->report_count, $found['count']),
                    ]);
                } else {
                    DB::table('alert_events')->where('id', $event->id)->update(['ended_at' => $now]);
                    $done['closed']++;
                }
            }

            foreach ($results as $key => $found) {
                if (!$found['spike'] || isset($open[$key]) || $this->coolingDown($rule, $found, $now)) {
                    continue;
                }
                $this->announce($rule, $found, $now);
                $done['new']++;
            }
        }

        return $done;
    }

    private function coolingDown($rule, array $found, int $now): bool
    {
        return DB::table('alert_events')
            ->where('rule_id', $rule->id)
            ->where('county', $found['county'])
            ->where('district', $found['district'])
            ->where('started_at', '>', $now - (int) $rule->cooldown_days * SpikeDetector::DAY)
            ->exists();
    }

    private function announce($rule, array $found, int $now): void
    {
        $eventId = DB::table('alert_events')->insertGetId([
            'rule_id' => $rule->id,
            'rule_name' => $rule->name,
            'county' => $found['county'],
            'district' => $found['district'],
            'category' => $rule->tag_id ? DB::table('tags')->where('id', $rule->tag_id)->value('tag') : null,
            'window_days' => $rule->window_days,
            'report_count' => $found['count'],
            'expected' => $found['expected'],
            'started_at' => $now,
            'last_seen_at' => $now,
        ]);

        $recipients = DB::table('alert_recipients')->where('active', 1);
        if (!$rule->all_recipients) {
            $recipients->whereIn('id', DB::table('alert_rule_recipients')->where('rule_id', $rule->id)->pluck('recipient_id'));
        }

        foreach ($recipients->get() as $person) {
            foreach (['email' => [$rule->send_email, $person->email], 'sms' => [$rule->send_sms, $person->phone]] as $channel => $c) {
                list($wanted, $address) = $c;
                if (!$wanted || !$address) {
                    continue;
                }
                $id = DB::table('alert_deliveries')->insertGetId([
                    'event_id' => $eventId,
                    'recipient_id' => $person->id,
                    'recipient_name' => $person->name,
                    'channel' => $channel,
                    'address' => $address,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $this->queue($id);
            }
        }
    }

    /** Failed sends, and queued ones whose job was lost. */
    private function retry(int $now): int
    {
        $ids = DB::table('alert_deliveries')
            ->where('status', '<>', 'sent')
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->where('updated_at', '<=', $now - self::RETRY_AFTER)
            ->where('created_at', '>', $now - self::STALE_AFTER)
            ->pluck('id');
        foreach ($ids as $id) {
            $this->queue((int) $id);
        }
        return count($ids);
    }

    private function queue(int $deliveryId): void
    {
        try {
            SendAlertJob::dispatch($deliveryId);
        } catch (\Throwable $e) {
            // stays queued; picked up by the next run
            \Log::warning("Alert delivery $deliveryId could not be queued: " . $e->getMessage());
        }
    }
}
