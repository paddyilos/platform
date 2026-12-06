<?php

namespace Tests\Unit\Modules\V5\Reporting;

use Illuminate\Support\Facades\DB;
use Ushahidi\Tests\TestCase;

/**
 * Needs a migrated database (use ushahidi_test, see REPORTING.md).
 */
class StatusHistoryTriggerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        DB::statement('SET @reporting_actor_id = NULL, @reporting_origin = NULL');
    }

    protected function tearDown(): void
    {
        DB::statement('SET @reporting_actor_id = NULL, @reporting_origin = NULL');
        DB::rollBack();
        parent::tearDown();
    }

    private function makePost(array $attrs = []): int
    {
        return DB::table('posts')->insertGetId(array_merge([
            'type' => 'report',
            'title' => 'history test',
            'status' => 'draft',
            'created' => time(),
            'locale' => 'en_US',
            'base_language' => 'en_US',
        ], $attrs));
    }

    private function history(int $postId): array
    {
        return DB::table('incident_status_history')
            ->where('post_id', $postId)
            ->orderBy('id')
            ->get()
            ->map(function ($r) {
                return (array) $r;
            })
            ->all();
    }

    public function testInsertRecordsStatusAndOnlyNonNullIncidentStatus()
    {
        $id = $this->makePost();
        $rows = $this->history($id);

        $this->assertCount(1, $rows);
        $this->assertSame('status', $rows[0]['field']);
        $this->assertNull($rows[0]['from_value']);
        $this->assertSame('draft', $rows[0]['to_value']);
        $this->assertSame('live', $rows[0]['origin']);

        $id2 = $this->makePost(['incident_status' => 'unverified']);
        $fields = array_column($this->history($id2), 'to_value', 'field');
        $this->assertSame(['status' => 'draft', 'incident_status' => 'unverified'], $fields);
    }

    public function testRawUpdateRecordsFromAndToWithNoActor()
    {
        $id = $this->makePost();

        DB::table('posts')->where('id', $id)->update(['incident_status' => 'verified']);
        DB::table('posts')->where('id', $id)->update(['incident_status' => 'responded', 'status' => 'published']);

        $rows = $this->history($id);
        $this->assertCount(4, $rows); // insert + 3 changes

        $incident = array_values(array_filter($rows, function ($r) {
            return $r['field'] === 'incident_status';
        }));
        $this->assertSame([null, 'verified'], [$incident[0]['from_value'], $incident[0]['to_value']]);
        $this->assertSame(['verified', 'responded'], [$incident[1]['from_value'], $incident[1]['to_value']]);
        $this->assertNull($incident[0]['user_id']);

        $status = array_values(array_filter($rows, function ($r) {
            return $r['field'] === 'status';
        }));
        $this->assertSame(['draft', 'published'], [$status[1]['from_value'], $status[1]['to_value']]);
    }

    public function testUpdateThatChangesNeitherFieldRecordsNothing()
    {
        $id = $this->makePost(['incident_status' => 'verified']);
        $before = count($this->history($id));

        DB::table('posts')->where('id', $id)->update(['title' => 'renamed', 'incident_status' => 'verified']);

        $this->assertCount($before, $this->history($id));
    }

    public function testClearingIncidentStatusIsRecordedAsNull()
    {
        $id = $this->makePost(['incident_status' => 'verified']);
        DB::table('posts')->where('id', $id)->update(['incident_status' => null]);

        $last = array_values(array_filter($this->history($id), function ($r) {
            return $r['field'] === 'incident_status';
        }));
        $this->assertSame('verified', $last[1]['from_value']);
        $this->assertNull($last[1]['to_value']);
    }

    public function testSessionVariablesSetActorAndOrigin()
    {
        $userId = DB::table('users')->value('id');
        $this->assertNotNull($userId, 'test database needs a user');
        $id = $this->makePost();

        DB::statement('SET @reporting_actor_id = ?, @reporting_origin = ?', [$userId, 'mapping']);
        DB::table('posts')->where('id', $id)->update(['incident_status' => 'verified']);

        $rows = $this->history($id);
        $last = end($rows);
        $this->assertSame($userId, (int) $last['user_id']);
        $this->assertSame('mapping', $last['origin']);
    }

    public function testDeletingAPostRemovesItsHistory()
    {
        $id = $this->makePost();
        DB::table('posts')->where('id', $id)->delete();

        $this->assertSame(0, DB::table('incident_status_history')->where('post_id', $id)->count());
    }
}
