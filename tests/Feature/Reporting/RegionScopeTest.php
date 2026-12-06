<?php

namespace Tests\Feature\Reporting;

use Illuminate\Support\Facades\DB;
use Tests\Unit\Modules\V5\Reporting\ReportingFixtures;
use Ushahidi\Addons\Reporting\Services\RegionScope;
use Ushahidi\Addons\Reporting\Services\ReportSettings;
use Ushahidi\Authzn\GenericUser;
use Ushahidi\Tests\TestCase;

/**
 * Needs a migrated database (ushahidi_test) and QUEUE_DRIVER=sync, see
 * REPORTING.md. Committed fixtures (the export job reads on another
 * connection), removed in tearDown.
 */
class RegionScopeTest extends TestCase
{
    use ReportingFixtures;

    private $formId;
    private $users = [];
    private $roles = [];
    private $nimba;
    private $montserrado;
    private $unplaced;

    protected function setUp(): void
    {
        parent::setUp();
        $this->formId = $this->makeForm('Region fixture');
        ReportSettings::set('imported_form_ids', []);
        ReportSettings::set('location_precedence', 'point');

        $this->nimba = $this->makeReport(['form_id' => $this->formId]);
        $this->addPoint($this->nimba, $this->formId, 7.24, -8.98);
        $this->montserrado = $this->makeReport(['form_id' => $this->formId]);
        $this->addPoint($this->montserrado, $this->formId, 6.37, -10.76);
        $this->unplaced = $this->makeReport(['form_id' => $this->formId]);
        $this->artisan('reporting:refresh')->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        DB::table('posts')->where('form_id', $this->formId)->delete();
        DB::table('forms')->where('id', $this->formId)->delete();
        DB::table('report_runs')->whereIn('user_id', array_merge([1], $this->users))->delete();
        DB::table('report_access_log')->whereIn('user_id', array_merge([1], $this->users))->delete();
        DB::table('users')->whereIn('id', $this->users)->delete();
        DB::table('roles_permissions')->whereIn('role', $this->roles)->delete();
        DB::table('roles')->whereIn('name', $this->roles)->delete(); // regions go with the role
        DB::table('report_post_facts')->where('form_id', $this->formId)->delete();
        foreach (glob(\Ushahidi\Addons\Reporting\Jobs\GenerateExportJob::directory() . '/*') ?: [] as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function role(array $counties = []): string
    {
        $role = 'fx_region_' . uniqid();
        DB::table('roles')->insert(['name' => $role, 'display_name' => $role, 'description' => 'fixture', 'protected' => 0]);
        DB::table('roles_permissions')->insert(['role' => $role, 'permission' => 'Access analysis']);
        foreach ($counties as $county) {
            DB::table('report_role_regions')->insert(['role' => $role, 'county' => $county]);
        }
        $this->roles[] = $role;
        return $role;
    }

    private function actAs(string $role): void
    {
        $id = DB::table('users')->insertGetId([
            'email' => 'region-test-' . uniqid() . '@example.com', 'realname' => 'Region Test',
            'password' => 'x', 'role' => $role, 'created' => time(),
        ]);
        $this->users[] = $id;
        $this->actingAs(new GenericUser(['id' => $id, 'role' => $role]), 'api');
    }

    private function exportedIds(): array
    {
        $run = $this->postJson('/api/v5/reports/exports', ['format' => 'csv', 'filters' => ['form_id' => $this->formId]])
            ->assertStatus(202)->json();
        $content = $this->get("/api/v5/reports/runs/{$run['id']}/download")->assertStatus(200)->baseResponse->getFile()->getContent();
        $ids = [];
        foreach (array_slice(array_values(array_filter(explode("\n", $content))), 1) as $line) {
            $ids[] = (int) explode(',', $line)[0];
        }
        sort($ids);
        return $ids;
    }

    private function historyPostIds(): array
    {
        $rows = $this->getJson('/api/v5/reports/status-history?limit=1000')->assertStatus(200)->json('results');
        $mine = [$this->nimba, $this->montserrado, $this->unplaced];
        $ids = array_values(array_unique(array_filter(array_column($rows, 'post_id'), function ($id) use ($mine) {
            return in_array($id, $mine, true);
        })));
        sort($ids);
        return $ids;
    }

    public function testScopeServiceRules()
    {
        $this->assertNull(RegionScope::countiesFor((object) ['role' => 'admin']));
        $this->assertNull(RegionScope::countiesFor((object) ['role' => $this->role()]));
        $this->assertSame(['Bong', 'Nimba'], RegionScope::countiesFor((object) ['role' => $this->role(['Nimba', 'Bong'])]));
        $this->assertSame([], RegionScope::countiesFor((object) ['role' => null]));
    }

    public function testAMappedRoleGetsOnlyItsCountiesInExportsAndHistory()
    {
        $this->actAs($this->role(['Nimba']));

        $this->assertSame([$this->nimba], $this->exportedIds());
        $this->assertSame([$this->nimba], $this->historyPostIds());
    }

    public function testAnUnmappedRoleAndAdminSeeEverythingIncludingUnplaced()
    {
        $all = [$this->nimba, $this->montserrado, $this->unplaced];
        sort($all);

        $this->actAs($this->role());
        $this->assertSame($all, $this->exportedIds());
        $this->assertSame($all, $this->historyPostIds());

        $this->actingAs(new GenericUser(['id' => 1, 'role' => 'admin']), 'api');
        $this->assertSame($all, $this->exportedIds());
    }

    public function testTheScopeIsFixedWhenTheExportIsRequested()
    {
        $role = $this->role(['Nimba']);
        $this->actAs($role);
        $run = $this->postJson('/api/v5/reports/exports', ['format' => 'csv'])->assertStatus(202)->json();

        $params = json_decode(DB::table('report_runs')->where('id', $run['id'])->value('params'), true);
        $this->assertSame(['Nimba'], $params['counties']);
    }

    public function testAdminCanReadAndChangeTheMapping()
    {
        $role = $this->role();
        $this->actingAs(new GenericUser(['id' => 1, 'role' => 'admin']), 'api');

        $body = $this->getJson('/api/v5/reports/role-regions')->assertStatus(200)->json();
        $this->assertCount(15, $body['counties']);
        $this->assertContains($role, array_column($body['roles'], 'name'));

        $this->putJson('/api/v5/reports/role-regions', ['role' => $role, 'counties' => ['nimba', 'Bong', 'Nimba']])->assertStatus(200);
        $this->assertSame(['Bong', 'Nimba'], DB::table('report_role_regions')->where('role', $role)->orderBy('county')->pluck('county')->all());

        $this->putJson('/api/v5/reports/role-regions', ['role' => $role, 'counties' => []])->assertStatus(200);
        $this->assertSame(0, DB::table('report_role_regions')->where('role', $role)->count());
    }

    public function testBadMappingRequestsAreRefused()
    {
        $role = $this->role();
        $this->actingAs(new GenericUser(['id' => 1, 'role' => 'admin']), 'api');

        $this->putJson('/api/v5/reports/role-regions', ['role' => $role, 'counties' => ['Atlantis']])->assertStatus(422);
        $this->putJson('/api/v5/reports/role-regions', ['role' => 'admin', 'counties' => ['Nimba']])->assertStatus(422);
        $this->putJson('/api/v5/reports/role-regions', ['role' => 'no_such_role', 'counties' => []])->assertStatus(404);
    }

    public function testNonAdminsCannotUseTheMappingEndpoints()
    {
        $this->actAs($this->role());

        $this->getJson('/api/v5/reports/role-regions')->assertStatus(403);
        $this->putJson('/api/v5/reports/role-regions', ['role' => 'user', 'counties' => []])->assertStatus(403);
    }
}
