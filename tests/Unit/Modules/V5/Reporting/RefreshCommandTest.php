<?php

namespace Tests\Unit\Modules\V5\Reporting;

use Illuminate\Support\Facades\DB;
use Ushahidi\Addons\Reporting\Services\Freshness;
use Ushahidi\Addons\Reporting\Services\ReportSettings;
use Ushahidi\Tests\TestCase;

/**
 * The swap uses RENAME TABLE (DDL), so these tests cannot sit in a rolled-back
 * transaction; they delete what they create.
 */
class RefreshCommandTest extends TestCase
{
    use ReportingFixtures;

    private $formId;
    private $posts = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->formId = $this->makeForm('Refresh fixture');
        ReportSettings::set('imported_form_ids', []);
        ReportSettings::set('location_precedence', 'point');
    }

    protected function tearDown(): void
    {
        DB::table('posts')->whereIn('id', $this->posts)->delete();
        DB::table('forms')->where('id', $this->formId)->delete();
        DB::select('SELECT RELEASE_LOCK(?)', ['reporting_refresh']);
        parent::tearDown();
    }

    private function report(array $attrs = []): int
    {
        return $this->posts[] = $this->makeReport(array_merge(['form_id' => $this->formId], $attrs));
    }

    public function testRefreshBuildsTablesLogsAndSecondRunDoesNotDuplicate()
    {
        $a = $this->report();
        $b = $this->report(['status' => 'draft']);

        $this->artisan('reporting:refresh')->assertExitCode(0);
        $first = DB::table('report_post_facts')->count();
        $this->artisan('reporting:refresh')->assertExitCode(0);

        $this->assertSame($first, DB::table('report_post_facts')->count());
        $this->assertSame(DB::table('posts')->where('type', 'report')->whereNull('parent_id')->count(), $first);
        $this->assertNotNull(DB::table('report_post_facts')->where('post_id', $a)->first());
        $log = DB::table('report_refresh_log')->orderByDesc('id')->first();
        $this->assertSame('ok', $log->status);
        $this->assertSame($first, (int) $log->report_rows);
        $this->assertGreaterThanOrEqual(time() - 5, Freshness::asOf());
        // no leftovers from the swap
        $this->assertSame([], DB::select("SHOW TABLES LIKE 'report_post_facts_%'"));
    }

    public function testEditsAndDeletesAppearAfterTheNextRefresh()
    {
        $id = $this->report(['status' => 'draft']);
        $gone = $this->report();
        $this->artisan('reporting:refresh')->assertExitCode(0);
        $this->assertSame('draft', DB::table('report_post_facts')->where('post_id', $id)->value('status'));

        DB::table('posts')->where('id', $id)->update(['status' => 'published', 'incident_status' => 'verified']);
        DB::table('posts')->where('id', $gone)->delete();
        $this->artisan('reporting:refresh')->assertExitCode(0);

        $row = DB::table('report_post_facts')->where('post_id', $id)->first();
        $this->assertSame(['published', 'verified'], [$row->status, $row->incident_status]);
        $this->assertNull(DB::table('report_post_facts')->where('post_id', $gone)->first());
    }

    public function testSkipsWhenAnotherRefreshHoldsTheLock()
    {
        config(['database.connections.other' => config('database.connections.' . config('database.default'))]);
        $other = DB::connection('other');
        $other->select('SELECT GET_LOCK(?, 0)', ['reporting_refresh']);
        $before = DB::table('report_refresh_log')->count();

        $this->artisan('reporting:refresh')
            ->expectsOutput('Another refresh is running; skipping.')
            ->assertExitCode(0);

        $this->assertSame($before, DB::table('report_refresh_log')->count());
        $other->select('SELECT RELEASE_LOCK(?)', ['reporting_refresh']);
    }

    public function testAFailedBuildKeepsTheOldTablesAndLogsTheFailure()
    {
        $id = $this->report();
        $this->artisan('reporting:refresh')->assertExitCode(0);
        $rows = DB::table('report_post_facts')->count();

        // make the build fail: a setting that is not valid for the resolver is harmless, so
        // break the SQL instead by renaming a table the builder reads
        DB::statement('RENAME TABLE messages TO messages_tmp_off');
        try {
            $this->artisan('reporting:refresh')->assertExitCode(1);
        } finally {
            DB::statement('RENAME TABLE messages_tmp_off TO messages');
        }

        $this->assertSame($rows, DB::table('report_post_facts')->count());
        $this->assertNotNull(DB::table('report_post_facts')->where('post_id', $id)->first());
        $this->assertSame('failed', DB::table('report_refresh_log')->orderByDesc('id')->value('status'));
        $this->assertSame([], DB::select("SHOW TABLES LIKE 'report_post_facts_%'"));
    }
}
