<?php

namespace Tests\Feature\Reporting;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Unit\Modules\V5\Reporting\ReportingFixtures;
use Ushahidi\Addons\Reporting\Services\ReportQueries;
use Ushahidi\Authzn\GenericUser;
use Ushahidi\Tests\TestCase;

/**
 * Needs a migrated database (ushahidi_test, see REPORTING.md). Report data is
 * read on a second connection, so rows are committed: facts are inserted
 * directly under a fixture survey id and removed in tearDown.
 */
class StandardReportsApiTest extends TestCase
{
    use ReportingFixtures;

    const FORM = 987001;

    private $nextId = 9100000;
    private $tags = [];
    private $users = [];
    private $roles = [];

    protected function tearDown(): void
    {
        $ids = DB::table('report_post_facts')->where('form_id', self::FORM)->pluck('post_id');
        DB::table('report_post_categories')->whereIn('post_id', $ids)->delete();
        DB::table('report_post_facts')->where('form_id', self::FORM)->delete();
        DB::table('tags')->whereIn('id', $this->tags)->delete();
        DB::table('report_definitions')->where('name', 'like', 'fx %')->delete();
        DB::table('report_access_log')->whereIn('user_id', array_merge([1], $this->users))->delete();
        DB::table('report_role_regions')->whereIn('role', $this->roles)->delete();
        DB::table('users')->whereIn('id', $this->users)->delete();
        DB::table('roles_permissions')->whereIn('role', $this->roles)->delete();
        DB::table('roles')->whereIn('name', $this->roles)->delete();
        parent::tearDown();
    }

    private function admin()
    {
        $this->actingAs(new GenericUser(['id' => 1, 'role' => 'admin']), 'api');
    }

    private function user(array $permissions, array $counties = []): int
    {
        $role = 'fx_role_' . uniqid();
        DB::table('roles')->insert(['name' => $role, 'display_name' => $role, 'description' => 'fixture', 'protected' => 0]);
        $this->roles[] = $role;
        foreach ($permissions as $p) {
            DB::table('roles_permissions')->insert(['role' => $role, 'permission' => $p]);
        }
        foreach ($counties as $c) {
            DB::table('report_role_regions')->insert(['role' => $role, 'county' => $c]);
        }
        $id = DB::table('users')->insertGetId([
            'email' => 'std-test-' . uniqid() . '@example.com', 'realname' => 'Std Test',
            'password' => 'x', 'role' => $role, 'created' => time(),
        ]);
        $this->users[] = $id;
        $this->actingAs(new GenericUser(['id' => $id, 'role' => $role]), 'api');
        return $id;
    }

    private function fact(array $a = []): int
    {
        $id = $this->nextId++;
        DB::table('report_post_facts')->insert(array_merge([
            'post_id' => $id, 'form_id' => self::FORM, 'received_at' => strtotime('2026-03-10 12:00 UTC'),
            'occurred_at' => strtotime('2026-03-10 12:00 UTC'), 'county' => 'Montserrado', 'district' => 'Greater Monrovia',
            'location_source' => 'point', 'channel' => 'web', 'status' => 'published', 'incident_status' => null,
        ], $a));
        return $id;
    }

    private function category(int $postId, int $tagId): void
    {
        DB::table('report_post_categories')->insert(['post_id' => $postId, 'tag_id' => $tagId]);
    }

    private function tag(string $name): int
    {
        return $this->tags[] = $this->makeTag($name);
    }

    private function get_(string $path, array $q = [])
    {
        return $this->getJson('/api/v5/reports/' . $path . '?' . http_build_query($q + ['form_id' => self::FORM]));
    }

    public function testNeedsLoginAndAccessAnalysis()
    {
        $this->getJson('/api/v5/reports/standard/place')->assertStatus(401);
        $this->user([]);
        $this->get_('standard/place')->assertStatus(403);
        $this->get_('filter-options')->assertStatus(403);
    }

    public function testPlaceReportMatchesDirectCountsAndShowsUnplaced()
    {
        $this->admin();
        $this->fact();
        $this->fact();
        $this->fact(['county' => 'Nimba', 'district' => 'Sanniquellie']);
        $this->fact(['county' => '', 'district' => '', 'location_source' => 'none']);
        $this->fact(['status' => 'archived']); // left out by default

        $r = $this->get_('standard/place', ['level' => 'county'])->assertStatus(200)->json();

        $this->assertSame(4, $r['total']);
        $this->assertSame(1, $r['unplaced']);
        $this->assertSame([['name' => 'Montserrado', 'reports' => 2], ['name' => 'Nimba', 'reports' => 1]], $r['rows']);
        $this->assertSame(
            DB::table('report_post_facts')->where('form_id', self::FORM)->where('status', '<>', 'archived')->count(),
            $r['total']
        );

        $d = $this->get_('standard/place', ['level' => 'district'])->json();
        $this->assertSame('Greater Monrovia', $d['rows'][0]['name']);
        $this->assertSame(2, $d['rows'][0]['reports']);
        $this->assertSame(1, $d['unplaced']);

        $this->get_('standard/place', ['level' => 'planet'])->assertStatus(422);
    }

    public function testFiltersApply()
    {
        $this->admin();
        $this->fact(['channel' => 'sms']);
        $this->fact(['channel' => 'web', 'county' => 'Nimba']);

        $this->assertSame(1, $this->get_('standard/channel', ['channel' => 'sms'])->json('total'));
        $this->assertSame(1, $this->get_('standard/channel', ['county' => 'Nimba'])->json('total'));
        $this->get_('standard/channel', ['channel' => 'pigeon'])->assertStatus(422);
        $this->get_('standard/channel', ['from' => 'not a date'])->assertStatus(422);
    }

    public function testCategoryReportCountsEachCategoryAndTheUncategorised()
    {
        $this->admin();
        $a = $this->tag('Flood');
        $b = $this->tag('Fire');
        $one = $this->fact();
        $two = $this->fact();
        $this->fact();
        $this->category($one, $a);
        $this->category($one, $b);
        $this->category($two, $a);

        $r = $this->get_('standard/category')->assertStatus(200)->json();

        $this->assertSame(3, $r['total']);
        $this->assertSame(1, $r['uncategorised']);
        $this->assertSame(3, array_sum(array_column($r['rows'], 'reports'))); // 2 + 1: more than reports categorised
        $this->assertSame(2, $r['rows'][0]['reports']);
        $this->assertTrue($r['counts_reports_once_per_category']);
        $this->assertSame(1, $this->get_('standard/category', ['tag_id' => $b])->json('total'));
    }

    public function testChannelAndStatusReports()
    {
        $this->admin();
        $this->fact(['channel' => 'sms', 'incident_status' => 'verified']);
        $this->fact(['channel' => 'sms', 'status' => 'draft']);
        $this->fact(['channel' => 'web']);

        $c = $this->get_('standard/channel')->json();
        $this->assertSame(['sms' => 2, 'web' => 1, 'imported' => 0], array_column($c['rows'], 'reports', 'name'));
        $this->assertSame(3, $c['total']);

        $s = $this->get_('standard/status')->json();
        $this->assertSame(['published' => 2, 'draft' => 1, 'archived' => 0], array_column($s['rows'], 'reports', 'name'));
        $this->assertSame(['' => 2, 'verified' => 1], array_column($s['incident_rows'], 'reports', 'name'));
        $this->assertNotNull(array_key_exists('as_of', $s));
    }

    public function testRegionalScopeLimitsEveryReport()
    {
        $this->fact();
        $this->fact(['county' => 'Nimba', 'district' => 'Sanniquellie']);
        $this->fact(['county' => '', 'district' => '']);
        $this->user(['Access analysis'], ['Nimba']);

        $this->assertSame(1, $this->get_('standard/channel')->json('total'));
        $this->assertSame(1, $this->get_('standard/place')->json('total'));
        $this->assertSame(1, $this->get_('standard/compare', ['from' => '2026-03-01', 'to' => '2026-03-31', 'basis' => 'previous'])->json('current.reports'));
        $this->assertSame(['Nimba'], $this->get_('filter-options')->json('counties'));
        $this->assertSame([['county' => 'Nimba', 'name' => 'Sanniquellie']], $this->get_('filter-options')->json('districts'));
    }

    public function testComparisonWithPreviousPeriodAndLastYear()
    {
        $this->admin();
        $this->fact(['occurred_at' => strtotime('2026-03-31 23:59:59 UTC')]); // last second of current period
        $this->fact(['occurred_at' => strtotime('2026-03-01 00:00:00 UTC')]); // first second of current period
        $this->fact(['occurred_at' => strtotime('2026-02-28 23:59:59 UTC'), 'county' => 'Nimba']); // inside previous (31 days: 1-31 Jan..)
        $this->fact(['occurred_at' => strtotime('2026-04-01 00:00:00 UTC')]); // after
        $this->fact(['occurred_at' => strtotime('2025-03-15 12:00:00 UTC')]); // a year earlier

        $prev = $this->get_('standard/compare', ['from' => '2026-03-01', 'to' => '2026-03-31', 'basis' => 'previous', 'by' => 'county'])
            ->assertStatus(200)->json();
        $this->assertSame(2, $prev['current']['reports']);
        $this->assertSame(1, $prev['comparison']['reports']);
        $this->assertSame(1, $prev['change']);
        $this->assertEquals(100, $prev['change_percent']);
        $this->assertSame(strtotime('2026-01-29 00:00:00 UTC'), $prev['comparison']['from']);
        $this->assertSame(strtotime('2026-02-28 23:59:59 UTC'), $prev['comparison']['to']);
        $this->assertSame(['Montserrado' => 2, 'Nimba' => 0], array_column($prev['rows'], 'current', 'name'));

        $year = $this->get_('standard/compare', ['from' => '2026-03-01', 'to' => '2026-03-31', 'basis' => 'year'])->json();
        $this->assertSame(1, $year['comparison']['reports']);
        $this->assertSame(strtotime('2025-03-01 00:00:00 UTC'), $year['comparison']['from']);

        $this->get_('standard/compare', ['basis' => 'year'])->assertStatus(422);
        $this->get_('standard/compare', ['from' => '2026-03-01', 'to' => '2026-03-31', 'basis' => 'decade'])->assertStatus(422);
    }

    public function testPeriodArithmeticAtBoundaries()
    {
        $day = function ($d) {
            return Carbon::parse($d, 'UTC')->getTimestamp();
        };
        // one whole day: previous period is the day before
        $this->assertSame([$day('2026-03-09'), $day('2026-03-10') - 1],
            ReportQueries::comparisonPeriod($day('2026-03-10'), $day('2026-03-11') - 1, 'previous'));
        // leap day moves to 28 February, not 1 March
        $this->assertSame([$day('2023-02-28'), $day('2023-03-01') - 1],
            ReportQueries::comparisonPeriod($day('2024-02-29'), $day('2024-03-01') - 1, 'year'));
        // a period crossing the new year
        list($from) = ReportQueries::comparisonPeriod($day('2025-12-15'), $day('2026-01-15') - 1, 'year');
        $this->assertSame($day('2024-12-15'), $from);
        $this->assertSame(['change' => -2, 'change_percent' => -50.0], ReportQueries::change(2, 4));
        $this->assertSame(['change' => 3, 'change_percent' => null], ReportQueries::change(3, 0));
    }

    public function testDefinitionsCanBeReadByAnalystsButOnlyManagedByManagers()
    {
        $body = ['name' => 'fx weekly', 'type' => 'place', 'filters' => ['county' => ['Nimba'], 'channel' => 'sms'], 'options' => ['level' => 'district']];

        $this->user(['Access analysis']);
        $this->postJson('/api/v5/reports/definitions', $body)->assertStatus(403);

        $this->user(['Access analysis', 'Manage reports']);
        $created = $this->postJson('/api/v5/reports/definitions', $body)->assertStatus(201)->json();
        $this->assertSame(['county' => ['Nimba'], 'channel' => ['sms']], $created['filters']);
        $this->assertSame('district', $created['options']['level']);

        $this->putJson("/api/v5/reports/definitions/{$created['id']}", ['name' => 'fx renamed', 'type' => 'place'])
            ->assertStatus(200)->assertJsonPath('name', 'fx renamed');

        $this->user(['Access analysis']);
        $this->getJson('/api/v5/reports/definitions')->assertStatus(200)->assertJsonFragment(['name' => 'fx renamed']);
        $this->getJson("/api/v5/reports/definitions/{$created['id']}")->assertStatus(200);
        $this->putJson("/api/v5/reports/definitions/{$created['id']}", $body)->assertStatus(403);
        $this->deleteJson("/api/v5/reports/definitions/{$created['id']}")->assertStatus(403);

        $this->admin();
        $this->deleteJson("/api/v5/reports/definitions/{$created['id']}")->assertStatus(200);
        $this->getJson("/api/v5/reports/definitions/{$created['id']}")->assertStatus(404);
    }

    public function testDefinitionRejectsBadInput()
    {
        $this->admin();
        $this->postJson('/api/v5/reports/definitions', ['name' => 'fx x', 'type' => 'pie'])->assertStatus(422);
        $this->postJson('/api/v5/reports/definitions', ['name' => 'fx x', 'type' => 'place', 'filters' => ['channel' => 'pigeon']])->assertStatus(422);
        $this->postJson('/api/v5/reports/definitions', ['type' => 'place'])->assertStatus(422);
    }

    public function testFilterOptionsListsWhatTheBarOffers()
    {
        $this->admin();
        $this->fact(['incident_status' => 'verified']);

        $o = $this->get_('filter-options')->assertStatus(200)->json();
        $this->assertContains('Montserrado', $o['counties']);
        $this->assertSame(['sms', 'web', 'imported'], $o['channels']);
        $this->assertContains('verified', $o['incident_statuses']);
        $this->assertContains(['county' => 'Montserrado', 'name' => 'Greater Monrovia'], $o['districts']);
    }
}
