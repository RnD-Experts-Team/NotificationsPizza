<?php

namespace App\Models;

use App\Services\Announcement\AnnouncementMediaService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AnnouncementComment extends Model
{
    use Concerns\Likeable;
    use Concerns\Mentionable;

    protected $fillable = [
        'announcement_id',
        'parent_id',
        'user_id',
        'body',
        'media_path',
        'media_type',
    ];

    protected $casts = [
        'parent_id' => 'integer',
    ];

    protected $hidden = [
        'media_path',
    ];

    protected $appends = [
        'media_url',
    ];

    /**
     * The replies FK cascades in the database, which skips model events —
     * delete them as models first so their likes and mentions go too.
     * (Their media files are the service's job, see AnnouncementCommentService.)
     */
    protected static function booted(): void
    {
        static::deleting(function (AnnouncementComment $comment): void {
            $comment->replies()->get()->each->delete();
        });
    }

    /** The comment this one replies to; null for a top-level comment. */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function getMediaUrlAttribute(): ?string
    {
        return app(AnnouncementMediaService::class)->toPublicUrl($this->media_path);
    }

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
