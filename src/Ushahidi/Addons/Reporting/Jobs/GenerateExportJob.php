<?php

namespace Ushahidi\Addons\Reporting\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Export\CellSafety;
use Ushahidi\Addons\Reporting\Export\SituationPdf;
use Ushahidi\Addons\Reporting\Export\XlsxWriter;
use Ushahidi\Addons\Reporting\Services\ReportAccess;
use Ushahidi\Addons\Reporting\Services\ReportFilters;
use Ushahidi\Addons\Reporting\Services\SituationReport;

/**
 * Writes one export (CSV or XLSX) or situation report (PDF) for a row of report_runs.
 *
 * The filters and the county scope were fixed when the run was requested
 * (report_runs.params), so a later change to the user's role does not change
 * what an already-queued export contains. Files go under storage/app/reports,
 * which is not served by the web server.
 */
class GenerateExportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 1;
    public $timeout = 900;

    private $runId;

    public function __construct(int $runId)
    {
        $this->runId = $runId;
    }

    public static function directory(): string
    {
        return storage_path('app/reports');
    }

    public function handle(ReportAccess $access)
    {
        $run = DB::table('report_runs')->where('id', $this->runId)->first();
        if (!$run || $run->status !== 'queued') {
            return;
        }
        DB::table('report_runs')->where('id', $run->id)->update(['status' => 'running', 'started_at' => time()]);

        $params = json_decode($run->params, true) ?: [];
        $filters = ReportFilters::fromArray($params['filters'] ?? []);
        $counties = array_key_exists('counties', $params) ? $params['counties'] : null;

        $dir = self::directory();
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create $dir");
        }
        if (!is_writable($dir)) {
            throw new \RuntimeException("$dir is not writable");
        }
        $relative = $run->id . '-' . bin2hex(random_bytes(8)) . '.' . $run->format;
        $final = $dir . '/' . $relative;
        $partial = $final . '.part';

        $headers = array_keys(ReportAccess::EXPORT_COLUMNS);
        $name = 'reports-' . gmdate('Ymd-His');
        if ($run->format === 'pdf') {
            $report = (new SituationReport($access))->gather($filters, $counties);
            SituationPdf::write($report, $partial);
            $rows = $report['summary']['current'];
            $name = 'situation-report-' . gmdate('Ymd', $report['period']['from'])
                . '-' . gmdate('Ymd', $report['period']['to']);
        } elseif ($run->format === 'xlsx') {
            $writer = new XlsxWriter($partial);
            $writer->addRow($headers, true);
            $rows = $access->eachExportRow($filters, $counties, function ($row) use ($writer) {
                $writer->addRow(array_map([CellSafety::class, 'clean'], $this->typed($row)));
            });
            $writer->close();
        } else {
            $out = fopen($partial, 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 byte order mark so Excel reads accents correctly
            fputcsv($out, $headers);
            $rows = $access->eachExportRow($filters, $counties, function ($row) use ($out) {
                fputcsv($out, array_map([CellSafety::class, 'clean'], array_values($row)));
            });
            fclose($out);
        }
        rename($partial, $final);

        DB::table('report_runs')->where('id', $run->id)->update([
            'status' => 'done',
            'file_path' => $relative,
            'file_name' => $name . '.' . $run->format,
            'row_count' => $rows,
            'finished_at' => time(),
        ]);
        $access->log($run->user_id, 'export', ['run' => (int) $run->id, 'format' => $run->format] + $params, $rows);
    }

    public function failed(\Throwable $e)
    {
        DB::table('report_runs')->where('id', $this->runId)->update([
            'status' => 'failed',
            'error' => substr($e->getMessage(), 0, 1000),
            'finished_at' => time(),
        ]);
        \Log::error("Reporting export {$this->runId} failed: " . $e->getMessage());
    }

    /** Spreadsheet cells: ids as numbers, the rest as text. */
    private function typed(array $row): array
    {
        $row['post_id'] = (int) $row['post_id'];
        return array_values($row);
    }
}
