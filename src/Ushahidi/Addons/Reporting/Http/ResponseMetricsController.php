<?php

namespace Ushahidi\Addons\Reporting\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Ushahidi\Addons\Reporting\Export\CellSafety;
use Ushahidi\Addons\Reporting\Services\Freshness;
use Ushahidi\Addons\Reporting\Services\ReportAccess;
use Ushahidi\Addons\Reporting\Services\ReportSettings;
use Ushahidi\Addons\Reporting\Services\ResponseTimes;

/**
 * Response performance.
 *
 *   GET v5/reports/response?by=county|district|none[&format=csv] + the shared filters
 *   PUT v5/reports/response-targets {verify_hours, respond_hours}   (Manage reports)
 *
 * Needs Access analysis and applies the user's county scope. Definitions are
 * in ResponseTimes and REPORTING.md.
 */
class ResponseMetricsController extends ReportsController
{
    const COLUMNS = [
        'name' => 'Name', 'reports' => 'Reports', 'verified' => 'Verified (measured)',
        'median_verify_hours' => 'Median hours to verify', 'verify_within_target_percent' => '% verified within target',
        'responded' => 'Responded (measured)', 'median_respond_hours' => 'Median hours to respond',
        'respond_within_target_percent' => '% responded within target', 'awaiting_verification' => 'Awaiting verification',
        'awaiting_verification_overdue' => 'Awaiting verification, overdue', 'awaiting_response' => 'Awaiting response',
        'awaiting_response_overdue' => 'Awaiting response, overdue',
    ];

    public function index(Request $request)
    {
        list($user, $filters, $counties) = $this->context($request);
        $by = (string) $request->query('by', 'county');
        if (!in_array($by, ['county', 'district', 'none'], true)) {
            abort(422, "Unknown grouping '$by'");
        }

        $rows = (new ResponseTimes())->rows($filters, $counties);
        $data = ResponseTimes::summarise($rows, ResponseTimes::targets(), time(), $by === 'none' ? null : $by);
        (new ReportAccess())->log($user->id, 'report:response', $filters->toArray() + ['by' => $by], $data['overall']['reports']);

        if ($request->query('format') === 'csv') {
            return $this->csv($data, $by);
        }

        return response()->json($data + [
            'by' => $by,
            'as_of' => Freshness::asOf(),
            'now' => time(),
            'filters' => (object) $filters->toArray(),
        ]);
    }

    public function targets(Request $request): JsonResponse
    {
        $this->requireManageReports();
        $this->check($request, ['verify_hours' => 'required|integer|min:1|max:8760', 'respond_hours' => 'required|integer|min:1|max:8760']);
        ReportSettings::set('response_targets', [
            'verify_hours' => (int) $request->input('verify_hours'),
            'respond_hours' => (int) $request->input('respond_hours'),
        ]);
        return response()->json(ResponseTimes::targets());
    }

    private function csv(array $data, string $by): StreamedResponse
    {
        return response()->streamDownload(function () use ($data, $by) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_values(self::COLUMNS));
            foreach (array_merge($data['rows'], $by === 'none' ? [] : [['name' => 'All'] + $data['overall']]) as $row) {
                fputcsv($out, array_map(function ($k) use ($row) {
                    return CellSafety::clean($row[$k]);
                }, array_keys(self::COLUMNS)));
            }
            fclose($out);
        }, 'response-performance.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
