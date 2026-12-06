<?php

namespace Ushahidi\Addons\Reporting\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Geo\Boundaries;
use Ushahidi\Addons\Reporting\Services\RegionScope;
use Ushahidi\Addons\Reporting\Services\ReportFilters;

/**
 * GET v5/reports/filter-options: the values the report filter bar offers.
 * Counties and districts are limited to the user's regional scope. Needs
 * Permission::ACCESS_ANALYSIS.
 */
class FilterOptionsController extends ReportsController
{
    public function index(): JsonResponse
    {
        $user = $this->requireAccessAnalysis();
        $scope = RegionScope::countiesFor($user);

        $counties = Boundaries::counties();
        if ($scope !== null) {
            $counties = array_values(array_intersect($counties, $scope));
        }
        $districts = DB::table('report_post_facts')->where('district', '<>', '')
            ->when($scope !== null, function ($q) use ($counties) {
                $q->whereIn('county', $counties ?: ['']);
            })
            ->select('county', 'district')->distinct()->orderBy('county')->orderBy('district')->get()
            ->map(function ($r) {
                return ['county' => $r->county, 'name' => $r->district];
            })->all();

        return response()->json([
            'surveys' => DB::table('forms')->orderBy('name')->get(['id', 'name'])->map(function ($r) {
                return ['id' => (int) $r->id, 'name' => $r->name];
            })->all(),
            'categories' => DB::table('tags')->where('type', 'category')->orderBy('tag')->get(['id', 'tag', 'parent_id'])
                ->map(function ($r) {
                    return ['id' => (int) $r->id, 'name' => $r->tag, 'parent_id' => $r->parent_id ? (int) $r->parent_id : null];
                })->all(),
            'counties' => $counties,
            'districts' => $districts,
            'channels' => ReportFilters::CHANNELS,
            'statuses' => ['published', 'draft', 'archived'],
            'incident_statuses' => DB::table('report_post_facts')->whereNotNull('incident_status')
                ->where('incident_status', '<>', '')->distinct()->orderBy('incident_status')->pluck('incident_status')->all(),
        ]);
    }
}
