<?php

namespace Ushahidi\Addons\Reporting\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Services\RegionScope;
use Ushahidi\Contracts\Permission;

/**
 *   GET v5/reports/alerts/events?limit&offset
 *
 * Past and current alerts, newest first: Access analysis, limited to the
 * user's counties. Delivery addresses are only shown to alert rule managers.
 */
class AlertHistoryController extends ReportsController
{
    public function index(Request $request): JsonResponse
    {
        $user = $this->requireAccessAnalysis();
        $counties = RegionScope::countiesFor($user);
        $manager = service('authorizer.post')->acl->hasPermission($user, Permission::MANAGE_ALERT_RULES)
            && $counties === null;

        $query = DB::table('alert_events');
        if ($counties !== null) {
            $query->whereIn('county', $counties);
        }
        $total = (clone $query)->count();
        $limit = min(100, max(1, (int) $request->query('limit', 25)));
        $events = $query->orderByDesc('started_at')->orderByDesc('id')
            ->offset(max(0, (int) $request->query('offset', 0)))->limit($limit)->get();
        $deliveries = DB::table('alert_deliveries')->whereIn('event_id', $events->pluck('id'))
            ->orderBy('id')->get()->groupBy('event_id');

        return response()->json([
            'total' => $total,
            'results' => $events->map(function ($e) use ($deliveries, $manager) {
                $sent = $deliveries[$e->id] ?? collect();
                $row = [
                    'id' => (int) $e->id, 'rule_name' => $e->rule_name, 'county' => $e->county,
                    'district' => $e->district, 'category' => $e->category, 'window_days' => (int) $e->window_days,
                    'report_count' => (int) $e->report_count, 'expected' => (float) $e->expected,
                    'started_at' => (int) $e->started_at,
                    'ended_at' => $e->ended_at === null ? null : (int) $e->ended_at,
                    'sent' => $sent->where('status', 'sent')->count(),
                    'failed' => $sent->where('status', 'failed')->count(),
                    'pending' => $sent->whereIn('status', ['queued', 'sending'])->count(),
                ];
                if ($manager) {
                    $row['deliveries'] = $sent->map(function ($d) {
                        return [
                            'recipient' => $d->recipient_name, 'channel' => $d->channel, 'address' => $d->address,
                            'status' => $d->status, 'attempts' => (int) $d->attempts, 'error' => $d->error,
                        ];
                    })->values();
                }
                return $row;
            }),
        ]);
    }
}
