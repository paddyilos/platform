<?php

namespace Ushahidi\Addons\Reporting\Services;

/**
 * Is a district getting unusually many reports?
 *
 * Reports are counted by the time they were received: the last `window_days`
 * against the average of the `baseline_days` before that, scaled to the same
 * length. It is a spike when the count reaches `min_count` AND `multiplier`
 * times the usual number (so with no earlier reports, `min_count` alone
 * decides). Archived reports, imported surveys and reports received more than
 * MAX_DELAY_DAYS after the incident (bulk back-entry) are not counted.
 */
class SpikeDetector
{
    const DAY = 86400;
    const MAX_DELAY_DAYS = 30;

    private $access;

    public function __construct(ReportAccess $access)
    {
        $this->access = $access;
    }

    public static function expected(int $baselineCount, int $windowDays, int $baselineDays): float
    {
        return $baselineCount * $windowDays / $baselineDays;
    }

    public static function isSpike(int $count, float $expected, int $minCount, float $multiplier): bool
    {
        return $count >= $minCount && $count >= $multiplier * $expected;
    }

    /**
     * Every district the rule covers that has reports in the window.
     *
     * @param object $rule a row of alert_rules
     * @return array "county\0district" => [county, district, count, expected, spike]
     */
    public function evaluate($rule, int $now): array
    {
        $filters = ReportFilters::fromArray([]);
        $filters->county = $rule->county !== '' ? [$rule->county] : [];
        $filters->district = $rule->district !== '' ? [$rule->district] : [];
        $filters->tagId = $rule->tag_id ? [(int) $rule->tag_id] : [];

        $windowStart = $now - (int) $rule->window_days * self::DAY;
        $baselineStart = $windowStart - (int) $rule->baseline_days * self::DAY;

        $rows = $this->access->query($filters)
            ->where('f.district', '<>', '')
            ->where('f.channel', '<>', 'imported')
            ->whereRaw('f.received_at <= f.occurred_at + ?', [self::MAX_DELAY_DAYS * self::DAY])
            ->where('f.received_at', '>', $baselineStart)
            ->where('f.received_at', '<=', $now)
            ->select('f.county', 'f.district')
            ->selectRaw('SUM(f.received_at > ?) as current_count', [$windowStart])
            ->selectRaw('SUM(f.received_at <= ?) as baseline_count', [$windowStart])
            ->groupBy('f.county', 'f.district')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $count = (int) $row->current_count;
            if ($count === 0) {
                continue;
            }
            $expected = self::expected((int) $row->baseline_count, (int) $rule->window_days, (int) $rule->baseline_days);
            $out[$row->county . "\0" . $row->district] = [
                'county' => $row->county,
                'district' => $row->district,
                'count' => $count,
                'expected' => round($expected, 2),
                'spike' => self::isSpike($count, $expected, (int) $rule->min_count, (float) $rule->multiplier),
            ];
        }
        return $out;
    }
}
