<?php

namespace App\Models;

use App\Services\Announcement\AnnouncementMediaService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Announcement extends Model
{
    use Concerns\Likeable;
    use Concerns\Mentionable;


    protected $fillable = [
        'type',
        'title',
        'body',
        'version',
        'is_active',
        'starts_at',
        'ends_at',
        'is_pinned',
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
        'is_active' => 'boolean',
        'is_pinned' => 'boolean',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'media_width' => 'integer',
        'media_height' => 'integer',
        'media_duration_seconds' => 'integer',
    ];

    protected $hidden = [
        'media_path',
    ];

    protected $appends = [
        'media_url',
        'media_poster_url',
    ];

    /** Every response and every setting() check needs them. */
    protected $with = [
        'settings',
        'attachments',
    ];

    /**
     * The comments FK cascades in the database, which skips model events —
     * delete them as models first so their likes and mentions go too.
     */
    protected static function booted(): void
    {
        static::deleting(function (Announcement $announcement): void {
            $announcement->comments()->get()->each->delete();
        });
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
