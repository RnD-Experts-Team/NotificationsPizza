<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A poll on an announcement; a post may have several, ordered by `position`
 * together with its questions. `required` (default true): it stays in the
 * popup until the user votes, while the poll is open.
 */
class AnnouncementPoll extends Model
{
    protected $fillable = [
        'announcement_id',
        'position',
        'question',
        'required',
        'min_choices',
        'max_choices',
        'show_results',
        'show_results_before_vote',
        'show_voters',
        'allow_vote_change',
        'closes_at',
    ];

    protected $casts = [
        'position' => 'integer',
        'required' => 'boolean',
        'min_choices' => 'integer',
        'max_choices' => 'integer',
        'show_results' => 'boolean',
        'show_results_before_vote' => 'boolean',
        'show_voters' => 'boolean',
        'allow_vote_change' => 'boolean',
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

    /** Derived, not stored: anything but max_choices = 1. */
    public function allowsMultiple(): bool
    {
        return $this->max_choices !== 1;
    }

    public function isClosed(): bool
    {
        return $this->closes_at !== null && $this->closes_at->isPast();
    }

    /**
     * show_results + before_vote → always; show_results → after voting;
     * neither → after closes_at (never, without one). Everyone sees them once closed.
     */
    public function canSeeResults(bool $hasVoted): bool
    {
        return $this->isClosed()
            || ($this->show_results && ($this->show_results_before_vote || $hasVoted));
    }
}
