<?php

namespace Ushahidi\Addons\Reporting\Services;

use InvalidArgumentException;

/**
 * Rising and falling counties and districts, and what is behind a change.
 *
 * A period is compared with the period of equal length just before it. The
 * preset windows end at the last data refresh, so the newest window is not
 * short of reports that have not been copied over yet. Like every report this
 * reads through ReportAccess::query(), and dates are when the incident
 * happened.
 */
class Trends
{
    const WINDOWS = ['24h' => 86400, '7d' => 604800, '30d' => 2592000];

    /** Below this many reports in the previous period a percentage says little, so none is given. */
    const MIN_BASE = 5;

    private $access;

    public function __construct(ReportAccess $access)
    {
        $this->access = $access;
    }

    /**
     * The current and previous filter sets for a window. A preset replaces the
     * filters' dates; `custom` uses them.
     *
     * @return ReportFilters[] [current, previous]
     */
    public static function periods(string $window, ReportFilters $f, int $end): array
    {
        $current = clone $f;
        if (isset(self::WINDOWS[$window])) {
            $current->from = $end - self::WINDOWS[$window] + 1;
            $current->to = $end;
        } elseif ($window !== 'custom') {
            throw new InvalidArgumentException("Unknown window '$window' (use 24h, 7d, 30d or custom)");
        } elseif ($f->from === null || $f->to === null) {
            throw new InvalidArgumentException('Both from and to are needed for a custom period');
        } elseif ($f->to < $f->from) {
            throw new InvalidArgumentException('to is before from');
        }
        $previous = clone $current;
        list($previous->from, $previous->to) =
            ReportQueries::comparisonPeriod($current->from, $current->to, 'previous');

        return [$current, $previous];
    }

    /** Both counts with the change between them. */
    public static function figures(int $current, int $previous): array
    {
        $change = ReportQueries::change($current, $previous);
        $lowBase = $previous < self::MIN_BASE;
        if ($lowBase) {
            $change['change_percent'] = null;
        }
        return ['current' => $current, 'previous' => $previous] + $change + [
            'direction' => $current === $previous ? 'same' : ($current > $previous ? 'up' : 'down'),
            'low_base' => $lowBase,
        ];
    }

    /**
     * Per county or district. Reports with no place at that level are counted
     * in `unplaced`, so rows plus unplaced always equal the total.
     */
    public function byPlace(ReportFilters $current, ReportFilters $previous, ?array $counties, string $level): array
    {
        if (!in_array($level, ['county', 'district'], true)) {
            throw new InvalidArgumentException("Unknown level '$level'");
        }
        $columns = $level === 'county' ? ['county'] : ['county', 'district'];

        $places = [];
        $unplaced = [0, 0];
        $total = [0, 0];
        foreach ([$current, $previous] as $i => $filters) {
            $found = $this->access->query($filters, $counties)
                ->select(array_map(function ($c) {
                    return "f.$c";
                }, $columns))
                ->selectRaw('COUNT(*) as reports')
                ->groupBy(array_map(function ($c) {
                    return "f.$c";
                }, $columns))->get();
            foreach ($found as $row) {
                $n = (int) $row->reports;
                $total[$i] += $n;
                if ((string) $row->$level === '') {
                    $unplaced[$i] += $n;
                    continue;
                }
                $key = $row->county . "\0" . ($level === 'district' ? $row->district : '');
                if (!isset($places[$key])) {
                    $places[$key] = [
                        'county' => $row->county,
                        'district' => $level === 'district' ? $row->district : null,
                        'counts' => [0, 0],
                    ];
                }
                $places[$key]['counts'][$i] += $n;
            }
        }

        $rows = [];
        foreach ($places as $p) {
            $rows[] = ['name' => $p[$level], 'county' => $p['county'], 'district' => $p['district']]
                + self::figures($p['counts'][0], $p['counts'][1]);
        }
        usort($rows, function ($a, $b) {
            return [$b['change'], $b['current'], $a['name']] <=> [$a['change'], $a['current'], $b['name']];
        });

        return [
            'rows' => $rows,
            'unplaced' => self::figures(...$unplaced),
            'total' => self::figures(...$total),
        ];
    }

    /**
     * What a change is made of; narrow the filters to one place first. Channel
     * and incident status add up to the total exactly. A report can have
     * several categories, so for categories:
     * rows + uncategorised - counted_more_than_once = total.
     */
    public function drivers(ReportFilters $current, ReportFilters $previous, ?array $counties): array
    {
        $periods = [$current, $previous];
        $total = $uncategorised = $channel = $status = $category = [];
        $names = [];
        foreach ($periods as $i => $f) {
            $total[$i] = (int) $this->access->query($f, $counties)->count();
            $uncategorised[$i] = (int) $this->access->query($f, $counties)->whereNotExists(function ($sub) {
                $sub->selectRaw('1')->from('report_post_categories as c')->whereColumn('c.post_id', 'f.post_id');
            })->count();

            foreach (['channel' => 'channel', 'incident_status' => 'status'] as $column => $var) {
                $found = $this->access->query($f, $counties)
                    ->selectRaw("COALESCE(f.$column, '') as name, COUNT(*) as reports")
                    ->groupBy("f.$column")->get();
                foreach ($found as $row) {
                    ${$var}[$row->name][$i] = (${$var}[$row->name][$i] ?? 0) + (int) $row->reports;
                }
            }

            $found = $this->access->query($f, $counties)
                ->join('report_post_categories as c', 'c.post_id', '=', 'f.post_id')
                ->leftJoin('tags as t', 't.id', '=', 'c.tag_id')
                ->select('c.tag_id', 't.tag')->selectRaw('COUNT(*) as reports')
                ->groupBy('c.tag_id', 't.tag')->get();
            foreach ($found as $row) {
                $category[$row->tag_id][$i] = (int) $row->reports;
                $names[$row->tag_id] = $row->tag ?? "#{$row->tag_id}";
            }
        }

        $extra = [];
        foreach ([0, 1] as $i) {
            $extra[$i] = array_sum(array_column($category, $i)) + $uncategorised[$i] - $total[$i];
        }

        return [
            'total' => self::figures($total[0], $total[1]),
            'category' => self::parts($category, $names),
            'uncategorised' => self::part($uncategorised),
            'counted_more_than_once' => self::part($extra),
            'incident_status' => self::parts($status),
            'channel' => self::parts($channel),
        ];
    }

    private static function part(array $counts): array
    {
        $c = $counts[0] ?? 0;
        $p = $counts[1] ?? 0;
        return ['current' => $c, 'previous' => $p, 'change' => $c - $p];
    }

    /** Largest movements first, whichever way they went. */
    private static function parts(array $groups, array $names = []): array
    {
        $rows = [];
        foreach ($groups as $key => $counts) {
            $rows[] = ['name' => (string) ($names[$key] ?? $key)] + self::part($counts);
        }
        usort($rows, function ($a, $b) {
            return [abs($b['change']), $b['current'], $a['name']] <=> [abs($a['change']), $a['current'], $b['name']];
        });
        return $rows;
    }
}
