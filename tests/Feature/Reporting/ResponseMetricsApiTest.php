<?php

namespace Tests\Feature\Reporting;

use Illuminate\Support\Facades\DB;
use Tests\Unit\Modules\V5\Reporting\ReportingFixtures;
use Ushahidi\Addons\Reporting\Services\ReportSettings;
use Ushahidi\Authzn\GenericUser;
use Ushahidi\Tests\TestCase;

/**
 * Needs a migrated database. Posts are real (history has a foreign key), their
 * trigger-written history is replaced by controlled rows, and everything is
 * removed in tearDown.
 */
class ResponseMetricsApiTest extends TestCase
{
    use ReportingFixtures;

    private $formId;
    private $posts = [];
    private $users = [];
    private $roles = [];
    private $oldTargets;

    protected function setUp(): void
    {
        parent::setUp();
        $this->formId = $this->makeForm('Response fixture');
        $this->oldTargets = ReportSettings::get('response_targets');
        ReportSettings::set('response_targets', ['verify_hours' => 24, 'respond_hours' => 72]);
    }

    protected function tearDown(): void
    {
        DB::table('report_post_facts')->where('form_id', $this->formId)->delete();
        DB::table('posts')->where('form_id', $this->formId)->delete();
        DB::table('forms')->where('id', $this->formId)->delete();
        DB::table('report_access_log')->whereIn('user_id', array_merge([1], $this->users))->delete();
        DB::table('report_role_regions')->whereIn('role', $this->roles)->delete();
        DB::table('users')->whereIn('id', $this->users)->delete();
        DB::table('roles_permissions')->whereIn('role', $this->roles)->delete();
        DB::table('roles')->whereIn('name', $this->roles)->delete();
        $this->oldTargets === null
            ? DB::table('report_settings')->where('key', 'response_targets')->delete()
            : ReportSettings::set('response_targets', $this->oldTargets);
        parent::tearDown();
    }

    private function admin()
    {
        $this->actingAs(new GenericUser(['id' => 1, 'role' => 'admin']), 'api');
    }

    /** A report received $hoursAgo ago with history rows [[to_value, hoursAfterReceipt, origin]]. */
    private function report(string $county, int $hoursAgo, ?string $status, array $history = []): int
    {
        $received = time() - $hoursAgo * 3600;
        $post = $this->makeReport(['form_id' => $this->formId, 'created' => $received, 'incident_status' => $status]);
        DB::table('incident_status_history')->where('post_id', $post)->delete(); // drop the trigger's rows
        foreach ($history as $h) {
            DB::table('incident_status_history')->insert([
                'post_id' => $post, 'field' => 'incident_status', 'from_value' => null, 'to_value' => $h[0],
                'changed_at' => $received + $h[1] * 3600, 'origin' => $h[2] ?? 'live',
            ]);
        }
        DB::table('report_post_facts')->insert([
            'post_id' => $post, 'form_id' => $this->formId, 'received_at' => $received, 'occurred_at' => $received,
            'county' => $county, 'district' => '', 'location_source' => 'point', 'channel' => 'web',
            'status' => 'published', 'incident_status' => $status,
        ]);
        return $post;
    }

    private function get_(array $q = [])
    {
        return $this->getJson('/api/v5/reports/response?' . http_build_query($q + ['form_id' => $this->formId]));
    }

    public function testOnlyLiveEventsAreTimed()
    {
        $this->admin();
        $this->report('Nimba', 500, 'responded', [['verified', 3], ['responded', 40]]);
        // baseline, mapping and recovered rows are never timed events
        $this->report('Nimba', 500, 'responded', [['responded', 0, 'baseline'], ['responded', 1, 'mapping'], ['verified', 2, 'recovered']]);

        $r = $this->get_()->assertStatus(200)->json();

        $this->assertSame(2, $r['overall']['reports']);
        $this->assertSame(1, $r['overall']['verified']);
        $this->assertEquals(3, $r['overall']['median_verify_hours']);
        $this->assertEquals(40, $r['overall']['median_respond_hours']);
        $this->assertEquals(100, $r['overall']['verify_within_target_percent']);
    }

    public function testFirstTimeReachedCountsAndReversalsAreIgnored()
    {
        $this->admin();
        // verified at 5h, set back, verified again at 60h; the first time counts
        $this->report('Bong', 500, 'verified', [['verified', 5], ['verification_in_progress', 20], ['verified', 60]]);
        // skipped verified: straight to responded at 30h counts for both
        $this->report('Bong', 500, 'responded', [['responded', 30]]);

        $r = $this->get_()->json();

        $this->assertSame(2, $r['overall']['verified']);
        $this->assertEquals(17.5, $r['overall']['median_verify_hours']);
        $this->assertSame(1, $r['overall']['responded']);
        $this->assertEquals(30, $r['overall']['median_respond_hours']);
    }

    public function testBacklogByCurrentStatusAndTargetsApply()
    {
        $this->admin();
        $this->report('Lofa', 2, 'unverified');
        $this->report('Lofa', 30, 'verification_in_progress');
        $this->report('Lofa', 24 * 5, 'verified', [['verified', 1]]);
        $this->report('Lofa', 24 * 5, null);

        $r = $this->get_(['by' => 'county'])->json();
        $this->assertSame(2, $r['overall']['awaiting_verification']);
        $this->assertSame(1, $r['overall']['awaiting_verification_overdue']);
        $this->assertSame(1, $r['overall']['awaiting_response']);
        $this->assertSame(1, $r['overall']['awaiting_response_overdue']);
        $this->assertSame(['lt_1d' => 1, 'd1_3' => 1, 'd3_7' => 0, 'd7_30' => 0, 'gt_30d' => 0], $r['backlog']['awaiting_verification']);
        $this->assertSame('Lofa', $r['rows'][0]['name']);
        $this->assertSame(['verify_hours' => 24, 'respond_hours' => 72], $r['targets']);
    }

    public function testRegionalScopeAndPermission()
    {
        $this->report('Nimba', 50, 'unverified');
        $this->report('Bong', 50, 'unverified');
        $this->getJson('/api/v5/reports/response')->assertStatus(401);

        $role = 'fx_role_' . uniqid();
        DB::table('roles')->insert(['name' => $role, 'display_name' => $role, 'description' => 'fixture', 'protected' => 0]);
        $this->roles[] = $role;
        $id = DB::table('users')->insertGetId(['email' => 'resp-' . uniqid() . '@example.com', 'realname' => 'R', 'password' => 'x', 'role' => $role, 'created' => time()]);
        $this->users[] = $id;
        $this->actingAs(new GenericUser(['id' => $id, 'role' => $role]), 'api');
        $this->get_()->assertStatus(403);

        DB::table('roles_permissions')->insert(['role' => $role, 'permission' => 'Access analysis']);
        DB::table('report_role_regions')->insert(['role' => $role, 'county' => 'Nimba']);
        $r = $this->get_()->assertStatus(200)->json();
        $this->assertSame(1, $r['overall']['reports']);
        $this->assertSame(['Nimba'], array_column($r['rows'], 'name'));

        $this->putJson('/api/v5/reports/response-targets', ['verify_hours' => 1, 'respond_hours' => 1])->assertStatus(403);
    }

    public function testTargetsCanBeChangedWithManageReportsAndChangeTheShare()
    {
        $this->admin();
        $this->report('Nimba', 500, 'verified', [['verified', 10]]);
        $this->assertEquals(100, $this->get_()->json('overall.verify_within_target_percent'));

        $this->putJson('/api/v5/reports/response-targets', ['verify_hours' => 5, 'respond_hours' => 48])->assertStatus(200)
            ->assertJsonPath('verify_hours', 5);
        $this->assertEquals(0, $this->get_()->json('overall.verify_within_target_percent'));
        $this->putJson('/api/v5/reports/response-targets', ['verify_hours' => 0, 'respond_hours' => 48])->assertStatus(422);
    }

    public function testCsvAndBadGrouping()
    {
        $this->admin();
        $this->report('Nimba', 50, 'unverified');
        $this->get_(['by' => 'planet'])->assertStatus(422);

        $csv = $this->get_(['format' => 'csv'])->assertStatus(200)->streamedContent();
        $lines = array_values(array_filter(explode("\n", str_replace("\xEF\xBB\xBF", '', $csv))));
        $this->assertStringStartsWith('Name,Reports,"Verified (measured)"', $lines[0]);
        $this->assertStringStartsWith('Nimba,1,0', $lines[1]);
        $this->assertStringStartsWith('All,1,0', $lines[2]);
    }
}
