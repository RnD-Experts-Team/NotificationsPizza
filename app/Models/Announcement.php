<?php

namespace App\Models;

use App\Services\Announcement\AnnouncementMediaService;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Announcement extends Model
{
    use Concerns\Likeable;
    use Concerns\Mentionable;

    /**
     * Per-post options. Only keys a post sets explicitly are stored; the
     * rest come from here on every read. notify_channels null = the system
     * default (services.announcements.default_notify_channels).
     */
    public const DEFAULT_SETTINGS = [
        'comments_enabled' => true,
        'likes_enabled' => true,
        'mentions_enabled' => true,
        'show_likes_count' => true,
        'notify_channels' => null,
    ];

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
        'media_width',
        'media_height',
        'media_duration_seconds',
        'color_start',
        'color_end',
        'settings',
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

    public static function defaultSettings(): array
    {
        return array_merge(self::DEFAULT_SETTINGS, [
            'notify_channels' => (array) config('services.announcements.default_notify_channels', ['web']),
        ]);
    }

    /**
     * Reads always return the full set (stored overrides merged over the
     * defaults); writes keep only known keys and drop nulls, so a default
     * changed later still reaches every post that never overrode it.
     */
    protected function settings(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => array_merge(static::defaultSettings(), array_filter(
                $value ? (array) json_decode($value, true) : [],
                fn ($v) => $v !== null,
            )),
            set: fn (?array $value) => $value === null ? null : json_encode(array_filter(
                array_intersect_key($value, self::DEFAULT_SETTINGS),
                fn ($v) => $v !== null,
            )),
        );
    }

    /** Only the keys this post set itself — the base for a partial update. */
    public function storedSettings(): array
    {
        $raw = $this->getAttributes()['settings'] ?? null;

        return $raw ? (array) json_decode($raw, true) : [];
    }

    public function setting(string $key): mixed
    {
        return $this->settings[$key] ?? null;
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

    public function userStates(): HasMany
    {
        return $this->hasMany(AnnouncementUserState::class);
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
