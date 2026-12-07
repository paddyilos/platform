<?php

namespace Tests\Feature\Reporting;

use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Swift_Events_SendEvent;
use Swift_Events_SendListener;
use Tests\Unit\Modules\V5\Reporting\ReportingFixtures;
use Ushahidi\Addons\Reporting\Export\SituationPdf;
use Ushahidi\Addons\Reporting\Jobs\GenerateExportJob;
use Ushahidi\Addons\Reporting\Services\Branding;
use Ushahidi\Addons\Reporting\Services\ReportAccess;
use Ushahidi\Addons\Reporting\Services\ReportFilters;
use Ushahidi\Addons\Reporting\Services\ReportSettings;
use Ushahidi\Addons\Reporting\Services\ScheduleRunner;
use Ushahidi\Addons\Reporting\Services\SituationReport;
use Ushahidi\Authzn\GenericUser;
use Ushahidi\Tests\TestCase;

/**
 * PDF situation reports and scheduled delivery. Needs a migrated database
 * (ushahidi_test, see REPORTING.md). Mail goes to memory: nothing leaves.
 */
class SituationReportTest extends TestCase
{
    use ReportingFixtures;

    const FORM = 987006;

    private $nextId = 9600000;
    private $tags = [];
    private $users = [];
    private $roles = [];
    private $branding;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail.driver' => 'array', 'queue.default' => 'sync']);
        $this->branding = DB::table('report_settings')->where('key', 'branding')->value('value');
        DB::table('report_settings')->where('key', 'branding')->delete();
    }

    protected function tearDown(): void
    {
        Branding::removeLogo();
        DB::table('report_settings')->where('key', 'branding')->delete();
        if ($this->branding !== null) {
            DB::table('report_settings')->insert(['key' => 'branding', 'value' => $this->branding]);
        }
        $ids = DB::table('report_post_facts')->where('form_id', self::FORM)->pluck('post_id');
        DB::table('report_post_categories')->whereIn('post_id', $ids)->delete();
        DB::table('report_post_facts')->where('form_id', self::FORM)->delete();
        DB::table('tags')->whereIn('id', $this->tags)->delete();
        $schedules = DB::table('report_schedules')->where('name', 'like', 'fx %')->pluck('id');
        DB::table('report_schedule_sends')->whereIn('schedule_id', $schedules)->delete();
        DB::table('report_schedules')->whereIn('id', $schedules)->delete();
        $owners = array_merge([1], $this->users);
        foreach (DB::table('report_runs')->whereIn('user_id', $owners)->pluck('file_path') as $file) {
            if ($file) {
                @unlink(GenerateExportJob::directory() . '/' . $file);
            }
        }
        DB::table('report_runs')->whereIn('user_id', $owners)->delete();
        DB::table('report_access_log')->whereIn('user_id', $owners)->delete();
        DB::table('report_role_regions')->whereIn('role', $this->roles)->delete();
        DB::table('users')->whereIn('id', $this->users)->delete();
        DB::table('roles_permissions')->whereIn('role', $this->roles)->delete();
        DB::table('roles')->whereIn('name', $this->roles)->delete();
        parent::tearDown();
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
            'email' => 'owner-' . uniqid() . '@example.com', 'realname' => 'PDF Test',
            'password' => 'x', 'role' => $role, 'created' => time(),
        ]);
        $this->users[] = $id;
        $this->actingAs(new GenericUser(['id' => $id, 'role' => $role]), 'api');
        return $id;
    }

    private function manager(array $counties = []): int
    {
        return $this->user(['Access analysis', 'Manage reports'], $counties);
    }

    private function fact(string $at, array $a = []): int
    {
        $t = Carbon::parse($at, 'UTC')->getTimestamp();
        $id = $this->nextId++;
        DB::table('report_post_facts')->insert(array_merge([
            'post_id' => $id, 'form_id' => self::FORM, 'received_at' => $t, 'occurred_at' => $t,
            'county' => 'Montserrado', 'district' => 'Greater Monrovia', 'location_source' => 'point',
            'channel' => 'web', 'status' => 'published', 'incident_status' => null,
        ], $a));
        return $id;
    }

    private function sent(): array
    {
        return app('mailer')->getSwiftMailer()->getTransport()->messages()->all();
    }

    private function runner(): ScheduleRunner
    {
        return new ScheduleRunner(new ReportAccess());
    }

    private function utc(string $time): int
    {
        return Carbon::parse($time, 'UTC')->getTimestamp();
    }

    private function schedule(int $owner, array $a = []): int
    {
        return DB::table('report_schedules')->insertGetId(array_merge([
            'name' => 'fx weekly', 'frequency' => 'weekly', 'hour' => 6, 'format' => 'pdf',
            'filters' => json_encode(['form_id' => [self::FORM]]), 'recipients' => json_encode(['a@example.com', 'b@example.com']),
            'active' => 1, 'active_since' => $this->utc('2026-03-01'), 'user_id' => $owner,
            'created_at' => 0, 'updated_at' => 0,
        ], $a));
    }

    private function sends(int $schedule)
    {
        return DB::table('report_schedule_sends')->where('schedule_id', $schedule)->orderBy('id')->get();
    }

    /** Make mail to one address fail, as a relay refusing it would. */
    private function refuse(string $address): void
    {
        app('mailer')->getSwiftMailer()->registerPlugin(new class($address) implements Swift_Events_SendListener {
            private $address;

            public function __construct(string $address)
            {
                $this->address = $address;
            }

            public function beforeSendPerformed(Swift_Events_SendEvent $event)
            {
                if (array_key_exists($this->address, (array) $event->getMessage()->getTo())) {
                    throw new \RuntimeException('554 5.5.1 no valid recipients');
                }
            }

            public function sendPerformed(Swift_Events_SendEvent $event)
            {
            }
        });
    }

    public function testPeriods()
    {
        // Monday 9 March 2026: the week before is 2 to 8 March
        $this->assertSame(
            ['2026-W10', $this->utc('2026-03-02'), $this->utc('2026-03-09') - 1],
            ScheduleRunner::period('weekly', $this->utc('2026-03-09 06:00'))
        );
        $this->assertSame('2026-W10', ScheduleRunner::period('weekly', $this->utc('2026-03-15 23:59'))[0]);
        $this->assertSame(
            ['2025-12', $this->utc('2025-12-01'), $this->utc('2026-01-01') - 1],
            ScheduleRunner::period('monthly', $this->utc('2026-01-31'))
        );
    }

    public function testFiguresMatchTheReportsAndTextIsEscaped()
    {
        $tag = $this->tags[] = $this->makeTag('<b>Flood</b> ' . uniqid());
        $one = $this->fact('2026-03-03', ['district' => '<script>x</script>', 'channel' => 'sms']);
        $this->fact('2026-03-04');
        $this->fact('2026-03-04', ['county' => '', 'district' => '']);
        $this->fact('2026-02-25');
        DB::table('report_post_categories')->insert(['post_id' => $one, 'tag_id' => $tag]);

        $report = (new SituationReport(new ReportAccess()))->gather(
            ReportFilters::fromArray(['from' => '2026-03-02', 'to' => '2026-03-08', 'form_id' => self::FORM]),
            null
        );

        $this->assertSame(3, $report['summary']['current']);
        $this->assertSame(1, $report['summary']['previous']);
        $this->assertSame(1, $report['counties']['unplaced']);
        $this->assertSame(2, $report['counties']['rows'][0]['reports']);
        $this->assertSame(2, $report['uncategorised']);

        $html = SituationPdf::html($report);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>Flood</b>', $html);
    }

    public function testPdfOnDemandUsesTheViewersScope()
    {
        $this->fact('2026-03-03');
        $this->fact('2026-03-03', ['county' => 'Nimba', 'district' => 'Sanniquellie']);
        $this->user(['Access analysis'], ['Nimba']);

        $run = $this->postJson('/api/v5/reports/exports', [
            'format' => 'pdf', 'filters' => ['from' => '2026-03-01', 'to' => '2026-03-07', 'form_id' => [self::FORM]],
        ])->assertStatus(202)->json();

        $this->assertSame('done', $run['status'], (string) $run['error']);
        $this->assertSame('situation', $run['type']);
        $this->assertSame(1, $run['row_count']);
        $this->assertSame('situation-report-20260301-20260307.pdf', $run['file_name']);
        $response = $this->get("/api/v5/reports/runs/{$run['id']}/download")->assertStatus(200);
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', file_get_contents($response->baseResponse->getFile()->getPathname()));
    }

    public function testSentOncePerPeriodWithTheFileAttached()
    {
        $this->fact('2026-03-03');
        $id = $this->schedule($this->manager());

        $this->runner()->run($this->utc('2026-03-09 05:59')); // not yet due
        $this->assertCount(0, $this->sends($id));

        $this->runner()->run($this->utc('2026-03-09 06:00'));
        $this->runner()->run($this->utc('2026-03-09 06:15'));
        $this->runner()->run($this->utc('2026-03-12 06:00'));

        $sends = $this->sends($id);
        $this->assertCount(1, $sends);
        $this->assertSame('sent', $sends[0]->status, (string) $sends[0]->error);
        $mail = $this->sent();
        $this->assertCount(2, $mail);
        $this->assertStringContainsString('2 Mar 2026 to 8 Mar 2026', $mail[0]->getSubject());
        $this->assertSame('application/pdf', array_values($mail[0]->getChildren())[0]->getContentType());

        $this->runner()->run($this->utc('2026-03-16 06:00'));
        $this->assertCount(2, $this->sends($id));
    }

    public function testPeriodsBeforeTheScheduleStartedAreNotSent()
    {
        $id = $this->schedule($this->manager(), ['active_since' => $this->utc('2026-03-10')]);
        $this->runner()->run($this->utc('2026-03-11 12:00'));
        $this->assertCount(0, $this->sends($id));
    }

    public function testFailedAddressIsRetriedThenTheCreatorIsTold()
    {
        $owner = $this->manager();
        $id = $this->schedule($owner);
        $this->refuse('b@example.com');

        $this->runner()->run($this->utc('2026-03-09 06:00'));
        $this->assertSame('failed', $this->sends($id)[0]->status);
        $this->runner()->run($this->utc('2026-03-09 06:05')); // too soon to retry
        $this->assertSame(1, (int) $this->sends($id)[0]->attempts);
        $this->runner()->run($this->utc('2026-03-09 06:15'));
        $this->runner()->run($this->utc('2026-03-09 06:30'));
        $this->runner()->run($this->utc('2026-03-09 06:45'));

        $send = $this->sends($id)[0];
        $this->assertSame(3, (int) $send->attempts);
        $results = json_decode($send->results, true);
        $this->assertSame('sent', $results['a@example.com']['status']);
        $this->assertStringContainsString('554', $results['b@example.com']['error']);

        $to = array_map(function ($m) {
            return array_keys($m->getTo())[0];
        }, $this->sent());
        $owners = DB::table('users')->where('id', $owner)->value('email');
        $this->assertSame(['a@example.com', $owners], $to); // a@ once, then the notice
    }

    public function testScheduleStopsWhenItsCreatorLosesAccess()
    {
        $owner = $this->manager();
        $id = $this->schedule($owner);
        DB::table('roles_permissions')->where('role', end($this->roles))->where('permission', 'Manage reports')->delete();

        $this->runner()->run($this->utc('2026-03-09 06:00'));

        $this->assertSame(0, (int) DB::table('report_schedules')->where('id', $id)->value('active'));
        $this->assertSame('failed', $this->sends($id)[0]->status);
        $this->assertSame(0, DB::table('report_runs')->where('user_id', $owner)->count()); // nothing generated
    }

    public function testManagingSchedules()
    {
        $body = [
            'name' => 'fx monthly', 'frequency' => 'monthly', 'hour' => 7, 'format' => 'xlsx', 'active' => true,
            'recipients' => ['a@example.com'], 'filters' => ['county' => ['Nimba'], 'from' => '2026-01-01'],
        ];
        $this->user(['Access analysis']);
        $this->postJson('/api/v5/reports/schedules', $body)->assertStatus(403);

        $this->manager();
        $this->postJson('/api/v5/reports/schedules', ['recipients' => ['not an address']] + $body)->assertStatus(422);
        $this->postJson('/api/v5/reports/schedules', ['frequency' => 'hourly'] + $body)->assertStatus(422);
        $made = $this->postJson('/api/v5/reports/schedules', $body)->assertStatus(201)->json();
        $this->assertSame(['county' => ['Nimba']], $made['filters']); // no dates

        $url = "/api/v5/reports/schedules/{$made['id']}";
        $this->putJson($url, ['active' => false] + $body)->assertStatus(200)->assertJsonPath('active', false);
        $this->postJson("$url/run")->assertStatus(202); // the sync queue sends it at once
        $history = $this->getJson("$url/sends")->assertStatus(200)->json('results');
        $this->assertSame('sent', $history[0]['status'], (string) $history[0]['error']);
        $this->assertTrue($history[0]['manual']);

        $this->manager(); // someone else
        $this->getJson("$url/sends")->assertStatus(404);
        $this->deleteJson($url)->assertStatus(404);
        $this->assertNotContains($made['id'], array_column($this->getJson('/api/v5/reports/schedules')->json('results'), 'id'));

        $this->actingAs(new GenericUser(['id' => 1, 'role' => 'admin']), 'api');
        $this->deleteJson($url)->assertStatus(200);
    }

    public function testBranding()
    {
        $this->manager(['Nimba']);
        $this->getJson('/api/v5/reports/branding')->assertStatus(200)->assertJsonPath('title', 'Situation report');
        $this->putJson('/api/v5/reports/branding', ['colour' => '#000000'])->assertStatus(403);

        $this->manager();
        $this->putJson('/api/v5/reports/branding', ['colour' => 'red;}'])->assertStatus(422);
        $this->putJson('/api/v5/reports/branding', ['organisation' => 'PBO', 'colour' => '#123456'])
            ->assertStatus(200)->assertJsonPath('organisation', 'PBO');

        $upload = function (UploadedFile $file) {
            return $this->call('POST', '/api/v5/reports/branding/logo', [], [], ['logo' => $file], ['HTTP_ACCEPT' => 'application/json']);
        };
        $upload(UploadedFile::fake()->create('logo.svg', 5, 'image/svg+xml'))->assertStatus(422);
        $upload(UploadedFile::fake()->image('logo.png', 120, 40))->assertStatus(200);
        $this->assertStringStartsWith('data:image/png;base64,', Branding::logo());
        $file = GenerateExportJob::directory() . '/' . ReportSettings::get('branding')['logo'];

        $this->deleteJson('/api/v5/reports/branding/logo')->assertStatus(200)->assertJsonPath('logo', null);
        $this->assertFileDoesNotExist($file);
    }
}
