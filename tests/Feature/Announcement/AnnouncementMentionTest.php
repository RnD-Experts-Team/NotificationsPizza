<?php

namespace Tests\Feature\Announcement;

use App\Models\Announcement;
use App\Models\AnnouncementMention;
use App\Models\InAppNotification;
use App\Models\User;
use App\Models\UserStoreRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

class AnnouncementMentionTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    private Announcement $announcement;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer();
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'ahmad@example.com']);
        User::create(['id' => 11, 'name' => 'Sara', 'email' => 'sara@example.com']);
        $this->announcement = Announcement::create(['title' => 'A', 'body' => 'B']);
    }

    private function comment(array $payload)
    {
        return $this->postJson("/api/announcements/{$this->announcement->id}/comments", $payload, $this->headers());
    }

    public function test_the_picker_searches_users_by_name(): void
    {
        $this->getJson('/api/announcements/mentions/users?q=ahm', $this->headers())
            ->assertOk()
            ->assertExactJson(['data' => [['id' => 10, 'name' => 'Ahmad']]]);
    }

    public function test_mentioned_users_are_saved_and_notified_but_not_the_author_or_duplicates(): void
    {
        $this->comment(['body' => 'thanks @Ahmad', 'mention_user_ids' => [10, $this->authUser->id]])
            ->assertCreated()
            ->assertJsonPath('mentions', [['id' => 10, 'name' => 'Ahmad']]);

        $this->assertSame([10], AnnouncementMention::pluck('user_id')->all());

        $notification = InAppNotification::sole();
        $this->assertSame(10, $notification->user_id);
        $this->assertSame('announcement.comment.mention', $notification->type);
        $this->assertSame('Dana mentioned you in a comment', $notification->title);
    }

    public function test_a_comment_without_mentions_notifies_nobody(): void
    {
        $this->comment(['body' => 'plain'])->assertCreated()->assertJsonPath('mentions', []);

        $this->assertSame(0, InAppNotification::count());
    }

    public function test_the_comment_list_carries_each_comments_mentions(): void
    {
        $this->comment(['body' => 'hi', 'mention_user_ids' => [10, 11]])->assertCreated();

        $mentions = $this->getJson("/api/announcements/{$this->announcement->id}/comments", $this->headers())
            ->assertOk()
            ->json('data.0.mentions');

        $this->assertEqualsCanonicalizing([['id' => 10, 'name' => 'Ahmad'], ['id' => 11, 'name' => 'Sara']], $mentions);
    }

    public function test_mentions_can_be_turned_off_per_post(): void
    {
        $this->announcement->update(['settings' => ['mentions_enabled' => false]]);

        $this->comment(['body' => 'hi', 'mention_user_ids' => [10]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('mention_user_ids');
    }

    public function test_an_unknown_user_cannot_be_mentioned(): void
    {
        $this->comment(['body' => 'hi', 'mention_user_ids' => [999]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('mention_user_ids');
    }

    public function test_the_mention_cap_comes_from_config(): void
    {
        config(['services.announcements.mentions.max_per_comment' => 1]);

        $this->comment(['body' => 'hi', 'mention_user_ids' => [10, 11]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('mention_user_ids');
    }

    public function test_same_store_scope_limits_who_can_be_searched_and_mentioned(): void
    {
        config(['services.announcements.mentions.scope' => 'same_store']);
        UserStoreRole::create(['id' => 1, 'user_id' => $this->authUser->id, 'store_id' => 'S1', 'role_name' => 'Manager']);
        UserStoreRole::create(['id' => 2, 'user_id' => 10, 'store_id' => 'S1', 'role_name' => 'Staff']);
        UserStoreRole::create(['id' => 3, 'user_id' => 11, 'store_id' => 'S2', 'role_name' => 'Staff']);

        $this->getJson('/api/announcements/mentions/users?q=a', $this->headers())
            ->assertOk()
            ->assertJsonMissing(['name' => 'Sara'])
            ->assertJsonFragment(['name' => 'Ahmad']);

        $this->comment(['body' => 'hi', 'mention_user_ids' => [11]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('mention_user_ids');
    }

    public function test_deleting_the_comment_removes_its_mentions(): void
    {
        $id = $this->comment(['body' => 'hi', 'mention_user_ids' => [10]])->json('id');

        $this->deleteJson("/api/announcements/announcement/comments/{$id}", [], $this->headers())->assertOk();

        // Polymorphic rows don't cascade by FK; this guards against leftovers.
        $this->assertSame(0, AnnouncementMention::count());
    }

    public function test_an_announcement_body_can_mention_people_who_get_notified(): void
    {
        $response = $this->postJson('/api/announcements', [
            'title' => 'Welcome', 'body' => 'Thanks @Ahmad', 'mention_user_ids' => [10, $this->authUser->id],
            'settings' => ['notify_channels' => []],
        ], $this->headers())
            ->assertCreated()
            ->assertJsonPath('mentions', [['id' => 10, 'name' => 'Ahmad']]);

        $notification = InAppNotification::sole();
        $this->assertSame(10, $notification->user_id);
        $this->assertSame('announcement.mention', $notification->type);
        $this->assertSame('Dana mentioned you in an announcement', $notification->title);
        $this->assertSame($response->json('id'), $notification->data['announcement_id']);
    }

    public function test_editing_the_body_mentions_syncs_and_only_new_people_are_notified(): void
    {
        $id = $this->postJson('/api/announcements', [
            'title' => 'T', 'body' => '@Ahmad', 'mention_user_ids' => [10], 'settings' => ['notify_channels' => []],
        ], $this->headers())->json('id');

        // Ahmad stays, Sara is added: only Sara is notified this time.
        $this->putJson("/api/announcements/{$id}", ['body' => '@Ahmad @Sara', 'mention_user_ids' => [10, 11]], $this->headers())
            ->assertOk();
        $this->assertSame([10, 11], InAppNotification::where('type', 'announcement.mention')->orderBy('id')->pluck('user_id')->all());

        // Ahmad removed from the text: his mention goes, nobody new is notified.
        $this->putJson("/api/announcements/{$id}", ['body' => '@Sara', 'mention_user_ids' => [11]], $this->headers())
            ->assertOk()
            ->assertJsonPath('mentions', [['id' => 11, 'name' => 'Sara']]);
        $this->assertSame(2, InAppNotification::where('type', 'announcement.mention')->count());

        // Not sent at all: mentions stay as they are.
        $this->putJson("/api/announcements/{$id}", ['title' => 'T2'], $this->headers())
            ->assertOk()
            ->assertJsonPath('mentions', [['id' => 11, 'name' => 'Sara']]);
    }

    public function test_the_visible_list_carries_the_body_mentions(): void
    {
        $this->postJson('/api/announcements', [
            'title' => 'T', 'body' => '@Sara', 'mention_user_ids' => [11], 'settings' => ['notify_channels' => []],
        ], $this->headers())->assertCreated();

        $byTitle = collect($this->getJson('/api/announcements/visible', $this->headers())->assertOk()->json())->keyBy('title');

        $this->assertSame([['id' => 11, 'name' => 'Sara']], $byTitle['T']['mentions']);
        $this->assertSame([], $byTitle['A']['mentions']);
    }

    public function test_an_announcement_cannot_mention_an_unknown_user(): void
    {
        $this->postJson('/api/announcements', ['title' => 'T', 'body' => 'B', 'mention_user_ids' => [999]], $this->headers())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('mention_user_ids');
    }

    public function test_deleting_the_announcement_removes_its_likes_and_its_comments_mentions(): void
    {
        $this->comment(['body' => 'hi', 'mention_user_ids' => [10]])->assertCreated();
        $this->postJson("/api/announcements/{$this->announcement->id}/like", [], $this->headers())->assertOk();

        $this->deleteJson("/api/announcements/{$this->announcement->id}", [], $this->headers())->assertOk();

        $this->assertSame(0, AnnouncementMention::count());
        $this->assertSame(0, \App\Models\AnnouncementLike::count());
    }
}
