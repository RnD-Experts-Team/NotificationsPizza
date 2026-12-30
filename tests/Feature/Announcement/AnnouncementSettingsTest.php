<?php

namespace Tests\Feature\Announcement;

use App\Models\Announcement;
use App\Models\AnnouncementComment;
use App\Models\AnnouncementSetting;
use App\Models\InAppNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

class AnnouncementSettingsTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer();
    }

    private function makePost(array $settings = []): Announcement
    {
        $announcement = Announcement::create(['title' => 'A', 'body' => 'B']);
        $announcement->saveSettings($settings);

        return $announcement;
    }

    public function test_a_new_post_gets_every_default_setting(): void
    {
        $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B'], $this->headers())
            ->assertCreated()
            ->assertJsonPath('settings', [
                'comments_enabled' => true,
                'likes_enabled' => true,
                'mentions_enabled' => true,
                'show_likes_count' => true,
                'notify_enabled' => true,
                'require_reading' => true,
                'allow_snooze' => true,
            ]);

        $this->assertSame(1, AnnouncementSetting::count());
    }

    public function test_a_post_without_a_settings_row_uses_the_defaults(): void
    {
        $announcement = Announcement::create(['title' => 'Old', 'body' => 'B']);

        $this->assertSame(0, AnnouncementSetting::count());
        $this->assertTrue($announcement->setting('comments_enabled'));
        $this->getJson("/api/announcements/{$announcement->id}", $this->headers())
            ->assertOk()
            ->assertJsonPath('settings.likes_enabled', true)
            ->assertJsonPath('settings.notify_enabled', true);
    }

    public function test_comments_can_be_turned_off_per_post(): void
    {
        $announcement = $this->makePost(['comments_enabled' => false]);

        $this->postJson("/api/announcements/{$announcement->id}/comments", ['body' => 'hi'], $this->headers())
            ->assertForbidden();
    }

    public function test_likes_can_be_turned_off_per_post_including_its_comments(): void
    {
        $announcement = $this->makePost(['likes_enabled' => false]);
        $comment = AnnouncementComment::create(['announcement_id' => $announcement->id, 'user_id' => $this->authUser->id, 'body' => 'hi']);

        $this->postJson("/api/announcements/{$announcement->id}/like", [], $this->headers())->assertForbidden();
        $this->postJson("/api/announcements/announcement/comments/{$comment->id}/like", [], $this->headers())->assertForbidden();
    }

    public function test_the_like_count_can_be_hidden_from_users(): void
    {
        $this->makePost(['show_likes_count' => false]);
        $this->makePost();

        $response = $this->getJson('/api/announcements/visible', $this->headers())->assertOk();

        $this->assertArrayNotHasKey('likes_count', $response->json('0'));
        $this->assertArrayHasKey('likes_count', $response->json('1'));
    }

    public function test_an_update_changes_only_the_settings_it_sends(): void
    {
        $announcement = $this->makePost(['likes_enabled' => false]);

        $this->putJson("/api/announcements/{$announcement->id}", ['settings' => ['comments_enabled' => false]], $this->headers())
            ->assertOk()
            ->assertJsonPath('settings.likes_enabled', false)
            ->assertJsonPath('settings.comments_enabled', false)
            ->assertJsonPath('settings.mentions_enabled', true);

        $this->assertSame(1, AnnouncementSetting::count());
    }

    public function test_reading_is_required_by_default_and_can_be_turned_off_on_create(): void
    {
        $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B'], $this->headers())
            ->assertCreated()->assertJsonPath('settings.require_reading', true);

        $this->postJson('/api/announcements', [
            'title' => 'A', 'body' => 'B', 'settings' => ['require_reading' => false],
        ], $this->headers())->assertCreated()->assertJsonPath('settings.require_reading', false);
    }

    public function test_reading_can_be_turned_off_and_on_again_on_update(): void
    {
        $announcement = $this->makePost();

        $this->putJson("/api/announcements/{$announcement->id}", ['settings' => ['require_reading' => false]], $this->headers())
            ->assertOk()->assertJsonPath('settings.require_reading', false);
        $this->getJson('/api/announcements/visible', $this->headers())->assertOk()->assertJsonPath('0.settings.require_reading', false);

        $this->putJson("/api/announcements/{$announcement->id}", ['settings' => ['require_reading' => true]], $this->headers())
            ->assertOk()->assertJsonPath('settings.require_reading', true);
    }

    public function test_a_post_without_a_settings_row_requires_reading(): void
    {
        $announcement = Announcement::create(['title' => 'Old', 'body' => 'B']);

        $this->assertTrue($announcement->setting('require_reading'));
    }

    public function test_unknown_setting_keys_are_ignored(): void
    {
        $announcement = $this->makePost(['comments_enabled' => false, 'nonsense' => 1]);

        $this->assertFalse($announcement->fresh()->setting('comments_enabled'));
        $this->assertNull($announcement->fresh()->setting('nonsense'));
    }

    public function test_the_post_notification_can_be_turned_off_and_uses_the_configured_channels(): void
    {
        $this->postJson('/api/announcements', [
            'title' => 'A', 'body' => 'B', 'settings' => ['notify_enabled' => false],
        ], $this->headers())->assertCreated();

        $this->assertSame(0, InAppNotification::count());

        // Channels come from config: mobile only writes no in-app (web) row.
        config(['services.announcements.default_notify_channels' => ['mobile']]);
        $this->postJson('/api/announcements', ['title' => 'C', 'body' => 'D'], $this->headers())->assertCreated();
        $this->assertSame(0, InAppNotification::count());

        config(['services.announcements.default_notify_channels' => ['web']]);
        $this->postJson('/api/announcements', ['title' => 'E', 'body' => 'F'], $this->headers())->assertCreated();
        $this->assertSame(1, InAppNotification::count());
    }

    public function test_a_non_boolean_setting_is_rejected(): void
    {
        $this->postJson('/api/announcements', [
            'title' => 'A', 'body' => 'B', 'settings' => ['notify_enabled' => 'sometimes'],
        ], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('settings.notify_enabled');
    }

    public function test_deleting_the_post_removes_its_settings_row(): void
    {
        $announcement = $this->makePost(['likes_enabled' => false]);

        $this->deleteJson("/api/announcements/{$announcement->id}", [], $this->headers())->assertOk();

        $this->assertSame(0, AnnouncementSetting::count());
    }

    public function test_the_comment_length_limit_comes_from_config(): void
    {
        config(['services.announcements.comment_max_length' => 5]);
        $announcement = $this->makePost();

        $this->postJson("/api/announcements/{$announcement->id}/comments", ['body' => 'too long'], $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('body');
    }
}
