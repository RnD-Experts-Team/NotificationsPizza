<?php

namespace App\Services\Announcement;

use App\Jobs\SendBulkNotificationJob;
use App\Models\Announcement;
use App\Models\AnnouncementComment;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AnnouncementCommentService
{
    public function __construct(
        private readonly AnnouncementMediaService $mediaService,
    ) {
    }

    /**
     * Oldest-first (chat-style) — see the open question in the task list
     * about whether the manager wants it the other way around.
     */
    public function listForAnnouncement(int $announcementId, int $userId, int $perPage = 15): LengthAwarePaginator
    {
        return AnnouncementComment::query()
            ->where('announcement_id', $announcementId)
            ->with(['user:id,name', 'mentionedUsers:id,name'])
            ->withCount('likes')
            ->with(['likes' => function ($query) use ($userId) {
                $query->where('user_id', $userId);
            }])
            ->orderBy('created_at')
            ->paginate($perPage)
            ->through(function (AnnouncementComment $comment) {
                $comment->setAttribute('liked_by_me', $comment->likes->isNotEmpty());
                $comment->makeHidden('likes');

                return $this->withMentions($comment);
            });
    }

    public function create(Announcement $announcement, int $userId, array $data): AnnouncementComment
    {
        if (!$announcement->setting('comments_enabled')) {
            throw new AuthorizationException('Comments are turned off for this announcement.');
        }

        $mentionIds = (array) ($data['mention_user_ids'] ?? []);

        if ($mentionIds !== [] && !$announcement->setting('mentions_enabled')) {
            throw ValidationException::withMessages([
                'mention_user_ids' => 'Mentions are turned off for this announcement.',
            ]);
        }

        [$comment, $mentioned] = DB::transaction(function () use ($announcement, $userId, $data, $mentionIds) {
            $comment = AnnouncementComment::query()->create([
                'announcement_id' => $announcement->id,
                'user_id' => $userId,
                'body' => $data['body'] ?? null,
                'media_path' => $data['media_path'] ?? null,
                'media_type' => $data['media_type'] ?? null,
            ]);

            return [$comment, $comment->addMentions($mentionIds, $userId)];
        });

        $comment->load(['user:id,name', 'mentionedUsers:id,name']);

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
                    'mentioned_by' => ['id' => $userId, 'name' => $comment->user?->name],
                ],
                userIds: $mentioned,
            ));
        }

        return $this->withMentions($comment);
    }

    /**
     * Only the comment's own author may delete it. There is no admin-override
     * here yet — the open question about whether an admin/role flag should
     * also be allowed to delete comments hasn't been answered.
     */
    public function delete(AnnouncementComment $comment, int $requestingUserId): void
    {
        if ($comment->user_id !== $requestingUserId) {
            throw new AuthorizationException('You can only delete your own comment.');
        }

        $mediaPath = $comment->media_path;

        $comment->delete();

        $this->mediaService->deleteByPath($mediaPath);
    }

    private function withMentions(AnnouncementComment $comment): AnnouncementComment
    {
        return $comment->exposeMentions();
    }
}
