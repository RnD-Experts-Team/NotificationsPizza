<?php

namespace App\Services\Announcement;

use App\Models\Announcement;
use App\Models\AnnouncementQuestion;

/**
 * The written questions on an announcement (one or more, in the post's order;
 * see AnnouncementItemService). When `required` (the default), a post with a
 * question the user hasn't answered stays in their popup (see
 * AnnouncementService::getUnseenForUser); when not, answering is up to them.
 * One answer per person and question; answering again edits it. No delete.
 * `show_answers` decides who may read the others' answers (answers()).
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
            'questions' => fn ($q) => $q->withCount('answers'),
            'questions.myAnswer' => fn ($q) => $q->where('user_id', $userId),
        ];
    }

    /**
     * Creates or edits one question at $position (answers are kept). On a new
     * question `required` defaults to true, `show_answers` to never and
     * `show_names` to false; an edit that leaves them out keeps them.
     */
    public function saveOne(Announcement $announcement, ?AnnouncementQuestion $question, array $data, int $position): AnnouncementQuestion
    {
        $fields = ['text' => $data['text'], 'position' => $position];

        foreach (['required' => 'bool', 'show_names' => 'bool', 'show_answers' => 'string'] as $key => $cast) {
            if (array_key_exists($key, $data)) {
                $fields[$key] = $cast === 'bool' ? (bool) $data[$key] : (string) $data[$key];
            }
        }

        if ($question !== null) {
            $question->update($fields);

            return $question;
        }

        return $announcement->questions()->create($fields + ['required' => true, 'show_answers' => 'never', 'show_names' => false]);
    }

    /** Creates or replaces $userId's answer. The caller checks the post is live and theirs to see. */
    public function answer(AnnouncementQuestion $question, int $userId, string $answer): void
    {
        $question->answers()->updateOrCreate(['user_id' => $userId], ['answer' => $answer]);
    }

    /**
     * The others' answers, newest first, for someone the question's
     * show_answers lets read them (the caller checks: canSeeAnswers()).
     * Names only when show_names is on; otherwise `user` is null.
     */
    public function answers(AnnouncementQuestion $question, int $perPage, int $page): array
    {
        $paginator = $question->answers()
            ->with('user:id,name')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['id', 'question_id', 'user_id', 'answer', 'updated_at'], 'page', $page);

        return [
            'data' => $paginator->getCollection()->map(fn ($row) => [
                'id' => $row->id,
                'answer' => $row->answer,
                'answered_at' => $row->updated_at?->toIso8601String(),
                'user' => $question->show_names ? $row->user?->only(['id', 'name']) : null,
            ])->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    /**
     * The question as $userId sees it. `answers_count` for admin views, and
     * for anyone allowed to read the answers (`can_see_answers`).
     */
    public function present(AnnouncementQuestion $question, int $userId, bool $fullResults = false): array
    {
        $mine = $question->relationLoaded('myAnswer')
            ? $question->myAnswer
            : $question->myAnswer()->where('user_id', $userId)->first();
        $canSee = $question->canSeeAnswers($mine !== null);

        $out = [
            'id' => $question->id,
            'position' => (int) $question->position,
            'text' => $question->text,
            'required' => (bool) ($question->required ?? true),
            'show_answers' => $question->show_answers ?? 'never',
            'show_names' => (bool) $question->show_names,
            'can_see_answers' => $canSee,
            'my_answer' => $mine?->answer,
            'answered_at' => $mine?->updated_at?->toIso8601String(),
        ];

        if ($fullResults || $canSee) {
            $out['answers_count'] = (int) ($question->answers_count ?? $question->answers()->count());
        }

        return $out;
    }
}
