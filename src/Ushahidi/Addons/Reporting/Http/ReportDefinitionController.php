<?php

namespace Ushahidi\Addons\Reporting\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Ushahidi\Addons\Reporting\Services\ReportFilters;

/**
 * Saved report definitions: a report type, its filters and options.
 *
 *   GET    v5/reports/definitions         Access analysis
 *   GET    v5/reports/definitions/{id}    Access analysis
 *   POST   v5/reports/definitions         Manage reports
 *   PUT    v5/reports/definitions/{id}    Manage reports
 *   DELETE v5/reports/definitions/{id}    Manage reports
 *
 * A definition stores no data. Opening it applies the viewer's own regional
 * scope, not the creator's.
 */
class ReportDefinitionController extends ReportsController
{
    const TYPES = ['place', 'category', 'channel', 'status', 'compare'];

    public function index(): JsonResponse
    {
        $this->requireAccessAnalysis();
        return response()->json(['results' => DB::table('report_definitions')->orderBy('name')->get()
            ->map(function ($r) {
                return $this->present($r);
            })->all()]);
    }

    public function show(int $id): JsonResponse
    {
        $this->requireAccessAnalysis();
        return response()->json($this->present($this->find($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->requireManageReports();
        $row = $this->validated($request) + ['created_by' => $user->id, 'created_at' => time(), 'updated_at' => time()];
        $id = DB::table('report_definitions')->insertGetId($row);
        return response()->json($this->present(DB::table('report_definitions')->find($id)), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $this->requireManageReports();
        $this->find($id);
        DB::table('report_definitions')->where('id', $id)->update($this->validated($request) + ['updated_at' => time()]);
        return response()->json($this->present(DB::table('report_definitions')->find($id)));
    }

    public function destroy(int $id): JsonResponse
    {
        $this->requireManageReports();
        $this->find($id);
        DB::table('report_definitions')->where('id', $id)->delete();
        return response()->json(['deleted' => $id]);
    }

    private function find(int $id)
    {
        $row = DB::table('report_definitions')->find($id);
        if (!$row) {
            abort(404);
        }
        return $row;
    }

    private function validated(Request $request): array
    {
        $this->check($request, [
            'name' => 'required|string|max:150',
            'type' => 'required|in:' . implode(',', self::TYPES),
            'filters' => 'nullable|array',
            'options' => 'nullable|array',
        ]);
        try {
            $filters = ReportFilters::fromArray((array) $request->input('filters', []))->toArray();
        } catch (InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }
        return [
            'name' => trim($request->input('name')),
            'type' => $request->input('type'),
            'filters' => json_encode((object) $filters),
            'options' => json_encode((object) (array) $request->input('options', [])),
        ];
    }

    private function present($r): array
    {
        return [
            'id' => (int) $r->id,
            'name' => $r->name,
            'type' => $r->type,
            'filters' => json_decode($r->filters) ?: (object) [],
            'options' => json_decode((string) $r->options) ?: (object) [],
            'created_by' => $r->created_by === null ? null : (int) $r->created_by,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $r->created_at),
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $r->updated_at),
        ];
    }
}
