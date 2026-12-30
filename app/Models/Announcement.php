<?php

namespace App\Models;

use App\Services\Announcement\AnnouncementMediaService;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Date;

class Announcement extends Model
{
    /** An action_url is an in-app path (not `//host` or `/\host`) or an https link. */
    public const ACTION_URL_REGEX = '#^(/(?![/\\\\])|https://)#';

    use Concerns\Likeable;
    use Concerns\Mentionable;


    protected $fillable = [
        'created_by',
        'type',
        'title',
        'body',
        'version',
        'is_active',
        'starts_at',
        'ends_at',
        'is_pinned',
        'targeted',
        'role_audience',
        'include_author',
        'action_label',
        'action_url',
        'source',
        'source_ref',
        'source_version',
        'media_path',
        'media_type',
        'media_poster_path',
        'media_width',
        'media_height',
        'media_duration_seconds',
        'color_start',
        'color_end',
    ];

    protected $casts = [
        'created_by' => 'integer',
        'is_active' => 'boolean',
        'is_pinned' => 'boolean',
        'targeted' => 'boolean',
        'role_audience' => 'boolean',
        'include_author' => 'boolean',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'notified_at' => 'datetime',
        'media_width' => 'integer',
        'media_height' => 'integer',
        'media_duration_seconds' => 'integer',
    ];

    protected $hidden = [
        'media_path',
        'source',
        'source_ref',
        'source_version',
        'notified_at',
        'role_audience',
        'roleTargets',
        'storeTargets',
    ];

    protected $appends = [
        'media_url',
        'media_poster_url',
        'audience',
        'audience_locked',
        'audience_roles',
        'audience_store_ids',
    ];

    /** Every response and every setting() check needs them. */
    protected $with = [
        'settings',
        'attachments',
        'author:id,name',
        // A "roles" post's roles and stores (2 small queries per list).
        'roleTargets:id,announcement_id,role_name',
        'storeTargets:id,announcement_id,store_id',
    ];

    /**
     * The comments FK cascades in the database, which skips model events —
     * delete them as models first so their likes and mentions go too. Only
     * top-level ones: each deletes its own replies.
     */
    protected static function booted(): void
    {
        static::deleting(function (Announcement $announcement): void {
            $announcement->comments()->whereNull('parent_id')->get()->each->delete();
        });
    }

    /** Who wrote it: `author: {id, name}` in the JSON, null when nobody did (see created_by). */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** A post without a settings row behaves as if it had one with the defaults. */
    public function settings(): HasOne
    {
        return $this->hasOne(AnnouncementSetting::class)->withDefault(AnnouncementSetting::DEFAULTS);
    }

    public function setting(string $key): mixed
    {
        return $this->settings->getAttribute($key);
    }

    /** Partial: only the known keys sent change; the rest keep their value. */
    public function saveSettings(array $values): void
    {
        $values = array_intersect_key($values, AnnouncementSetting::DEFAULTS);

        if ($values !== [] || !$this->settings()->exists()) {
            $this->settings()->updateOrCreate([], $values);
        }

        $this->unsetRelation('settings');
    }

    /** Active and inside its starts_at / ends_at window right now. */
    public function isLive(): bool
    {
        $now = now();

        return $this->is_active
            && ($this->starts_at === null || $this->starts_at->lte($now))
            && ($this->ends_at === null || $this->ends_at->gte($now));
    }

    /** The query form of isLive(). */
    public function scopeLive(Builder $query): Builder
    {
        $now = now();

        return $query->where('is_active', true)
            ->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now));
    }

    /**
     * Live and meant for this user: only then may they react to it (comment,
     * like, mark it seen). A scheduled, turned-off or ended post doesn't exist
     * for them yet, so a comment there would bell @mentioned people about a
     * post they can't open.
     */
    public function isLiveFor(int $userId): bool
    {
        return $this->isLive() && $this->isVisibleTo($userId);
    }

    /**
     * Every date is stored in UTC. Laravel on its own keeps the clock time and
     * drops the offset ("12:00+03:00" would be saved as 12:00 UTC, 3 hours
     * late); here the time is converted first (→ 09:00 UTC).
     */
    public function fromDateTime($value)
    {
        if (is_string($value) && $value !== '' && !is_numeric($value)) {
            $value = Date::parse($value);
        }

        if ($value instanceof DateTimeInterface) {
            $value = Date::instance($value)->utc();
        }

        return parent::fromDateTime($value);
    }

    /**
     * Computed from the stored `media_path` (a disk-relative path for our
     * own uploads, or an external GIF-provider URL passed through as-is) —
     * see AnnouncementMediaService::toPublicUrl(). Keeps the public API
     * contract ("media_url") while storing something that survives an
     * APP_URL/host change.
     */
    public function getMediaUrlAttribute(): ?string
    {
        return app(AnnouncementMediaService::class)->toPublicUrl($this->media_path);
    }

    /** The video's cover photo (see media_poster_path), null when there is none. */
    public function getMediaPosterUrlAttribute(): ?string
    {
        return app(AnnouncementMediaService::class)->toPublicUrl($this->media_poster_path);
    }

    /** Every recipient row, removed ones (tombstones) included. */
    public function recipients(): HasMany
    {
        return $this->hasMany(AnnouncementRecipient::class);
    }

    /** Who a targeted announcement is for right now. */
    public function currentRecipients(): HasMany
    {
        return $this->recipients()->whereNull('removed_at');
    }

    /**
     * "everyone"; "users" = only its recipients (picked people, or a course's);
     * "roles" = only its recipients too, but the server fills them from its
     * roles / stores and keeps them up to date (AnnouncementService).
     */
    public function getAudienceAttribute(): string
    {
        if (!$this->targeted) {
            return 'everyone';
        }

        return $this->role_audience ? 'roles' : 'users';
    }

    /** A "roles" post's roles. */
    public function roleTargets(): HasMany
    {
        return $this->hasMany(AnnouncementAudienceRole::class);
    }

    /** The stores a "roles" post is limited to (none = all stores). */
    public function storeTargets(): HasMany
    {
        return $this->hasMany(AnnouncementAudienceStore::class);
    }

    /** `audience_roles` in responses: the role names, null unless a "roles" post. */
    public function getAudienceRolesAttribute(): ?array
    {
        return $this->role_audience ? $this->roleTargets->pluck('role_name')->sort()->values()->all() : null;
    }

    /** `audience_store_ids` in responses: [] = all stores, null unless a "roles" post. */
    public function getAudienceStoreIdsAttribute(): ?array
    {
        return $this->role_audience ? $this->storeTargets->pluck('store_id')->sort()->values()->all() : null;
    }

    /**
     * Makes this a "roles" post with exactly these roles and stores (only
     * what changed is written). Doesn't touch its recipients.
     *
     * @param string[] $roles
     * @param string[] $storeIds
     */
    public function setRoleAudience(array $roles, array $storeIds): void
    {
        $this->update(['targeted' => true, 'role_audience' => true]);
        $this->syncTargets($this->roleTargets(), 'role_name', $roles);
        $this->syncTargets($this->storeTargets(), 'store_id', $storeIds);
        $this->load(['roleTargets:id,announcement_id,role_name', 'storeTargets:id,announcement_id,store_id']);
    }

    /** No longer a "roles" post: its roles and stores go. */
    public function clearRoleAudience(): void
    {
        if ($this->role_audience) {
            $this->update(['role_audience' => false]);
        }

        $this->roleTargets()->delete();
        $this->storeTargets()->delete();
        $this->setRelation('roleTargets', $this->newCollection())->setRelation('storeTargets', $this->newCollection());
    }

    private function syncTargets(HasMany $relation, string $column, array $values): void
    {
        $values = array_values(array_unique(array_map('strval', $values)));
        $relation->clone()->whereNotIn($column, $values)->delete();
        $have = $relation->clone()->pluck($column)->all();

        foreach (array_diff($values, $have) as $value) {
            $relation->create([$column => $value]);
        }
    }

    /** Posts whose audience follows roles. */
    public function scopeRoleAudience(Builder $query): Builder
    {
        return $query->where('targeted', true)->where('role_audience', true);
    }

    /** A Courses post: its audience comes from Courses and can't be edited here. */
    public function getAudienceLockedAttribute(): bool
    {
        return $this->source !== null;
    }

    /**
     * In this user's feed: an untargeted post (unless it's theirs and they left
     * themselves out), or a targeted one they're a recipient of.
     */
    public function scopeVisibleTo(Builder $query, int $userId): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $everyone) => $everyone->where('targeted', false)
                // An "everyone" post whose author left themselves out (`include_author` off).
                ->where(fn (Builder $a) => $a->where('include_author', true)
                    ->orWhereNull('created_by')
                    ->orWhere('created_by', '!=', $userId)))
            ->orWhereHas('currentRecipients', fn (Builder $r) => $r->where('user_id', $userId)));
    }

    /**
     * May open it (the post page, comments, likes, answers): its audience, and
     * always its author, even when they left themselves out of it
     * (`include_author` off: then it's just not in their feed).
     */
    public function isVisibleTo(int $userId): bool
    {
        return !$this->targeted
            || $this->created_by === $userId
            || $this->currentRecipients()->where('user_id', $userId)->exists();
    }

    /** What isVisibleTo() allows, as a query: visibleTo() + the author's own posts. */
    public function scopeOpenableBy(Builder $query, int $userId): Builder
    {
        return $query->where(fn (Builder $q) => $q->visibleTo($userId)->orWhere('created_by', $userId));
    }

    public function userStates(): HasMany
    {
        return $this->hasMany(AnnouncementUserState::class);
    }

    /** In display order. */
    public function attachments(): HasMany
    {
        return $this->hasMany(AnnouncementAttachment::class)->orderBy('position')->orderBy('id');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(AnnouncementComment::class);
    }

    /** The polls, in the post's order (shared with the questions). */
    public function polls(): HasMany
    {
        return $this->hasMany(AnnouncementPoll::class)->orderBy('position')->orderBy('id');
    }

    /** The written questions, in the post's order (shared with the polls); see AnnouncementQuestionService. */
    public function questions(): HasMany
    {
        return $this->hasMany(AnnouncementQuestion::class)->orderBy('position')->orderBy('id');
    }
}
