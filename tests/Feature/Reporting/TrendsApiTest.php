<?php

namespace Tests\Feature\Reporting;

use Illuminate\Support\Facades\DB;
use Tests\Unit\Modules\V5\Reporting\ReportingFixtures;
use Ushahidi\Authzn\GenericUser;
use Ushahidi\Tests\TestCase;

/**
 * Needs a migrated database (ushahidi_test, see REPORTING.md). Report data is
 * read on a second connection, so rows are committed and removed in tearDown.
 * A refresh far in the future pins where the preset windows end.
 */
class TrendsApiTest extends TestCase
{
    use ReportingFixtures;

    const FORM = 987003;
    const AS_OF = 2000000000;
    const DAY = 86400;

    private $nextId = 9300000;
    private $tags = [];
    private $users = [];
    private $roles = [];
    private $refresh;

    protected function setUp(): void
    {
        parent::setUp();
        $this->refresh = DB::table('report_refresh_log')->insertGetId(
            ['started_at' => self::AS_OF, 'finished_at' => self::AS_OF, 'status' => 'ok']
        );
    }

    protected function tearDown(): void
    {
        $ids = DB::table('report_post_facts')->where('form_id', self::FORM)->pluck('post_id');
        DB::table('report_post_categories')->whereIn('post_id', $ids)->delete();
        DB::table('report_post_facts')->where('form_id', self::FORM)->delete();
        DB::table('report_refresh_log')->where('id', $this->refresh)->delete();
        DB::table('tags')->whereIn('id', $this->tags)->delete();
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

    private function user(array $permissions, array $counties = []): void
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
            'email' => 'trend-test-' . uniqid() . '@example.com', 'realname' => 'Trend Test',
            'password' => 'x', 'role' => $role, 'created' => time(),
        ]);
        $this->users[] = $id;
        $this->actingAs(new GenericUser(['id' => $id, 'role' => $role]), 'api');
    }

    /** A report that happened $ago seconds before the last refresh. */
    private function fact(int $ago, array $a = []): int
    {
        $id = $this->nextId++;
        DB::table('report_post_facts')->insert(array_merge([
            'post_id' => $id, 'form_id' => self::FORM, 'received_at' => self::AS_OF - $ago,
            'occurred_at' => self::AS_OF - $ago, 'county' => 'Montserrado', 'district' => 'Greater Monrovia',
            'location_source' => 'point', 'channel' => 'web', 'status' => 'published', 'incident_status' => null,
        ], $a));
        return $id;
    }

    private function get_(string $path, array $q = [])
    {
        return $this->getJson('/api/v5/reports/' . $path . '?' . http_build_query($q + ['form_id' => self::FORM]));
    }

    public function testNeedsLoginAndAccessAnalysis()
    {
        $this->getJson('/api/v5/reports/trends')->assertStatus(401);
        $this->user([]);
        $this->get_('trends')->assertStatus(403);
        $this->get_('trends/drivers', ['county' => 'Nimba'])->assertStatus(403);
    }

    public function testWindowEndsAtTheLastRefreshAndComparesWithTheOneBefore()
    {
        $this->admin();
        $this->fact(0);                    // current: last second
        $this->fact(self::DAY - 1);        // current: first second
        $this->fact(self::DAY);            // previous: last second
        $this->fact(2 * self::DAY - 1);    // previous: first second
        $this->fact(2 * self::DAY);        // before both
        $this->fact(-1);                   // after the refresh

        $r = $this->get_('trends', ['window' => '24h'])->assertStatus(200)->json();

        $this->assertSame(2, $r['total']['current']);
        $this->assertSame(2, $r['total']['previous']);
        $this->assertSame('same', $r['total']['direction']);
        $this->assertSame(self::AS_OF, $r['current_period']['to']);
        $this->assertSame(self::AS_OF - self::DAY, $r['previous_period']['to']);

        $this->assertSame(5, $this->get_('trends', ['window' => '7d'])->json('total.current'));
        $this->assertSame(5, $this->get_('trends', ['window' => '30d'])->json('total.current'));
        $this->assertSame(1, $this->get_('trends', [
            'window' => 'custom', 'from' => self::AS_OF - self::DAY, 'to' => self::AS_OF - self::DAY,
        ])->json('total.current'));
    }

    public function testPlacesWithSmallAndZeroBases()
    {
        $this->admin();
        $nimba = ['county' => 'Nimba', 'district' => 'Sanniquellie'];
        $bong = ['county' => 'Bong', 'district' => 'Jorquelleh'];
        foreach (range(1, 6) as $i) {
            $this->fact(8 * self::DAY, $nimba);   // previous 6
        }
        foreach (range(1, 3) as $i) {
            $this->fact(self::DAY, $nimba);       // current 3
        }
        $this->fact(self::DAY, $bong);            // new: previous 0
        $this->fact(self::DAY);
        $this->fact(self::DAY);
        $this->fact(8 * self::DAY);               // small base
        $this->fact(self::DAY, ['county' => '', 'district' => '']);

        $r = $this->get_('trends')->assertStatus(200)->json();
        $rows = array_column($r['rows'], null, 'name');

        $this->assertSame(['Montserrado', 'Bong', 'Nimba'], array_column($r['rows'], 'name'));
        $this->assertSame(-3, $rows['Nimba']['change']);
        $this->assertEquals(-50, $rows['Nimba']['change_percent']);
        $this->assertSame('down', $rows['Nimba']['direction']);
        $this->assertNull($rows['Bong']['change_percent']);
        $this->assertTrue($rows['Bong']['low_base']);
        $this->assertNull($rows['Montserrado']['change_percent']);
        $this->assertSame('up', $rows['Montserrado']['direction']);
        $this->assertSame(1, $r['unplaced']['current']);
        $this->assertSame($r['total']['current'], array_sum(array_column($r['rows'], 'current')) + 1);
        $this->assertSame($r['total']['previous'], array_sum(array_column($r['rows'], 'previous')));

        $d = $this->get_('trends', ['level' => 'district'])->json();
        $this->assertSame('Nimba', array_column($d['rows'], 'county', 'district')['Sanniquellie']);
    }

    public function testDriversReconcileWithTheDistrictChange()
    {
        $this->admin();
        $flood = $this->tags[] = $this->makeTag('Flood');
        $fire = $this->tags[] = $this->makeTag('Fire');
        $both = $this->fact(self::DAY, ['channel' => 'sms', 'incident_status' => 'verified']);
        $one = $this->fact(self::DAY);
        $this->fact(self::DAY, ['channel' => 'sms']);
        $old = $this->fact(8 * self::DAY);
        $this->fact(self::DAY, ['district' => 'Careysburg']);   // another district
        $this->fact(self::DAY, ['county' => 'Nimba', 'district' => 'Sanniquellie']);
        foreach ([[$both, $flood], [$both, $fire], [$one, $flood], [$old, $fire]] as $c) {
            DB::table('report_post_categories')->insert(['post_id' => $c[0], 'tag_id' => $c[1]]);
        }

        $r = $this->get_('trends/drivers', ['county' => 'Montserrado', 'district' => 'Greater Monrovia'])
            ->assertStatus(200)->json();

        $this->assertSame(2, $r['total']['change']);
        $this->assertSame($r['total']['change'], array_sum(array_column($r['channel'], 'change')));
        $this->assertSame($r['total']['change'], array_sum(array_column($r['incident_status'], 'change')));
        $this->assertSame(['current' => 1, 'previous' => 0, 'change' => 1], $r['uncategorised']);
        $this->assertSame(['current' => 1, 'previous' => 0, 'change' => 1], $r['counted_more_than_once']);
        $this->assertSame(
            $r['total']['change'],
            array_sum(array_column($r['category'], 'change')) + $r['uncategorised']['change']
                - $r['counted_more_than_once']['change']
        );
        $this->assertSame(2, array_column($r['channel'], 'change', 'name')['sms']);

        $this->assertSame(4, $this->get_('trends/drivers', ['county' => 'Montserrado'])->json('total.current'));
    }

    public function testRegionalScope()
    {
        $this->fact(self::DAY);
        $this->fact(self::DAY, ['county' => 'Nimba', 'district' => 'Sanniquellie']);
        $this->user(['Access analysis'], ['Nimba']);

        $r = $this->get_('trends')->json();
        $this->assertSame(['Nimba'], array_column($r['rows'], 'name'));
        $this->assertSame(1, $r['total']['current']);
        $this->assertSame(0, $this->get_('trends/drivers', ['county' => 'Montserrado'])->json('total.current'));
    }

    public function testCsvAndBadInput()
    {
        $this->admin();
        $this->fact(self::DAY);

        $csv = $this->get_('trends', ['format' => 'csv'])->assertStatus(200)->streamedContent();
        $this->assertStringContainsString('County,District,"Current period"', $csv);
        $this->assertStringContainsString('Montserrado,,1,0,1,,up', $csv);
        $this->assertStringContainsString('All,,1,0,1,,up', $csv);

        $this->get_('trends', ['window' => '1y'])->assertStatus(422);
        $this->get_('trends', ['window' => 'custom'])->assertStatus(422);
        $this->get_('trends', ['window' => 'custom', 'from' => '2026-03-02', 'to' => '2026-03-01'])->assertStatus(422);
        $this->get_('trends', ['level' => 'planet'])->assertStatus(422);
        $this->get_('trends/drivers')->assertStatus(422);
    }
}
