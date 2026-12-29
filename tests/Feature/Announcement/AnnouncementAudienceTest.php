<?php

namespace Tests\Feature\Announcement;

use App\Jobs\AnnounceScheduledAnnouncementJob;
use App\Models\Announcement;
use App\Models\AnnouncementRecipient;
use App\Models\InAppNotification;
use App\Models\User;
use App\Services\AnnouncementService;
use App\Services\EventConsume\Handlers\AnnouncementUpsertHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * A post for specific people: `audience` "users" + `recipient_user_ids`.
 * Only they (and the author) see it and get its bells. The caller is Dana (9).
 */
class AnnouncementAudienceTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-24 08:00:00');
        Queue::fake([AnnounceScheduledAnnouncementJob::class]);
        $this->fakeAuthServer(); // user 9, Dana
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'ahmad@example.com']);
        User::create(['id' => 11, 'name' => 'Sara', 'email' => 'sara@example.com']);
        User::create(['id' => 12, 'name' => 'Lina', 'email' => 'lina@example.com']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function create(array $payload)
    {
        return $this->postJson('/api/announcements', $payload + ['title' => 'Hello', 'body' => 'World'], $this->headers());
    }

    private function createFor(array $userIds, array $payload = []): int
    {
        return $this->create($payload + ['audience' => 'users', 'recipient_user_ids' => $userIds])->assertCreated()->json('id');
    }

    private function bells(string $type = 'announcement.created'): array
    {
        return InAppNotification::query()->where('type', $type)->orderBy('user_id')->pluck('user_id')->all();
    }

    /** @return array<int, int> who can see the post, of users 9–12 */
    private function viewers(int $id): array
    {
        return array_values(array_filter([9, 10, 11, 12], fn ($u) => Announcement::query()->visibleTo($u)->whereKey($id)->exists()));
    }

    // ── Create ────────────────────────────────────────────────────────────

    public function test_a_post_for_picked_people_is_seen_and_belled_by_them_only(): void
    {
        $response = $this->create(['audience' => 'users', 'recipient_user_ids' => [10, 11]])
            ->assertCreated()
            ->assertJsonPath('audience', 'users')
            ->assertJsonPath('audience_locked', false)
            ->assertJsonPath('recipients_count', 3); // + the author

        $id = $response->json('id');

        $this->assertSame([9, 10, 11], $this->viewers($id), 'the author always sees their own post');
        $this->assertSame([10, 11], $this->bells(), 'no bell to Lina, none to the author');
    }

    public function test_everyone_is_still_the_default(): void
    {
        $id = $this->create([])->assertCreated()
            ->assertJsonPath('audience', 'everyone')
            ->assertJsonPath('recipients_count', 0)
            ->json('id');

        $this->assertSame([9, 10, 11, 12], $this->viewers($id));
    }

    public function test_someone_not_picked_gets_404_everywhere(): void
    {
        // Ahmad's post, for Sara only: Dana (the caller) isn't in it.
        $id = app(AnnouncementService::class)->create(['title' => 'Private', 'body' => 'x', 'audience' => 'users', 'recipient_user_ids' => [11]], 10)->id;

        $this->getJson("/api/announcements/{$id}", $this->headers())->assertNotFound();
        $this->postJson("/api/announcements/{$id}/comments", ['body' => 'hi'], $this->headers())->assertNotFound();
        $this->postJson("/api/announcements/{$id}/like", [], $this->headers())->assertNotFound();
        $this->assertNotContains($id, collect($this->getJson('/api/announcements/visible', $this->headers())->json())->pluck('id')->all());
        $this->assertNotContains($id, collect($this->getJson('/api/announcements/unseen', $this->headers())->json())->pluck('id')->all());
    }

    public function test_a_scheduled_post_for_picked_people_bells_them_at_its_start_time(): void
    {
        $id = $this->createFor([10], ['starts_at' => '2026-12-24 09:00:00']);

        $this->assertSame([], $this->bells(), 'nothing before it starts');
        Queue::assertPushed(AnnounceScheduledAnnouncementJob::class, fn ($job) => $job->announcementId === $id);

        Carbon::setTestNow('2026-12-24 09:00:00');
        foreach (Queue::pushed(AnnounceScheduledAnnouncementJob::class) as $job) {
            app()->call([$job, 'handle']);
        }

        $this->assertSame([10], $this->bells());
    }

    public function test_a_mention_of_someone_not_picked_sends_no_bell(): void
    {
        $this->createFor([10], ['mention_user_ids' => [10, 12]]);

        $this->assertSame([10], $this->bells('announcement.mention'));
    }

    // ── Edit ──────────────────────────────────────────────────────────────

    public function test_editing_the_list_bells_added_people_and_removes_dropped_ones(): void
    {
        $id = $this->createFor([10]);

        $this->putJson("/api/announcements/{$id}", ['recipient_user_ids' => [11]], $this->headers())
            ->assertOk()
            ->assertJsonPath('recipients_count', 2);

        $this->assertSame([9, 11], $this->viewers($id), 'Ahmad dropped, Sara added, author kept');
        $this->assertSame([10, 11], $this->bells(), 'Sara belled once; Ahmad not again');
        $this->assertNotNull(AnnouncementRecipient::where('user_id', 10)->value('removed_at'));
    }

    public function test_re_adding_someone_does_not_bell_them_twice(): void
    {
        $id = $this->createFor([10]);
        $this->putJson("/api/announcements/{$id}", ['recipient_user_ids' => [11]], $this->headers())->assertOk();
        $this->putJson("/api/announcements/{$id}", ['recipient_user_ids' => [10, 11]], $this->headers())->assertOk();

        $this->assertSame([9, 10, 11], $this->viewers($id));
        $this->assertSame([10, 11], $this->bells());
    }

    public function test_an_edit_without_audience_fields_keeps_the_list(): void
    {
        $id = $this->createFor([10]);

        $this->putJson("/api/announcements/{$id}", ['title' => 'Renamed'], $this->headers())
            ->assertOk()
            ->assertJsonPath('audience', 'users');

        $this->assertSame([9, 10], $this->viewers($id));
    }

    public function test_switching_a_live_everyone_post_to_picked_people_sends_no_second_new_bell(): void
    {
        $id = $this->create([])->assertCreated()->json('id');
        $this->assertSame([9, 10, 11, 12], $this->bells());

        $this->putJson("/api/announcements/{$id}", ['audience' => 'users', 'recipient_user_ids' => [10]], $this->headers())->assertOk();

        $this->assertSame([9, 10], $this->viewers($id));
        $this->assertSame([9, 10, 11, 12], $this->bells(), 'Ahmad already had its bell');
    }

    public function test_switching_back_to_everyone_shows_it_to_all(): void
    {
        $id = $this->createFor([10]);

        $this->putJson("/api/announcements/{$id}", ['audience' => 'everyone'], $this->headers())
            ->assertOk()
            ->assertJsonPath('audience', 'everyone')
            ->assertJsonPath('recipients_count', 0);

        $this->assertSame([9, 10, 11, 12], $this->viewers($id));
        $this->assertSame([10], $this->bells(), 'not a "new" bell: it is an edit');
    }

    // ── Validation ────────────────────────────────────────────────────────

    public function test_invalid_audiences_are_refused(): void
    {
        $this->create(['audience' => 'users'])->assertUnprocessable()->assertJsonValidationErrors('recipient_user_ids');
        $this->create(['audience' => 'users', 'recipient_user_ids' => []])->assertUnprocessable()->assertJsonValidationErrors('recipient_user_ids');
        $this->create(['audience' => 'users', 'recipient_user_ids' => [10, 999]])->assertUnprocessable()->assertJsonValidationErrors('recipient_user_ids');
        $this->create(['audience' => 'users', 'recipient_user_ids' => [10, 10]])->assertUnprocessable()->assertJsonValidationErrors('recipient_user_ids.0');
        $this->create(['audience' => 'users', 'recipient_user_ids' => range(1, 501)])->assertUnprocessable()->assertJsonValidationErrors('recipient_user_ids');
        $this->create(['audience' => 'everyone', 'recipient_user_ids' => [10]])->assertUnprocessable()->assertJsonValidationErrors('recipient_user_ids');
        $this->create(['audience' => 'some'])->assertUnprocessable()->assertJsonValidationErrors('audience');

        $id = $this->create([])->assertCreated()->json('id');
        $this->putJson("/api/announcements/{$id}", ['audience' => 'users'], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('recipient_user_ids');

        $this->assertSame(1, Announcement::query()->count());
    }

    public function test_a_courses_post_audience_cannot_be_changed(): void
    {
        app(AnnouncementUpsertHandler::class)->handle(['data' => [
            'source' => 'toolbox.course', 'source_ref' => '1', 'title' => 'Course', 'users' => [9], 'version' => 1000,
        ]]);
        $post = Announcement::sole();

        $this->getJson("/api/announcements/{$post->id}", $this->headers())->assertJsonPath('audience_locked', true);
        $this->putJson("/api/announcements/{$post->id}", ['recipient_user_ids' => [10]], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('audience');
        $this->putJson("/api/announcements/{$post->id}", ['audience' => 'everyone'], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('audience');
    }

    // ── Recipients list ───────────────────────────────────────────────────

    public function test_the_recipients_endpoint_lists_names_a_to_z(): void
    {
        $id = $this->createFor([12, 10]);

        $this->getJson("/api/announcements/{$id}/recipients", $this->headers())
            ->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonPath('data', [
                ['id' => 10, 'name' => 'Ahmad'],
                ['id' => 9, 'name' => 'Dana'],
                ['id' => 12, 'name' => 'Lina'],
            ]);
    }

    public function test_the_admin_list_shows_the_audience_and_count(): void
    {
        $id = $this->createFor([10, 11]);

        $post = collect($this->getJson('/api/announcements', $this->headers())->assertOk()->json('data'))->firstWhere('id', $id);
        $this->assertSame('users', $post['audience']);
        $this->assertSame(3, $post['recipients_count']);
    }
}
