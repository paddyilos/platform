<?php

namespace Ushahidi\Addons\Reporting\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Services\FactsBuilder;

/**
 * Rebuilds report_post_facts and report_post_categories from `posts`.
 *
 * Full and idempotent: new tables are built beside the live ones and swapped
 * in with a single RENAME TABLE, so readers never see a half-built table.
 * Guarded by a database lock so overlapping cron runs do nothing. The last
 * successful row in report_refresh_log is the reports' "as of" time.
 */
class RefreshCommand extends Command
{
    const LOCK = 'reporting_refresh';

    protected $signature = 'reporting:refresh';

    protected $description = 'Rebuild the reporting tables from posts';

    public function handle()
    {
        $got = DB::selectOne('SELECT GET_LOCK(?, 0) AS got', [self::LOCK])->got;
        if ((int) $got !== 1) {
            $this->line('Another refresh is running; skipping.');
            return 0;
        }

        $started = microtime(true);
        $logId = DB::table('report_refresh_log')->insertGetId([
            'started_at' => time(),
            'status' => 'running',
        ]);

        try {
            $this->dropNext();
            DB::statement('CREATE TABLE report_post_facts_next LIKE report_post_facts');
            DB::statement('CREATE TABLE report_post_categories_next LIKE report_post_categories');

            $counts = (new FactsBuilder())->build('report_post_facts_next', 'report_post_categories_next');

            DB::statement(
                'RENAME TABLE report_post_facts TO report_post_facts_old, report_post_facts_next TO report_post_facts,'
                . ' report_post_categories TO report_post_categories_old,'
                . ' report_post_categories_next TO report_post_categories'
            );
            DB::statement('DROP TABLE IF EXISTS report_post_facts_old, report_post_categories_old');

            DB::table('report_refresh_log')->where('id', $logId)->update([
                'finished_at' => time(),
                'status' => 'ok',
                'report_rows' => $counts['reports'],
                'category_rows' => $counts['categories'],
            ]);
            $this->info(sprintf(
                'Refreshed: %d reports, %d category links in %.1fs',
                $counts['reports'],
                $counts['categories'],
                microtime(true) - $started
            ));
            $exit = 0;
        } catch (\Throwable $e) {
            $this->dropNext();
            DB::table('report_refresh_log')->where('id', $logId)->update([
                'finished_at' => time(),
                'status' => 'failed',
                'error' => substr($e->getMessage(), 0, 2000),
            ]);
            \Log::error('Reporting refresh failed: ' . $e->getMessage());
            $this->error('Refresh failed: ' . $e->getMessage());
            $exit = 1;
        } finally {
            DB::select('SELECT RELEASE_LOCK(?)', [self::LOCK]);
        }

        return $exit;
    }

    private function dropNext(): void
    {
        DB::statement('DROP TABLE IF EXISTS report_post_facts_next, report_post_categories_next');
    }
}
