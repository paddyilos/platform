<?php

namespace Ushahidi\Addons\Reporting\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The single place report data is read.
 *
 *  - Reads happen on the `reporting_ro` connection (a database user with
 *    SELECT only, when DB_REPORTING_USERNAME is set), so a faulty report cannot
 *    write.
 *  - Only the flat reporting tables are queried, which hold no title, content,
 *    author or contact data; EXPORT_COLUMNS is the complete list of columns a
 *    download can contain.
 *  - Archived reports are excluded unless the filter asks for them.
 *  - Regional scoping is applied by passing $counties (null = all counties).
 *  - Access is written to report_access_log.
 */
class ReportAccess
{
    /** Header => SQL expression, in output order. The whole export vocabulary. */
    const EXPORT_COLUMNS = [
        'post_id' => 'f.post_id',
        'survey' => 'fm.name',
        'received_at' => 'f.received_at',
        'occurred_at' => 'f.occurred_at',
        'county' => 'f.county',
        'district' => 'f.district',
        'location_source' => 'f.location_source',
        'channel' => 'f.channel',
        'status' => 'f.status',
        'incident_status' => 'f.incident_status',
        'categories' => "(SELECT GROUP_CONCAT(t.tag ORDER BY t.tag SEPARATOR '; ')
                          FROM report_post_categories c JOIN tags t ON t.id = c.tag_id
                          WHERE c.post_id = f.post_id)",
    ];

    private static $warned = false;

    public function connection(): Connection
    {
        if (!config('database.connections.reporting_ro.username_is_read_only') && !self::$warned) {
            self::$warned = true;
            \Log::warning('Reporting: DB_REPORTING_USERNAME is not set; reads use the main database user.');
        }
        return DB::connection('reporting_ro');
    }

    /**
     * Filtered reports. Pass $counties from the user's region scope; reports
     * not placed in a county are hidden from a scoped user.
     */
    public function query(ReportFilters $f, ?array $counties = null): Builder
    {
        $q = $this->connection()->table('report_post_facts as f');

        if (!$f->includeArchived) {
            $q->where('f.status', '<>', 'archived');
        }
        if ($f->from !== null) {
            $q->where('f.occurred_at', '>=', $f->from);
        }
        if ($f->to !== null) {
            $q->where('f.occurred_at', '<=', $f->to);
        }
        foreach ([
            'county' => $f->county, 'district' => $f->district, 'channel' => $f->channel,
            'status' => $f->status, 'incident_status' => $f->incidentStatus, 'form_id' => $f->formId,
        ] as $column => $values) {
            if ($values) {
                $q->whereIn("f.$column", $values);
            }
        }
        if ($f->tagId) {
            $q->whereExists(function ($sub) use ($f) {
                $sub->selectRaw('1')->from('report_post_categories as c')
                    ->whereColumn('c.post_id', 'f.post_id')->whereIn('c.tag_id', $f->tagId);
            });
        }
        if ($counties !== null) {
            $q->whereIn('f.county', $counties ?: ['']);
            if (!$counties) {
                $q->whereRaw('1 = 0');
            }
        }

        return $q;
    }

    /**
     * Stream the export rows, 1,000 at a time, calling $each(array $row) with
     * the EXPORT_COLUMNS keys (timestamps as ISO 8601 UTC). Returns the row count.
     */
    public function eachExportRow(ReportFilters $f, ?array $counties, callable $each): int
    {
        $select = [];
        foreach (self::EXPORT_COLUMNS as $header => $expr) {
            $select[] = DB::raw("$expr AS `$header`");
        }
        $count = 0;
        $lastId = 0;
        do {
            $rows = $this->query($f, $counties)
                ->leftJoin('forms as fm', 'fm.id', '=', 'f.form_id')
                ->where('f.post_id', '>', $lastId)
                ->orderBy('f.post_id')->limit(1000)->select($select)->get();
            foreach ($rows as $row) {
                $row = (array) $row;
                $lastId = $row['post_id'];
                foreach (['received_at', 'occurred_at'] as $k) {
                    $row[$k] = gmdate('Y-m-d\TH:i:s\Z', (int) $row[$k]);
                }
                $each($row);
                $count++;
            }
        } while (count($rows) === 1000);

        return $count;
    }

    public function log(?int $userId, string $action, array $params, ?int $rows): void
    {
        DB::table('report_access_log')->insert([
            'user_id' => $userId,
            'action' => $action,
            'params' => json_encode($params),
            'row_count' => $rows,
            'created' => time(),
        ]);
    }
}
