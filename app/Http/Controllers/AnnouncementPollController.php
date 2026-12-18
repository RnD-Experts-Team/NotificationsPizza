<?php

namespace App\Http\Controllers;

use App\Http\Requests\Announcement\VoteAnnouncementPollRequest;
use App\Models\Announcement;
use App\Models\User;
use App\Services\Announcement\AnnouncementPollService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnnouncementPollController extends Controller
{
    public function __construct(
        private readonly AnnouncementPollService $service,
    ) {
    }

    public function vote(VoteAnnouncementPollRequest $request, Announcement $announcement): JsonResponse
    {
        $userId = (int) $request->user()->id;
        abort_unless($announcement->isVisibleTo($userId), 404);
        $poll = $announcement->poll;

        $this->service->vote($poll, $userId, $request->validated()['option_ids']);

        return response()->json($this->service->present($poll->fresh(), $userId));
    }

    public function retract(Request $request, Announcement $announcement): JsonResponse
    {
        $userId = (int) $request->user()->id;
        abort_unless($announcement->isVisibleTo($userId), 404);
        $poll = $announcement->poll;
        abort_unless($poll, 404, 'This announcement has no poll.');

        $this->service->retract($poll, $userId);

        return response()->json($this->service->present($poll->fresh(), $userId));
    }

    /**
     * Who voted, for polls whose author chose to show voter names — and only
     * once this user may see the results at all. ?option_id= narrows it to
     * one answer.
     */
    public function voters(Request $request, Announcement $announcement): JsonResponse
    {
        $userId = (int) $request->user()->id;
        abort_unless($announcement->isVisibleTo($userId), 404);
        $poll = $announcement->poll;
        abort_unless($poll, 404, 'This announcement has no poll.');

        $hasVoted = $poll->votes()->where('user_id', $userId)->exists();

        abort_unless($poll->show_voters && $poll->canSeeResults($hasVoted), 403, 'Voter names are not visible for this poll.');

        $optionId = $request->integer('option_id') ?: null;
        $perPage = max(1, min(100, (int) $request->integer('per_page', 25)));

        $voters = User::query()
            ->whereIn('id', $poll->votes()
                ->when($optionId, fn ($q) => $q->where('option_id', $optionId))
                ->select('user_id'))
            ->orderBy('name')
            ->paginate($perPage, ['id', 'name']);

        return response()->json($voters);
    }
}
