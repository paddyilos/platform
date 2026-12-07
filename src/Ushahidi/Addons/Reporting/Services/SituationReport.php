<?php

namespace Ushahidi\Addons\Reporting\Services;

use Illuminate\Support\Facades\DB;

/**
 * The figures of one situation report. Every number comes from the same
 * services as the on-screen reports, with the same filters and county scope,
 * so the PDF agrees with the screens.
 */
class SituationReport
{
    const DEFAULT_DAYS = 30;
    const TOP = 10;

    private $access;

    public function __construct(ReportAccess $access)
    {
        $this->access = $access;
    }

    /** With no dates the report covers the DEFAULT_DAYS up to the last refresh. */
    public static function withPeriod(ReportFilters $f): ReportFilters
    {
        $f = clone $f;
        if ($f->to === null) {
            $f->to = Freshness::asOf() ?? time();
        }
        if ($f->from === null) {
            $f->from = $f->to - self::DEFAULT_DAYS * 86400 + 1;
        }
        return $f;
    }

    public function gather(ReportFilters $filters, ?array $counties): array
    {
        list($current, $previous) = Trends::periods('custom', self::withPeriod($filters), 0);
        $queries = new ReportQueries($this->access);
        $trends = new Trends($this->access);

        $districtTrends = $trends->byPlace($current, $previous, $counties, 'district')['rows'];
        $rising = array_values(array_filter($districtTrends, function ($r) {
            return $r['change'] > 0;
        }));
        $falling = array_values(array_filter(array_reverse($districtTrends), function ($r) {
            return $r['change'] < 0;
        }));

        $categories = $queries->byCategory($current, $counties);
        $response = (new ResponseTimes())->rows($current, $counties);

        return [
            'period' => ['from' => $current->from, 'to' => $current->to],
            'previous' => ['from' => $previous->from, 'to' => $previous->to],
            'as_of' => Freshness::asOf(),
            'scope' => $counties === null ? 'All counties' : (implode(', ', $counties) ?: 'None'),
            'filters' => $this->describe($current),
            'summary' => Trends::figures($queries->total($current, $counties), $queries->total($previous, $counties)),
            'channels' => $queries->byChannel($current, $counties)['rows'],
            'statuses' => $queries->byStatus($current, $counties)['incident_rows'],
            'counties' => $queries->byPlace($current, $counties, 'county'),
            'districts' => array_slice($queries->byPlace($current, $counties, 'district')['rows'], 0, self::TOP),
            'categories' => array_slice($categories['rows'], 0, self::TOP),
            'uncategorised' => $categories['uncategorised'],
            'rising' => array_slice($rising, 0, self::TOP),
            'falling' => array_slice($falling, 0, self::TOP),
            'response' => ResponseTimes::summarise($response, ResponseTimes::targets(), time(), 'county'),
            'alerts' => $this->alerts($current, $counties),
        ];
    }

    private function alerts(ReportFilters $f, ?array $counties): array
    {
        $q = DB::table('alert_events')->whereBetween('started_at', [$f->from, $f->to]);
        if ($counties !== null) {
            $q->whereIn('county', $counties);
        }
        if ($f->county) {
            $q->whereIn('county', $f->county);
        }
        if ($f->district) {
            $q->whereIn('district', $f->district);
        }
        return $q->orderBy('started_at')->limit(50)->get()->map(function ($e) {
            return (array) $e;
        })->all();
    }

    /** @return string[] the filters applied, in words */
    private function describe(ReportFilters $f): array
    {
        $out = [];
        foreach (['County' => $f->county, 'District' => $f->district, 'Channel' => $f->channel,
            'Publish status' => $f->status, 'Incident status' => $f->incidentStatus] as $label => $values) {
            if ($values) {
                $out[] = "$label: " . implode(', ', $values);
            }
        }
        if ($f->tagId) {
            $out[] = 'Category: ' . DB::table('tags')->whereIn('id', $f->tagId)->pluck('tag')->implode(', ');
        }
        if ($f->formId) {
            $out[] = 'Survey: ' . DB::table('forms')->whereIn('id', $f->formId)->pluck('name')->implode(', ');
        }
        if ($f->includeArchived) {
            $out[] = 'Includes archived reports';
        }
        return $out;
    }
}
