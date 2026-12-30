<?php

namespace App\Http\Controllers;

use App\Http\Requests\Announcement\AnswerAnnouncementQuestionRequest;
use App\Models\Announcement;
use App\Models\AnnouncementQuestion;
use App\Services\Announcement\AnnouncementQuestionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnnouncementQuestionController extends Controller
{
    public function __construct(
        private readonly AnnouncementQuestionService $service,
    ) {
    }

    /** Creates or edits the caller's answer. A post that isn't live, or isn't theirs to see, doesn't exist for them. */
    public function answer(AnswerAnnouncementQuestionRequest $request, Announcement $announcement, AnnouncementQuestion $question): JsonResponse
    {
        $userId = (int) $request->user()->id;
        abort_unless($announcement->isLiveFor($userId), 404);

        $this->service->answer($question, $userId, $request->validated('answer'));

        return response()->json($this->service->present($question->fresh(), $userId));
    }

    /**
     * The others' answers (newest first, ?page= / ?per_page=), when the
     * question's show_answers lets this user read them: always, or once
     * they've answered (after_answer). Names only with show_names.
     */
    public function answers(Request $request, Announcement $announcement, AnnouncementQuestion $question): JsonResponse
    {
        $userId = (int) $request->user()->id;
        abort_unless($announcement->isVisibleTo($userId), 404);

        $hasAnswered = $question->answers()->where('user_id', $userId)->exists();

        abort_unless($question->canSeeAnswers($hasAnswered), 403, match ($question->show_answers) {
            'after_answer' => 'Answer the question to see the other answers.',
            default => 'The answers to this question are not shared.',
        });

        $perPage = max(1, min(100, (int) $request->integer('per_page', 25)));

        return response()->json($this->service->answers($question, $perPage, max(1, (int) $request->integer('page', 1))));
    }
}
