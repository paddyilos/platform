<?php

namespace Ushahidi\Addons\Reporting\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Ushahidi\Addons\Reporting\Services\Freshness;
use Ushahidi\Addons\Reporting\Services\ReportAccess;
use Ushahidi\Addons\Reporting\Services\ReportQueries;

/**
 * Standard reports. All take the shared ReportFilters as query parameters and
 * are limited to the user's counties; needs Permission::ACCESS_ANALYSIS.
 *
 *   GET v5/reports/standard/place?level=county|district
 *   GET v5/reports/standard/category
 *   GET v5/reports/standard/channel
 *   GET v5/reports/standard/status
 *   GET v5/reports/standard/compare?basis=previous|year[&by=county|channel|status]
 *
 * Every response carries `as_of` (unix seconds of the last refresh) and the
 * filters that were applied.
 */
class StandardReportController extends ReportsController
{
    public function place(Request $request): JsonResponse
    {
        return $this->respond($request, function (ReportQueries $q, $f, $counties) use ($request) {
            return $q->byPlace($f, $counties, (string) $request->query('level', 'county'));
        });
    }

    public function category(Request $request): JsonResponse
    {
        return $this->respond($request, function (ReportQueries $q, $f, $counties) {
            return $q->byCategory($f, $counties);
        });
    }

    public function channel(Request $request): JsonResponse
    {
        return $this->respond($request, function (ReportQueries $q, $f, $counties) {
            return $q->byChannel($f, $counties);
        });
    }

    public function status(Request $request): JsonResponse
    {
        return $this->respond($request, function (ReportQueries $q, $f, $counties) {
            return $q->byStatus($f, $counties);
        });
    }

    public function compare(Request $request): JsonResponse
    {
        return $this->respond($request, function (ReportQueries $q, $f, $counties) use ($request) {
            return $q->compare($f, $counties, (string) $request->query('basis', 'previous'), $request->query('by'));
        });
    }

    private function respond(Request $request, callable $build): JsonResponse
    {
        list($user, $filters, $counties) = $this->context($request);
        $access = new ReportAccess();
        try {
            $data = $build(new ReportQueries($access), $filters, $counties);
        } catch (InvalidArgumentException $e) {
            return response()->json(['errors' => [['status' => 422, 'message' => $e->getMessage()]]], 422);
        }
        $access->log($user->id, 'report:' . $request->segment(4), $filters->toArray(), $data['total'] ?? null);

        return response()->json($data + ['as_of' => Freshness::asOf(), 'filters' => (object) $filters->toArray()]);
    }
}
