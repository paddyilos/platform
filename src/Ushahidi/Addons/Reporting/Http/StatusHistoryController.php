<?php

namespace Ushahidi\Addons\Reporting\Http;

use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Ushahidi\Addons\Reporting\Export\CellSafety;
use Ushahidi\Addons\Reporting\Services\RegionScope;
use Ushahidi\Contracts\Permission;
use Ushahidi\Modules\V5\Http\Controllers\V5Controller;

/**
 * GET /api/v5/reports/status-history
 *
 * Lists changes recorded in incident_status_history. Same permission check as
 * AnalysisTemplateController (Permission::ACCESS_ANALYSIS). No post titles or
 * contact details. `user_name` is the display name of whoever made a change;
 * the entries that record a report's creation carry no user, so reporters are
 * not identified (see CREATION_SECONDS).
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

    /** A publish status change by the author this soon after creation is part of creating the report. */
    const CREATION_SECONDS = 60;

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

        $query = DB::table('incident_status_history as h')
            ->leftJoin('posts as p', 'p.id', '=', 'h.post_id')
            ->leftJoin('users as u', 'u.id', '=', 'h.user_id')
            ->select(array_map(function ($column) {
                return "h.$column";
            }, self::COLUMNS))
            ->addSelect('u.realname as user_name', 'p.user_id as author_id', 'p.created as post_created');
        if ($request->filled('post_id')) {
            $query->where('h.post_id', (int) $request->query('post_id'));
        }
        if ($request->filled('field')) {
            $query->where('h.field', $request->query('field'));
        }
        if ($request->filled('origin')) {
            $query->where('h.origin', $request->query('origin'));
        }
        if ($from !== null) {
            $query->where('h.changed_at', '>=', $from);
        }
        if ($to !== null) {
            $query->where('h.changed_at', '<=', $to);
        }
        // Regional users only see changes to reports placed in their counties.
        $counties = RegionScope::countiesFor($user);
        if ($counties !== null) {
            $query->whereIn('h.post_id', function ($sub) use ($counties) {
                $sub->select('post_id')->from('report_post_facts')->whereIn('county', $counties ?: ['']);
            });
        }
        $query->orderByDesc('h.changed_at')->orderByDesc('h.id');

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
        $hide = $this->isCreation($r);
        return [
            'id' => (int) $r->id,
            'post_id' => (int) $r->post_id,
            'field' => $r->field,
            'from' => $r->from_value,
            'to' => $r->to_value,
            'user_id' => $r->user_id === null || $hide ? null : (int) $r->user_id,
            'user_name' => $hide ? null : ($r->user_name ?: null),
            'changed_at' => Carbon::createFromTimestampUTC((int) $r->changed_at)->toIso8601String(),
            'origin' => $r->origin,
        ];
    }

    /** Whether naming the user would say who reported this. */
    private function isCreation($r): bool
    {
        if ($r->field !== 'status') {
            return false;
        }
        return $r->from_value === null || ($r->user_id !== null
            && (int) $r->user_id === (int) $r->author_id
            && (int) $r->changed_at <= (int) $r->post_created + self::CREATION_SECONDS);
    }

    private function csv($query): StreamedResponse
    {
        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['id', 'post_id', 'field', 'from', 'to', 'user_id', 'user_name', 'changed_at', 'origin']);
            $query->chunk(1000, function ($rows) use ($out) {
                foreach ($rows as $r) {
                    fputcsv($out, array_map([CellSafety::class, 'clean'], array_values($this->present($r))));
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
