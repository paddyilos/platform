<?php

namespace Ushahidi\Addons\Reporting\Services;

use Illuminate\Support\Facades\DB;

/**
 * Response-time metrics, from the Incident Status history.
 *
 * Definitions (also in REPORTING.md):
 *  - The clock starts when the report was received (posts.created).
 *  - "Verified" is the first LIVE history row that sets incident_status to
 *    verified, responded or evaluated (a report that jumps straight to
 *    responded counts as verified at that moment). "Responded" is the first
 *    LIVE row setting responded or evaluated.
 *  - Only the first time a step is reached counts; later reversals are ignored
 *    for timing. Rows with origin baseline, mapping or recovered are never
 *    timed events: they hold a starting point or a guess, not when it happened.
 *  - Backlog is about now, from the current incident status: awaiting
 *    verification = unverified or verification in progress; awaiting response
 *    = verified. Reports with no incident status are not in either.
 *  - Shares within target are of the reports that have been measured; reports
 *    still waiting are counted separately (and as overdue once past target).
 */
class ResponseTimes
{
    const DEFAULT_TARGETS = ['verify_hours' => 24, 'respond_hours' => 72];
    const BANDS = [
        ['key' => 'lt_1d', 'max_hours' => 24],
        ['key' => 'd1_3', 'max_hours' => 72],
        ['key' => 'd3_7', 'max_hours' => 168],
        ['key' => 'd7_30', 'max_hours' => 720],
        ['key' => 'gt_30d', 'max_hours' => null],
    ];
    const WAITING_VERIFY = ['unverified', 'verification_in_progress'];
    const WAITING_RESPONSE = ['verified'];

    public static function targets(): array
    {
        $saved = ReportSettings::get('response_targets', []);
        return [
            'verify_hours' => max(1, (int) ($saved['verify_hours'] ?? self::DEFAULT_TARGETS['verify_hours'])),
            'respond_hours' => max(1, (int) ($saved['respond_hours'] ?? self::DEFAULT_TARGETS['respond_hours'])),
        ];
    }

    /**
     * One row per report: the facts of ReportAccess::query() plus the first
     * live verify and respond times (null when none).
     *
     * @return \Illuminate\Support\Collection of objects: place_county, place_district, received_at,
     *         incident_status, verified_at, responded_at
     */
    public function rows(ReportFilters $f, ?array $counties)
    {
        $first = function (array $values) {
            $in = "'" . implode("','", $values) . "'";
            return "(SELECT post_id, MIN(changed_at) AS t FROM incident_status_history
                     WHERE field = 'incident_status' AND origin = 'live' AND to_value IN ($in)
                     GROUP BY post_id)";
        };

        return (new ReportAccess())->query($f, $counties)
            ->leftJoin(DB::raw($first(['verified', 'responded', 'evaluated']) . ' AS v'), 'v.post_id', '=', 'f.post_id')
            ->leftJoin(DB::raw($first(['responded', 'evaluated']) . ' AS r'), 'r.post_id', '=', 'f.post_id')
            ->select('f.county', 'f.district', 'f.received_at', 'f.incident_status')
            ->selectRaw('v.t AS verified_at, r.t AS responded_at')
            ->get();
    }

    /**
     * @param iterable $rows   see rows()
     * @param string|null $by  county, district or null for a single overall row
     * @return array{rows: array, overall: array, backlog: array, targets: array}
     */
    public static function summarise($rows, array $targets, int $now, ?string $by = 'county'): array
    {
        $groups = [];
        $all = [];
        foreach ($rows as $r) {
            $name = $by === null ? '' : (string) $r->{$by};
            $groups[$name][] = $r;
            $all[] = $r;
        }

        $out = [];
        foreach ($groups as $name => $list) {
            $out[] = ['name' => $name] + self::figures($list, $targets, $now);
        }
        usort($out, function ($a, $b) {
            return [$b['reports'], $a['name']] <=> [$a['reports'], $b['name']];
        });

        return [
            'rows' => $out,
            'overall' => self::figures($all, $targets, $now),
            'backlog' => [
                'awaiting_verification' => self::bands($all, self::WAITING_VERIFY, $now),
                'awaiting_response' => self::bands($all, self::WAITING_RESPONSE, $now),
            ],
            'targets' => $targets,
        ];
    }

    private static function figures(array $list, array $targets, int $now): array
    {
        $verify = [];
        $respond = [];
        $waitingVerify = $overdueVerify = $waitingResponse = $overdueResponse = 0;
        foreach ($list as $r) {
            $received = (int) $r->received_at;
            if ($r->verified_at !== null) {
                $verify[] = max(0, ((int) $r->verified_at - $received) / 3600);
            }
            if ($r->responded_at !== null) {
                $respond[] = max(0, ((int) $r->responded_at - $received) / 3600);
            }
            $age = max(0, ($now - $received) / 3600);
            if (in_array($r->incident_status, self::WAITING_VERIFY, true)) {
                $waitingVerify++;
                $overdueVerify += $age > $targets['verify_hours'] ? 1 : 0;
            } elseif (in_array($r->incident_status, self::WAITING_RESPONSE, true)) {
                $waitingResponse++;
                $overdueResponse += $age > $targets['respond_hours'] ? 1 : 0;
            }
        }

        return [
            'reports' => count($list),
            'verified' => count($verify),
            'median_verify_hours' => self::median($verify),
            'verify_within_target_percent' => self::share($verify, $targets['verify_hours']),
            'responded' => count($respond),
            'median_respond_hours' => self::median($respond),
            'respond_within_target_percent' => self::share($respond, $targets['respond_hours']),
            'awaiting_verification' => $waitingVerify,
            'awaiting_verification_overdue' => $overdueVerify,
            'awaiting_response' => $waitingResponse,
            'awaiting_response_overdue' => $overdueResponse,
        ];
    }

    private static function median(array $hours): ?float
    {
        if (!$hours) {
            return null;
        }
        sort($hours);
        $n = count($hours);
        $mid = intdiv($n, 2);
        return round($n % 2 ? $hours[$mid] : ($hours[$mid - 1] + $hours[$mid]) / 2, 1);
    }

    private static function share(array $hours, int $target): ?float
    {
        if (!$hours) {
            return null;
        }
        $within = count(array_filter($hours, function ($h) use ($target) {
            return $h <= $target;
        }));
        return round($within / count($hours) * 100, 1);
    }

    private static function bands(array $rows, array $statuses, int $now): array
    {
        $counts = array_fill_keys(array_column(self::BANDS, 'key'), 0);
        foreach ($rows as $r) {
            if (!in_array($r->incident_status, $statuses, true)) {
                continue;
            }
            $age = max(0, ($now - (int) $r->received_at) / 3600);
            foreach (self::BANDS as $band) {
                if ($band['max_hours'] === null || $age < $band['max_hours']) {
                    $counts[$band['key']]++;
                    break;
                }
            }
        }
        return $counts;
    }
}
