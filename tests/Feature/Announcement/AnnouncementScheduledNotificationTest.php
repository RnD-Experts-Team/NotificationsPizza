<?php

namespace Tests\Feature\Announcement;

use App\Jobs\AnnounceScheduledAnnouncementJob;
use App\Models\Announcement;
use App\Models\InAppNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * A post's "new announcement" bell goes out when the post goes live, not when
 * it is saved: a scheduled post queues AnnounceScheduledAnnouncementJob delayed
 * to its start time, and is announced then, once.
 */
class AnnouncementScheduledNotificationTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-24 08:00:00');
        // Held, not run: the test runs them "at" a chosen time. Bells still send.
        Queue::fake([AnnounceScheduledAnnouncementJob::class]);
        $this->fakeAuthServer(); // user 9, Dana
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'ahmad@example.com']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function create(array $payload): int
    {
        return $this->postJson('/api/announcements', $payload + ['title' => 'Hello', 'body' => 'World'], $this->headers())
            ->assertCreated()
            ->json('id');
    }

    private function bells(string $type = 'announcement.created'): array
    {
        return InAppNotification::query()->where('type', $type)->orderBy('user_id')->pluck('user_id')->all();
    }

    /** @return array<int, AnnounceScheduledAnnouncementJob> */
    private function queued(): array
    {
        return Queue::pushed(AnnounceScheduledAnnouncementJob::class)->all();
    }

    /** The worker running every queued scheduled-bell job now (whatever its delay). */
    private function runQueuedJobs(): void
    {
        foreach ($this->queued() as $job) {
            app()->call([$job, 'handle']);
        }
    }

    public function test_a_post_that_is_live_now_is_announced_on_save_and_never_again(): void
    {
        $this->create([]);

        $this->assertSame([9, 10], $this->bells());
        $this->assertSame([], $this->queued(), 'nothing to wait for');
    }

    public function test_a_scheduled_post_is_announced_when_its_start_time_comes_not_when_saved(): void
    {
        $id = $this->create(['starts_at' => '2026-12-24 09:00:00']);

        $this->assertSame([], $this->bells(), 'no bell while it is still scheduled');
        $this->assertNull(Announcement::find($id)->notified_at);

        Queue::assertPushed(AnnounceScheduledAnnouncementJob::class, fn ($job) => $job->announcementId === $id
            && Carbon::parse('2026-12-24 09:00:00')->eq($job->delay));

        Carbon::setTestNow('2026-12-24 08:00:05'); // a worker that ran it far too early
        $this->runQueuedJobs();
        $this->assertSame([], $this->bells(), 'not before its start time');

        Carbon::setTestNow('2026-12-24 09:00:00');
        $this->runQueuedJobs();
        $this->assertSame([9, 10], $this->bells());
        $this->assertSame("/announcements/{$id}", InAppNotification::first()->action_url);

        $this->runQueuedJobs();
        $this->assertSame([9, 10], $this->bells(), 'once only');
    }

    public function test_moving_the_start_time_later_queues_a_new_job_and_the_old_one_does_nothing(): void
    {
        $id = $this->create(['starts_at' => '2026-12-24 09:00:00']);

        $this->putJson("/api/announcements/{$id}", ['starts_at' => '2026-12-24 12:00:00'], $this->headers())->assertOk();

        $this->assertCount(2, $this->queued());
        Queue::assertPushed(AnnounceScheduledAnnouncementJob::class, fn ($job) => Carbon::parse('2026-12-24 12:00:00')->eq($job->delay));

        Carbon::setTestNow('2026-12-24 09:00:00'); // the old job's time
        app()->call([$this->queued()[0], 'handle']);
        $this->assertSame([], $this->bells());

        Carbon::setTestNow('2026-12-24 12:00:00');
        $this->runQueuedJobs();
        $this->assertSame([9, 10], $this->bells());
    }

    public function test_a_deleted_scheduled_post_sends_nothing(): void
    {
        $id = $this->create(['starts_at' => '2026-12-24 09:00:00']);
        $this->deleteJson("/api/announcements/{$id}", [], $this->headers())->assertSuccessful();

        Carbon::setTestNow('2026-12-24 09:00:00');
        $this->runQueuedJobs();

        $this->assertSame(0, InAppNotification::count());
    }

    public function test_people_mentioned_in_a_scheduled_post_are_told_when_it_goes_live(): void
    {
        $this->create(['starts_at' => '2026-12-24 09:00:00', 'mention_user_ids' => [10]]);

        $this->assertSame([], $this->bells('announcement.mention'));

        Carbon::setTestNow('2026-12-24 09:00:00');
        $this->runQueuedJobs();

        $this->assertSame([10], $this->bells('announcement.mention'));
        $this->assertSame('Dana mentioned you in an announcement', InAppNotification::where('type', 'announcement.mention')->sole()->title);
    }

    public function test_an_inactive_post_is_announced_only_when_it_is_turned_on(): void
    {
        $id = $this->create(['is_active' => false]);
        $this->assertSame([], $this->bells());

        $this->assertSame([], $this->queued(), 'no job: it waits to be turned on');
        $this->assertSame([], $this->bells());

        $this->putJson("/api/announcements/{$id}", ['is_active' => true], $this->headers())->assertOk();

        $this->assertSame([9, 10], $this->bells(), 'turning it on is its first bell');
        $this->assertSame([], $this->bells('announcement.updated'));
    }

    public function test_editing_a_scheduled_post_sends_nothing(): void
    {
        $id = $this->create(['starts_at' => '2026-12-24 09:00:00']);

        $this->putJson("/api/announcements/{$id}", ['title' => 'Hello again'], $this->headers())->assertOk();

        $this->assertSame(0, InAppNotification::count());
    }

    public function test_moving_a_scheduled_post_to_now_announces_it_on_save(): void
    {
        $id = $this->create(['starts_at' => '2026-12-24 09:00:00']);

        $this->putJson("/api/announcements/{$id}", ['starts_at' => '2026-12-24 07:59:00'], $this->headers())->assertOk();

        $this->assertSame([9, 10], $this->bells());
        $this->assertSame([], $this->bells('announcement.updated'));
    }

    public function test_editing_a_live_announced_post_still_sends_the_update_bell(): void
    {
        $id = $this->create([]);

        $this->putJson("/api/announcements/{$id}", ['title' => 'Fixed typo'], $this->headers())->assertOk();

        $this->assertSame([9, 10], $this->bells('announcement.updated'));
    }

    public function test_only_a_content_edit_rings_the_update_bell(): void
    {
        $id = $this->create([]);

        // Not content: silent.
        $this->putJson("/api/announcements/{$id}", [
            'is_pinned' => true, 'color_start' => '#ff0000', 'type' => 'urgent',
            'settings' => ['comments_enabled' => false], 'ends_at' => '2027-01-31 00:00:00',
            'action_label' => 'Open', 'action_url' => '/x',
            'items' => [['type' => 'question', 'text' => 'How are you today?']],
        ], $this->headers())->assertOk();
        // Sending the same title/body again isn't a change either.
        $this->putJson("/api/announcements/{$id}", ['title' => 'Hello', 'body' => 'World'], $this->headers())->assertOk();
        $this->assertSame([], $this->bells('announcement.updated'));

        // The message: everyone.
        $this->putJson("/api/announcements/{$id}", ['body' => 'World, edited'], $this->headers())->assertOk();
        $this->assertSame([9, 10], $this->bells('announcement.updated'));
    }

    public function test_adding_or_removing_a_file_is_a_content_edit(): void
    {
        $id = $this->create([]);
        $post = \App\Models\Announcement::find($id);
        $file = $post->attachments()->forceCreate(['path' => 'announcements/documents/a.pdf', 'name' => 'a.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 10, 'position' => 0]);

        // Only the "download required" flag: silent.
        $this->putJson("/api/announcements/{$id}", ['attachments' => [['id' => $file->id, 'download_required' => true]]], $this->headers())->assertOk();
        $this->assertSame([], $this->bells('announcement.updated'));

        // Removing it: everyone.
        $this->putJson("/api/announcements/{$id}", ['attachments' => []], $this->headers())->assertOk();
        $this->assertSame([9, 10], $this->bells('announcement.updated'));
    }

    public function test_a_post_that_ended_before_it_was_ever_live_is_never_announced(): void
    {
        $this->create(['starts_at' => '2026-12-24 09:00:00', 'ends_at' => '2026-12-24 10:00:00']);

        Carbon::setTestNow('2026-12-24 11:00:00'); // the worker was down the whole time
        $this->runQueuedJobs();

        $this->assertSame([], $this->bells());
    }

    public function test_notify_off_sends_no_bell_when_it_goes_live(): void
    {
        $id = $this->create(['starts_at' => '2026-12-24 09:00:00', 'settings' => ['notify_enabled' => false]]);

        Carbon::setTestNow('2026-12-24 09:00:00');
        $this->runQueuedJobs();

        $this->assertSame([], $this->bells());
        $this->assertNotNull(Announcement::find($id)->notified_at, 'handled: never looked at again');
    }

    public function test_the_api_does_not_return_notified_at(): void
    {
        $id = $this->create([]);

        $this->getJson("/api/announcements/{$id}", $this->headers())->assertOk()->assertJsonMissingPath('notified_at');
    }
}
