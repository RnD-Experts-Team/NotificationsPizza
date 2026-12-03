<?php

namespace App\Http\Controllers;

use App\Http\Requests\Announcement\StoreAnnouncementCommentRequest;
use App\Models\Announcement;
use App\Models\AnnouncementComment;
use App\Services\Announcement\AnnouncementCommentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnnouncementCommentController extends Controller
{
    public function __construct(
        private readonly AnnouncementCommentService $service,
    ) {
    }

    public function index(Request $request, Announcement $announcement): JsonResponse
    {
        $perPage = max(1, (int) $request->integer('per_page', 15));
        $userId = (int) $request->user()->id;

        return response()->json(
            $this->service->listForAnnouncement($announcement->id, $userId, $perPage)
        );
    }

    public function store(StoreAnnouncementCommentRequest $request, Announcement $announcement): JsonResponse
    {
        $userId = (int) $request->user()->id;

        $comment = $this->service->create($announcement, $userId, $request->validated());

        return response()->json($comment, 201);
    }

    public function destroy(Request $request, AnnouncementComment $comment): JsonResponse
    {
        $userId = (int) $request->user()->id;

        $this->service->delete($comment, $userId);

        return response()->json([
            'message' => 'Comment deleted successfully.',
        ]);
    }

    public function toggleLike(Request $request, AnnouncementComment $comment): JsonResponse
    {
        abort_unless($comment->announcement->setting('likes_enabled'), 403, 'Likes are turned off for this announcement.');

        $userId = (int) $request->user()->id;

        return response()->json($comment->toggleLike($userId));
    }
}
