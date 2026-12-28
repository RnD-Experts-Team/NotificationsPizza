<?php

namespace App\Services\Announcement;

use App\Models\Announcement;
use App\Models\AnnouncementQuestion;

/**
 * The written question on an announcement. Always required: a post whose
 * question the user hasn't answered stays in their popup (see
 * AnnouncementService::getUnseenForUser). One answer per person; answering
 * again edits it. No delete — the answer is required.
 */
class AnnouncementQuestionService
{
    /**
     * Eager loads that let present() build every question in a list without a
     * query per announcement. `myAnswer` is loaded for $userId only.
     */
    public static function eagerLoadsFor(int $userId): array
    {
        return [
            'question' => fn ($q) => $q->withCount('answers'),
            'question.myAnswer' => fn ($q) => $q->where('user_id', $userId),
        ];
    }

    /**
     * Creates, updates (the text; answers are kept) or, with $data === null,
     * removes the question with its answers. Called inside the announcement's
     * own transaction.
     */
    public function save(Announcement $announcement, ?array $data): void
    {
        $question = $announcement->question()->first();

        if ($data === null) {
            $question?->delete();

            return;
        }

        $question
            ? $question->update(['text' => $data['text']])
            : $announcement->question()->create(['text' => $data['text']]);
    }

    /** Creates or replaces $userId's answer. The caller checks the post is live and theirs to see. */
    public function answer(AnnouncementQuestion $question, int $userId, string $answer): void
    {
        $question->answers()->updateOrCreate(['user_id' => $userId], ['answer' => $answer]);
    }

    /** The question as $userId sees it; `answers_count` only for admin views. */
    public function present(AnnouncementQuestion $question, int $userId, bool $fullResults = false): array
    {
        $mine = $question->relationLoaded('myAnswer')
            ? $question->myAnswer
            : $question->myAnswer()->where('user_id', $userId)->first();

        $out = [
            'id' => $question->id,
            'text' => $question->text,
            'my_answer' => $mine?->answer,
            'answered_at' => $mine?->updated_at?->toIso8601String(),
        ];

        if ($fullResults) {
            $out['answers_count'] = (int) ($question->answers_count ?? $question->answers()->count());
        }

        return $out;
    }
}
