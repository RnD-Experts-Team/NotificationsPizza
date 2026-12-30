<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A written question on an announcement; a post may have several, ordered by
 * `position` together with its polls. `required` (default true): everyone who
 * can see the post must answer it — it stays in their popup until they do.
 * `show_answers` says who may read the others' answers (see SHOW_ANSWERS),
 * `show_names` whether their names go with them.
 */
class AnnouncementQuestion extends Model
{
    protected $fillable = [
        'announcement_id',
        'position',
        'text',
        'required',
        'show_answers',
        'show_names',
    ];

    protected $casts = [
        'position' => 'integer',
        'required' => 'boolean',
        'show_names' => 'boolean',
    ];

    /** never: only the post's managers (report); after_answer: once you've answered; always: anyone who sees the post. */
    public const SHOW_ANSWERS = ['never', 'after_answer', 'always'];

    /** Whether $userId may read the others' answers (they answered or not: $hasAnswered). */
    public function canSeeAnswers(bool $hasAnswered): bool
    {
        return match ($this->show_answers ?? 'never') {
            'always' => true,
            'after_answer' => $hasAnswered,
            default => false,
        };
    }

    public function announcement(): BelongsTo
    {
        return $this->belongsTo(Announcement::class);
    }

    public function answers(): HasMany
    {
        return $this->hasMany(AnnouncementQuestionAnswer::class, 'question_id');
    }

    /** Same rows as answers(); loaded constrained to one user (see AnnouncementQuestionService::eagerLoadsFor). */
    public function myAnswer(): HasOne
    {
        return $this->hasOne(AnnouncementQuestionAnswer::class, 'question_id');
    }
}
