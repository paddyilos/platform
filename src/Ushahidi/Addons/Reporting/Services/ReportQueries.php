<?php

namespace Ushahidi\Addons\Reporting\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The standard report figures. Every number comes from ReportAccess::query(),
 * so filters, archive exclusion and regional scope apply the same way to all
 * of them, and a report total always equals the count of the matching rows.
 */
class ReportQueries
{
    const BREAKDOWNS = ['county', 'channel', 'status'];

    private $access;

    public function __construct(ReportAccess $access)
    {
        $this->access = $access;
    }

    public function total(ReportFilters $f, ?array $counties): int
    {
        return (int) $this->access->query($f, $counties)->count();
    }

    /**
     * Reports per county or district. Reports with no place at that level are
     * not in the rows; they are returned as `unplaced`.
     *
     * @return array{rows: array, total: int, unplaced: int}
     */
    public function byPlace(ReportFilters $f, ?array $counties, string $level): array
    {
        if (!in_array($level, ['county', 'district'], true)) {
            throw new InvalidArgumentException("Unknown level '$level'");
        }
        $q = $this->access->query($f, $counties)->where("f.$level", '<>', '');
        $group = $level === 'county' ? ['f.county'] : ['f.county', 'f.district'];
        $rows = $q->select("f.$level as name", 'f.county as county')->selectRaw('COUNT(*) as reports')
            ->groupBy($group)->orderByDesc('reports')->orderBy('name')->get();

        $total = $this->total($f, $counties);
        $placed = (int) $rows->sum('reports');

        return [
            'rows' => $rows->map(function ($r) use ($level) {
                $row = ['name' => $r->name, 'reports' => (int) $r->reports];
                if ($level === 'district') {
                    $row['county'] = $r->county;
                }
                return $row;
            })->all(),
            'total' => $total,
            'unplaced' => $total - $placed,
        ];
    }

    /**
     * Reports per category. A report with several categories is counted in
     * each of them, so the rows can add up to more than `total`;
     * `uncategorised` are the reports with none.
     */
    public function byCategory(ReportFilters $f, ?array $counties): array
    {
        $rows = $this->access->query($f, $counties)
            ->join('report_post_categories as c', 'c.post_id', '=', 'f.post_id')
            ->join('tags as t', 't.id', '=', 'c.tag_id')
            ->select('t.id as tag_id', 't.tag as name', 't.parent_id')
            ->selectRaw('COUNT(*) as reports')
            ->groupBy('t.id', 't.tag', 't.parent_id')
            ->orderByDesc('reports')->orderBy('name')->get();

        $uncategorised = (int) $this->access->query($f, $counties)->whereNotExists(function ($sub) {
            $sub->selectRaw('1')->from('report_post_categories as c')->whereColumn('c.post_id', 'f.post_id');
        })->count();

        return [
            'rows' => $rows->map(function ($r) {
                return [
                    'tag_id' => (int) $r->tag_id,
                    'name' => $r->name,
                    'parent_id' => $r->parent_id === null ? null : (int) $r->parent_id,
                    'reports' => (int) $r->reports,
                ];
            })->all(),
            'total' => $this->total($f, $counties),
            'uncategorised' => $uncategorised,
            'counts_reports_once_per_category' => true,
        ];
    }

    /** Reports per channel (sms, web, imported). */
    public function byChannel(ReportFilters $f, ?array $counties): array
    {
        return $this->grouped($f, $counties, 'channel', ['sms', 'web', 'imported']);
    }

    /** Reports per publish status and per incident status. */
    public function byStatus(ReportFilters $f, ?array $counties): array
    {
        $status = $this->grouped($f, $counties, 'status', ['published', 'draft', 'archived']);
        $incident = $this->grouped($f, $counties, 'incident_status', []);
        return [
            'rows' => $status['rows'],
            'incident_rows' => $incident['rows'], // an empty name means no incident status
            'total' => $status['total'],
        ];
    }

    private function grouped(ReportFilters $f, ?array $counties, string $column, array $always): array
    {
        $found = $this->access->query($f, $counties)
            ->selectRaw("COALESCE(f.$column, '') as name, COUNT(*) as reports")
            ->groupBy("f.$column")->get()->pluck('reports', 'name')->all();
        foreach ($always as $name) {
            $found[$name] = $found[$name] ?? 0;
        }
        $rows = [];
        foreach ($found as $name => $reports) {
            $rows[] = ['name' => (string) $name, 'reports' => (int) $reports];
        }
        usort($rows, function ($a, $b) {
            return [$b['reports'], $a['name']] <=> [$a['reports'], $b['name']];
        });
        return ['rows' => $rows, 'total' => array_sum(array_column($rows, 'reports'))];
    }

    /**
     * This period against the previous one (same length, ending the second
     * before it starts) or the same dates one year earlier (29 February moves
     * to 28 February).
     *
     * @param string|null $by one of BREAKDOWNS to also return a per-group table
     */
    public function compare(ReportFilters $f, ?array $counties, string $basis, ?string $by = null): array
    {
        if ($f->from === null || $f->to === null) {
            throw new InvalidArgumentException('Both from and to are needed to compare periods');
        }
        if ($f->to < $f->from) {
            throw new InvalidArgumentException('to is before from');
        }
        if ($by !== null && !in_array($by, self::BREAKDOWNS, true)) {
            throw new InvalidArgumentException("Unknown breakdown '$by'");
        }
        list($prevFrom, $prevTo) = self::comparisonPeriod($f->from, $f->to, $basis);

        $other = clone $f;
        $other->from = $prevFrom;
        $other->to = $prevTo;

        $current = $this->total($f, $counties);
        $previous = $this->total($other, $counties);

        $result = [
            'basis' => $basis,
            'current' => ['from' => $f->from, 'to' => $f->to, 'reports' => $current],
            'comparison' => ['from' => $prevFrom, 'to' => $prevTo, 'reports' => $previous],
        ] + self::change($current, $previous);

        if ($by !== null) {
            $now = $this->countsBy($f, $counties, $by);
            $then = $this->countsBy($other, $counties, $by);
            $names = array_unique(array_merge(array_keys($now), array_keys($then)));
            $rows = [];
            foreach ($names as $name) {
                $c = $now[$name] ?? 0;
                $p = $then[$name] ?? 0;
                $rows[] = ['name' => (string) $name, 'current' => $c, 'comparison' => $p] + self::change($c, $p);
            }
            usort($rows, function ($a, $b) {
                return [$b['current'], $a['name']] <=> [$a['current'], $b['name']];
            });
            $result['by'] = $by;
            $result['rows'] = $rows;
        }

        return $result;
    }

    /** @return int[] unix seconds [from, to] of the period to compare against */
    public static function comparisonPeriod(int $from, int $to, string $basis): array
    {
        if ($basis === 'previous') {
            $length = $to - $from + 1;
            return [$from - $length, $from - 1];
        }
        if ($basis === 'year') {
            return [
                Carbon::createFromTimestampUTC($from)->subYearNoOverflow()->getTimestamp(),
                Carbon::createFromTimestampUTC($to)->subYearNoOverflow()->getTimestamp(),
            ];
        }
        throw new InvalidArgumentException("Unknown basis '$basis' (use previous or year)");
    }

    /** Absolute and percentage change; the percentage is null when there is nothing to compare to. */
    public static function change(int $current, int $previous): array
    {
        return [
            'change' => $current - $previous,
            'change_percent' => $previous === 0 ? null : round(($current - $previous) / $previous * 100, 1),
        ];
    }

    private function countsBy(ReportFilters $f, ?array $counties, string $by): array
    {
        return $this->access->query($f, $counties)
            ->selectRaw("f.$by as name, COUNT(*) as reports")->groupBy("f.$by")
            ->get()->pluck('reports', 'name')->map(function ($n) {
                return (int) $n;
            })->all();
    }
}
