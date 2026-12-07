<?php

namespace Tests\Feature\Reporting;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Ushahidi\Addons\Reporting\Jobs\SendAlertJob;
use Ushahidi\Addons\Reporting\Services\AlertRunner;
use Ushahidi\Addons\Reporting\Services\AlertSender;
use Ushahidi\Addons\Reporting\Services\ReportAccess;
use Ushahidi\Addons\Reporting\Services\SpikeDetector;
use Ushahidi\Authzn\GenericUser;
use Ushahidi\Tests\TestCase;

/**
 * Needs a migrated database (ushahidi_test, see REPORTING.md). Rules are
 * limited to made-up counties, the seeded rule is switched off meanwhile, and
 * no message leaves: the queue and the sender are faked.
 */
class SpikeAlertsTest extends TestCase
{
    const FORM = 987005;
    const DAY = 86400;
    const NOW = 2100000000;

    private $nextId = 9500000;
    private $users = [];
    private $roles = [];
    private $wasActive = [];
    private $sent = [];
    private $broken = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->wasActive = DB::table('alert_rules')->where('active', 1)->pluck('id')->all();
        DB::table('alert_rules')->update(['active' => 0]);
        Queue::fake();

        $this->app->instance(AlertSender::class, new class($this->sent, $this->broken) extends AlertSender {
            private $sent;
            private $broken;

            public function __construct(array &$sent, array &$broken)
            {
                $this->sent = &$sent;
                $this->broken = &$broken;
            }

            public function send(string $channel, string $address, string $subject, string $text): void
            {
                if (in_array($channel, $this->broken, true)) {
                    throw new RuntimeException("$channel is down");
                }
                $this->sent[] = compact('channel', 'address', 'subject', 'text');
            }
        });
    }

    protected function tearDown(): void
    {
        DB::table('report_post_facts')->where('form_id', self::FORM)->delete();
        $rules = DB::table('alert_rules')->where('name', 'like', 'fx %')->pluck('id');
        $events = DB::table('alert_events')->where('county', 'like', 'Fx%')->pluck('id');
        DB::table('alert_deliveries')->whereIn('event_id', $events)->delete();
        DB::table('alert_events')->whereIn('id', $events)->delete();
        DB::table('alert_rule_recipients')->whereIn('rule_id', $rules)->delete();
        DB::table('alert_rules')->whereIn('id', $rules)->delete();
        DB::table('alert_recipients')->where('name', 'like', 'fx %')->delete();
        DB::table('alert_rules')->whereIn('id', $this->wasActive)->update(['active' => 1]);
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
            'email' => 'alert-test-' . uniqid() . '@example.com', 'realname' => 'Alert Test',
            'password' => 'x', 'role' => $role, 'created' => time(),
        ]);
        $this->users[] = $id;
        $this->actingAs(new GenericUser(['id' => $id, 'role' => $role]), 'api');
    }

    private function reports(int $n, int $daysAgo, array $a = []): void
    {
        for ($i = 0; $i < $n; $i++) {
            $at = self::NOW - (int) ($daysAgo * self::DAY);
            DB::table('report_post_facts')->insert(array_merge([
                'post_id' => $this->nextId++, 'form_id' => self::FORM, 'received_at' => $at, 'occurred_at' => $at,
                'county' => 'Fxland', 'district' => 'North', 'location_source' => 'point', 'channel' => 'sms',
                'status' => 'published', 'incident_status' => null,
            ], $a));
        }
    }

    private function rule(array $a = []): int
    {
        return DB::table('alert_rules')->insertGetId(array_merge([
            'name' => 'fx rule', 'county' => 'Fxland', 'district' => '', 'window_days' => 7, 'multiplier' => 2,
            'baseline_days' => 56, 'min_count' => 5, 'cooldown_days' => 7, 'created_at' => time(), 'updated_at' => time(),
        ], $a));
    }

    private function recipient(array $a = []): int
    {
        return DB::table('alert_recipients')->insertGetId(array_merge([
            'name' => 'fx person', 'email' => 'fx@example.com', 'phone' => '+231770000000', 'active' => 1,
            'created_at' => time(), 'updated_at' => time(),
        ], $a));
    }

    private function run_(int $now = self::NOW): array
    {
        return (new AlertRunner(new SpikeDetector(new ReportAccess())))->run($now);
    }

    /** Run the queued deliveries, as the queue worker would. */
    private function deliver(): void
    {
        foreach (Queue::pushed(SendAlertJob::class) as $job) {
            $job->handle($this->app->make(AlertSender::class));
        }
    }

    private function events()
    {
        return DB::table('alert_events')->where('county', 'like', 'Fx%')->orderBy('id')->get();
    }

    public function testThreshold()
    {
        $this->assertTrue(SpikeDetector::isSpike(5, 0.0, 5, 2));
        $this->assertFalse(SpikeDetector::isSpike(4, 0.0, 5, 2)); // under the floor
        $this->assertTrue(SpikeDetector::isSpike(6, 3.0, 5, 2));
        $this->assertFalse(SpikeDetector::isSpike(5, 3.0, 5, 2)); // not twice the usual
        $this->assertSame(2.0, SpikeDetector::expected(16, 7, 56));
    }

    public function testSpikeIsAnnouncedOnceWithEmailAndSms()
    {
        $this->rule();
        $this->recipient();
        $this->recipient(['name' => 'fx off', 'email' => 'off@example.com', 'active' => 0]);
        $this->reports(8, 30);                       // usual: 1 a week
        $this->reports(5, 1);
        $this->reports(4, 1, ['district' => 'South']); // under the minimum

        $this->assertSame(1, $this->run_()['new']);
        $this->deliver();

        $event = $this->events()[0];
        $this->assertSame('North', $event->district);
        $this->assertSame(5, (int) $event->report_count);
        $this->assertEquals(1.0, (float) $event->expected);
        $this->assertSame(['email', 'sms'], array_column($this->sent, 'channel'));
        $this->assertStringContainsString('5 reports in North, Fxland', $this->sent[1]['text']);
        $this->assertSame(2, DB::table('alert_deliveries')->where('event_id', $event->id)->where('status', 'sent')->count());

        $this->assertSame(0, $this->run_(self::NOW + 900)['new']);
        $this->assertCount(1, $this->events());
        $this->deliver(); // the same jobs again send nothing
        $this->assertCount(2, $this->sent);
    }

    public function testNoSpikeWhenTheUsualNumberIsHighOrTheReportsAreNotLive()
    {
        $this->rule();
        $this->reports(32, 30);                     // usual: 4 a week
        $this->reports(6, 1);                       // less than twice that
        $this->reports(9, 1, ['district' => 'Imported', 'channel' => 'imported']);
        $this->reports(9, 1, ['district' => 'Backdated', 'occurred_at' => self::NOW - 60 * self::DAY]);
        $this->reports(9, 1, ['district' => 'Archived', 'status' => 'archived']);
        $this->reports(9, 8, ['district' => 'LastWeek']);
        $this->reports(9, -1, ['district' => 'Future']);

        $this->assertSame(0, $this->run_()['new']);
    }

    public function testEpisodeEndsAndCooldownHoldsTheNextOne()
    {
        $this->rule(['window_days' => 1, 'cooldown_days' => 7]);
        $this->reports(5, 0.5);
        $this->assertSame(1, $this->run_()['new']);

        $this->assertSame(1, $this->run_(self::NOW + 2 * self::DAY)['closed']);
        $this->assertNotNull($this->events()[0]->ended_at);

        $this->reports(6, -3);                      // three days later: still cooling down
        $this->assertSame(0, $this->run_(self::NOW + (int) (3.5 * self::DAY))['new']);
        $this->reports(20, -9);
        $this->assertSame(1, $this->run_(self::NOW + (int) (9.5 * self::DAY))['new']);
    }

    public function testChosenRecipientsAndChannels()
    {
        $chosen = $this->recipient(['name' => 'fx chosen', 'email' => 'chosen@example.com']);
        $this->recipient(['name' => 'fx other', 'email' => 'other@example.com']);
        $rule = $this->rule(['all_recipients' => 0, 'send_sms' => 0]);
        DB::table('alert_rule_recipients')->insert(['rule_id' => $rule, 'recipient_id' => $chosen]);
        $this->reports(5, 1);

        $this->run_();
        $this->deliver();

        $this->assertSame(['chosen@example.com'], array_column($this->sent, 'address'));
    }

    public function testFailureIsRecordedAndRetriedAtMostThreeTimes()
    {
        $this->broken = ['sms'];
        $this->rule();
        $this->recipient();
        $this->reports(5, 1);

        $this->run_();
        $this->deliver();
        $sms = function () {
            return DB::table('alert_deliveries')->where('channel', 'sms')->orderByDesc('id')->first();
        };
        $this->assertSame('failed', $sms()->status);
        $this->assertSame('sms is down', $sms()->error);

        // not before ten minutes have passed
        DB::table('alert_deliveries')->where('id', $sms()->id)->update(['updated_at' => self::NOW]);
        $this->assertSame(0, $this->run_(self::NOW + 60)['retried']);
        foreach ([2, 3] as $attempt) {
            DB::table('alert_deliveries')->where('id', $sms()->id)->update(['updated_at' => 0, 'created_at' => self::NOW]);
            Queue::fake();
            $this->assertSame(1, $this->run_(self::NOW + 60)['retried']);
            $this->deliver();
            $this->assertSame($attempt, (int) $sms()->attempts);
        }
        DB::table('alert_deliveries')->where('id', $sms()->id)->update(['updated_at' => 0]);
        $this->assertSame(0, $this->run_(self::NOW + 60)['retried']);
        $this->assertCount(1, $this->sent); // the email, once
    }

    public function testRulesAndRecipientsNeedManageAlertRulesAndNoCountyLimit()
    {
        $this->getJson('/api/v5/reports/alerts/rules')->assertStatus(401);
        $this->user(['Access analysis']);
        $this->getJson('/api/v5/reports/alerts/rules')->assertStatus(403);
        $this->getJson('/api/v5/reports/alerts/recipients')->assertStatus(403);
        $this->postJson('/api/v5/reports/alerts/recipients', [])->assertStatus(403);
        $this->user(['Access analysis', 'Manage alert rules'], ['Nimba']);
        $this->getJson('/api/v5/reports/alerts/recipients')->assertStatus(403);
        $this->user(['Manage alert rules']);
        $this->getJson('/api/v5/reports/alerts/recipients')->assertStatus(200);
    }

    public function testManageRecipientsAndRules()
    {
        $this->admin();
        $base = '/api/v5/reports/alerts/';
        $this->postJson($base . 'recipients', ['name' => 'fx a', 'active' => true])->assertStatus(422)
            ->assertJsonPath('errors.0.message', 'Give an email address or a phone number.');
        $this->postJson($base . 'recipients', ['name' => 'fx a', 'phone' => 'call me', 'active' => true])->assertStatus(422);
        $person = $this->postJson($base . 'recipients', ['name' => 'fx a', 'phone' => '+231 77 000-0000', 'active' => true])
            ->assertStatus(201)->assertJsonPath('phone', '+231770000000')->json();

        $rule = [
            'name' => 'fx made', 'county' => 'Fxland', 'district' => '', 'tag_id' => null, 'window_days' => 3,
            'multiplier' => 2.5, 'baseline_days' => 28, 'min_count' => 4, 'cooldown_days' => 3, 'send_email' => false,
            'send_sms' => true, 'all_recipients' => false, 'active' => false, 'recipient_ids' => [$person['id']],
        ];
        $this->postJson($base . 'rules', ['min_count' => 0] + $rule)->assertStatus(422)
            ->assertJsonPath('errors.0.message', 'Min count must be at least 1.');
        $made = $this->postJson($base . 'rules', $rule)->assertStatus(201)->json();
        $this->assertSame([$person['id']], $made['recipient_ids']);
        $this->putJson($base . "rules/{$made['id']}", ['min_count' => 9] + $rule)
            ->assertStatus(200)->assertJsonPath('min_count', 9);

        $this->postJson($base . "recipients/{$person['id']}/test")->assertStatus(200)
            ->assertJsonPath('results.0.channel', 'sms')->assertJsonPath('results.0.status', 'sent');
        $this->broken = ['sms'];
        $this->postJson($base . "recipients/{$person['id']}/test")->assertJsonPath('results.0.error', 'sms is down');

        $this->deleteJson($base . "recipients/{$person['id']}")->assertStatus(200);
        $this->deleteJson($base . "rules/{$made['id']}")->assertStatus(200);
        $this->deleteJson($base . "rules/{$made['id']}")->assertStatus(404);
    }

    public function testHistoryIsScopedAndHidesAddressesFromViewers()
    {
        $this->rule(['county' => '']);
        $this->recipient();
        $this->reports(5, 1);
        $this->reports(5, 1, ['county' => 'Fxother', 'district' => 'East']);
        $this->run_();

        $this->admin();
        $all = $this->getJson('/api/v5/reports/alerts/events?limit=100')->assertStatus(200)->json('results');
        $mine = array_values(array_filter($all, function ($e) {
            return strpos($e['county'], 'Fx') === 0;
        }));
        $this->assertCount(2, $mine);
        $this->assertSame('fx@example.com', $mine[0]['deliveries'][0]['address']);

        $this->user(['Access analysis'], ['Fxother']);
        $r = $this->getJson('/api/v5/reports/alerts/events')->assertStatus(200)->json();
        $this->assertSame(1, $r['total']);
        $this->assertSame('East', $r['results'][0]['district']);
        $this->assertSame(2, $r['results'][0]['pending']);
        $this->assertArrayNotHasKey('deliveries', $r['results'][0]);
    }
}
