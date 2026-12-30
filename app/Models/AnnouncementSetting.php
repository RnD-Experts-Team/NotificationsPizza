<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AnnouncementSetting extends Model
{
    /** Must match the column defaults in the create_announcement_settings migration. */
    public const DEFAULTS = [
        'comments_enabled' => true,
        'likes_enabled' => true,
        'mentions_enabled' => true,
        'show_likes_count' => true,
        'notify_enabled' => true,
        // true = the frontends keep "Got it" locked until the post's reading rules are
        // met (scroll, video, poll vote, required file downloads); false = "Got it"
        // works at once. A client gate: the backend only stores and returns it.
        'require_reading' => true,
        // true = the popup offers "Remind me in 1 hour", once per person.
        'allow_snooze' => true,
    ];

    protected $fillable = [
        'announcement_id',
        'comments_enabled',
        'likes_enabled',
        'mentions_enabled',
        'show_likes_count',
        'notify_enabled',
        'require_reading',
        'allow_snooze',
    ];

    protected $casts = [
        'comments_enabled' => 'boolean',
        'likes_enabled' => 'boolean',
        'mentions_enabled' => 'boolean',
        'show_likes_count' => 'boolean',
        'notify_enabled' => 'boolean',
        'require_reading' => 'boolean',
        'allow_snooze' => 'boolean',
    ];

    protected $hidden = ['id', 'announcement_id', 'created_at', 'updated_at'];

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }
}
