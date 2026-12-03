<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AnnouncementPollOption extends Model
{
    protected $fillable = [
        'poll_id',
        'label',
        'position',
    ];

    protected $casts = [
        'position' => 'integer',
    ];

    public function poll(): BelongsTo
    {
        return $this->belongsTo(AnnouncementPoll::class, 'poll_id');
    }

    public function votes(): HasMany
    {
        return $this->hasMany(AnnouncementPollVote::class, 'option_id');
    }
}
