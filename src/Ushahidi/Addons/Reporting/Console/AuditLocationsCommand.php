<?php

namespace Ushahidi\Addons\Reporting\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Geo\Boundaries;
use Ushahidi\Addons\Reporting\Geo\LocationResolver;

/**
 * Compares the county/district stored on each report with the one its map
 * point falls in. Read-only. Output carries ids and place names only.
 */
class AuditLocationsCommand extends Command
{
    protected $signature = 'reporting:audit-locations {--csv= : write the disagreements to this CSV file}';

    protected $description = 'Compare recorded county/district with the map point for every report';

    public function handle()
    {
        $points = $this->firstPoints();
        $counts = [
            'agree' => 0,
            'county_differs' => 0,
            'district_differs' => 0,
            'recorded_only' => 0,   // no usable point; recorded value used
            'point_only' => 0,      // point resolves; nothing (valid) recorded
            'unplaced' => 0,
            'recorded_not_a_known_name' => 0,
        ];
        $byCounty = [];
        $rows = [];

        DB::table('posts')
            ->where('type', 'report')->whereNull('parent_id')
            ->select('id', 'mgmt_lev_1', 'mgmt_lev_2')
            ->orderBy('id')
            ->chunk(1000, function ($posts) use ($points, &$counts, &$byCounty, &$rows) {
                foreach ($posts as $post) {
                    $point = $points[$post->id] ?? null;
                    $r = LocationResolver::resolve(
                        $post->mgmt_lev_1,
                        $post->mgmt_lev_2,
                        $point ? $point[0] : null,
                        $point ? $point[1] : null
                    );

                    $hasRecorded = trim((string) $post->mgmt_lev_1) !== '' || trim((string) $post->mgmt_lev_2) !== '';
                    if ($hasRecorded && $r['recorded_county'] === '' && $r['recorded_district'] === '') {
                        $counts['recorded_not_a_known_name']++;
                    }

                    if ($r['source'] === LocationResolver::NONE) {
                        $counts['unplaced']++;
                    } elseif ($r['source'] === LocationResolver::RECORDED) {
                        $counts['recorded_only']++;
                    } elseif ($r['recorded_county'] === '' && $r['recorded_district'] === '') {
                        $counts['point_only']++;
                    } elseif ($r['recorded_county'] !== $r['county']) {
                        $counts['county_differs']++;
                        $rows[] = [$post->id, 'county', $post->mgmt_lev_1, $post->mgmt_lev_2, $r['county'], $r['district']];
                    } elseif ($r['recorded_district'] !== $r['district']) {
                        $counts['district_differs']++;
                        $rows[] = [$post->id, 'district', $post->mgmt_lev_1, $post->mgmt_lev_2, $r['county'], $r['district']];
                    } else {
                        $counts['agree']++;
                    }

                    $key = $r['county'] !== '' ? $r['county'] : '(unplaced)';
                    $byCounty[$key] = ($byCounty[$key] ?? 0) + 1;
                }
            });

        $this->info('Reports: ' . array_sum(array_map('intval', array_slice($counts, 0, 6))));
        foreach ($counts as $label => $n) {
            $this->line(sprintf('  %-28s %6d', str_replace('_', ' ', $label), $n));
        }
        ksort($byCounty);
        $this->info('Counted under (point first):');
        foreach ($byCounty as $county => $n) {
            $this->line(sprintf('  %-28s %6d', $county, $n));
        }

        if ($path = $this->option('csv')) {
            $out = fopen($path, 'w');
            fputcsv($out, ['post_id', 'differs', 'recorded_county', 'recorded_district', 'point_county', 'point_district']);
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
            $this->info(count($rows) . " disagreements written to $path");
        }

        return 0;
    }

    /** First point (lowest id) per post: [lat, lng]. */
    private function firstPoints(): array
    {
        $points = [];
        $sql = 'SELECT p.post_id, ST_Y(p.value) AS lat, ST_X(p.value) AS lng
                FROM post_point p
                JOIN (SELECT MIN(id) AS id FROM post_point GROUP BY post_id) f ON f.id = p.id';
        foreach (DB::select($sql) as $row) {
            if ($row->lat !== null && $row->lng !== null) {
                $points[$row->post_id] = [(float) $row->lat, (float) $row->lng];
            }
        }
        return $points;
    }
}
