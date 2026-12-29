<?php

namespace Tests\Feature\Announcement;

use App\Jobs\AnnounceScheduledAnnouncementJob;
use App\Models\Announcement;
use App\Models\AnnouncementComment;
use App\Models\AnnouncementRecipient;
use App\Models\InAppNotification;
use App\Models\User;
use App\Services\EventConsume\Handlers\AnnouncementUpsertHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * The rules that follow from "a post exists for people only while it is live"
 * (active, started, not ended), plus dates being stored in UTC.
 */
class AnnouncementLiveRulesTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-24 08:00:00');
        Queue::fake([AnnounceScheduledAnnouncementJob::class]);
        $this->fakeAuthServer(); // user 9, Dana
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'ahmad@example.com']);
        User::create(['id' => 12, 'name' => 'Lina', 'email' => 'lina@example.com']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function create(array $payload = []): int
    {
        return $this->postJson('/api/announcements', $payload + ['title' => 'Hello', 'body' => 'World'], $this->headers())
            ->assertCreated()
            ->json('id');
    }

    private function bells(string $type): array
    {
        return InAppNotification::query()->where('type', $type)->orderBy('user_id')->pluck('user_id')->all();
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function notLivePosts(): array
    {
        return [
            'scheduled' => [['starts_at' => '2026-12-24 09:00:00']],
            'turned off' => [['is_active' => false]],
            'ended' => [['starts_at' => '2026-12-20 00:00:00', 'ends_at' => '2026-12-23 00:00:00']],
        ];
    }

    // ── 1. Reacting to a post that isn't live ─────────────────────────────

    #[\PHPUnit\Framework\Attributes\DataProvider('notLivePosts')]
    public function test_nobody_can_comment_like_or_mention_on_a_post_that_is_not_live(array $state): void
    {
        $id = $this->create($state);

        $this->postJson("/api/announcements/{$id}/comments", ['body' => 'hi @Ahmad', 'mention_user_ids' => [10]], $this->headers())
            ->assertNotFound();
        $this->postJson("/api/announcements/{$id}/like", [], $this->headers())->assertNotFound();

        $this->assertSame(0, AnnouncementComment::query()->count());
        $this->assertSame([], $this->bells('announcement.comment.mention'), 'no bell for a post nobody can open');
    }

    public function test_a_comment_on_a_post_that_ended_cannot_be_liked(): void
    {
        $id = $this->create(['ends_at' => '2026-12-24 09:00:00']);
        $commentId = $this->postJson("/api/announcements/{$id}/comments", ['body' => 'hi'], $this->headers())
            ->assertCreated()
            ->json('id');

        $this->postJson("/api/announcements/announcement/comments/{$commentId}/like", [], $this->headers())->assertOk();

        Carbon::setTestNow('2026-12-24 10:00:00');

        $this->postJson("/api/announcements/announcement/comments/{$commentId}/like", [], $this->headers())->assertNotFound();
    }

    public function test_a_live_post_still_takes_comments_likes_and_mentions(): void
    {
        $id = $this->create();

        $this->postJson("/api/announcements/{$id}/comments", ['body' => 'hi @Ahmad', 'mention_user_ids' => [10]], $this->headers())
            ->assertCreated();
        $this->postJson("/api/announcements/{$id}/like", [], $this->headers())->assertOk();

        $this->assertSame([10], $this->bells('announcement.comment.mention'));
    }

    public function test_marking_a_scheduled_post_seen_does_not_hide_it_from_the_popup_later(): void
    {
        $scheduled = $this->create(['starts_at' => '2026-12-24 09:00:00']);
        $live = $this->create();

        $this->postJson('/api/announcements/mark-seen', ['announcement_ids' => [$scheduled, $live]], $this->headers())
            ->assertOk();

        Carbon::setTestNow('2026-12-24 09:00:00');

        $unseen = collect($this->getJson('/api/announcements/unseen', $this->headers())->assertOk()->json())->pluck('id')->all();
        $this->assertSame([$scheduled], $unseen, 'the live one is seen; the scheduled one shows once it starts');
    }

    // ── 2. Times sent with an offset ──────────────────────────────────────

    public function test_a_start_time_with_an_offset_is_converted_to_utc_not_cut(): void
    {
        $id = $this->create(['starts_at' => '2026-12-24T12:00:00+03:00', 'ends_at' => '2026-12-24T20:00:00+03:00']);

        $post = Announcement::find($id);
        $this->assertSame('2026-12-24 09:00:00', $post->getRawOriginal('starts_at'));
        $this->assertSame('2026-12-24 17:00:00', $post->getRawOriginal('ends_at'));

        $this->putJson("/api/announcements/{$id}", ['starts_at' => '2026-12-24T10:30:00-02:00'], $this->headers())
            ->assertOk()
            ->assertJsonPath('starts_at', '2026-12-24T12:30:00.000000Z');

        // A UTC time (what the dashboard sends) is unchanged.
        $this->putJson("/api/announcements/{$id}", ['starts_at' => '2026-12-24T11:00:00.000Z'], $this->headers())
            ->assertOk()
            ->assertJsonPath('starts_at', '2026-12-24T11:00:00.000000Z');
    }

    public function test_the_scheduled_bell_job_waits_for_the_real_utc_start(): void
    {
        $id = $this->create(['starts_at' => '2026-12-24T12:00:00+03:00']); // 09:00 UTC

        Queue::assertPushed(AnnounceScheduledAnnouncementJob::class, fn ($job) => $job->announcementId === $id
            && Carbon::parse('2026-12-24 09:00:00')->eq($job->delay));
    }

    // ── 3. Course posts (NATS): bells only while live ─────────────────────

    /** @param array<string, mixed> $overrides */
    private function upsert(array $overrides = []): void
    {
        app(AnnouncementUpsertHandler::class)->handle(['data' => $overrides + [
            'source' => 'toolbox.course',
            'source_ref' => '123',
            'title' => 'Food safety',
            'is_active' => true,
            'users' => [9],
            'version' => 1000,
        ]]);
    }

    public function test_people_added_while_a_course_post_is_off_are_belled_when_it_is_turned_back_on(): void
    {
        $this->upsert(['users' => [9]]);
        $this->upsert(['users' => [10], 'is_active' => false, 'version' => 1001]);

        $this->assertSame([9], $this->bells('announcement.created'), 'no bell for a post that is off');

        $this->upsert(['users' => [], 'is_active' => true, 'version' => 1002]);
        $this->assertSame([9, 10], $this->bells('announcement.created'), 'Ahmad belled once it is on');

        $this->upsert(['users' => [], 'title' => 'Renamed', 'version' => 1003]);
        $this->assertSame([9, 10], $this->bells('announcement.created'), 'and never again');
    }

    public function test_an_admin_turning_a_course_post_back_on_bells_the_waiting_people_once(): void
    {
        $this->upsert(['users' => [9]]);
        $this->upsert(['users' => [10], 'is_active' => false, 'version' => 1001]);
        $id = Announcement::sole()->id;

        $this->putJson("/api/announcements/{$id}", ['is_active' => true], $this->headers())->assertOk();

        $this->assertSame([9, 10], $this->bells('announcement.created'));
        $this->assertSame([], $this->bells('announcement.updated'), 'Dana already had it, and turning it on changes no content: no bell');
    }

    public function test_notify_false_people_are_not_belled_when_the_post_is_turned_back_on(): void
    {
        $this->upsert(['users' => [9]]);
        $this->upsert(['users' => [10], 'notify' => false, 'is_active' => false, 'version' => 1001]);
        $this->upsert(['users' => [], 'is_active' => true, 'version' => 1002]);

        $this->assertSame([9], $this->bells('announcement.created'));
    }

    public function test_someone_not_synced_yet_is_belled_once_synced_and_the_post_is_saved_again(): void
    {
        $this->upsert(['users' => [9, 999]]);
        $this->assertSame([9], $this->bells('announcement.created'));
        $this->assertNull(AnnouncementRecipient::where('user_id', 999)->value('notified_at'));

        User::create(['id' => 999, 'name' => 'Late', 'email' => 'late@example.com']);
        $this->upsert(['users' => [], 'version' => 1001]);

        $this->assertSame([9, 999], $this->bells('announcement.created'));
    }

    // ── 4. Calendar links ─────────────────────────────────────────────────

    public function test_the_calendar_links_a_post_only_while_it_is_live(): void
    {
        $live = $this->create();
        $scheduled = $this->create(['starts_at' => '2026-12-26 09:00:00']);

        $events = collect($this->getJson('/api/announcements/calendar/feed?stores=03795-00001&from=2026-12-20&to=2026-12-31', $this->headers())
            ->assertOk()
            ->json('events'))
            ->keyBy('id');

        $this->assertSame("/announcements/{$live}", $events["notifications:announcement:{$live}"]['link']);
        $this->assertNull($events["notifications:announcement:{$scheduled}"]['link']);
    }
}
