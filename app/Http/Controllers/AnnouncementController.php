<?php

namespace App\Http\Controllers;

use App\Http\Requests\Announcement\MarkAnnouncementsSeenRequest;
use App\Http\Requests\Announcement\SnoozeAnnouncementsRequest;
use App\Http\Requests\Announcement\StoreAnnouncementRequest;
use App\Http\Requests\Announcement\UpdateAnnouncementRequest;
use App\Models\Announcement;
use App\Models\User;
use App\Services\AnnouncementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnnouncementController extends Controller
{
    public function __construct(
        private readonly AnnouncementService $service,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, (int) $request->integer('per_page', 15));
        $userId = (int) $request->user()->id;

        return response()->json(
            $this->service->paginateForAdmin($perPage, $userId)
        );
    }

    public function store(StoreAnnouncementRequest $request): JsonResponse
    {
        $announcement = $this->service->create($request->validated(), (int) $request->user()->id);

        return response()->json($announcement, 201);
    }

    public function show(Request $request, Announcement $announcement): JsonResponse
    {
        $userId = (int) $request->user()->id;
        abort_unless($announcement->isVisibleTo($userId), 404);

        return response()->json($this->service->showForUser($announcement, $userId));
    }

    // Editing a sourced announcement is allowed, but its source overwrites the fields on its next update.
    public function update(UpdateAnnouncementRequest $request, Announcement $announcement): JsonResponse
    {
        $updated = $this->service->update($announcement, $request->validated(), (int) $request->user()->id);

        return response()->json($updated);
    }

    public function destroy(Announcement $announcement): JsonResponse
    {
        // Deleting would lose the recipients, and the source's next upsert would recreate it partially.
        abort_if($announcement->source !== null, 422, 'Managed by Courses - archive the course instead.');

        $this->service->delete($announcement);

        return response()->json([
            'message' => 'Announcement deleted successfully.',
        ]);
    }

    public function visible(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;

        return response()->json(
            $this->service->getVisibleForUser($userId)
        );
    }

    public function unseen(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;

        return response()->json(
            $this->service->getUnseenForUser($userId)
        );
    }

    public function markSeen(MarkAnnouncementsSeenRequest $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $announcementIds = $request->validated()['announcement_ids'];

        $this->service->markManySeen($userId, $announcementIds);

        return response()->json([
            'message' => 'Announcements marked as seen.',
        ]);
    }

    /**
     * "Remind me later" on the popup, for one post or all of them: each one
     * leaves the caller's popup for the snooze time (default 1 hour), then
     * comes back without the button.
     *
     * 200 `{snoozed: [{announcement_id, snoozed_until}], skipped: [{announcement_id, reason}]}`
     * when at least one was snoozed; 422 (with `skipped`) when none could be;
     * 404 when a post doesn't exist for the caller.
     */
    public function snooze(SnoozeAnnouncementsRequest $request): JsonResponse
    {
        $result = $this->service->snoozeMany((int) $request->user()->id, $request->validated('announcement_ids'));

        if ($result['snoozed'] === []) {
            $message = match ($result['skipped'][0]['reason']) {
                'snooze_off' => 'This announcement can\'t be snoozed.',
                'already_snoozed' => 'You already snoozed this announcement once.',
                default => 'This announcement is already done.',
            };

            return response()->json([
                'message' => $message,
                'errors' => ['announcement_ids' => [$message]],
                'skipped' => $result['skipped'],
            ], 422);
        }

        return response()->json($result);
    }

    /**
     * Who a "users" post is for, by name (paginated, A–Z): for the composer
     * when editing. Not in `show`, which every recipient can call. pizzasys
     * lets anyone through a route with no rule (authz.allow_if_no_rule), so
     * that answer is refused here: the names must never be open by accident.
     */
    public function recipients(Request $request, Announcement $announcement): JsonResponse
    {
        $grantedBy = data_get((array) $request->attributes->get('authz_ext', []), 'granted_by');
        abort_if($grantedBy === 'no-rule-allowed', 403, 'Listing recipients needs a pizzasys rule for this route.');

        $perPage = max(1, min(100, (int) $request->integer('per_page', 50)));

        return response()->json(
            User::query()
                ->whereIn('id', $announcement->currentRecipients()->select('user_id'))
                ->orderBy('name')
                ->paginate($perPage, ['id', 'name'])
        );
    }

    public function toggleLike(Request $request, Announcement $announcement): JsonResponse
    {
        $userId = (int) $request->user()->id;
        abort_unless($announcement->isLiveFor($userId), 404);
        abort_unless($announcement->setting('likes_enabled'), 403, 'Likes are turned off for this announcement.');

        return response()->json($announcement->toggleLike($userId));
    }
}