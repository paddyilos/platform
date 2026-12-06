<?php

namespace Tests\Feature\Reporting;

use Illuminate\Support\Facades\DB;
use Ushahidi\Authzn\GenericUser;
use Ushahidi\Tests\TestCase;

/**
 * Needs a migrated database (use ushahidi_test, see REPORTING.md).
 */
class PostStatusHistoryApiTest extends TestCase
{
    /** @var int[] posts created by the test, removed in tearDown */
    private $created = [];

    /** @var int[] users created by the test, removed in tearDown */
    private $createdUsers = [];

    // No wrapping transaction here: the post events open a second (Kohana)
    // connection that would wait on this one's locks. Clean up explicitly
    // instead; history rows go with their post (ON DELETE CASCADE).
    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('SET @reporting_actor_id = NULL, @reporting_origin = NULL');
    }

    protected function tearDown(): void
    {
        DB::table('posts')->whereIn('id', $this->created)->delete();
        DB::table('users')->whereIn('id', $this->createdUsers)->delete();
        DB::statement('SET @reporting_actor_id = NULL, @reporting_origin = NULL');
        parent::tearDown();
    }

    private function makePost(string $status = 'draft'): int
    {
        $id = DB::table('posts')->insertGetId([
            'type' => 'report',
            'title' => 'api test',
            'status' => $status,
            'created' => time(),
            'locale' => 'en_US',
            'base_language' => 'en_US',
        ]);
        $this->created[] = $id;
        return $id;
    }

    private function makeUser(string $role): int
    {
        // The permission check loads the user by id, so the role must exist in the database.
        $id = DB::table('users')->insertGetId([
            'email' => 'history-test-' . uniqid() . '@example.com',
            'realname' => 'History Test',
            'password' => 'x',
            'role' => $role,
            'created' => time(),
        ]);
        $this->createdUsers[] = $id;
        return $id;
    }

    private function changes(int $postId, string $field): array
    {
        return DB::table('incident_status_history')
            ->where('post_id', $postId)->where('field', $field)
            ->orderBy('id')->get()
            ->map(function ($r) {
                return (array) $r;
            })->all();
    }

    public function testPatchByAdminRecordsTheUser()
    {
        $id = $this->makePost();
        $this->actingAs(new GenericUser(['id' => 1, 'role' => 'admin']), 'api');

        $this->patchJson("/api/v5/posts/$id", ['incident_status' => 'verified'])->assertStatus(200);

        $rows = $this->changes($id, 'incident_status');
        $this->assertCount(1, $rows);
        $this->assertSame('verified', $rows[0]['to_value']);
        $this->assertSame(1, (int) $rows[0]['user_id']);
    }

    public function testPatchWithoutThePermissionIsRefusedAndWritesNothing()
    {
        // Published, so the plain user can see it (drafts return 404 to them).
        $id = $this->makePost('published');
        $userId = $this->makeUser('user');
        $this->actingAs(new GenericUser(['id' => $userId, 'role' => 'user']), 'api');

        $this->patchJson("/api/v5/posts/$id", ['incident_status' => 'verified'])->assertStatus(403);

        $this->assertCount(0, $this->changes($id, 'incident_status'));
        $this->assertNull(DB::table('posts')->where('id', $id)->value('incident_status'));
    }

    public function testBulkPatchRecordsTheUserForStatusChanges()
    {
        $id = $this->makePost();
        $this->actingAs(new GenericUser(['id' => 1, 'role' => 'admin']), 'api');

        $this->postJson('/api/v5/posts/bulk', [
            'operation' => 'patch',
            'items' => [['id' => $id, 'status' => 'published']],
        ])->assertStatus(200);

        $rows = $this->changes($id, 'status');
        $last = end($rows);
        $this->assertSame('published', $last['to_value']);
        $this->assertSame(1, (int) $last['user_id']);
    }
}
