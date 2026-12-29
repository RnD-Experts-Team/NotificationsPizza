<?php

namespace Tests\Feature\Announcement;

use App\Jobs\AnnounceScheduledAnnouncementJob;
use App\Models\Announcement;
use App\Models\InAppNotification;
use App\Models\User;
use App\Models\UserStoreRole;
use App\Services\EventConsume\Handlers\AnnouncementUpsertHandler;
use App\Services\EventConsume\Handlers\UserStoreRoleAssignedHandler;
use App\Services\EventConsume\Handlers\UserStoreRoleBulkAssignedHandler;
use App\Services\EventConsume\Handlers\UserStoreRoleRemovedHandler;
use App\Services\EventConsume\Handlers\UserStoreRoleToggledHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * A post for roles: `audience` "roles" + `recipient_roles` (+ optional
 * `recipient_store_ids`). Its people = everyone with those roles (in those
 * stores) + the author, and the list follows role changes from pizzasys.
 * The caller is Dana (9).
 */
class AnnouncementRoleAudienceTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    private int $nextRoleId = 1000;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-29 08:00:00');
        Queue::fake([AnnounceScheduledAnnouncementJob::class]);
        $this->fakeAuthServer(); // user 9, Dana
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'ahmad@example.com']);
        User::create(['id' => 11, 'name' => 'Sara', 'email' => 'sara@example.com']);
        User::create(['id' => 12, 'name' => 'Lina', 'email' => 'lina@example.com']);
        User::create(['id' => 13, 'name' => 'Omar', 'email' => 'omar@example.com']);

        $this->giveRole(10, 'Store Manager', 'S1');
        $this->giveRole(11, 'Store Manager', 'S2');
        $this->giveRole(12, 'Shift Lead', 'S1');
        $this->giveRole(13, 'Store Manager', 'all'); // all stores
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** As pizzasys would: through the assigned-event handler. Returns the assignment id. */
    private function giveRole(int $userId, string $role, string $store): int
    {
        $id = $this->nextRoleId++;

        app(UserStoreRoleAssignedHandler::class)->handle(['assignment' => [
            'id' => $id, 'user_id' => $userId, 'role_id' => 1, 'store_id' => 1,
            'role_name' => $role, 'store_lc_id' => $store, 'is_active' => true,
        ]]);

        return $id;
    }

    private function create(array $payload)
    {
        return $this->postJson('/api/announcements', $payload + ['title' => 'Hello', 'body' => 'World'], $this->headers());
    }

    private function createForRoles(array $roles, array $stores = [], array $payload = []): int
    {
        return $this->create($payload + ['audience' => 'roles', 'recipient_roles' => $roles, 'recipient_store_ids' => $stores])
            ->assertCreated()->json('id');
    }

    private function bells(string $type = 'announcement.created'): array
    {
        return InAppNotification::query()->where('type', $type)->orderBy('user_id')->pluck('user_id')->all();
    }

    /** @return array<int, int> who can see the post, of users 9–13 */
    private function viewers(int $id): array
    {
        return array_values(array_filter([9, 10, 11, 12, 13], fn ($u) => Announcement::query()->visibleTo($u)->whereKey($id)->exists()));
    }

    // ── Create ────────────────────────────────────────────────────────────

    public function test_a_post_for_a_role_is_seen_and_belled_by_that_role_only(): void
    {
        $id = $this->create(['audience' => 'roles', 'recipient_roles' => ['Store Manager']])
            ->assertCreated()
            ->assertJsonPath('audience', 'roles')
            ->assertJsonPath('audience_roles', ['Store Manager'])
            ->assertJsonPath('audience_store_ids', [])
            ->assertJsonPath('recipients_count', 4) // 10, 11, 13 + the author
            ->json('id');

        $this->assertSame([9, 10, 11, 13], $this->viewers($id));
        $this->assertSame([10, 11, 13], $this->bells(), 'not Lina (Shift Lead), not the author');
    }

    public function test_stores_limit_it_and_all_stores_people_count_everywhere(): void
    {
        $id = $this->createForRoles(['Store Manager', 'Shift Lead'], ['S1']);

        // 10 (Manager S1), 12 (Shift Lead S1), 13 (Manager, all stores); not 11 (S2).
        $this->assertSame([9, 10, 12, 13], $this->viewers($id));
        $this->assertSame([10, 12, 13], $this->bells());
    }

    public function test_a_scheduled_role_post_bells_at_its_start_time(): void
    {
        $id = $this->createForRoles(['Shift Lead'], [], ['starts_at' => '2026-12-29 09:00:00']);
        $this->assertSame([], $this->bells());

        Carbon::setTestNow('2026-12-29 09:00:00');
        foreach (Queue::pushed(AnnounceScheduledAnnouncementJob::class) as $job) {
            app()->call([$job, 'handle']);
        }

        $this->assertSame([12], $this->bells());
        $this->assertSame([9, 12], $this->viewers($id));
    }

    // ── The list follows role changes ─────────────────────────────────────

    public function test_someone_given_the_role_later_sees_it_and_gets_the_bell(): void
    {
        $id = $this->createForRoles(['Shift Lead']);
        $this->assertSame([12], $this->bells());

        $this->giveRole(11, 'Shift Lead', 'S2');

        $this->assertSame([9, 11, 12], $this->viewers($id));
        $this->assertSame([11, 12], $this->bells(), 'Sara belled once, Lina not again');

        // A second assignment of the same role (another store) rings nothing new.
        $this->giveRole(11, 'Shift Lead', 'S3');
        $this->assertSame([11, 12], $this->bells());
    }

    public function test_someone_given_the_role_before_a_scheduled_post_starts_is_belled_at_its_start(): void
    {
        $id = $this->createForRoles(['Shift Lead'], [], ['starts_at' => '2026-12-29 09:00:00']);
        $this->giveRole(11, 'Shift Lead', 'S2');
        $this->assertSame([], $this->bells(), 'not before it starts');

        Carbon::setTestNow('2026-12-29 09:00:00');
        foreach (Queue::pushed(AnnounceScheduledAnnouncementJob::class) as $job) {
            app()->call([$job, 'handle']);
        }

        $this->assertSame([11, 12], $this->bells());
    }

    public function test_someone_who_loses_the_role_loses_access(): void
    {
        $assignment = $this->giveRole(11, 'Shift Lead', 'S2');
        $id = $this->createForRoles(['Shift Lead']);
        $this->assertSame([9, 11, 12], $this->viewers($id));

        app(UserStoreRoleRemovedHandler::class)->handle(['data' => ['assignment_id' => $assignment]]);

        $this->assertSame([9, 12], $this->viewers($id));
    }

    public function test_a_role_turned_off_and_on_again_removes_then_restores_without_a_second_bell(): void
    {
        $assignment = $this->giveRole(11, 'Shift Lead', 'S2');
        $id = $this->createForRoles(['Shift Lead']);

        app(UserStoreRoleToggledHandler::class)->handle(['data' => ['assignment_id' => $assignment, 'after_is_active' => false]]);
        $this->assertSame([9, 12], $this->viewers($id));

        app(UserStoreRoleToggledHandler::class)->handle(['data' => ['assignment_id' => $assignment, 'after_is_active' => true]]);
        $this->assertSame([9, 11, 12], $this->viewers($id));
        $this->assertSame([11, 12], $this->bells(), 'Sara already had it');
    }

    public function test_a_bulk_assignment_adds_everyone_in_it(): void
    {
        $this->giveRole(12, 'Trainer', 'S1');
        $id = $this->createForRoles(['Trainer']);

        app(UserStoreRoleBulkAssignedHandler::class)->handle(['assignments' => [
            ['id' => 2001, 'user_id' => 10, 'role_id' => 2, 'role_name' => 'Trainer', 'store_lc_id' => 'S1'],
            ['id' => 2002, 'user_id' => 11, 'role_id' => 2, 'role_name' => 'Trainer', 'store_lc_id' => 'S2'],
        ]]);

        $this->assertSame([9, 10, 11, 12], $this->viewers($id));
        $this->assertSame([10, 11, 12], $this->bells());
    }

    public function test_a_bulk_assignment_in_the_pizzasys_shape_works(): void
    {
        // pizzasys's bulk_assigned event: user_id once, next to the list.
        $this->giveRole(12, 'Trainer', 'S1');
        $id = $this->createForRoles(['Trainer']);

        app(UserStoreRoleBulkAssignedHandler::class)->handle(['data' => [
            'user_id' => 11,
            'count' => 2,
            'assignments' => [
                ['id' => 3001, 'role_id' => 2, 'store_id' => 5, 'role_name' => 'Trainer', 'store_lc_id' => 'S2', 'is_active' => true],
                ['id' => 3002, 'role_id' => 3, 'store_id' => 5, 'role_name' => 'Cook', 'store_lc_id' => 'S2', 'is_active' => true],
            ],
        ]]);

        $this->assertSame(2, UserStoreRole::query()->where('user_id', 11)->whereIn('id', [3001, 3002])->count());
        $this->assertSame([9, 11, 12], $this->viewers($id));
        $this->assertSame([11, 12], $this->bells());
    }

    public function test_the_author_stays_even_without_the_role(): void
    {
        $id = $this->createForRoles(['Shift Lead']);

        $this->giveRole(9, 'Shift Lead', 'S1');
        $assignment = UserStoreRole::query()->where('user_id', 9)->value('id');
        app(UserStoreRoleRemovedHandler::class)->handle(['data' => ['assignment_id' => $assignment]]);

        $this->assertContains(9, $this->viewers($id));
    }

    public function test_a_deleted_user_leaves_the_posts_people(): void
    {
        $id = $this->createForRoles(['Store Manager']); // 9, 10, 11, 13

        app(\App\Services\EventConsume\Handlers\UserDeletedHandler::class)->handle(['data' => ['user_id' => 11]]);

        $this->assertSame(0, UserStoreRole::query()->where('user_id', 11)->count());
        $this->getJson('/api/announcements?per_page=50', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.0.recipients_count', 3);
    }

    public function test_an_ended_post_is_left_alone(): void
    {
        $id = $this->createForRoles(['Shift Lead'], [], ['ends_at' => '2026-12-29 10:00:00']);
        Carbon::setTestNow('2026-12-29 11:00:00');

        $this->giveRole(11, 'Shift Lead', 'S2');

        $this->assertSame([9, 12], $this->viewers($id));
    }

    // ── Edit ──────────────────────────────────────────────────────────────

    public function test_editing_the_roles_bells_new_people_and_removes_others(): void
    {
        $id = $this->createForRoles(['Shift Lead']);

        $this->putJson("/api/announcements/{$id}", ['recipient_roles' => ['Store Manager']], $this->headers())
            ->assertOk()
            ->assertJsonPath('audience', 'roles')
            ->assertJsonPath('audience_roles', ['Store Manager']);

        $this->assertSame([9, 10, 11, 13], $this->viewers($id));
        $this->assertSame([10, 11, 12, 13], $this->bells());
    }

    public function test_editing_only_the_stores_keeps_the_roles(): void
    {
        $id = $this->createForRoles(['Store Manager']);

        $this->putJson("/api/announcements/{$id}", ['recipient_store_ids' => ['S2']], $this->headers())
            ->assertOk()
            ->assertJsonPath('audience_roles', ['Store Manager'])
            ->assertJsonPath('audience_store_ids', ['S2']);

        $this->assertSame([9, 11, 13], $this->viewers($id));
    }

    public function test_switching_between_roles_users_and_everyone(): void
    {
        $id = $this->createForRoles(['Shift Lead']);

        $this->putJson("/api/announcements/{$id}", ['audience' => 'users', 'recipient_user_ids' => [10]], $this->headers())
            ->assertOk()->assertJsonPath('audience', 'users')->assertJsonPath('audience_roles', null);
        $this->assertSame([9, 10], $this->viewers($id));

        // A role change no longer touches a "users" post.
        $this->giveRole(11, 'Shift Lead', 'S2');
        $this->assertSame([9, 10], $this->viewers($id));

        $this->putJson("/api/announcements/{$id}", ['audience' => 'roles', 'recipient_roles' => ['Shift Lead']], $this->headers())
            ->assertOk()->assertJsonPath('audience', 'roles')->assertJsonPath('audience_store_ids', []);
        $this->assertSame([9, 11, 12], $this->viewers($id));

        $this->putJson("/api/announcements/{$id}", ['audience' => 'everyone'], $this->headers())
            ->assertOk()->assertJsonPath('audience', 'everyone')->assertJsonPath('audience_roles', null);
        $this->assertSame([9, 10, 11, 12, 13], $this->viewers($id));
    }

    public function test_roles_and_stores_are_kept_in_their_own_tables(): void
    {
        $id = $this->createForRoles(['Store Manager', 'Shift Lead'], ['S1']);

        $this->assertEqualsCanonicalizing(['Store Manager', 'Shift Lead'],
            \DB::table('announcement_audience_roles')->where('announcement_id', $id)->pluck('role_name')->all());
        $this->assertSame(['S1'], \DB::table('announcement_audience_stores')->where('announcement_id', $id)->pluck('store_id')->all());

        // Only what changed is written: Shift Lead's row stays the same row.
        $kept = \DB::table('announcement_audience_roles')->where(['announcement_id' => $id, 'role_name' => 'Shift Lead'])->value('id');
        $this->putJson("/api/announcements/{$id}", ['recipient_roles' => ['Shift Lead', 'Trainer'], 'recipient_store_ids' => []], $this->headers())
            ->assertUnprocessable(); // nobody has Trainer
        $this->putJson("/api/announcements/{$id}", ['recipient_roles' => ['Shift Lead'], 'recipient_store_ids' => []], $this->headers())->assertOk();
        $this->assertSame([$kept], \DB::table('announcement_audience_roles')->where('announcement_id', $id)->pluck('id')->all());
        $this->assertSame(0, \DB::table('announcement_audience_stores')->where('announcement_id', $id)->count());

        // Leaving "roles" empties both; deleting the post too (cascade).
        $this->putJson("/api/announcements/{$id}", ['audience' => 'everyone'], $this->headers())->assertOk();
        $this->assertSame(0, \DB::table('announcement_audience_roles')->where('announcement_id', $id)->count());

        $other = $this->createForRoles(['Shift Lead'], ['S1']);
        $this->deleteJson("/api/announcements/{$other}", [], $this->headers())->assertSuccessful();
        $this->assertSame(0, \DB::table('announcement_audience_roles')->count());
        $this->assertSame(0, \DB::table('announcement_audience_stores')->count());
    }

    public function test_an_everyone_post_switched_to_roles_sends_no_second_new_bell(): void
    {
        $id = $this->create([])->assertCreated()->json('id');
        $before = $this->bells(); // everyone

        $this->putJson("/api/announcements/{$id}", ['audience' => 'roles', 'recipient_roles' => ['Shift Lead']], $this->headers())->assertOk();

        $this->assertSame($before, $this->bells(), 'no second "new" bell');
        $this->assertSame([9, 12], $this->viewers($id));
    }

    // ── Validation ────────────────────────────────────────────────────────

    public function test_invalid_role_audiences_are_refused(): void
    {
        $this->create(['audience' => 'roles'])->assertUnprocessable()->assertJsonValidationErrors('recipient_roles');
        $this->create(['audience' => 'roles', 'recipient_roles' => []])->assertUnprocessable()->assertJsonValidationErrors('recipient_roles');
        $this->create(['audience' => 'roles', 'recipient_roles' => ['Nobody Role']])
            ->assertUnprocessable()->assertJsonValidationErrors('recipient_roles');
        $this->create(['audience' => 'roles', 'recipient_roles' => ['Shift Lead', 'Shift Lead']])
            ->assertUnprocessable()->assertJsonValidationErrors('recipient_roles.1');
        $this->create(['audience' => 'users', 'recipient_user_ids' => [10], 'recipient_roles' => ['Shift Lead']])
            ->assertUnprocessable()->assertJsonValidationErrors('recipient_roles');
        $this->create(['recipient_roles' => ['Shift Lead']]) // audience left as everyone
            ->assertUnprocessable()->assertJsonValidationErrors('recipient_roles');
        $this->create(['audience' => 'roles', 'recipient_roles' => ['Shift Lead'], 'recipient_user_ids' => [10]])
            ->assertUnprocessable()->assertJsonValidationErrors('recipient_user_ids');

        // Empty role fields next to another audience are fine.
        $this->create(['audience' => 'everyone', 'recipient_roles' => [], 'recipient_store_ids' => null])->assertCreated();
    }

    public function test_a_courses_post_cannot_be_switched_to_roles(): void
    {
        app(AnnouncementUpsertHandler::class)->handle(['data' => [
            'source' => 'toolbox.course', 'source_ref' => '1', 'title' => 'Course', 'users' => [9], 'version' => 1000,
        ]]);
        $post = Announcement::sole();

        $this->putJson("/api/announcements/{$post->id}", ['audience' => 'roles', 'recipient_roles' => ['Shift Lead']], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('audience');

        // Courses posts are never touched by role changes.
        $this->giveRole(11, 'Shift Lead', 'S2');
        $this->assertSame('users', $post->fresh()->audience);
    }

    // ── Pickers ───────────────────────────────────────────────────────────

    public function test_the_roles_picker_lists_roles_with_people_counts(): void
    {
        $this->giveRole(10, 'Store Manager', 'S3'); // a second store: still one person

        $this->getJson('/api/announcements/audience/roles', $this->headers())
            ->assertOk()
            ->assertExactJson(['data' => [
                ['name' => 'Shift Lead', 'users_count' => 1],
                ['name' => 'Store Manager', 'users_count' => 3],
            ]]);
    }

    public function test_the_stores_picker_lists_stores_for_the_chosen_roles(): void
    {
        $this->getJson('/api/announcements/audience/stores?role[]=Store%20Manager', $this->headers())
            ->assertOk()
            ->assertExactJson(['data' => [
                ['id' => 'S1', 'users_count' => 1],
                ['id' => 'S2', 'users_count' => 1],
            ]]); // 13 has all stores: not tied to one

        $this->getJson('/api/announcements/audience/stores', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.0', ['id' => 'S1', 'users_count' => 2]);
    }
}
