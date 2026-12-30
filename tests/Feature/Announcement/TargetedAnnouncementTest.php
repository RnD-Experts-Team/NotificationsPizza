<?php

namespace Tests\Feature\Announcement;

use App\Jobs\SendBulkNotificationJob;
use App\Models\Announcement;
use App\Models\AnnouncementRecipient;
use App\Models\AnnouncementUserState;
use App\Models\User;
use App\Services\EventConsume\EventRouter;
use App\Services\EventConsume\Handlers\AnnouncementRemoveRecipientsHandler;
use App\Services\EventConsume\Handlers\AnnouncementUpsertHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * Targeted announcements: created over NATS (e.g. a course assignment), shown
 * only to their recipients, with a button.
 */
class TargetedAnnouncementTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer(); // user 9 (Dana), the caller
        User::create(['id' => 5, 'name' => 'Omar', 'email' => 'omar@example.com']);
        User::create(['id' => 12, 'name' => 'Lina', 'email' => 'lina@example.com']);
    }

    /** @param array<string, mixed> $overrides */
    private function upsert(array $overrides = []): void
    {
        app(AnnouncementUpsertHandler::class)->handle(['data' => $overrides + [
            'source' => 'toolbox.course',
            'source_ref' => '123',
            'type' => 'Courses',
            'title' => 'Food safety',
            'body' => 'You have a new course.',
            'action_label' => 'Open course',
            'action_url' => '/dashboard/courses/123',
            'is_active' => true,
            'users' => [9],
            'version' => 1000,
        ]]);
    }

    private function remove(array $users, int $version = 2000): void
    {
        app(AnnouncementRemoveRecipientsHandler::class)->handle(['data' => [
            'source' => 'toolbox.course', 'source_ref' => '123', 'users' => $users, 'version' => $version,
        ]]);
    }

    private function ids(string $path): array
    {
        return collect($this->getJson($path, $this->headers())->assertOk()->json())->pluck('id')->all();
    }

    public function test_upsert_creates_one_targeted_announcement_with_its_button(): void
    {
        Bus::fake();

        $this->upsert(['users' => [9, 5]]);

        $announcement = Announcement::sole();
        $this->assertTrue($announcement->targeted);
        $this->assertSame('Courses', $announcement->type);
        $this->assertSame('Open course', $announcement->action_label);
        $this->assertSame('/dashboard/courses/123', $announcement->action_url);
        $this->assertEqualsCanonicalizing([9, 5], $announcement->recipients()->pluck('user_id')->all());
    }

    public function test_the_api_returns_the_button_and_targeted_fields_but_not_the_source(): void
    {
        Bus::fake();
        $this->upsert();

        $this->getJson('/api/announcements/visible', $this->headers())
            ->assertOk()
            ->assertJsonPath('0.targeted', true)
            ->assertJsonPath('0.action_label', 'Open course')
            ->assertJsonPath('0.action_url', '/dashboard/courses/123')
            ->assertJsonPath('0.type', 'Courses')
            ->assertJsonMissingPath('0.source')
            ->assertJsonMissingPath('0.source_ref');
    }

    public function test_a_second_upsert_updates_the_same_announcement_and_notifies_only_new_recipients(): void
    {
        Bus::fake();

        $this->upsert(['users' => [9, 5]]);
        $this->upsert(['users' => [5, 12], 'title' => 'Food safety v2', 'is_active' => false, 'version' => 1001]);

        $announcement = Announcement::sole();
        $this->assertSame('Food safety v2', $announcement->title);
        $this->assertFalse($announcement->is_active);
        $this->assertEqualsCanonicalizing([9, 5, 12], $announcement->recipients()->pluck('user_id')->all());

        // Lina (12) was added while the post is off: no bell yet (see
        // AnnouncementLiveRulesTest for the bell when it is turned back on).
        Bus::assertDispatchedTimes(SendBulkNotificationJob::class, 1);
        Bus::assertDispatched(SendBulkNotificationJob::class, fn ($job) => collect($job->userIds)->sort()->values()->all() === [5, 9]
            && $job->payload['type'] === 'announcement.created'
            && $job->payload['announcement_id'] === $announcement->id);
    }

    public function test_nothing_is_sent_when_no_recipient_is_new_and_never_to_everyone(): void
    {
        Bus::fake();

        $this->upsert(['users' => [9]]);
        $this->upsert(['users' => [9], 'body' => 'changed']);
        $this->upsert(['users' => []]);

        Bus::assertDispatchedTimes(SendBulkNotificationJob::class, 1);
    }

    public function test_a_refresh_with_no_users_for_an_announcement_that_does_not_exist_creates_nothing(): void
    {
        Bus::fake();

        $this->upsert(['users' => []]);

        $this->assertSame(0, Announcement::query()->count());
        Bus::assertNothingDispatched();

        // Once it exists, the same event still refreshes it.
        $this->upsert(['users' => [9]]);
        $this->upsert(['users' => [], 'title' => 'Renamed', 'version' => 2000]);

        $this->assertSame(1, Announcement::query()->count());
        $this->assertSame('Renamed', Announcement::query()->firstOrFail()->title);
    }

    public function test_unsynced_user_ids_are_stored_not_notified_and_see_it_once_synced(): void
    {
        Bus::fake();

        $this->upsert(['users' => [9, 999]]);

        $this->assertEqualsCanonicalizing([9, 999], AnnouncementRecipient::pluck('user_id')->all());
        Bus::assertDispatchedTimes(SendBulkNotificationJob::class, 1);
        Bus::assertDispatched(SendBulkNotificationJob::class, fn ($job) => $job->userIds === [9]);

        $id = Announcement::sole()->id;
        $this->assertTrue(Announcement::sole()->isVisibleTo(999));
        $this->assertTrue(Announcement::query()->visibleTo(999)->whereKey($id)->exists());
        $this->assertNotNull(AnnouncementRecipient::where('user_id', 999)->value('version'));
        $this->assertSame(0, User::whereKey(999)->count());

        User::create(['id' => 999, 'name' => 'Late', 'email' => 'late@example.com']);
        $this->assertSame([$id], Announcement::query()->visibleTo(999)->pluck('id')->all());
    }

    public function test_notify_false_adds_recipients_without_a_bell(): void
    {
        Bus::fake();

        $this->upsert(['users' => [9, 5], 'notify' => false]);

        $this->assertCount(2, Announcement::sole()->currentRecipients()->get());
        Bus::assertNothingDispatched();
    }

    public function test_an_older_upsert_does_not_overwrite_fields_but_still_adds_recipients(): void
    {
        Bus::fake();

        $this->upsert(['users' => [9], 'title' => 'New title', 'version' => 2000]);
        $this->upsert(['users' => [5], 'title' => 'Old title', 'is_active' => false, 'action_url' => '/old', 'version' => 1500]);

        $announcement = Announcement::sole();
        $this->assertSame('New title', $announcement->title);
        $this->assertTrue($announcement->is_active);
        $this->assertSame('/dashboard/courses/123', $announcement->action_url);
        $this->assertSame(2000, $announcement->source_version);
        $this->assertEqualsCanonicalizing([9, 5], $announcement->currentRecipients()->pluck('user_id')->all());

        $this->upsert(['users' => [], 'title' => 'Same version', 'version' => 2000]);
        $this->assertSame('Same version', Announcement::sole()->title);
    }

    public function test_an_older_upsert_arriving_after_a_remove_does_not_re_add(): void
    {
        Bus::fake();

        $this->upsert(['users' => [9, 5], 'version' => 1000]);
        $this->remove([9], 3000);
        $this->upsert(['users' => [9], 'version' => 2000]);

        $this->assertSame([5], Announcement::sole()->currentRecipients()->pluck('user_id')->all());
        $this->assertSame([], $this->ids('/api/announcements/visible'));
        Bus::assertDispatchedTimes(SendBulkNotificationJob::class, 1);
    }

    public function test_an_older_remove_does_not_remove_a_newer_add(): void
    {
        Bus::fake();

        $this->upsert(['users' => [9], 'version' => 3000]);
        $this->remove([9], 2000);

        $this->assertSame([9], Announcement::sole()->currentRecipients()->pluck('user_id')->all());
    }

    public function test_re_adding_after_a_remove_with_a_newer_version_works_and_notifies(): void
    {
        Bus::fake();

        $this->upsert(['users' => [9], 'version' => 1000]);
        $this->remove([9], 2000);
        $this->assertSame([], $this->ids('/api/announcements/visible'));

        $this->upsert(['users' => [9], 'version' => 3000]);

        $this->assertCount(1, $this->ids('/api/announcements/visible'));
        $row = AnnouncementRecipient::sole();
        $this->assertNull($row->removed_at);
        $this->assertSame(3000, $row->version);
        Bus::assertDispatchedTimes(SendBulkNotificationJob::class, 2);
    }

    public function test_a_remove_without_a_row_leaves_a_tombstone_that_blocks_an_older_upsert(): void
    {
        Bus::fake();

        $this->upsert(['users' => [9], 'version' => 1000]);
        $this->remove([5], 2000);

        $this->assertNotNull(AnnouncementRecipient::where('user_id', 5)->value('removed_at'));

        $this->upsert(['users' => [5], 'version' => 1500]);
        $this->assertSame([9], Announcement::sole()->currentRecipients()->pluck('user_id')->all());
    }

    #[DataProvider('badVersions')]
    public function test_a_missing_or_non_integer_version_is_rejected(mixed $version): void
    {
        $data = ['source' => 'toolbox.course', 'source_ref' => '123', 'title' => 'T', 'users' => [9]];
        if ($version !== '__missing__') {
            $data['version'] = $version;
        }

        $this->expectException(\Exception::class);
        app(AnnouncementUpsertHandler::class)->handle(['data' => $data]);
    }

    #[DataProvider('badVersions')]
    public function test_a_remove_rejects_a_missing_or_non_integer_version(mixed $version): void
    {
        $data = ['source' => 'toolbox.course', 'source_ref' => '123', 'users' => [9]];
        if ($version !== '__missing__') {
            $data['version'] = $version;
        }

        $this->expectException(\Exception::class);
        app(AnnouncementRemoveRecipientsHandler::class)->handle(['data' => $data]);
    }

    public static function badVersions(): array
    {
        return [
            'missing' => ['__missing__'],
            'null' => [null],
            'string' => ['1700000000000'],
            'float' => [1.5],
            'bool' => [true],
            'negative' => [-1],
        ];
    }

    public function test_a_non_boolean_notify_is_rejected(): void
    {
        $this->expectException(\Exception::class);

        $this->upsert(['notify' => 'no']);
    }

    public function test_mentions_on_a_targeted_announcement_only_notify_current_recipients(): void
    {
        Bus::fake();
        $this->upsert(['users' => [9, 5]]);
        $id = Announcement::sole()->id;

        $this->postJson("/api/announcements/{$id}/comments", ['body' => 'hi', 'mention_user_ids' => [5, 12]], $this->headers())->assertCreated();

        Bus::assertDispatched(SendBulkNotificationJob::class, fn ($job) => $job->payload['type'] === 'announcement.comment.mention' && $job->userIds === [5]);

        Bus::fake();
        $this->postJson("/api/announcements/{$id}/comments", ['body' => 'hi', 'mention_user_ids' => [12]], $this->headers())->assertCreated();
        Bus::assertNotDispatched(SendBulkNotificationJob::class);
    }

    public function test_the_report_audience_of_a_targeted_announcement_is_its_current_recipients(): void
    {
        Bus::fake();
        $this->upsert(['users' => [9, 5, 12], 'version' => 1000]);
        $this->remove([12], 2000);
        $announcement = Announcement::sole();
        AnnouncementUserState::create(['announcement_id' => $announcement->id, 'user_id' => 5, 'seen_at' => now()]);

        $report = $this->getJson("/api/announcements/reports/{$announcement->id}", $this->headers())->assertOk();

        $report->assertJsonPath('summary.audience_count', 2)
            ->assertJsonPath('summary.views_count', 1)
            ->assertJsonPath('summary.view_rate', 50);
        $this->assertSame([9], collect($report->json('unseen.data'))->pluck('id')->all());
    }

    public function test_a_sourced_announcement_cannot_be_deleted_over_http_but_a_plain_one_can(): void
    {
        Bus::fake();
        $this->upsert();
        $id = Announcement::sole()->id;

        $this->deleteJson("/api/announcements/{$id}", [], $this->headers())
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Managed by Courses - archive the course instead.');
        $this->assertDatabaseHas('announcements', ['id' => $id]);

        $plain = Announcement::create(['title' => 'Plain', 'body' => 'B']);
        $this->deleteJson("/api/announcements/{$plain->id}", [], $this->headers())->assertOk();
    }

    #[DataProvider('actionUrls')]
    public function test_action_url_validation(string $url, bool $valid): void
    {
        $store = $this->postJson('/api/announcements', ['title' => 'T', 'body' => 'B', 'action_url' => $url], $this->headers());
        $update = $this->putJson('/api/announcements/'.Announcement::create(['title' => 'U', 'body' => 'B'])->id, ['action_url' => $url], $this->headers());

        foreach ([$store, $update] as $response) {
            $valid ? $response->assertSuccessful() : $response->assertUnprocessable()->assertJsonValidationErrors('action_url');
        }
    }

    public static function actionUrls(): array
    {
        return [
            'path' => ['/dashboard/courses/1', true],
            'root' => ['/', true],
            'https' => ['https://example.com/x', true],
            'encoded slashes are a harmless path' => ['/%2F%2Fevil.com', true],
            'protocol-relative' => ['//evil.com', false],
            'backslash' => ['/\\evil.com', false],
            'javascript' => ['javascript:alert(1)', false],
            'http' => ['http://example.com', false],
            'relative' => ['evil.com', false],
        ];
    }

    public function test_the_handler_rejects_an_unsafe_action_url(): void
    {
        $this->expectException(\Exception::class);

        $this->upsert(['action_url' => '//evil.com']);
    }

    public function test_only_recipients_see_it_in_visible_and_unseen(): void
    {
        Bus::fake();
        $this->upsert(['users' => [5]]);
        $untargeted = Announcement::create(['title' => 'Everyone', 'body' => 'B']);

        $this->assertSame([$untargeted->id], $this->ids('/api/announcements/visible'));
        $this->assertSame([$untargeted->id], $this->ids('/api/announcements/unseen'));

        $this->upsert(['users' => [9]]);

        $this->assertEqualsCanonicalizing(
            [$untargeted->id, Announcement::where('targeted', true)->value('id')],
            $this->ids('/api/announcements/visible'),
        );
    }

    public function test_a_non_recipient_gets_404_everywhere_and_a_recipient_does_not(): void
    {
        Bus::fake();
        $this->upsert(['users' => [5]]);
        $id = Announcement::sole()->id;

        $this->getJson("/api/announcements/{$id}", $this->headers())->assertNotFound();
        $this->postJson("/api/announcements/{$id}/like", [], $this->headers())->assertNotFound();
        $this->getJson("/api/announcements/{$id}/comments", $this->headers())->assertNotFound();
        $this->postJson("/api/announcements/{$id}/comments", ['body' => 'hi'], $this->headers())->assertNotFound();
        $this->putJson("/api/announcements/{$id}/polls/1/vote", ['option_ids' => [1]], $this->headers())->assertNotFound();
        $this->postJson('/api/announcements/mark-seen', ['announcement_ids' => [$id]], $this->headers())->assertNotFound();
        $this->assertDatabaseCount('announcement_user_states', 0);

        $this->upsert(['users' => [9]]);

        $this->getJson("/api/announcements/{$id}", $this->headers())->assertOk()->assertJsonPath('action_label', 'Open course');
        $this->postJson("/api/announcements/{$id}/comments", ['body' => 'hi'], $this->headers())->assertCreated();
        $this->postJson('/api/announcements/mark-seen', ['announcement_ids' => [$id]], $this->headers())->assertOk();
    }

    public function test_untargeted_announcements_are_unchanged(): void
    {
        $a = Announcement::create(['title' => 'Everyone', 'body' => 'B']);

        $this->getJson("/api/announcements/{$a->id}", $this->headers())->assertOk()->assertJsonPath('targeted', false);
        $this->postJson("/api/announcements/{$a->id}/like", [], $this->headers())->assertOk();
        $this->postJson('/api/announcements/mark-seen', ['announcement_ids' => [$a->id]], $this->headers())->assertOk();
    }

    public function test_the_admin_list_still_shows_targeted_announcements(): void
    {
        Bus::fake();
        $this->upsert(['users' => [5]]);

        $this->getJson('/api/announcements', $this->headers())
            ->assertOk()
            ->assertJsonPath('data.0.targeted', true);
    }

    public function test_removing_recipients_drops_visibility_and_unknown_announcements_are_a_no_op(): void
    {
        Bus::fake();
        $this->upsert(['users' => [9, 5]]);
        $this->assertCount(1, $this->ids('/api/announcements/visible'));

        $this->remove([9]);

        $this->assertSame([], $this->ids('/api/announcements/visible'));
        $this->assertSame([5], Announcement::sole()->currentRecipients()->pluck('user_id')->all());

        app(AnnouncementRemoveRecipientsHandler::class)->handle(['data' => [
            'source' => 'toolbox.course', 'source_ref' => 'nope', 'users' => [5], 'version' => 2000,
        ]]);
        $this->assertSame(1, Announcement::count());
        $this->assertSame([5], Announcement::sole()->currentRecipients()->pluck('user_id')->all());
    }

    public function test_http_cannot_set_targeting_but_can_set_a_button(): void
    {
        $response = $this->postJson('/api/announcements', [
            'title' => 'T', 'body' => 'B', 'targeted' => true, 'source' => 'x', 'source_ref' => '1',
            'action_label' => 'Open', 'action_url' => '/somewhere',
        ], $this->headers())->assertCreated()->assertJsonPath('action_url', '/somewhere');

        $announcement = Announcement::findOrFail($response->json('id'));
        $this->assertFalse($announcement->targeted);
        $this->assertNull($announcement->source);

        $this->postJson('/api/announcements', ['title' => 'T', 'body' => 'B', 'action_url' => 'javascript:alert(1)'], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('action_url');
    }

    #[DataProvider('malformedEvents')]
    public function test_malformed_events_throw(array $data): void
    {
        $this->expectException(\Exception::class);

        $this->upsert($data);
    }

    public static function malformedEvents(): array
    {
        return [
            'no source' => [['source' => '']],
            'no source_ref' => [['source_ref' => null]],
            'no title' => [['title' => '']],
            'users not an array' => [['users' => 'all']],
            'users not ints' => [['users' => [9, 'abc']]],
            'users keyed' => [['users' => ['a' => 9]]],
        ];
    }

    public function test_a_malformed_remove_event_throws(): void
    {
        $this->expectException(\Exception::class);

        app(AnnouncementRemoveRecipientsHandler::class)->handle(['data' => ['source' => 'toolbox.course', 'users' => [9]]]);
    }

    public function test_the_router_maps_both_subjects_including_the_testing_twin(): void
    {
        $router = app(EventRouter::class);
        $this->assertSame(AnnouncementUpsertHandler::class, $router->resolve('notifications.v1.announcement.upsert'));
        $this->assertSame(AnnouncementRemoveRecipientsHandler::class, $router->resolve('notifications.v1.announcement.recipients.remove'));

        config(['nats.dev_mode' => true]);
        $map = (new EventRouter)->getResolvedMap();
        $this->assertArrayHasKey('notifications.testing.v1.announcement.upsert', $map);
        $this->assertArrayHasKey('notifications.testing.v1.announcement.recipients.remove', $map);
    }
}
