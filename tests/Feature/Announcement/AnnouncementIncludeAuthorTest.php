<?php

namespace Tests\Feature\Announcement;

use App\Jobs\AnnounceScheduledAnnouncementJob;
use App\Models\Announcement;
use App\Models\InAppNotification;
use App\Models\User;
use App\Services\Announcement\AnnouncementCommentService;
use App\Services\EventConsume\Handlers\AnnouncementUpsertHandler;
use App\Services\EventConsume\Handlers\UserStoreRoleAssignedHandler;
use App\Services\EventConsume\Handlers\UserStoreRoleToggledHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * `include_author` (default true) on any post (everyone, people or roles): false
 * = the author isn't one of its recipients (not in their feed, not counted),
 * but they can still open it, see its comments and get its comment bells.
 * The caller (author) is Dana (9).
 */
class AnnouncementIncludeAuthorTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    private int $nextRoleId = 2000;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-29 08:00:00');
        Queue::fake([AnnounceScheduledAnnouncementJob::class]);
        $this->fakeAuthServer(); // user 9, Dana
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'ahmad@example.com']);
        User::create(['id' => 11, 'name' => 'Sara', 'email' => 'sara@example.com']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function giveRole(int $userId, string $role, bool $active = true): int
    {
        $id = $this->nextRoleId++;

        app(UserStoreRoleAssignedHandler::class)->handle(['assignment' => [
            'id' => $id, 'user_id' => $userId, 'role_id' => 1, 'store_id' => 1,
            'role_name' => $role, 'store_lc_id' => 'S1', 'is_active' => $active,
        ]]);

        return $id;
    }

    private function create(array $payload)
    {
        return $this->postJson('/api/announcements', $payload + ['title' => 'Hello', 'body' => 'World'], $this->headers());
    }

    private function inFeed(int $userId, int $id): bool
    {
        return Announcement::query()->visibleTo($userId)->whereKey($id)->exists();
    }

    private function bells(string $type = 'announcement.created'): array
    {
        return InAppNotification::query()->where('type', $type)->orderBy('user_id')->pluck('user_id')->all();
    }

    public function test_by_default_the_author_is_included_as_before(): void
    {
        $id = $this->create(['audience' => 'users', 'recipient_user_ids' => [10]])
            ->assertCreated()
            ->assertJsonPath('include_author', true)
            ->assertJsonPath('recipients_count', 2)
            ->json('id');

        $this->assertTrue($this->inFeed(9, $id));
    }

    public function test_left_out_the_author_is_not_a_recipient_but_can_still_open_it(): void
    {
        $id = $this->create(['audience' => 'users', 'recipient_user_ids' => [10], 'include_author' => false])
            ->assertCreated()
            ->assertJsonPath('include_author', false)
            ->assertJsonPath('recipients_count', 1)
            ->json('id');

        $this->assertFalse($this->inFeed(9, $id), 'not in the author\'s feed');
        $this->assertTrue($this->inFeed(10, $id));
        $this->assertFalse($this->inFeed(11, $id));
        $this->assertSame([10], $this->bells());

        // Not in their feed, popup or list of unseen…
        $this->getJson('/api/announcements/visible', $this->headers())->assertOk()->assertJsonMissing(['id' => $id]);

        // …but they can still open it, its comments, and mark it seen.
        $this->getJson("/api/announcements/{$id}", $this->headers())->assertOk();
        $this->getJson("/api/announcements/{$id}/comments", $this->headers())->assertOk();
        $this->postJson('/api/announcements/mark-seen', ['announcement_ids' => [$id]], $this->headers())->assertSuccessful();
    }

    public function test_picking_yourself_does_not_override_it(): void
    {
        $this->create(['audience' => 'users', 'recipient_user_ids' => [9, 10], 'include_author' => false])
            ->assertCreated()
            ->assertJsonPath('recipients_count', 1);
    }

    public function test_the_author_still_gets_comment_bells(): void
    {
        $id = $this->create(['audience' => 'users', 'recipient_user_ids' => [10], 'include_author' => false])->json('id');

        app(AnnouncementCommentService::class)->create(Announcement::findOrFail($id), 10, ['body' => 'Nice one']);

        $this->assertSame([9], $this->bells('announcement.comment.new'));
    }

    public function test_a_role_post_leaves_out_the_author_even_with_the_role(): void
    {
        $this->giveRole(9, 'Store Manager');
        $this->giveRole(10, 'Store Manager');
        $this->giveRole(11, 'Shift Lead');

        $id = $this->create(['audience' => 'roles', 'recipient_roles' => ['Store Manager', 'Shift Lead'], 'include_author' => false])
            ->assertCreated()
            ->assertJsonPath('recipients_count', 2)
            ->json('id');

        $this->assertFalse($this->inFeed(9, $id));

        // A role given later (pizzasys event) doesn't bring them in either.
        $this->giveRole(9, 'Shift Lead');
        $this->assertFalse($this->inFeed(9, $id));
        $this->assertSame([10, 11], $this->bells());
    }

    public function test_an_included_author_stays_when_losing_the_role(): void
    {
        $assignment = $this->giveRole(9, 'Store Manager');
        $this->giveRole(10, 'Store Manager');

        $id = $this->create(['audience' => 'roles', 'recipient_roles' => ['Store Manager']])->json('id');

        app(UserStoreRoleToggledHandler::class)->handle(['data' => ['assignment_id' => $assignment, 'after_is_active' => false]]);

        $this->assertTrue($this->inFeed(9, $id));
    }

    public function test_it_can_be_turned_off_and_on_in_an_edit_without_a_bell(): void
    {
        $id = $this->create(['audience' => 'users', 'recipient_user_ids' => [10, 11]])->json('id');

        $this->putJson("/api/announcements/{$id}", ['include_author' => false], $this->headers())
            ->assertOk()
            ->assertJsonPath('include_author', false)
            ->assertJsonPath('recipients_count', 2);
        $this->assertFalse($this->inFeed(9, $id));
        $this->assertTrue($this->inFeed(10, $id) && $this->inFeed(11, $id), 'the picked people stay');

        $this->putJson("/api/announcements/{$id}", ['include_author' => true], $this->headers())
            ->assertOk()
            ->assertJsonPath('recipients_count', 3);
        $this->assertTrue($this->inFeed(9, $id));

        $this->assertSame([10, 11], $this->bells(), 'nobody belled again, never the author');
        $this->assertSame([], $this->bells('announcement.updated'));
    }

    public function test_it_is_kept_when_the_list_or_roles_change(): void
    {
        $this->giveRole(10, 'Store Manager');
        $this->giveRole(11, 'Shift Lead');

        $id = $this->create(['audience' => 'users', 'recipient_user_ids' => [10], 'include_author' => false])->json('id');

        $this->putJson("/api/announcements/{$id}", ['recipient_user_ids' => [10, 11]], $this->headers())
            ->assertOk()->assertJsonPath('recipients_count', 2);

        $this->putJson("/api/announcements/{$id}", ['audience' => 'roles', 'recipient_roles' => ['Shift Lead']], $this->headers())
            ->assertOk()->assertJsonPath('recipients_count', 1);

        $this->assertFalse($this->inFeed(9, $id));
    }

    public function test_an_everyone_post_can_leave_out_the_author_too(): void
    {
        $id = $this->create(['include_author' => false])
            ->assertCreated()
            ->assertJsonPath('audience', 'everyone')
            ->assertJsonPath('include_author', false)
            ->json('id');

        $this->assertFalse($this->inFeed(9, $id), 'not in the author\'s feed');
        $this->assertTrue($this->inFeed(10, $id) && $this->inFeed(11, $id), 'everyone else sees it');
        $this->assertSame([10, 11], $this->bells(), 'everyone is belled but the author');

        $this->getJson('/api/announcements/visible', $this->headers())->assertOk()->assertJsonMissing(['id' => $id]);
        $this->getJson('/api/announcements/unseen', $this->headers())->assertOk()->assertJsonMissing(['id' => $id]);

        // Still opens it, and the report doesn't count them.
        $this->getJson("/api/announcements/{$id}", $this->headers())->assertOk();
        $this->getJson("/api/announcements/reports/{$id}", $this->headers())
            ->assertOk()->assertJsonPath('summary.audience_count', 2);
    }

    public function test_an_everyone_post_can_be_turned_off_and_on_in_an_edit(): void
    {
        $id = $this->create([])->assertJsonPath('include_author', true)->json('id');
        $this->assertTrue($this->inFeed(9, $id));

        $this->putJson("/api/announcements/{$id}", ['include_author' => false], $this->headers())
            ->assertOk()->assertJsonPath('include_author', false);
        $this->assertFalse($this->inFeed(9, $id));
        $this->assertTrue($this->inFeed(10, $id));

        $this->putJson("/api/announcements/{$id}", ['include_author' => true], $this->headers())->assertOk();
        $this->assertTrue($this->inFeed(9, $id));
        $this->assertSame([], $this->bells('announcement.updated'));
    }

    public function test_it_is_kept_when_an_everyone_post_changes_audience(): void
    {
        $id = $this->create(['include_author' => false])->json('id');

        $this->putJson("/api/announcements/{$id}", ['audience' => 'users', 'recipient_user_ids' => [10]], $this->headers())
            ->assertOk()->assertJsonPath('recipients_count', 1);
        $this->assertFalse($this->inFeed(9, $id));

        $this->putJson("/api/announcements/{$id}", ['audience' => 'everyone'], $this->headers())->assertOk();
        $this->assertFalse($this->inFeed(9, $id));
        $this->assertTrue($this->inFeed(11, $id));
    }

    public function test_it_cannot_be_set_on_a_courses_post(): void
    {
        app(AnnouncementUpsertHandler::class)->handle(['data' => [
            'source' => 'toolbox.course', 'source_ref' => '1', 'title' => 'Course', 'users' => [9], 'version' => 1000,
        ]]);

        $this->putJson('/api/announcements/'.Announcement::sole()->id, ['include_author' => false], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('audience');
    }
}
