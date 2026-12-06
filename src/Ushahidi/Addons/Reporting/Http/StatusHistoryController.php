<?php

namespace Ushahidi\Addons\Reporting\Http;

use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Ushahidi\Addons\Reporting\Services\RegionScope;
use Ushahidi\Contracts\Permission;
use Ushahidi\Modules\V5\Http\Controllers\V5Controller;

/**
 * GET /api/v5/reports/status-history
 *
 * Lists changes recorded in incident_status_history. Same permission check as
 * AnalysisTemplateController (Permission::ACCESS_ANALYSIS). Output carries ids
 * only: no post titles, reporter or contact details.
 *
 * Users restricted to some counties (see RegionScope) only see changes to
 * reports placed in those counties.
 *
 * Query parameters (all optional):
 *   post_id   only this post
 *   field     status | incident_status
 *   origin    live | baseline | mapping | recovered
 *   from, to  period on the change time; unix seconds or a date (from is
 *             inclusive, to is inclusive of the whole day for a date)
 *   format    json (default) or csv
 *   limit     json only; default 100, max 1000
 *   offset    json only
 */
class StatusHistoryController extends V5Controller
{
    const FIELDS = ['status', 'incident_status'];
    const ORIGINS = ['live', 'baseline', 'mapping', 'recovered'];
    const COLUMNS = ['id', 'post_id', 'field', 'from_value', 'to_value', 'user_id', 'changed_at', 'origin'];

    private function requireAccessAnalysis()
    {
        $authorizer = service('authorizer.post');
        $user = $authorizer->getUser();
        if (!$authorizer->acl->hasPermission($user, Permission::ACCESS_ANALYSIS)) {
            abort(403, trans('errors.generic403'));
        }
        return $user;
    }

    public function index(Request $request)
    {
        $user = $this->requireAccessAnalysis();

        $request->validate([
            'post_id' => 'nullable|integer',
            'field' => 'nullable|in:' . implode(',', self::FIELDS),
            'origin' => 'nullable|in:' . implode(',', self::ORIGINS),
            'from' => 'nullable|string',
            'to' => 'nullable|string',
            'format' => 'nullable|in:json,csv',
            'limit' => 'nullable|integer|min:1',
            'offset' => 'nullable|integer|min:0',
        ]);

        $from = $this->parseTime($request->query('from'), false);
        $to = $this->parseTime($request->query('to'), true);
        if (($request->filled('from') && $from === null) || ($request->filled('to') && $to === null)) {
            return response()->json(['errors' => [['status' => 422, 'message' => 'Invalid from/to date']]], 422);
        }

        $query = DB::table('incident_status_history')->select(self::COLUMNS);
        if ($request->filled('post_id')) {
            $query->where('post_id', (int) $request->query('post_id'));
        }
        if ($request->filled('field')) {
            $query->where('field', $request->query('field'));
        }
        if ($request->filled('origin')) {
            $query->where('origin', $request->query('origin'));
        }
        if ($from !== null) {
            $query->where('changed_at', '>=', $from);
        }
        if ($to !== null) {
            $query->where('changed_at', '<=', $to);
        }
        // Regional users only see changes to reports placed in their counties.
        $counties = RegionScope::countiesFor($user);
        if ($counties !== null) {
            $query->whereIn('post_id', function ($sub) use ($counties) {
                $sub->select('post_id')->from('report_post_facts')->whereIn('county', $counties ?: ['']);
            });
        }
        $query->orderByDesc('changed_at')->orderByDesc('id');

        if ($request->query('format') === 'csv') {
            return $this->csv($query);
        }

        $limit = min((int) $request->query('limit', 100), 1000);
        $offset = (int) $request->query('offset', 0);
        $total = (clone $query)->count();
        $rows = $query->limit($limit)->offset($offset)->get()->map(function ($r) {
            return $this->present($r);
        });

        return response()->json([
            'results' => $rows,
            'meta' => ['total' => $total, 'limit' => $limit, 'offset' => $offset],
        ]);
    }

    private function present($r): array
    {
        return [
            'id' => (int) $r->id,
            'post_id' => (int) $r->post_id,
            'field' => $r->field,
            'from' => $r->from_value,
            'to' => $r->to_value,
            'user_id' => $r->user_id === null ? null : (int) $r->user_id,
            'changed_at' => Carbon::createFromTimestampUTC((int) $r->changed_at)->toIso8601String(),
            'origin' => $r->origin,
        ];
    }

    private function csv($query): StreamedResponse
    {
        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['id', 'post_id', 'field', 'from', 'to', 'user_id', 'changed_at', 'origin']);
            $query->chunk(1000, function ($rows) use ($out) {
                foreach ($rows as $r) {
                    fputcsv($out, array_values($this->present($r)));
                }
            });
            fclose($out);
        }, 'status-history.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Unix seconds, or a date/datetime string read as UTC. A plain date given
     * as `to` covers the whole day.
     */
    private function parseTime($value, bool $endOfDay): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (ctype_digit((string) $value)) {
            return (int) $value;
        }
        try {
            $t = Carbon::parse($value, 'UTC');
        } catch (\Throwable $e) {
            return null;
        }
        if ($endOfDay && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            $t = $t->endOfDay();
        }
        return $t->getTimestamp();
    }
}
