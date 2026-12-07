<?php

namespace Ushahidi\Addons\Reporting\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Jobs\GenerateExportJob;
use Ushahidi\Addons\Reporting\Services\RegionScope;
use Ushahidi\Addons\Reporting\Services\ReportFilters;
use Ushahidi\Contracts\Permission;
use Ushahidi\Modules\V5\Http\Controllers\V5Controller;

/**
 * Report exports.
 *
 *   POST v5/reports/exports              {format: csv|xlsx|pdf, filters: {...}, analysis_template_id?}
 *   GET  v5/reports/runs                 own runs (all runs for an admin)
 *   GET  v5/reports/runs/{id}            status
 *   GET  v5/reports/runs/{id}/download   the file, once status is done
 *
 * Requires Permission::ACCESS_ANALYSIS. A run is visible to the person who
 * asked for it and to admins.
 */
class ExportController extends V5Controller
{
    private function currentUser()
    {
        $authorizer = service('authorizer.post');
        $user = $authorizer->getUser();
        if (!$authorizer->acl->hasPermission($user, Permission::ACCESS_ANALYSIS)) {
            abort(403, trans('errors.generic403'));
        }
        return $user;
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $request->validate([
            'format' => 'required|in:csv,xlsx,pdf',
            'filters' => 'nullable|array',
            'analysis_template_id' => 'nullable|integer',
        ]);

        $input = (array) $request->input('filters', []);
        if ($request->filled('analysis_template_id')) {
            $template = DB::table('analysis_templates')->where('id', (int) $request->input('analysis_template_id'))->first();
            if (!$template) {
                return response()->json(['errors' => [['status' => 404, 'message' => 'Analysis template not found']]], 404);
            }
            $input = $input + $this->filtersFromTemplate($template);
        }

        try {
            $filters = ReportFilters::fromArray($input);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['errors' => [['status' => 422, 'message' => $e->getMessage()]]], 422);
        }

        $id = DB::table('report_runs')->insertGetId([
            'user_id' => $user->id,
            'type' => $request->input('format') === 'pdf' ? 'situation' : 'export',
            'format' => $request->input('format'),
            'params' => json_encode(['filters' => $filters->toArray(), 'counties' => $this->countiesFor($user)]),
            'status' => 'queued',
            'created_at' => time(),
        ]);
        GenerateExportJob::dispatch($id);

        return response()->json($this->present(DB::table('report_runs')->where('id', $id)->first()), 202);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->currentUser();
        $q = DB::table('report_runs')->orderByDesc('id')->limit(50);
        if ($user->role !== 'admin') {
            $q->where('user_id', $user->id);
        }
        return response()->json(['results' => $q->get()->map(function ($r) {
            return $this->present($r);
        })]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->present($this->findVisible($id)));
    }

    public function download(int $id)
    {
        $run = $this->findVisible($id);
        $path = GenerateExportJob::directory() . '/' . basename((string) $run->file_path);
        if ($run->status !== 'done' || !$run->file_path || !is_file($path)) {
            abort(404);
        }
        $type = [
            'csv' => 'text/csv; charset=UTF-8',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'pdf' => 'application/pdf',
        ][$run->format];

        return response()->download($path, $run->file_name, [
            'Content-Type' => $type,
            'Cache-Control' => 'no-store',
        ]);
    }

    private function findVisible(int $id)
    {
        $user = $this->currentUser();
        $run = DB::table('report_runs')->where('id', $id)->first();
        if (!$run || ($user->role !== 'admin' && (int) $run->user_id !== (int) $user->id)) {
            abort(404);
        }
        return $run;
    }

    /** County scope for the user: null means every county. */
    private function countiesFor($user): ?array
    {
        return RegionScope::countiesFor($user);
    }

    private function filtersFromTemplate($t): array
    {
        $status = json_decode((string) $t->status_filter, true) ?: [];
        return array_filter([
            'form_id' => $t->form_id ?: null,
            'from' => $t->date_range_start ?: null,
            'to' => $t->date_range_end ?: null,
            'status' => $status,
            'include_archived' => in_array('archived', $status, true) ?: null,
            'tag_id' => json_decode((string) $t->tags_filter, true) ?: null,
        ], function ($v) {
            return $v !== null && $v !== [];
        });
    }

    private function present($r): array
    {
        $iso = function ($t) {
            return $t ? gmdate('Y-m-d\TH:i:s\Z', (int) $t) : null;
        };
        return [
            'id' => (int) $r->id,
            'type' => $r->type,
            'format' => $r->format,
            'status' => $r->status,
            'row_count' => $r->row_count === null ? null : (int) $r->row_count,
            'error' => $r->error,
            'file_name' => $r->file_name,
            'created_at' => $iso($r->created_at),
            'finished_at' => $iso($r->finished_at),
        ];
    }
}
