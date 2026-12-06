<?php

namespace Ushahidi\Addons\Reporting\Services;

use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Geo\LocationResolver;

/**
 * Builds the flat reporting tables from `posts`.
 *
 * One row per report (posts.type = 'report', not a child of another post).
 * Archived reports are kept with their status; report queries filter them out
 * by default. No title, content, author or contact data is copied.
 *
 * Channel: 'sms' when an SMS message is linked to the report; otherwise
 * 'imported' when the report's survey is in the `imported_form_ids` setting
 * (the 2018-2022 historical survey); otherwise 'web'.
 */
class FactsBuilder
{
    const CHUNK = 1000;

    /**
     * Fill two empty tables with the current data.
     *
     * @return array{reports: int, categories: int}
     */
    public function build(string $factsTable = 'report_post_facts', string $categoriesTable = 'report_post_categories'): array
    {
        $importedForms = array_map('intval', (array) ReportSettings::get('imported_form_ids', []));
        $precedence = ReportSettings::get('location_precedence', LocationResolver::POINT);
        $reports = 0;
        $lastId = 0;

        do {
            $rows = DB::select(
                "SELECT p.id, p.form_id, p.created, p.post_date, p.status, p.incident_status,
                        p.mgmt_lev_1, p.mgmt_lev_2,
                        EXISTS (SELECT 1 FROM messages m WHERE m.post_id = p.id AND m.type = 'sms') AS has_sms,
                        ST_Y(pt.value) AS lat, ST_X(pt.value) AS lng
                 FROM posts p
                 LEFT JOIN post_point pt ON pt.id = (SELECT MIN(id) FROM post_point WHERE post_id = p.id)
                 WHERE p.type = 'report' AND p.parent_id IS NULL AND p.id > ?
                 ORDER BY p.id
                 LIMIT " . self::CHUNK,
                [$lastId]
            );

            $batch = [];
            foreach ($rows as $row) {
                $lastId = $row->id;
                $place = LocationResolver::resolve(
                    $row->mgmt_lev_1,
                    $row->mgmt_lev_2,
                    $row->lat,
                    $row->lng,
                    $precedence
                );
                $received = (int) $row->created;
                $batch[] = [
                    'post_id' => $row->id,
                    'form_id' => $row->form_id,
                    'received_at' => $received,
                    'occurred_at' => $this->occurredAt($row->post_date, $received),
                    'county' => $place['county'],
                    'district' => $place['district'],
                    'location_source' => $place['source'],
                    'recorded_county' => $place['recorded_county'],
                    'recorded_district' => $place['recorded_district'],
                    'channel' => $this->channel((bool) $row->has_sms, $row->form_id, $importedForms),
                    'status' => $row->status,
                    'incident_status' => $row->incident_status,
                ];
            }
            if ($batch) {
                DB::table($factsTable)->insert($batch);
                $reports += count($batch);
            }
        } while (count($rows) === self::CHUNK);

        DB::statement(
            "INSERT INTO `$categoriesTable` (post_id, tag_id)
             SELECT DISTINCT pt.post_id, pt.tag_id
             FROM posts_tags pt
             JOIN `$factsTable` f ON f.post_id = pt.post_id"
        );
        $categories = (int) DB::table($categoriesTable)->count();

        return ['reports' => $reports, 'categories' => $categories];
    }

    private function channel(bool $hasSms, $formId, array $importedForms): string
    {
        if ($hasSms) {
            return 'sms';
        }
        if ($formId !== null && in_array((int) $formId, $importedForms, true)) {
            return 'imported';
        }
        return 'web';
    }

    private function occurredAt($postDate, int $received): int
    {
        if (!$postDate || strpos((string) $postDate, '0000') === 0) {
            return $received;
        }
        $t = strtotime($postDate . ' UTC');
        return $t === false ? $received : $t;
    }
}
