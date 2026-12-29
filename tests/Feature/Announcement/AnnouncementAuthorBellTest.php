<?php

namespace Tests\Feature\Announcement;

use App\Models\Announcement;
use App\Models\AnnouncementComment;
use App\Models\InAppNotification;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * The post's author gets a bell (announcement.comment.new) for every comment
 * and reply on their post. A reply also still bells the comment's writer
 * (announcement.comment.reply). Nobody gets two bells for one comment.
 * The caller is always Dana (9).
 */
class AnnouncementAuthorBellTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer(); // user 9, Dana
        User::create(['id' => 10, 'name' => 'Ahmad', 'email' => 'ahmad@example.com']);
        User::create(['id' => 11, 'name' => 'Sara', 'email' => 'sara@example.com']);
    }

    private function postBy(?int $author): Announcement
    {
        return Announcement::create(['title' => 'A', 'body' => 'B', 'created_by' => $author]);
    }

    private function comment(Announcement $post, array $payload): int
    {
        return $this->postJson("/api/announcements/{$post->id}/comments", $payload, $this->headers())
            ->assertCreated()
            ->json('id');
    }

    private function commentBy(Announcement $post, int $userId): AnnouncementComment
    {
        return AnnouncementComment::create(['announcement_id' => $post->id, 'user_id' => $userId, 'body' => 'from '.$userId]);
    }

    /** @return array<int, string> "user:type" for every bell, sorted. */
    private function bells(): array
    {
        return InAppNotification::query()->get(['user_id', 'type'])
            ->map(fn ($n) => "{$n->user_id}:{$n->type}")
            ->sort()->values()->all();
    }

    public function test_a_comment_bells_the_post_author(): void
    {
        $post = $this->postBy(10);
        $commentId = $this->comment($post, ['body' => 'Nice']);

        $this->assertSame(['10:announcement.comment.new'], $this->bells());

        $bell = InAppNotification::sole();
        $this->assertSame('Dana commented on your announcement', $bell->title);
        $this->assertSame("/announcements/{$post->id}?comment={$commentId}", $bell->action_url);
    }

    public function test_a_reply_bells_both_the_post_author_and_the_comment_writer(): void
    {
        $post = $this->postBy(10);
        $sara = $this->commentBy($post, 11);

        $this->comment($post, ['body' => 'Agree', 'parent_id' => $sara->id]);

        $this->assertSame(['10:announcement.comment.new', '11:announcement.comment.reply'], $this->bells());
        $this->assertSame('Dana replied to a comment on your announcement', InAppNotification::where('user_id', 10)->value('title'));
    }

    public function test_a_reply_to_the_authors_own_comment_sends_them_one_bell_only(): void
    {
        $post = $this->postBy(10);
        $ahmad = $this->commentBy($post, 10);

        $this->comment($post, ['body' => 'Thanks', 'parent_id' => $ahmad->id]);

        $this->assertSame(['10:announcement.comment.reply'], $this->bells());
    }

    public function test_the_comment_writer_replying_still_bells_the_post_author(): void
    {
        $post = $this->postBy(10);
        $mine = $this->commentBy($post, 9);

        $this->comment($post, ['body' => 'Also', 'parent_id' => $mine->id]);

        $this->assertSame(['10:announcement.comment.new'], $this->bells());
    }

    public function test_the_post_author_replying_bells_only_the_comment_writer(): void
    {
        $post = $this->postBy(9);
        $sara = $this->commentBy($post, 11);

        $this->comment($post, ['body' => 'Thanks', 'parent_id' => $sara->id]);

        $this->assertSame(['11:announcement.comment.reply'], $this->bells());
    }

    public function test_no_bell_for_a_comment_on_your_own_post(): void
    {
        $this->comment($this->postBy(9), ['body' => 'My own']);

        $this->assertSame([], $this->bells());
    }

    public function test_a_mentioned_author_gets_the_mention_bell_only(): void
    {
        $this->comment($this->postBy(10), ['body' => 'hi @Ahmad', 'mention_user_ids' => [10]]);

        $this->assertSame(['10:announcement.comment.mention'], $this->bells());
    }

    public function test_a_post_without_an_author_sends_no_author_bell(): void
    {
        $this->comment($this->postBy(null), ['body' => 'Hello']);

        $this->assertSame([], $this->bells());
    }
}
