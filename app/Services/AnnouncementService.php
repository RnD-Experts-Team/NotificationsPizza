<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\AnnouncementUserState;
use App\Models\User;
use App\Models\UserStoreRole;
use App\Services\Announcement\AnnouncementMediaService;
use App\Services\Announcement\AnnouncementPollService;
use App\Services\Announcement\AnnouncementQuestionService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Services\NotificationService;
use App\Services\RoleStoreRecipientResolver;
use App\Jobs\AnnounceScheduledAnnouncementJob;
use App\Jobs\SendBulkNotificationJob;

class AnnouncementService
{

    public function __construct(
        private readonly NotificationService $notificationService,
        private readonly AnnouncementMediaService $mediaService,
        private readonly AnnouncementPollService $pollService,
        private readonly AnnouncementQuestionService $questionService,
        private readonly RoleStoreRecipientResolver $roleResolver,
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
                'currentRecipients as recipients_count',
                'userStates as views_count' => fn ($q) => $q->whereNotNull('seen_at'),
            ])
            ->when($userId !== null, fn ($query) => $query->with(['likes' => function ($q) use ($userId) {
                $q->where('user_id', $userId);
            }]))
            ->with(AnnouncementPollService::eagerLoadsFor((int) $userId))
            ->with(AnnouncementQuestionService::eagerLoadsFor((int) $userId))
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
                'include_author' => $data['include_author'] ?? true,
            ]);

            // Always a row, so the post keeps today's defaults if they change later.
            $announcement->saveSettings((array) ($data['settings'] ?? []));

            $this->syncAttachments($announcement, (array) ($data['attachments'] ?? []));

            if (!empty($data['poll'])) {
                $this->pollService->save($announcement, $data['poll']);
            }

            if (!empty($data['question'])) {
                $this->questionService->save($announcement, $data['question']);
            }

            $audience = $data['audience'] ?? 'everyone';

            if ($audience === 'users') {
                $announcement->update(['targeted' => true]);
                $this->syncRecipients($announcement, (array) $data['recipient_user_ids'], alreadyBelled: false);
            } elseif ($audience === 'roles') {
                $announcement->setRoleAudience((array) $data['recipient_roles'], (array) ($data['recipient_store_ids'] ?? []));
                $this->syncRecipients($announcement, $this->roleAudienceUserIds($announcement), alreadyBelled: false);
            }

            return [$announcement, $announcement->addMentions((array) ($data['mention_user_ids'] ?? []), $userId)];
        });

        // Live now: the bell (and the @mentions) go out now. Scheduled: a
        // delayed job sends them at its start time. Inactive: when turned on.
        $this->announceIfLive($announcement) || $this->scheduleAnnouncement($announcement);

        return $this->withPoll($this->withRecipientsCount($announcement->refresh()->loadMissing('attachments')), $userId, fullResults: true);
    }

    public function update(Announcement $announcement, array $data, int $userId): Announcement
    {
        $contentBefore = $this->contentOf($announcement);
        $authorToggled = array_key_exists('include_author', $data) && (bool) $data['include_author'] !== $announcement->include_author;
        $previousMediaPath = $announcement->media_path;
        $previousPosterPath = $announcement->media_poster_path;
        $poster = $this->posterAfterUpdate($announcement, $data);

        $removedAttachmentPaths = [];

        $mentioned = DB::transaction(function () use ($announcement, $data, $userId, $poster, $authorToggled, &$removedAttachmentPaths) {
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
                'include_author' => $data['include_author'] ?? $announcement->include_author,
            ]);

            if (array_key_exists('settings', $data)) {
                $announcement->saveSettings((array) $data['settings']);
            }

            if (array_key_exists('poll', $data)) {
                $this->pollService->save($announcement, $data['poll']);
            }

            if (array_key_exists('question', $data)) {
                $this->questionService->save($announcement, $data['question']);
            }

            if (array_key_exists('attachments', $data)) {
                $removedAttachmentPaths = $this->syncAttachments($announcement, $data['attachments']);
            }

            if (array_intersect(['audience', 'recipient_user_ids', 'recipient_roles', 'recipient_store_ids'], array_keys($data)) !== []) {
                $this->updateAudience($announcement, $data, $authorToggled);
            } elseif ($announcement->audience === 'roles') {
                // Catch up with role changes made while it had ended.
                $this->syncRecipients($announcement, $this->roleAudienceUserIds($announcement), alreadyBelled: false);
            } elseif ($announcement->audience === 'users' && $authorToggled) {
                // The same people, with or without the author.
                $this->syncRecipients($announcement, $this->pickedUserIds($announcement), alreadyBelled: false);
            }

            // Sent = the full list for the edited text; left out = unchanged.
            return array_key_exists('mention_user_ids', $data)
                ? $announcement->syncMentions((array) $data['mention_user_ids'], $userId)
                : [];
        });

        // saveSettings() drops the loaded settings, and refresh() only reloads
        // what's still loaded: load them again for setting() and the response.
        $announcement->refresh()->loadMissing('settings');

        if ($previousMediaPath && $previousMediaPath !== $announcement->media_path) {
            $this->mediaService->deleteByPath($previousMediaPath);
        }

        if ($previousPosterPath && $previousPosterPath !== $announcement->media_poster_path) {
            $this->mediaService->deleteByPath($previousPosterPath);
        }

        foreach ($removedAttachmentPaths as $path) {
            $this->mediaService->deleteDocument($path);
        }

        if ($announcement->notified_at === null) {
            // Never announced yet: its first bell, if this edit made it live
            // (activated, or its start moved to now). Otherwise a job for its
            // (maybe new) start time; people newly @mentioned are told then.
            $this->announceIfLive($announcement) || $this->scheduleAnnouncement($announcement);
        } elseif ($announcement->isLive()) {
            // Already announced and visible: tell people about the change.
            // A targeted post's recipients added while it was off get their
            // first bell instead ("created"), not an "updated" one too.
            $firstBell = $this->notifyPendingRecipients($announcement);
            $others = $firstBell === []
                ? null
                : array_values(array_diff($announcement->currentRecipients()->pluck('user_id')->map(fn ($id) => (int) $id)->all(), $firstBell));

            // Only a change people would read again rings everyone: the
            // title, message, media or files. Colours, pin, dates, settings,
            // poll, question, button, audience… are saved silently.
            if ($this->contentOf($announcement) !== $contentBefore) {
                $this->notify($announcement, 'announcement.updated', $others);
            }

            $this->notifyMentioned($announcement, $mentioned, $userId);
        }

        return $this->withPoll($this->withRecipientsCount($announcement), $userId, fullResults: true);
    }

    /**
     * Applies an edit's `audience` / `recipient_user_ids` / `recipient_roles` /
     * `recipient_store_ids` (already validated, never for a Courses post).
     * "everyone" → visible to all again; "users" → only the list (+ the
     * author); "roles" → everyone with those roles (+ the author). People
     * switched from an "everyone" post that was already announced got its bell
     * then, so they aren't belled again.
     */
    private function updateAudience(Announcement $announcement, array $data, bool $authorToggled): void
    {
        $audience = $data['audience'] ?? $announcement->audience;

        if ($audience === 'everyone') {
            if ($announcement->targeted) {
                $announcement->clearRoleAudience();
                $announcement->update(['targeted' => false]);
                $announcement->currentRecipients()->update(['removed_at' => now()]);
            }

            return;
        }

        $alreadyBelled = !$announcement->targeted && $announcement->notified_at !== null;

        if ($audience === 'users') {
            $announcement->clearRoleAudience();
            $announcement->update(['targeted' => true]);

            if (array_key_exists('recipient_user_ids', $data)) {
                $this->syncRecipients($announcement, (array) $data['recipient_user_ids'], alreadyBelled: $alreadyBelled);
            } elseif ($authorToggled) {
                $this->syncRecipients($announcement, $this->pickedUserIds($announcement), alreadyBelled: $alreadyBelled);
            }

            return;
        }

        // Left out = unchanged (none yet: no stores = all stores).
        $announcement->setRoleAudience(
            array_key_exists('recipient_roles', $data) ? (array) $data['recipient_roles'] : (array) $announcement->audience_roles,
            array_key_exists('recipient_store_ids', $data) ? (array) ($data['recipient_store_ids'] ?? []) : (array) $announcement->audience_store_ids,
        );
        $this->syncRecipients($announcement, $this->roleAudienceUserIds($announcement), alreadyBelled: $alreadyBelled);
    }

    /**
     * A "users" post's picked people: its current recipients but its author
     * (added or left out by `include_author`, never picked).
     *
     * @return int[]
     */
    private function pickedUserIds(Announcement $announcement): array
    {
        return $announcement->currentRecipients()
            ->when($announcement->created_by !== null, fn ($q) => $q->where('user_id', '!=', $announcement->created_by))
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Everyone who has one of a "roles" post's roles right now (in its stores;
     * someone with the role for all stores counts in any store).
     *
     * @return int[]
     */
    private function roleAudienceUserIds(Announcement $announcement): array
    {
        return $this->roleResolver
            ->usersQuery((array) $announcement->audience_roles, (array) ($announcement->audience_store_ids ?? []))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * After a role change in pizzasys: adds `$userId` to, or removes them
     * from, every "roles" post that hasn't ended, as their roles now say. A
     * person added to a post that was already announced gets its bell now if
     * it is live (otherwise when it goes live / at its start time). The
     * author follows `include_author`, not their roles.
     */
    public function syncRoleAudiencesForUser(int $userId): void
    {
        $roles = UserStoreRole::query()->where('user_id', $userId)->where('active', true)->distinct()->pluck('role_name')->all();

        Announcement::query()
            ->roleAudience()
            ->whereNull('source')
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            // Only posts they may join (one of their roles) or may leave (they're in it).
            ->where(fn ($q) => $q
                ->whereHas('roleTargets', fn ($r) => $r->whereIn('role_name', $roles))
                ->orWhereHas('currentRecipients', fn ($r) => $r->where('user_id', $userId)))
            ->each(function (Announcement $announcement) use ($userId) {
                if ($userId === $announcement->created_by) {
                    return;
                }

                $matches = $this->roleResolver
                    ->usersQuery((array) $announcement->audience_roles, (array) ($announcement->audience_store_ids ?? []))
                    ->whereKey($userId)
                    ->exists();

                $row = $announcement->recipients()->where('user_id', $userId)->first();
                $isRecipient = $row !== null && $row->removed_at === null;
                $version = (int) now()->getTimestampMs();

                if ($matches && !$isRecipient) {
                    $row
                        ? $row->update(['version' => $version, 'removed_at' => null])
                        : $announcement->recipients()->create(['user_id' => $userId, 'version' => $version, 'notified_at' => null]);

                    if ($announcement->notified_at !== null) {
                        $this->notifyPendingRecipients($announcement);
                    }
                } elseif (!$matches && $isRecipient) {
                    $row->update(['removed_at' => now(), 'version' => $version]);
                }
            });
    }

    /**
     * Makes the post's current recipients exactly `$userIds`, plus its author
     * if `include_author` (else without them, even if picked or in a role).
     * New people are owed the "new announcement" bell (recipient notified_at
     * null, sent by notifyPendingRecipients while the post is live), unless
     * `$alreadyBelled`. The author never gets a bell for their own post.
     * Someone re-added keeps whether they were belled before. Dropped people
     * are marked removed (they lose access).
     *
     * @param array<int, int|string> $userIds
     */
    private function syncRecipients(Announcement $announcement, array $userIds, bool $alreadyBelled): void
    {
        $author = $announcement->created_by !== null ? (int) $announcement->created_by : null;
        $ids = array_values(array_unique(array_merge(
            array_map('intval', $userIds),
            $author !== null && $announcement->include_author ? [$author] : [],
        )));

        if ($author !== null && !$announcement->include_author) {
            $ids = array_values(array_diff($ids, [$author]));
        }

        $version = (int) now()->getTimestampMs();
        $rows = $announcement->recipients()->get()->keyBy('user_id');

        foreach ($ids as $id) {
            $row = $rows->get($id);
            $belled = ($id === $author || $alreadyBelled) ? now() : null;

            if (!$row) {
                $announcement->recipients()->create(['user_id' => $id, 'version' => $version, 'notified_at' => $belled]);
            } elseif ($row->removed_at !== null) {
                $row->update(['version' => $version, 'removed_at' => null, 'notified_at' => $row->notified_at ?? $belled]);
            }
        }

        $announcement->currentRecipients()
            ->whereNotIn('user_id', $ids)
            ->update(['removed_at' => now(), 'version' => $version]);
    }

    /**
     * What an "updated" bell is about: the title, message, media and the set
     * of files (reordering them or changing "download required" doesn't count).
     */
    private function contentOf(Announcement $announcement): array
    {
        $files = $announcement->attachments()->pluck('path')->sort()->values()->all();

        return [$announcement->title, $announcement->body, $announcement->media_path, $files];
    }

    /** `recipients_count` on the post: how many people a "users" post is for (0 for "everyone"). */
    private function withRecipientsCount(Announcement $announcement): Announcement
    {
        return $announcement->loadCount(['currentRecipients as recipients_count']);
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
     * not exist yet is a refresh of something never announced: nothing is created -
     * unless it is for everyone.
     *
     * `audience` "everyone" (a public course): visible to all, versioned like the
     * other fields. Turning so rings everyone once (with `notify`, while live);
     * people added while it is for everyone are belled themselves. Recipients
     * are kept, so "users" again shows it to just them, without a new bell.
     * Runs inside the event consumer's transaction.
     *
     * @param array{source:string,source_ref:string,version:int,notify?:bool,audience?:string,type?:?string,title:string,body?:?string,action_label?:?string,action_url?:?string,is_active?:bool,users:array<int,int>} $data
     */
    public function upsertTargeted(array $data): void
    {
        $version = $data['version'];

        $announcement = Announcement::query()->firstOrNew(
            ['source' => $data['source'], 'source_ref' => $data['source_ref']],
            ['targeted' => true],
        );

        $everyone = ($data['audience'] ?? 'users') === 'everyone';

        if (!$announcement->exists && $data['users'] === [] && !$everyone) {
            return;
        }

        $becameEveryone = false;

        if ($announcement->source_version === null || $version >= $announcement->source_version) {
            $becameEveryone = $everyone && (!$announcement->exists || $announcement->targeted);

            $announcement->fill([
                'targeted' => !$everyone,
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

        // Marked announced either way, so a later admin edit never sends it as
        // a first bell to everyone: recipients are belled one by one instead.
        $this->markAnnounced($announcement);

        if (!$announcement->targeted) {
            $this->ringEveryone($announcement, $becameEveryone, $data['notify'] ?? true);

            return;
        }

        if ($added !== [] && !($data['notify'] ?? true)) {
            // The source asked for no bell: nothing is owed to them.
            $announcement->recipients()->whereIn('user_id', $added)->update(['notified_at' => now()]);
        } elseif ($missing = array_diff($added, User::query()->whereIn('id', $added)->pluck('id')->all())) {
            Log::warning('Announcement recipients not synced yet, no bell sent', ['announcement_id' => $announcement->id, 'user_ids' => array_values($missing)]);
        }

        $this->notifyPendingRecipients($announcement->refresh());
    }

    /**
     * The bells of a source post that is for everyone (a public course): when
     * it just turned so, one "new announcement" bell to all; otherwise only the
     * recipients still owed one (people assigned while it is public). Either
     * way its recipients are marked belled, so going back to "users" rings
     * nobody again. Nothing rings while the post is not live or without `notify`.
     */
    private function ringEveryone(Announcement $announcement, bool $becameEveryone, bool $notify): void
    {
        $owed = $announcement->currentRecipients()
            ->whereNull('notified_at')
            ->whereIn('user_id', User::query()->select('id'))
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (!$notify || !$announcement->isLive()) {
            if (!$notify && $owed !== []) {
                $announcement->recipients()->whereIn('user_id', $owed)->update(['notified_at' => now()]);
            }

            return;
        }

        if ($owed !== []) {
            $announcement->recipients()->whereIn('user_id', $owed)->update(['notified_at' => now()]);
        }

        if ($becameEveryone) {
            $this->notify($announcement->refresh(), 'announcement.created');
        } elseif ($owed !== []) {
            $this->notify($announcement, 'announcement.created', $owed);
        }
    }

    /**
     * Bells the recipients of a targeted post who are still owed its "new
     * announcement" bell (recipient notified_at null), only while the post is
     * live: someone added while it is turned off is belled when it is turned
     * back on, not before. Users not synced locally yet wait too. Returns the
     * ids belled.
     *
     * @return array<int, int>
     */
    private function notifyPendingRecipients(Announcement $announcement): array
    {
        if (!$announcement->targeted || !$announcement->isLive()) {
            return [];
        }

        $userIds = DB::transaction(function () use ($announcement) {
            $ids = $announcement->currentRecipients()
                ->whereNull('notified_at')
                ->whereIn('user_id', User::query()->select('id'))
                ->lockForUpdate()
                ->pluck('user_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            if ($ids !== []) {
                $announcement->recipients()->whereIn('user_id', $ids)->update(['notified_at' => now()]);
            }

            return $ids;
        });

        if ($userIds !== []) {
            $this->notify($announcement, 'announcement.created', $userIds);
        }

        return $userIds;
    }

    /**
     * The post's first "new announcement" bell, and the bells of everyone
     * @mentioned in it: sent once, when the post is live (active, started, not
     * ended). Saving a post and AnnounceScheduledAnnouncementJob both call
     * this; the conditional update lets only one of them send. Returns whether this call
     * sent it. A post that ends before it was ever live is never announced.
     */
    public function announceIfLive(Announcement $announcement): bool
    {
        if ($announcement->notified_at !== null || !$announcement->isLive()) {
            return false;
        }

        if (!$this->markAnnounced($announcement)) {
            return false;
        }

        // A "users" post: only its picked people, each once (the author never).
        $announcement->targeted
            ? $this->notifyPendingRecipients($announcement)
            : $this->notify($announcement, 'announcement.created');

        $announcement->mentions()->get(['user_id', 'mentioned_by'])
            ->groupBy('mentioned_by')
            ->each(fn ($rows, $mentionedBy) => $this->notifyMentioned(
                $announcement,
                $rows->pluck('user_id')->map(fn ($id) => (int) $id)->all(),
                (int) $mentionedBy,
            ));

        return true;
    }

    /**
     * Queues the bell of a post that starts later: a job delayed until its
     * start time (the queue worker runs it then). Only for an active,
     * not-yet-announced post whose start is in the future and before its end.
     * Called on every save, so a moved start time gets its own job; the old
     * job finds the post not live and does nothing. Returns whether it queued.
     */
    private function scheduleAnnouncement(Announcement $announcement): bool
    {
        $startsAt = $announcement->starts_at;

        if (
            $announcement->notified_at !== null
            || !$announcement->is_active
            || $announcement->source !== null // Courses posts are belled per recipient by their events
            || $startsAt === null
            || $startsAt->lte(now())
            || ($announcement->ends_at !== null && $announcement->ends_at->lt($startsAt))
        ) {
            return false;
        }

        dispatch(new AnnounceScheduledAnnouncementJob($announcement->id))->delay($startsAt)->afterCommit();

        return true;
    }

    /**
     * Claims the post's first bell: sets notified_at if nobody has yet.
     * Returns false when it was already set (sent, or being sent elsewhere).
     * A plain query, so updated_at does not move.
     */
    private function markAnnounced(Announcement $announcement): bool
    {
        $now = now();

        $claimed = Announcement::query()
            ->whereKey($announcement->getKey())
            ->whereNull('notified_at')
            ->toBase()
            ->update(['notified_at' => $now]) === 1;

        if ($claimed) {
            $announcement->forceFill(['notified_at' => $now])->syncOriginalAttribute('notified_at');
        }

        return $claimed;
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

            $becomesCurrent = !$removed && (!$row || $row->removed_at !== null);

            if ($becomesCurrent) {
                $added[] = $userId;
            }

            $attributes = ['version' => $version, 'removed_at' => $removed ? ($row?->removed_at ?? now()) : null];

            if ($becomesCurrent) {
                $attributes['notified_at'] = null; // owed a bell (see notifyPendingRecipients)
            }

            $row ? $row->update($attributes) : $announcement->recipients()->create($attributes + ['user_id' => $userId]);
        }

        return $added;
    }

    public function showForUser(Announcement $announcement, int $userId): Announcement
    {
        $announcement->load(AnnouncementPollService::eagerLoadsFor($userId) + AnnouncementQuestionService::eagerLoadsFor($userId));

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
            ->where(fn ($q) => $this->inPopup($q, $userId))
            // Snoozed: out of the popup until the snooze ends.
            ->whereDoesntHave('userStates', fn ($s) => $s->where('user_id', $userId)
                ->where('snoozed_at', '>', now()->subMinutes(self::snoozeMinutes())))
            ->orderByDesc('is_pinned')
            ->orderBy('created_at', 'asc')
            ->get()
            ->each(fn (Announcement $announcement) => $this->decorateForUser($announcement, $userId));
    }

    /** Would be in this user's popup (snooze aside): not seen yet, or seen but its required question not answered yet. */
    private function inPopup($query, int $userId)
    {
        return $query->whereDoesntHave('userStates', function ($s) use ($userId) {
            $s->where('user_id', $userId)
                ->whereNotNull('seen_at');
        })->orWhereHas('question', function ($question) use ($userId) {
            $question->where('required', true)
                ->whereDoesntHave('answers', fn ($a) => $a->where('user_id', $userId));
        });
    }

    public static function snoozeMinutes(): int
    {
        return max(1, (int) config('services.announcements.snooze_minutes', 60));
    }

    /**
     * "Remind me later" for one post or many (the whole popup): each leaves this
     * user's popup for the snooze time, then comes back without the button.
     * Once per person and post. A post that can't be snoozed is skipped with
     * its reason, so "snooze all" snoozes what it can:
     *  - snooze_off: the post doesn't allow it (settings.allow_snooze);
     *  - already_snoozed: they snoozed it once already;
     *  - not_in_popup: it isn't live, or it's done (seen, required question answered),
     *    or it isn't in their feed (an author who left themselves out).
     * 404 when a post doesn't exist for them at all.
     *
     * @return array{snoozed: list<array{announcement_id: int, snoozed_until: string}>, skipped: list<array{announcement_id: int, reason: string}>}
     */
    public function snoozeMany(int $userId, array $announcementIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $announcementIds)));

        abort_unless(Announcement::query()->openableBy($userId)->whereIn('id', $ids)->count() === count($ids), 404);

        return DB::transaction(function () use ($userId, $ids) {
            $posts = Announcement::query()->with('settings')->whereIn('id', $ids)->get()->keyBy('id');
            $states = AnnouncementUserState::query()
                ->where('user_id', $userId)
                ->whereIn('announcement_id', $ids)
                ->lockForUpdate()
                ->get()
                ->keyBy('announcement_id');
            // In their popup right now (snooze aside): live, in their feed, not done.
            $inPopup = Announcement::query()->whereIn('id', $ids)
                ->live()
                ->visibleTo($userId)
                ->where(fn ($q) => $this->inPopup($q, $userId))
                ->pluck('id')
                ->flip();

            $until = now()->addMinutes(self::snoozeMinutes());
            $result = ['snoozed' => [], 'skipped' => []];

            foreach ($ids as $id) {
                $state = $states->get($id);
                $reason = match (true) {
                    !$posts[$id]->setting('allow_snooze') => 'snooze_off',
                    $state?->snoozed_at !== null => 'already_snoozed',
                    !$inPopup->has($id) => 'not_in_popup',
                    default => null,
                };

                if ($reason !== null) {
                    $result['skipped'][] = ['announcement_id' => $id, 'reason' => $reason];

                    continue;
                }

                $state ??= new AnnouncementUserState(['announcement_id' => $id, 'user_id' => $userId]);
                $state->snoozed_at = now();
                $state->save();

                $result['snoozed'][] = ['announcement_id' => $id, 'snoozed_until' => $until->toJSON()];
            }

            return $result;
        });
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
        abort_unless(Announcement::query()->openableBy($userId)->whereIn('id', $ids)->count() === count($ids), 404);

        // Only live posts are marked: "seen" on a scheduled post would keep it
        // out of this user's popup once it starts. Others are skipped quietly,
        // so one post ending mid-request doesn't fail the whole batch.
        $live = Announcement::query()->live()->whereIn('id', $ids)->pluck('id');

        foreach ($live as $id) {
            $this->markSeen($userId, (int) $id);
        }
    }

    /** Active posts inside their date window, with what a user list needs. */
    private function liveForUserQuery(int $userId)
    {
        return Announcement::query()
            ->with([
                // This user's row (seen, snoozed), if any.
                'userStates' => fn ($q) => $q->where('user_id', $userId),
            ])
            ->withCount('likes')
            ->with(['likes' => function ($q) use ($userId) {
                $q->where('user_id', $userId);
            }])
            ->with(AnnouncementPollService::eagerLoadsFor($userId))
            ->with(AnnouncementQuestionService::eagerLoadsFor($userId))
            ->with('mentionedUsers:id,name')
            ->visibleTo($userId)
            ->live();
    }

    private function decorateForUser(Announcement $announcement, int $userId): void
    {
        $state = $announcement->userStates->first();
        $announcement->setAttribute('seen', $state?->seen_at !== null);
        // "Remind me later" is offered once per person, when the post allows it.
        $announcement->setAttribute('can_snooze', (bool) $announcement->setting('allow_snooze') && $state?->snoozed_at === null);
        $announcement->setAttribute('snoozed_until', $state?->snoozed_at?->copy()->addMinutes(self::snoozeMinutes()));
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

        $question = $announcement->relationLoaded('question') ? $announcement->question : $announcement->question()->first();

        $announcement->unsetRelation('question');
        $announcement->setAttribute('question', $question ? $this->questionService->present($question, $userId, $fullResults) : null);

        return $announcement;
    }

    /** Only people newly mentioned in the text; never an empty list (that would mean "everyone"). */
    private function notifyMentioned(Announcement $announcement, array $userIds, int $authorId): void
    {
        // A "users" post: only mentioned people who can open it.
        if ($announcement->targeted && $userIds !== []) {
            $userIds = $announcement->currentRecipients()->whereIn('user_id', $userIds)->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        }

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
            // An "everyone" post whose author left themselves out.
            exceptUserIds: !$announcement->targeted && !$announcement->include_author && $announcement->created_by !== null
                ? [(int) $announcement->created_by]
                : [],
        ))->afterCommit();
    }
}
