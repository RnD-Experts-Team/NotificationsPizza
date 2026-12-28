<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A written question on an announcement. `required` (default true): everyone
 * who can see the post must answer it — it stays in their popup until they
 * do. Optional: they may answer (see AnnouncementQuestionService).
 */
class AnnouncementQuestion extends Model
{
    protected $fillable = [
        'announcement_id',
        'text',
        'required',
    ];

    protected $casts = [
        'required' => 'boolean',
    ];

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
