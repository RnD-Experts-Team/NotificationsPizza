<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A browser that allowed push notifications: its Firebase token, for one user. */
class WebPushToken extends Model
{
    protected $fillable = [
        'user_id',
        'token',
        'user_agent',
        'last_seen_at',
    ];

    protected $hidden = [
        'token',
    ];

    protected $casts = [
        'last_seen_at' => 'datetime',
    ];
}
