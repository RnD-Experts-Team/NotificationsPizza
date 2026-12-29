<?php

namespace App\Services\Announcement;

use App\Jobs\SendBulkNotificationJob;
use App\Models\Announcement;
use App\Models\AnnouncementComment;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AnnouncementCommentService
{
    public function __construct(
        private readonly AnnouncementMediaService $mediaService,
    ) {
    }

    /**
     * The top-level comments, oldest first (chat-style), each with its
     * `replies_count`. Replies come from listReplies().
     */
    public function listForAnnouncement(int $announcementId, int $userId, int $perPage = 15): LengthAwarePaginator
    {
        return $this->decorated(
            AnnouncementComment::query()->where('announcement_id', $announcementId)->whereNull('parent_id')->withCount('replies'),
            $userId,
            $perPage,
        );
    }

    /** One comment's replies, oldest first, in the same shape as a comment. */
    public function listReplies(AnnouncementComment $comment, int $userId, int $perPage = 10): LengthAwarePaginator
    {
        return $this->decorated($comment->replies()->getQuery(), $userId, $perPage);
    }

    public function create(Announcement $announcement, int $userId, array $data): AnnouncementComment
    {
        if (!$announcement->setting('comments_enabled')) {
            throw new AuthorizationException('Comments are turned off for this announcement.');
        }

        $parent = $this->parentFor($announcement, $data['parent_id'] ?? null);
        $mentionIds = (array) ($data['mention_user_ids'] ?? []);

        if ($mentionIds !== [] && !$announcement->setting('mentions_enabled')) {
            throw ValidationException::withMessages([
                'mention_user_ids' => 'Mentions are turned off for this announcement.',
            ]);
        }

        [$comment, $mentioned] = DB::transaction(function () use ($announcement, $userId, $data, $mentionIds, $parent) {
            $comment = AnnouncementComment::query()->create([
                'announcement_id' => $announcement->id,
                'parent_id' => $parent?->id,
                'user_id' => $userId,
                'body' => $data['body'] ?? null,
                'media_path' => $data['media_path'] ?? null,
                'media_type' => $data['media_type'] ?? null,
            ]);

            return [$comment, $comment->addMentions($mentionIds, $userId)];
        });

        $comment->load(['user:id,name', 'mentionedUsers:id,name']);
        $comment->setAttribute('replies_count', 0);
        $comment->setAttribute('likes_count', 0);
        $comment->setAttribute('liked_by_me', false);

        // On a targeted announcement a notification only reaches people who can see it.
        $recipients = $announcement->targeted ? $announcement->currentRecipients()->pluck('user_id')->all() : null;
        $canSee = fn (int $id) => $recipients === null || in_array($id, $recipients, true);

        $mentioned = array_values(array_filter($mentioned, $canSee));

        // On a targeted announcement a mention only reaches people who can see it.
        if ($announcement->targeted) {
            $mentioned = array_values(array_intersect($mentioned, $announcement->currentRecipients()->pluck('user_id')->all()));
        }

        // Never dispatch with an empty list: SendBulkNotificationJob treats
        // "no user ids" as "every user".
        if ($mentioned !== []) {
            dispatch(new SendBulkNotificationJob(
                channels: (array) config('services.announcements.mentions.notify_channels', ['web']),
                payload: [
                    'type' => 'announcement.comment.mention',
                    'title' => ($comment->user?->name ?? 'Someone').' mentioned you in a comment',
                    'body' => Str::limit((string) $comment->body, 120),
                    'action_url' => "/announcements/{$announcement->id}?comment={$comment->id}",
                    'announcement_id' => $announcement->id,
                    'comment_id' => $comment->id,
                    'parent_id' => $comment->parent_id,
                    'mentioned_by' => ['id' => $userId, 'name' => $comment->user?->name],
                ],
                userIds: $mentioned,
            ));
        }

        // The person replied to — unless it is the replier, or they already got the mention.
        $parentAuthor = $parent ? (int) $parent->user_id : null;

        if ($parentAuthor !== null && $parentAuthor !== $userId && !in_array($parentAuthor, $mentioned, true) && $canSee($parentAuthor)) {
            dispatch(new SendBulkNotificationJob(
                channels: (array) config('services.announcements.mentions.notify_channels', ['web']),
                payload: [
                    'type' => 'announcement.comment.reply',
                    'title' => ($comment->user?->name ?? 'Someone').' replied to your comment',
                    'body' => Str::limit((string) $comment->body, 120),
                    'action_url' => "/announcements/{$announcement->id}?comment={$comment->id}",
                    'announcement_id' => $announcement->id,
                    'comment_id' => $comment->id,
                    'parent_id' => $parent->id,
                    'replied_by' => ['id' => $userId, 'name' => $comment->user?->name],
                ],
                userIds: [$parentAuthor],
            ));
        }

        // The post's author, on every comment and reply — unless they wrote it,
        // or already got a bell for it above (mentioned, or it's their comment
        // being replied to). Course posts have no author.
        $postAuthor = $announcement->created_by !== null ? (int) $announcement->created_by : null;

        if ($postAuthor !== null && $postAuthor !== $userId && $postAuthor !== $parentAuthor && !in_array($postAuthor, $mentioned, true)) {
            $name = $comment->user?->name ?? 'Someone';

            dispatch(new SendBulkNotificationJob(
                channels: (array) config('services.announcements.mentions.notify_channels', ['web']),
                payload: [
                    'type' => 'announcement.comment.new',
                    'title' => $parent ? "{$name} replied to a comment on your announcement" : "{$name} commented on your announcement",
                    'body' => Str::limit((string) $comment->body, 120),
                    'action_url' => "/announcements/{$announcement->id}?comment={$comment->id}",
                    'announcement_id' => $announcement->id,
                    'comment_id' => $comment->id,
                    'parent_id' => $comment->parent_id,
                    'commented_by' => ['id' => $userId, 'name' => $comment->user?->name],
                ],
                userIds: [$postAuthor],
            ));
        }

        return $comment->exposeMentions();
    }

    /** The comment's own author only. */
    public function delete(AnnouncementComment $comment, int $requestingUserId): void
    {
        if ($comment->user_id !== $requestingUserId) {
            throw new AuthorizationException('You can only delete your own comment.');
        }

        $this->destroy($comment);
    }

    /**
     * Anyone's comment. Who may call it is decided by pizzasys for the admin
     * route (DELETE /announcements/admin/comments/{comment}); there is no role
     * check here on purpose.
     */
    public function deleteAsModerator(AnnouncementComment $comment, int $moderatorId): void
    {
        Log::info('Announcement comment deleted by a moderator', [
            'comment_id' => $comment->id,
            'announcement_id' => $comment->announcement_id,
            'author_id' => $comment->user_id,
            'moderator_id' => $moderatorId,
            'replies' => $comment->replies()->count(),
        ]);

        $this->destroy($comment);
    }

    /** Deletes the comment, its replies (the model does that) and every one of their media files. */
    private function destroy(AnnouncementComment $comment): void
    {
        $mediaPaths = $comment->replies()->pluck('media_path')->push($comment->media_path)->filter()->all();

        $comment->delete();

        foreach ($mediaPaths as $path) {
            $this->mediaService->deleteByPath($path);
        }
    }

    /**
     * The comment a new one replies to, on this announcement. A reply to a
     * reply goes under that reply's parent: one level only.
     */
    private function parentFor(Announcement $announcement, mixed $parentId): ?AnnouncementComment
    {
        if ($parentId === null) {
            return null;
        }

        $parent = AnnouncementComment::query()->where('announcement_id', $announcement->id)->find((int) $parentId);

        if ($parent === null) {
            throw ValidationException::withMessages([
                'parent_id' => 'The comment you are replying to does not exist on this announcement.',
            ]);
        }

        return $parent->parent_id ? $parent->parent : $parent;
    }

    private function decorated(Builder $query, int $userId, int $perPage): LengthAwarePaginator
    {
        return $query
            ->with(['user:id,name', 'mentionedUsers:id,name'])
            ->withCount('likes')
            ->with(['likes' => function ($query) use ($userId) {
                $query->where('user_id', $userId);
            }])
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate($perPage)
            ->through(function (AnnouncementComment $comment) {
                $comment->setAttribute('liked_by_me', $comment->likes->isNotEmpty());
                $comment->makeHidden('likes');

                return $comment->exposeMentions();
            });
    }
}
