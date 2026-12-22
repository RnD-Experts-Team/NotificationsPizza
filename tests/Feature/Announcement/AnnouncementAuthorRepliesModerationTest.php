<?php

namespace Tests\Feature\Announcement;

use App\Models\Announcement;
use App\Models\AnnouncementComment;
use App\Models\AnnouncementLike;
use App\Models\InAppNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/** Who wrote a post, replies to comments, and the admin's delete of anyone's comment. */
class AnnouncementAuthorRepliesModerationTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    private Announcement $announcement;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer(); // user 9, Dana
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'ahmad@example.com']);
        User::create(['id' => 11, 'name' => 'Sara', 'email' => 'sara@example.com']);
        $this->announcement = Announcement::create(['title' => 'A', 'body' => 'B']);
    }

    private function comment(array $payload, ?Announcement $announcement = null)
    {
        $id = ($announcement ?? $this->announcement)->id;

        return $this->postJson("/api/announcements/{$id}/comments", $payload, $this->headers());
    }

    private function commentBy(int $userId, array $attributes = []): AnnouncementComment
    {
        return AnnouncementComment::create($attributes + [
            'announcement_id' => $this->announcement->id,
            'user_id' => $userId,
            'body' => 'from '.$userId,
        ]);
    }

    // ── Author ──────────────────────────────────────────────────────────────

    public function test_a_new_post_records_its_author_and_every_endpoint_returns_it(): void
    {
        $id = $this->postJson('/api/announcements', ['title' => 'Hello', 'body' => 'World'], $this->headers())
            ->assertCreated()
            ->assertJsonPath('created_by', 9)
            ->assertJsonPath('author', ['id' => 9, 'name' => 'Dana'])
            ->json('id');

        $authorIn = fn (array $items) => collect($items)->firstWhere('id', $id)['author'] ?? null;

        $this->getJson("/api/announcements/{$id}", $this->headers())->assertOk()->assertJsonPath('author', ['id' => 9, 'name' => 'Dana']);
        $this->assertSame(['id' => 9, 'name' => 'Dana'], $authorIn($this->getJson('/api/announcements', $this->headers())->assertOk()->json('data')));
        $this->assertSame(['id' => 9, 'name' => 'Dana'], $authorIn($this->getJson('/api/announcements/visible', $this->headers())->assertOk()->json()));
        $this->assertSame(['id' => 9, 'name' => 'Dana'], $authorIn($this->getJson('/api/announcements/unseen', $this->headers())->assertOk()->json()));
        $this->getJson("/api/announcements/reports/{$id}", $this->headers())->assertOk()->assertJsonPath('announcement.author.name', 'Dana');
    }

    public function test_an_edit_by_someone_else_keeps_the_original_author(): void
    {
        $post = Announcement::create(['title' => 'T', 'body' => 'B', 'created_by' => 10]);

        $this->putJson("/api/announcements/{$post->id}", ['title' => 'New'], $this->headers())
            ->assertOk()
            ->assertJsonPath('author', ['id' => 10, 'name' => 'Ahmad']);
    }

    public function test_a_post_without_an_author_returns_null(): void
    {
        $this->getJson("/api/announcements/{$this->announcement->id}", $this->headers())
            ->assertOk()
            ->assertJsonPath('created_by', null)
            ->assertJsonPath('author', null);
    }

    // ── Replies ─────────────────────────────────────────────────────────────

    public function test_a_reply_is_saved_under_its_comment_and_the_list_shows_top_level_comments_with_reply_counts(): void
    {
        $parent = $this->commentBy(10);

        $this->comment(['body' => 'answer', 'parent_id' => $parent->id])
            ->assertCreated()
            ->assertJsonPath('parent_id', $parent->id)
            ->assertJsonPath('replies_count', 0);

        $this->getJson("/api/announcements/{$this->announcement->id}/comments", $this->headers())
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $parent->id)
            ->assertJsonPath('data.0.parent_id', null)
            ->assertJsonPath('data.0.replies_count', 1);
    }

    public function test_the_replies_endpoint_pages_a_comments_replies_oldest_first(): void
    {
        $parent = $this->commentBy(10);
        $first = $this->commentBy(11, ['parent_id' => $parent->id, 'body' => 'first']);
        $this->commentBy(9, ['parent_id' => $parent->id, 'body' => 'second']);
        $first->likes()->create(['user_id' => 9]);

        $this->getJson("/api/announcements/announcement/comments/{$parent->id}/replies?per_page=1", $this->headers())
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('last_page', 2)
            ->assertJsonPath('data.0.body', 'first')
            ->assertJsonPath('data.0.user.name', 'Sara')
            ->assertJsonPath('data.0.likes_count', 1)
            ->assertJsonPath('data.0.liked_by_me', true)
            ->assertJsonPath('data.0.mentions', []);
    }

    public function test_a_reply_to_a_reply_goes_under_the_top_level_comment(): void
    {
        $parent = $this->commentBy(10);
        $reply = $this->commentBy(11, ['parent_id' => $parent->id]);

        $this->comment(['body' => 'deeper', 'parent_id' => $reply->id])
            ->assertCreated()
            ->assertJsonPath('parent_id', $parent->id);
    }

    public function test_a_parent_from_another_announcement_is_rejected(): void
    {
        $other = Announcement::create(['title' => 'Other', 'body' => 'B']);
        $foreign = AnnouncementComment::create(['announcement_id' => $other->id, 'user_id' => 10, 'body' => 'x']);

        $this->comment(['body' => 'reply', 'parent_id' => $foreign->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('parent_id');

        $this->comment(['body' => 'reply', 'parent_id' => 999999])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('parent_id');
    }

    public function test_replies_follow_the_comments_setting(): void
    {
        $parent = $this->commentBy(10);
        $this->announcement->saveSettings(['comments_enabled' => false]);

        $this->comment(['body' => 'reply', 'parent_id' => $parent->id])->assertForbidden();
    }

    public function test_the_person_replied_to_is_notified_once(): void
    {
        $parent = $this->commentBy(10);

        $reply = $this->comment(['body' => 'thanks', 'parent_id' => $parent->id])->assertCreated()->json('id');

        $notification = InAppNotification::sole();
        $this->assertSame(10, $notification->user_id);
        $this->assertSame('announcement.comment.reply', $notification->type);
        $this->assertSame('Dana replied to your comment', $notification->title);
        $this->assertSame("/announcements/{$this->announcement->id}?comment={$reply}", $notification->action_url);
        $this->assertSame($parent->id, $notification->data['parent_id']);
        $this->assertSame($reply, $notification->data['comment_id']);
    }

    public function test_a_reply_that_also_mentions_the_parent_author_sends_one_notification(): void
    {
        $parent = $this->commentBy(10);

        $this->comment(['body' => '@Ahmad thanks', 'parent_id' => $parent->id, 'mention_user_ids' => [10]])->assertCreated();

        $this->assertSame(1, InAppNotification::count());
        $this->assertSame('announcement.comment.mention', InAppNotification::sole()->type);
        $this->assertSame($parent->id, InAppNotification::sole()->data['parent_id']);
    }

    public function test_replying_to_your_own_comment_notifies_nobody(): void
    {
        $parent = $this->commentBy(9);

        $this->comment(['body' => 'me again', 'parent_id' => $parent->id])->assertCreated();

        $this->assertSame(0, InAppNotification::count());
    }

    public function test_deleting_a_comment_deletes_its_replies_their_likes_and_their_files(): void
    {
        Storage::fake('public');
        $path = 'announcements/media/'.Str::uuid().'.png';
        Storage::disk('public')->put($path, 'png');

        $parent = $this->commentBy(9);
        $reply = $this->commentBy(10, ['parent_id' => $parent->id, 'media_path' => $path, 'media_type' => 'image']);
        $reply->likes()->create(['user_id' => 11]);

        $this->deleteJson("/api/announcements/announcement/comments/{$parent->id}", [], $this->headers())->assertOk();

        $this->assertSame(0, AnnouncementComment::count());
        $this->assertSame(0, AnnouncementLike::count());
        Storage::disk('public')->assertMissing($path);
    }

    public function test_deleting_the_announcement_deletes_comments_and_replies(): void
    {
        $parent = $this->commentBy(10);
        $reply = $this->commentBy(11, ['parent_id' => $parent->id]);
        $reply->likes()->create(['user_id' => 9]);

        $this->deleteJson("/api/announcements/{$this->announcement->id}", [], $this->headers())->assertOk();

        $this->assertSame(0, AnnouncementComment::count());
        $this->assertSame(0, AnnouncementLike::count());
    }

    public function test_the_report_counts_replies_and_marks_them(): void
    {
        $parent = $this->commentBy(10);
        $this->commentBy(11, ['parent_id' => $parent->id]);

        $this->getJson("/api/announcements/reports/{$this->announcement->id}", $this->headers())
            ->assertOk()
            ->assertJsonPath('summary.comments_count', 2)
            ->assertJsonPath('comments.meta.total', 2);

        $csv = $this->get("/api/announcements/reports/{$this->announcement->id}?format=csv&list=comments", $this->headers())
            ->assertOk()
            ->streamedContent();

        $this->assertStringStartsWith('id,user_id,user_name,body,media_type,likes_count,created_at,parent_id', $csv);
    }

    // ── Admin delete ────────────────────────────────────────────────────────

    public function test_the_own_comment_route_still_refuses_someone_elses_comment(): void
    {
        $comment = $this->commentBy(10);

        $this->deleteJson("/api/announcements/announcement/comments/{$comment->id}", [], $this->headers())->assertForbidden();
        $this->assertModelExists($comment);
    }

    public function test_the_admin_route_deletes_anyones_comment_with_its_replies(): void
    {
        $comment = $this->commentBy(10);
        $this->commentBy(11, ['parent_id' => $comment->id]);

        $this->deleteJson("/api/announcements/admin/comments/{$comment->id}", [], $this->headers())
            ->assertOk()
            ->assertJsonPath('message', 'Comment deleted successfully.');

        $this->assertSame(0, AnnouncementComment::count());
    }

    public function test_the_admin_route_deletes_a_single_reply_and_leaves_its_comment(): void
    {
        $comment = $this->commentBy(10);
        $reply = $this->commentBy(11, ['parent_id' => $comment->id]);

        $this->deleteJson("/api/announcements/admin/comments/{$reply->id}", [], $this->headers())->assertOk();

        $this->assertModelMissing($reply);
        $this->assertModelExists($comment);
    }

    public function test_the_admin_route_asks_pizzasys_for_that_exact_route(): void
    {
        $comment = $this->commentBy(10);

        $this->deleteJson("/api/announcements/admin/comments/{$comment->id}", [], $this->headers())->assertOk();

        \Illuminate\Support\Facades\Http::assertSent(fn ($request) => str_contains($request->url(), 'auth.test')
            && data_get($request->data(), 'method') === 'DELETE'
            && data_get($request->data(), 'path') === "/api/announcements/admin/comments/{$comment->id}");
    }
}
