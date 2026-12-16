<?php

namespace App\Models;

use App\Services\Announcement\AnnouncementMediaService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AnnouncementAttachment extends Model
{
    protected $fillable = [
        'announcement_id',
        'path',
        'name',
        'mime_type',
        'size_bytes',
        'download_required',
        'position',
    ];

    protected $casts = [
        'size_bytes' => 'integer',
        'download_required' => 'boolean',
        'position' => 'integer',
    ];

    protected $hidden = ['path', 'announcement_id', 'position', 'created_at', 'updated_at'];

    protected $appends = ['url'];

    /** Built from the stored path on the fly, like Announcement::media_url. */
    public function getUrlAttribute(): ?string
    {
        return app(AnnouncementMediaService::class)->toPublicUrl($this->path);
    }

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }
}
