<?php

namespace Ushahidi\Addons\Reporting\Http;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Ushahidi\Addons\Reporting\Export\CellSafety;
use Ushahidi\Addons\Reporting\Services\Freshness;
use Ushahidi\Addons\Reporting\Services\ReportAccess;
use Ushahidi\Addons\Reporting\Services\Trends;

/**
 * Trends and what drives them.
 *
 *   GET v5/reports/trends?window=24h|7d|30d|custom&level=county|district[&format=csv]
 *   GET v5/reports/trends/drivers?window=…&county=X[&district=Y]
 *
 * Both take the shared filters (`custom` uses from/to), need Access analysis
 * and apply the user's county scope.
 */
class TrendsController extends ReportsController
{
    const COLUMNS = [
        'county' => 'County', 'district' => 'District', 'current' => 'Current period',
        'previous' => 'Previous period', 'change' => 'Change', 'change_percent' => 'Change %',
        'direction' => 'Direction',
    ];

    public function index(Request $request)
    {
        list($user, $filters, $counties) = $this->context($request);
        $level = (string) $request->query('level', 'county');
        list($trends, $window, $current, $previous) = $this->periods($request, $filters);
        try {
            $data = $trends->byPlace($current, $previous, $counties, $level);
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }
        (new ReportAccess())->log(
            $user->id,
            'report:trends',
            $current->toArray() + ['window' => $window, 'level' => $level],
            $data['total']['current']
        );

        if ($request->query('format') === 'csv') {
            return $this->csv($data, $level);
        }

        return response()->json($data + ['level' => $level] + $this->meta($window, $current, $previous));
    }

    public function drivers(Request $request)
    {
        list($user, $filters, $counties) = $this->context($request);
        if (count($filters->county) !== 1) {
            abort(422, 'Choose one county');
        }
        list($trends, $window, $current, $previous) = $this->periods($request, $filters);
        $data = $trends->drivers($current, $previous, $counties);
        (new ReportAccess())->log(
            $user->id,
            'report:trend-drivers',
            $current->toArray() + ['window' => $window],
            $data['total']['current']
        );

        return response()->json($data + $this->meta($window, $current, $previous));
    }

    private function periods(Request $request, $filters): array
    {
        $window = (string) $request->query('window', '7d');
        try {
            $periods = Trends::periods($window, $filters, Freshness::asOf() ?? time());
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }
        return [new Trends(new ReportAccess()), $window, $periods[0], $periods[1]];
    }

    private function meta(string $window, $current, $previous): array
    {
        return [
            'window' => $window,
            'current_period' => ['from' => $current->from, 'to' => $current->to],
            'previous_period' => ['from' => $previous->from, 'to' => $previous->to],
            'min_base' => Trends::MIN_BASE,
            'as_of' => Freshness::asOf(),
        ];
    }

    private function csv(array $data, string $level): StreamedResponse
    {
        return response()->streamDownload(function () use ($data) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, array_values(self::COLUMNS));
            $rows = array_merge($data['rows'], [
                ['county' => 'Unplaced', 'district' => null] + $data['unplaced'],
                ['county' => 'All', 'district' => null] + $data['total'],
            ]);
            foreach ($rows as $row) {
                fputcsv($out, array_map(function ($k) use ($row) {
                    return CellSafety::clean($row[$k]);
                }, array_keys(self::COLUMNS)));
            }
            fclose($out);
        }, "trends-by-$level.csv", ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
