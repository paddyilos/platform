<?php

namespace Ushahidi\Addons\Reporting\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Ushahidi\Addons\Reporting\Jobs\GenerateExportJob;
use Ushahidi\Contracts\Permission;
use Ushahidi\Core\Entity\User;

/**
 * Sends scheduled reports.
 *
 * A weekly schedule covers Monday to Sunday and is due on the following
 * Monday; a monthly one covers a calendar month and is due on the 1st; both at
 * the schedule's hour (UTC, which is Liberia's time). There is one send row
 * per schedule and period, so a period is sent once. The report is made with
 * the creator's county scope as it is when sent.
 */
class ScheduleRunner
{
    const MAX_ATTEMPTS = 3;
    const RETRY_AFTER = 600;

    private $access;

    public function __construct(ReportAccess $access)
    {
        $this->access = $access;
    }

    /** The latest complete period at $now: [key, from, to]. */
    public static function period(string $frequency, int $now): array
    {
        $date = Carbon::createFromTimestampUTC($now);
        if ($frequency === 'weekly') {
            $end = $date->startOfWeek(Carbon::MONDAY);
            $start = $end->copy()->subWeek();
            return [$start->format('o-\WW'), $start->getTimestamp(), $end->getTimestamp() - 1];
        }
        $end = $date->startOfMonth();
        $start = $end->copy()->subMonth();
        return [$start->format('Y-m'), $start->getTimestamp(), $end->getTimestamp() - 1];
    }

    /** @return array{due: int, sent: int, failed: int} */
    public function run(int $now): array
    {
        $done = ['due' => 0, 'sent' => 0, 'failed' => 0];
        foreach (DB::table('report_schedules')->where('active', 1)->get() as $schedule) {
            list($key, $from, $to) = self::period($schedule->frequency, $now);
            $dueAt = $to + 1 + (int) $schedule->hour * 3600;
            if ($now >= $dueAt && $dueAt >= (int) $schedule->active_since) {
                $done['due'] += $this->createSend($schedule->id, $key, $from, $to, $now) ? 1 : 0;
            }
        }

        $waiting = DB::table('report_schedule_sends as s')
            ->join('report_schedules as r', 'r.id', '=', 's.schedule_id')
            ->where(function ($q) {
                $q->where('r.active', 1)->orWhere('s.period_key', 'like', 'manual-%');
            })
            ->where('s.status', '<>', 'sent')
            ->where('s.attempts', '<', self::MAX_ATTEMPTS)
            ->where(function ($q) use ($now) {
                $q->where('s.attempts', 0)->orWhere('s.updated_at', '<=', $now - self::RETRY_AFTER);
            })
            ->pluck('s.id');
        foreach ($waiting as $id) {
            $status = $this->send((int) $id, $now);
            if ($status) {
                $done[$status === 'sent' ? 'sent' : 'failed']++;
            }
        }

        return $done;
    }

    /** @return int|null the new send's id, or null if this period already has one */
    public function createSend(int $scheduleId, string $key, int $from, int $to, int $now): ?int
    {
        $added = DB::table('report_schedule_sends')->insertOrIgnore([
            'schedule_id' => $scheduleId, 'period_key' => $key, 'period_from' => $from, 'period_to' => $to,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        return $added ? (int) DB::table('report_schedule_sends')
            ->where('schedule_id', $scheduleId)->where('period_key', $key)->value('id') : null;
    }

    /** One attempt at one send. @return string|null sent or failed; null if there was nothing to do */
    public function send(int $sendId, int $now): ?string
    {
        $send = DB::table('report_schedule_sends')->where('id', $sendId)->first();
        if (!$send || $send->status === 'sent' || $send->attempts >= self::MAX_ATTEMPTS) {
            return null;
        }
        // claim it, so the cron run and "run now" cannot both send it
        $claimed = DB::table('report_schedule_sends')->where('id', $send->id)->where('attempts', $send->attempts)
            ->update(['attempts' => $send->attempts + 1, 'updated_at' => $now]);
        $schedule = DB::table('report_schedules')->where('id', $send->schedule_id)->first();
        if (!$claimed || !$schedule) {
            return null;
        }

        $attempts = $send->attempts + 1;
        $results = json_decode((string) $send->results, true) ?: [];
        $error = null;
        $runId = $send->run_id;
        try {
            $user = $this->creator($schedule);
            if (!$user) {
                DB::table('report_schedules')->where('id', $schedule->id)->update(['active' => 0]);
                $attempts = self::MAX_ATTEMPTS;
                throw new RuntimeException('Its creator no longer has access to reports; the schedule is paused.');
            }
            list($runId, $path, $fileName) = $this->generate($schedule, $send, $user);
            foreach (json_decode($schedule->recipients, true) as $address) {
                if (($results[$address]['status'] ?? null) === 'sent') {
                    continue;
                }
                try {
                    $this->email($address, $schedule, $send, $path, $fileName);
                    $results[$address] = ['status' => 'sent', 'error' => null];
                } catch (\Throwable $e) {
                    $results[$address] = ['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)];
                    $error = 'Not every address could be sent to.';
                }
            }
        } catch (\Throwable $e) {
            $error = mb_substr($e->getMessage(), 0, 500);
        }

        $status = $error === null ? 'sent' : 'failed';
        DB::table('report_schedule_sends')->where('id', $send->id)->update([
            'status' => $status, 'attempts' => $attempts, 'results' => json_encode($results), 'error' => $error,
            'run_id' => $runId, 'updated_at' => $now, 'sent_at' => $status === 'sent' ? $now : null,
        ]);
        if ($error !== null) {
            \Log::warning("Scheduled report {$schedule->id} (send {$send->id}) failed: $error");
            if ($attempts >= self::MAX_ATTEMPTS) {
                $this->notifyFailure($schedule, $error);
            }
        }
        return $status;
    }

    /** The creator, if they may still see and manage reports. */
    private function creator($schedule): ?User
    {
        $row = DB::table('users')->where('id', $schedule->user_id)->first();
        if (!$row) {
            return null;
        }
        $user = new User(['id' => $row->id, 'role' => $row->role]);
        $acl = service('authorizer.post')->acl;
        return $acl->hasPermission($user, Permission::MANAGE_REPORTS)
            && $acl->hasPermission($user, Permission::ACCESS_ANALYSIS) ? $user : null;
    }

    /** Makes the file as a report run of the creator, so it is also in their exports list. */
    private function generate($schedule, $send, User $user): array
    {
        $filters = ['from' => (int) $send->period_from, 'to' => (int) $send->period_to]
            + (json_decode($schedule->filters, true) ?: []);
        $runId = DB::table('report_runs')->insertGetId([
            'user_id' => $user->id,
            'type' => $schedule->format === 'pdf' ? 'situation' : 'export',
            'format' => $schedule->format,
            'params' => json_encode(['filters' => $filters, 'counties' => RegionScope::countiesFor($user)]),
            'status' => 'queued',
            'created_at' => time(),
        ]);
        $job = new GenerateExportJob($runId);
        try {
            $job->handle($this->access);
        } catch (\Throwable $e) {
            $job->failed($e);
            throw $e;
        }
        $run = DB::table('report_runs')->where('id', $runId)->first();
        return [$runId, GenerateExportJob::directory() . '/' . $run->file_path, $run->file_name];
    }

    private function email(string $address, $schedule, $send, string $path, string $fileName): void
    {
        $brand = Branding::get();
        $period = gmdate('j M Y', $send->period_from) . ' to ' . gmdate('j M Y', $send->period_to);
        Mail::send(
            'emails/scheduled-report',
            ['organisation' => $brand['organisation'], 'name' => $schedule->name, 'period' => $period],
            function ($message) use ($address, $schedule, $period, $path, $fileName, $brand) {
                $message->to($address)->subject("{$brand['organisation']}: {$schedule->name} ($period)");
                $message->attach($path, ['as' => $fileName]);
            }
        );
    }

    /** Tell the creator, without any report data. If mail itself is broken the history still shows it. */
    private function notifyFailure($schedule, string $error): void
    {
        $address = DB::table('users')->where('id', $schedule->user_id)->value('email');
        if (!$address) {
            return;
        }
        try {
            Mail::raw(
                "The scheduled report \"{$schedule->name}\" could not be sent after several attempts.\n\n"
                . "Reason: $error\n\nSee Reporting > Schedules for details.",
                function ($message) use ($address, $schedule) {
                    $message->to($address)->subject("Scheduled report failed: {$schedule->name}");
                }
            );
        } catch (\Throwable $e) {
            \Log::warning('Scheduled report failure notice not sent: ' . $e->getMessage());
        }
    }
}
