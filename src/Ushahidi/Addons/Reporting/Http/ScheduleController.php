<?php

namespace Ushahidi\Addons\Reporting\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Jobs\RunScheduleSendJob;
use Ushahidi\Addons\Reporting\Services\ReportAccess;
use Ushahidi\Addons\Reporting\Services\ReportFilters;
use Ushahidi\Addons\Reporting\Services\ScheduleRunner;

/**
 * Scheduled reports.
 *
 *   GET|POST v5/reports/schedules     PUT|DELETE …/{id}
 *   POST     v5/reports/schedules/{id}/run      send the latest complete period now
 *   GET      v5/reports/schedules/{id}/sends    history
 *
 * Needs Manage reports and Access analysis. A schedule belongs to its creator
 * (whose county scope it uses); admins see all of them.
 */
class ScheduleController extends ReportsController
{
    public function index(): JsonResponse
    {
        $user = $this->requireScheduler();
        $q = DB::table('report_schedules')->orderBy('name');
        if ($user->role !== 'admin') {
            $q->where('user_id', $user->id);
        }
        return response()->json(['results' => $q->get()->map(function ($s) {
            return $this->present($s);
        })]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $this->requireScheduler();
        $id = DB::table('report_schedules')->insertGetId($this->input($request) + [
            'user_id' => $user->id, 'active_since' => time(), 'created_at' => time(), 'updated_at' => time(),
        ]);
        return response()->json($this->present($this->find($id, $user)), 201);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $user = $this->requireScheduler();
        $old = $this->find($id, $user);
        $row = $this->input($request) + ['updated_at' => time()];
        if ($row['active'] && !$old->active) {
            $row['active_since'] = time(); // resuming does not send what was missed
        }
        DB::table('report_schedules')->where('id', $old->id)->update($row);
        return response()->json($this->present($this->find($id, $user)));
    }

    public function destroy($id): JsonResponse
    {
        $schedule = $this->find($id, $this->requireScheduler());
        DB::table('report_schedule_sends')->where('schedule_id', $schedule->id)->delete();
        DB::table('report_schedules')->where('id', $schedule->id)->delete();
        return response()->json(['deleted' => (int) $schedule->id]);
    }

    public function run($id): JsonResponse
    {
        $user = $this->requireScheduler();
        $schedule = $this->find($id, $user);
        list(, $from, $to) = ScheduleRunner::period($schedule->frequency, time());
        $sendId = (new ScheduleRunner(new ReportAccess()))
            ->createSend((int) $schedule->id, 'manual-' . bin2hex(random_bytes(8)), $from, $to, time());
        RunScheduleSendJob::dispatch($sendId);
        (new ReportAccess())->log($user->id, 'schedule:run', ['schedule' => (int) $schedule->id], null);

        return response()->json(['send_id' => $sendId], 202);
    }

    public function sends($id): JsonResponse
    {
        $schedule = $this->find($id, $this->requireScheduler());
        $rows = DB::table('report_schedule_sends')->where('schedule_id', $schedule->id)
            ->orderByDesc('id')->limit(30)->get();
        return response()->json(['results' => $rows->map(function ($s) {
            $results = json_decode((string) $s->results, true) ?: [];
            return [
                'id' => (int) $s->id,
                'manual' => strpos($s->period_key, 'manual-') === 0,
                'period_from' => (int) $s->period_from,
                'period_to' => (int) $s->period_to,
                'status' => $s->status,
                'attempts' => (int) $s->attempts,
                'error' => $s->error,
                'created_at' => (int) $s->created_at,
                'recipients' => array_map(function ($address) use ($results) {
                    return ['address' => $address] + $results[$address];
                }, array_keys($results)),
            ];
        })]);
    }

    private function requireScheduler()
    {
        $this->requireAccessAnalysis();
        return $this->requireManageReports();
    }

    private function find($id, $user)
    {
        $schedule = DB::table('report_schedules')->where('id', (int) $id)->first();
        if (!$schedule || ($user->role !== 'admin' && (int) $schedule->user_id !== (int) $user->id)) {
            abort(404);
        }
        return $schedule;
    }

    private function input(Request $request): array
    {
        $in = $this->check($request, [
            'name' => 'required|string|max:150',
            'frequency' => 'required|in:weekly,monthly',
            'hour' => 'required|integer|min:0|max:23',
            'format' => 'required|in:pdf,xlsx,csv',
            'filters' => 'nullable|array',
            'recipients' => 'required|array|min:1|max:20',
            'recipients.*' => 'required|email|max:150',
            'active' => 'required|boolean',
        ]);
        try {
            $filters = ReportFilters::fromArray($in['filters'] ?? [])->toArray();
        } catch (\InvalidArgumentException $e) {
            abort(422, $e->getMessage());
        }
        unset($filters['from'], $filters['to']); // the schedule sets the period

        return [
            'name' => $in['name'],
            'frequency' => $in['frequency'],
            'hour' => (int) $in['hour'],
            'format' => $in['format'],
            'filters' => json_encode((object) $filters),
            'recipients' => json_encode(array_values(array_unique($in['recipients']))),
            'active' => (int) (bool) $in['active'],
        ];
    }

    private function present($s): array
    {
        return [
            'id' => (int) $s->id, 'name' => $s->name, 'frequency' => $s->frequency, 'hour' => (int) $s->hour,
            'format' => $s->format, 'filters' => (object) (json_decode($s->filters, true) ?: []),
            'recipients' => json_decode($s->recipients, true), 'active' => (bool) $s->active,
            'user_id' => (int) $s->user_id,
        ];
    }
}
