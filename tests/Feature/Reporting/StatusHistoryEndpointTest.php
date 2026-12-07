<?php

namespace Tests\Feature\Reporting;

use Illuminate\Support\Facades\DB;
use Ushahidi\Authzn\GenericUser;
use Ushahidi\Tests\TestCase;

/**
 * Needs a migrated database (use ushahidi_test, see REPORTING.md).
 */
class StatusHistoryEndpointTest extends TestCase
{
    const URL = '/api/v5/reports/status-history';

    private $postId;
    private $createdUsers = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->postId = DB::table('posts')->insertGetId([
            'type' => 'report',
            'title' => 'secret title',
            'author_email' => 'reporter@example.com',
            'status' => 'draft',
            'created' => time(),
            'locale' => 'en_US',
            'base_language' => 'en_US',
        ]);
        // Known history: two incident_status changes on different days, one mapping row.
        DB::table('incident_status_history')->where('post_id', $this->postId)->delete();
        DB::table('incident_status_history')->insert([
            ['post_id' => $this->postId, 'field' => 'incident_status', 'from_value' => null,
                'to_value' => 'unverified', 'user_id' => null, 'changed_at' => 1700000000, 'origin' => 'live'],
            ['post_id' => $this->postId, 'field' => 'incident_status', 'from_value' => 'unverified',
                'to_value' => 'verified', 'user_id' => 1, 'changed_at' => 1700100000, 'origin' => 'live'],
            ['post_id' => $this->postId, 'field' => 'status', 'from_value' => 'responded',
                'to_value' => 'published', 'user_id' => null, 'changed_at' => 1700200000, 'origin' => 'mapping'],
        ]);
    }

    protected function tearDown(): void
    {
        DB::table('posts')->where('id', $this->postId)->delete();
        DB::table('users')->whereIn('id', $this->createdUsers)->delete();
        parent::tearDown();
    }

    private function actAsAdmin()
    {
        $this->actingAs(new GenericUser(['id' => 1, 'role' => 'admin']), 'api');
    }

    public function testRequiresLogin()
    {
        $this->getJson(self::URL)->assertStatus(401);
    }

    public function testRefusesAUserWithoutAccessAnalysis()
    {
        $id = DB::table('users')->insertGetId([
            'email' => 'history-test-' . uniqid() . '@example.com',
            'realname' => 'History Test',
            'password' => 'x',
            'role' => 'user',
            'created' => time(),
        ]);
        $this->createdUsers[] = $id;
        $this->actingAs(new GenericUser(['id' => $id, 'role' => 'user']), 'api');

        $this->getJson(self::URL . '?post_id=' . $this->postId)->assertStatus(403);
    }

    public function testListsChangesNewestFirstWithoutPostDetails()
    {
        $this->actAsAdmin();

        $response = $this->getJson(self::URL . '?post_id=' . $this->postId)->assertStatus(200);
        $body = $response->json();

        $this->assertSame(3, $body['meta']['total']);
        $this->assertSame(
            ['status', 'incident_status', 'incident_status'],
            array_column($body['results'], 'field')
        );
        $this->assertSame('verified', $body['results'][1]['to']);
        $this->assertSame('unverified', $body['results'][1]['from']);
        $this->assertSame(1, $body['results'][1]['user_id']);
        $this->assertSame('2023-11-16T02:00:00+00:00', $body['results'][1]['changed_at']);
        $this->assertStringNotContainsString('secret title', $response->getContent());
        $this->assertStringNotContainsString('reporter@example.com', $response->getContent());
    }

    public function testNamesWhoChangedAStatusButNotWhoCreatedTheReport()
    {
        $author = $this->createdUsers[] = DB::table('users')->insertGetId([
            'email' => 'history-author-' . uniqid() . '@example.com', 'realname' => '=Reporter Person',
            'password' => 'x', 'role' => 'user', 'created' => time(),
        ]);
        DB::table('posts')->where('id', $this->postId)->update(['user_id' => $author, 'created' => 1699000000]);
        $row = ['post_id' => $this->postId, 'user_id' => $author, 'origin' => 'live'];
        DB::table('incident_status_history')->insert([
            // creation, then an automatic publish in the same moment
            $row + ['field' => 'status', 'from_value' => null, 'to_value' => 'draft', 'changed_at' => 1699000000],
            $row + ['field' => 'status', 'from_value' => 'draft', 'to_value' => 'published', 'changed_at' => 1699000002],
            // the same person changing it a day later is an ordinary change
            $row + ['field' => 'status', 'from_value' => 'published', 'to_value' => 'draft', 'changed_at' => 1699090000],
        ]);
        $this->actAsAdmin();

        $response = $this->getJson(self::URL . '?post_id=' . $this->postId)->assertStatus(200);
        $byTime = array_column($response->json('results'), null, 'changed_at');
        $at = function (int $t) use ($byTime) {
            $r = $byTime[gmdate('Y-m-d\TH:i:s+00:00', $t)];
            return [$r['user_id'], $r['user_name']];
        };

        $this->assertSame([null, null], $at(1699000000));
        $this->assertSame([null, null], $at(1699000002));
        $this->assertSame([$author, '=Reporter Person'], $at(1699090000));
        $this->assertSame(DB::table('users')->where('id', 1)->value('realname'), $at(1700100000)[1]);
        $this->assertStringNotContainsString('history-author-', $response->getContent());

        $csv = $this->get(self::URL . '?format=csv&post_id=' . $this->postId)->streamedContent();
        $this->assertStringContainsString("\"'=Reporter Person\"", $csv); // not run as a formula
        $this->assertStringNotContainsString('history-author-', $csv);
    }

    public function testFilters()
    {
        $this->actAsAdmin();
        $base = self::URL . '?post_id=' . $this->postId;

        $this->assertSame(2, $this->getJson($base . '&field=incident_status')->json('meta.total'));
        $this->assertSame(1, $this->getJson($base . '&origin=mapping')->json('meta.total'));
        $this->assertSame(1, $this->getJson($base . '&from=1700050000&to=1700150000')->json('meta.total'));
        // a date as `to` covers that whole day: 1700200000 is 2023-11-17 05:46:40 UTC
        $this->assertSame(3, $this->getJson($base . '&to=2023-11-17')->json('meta.total'));
        $this->assertSame(0, $this->getJson($base . '&from=2023-11-18')->json('meta.total'));
        $this->assertSame(1, $this->getJson($base . '&limit=1')->json('meta.limit'));
        $this->assertCount(1, $this->getJson($base . '&limit=1&offset=2')->json('results'));
    }

    public function testRejectsBadFilters()
    {
        $this->actAsAdmin();

        $this->getJson(self::URL . '?field=bogus')->assertStatus(422);
        $this->getJson(self::URL . '?from=not-a-date')->assertStatus(422);
    }

    public function testCsvOutput()
    {
        $this->actAsAdmin();

        $response = $this->get(self::URL . '?format=csv&post_id=' . $this->postId)->assertStatus(200);
        $lines = array_values(array_filter(explode("\n", $response->streamedContent())));

        $this->assertSame('id,post_id,field,from,to,user_id,user_name,changed_at,origin', $lines[0]);
        $this->assertCount(4, $lines);
        $this->assertStringContainsString(',incident_status,unverified,verified,1,', $lines[2]);
    }
}
