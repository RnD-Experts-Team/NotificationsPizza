<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\AnnouncementUserState;
use App\Models\User;
use App\Services\Announcement\AnnouncementMediaService;
use App\Services\Announcement\AnnouncementPollService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Services\NotificationService;
use App\Jobs\SendBulkNotificationJob;

class AnnouncementService
{

    public function __construct(
        private readonly NotificationService $notificationService,
        private readonly AnnouncementMediaService $mediaService,
        private readonly AnnouncementPollService $pollService,
    ) {
    }

    /**
     * The admin list: every count (likes, comments, views, poll voters), the
     * settings, mentions and full poll results — whatever the post's own
     * settings hide from users. Names live in the report endpoint.
     */
    public function paginateForAdmin(int $perPage = 15, ?int $userId = null): LengthAwarePaginator
    {
        return Announcement::query()
            ->withCount([
                'likes',
                'comments',
                'userStates as views_count' => fn ($q) => $q->whereNotNull('seen_at'),
            ])
            ->when($userId !== null, fn ($query) => $query->with(['likes' => function ($q) use ($userId) {
                $q->where('user_id', $userId);
            }]))
            ->with(AnnouncementPollService::eagerLoadsFor((int) $userId))
            ->with('mentionedUsers:id,name')
            ->orderByDesc('is_pinned')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(function (Announcement $announcement) use ($userId) {
                if ($userId !== null) {
                    $announcement->setAttribute('liked_by_me', $announcement->likes->isNotEmpty());
                    $announcement->makeHidden('likes');
                }

                return $this->withPoll($announcement, (int) $userId, fullResults: true);
            });
    }

    public function create(array $data, int $userId): Announcement
    {
        [$announcement, $mentioned] = DB::transaction(function () use ($data, $userId) {
            $announcement = Announcement::query()->create([
                'created_by' => $userId,
                'type' => $data['type'] ?? 'general',
                'title' => $data['title'],
                'body' => $data['body'],
                'version' => $data['version'] ?? null,
                'action_label' => $data['action_label'] ?? null,
                'action_url' => $data['action_url'] ?? null,
                'is_active' => $data['is_active'] ?? true,
                'is_pinned' => $data['is_pinned'] ?? false,
                'starts_at' => $data['starts_at'] ?? null,
                'ends_at' => $data['ends_at'] ?? null,
                'media_path' => $data['media_path'] ?? null,
                'media_type' => $data['media_type'] ?? null,
                // A cover photo belongs to a video only.
                'media_poster_path' => ($data['media_type'] ?? null) === 'video' ? ($data['media_poster_path'] ?? null) : null,
                'media_width' => $data['media_width'] ?? null,
                'media_height' => $data['media_height'] ?? null,
                'media_duration_seconds' => $data['media_duration_seconds'] ?? null,
                'color_start' => $data['color_start'] ?? null,
                'color_end' => $data['color_end'] ?? null,
            ]);

            // Always a row, so the post keeps today's defaults if they change later.
            $announcement->saveSettings((array) ($data['settings'] ?? []));

            $this->syncAttachments($announcement, (array) ($data['attachments'] ?? []));

            if (!empty($data['poll'])) {
                $this->pollService->save($announcement, $data['poll']);
            }

            return [$announcement, $announcement->addMentions((array) ($data['mention_user_ids'] ?? []), $userId)];
        });

        $this->notify($announcement, 'announcement.created');
        $this->notifyMentioned($announcement, $mentioned, $userId);

        return $this->withPoll($announcement->refresh()->loadMissing('attachments'), $userId, fullResults: true);
    }

    public function update(Announcement $announcement, array $data, int $userId): Announcement
    {
        $previousMediaPath = $announcement->media_path;
        $previousPosterPath = $announcement->media_poster_path;
        $poster = $this->posterAfterUpdate($announcement, $data);

        $removedAttachmentPaths = [];

        $mentioned = DB::transaction(function () use ($announcement, $data, $userId, $poster, &$removedAttachmentPaths) {
            $announcement->update([
                'media_poster_path' => $poster,
                'type' => $data['type'] ?? $announcement->type,
                'title' => $data['title'] ?? $announcement->title,
                'body' => $data['body'] ?? $announcement->body,
                'version' => array_key_exists('version', $data) ? $data['version'] : $announcement->version,
                'action_label' => array_key_exists('action_label', $data) ? $data['action_label'] : $announcement->action_label,
                'action_url' => array_key_exists('action_url', $data) ? $data['action_url'] : $announcement->action_url,
                'is_active' => $data['is_active'] ?? $announcement->is_active,
                'is_pinned' => $data['is_pinned'] ?? $announcement->is_pinned,
                'starts_at' => array_key_exists('starts_at', $data) ? $data['starts_at'] : $announcement->starts_at,
                'ends_at' => array_key_exists('ends_at', $data) ? $data['ends_at'] : $announcement->ends_at,
                'media_path' => array_key_exists('media_path', $data) ? $data['media_path'] : $announcement->media_path,
                'media_type' => array_key_exists('media_type', $data) ? $data['media_type'] : $announcement->media_type,
                'media_width' => array_key_exists('media_width', $data) ? $data['media_width'] : $announcement->media_width,
                'media_height' => array_key_exists('media_height', $data) ? $data['media_height'] : $announcement->media_height,
                'media_duration_seconds' => array_key_exists('media_duration_seconds', $data) ? $data['media_duration_seconds'] : $announcement->media_duration_seconds,
                'color_start' => array_key_exists('color_start', $data) ? $data['color_start'] : $announcement->color_start,
                'color_end' => array_key_exists('color_end', $data) ? $data['color_end'] : $announcement->color_end,
            ]);

            if (array_key_exists('settings', $data)) {
                $announcement->saveSettings((array) $data['settings']);
            }

            if (array_key_exists('poll', $data)) {
                $this->pollService->save($announcement, $data['poll']);
            }

            if (array_key_exists('attachments', $data)) {
                $removedAttachmentPaths = $this->syncAttachments($announcement, $data['attachments']);
            }

            // Sent = the full list for the edited text; left out = unchanged.
            return array_key_exists('mention_user_ids', $data)
                ? $announcement->syncMentions((array) $data['mention_user_ids'], $userId)
                : [];
        });

        $announcement->refresh();

        if ($previousMediaPath && $previousMediaPath !== $announcement->media_path) {
            $this->mediaService->deleteByPath($previousMediaPath);
        }

        if ($previousPosterPath && $previousPosterPath !== $announcement->media_poster_path) {
            $this->mediaService->deleteByPath($previousPosterPath);
        }

        foreach ($removedAttachmentPaths as $path) {
            $this->mediaService->deleteDocument($path);
        }

        $this->notify($announcement, 'announcement.updated');
        $this->notifyMentioned($announcement, $mentioned, $userId);

        return $this->withPoll($announcement, $userId, fullResults: true);
    }


    public function delete(Announcement $announcement): void
    {
        $mediaPath = $announcement->media_path;
        $posterPath = $announcement->media_poster_path;
        $documentPaths = $announcement->attachments->pluck('path');

        $announcement->delete();

        $this->mediaService->deleteByPath($mediaPath);
        $this->mediaService->deleteByPath($posterPath);

        foreach ($documentPaths as $path) {
            $this->mediaService->deleteDocument($path);
        }
    }

    /**
     * Makes the post's attachments exactly `$items`, in that order: an item
     * with an `id` keeps that attachment, one with a `path` adds a new one.
     * mime_type and size_bytes come from the stored file, never the client.
     * Returns the files of the attachments dropped from the list, for the
     * caller to delete once the transaction has committed.
     *
     * @return array<int, string>
     */
    private function syncAttachments(Announcement $announcement, array $items): array
    {
        $existing = $announcement->attachments()->get()->keyBy('id');
        $kept = [];

        foreach (array_values($items) as $position => $item) {
            $values = [
                'download_required' => (bool) ($item['download_required'] ?? false),
                'position' => $position,
            ];

            if (isset($item['id'])) {
                $attachment = $existing[(int) $item['id']];
                $attachment->update($values);
            } else {
                $attachment = $announcement->attachments()->create($values + [
                    'path' => $item['path'],
                    'name' => $item['name'],
                ] + $this->mediaService->documentInfo($item['path']));
            }

            $kept[] = $attachment->id;
        }

        $removed = $existing->except($kept);
        $announcement->attachments()->whereIn('id', $removed->modelKeys())->delete();

        return $removed->pluck('path')->all();
    }

    /**
     * The cover photo after an update: sent = that one (null removes it);
     * left out = kept, unless the media itself changed — a new video without
     * a poster must not show the old video's picture, and a non-video has none.
     */
    private function posterAfterUpdate(Announcement $announcement, array $data): ?string
    {
        $type = array_key_exists('media_type', $data) ? $data['media_type'] : $announcement->media_type;
        $path = array_key_exists('media_path', $data) ? $data['media_path'] : $announcement->media_path;

        if ($type !== 'video' || !$path) {
            return null;
        }

        if (array_key_exists('media_poster_path', $data)) {
            return $data['media_poster_path'];
        }

        return $path === $announcement->media_path ? $announcement->media_poster_path : null;
    }

    /**
     * Creates or updates the one announcement for (source, source_ref) and adds
     * `users` to its recipients. Events can arrive out of order, so everything is
     * versioned (`version`, ms since epoch): an older upsert never overwrites the
     * announcement's fields, and never re-adds someone a newer event removed.
     * Recipient ids are stored even before the user is synced locally (they see it
     * once they are); only users that exist locally, and are newly (re)added, get the
     * bell, and only when `notify`. An upsert with no users for an announcement that does
     * not exist yet is a refresh of something never announced: nothing is created.
     * Runs inside the event consumer's transaction.
     *
     * @param array{source:string,source_ref:string,version:int,notify?:bool,type?:?string,title:string,body?:?string,action_label?:?string,action_url?:?string,is_active?:bool,users:array<int,int>} $data
     */
    public function upsertTargeted(array $data): void
    {
        $version = $data['version'];

        $announcement = Announcement::query()->firstOrNew(
            ['source' => $data['source'], 'source_ref' => $data['source_ref']],
            ['targeted' => true],
        );

        if (!$announcement->exists && $data['users'] === []) {
            return;
        }

        if ($announcement->source_version === null || $version >= $announcement->source_version) {
            $announcement->fill([
                'type' => $data['type'] ?? 'general',
                'title' => $data['title'],
                'body' => $data['body'] ?? '',
                'action_label' => $data['action_label'] ?? null,
                'action_url' => $data['action_url'] ?? null,
                'is_active' => $data['is_active'] ?? true,
                'source_version' => $version,
            ])->save();
        }

        $added = $this->applyRecipientVersion($announcement, $data['users'], $version, removed: false);

        if ($added === [] || !($data['notify'] ?? true)) {
            return;
        }

        $local = User::query()->whereIn('id', $added)->pluck('id')->all();

        if ($missing = array_diff($added, $local)) {
            Log::warning('Announcement recipients not synced yet, no bell sent', ['announcement_id' => $announcement->id, 'user_ids' => array_values($missing)]);
        }

        if ($local !== []) {
            $this->notify($announcement->refresh(), 'announcement.created', array_values($local));
        }
    }

    /**
     * Marks `userIds` removed (a tombstone, so an older upsert arriving later cannot
     * re-add them). An unknown announcement is a no-op: its tombstones would be lost,
     * an accepted edge case since an assignment is always published before its removal.
     */
    public function removeTargetedRecipients(string $source, string $sourceRef, array $userIds, int $version): void
    {
        $announcement = Announcement::query()->where(['source' => $source, 'source_ref' => $sourceRef])->first();

        if ($announcement) {
            $this->applyRecipientVersion($announcement, $userIds, $version, removed: true);
        }
    }

    /**
     * Sets each user's recipient row to (removed, version) unless a newer event already
     * decided; returns the ids that went from not-a-current-recipient to current.
     *
     * @param array<int, int> $userIds
     * @return array<int, int>
     */
    private function applyRecipientVersion(Announcement $announcement, array $userIds, int $version, bool $removed): array
    {
        $rows = $announcement->recipients()->whereIn('user_id', $userIds)->get()->keyBy('user_id');
        $added = [];

        foreach ($userIds as $userId) {
            $row = $rows->get($userId);

            if ($row && $row->version > $version) {
                continue;
            }

            if (!$removed && (!$row || $row->removed_at !== null)) {
                $added[] = $userId;
            }

            $attributes = ['version' => $version, 'removed_at' => $removed ? ($row?->removed_at ?? now()) : null];

            $row ? $row->update($attributes) : $announcement->recipients()->create($attributes + ['user_id' => $userId]);
        }

        return $added;
    }

    public function showForUser(Announcement $announcement, int $userId): Announcement
    {
        $announcement->load(AnnouncementPollService::eagerLoadsFor($userId));

        return $this->withPoll($announcement, $userId);
    }

    public function getVisibleForUser(int $userId): Collection
    {
        return $this->liveForUserQuery($userId)
            ->orderByDesc('is_pinned')
            ->orderByDesc('created_at')
            ->get()
            ->each(fn (Announcement $announcement) => $this->decorateForUser($announcement, $userId));
    }

    public function getUnseenForUser(int $userId): Collection
    {
        return $this->liveForUserQuery($userId)
            ->whereDoesntHave('userStates', function ($q) use ($userId) {
                $q->where('user_id', $userId)
                    ->whereNotNull('seen_at');
            })
            ->orderByDesc('is_pinned')
            ->orderBy('created_at', 'asc')
            ->get()
            ->each(fn (Announcement $announcement) => $this->decorateForUser($announcement, $userId));
    }

    public function markSeen(int $userId, int $announcementId): void
    {
        AnnouncementUserState::query()->updateOrCreate(
            [
                'announcement_id' => $announcementId,
                'user_id' => $userId,
            ],
            [
                'seen_at' => now(),
            ]
        );
    }

    public function markManySeen(int $userId, array $announcementIds): void
    {
        $ids = array_unique(array_map('intval', $announcementIds));

        // A post this user may not see does not exist for them.
        abort_unless(Announcement::query()->visibleTo($userId)->whereIn('id', $ids)->count() === count($ids), 404);

        foreach ($announcementIds as $announcementId) {
            $id = is_numeric($announcementId) ? (int) $announcementId : 0;

            if ($id > 0) {
                $this->markSeen($userId, $id);
            }
        }
    }

    /** Active posts inside their date window, with what a user list needs. */
    private function liveForUserQuery(int $userId)
    {
        $now = now();

        return Announcement::query()
            ->with([
                'userStates' => function ($q) use ($userId) {
                    $q->where('user_id', $userId)
                        ->whereNotNull('seen_at');
                }
            ])
            ->withCount('likes')
            ->with(['likes' => function ($q) use ($userId) {
                $q->where('user_id', $userId);
            }])
            ->with(AnnouncementPollService::eagerLoadsFor($userId))
            ->with('mentionedUsers:id,name')
            ->visibleTo($userId)
            ->where('is_active', true)
            ->where(function ($q) use ($now) {
                $q->whereNull('starts_at')
                    ->orWhere('starts_at', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('ends_at')
                    ->orWhere('ends_at', '>=', $now);
            });
    }

    private function decorateForUser(Announcement $announcement, int $userId): void
    {
        $announcement->setAttribute('seen', $announcement->userStates->isNotEmpty());
        $announcement->setAttribute('liked_by_me', $announcement->likes->isNotEmpty());
        $announcement->makeHidden(['userStates', 'likes']);

        if (!$announcement->setting('show_likes_count')) {
            $announcement->makeHidden('likes_count');
        }

        $this->withPoll($announcement, $userId);
    }

    /**
     * Replaces raw relations with what the API returns: the per-user poll
     * view (or null), and `mentions: [{id, name}]`.
     */
    private function withPoll(Announcement $announcement, int $userId, bool $fullResults = false): Announcement
    {
        $announcement->exposeMentions();

        // `author: {id, name}` only — a refresh() reloads the relation with every column.
        $announcement->setRelation('author', $announcement->author?->setVisible(['id', 'name']));

        $poll = $announcement->relationLoaded('poll') ? $announcement->poll : $announcement->poll()->first();

        $announcement->unsetRelation('poll');
        $announcement->setAttribute('poll', $poll ? $this->pollService->present($poll, $userId, $fullResults) : null);

        return $announcement;
    }

    /** Only people newly mentioned in the text; never an empty list (that would mean "everyone"). */
    private function notifyMentioned(Announcement $announcement, array $userIds, int $authorId): void
    {
        if ($userIds === []) {
            return;
        }

        $author = User::query()->find($authorId, ['id', 'name']);

        dispatch(new SendBulkNotificationJob(
            channels: (array) config('services.announcements.mentions.notify_channels', ['web']),
            payload: [
                'type' => 'announcement.mention',
                'title' => ($author?->name ?? 'Someone').' mentioned you in an announcement',
                'body' => Str::limit((string) $announcement->title, 120),
                'action_url' => "/announcements/{$announcement->id}",
                'announcement_id' => $announcement->id,
                'mentioned_by' => ['id' => $authorId, 'name' => $author?->name],
            ],
            userIds: $userIds,
        ));
    }

    /** `$userIds` null = everyone, or the recipients of a targeted post; never everyone for a targeted one. */
    private function notify(Announcement $announcement, string $type, ?array $userIds = null): void
    {
        if (!$announcement->setting('notify_enabled')) {
            return;
        }

        if ($announcement->targeted) {
            $userIds ??= $announcement->currentRecipients()->pluck('user_id')->all();

            if ($userIds === []) {
                return;
            }
        }

        dispatch(new SendBulkNotificationJob(
            channels: (array) config('services.announcements.default_notify_channels', ['web']),
            payload: [
                'type' => $type,
                'title' => $announcement->title,
                'body' => $announcement->body,
                'action_url' => "/announcements/{$announcement->id}",
                'announcement_id' => $announcement->id,
                'media_url' => $announcement->media_url,
                'media_type' => $announcement->media_type,
                'media_poster_url' => $announcement->media_poster_url,
                'color_start' => $announcement->color_start,
                'color_end' => $announcement->color_end,
            ],
            userIds: $userIds,
        ))->afterCommit();
    }
}
