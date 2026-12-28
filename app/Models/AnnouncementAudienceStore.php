<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One store a "roles" post is limited to (see Announcement::storeTargets). */
class AnnouncementAudienceStore extends Model
{
    protected $fillable = ['announcement_id', 'store_id'];

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }
}
