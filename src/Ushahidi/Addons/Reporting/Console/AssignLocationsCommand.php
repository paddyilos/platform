<?php

namespace Ushahidi\Addons\Reporting\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Geo\LocationResolver;

/**
 * Fills posts.mgmt_lev_1/2 for reports that have neither, from their map
 * point. Existing values are never overwritten, so the Analysis pages and
 * anything else reading mgmt_lev_* keep showing what they showed; the
 * reporting tables carry the resolved place separately (see FactsBuilder).
 *
 * Writes with the query builder, so no model events fire and `updated` is
 * left alone. Dry run unless --apply is given.
 */
class AssignLocationsCommand extends Command
{
    protected $signature = 'reporting:assign-locations {--apply : write the changes}';

    protected $description = 'Fill empty county/district on reports from their map point';

    public function handle()
    {
        $apply = (bool) $this->option('apply');

        $candidates = DB::select(
            "SELECT p.id, ST_Y(pt.value) AS lat, ST_X(pt.value) AS lng
             FROM posts p
             JOIN post_point pt ON pt.id = (SELECT MIN(id) FROM post_point WHERE post_id = p.id)
             WHERE p.type = 'report' AND p.parent_id IS NULL
               AND IFNULL(TRIM(p.mgmt_lev_1), '') = '' AND IFNULL(TRIM(p.mgmt_lev_2), '') = ''"
        );

        $assigned = 0;
        $outside = 0;
        foreach ($candidates as $c) {
            $r = LocationResolver::resolve('', '', $c->lat, $c->lng);
            if ($r['source'] !== LocationResolver::POINT) {
                $outside++;
                continue;
            }
            if ($apply) {
                DB::table('posts')->where('id', $c->id)->update([
                    'mgmt_lev_1' => $r['county'],
                    'mgmt_lev_2' => $r['district'],
                ]);
            }
            $assigned++;
        }

        $this->info(($apply ? 'Applied' : 'Dry run') . ': ' . count($candidates)
            . " reports have a point and no county/district; $assigned "
            . ($apply ? 'filled' : 'would be filled') . ", $outside point(s) fall outside every district.");
        if (!$apply) {
            $this->line('Rerun with --apply to write.');
        }
        return 0;
    }
}
