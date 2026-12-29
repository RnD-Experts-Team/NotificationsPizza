<?php

namespace App\Http\Controllers;

use App\Http\Requests\Announcement\AnswerAnnouncementQuestionRequest;
use App\Models\Announcement;
use App\Services\Announcement\AnnouncementQuestionService;
use Illuminate\Http\JsonResponse;

class AnnouncementQuestionController extends Controller
{
    public function __construct(
        private readonly AnnouncementQuestionService $service,
    ) {
    }

    /** Creates or edits the caller's answer. A post that isn't live, or isn't theirs to see, doesn't exist for them. */
    public function answer(AnswerAnnouncementQuestionRequest $request, Announcement $announcement): JsonResponse
    {
        $userId = (int) $request->user()->id;
        abort_unless($announcement->isLiveFor($userId), 404);
        $question = $announcement->question;

        $this->service->answer($question, $userId, $request->validated('answer'));

        return response()->json($this->service->present($question->fresh(), $userId));
    }
}
