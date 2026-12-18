<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AnnouncementRecipient extends Model
{
    protected $fillable = [
        'announcement_id',
        'user_id',
        'version',
        'removed_at',
    ];

    protected $casts = [
        'version' => 'integer',
        'removed_at' => 'datetime',
    ];
}
