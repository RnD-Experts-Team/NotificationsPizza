<?php

namespace App\Models;

use App\Enums\PollResultsVisibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AnnouncementPoll extends Model
{
    protected $fillable = [
        'announcement_id',
        'question',
        'allow_multiple',
        'min_choices',
        'max_choices',
        'results_visibility',
        'show_voters',
        'allow_vote_change',
        'allow_vote_retract',
        'closes_at',
    ];

    protected $casts = [
        'allow_multiple' => 'boolean',
        'min_choices' => 'integer',
        'max_choices' => 'integer',
        'results_visibility' => PollResultsVisibility::class,
        'show_voters' => 'boolean',
        'allow_vote_change' => 'boolean',
        'allow_vote_retract' => 'boolean',
        'closes_at' => 'datetime',
    ];

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(AnnouncementPollOption::class, 'poll_id')->orderBy('position');
    }

    public function votes(): HasMany
    {
        return $this->hasMany(AnnouncementPollVote::class, 'poll_id');
    }

    /** Same rows as votes(); loaded constrained to one user (see AnnouncementPollService::eagerLoadsFor). */
    public function myVotes(): HasMany
    {
        return $this->hasMany(AnnouncementPollVote::class, 'poll_id');
    }

    public function isClosed(): bool
    {
        return $this->closes_at !== null && $this->closes_at->isPast();
    }

    public function canSeeResults(bool $hasVoted): bool
    {
        return match ($this->results_visibility) {
            PollResultsVisibility::Always => true,
            PollResultsVisibility::AfterVote => $hasVoted || $this->isClosed(),
            PollResultsVisibility::AfterClose => $this->isClosed(),
            PollResultsVisibility::Hidden => false,
        };
    }
}
