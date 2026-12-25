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
        abort_unless($announcement->isVisibleTo($userId), 404);

        return response()->json(
            $this->service->listForAnnouncement($announcement->id, $userId, $perPage)
        );
    }

    public function store(StoreAnnouncementCommentRequest $request, Announcement $announcement): JsonResponse
    {
        $userId = (int) $request->user()->id;
        // Not on a scheduled / turned-off / ended post: nobody can open it.
        abort_unless($announcement->isLiveFor($userId), 404);

        $comment = $this->service->create($announcement, $userId, $request->validated());

        return response()->json($comment, 201);
    }

    /** One comment's replies, paginated, oldest first. */
    public function replies(Request $request, AnnouncementComment $comment): JsonResponse
    {
        $perPage = max(1, min(100, (int) $request->integer('per_page', 10)));
        $userId = (int) $request->user()->id;
        abort_unless($comment->announcement->isVisibleTo($userId), 404);

        return response()->json($this->service->listReplies($comment, $userId, $perPage));
    }

    public function destroy(Request $request, AnnouncementComment $comment): JsonResponse
    {
        $userId = (int) $request->user()->id;

        $this->service->delete($comment, $userId);

        return response()->json([
            'message' => 'Comment deleted successfully.',
        ]);
    }

    /**
     * Deletes anyone's comment (and its replies). Who may is decided by
     * pizzasys (super admin, or a rule on this route); nothing here checks
     * roles. pizzasys lets any user through a route it has NO rule for
     * (authz.allow_if_no_rule), so that one answer is refused here: this route
     * must never be open just because its rule hasn't been added yet.
     */
    public function moderatorDestroy(Request $request, AnnouncementComment $comment): JsonResponse
    {
        $grantedBy = data_get((array) $request->attributes->get('authz_ext', []), 'granted_by');
        abort_if($grantedBy === 'no-rule-allowed', 403, 'Deleting other people\'s comments needs a pizzasys rule for this route.');

        $this->service->deleteAsModerator($comment, (int) $request->user()->id);

        return response()->json([
            'message' => 'Comment deleted successfully.',
        ]);
    }

    public function toggleLike(Request $request, AnnouncementComment $comment): JsonResponse
    {
        $userId = (int) $request->user()->id;
        abort_unless($comment->announcement->isLiveFor($userId), 404);
        abort_unless($comment->announcement->setting('likes_enabled'), 403, 'Likes are turned off for this announcement.');

        return response()->json($comment->toggleLike($userId));
    }
}
