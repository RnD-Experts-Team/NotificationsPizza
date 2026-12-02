<?php

namespace Tests\Feature\Announcement;

use App\Models\Announcement;
use App\Models\AnnouncementComment;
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
        return Announcement::create(['title' => 'A', 'body' => 'B', 'settings' => $settings]);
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
                'notify_channels' => ['web'],
            ]);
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

    public function test_an_update_changes_only_the_settings_it_sends_and_stores_only_overrides(): void
    {
        $announcement = $this->makePost(['likes_enabled' => false]);

        $this->putJson("/api/announcements/{$announcement->id}", ['settings' => ['comments_enabled' => false]], $this->headers())
            ->assertOk()
            ->assertJsonPath('settings.likes_enabled', false)
            ->assertJsonPath('settings.comments_enabled', false)
            ->assertJsonPath('settings.mentions_enabled', true);

        $this->assertEqualsCanonicalizing(
            ['likes_enabled' => false, 'comments_enabled' => false],
            $announcement->fresh()->storedSettings(),
        );
    }

    public function test_unknown_setting_keys_are_not_stored(): void
    {
        $announcement = $this->makePost(['comments_enabled' => false, 'nonsense' => 1]);

        $this->assertSame(['comments_enabled' => false], $announcement->fresh()->storedSettings());
    }

    public function test_the_post_notifies_on_its_own_channels(): void
    {
        $this->postJson('/api/announcements', [
            'title' => 'A', 'body' => 'B', 'settings' => ['notify_channels' => ['mobile']],
        ], $this->headers())->assertCreated();

        // mobile only: no in-app (web) notification row is written
        $this->assertSame(0, InAppNotification::count());

        $this->postJson('/api/announcements', ['title' => 'C', 'body' => 'D'], $this->headers())->assertCreated();

        $this->assertSame(1, InAppNotification::count());
    }

    public function test_an_unsupported_channel_is_rejected(): void
    {
        $this->postJson('/api/announcements', [
            'title' => 'A', 'body' => 'B', 'settings' => ['notify_channels' => ['sms']],
        ], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('settings.notify_channels.0');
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
