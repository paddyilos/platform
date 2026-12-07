<?php

namespace Tests\Unit\Modules\V5\Reporting;

use Illuminate\Support\Facades\DB;
use Ushahidi\Authzn\GenericUser;
use Ushahidi\Modules\V5\Models\Post\Post;
use Ushahidi\Tests\TestCase;

/**
 * Needs a migrated database (use ushahidi_test, see REPORTING.md).
 */
class StatusHistoryActorTest extends TestCase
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

    private function makePost(): int
    {
        return DB::table('posts')->insertGetId([
            'type' => 'report',
            'title' => 'actor test',
            'status' => 'draft',
            'created' => time(),
            'locale' => 'en_US',
            'base_language' => 'en_US',
        ]);
    }

    private function lastChange(int $postId, string $field): array
    {
        return (array) DB::table('incident_status_history')
            ->where('post_id', $postId)->where('field', $field)
            ->orderByDesc('id')->first();
    }

    public function testEloquentSaveRecordsTheAuthenticatedUser()
    {
        $id = $this->makePost();
        $this->actingAs(new GenericUser(['id' => 1, 'role' => 'admin']), 'api');

        $post = Post::find($id);
        $post->setAttribute('incident_status', 'verified');
        $post->save();

        $row = $this->lastChange($id, 'incident_status');
        $this->assertSame('verified', $row['to_value']);
        $this->assertSame(1, (int) $row['user_id']);
    }

    public function testANewDraftRecordsWhoCreatedIt()
    {
        $this->actingAs(new GenericUser(['id' => 1, 'role' => 'admin']), 'api');

        $post = Post::create([
            'type' => 'report', 'title' => 'actor create test', 'slug' => 'actor-create-' . uniqid(),
            'status' => 'draft', 'locale' => 'en_US', 'base_language' => 'en_US', 'created' => time(),
        ]);

        $this->assertSame(1, (int) $this->lastChange($post->id, 'status')['user_id']);
    }

    public function testEloquentSaveWithoutUserRecordsNoActor()
    {
        $id = $this->makePost();

        $post = Post::find($id);
        $post->setAttribute('status', 'published');
        $post->save();

        $row = $this->lastChange($id, 'status');
        $this->assertSame('published', $row['to_value']);
        $this->assertNull($row['user_id']);
    }

    public function testActorDoesNotLeakIntoALaterRawUpdate()
    {
        $id = $this->makePost();
        $this->actingAs(new GenericUser(['id' => 1, 'role' => 'admin']), 'api');

        $post = Post::find($id);
        $post->setAttribute('incident_status', 'verified');
        $post->save();

        DB::table('posts')->where('id', $id)->update(['incident_status' => 'responded']);

        $row = $this->lastChange($id, 'incident_status');
        $this->assertSame('responded', $row['to_value']);
        $this->assertNull($row['user_id']);
    }

    public function testSavingWithoutAStatusChangeLeavesNoHistory()
    {
        $id = $this->makePost();
        $before = DB::table('incident_status_history')->where('post_id', $id)->count();

        $post = Post::find($id);
        $post->setAttribute('title', 'renamed');
        $post->save();

        $this->assertSame($before, DB::table('incident_status_history')->where('post_id', $id)->count());
    }

    /**
     * The full update (PUT) path persists with fill()->save(). Incident Status
     * must stay writable only through PATCH, where its permission is checked.
     */
    public function testMassAssignmentCannotSetIncidentStatus()
    {
        $post = (new Post())->fill(['title' => 'x', 'incident_status' => 'verified']);

        $this->assertNull($post->getAttribute('incident_status'));
    }
}
