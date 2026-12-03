<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class AnnouncementMention extends Model
{
    protected $fillable = [
        'user_id',
        'mentioned_by',
        'mentionable_id',
        'mentionable_type',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'mentioned_by');
    }

    public function mentionable(): MorphTo
    {
        return $this->morphTo();
    }
}
