<?php

namespace App\Models;

use App\Services\Announcement\AnnouncementMediaService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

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
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'media_width' => 'integer',
        'media_height' => 'integer',
        'media_duration_seconds' => 'integer',
    ];

    protected $hidden = [
        'media_path',
        'source',
        'source_ref',
        'source_version',
    ];

    protected $appends = [
        'media_url',
        'media_poster_url',
    ];

    /** Every response and every setting() check needs them. */
    protected $with = [
        'settings',
        'attachments',
        'author:id,name',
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

    /** Everyone sees an untargeted post; a targeted one only its recipients. */
    public function scopeVisibleTo(Builder $query, int $userId): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('targeted', false)
            ->orWhereHas('currentRecipients', fn (Builder $r) => $r->where('user_id', $userId)));
    }

    public function isVisibleTo(int $userId): bool
    {
        return !$this->targeted || $this->currentRecipients()->where('user_id', $userId)->exists();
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

    public function poll(): HasOne
    {
        return $this->hasOne(AnnouncementPoll::class);
    }
}
