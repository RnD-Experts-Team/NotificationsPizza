<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One role of a "roles" post (see Announcement::roleTargets). */
class AnnouncementAudienceRole extends Model
{
    protected $fillable = ['announcement_id', 'role_name'];

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }
}
