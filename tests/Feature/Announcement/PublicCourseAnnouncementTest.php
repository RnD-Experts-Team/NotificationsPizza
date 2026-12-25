<?php

namespace Tests\Feature\Announcement;

use App\Jobs\SendBulkNotificationJob;
use App\Models\Announcement;
use App\Models\User;
use App\Services\EventConsume\Handlers\AnnouncementUpsertHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * A public course: its announcement is for everyone (`audience: everyone`),
 * and back to just its recipients when it stops being public.
 */
class PublicCourseAnnouncementTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer(); // user 9, the caller
        User::create(['id' => 5, 'name' => 'Omar', 'email' => 'omar@example.com']);
    }

    /** @param array<string, mixed> $overrides */
    private function upsert(array $overrides = []): void
    {
        app(AnnouncementUpsertHandler::class)->handle(['data' => $overrides + [
            'source' => 'toolbox.course',
            'source_ref' => '123',
            'type' => 'Courses',
            'title' => 'Food safety',
            'action_url' => '/dashboard/courses/123',
            'is_active' => true,
            'users' => [],
            'version' => 1000,
        ]]);
    }

    private function visibleIds(): array
    {
        return collect($this->getJson('/api/announcements/visible', $this->headers())->assertOk()->json())->pluck('id')->all();
    }

    public function test_a_public_course_with_nobody_assigned_is_created_for_everyone_and_rings_everyone_once(): void
    {
        Bus::fake();

        $this->upsert(['audience' => 'everyone']);

        $announcement = Announcement::sole();
        $this->assertFalse($announcement->targeted);
        $this->assertSame([$announcement->id], $this->visibleIds());

        Bus::assertDispatchedTimes(SendBulkNotificationJob::class, 1);
        Bus::assertDispatched(SendBulkNotificationJob::class, fn ($job) => $job->userIds === null
            && $job->payload['type'] === 'announcement.created');

        // Saying "everyone" again (a title edit) rings nobody.
        $this->upsert(['audience' => 'everyone', 'title' => 'Food safety v2', 'version' => 1001]);
        Bus::assertDispatchedTimes(SendBulkNotificationJob::class, 1);
    }

    public function test_an_assigned_course_turning_public_rings_everyone_and_turning_private_shows_it_to_recipients_only(): void
    {
        Bus::fake();

        $this->upsert(['users' => [5]]);            // assigned to Omar only
        $this->assertSame([], $this->visibleIds());   // the caller (9) does not see it

        $this->upsert(['audience' => 'everyone', 'version' => 1001]);
        $this->assertCount(1, $this->visibleIds());
        Bus::assertDispatched(SendBulkNotificationJob::class, fn ($job) => $job->userIds === null);

        $this->upsert(['audience' => 'users', 'notify' => false, 'version' => 1002]);
        $this->assertSame([], $this->visibleIds());
        $this->assertEqualsCanonicalizing([5], Announcement::sole()->currentRecipients()->pluck('user_id')->all());
        Bus::assertDispatchedTimes(SendBulkNotificationJob::class, 2);
    }

    public function test_people_assigned_while_public_are_still_belled(): void
    {
        $this->upsert(['audience' => 'everyone']);
        Bus::fake();

        $this->upsert(['audience' => 'everyone', 'users' => [5], 'version' => 1001]);

        Bus::assertDispatchedTimes(SendBulkNotificationJob::class, 1);
        Bus::assertDispatched(SendBulkNotificationJob::class, fn ($job) => $job->userIds === [5]);
    }

    public function test_an_older_event_cannot_change_the_audience(): void
    {
        Bus::fake();

        $this->upsert(['audience' => 'everyone', 'version' => 2000]);
        $this->upsert(['audience' => 'users', 'users' => [5], 'version' => 1000]);

        $this->assertFalse(Announcement::sole()->targeted);
    }

    public function test_turning_public_while_switched_off_rings_nobody(): void
    {
        Bus::fake();

        $this->upsert(['audience' => 'everyone', 'is_active' => false]);

        Bus::assertNotDispatched(SendBulkNotificationJob::class);
    }

    public function test_an_unknown_audience_is_rejected(): void
    {
        $this->expectExceptionMessage('data.audience must be');

        $this->upsert(['audience' => 'all']);
    }
}
