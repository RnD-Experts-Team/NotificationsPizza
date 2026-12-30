<?php

use App\Http\Controllers\AnnouncementAudienceController;
use App\Http\Controllers\AnnouncementCommentController;
use App\Http\Controllers\AnnouncementController;
use App\Http\Controllers\AnnouncementMediaController;
use App\Http\Controllers\AnnouncementMentionController;
use App\Http\Controllers\AnnouncementPollController;
use App\Http\Controllers\AnnouncementQuestionController;
use App\Http\Controllers\AnnouncementReportController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\NotificationController;

// Rate limits (AppServiceProvider): `throttle:api` covers every route, ahead of
// the pizzasys call. The pollers REPLACE it with `throttle:api-poll`, since the
// general read limit is lower and would cap them.
Route::middleware(['throttle:api', 'auth.token.store'])->prefix('announcements')->group(function () {
    Route::get('/', [AnnouncementController::class, 'index']);
    Route::post('/', [AnnouncementController::class, 'store']);
    Route::get('/visible', [AnnouncementController::class, 'visible'])->withoutMiddleware('throttle:api')->middleware('throttle:api-poll');
    Route::get('/unseen', [AnnouncementController::class, 'unseen'])->withoutMiddleware('throttle:api')->middleware('throttle:api-poll');
    Route::post('/mark-seen', [AnnouncementController::class, 'markSeen']);
    // Popup "Remind me later": one post or the whole popup (announcement_ids), once per post.
    Route::post('/snooze', [AnnouncementController::class, 'snooze']);
    // Unified calendar feed. Stores are in the query (stores=a,b): the pizzasys
    // rule must read store_id_sources.query ["stores"] with policy "all".
    Route::get('/calendar/feed', \App\Http\Controllers\CalendarFeedController::class);

    // Media: self-upload (image/GIF), the Giphy picker (trending/search), and
    // chunked video upload. Shared by the announcement itself and by comments
    // below — see docs/IMPLEMENTATION_TASKS_ANNOUNCEMENTS_MEDIA.md Phase 3-5.
    Route::prefix('media')->group(function () {
        Route::post('/image', [AnnouncementMediaController::class, 'uploadImage']);
        Route::post('/document', [AnnouncementMediaController::class, 'uploadDocument']);
        Route::get('/gifs/trending', [AnnouncementMediaController::class, 'gifsTrending'])->withoutMiddleware('throttle:api')->middleware('throttle:api-poll');
        Route::get('/gifs/search', [AnnouncementMediaController::class, 'gifsSearch'])->withoutMiddleware('throttle:api')->middleware('throttle:api-poll');
        // The upload uuid is backend-issued by initVideoUpload, never sent
        // by the frontend — see AnnouncementVideoChunkUploadService.
        Route::post('/video/uploads', [AnnouncementMediaController::class, 'initVideoUpload']);
        Route::post('/video/uploads/{uploadUuid}/chunks/{chunkIndex}', [AnnouncementMediaController::class, 'uploadVideoChunk'])
            ->whereUuid('uploadUuid')->where('chunkIndex', '[0-9]{1,6}');
        Route::delete('/video/uploads/{uploadUuid}', [AnnouncementMediaController::class, 'revertVideoChunk'])
            ->whereUuid('uploadUuid');
    });

    // Comments (Phase 10) and likes (Phase 11) on a comment. A single toggle
    // endpoint for like — see Likeable.
    Route::delete('/announcement/comments/{comment}', [AnnouncementCommentController::class, 'destroy']);
    Route::post('/announcement/comments/{comment}/like', [AnnouncementCommentController::class, 'toggleLike']);
    Route::get('/announcement/comments/{comment}/replies', [AnnouncementCommentController::class, 'replies']);

    // Deletes anyone's comment. Admin-only through a pizzasys rule on
    // DELETE /announcements/admin/comments/* (super admin) — no role check here.
    Route::delete('/admin/comments/{comment}', [AnnouncementCommentController::class, 'moderatorDestroy']);

    // The @ picker searches on every keystroke, so it gets the polling tier.
    Route::get('/mentions/users', [AnnouncementMentionController::class, 'users'])->withoutMiddleware('throttle:api')->middleware('throttle:api-poll');

    // Composer pickers for a "roles" post — pizzasys rules: same roles as
    // editing. Above /{announcement}, like reports.
    Route::get('/audience/roles', [AnnouncementAudienceController::class, 'roles']);
    Route::get('/audience/stores', [AnnouncementAudienceController::class, 'stores']);

    // Admin reports. Admin-only through a pizzasys rule on
    // /announcements/reports/* — must stay above /{announcement}, or
    // "reports" would be read as an announcement id.
    Route::prefix('reports')->group(function () {
        Route::get('/overview', [AnnouncementReportController::class, 'overview']);
        // One report per post; ?list=...&page=... for more of one list, ?format=csv&list=... to export it.
        Route::get('/{announcement}', [AnnouncementReportController::class, 'show']);
    });

    Route::get('/{announcement}', [AnnouncementController::class, 'show']);
    // Names of a "users" post's people — pizzasys rule: same roles as editing.
    Route::get('/{announcement}/recipients', [AnnouncementController::class, 'recipients']);
    Route::put('/{announcement}', [AnnouncementController::class, 'update']);
    Route::delete('/{announcement}', [AnnouncementController::class, 'destroy']);
    Route::post('/{announcement}/like', [AnnouncementController::class, 'toggleLike']);
    Route::get('/{announcement}/comments', [AnnouncementCommentController::class, 'index']);
    Route::post('/{announcement}/comments', [AnnouncementCommentController::class, 'store']);

    // A post's polls and questions, each by its id (scoped: it must be on this post).
    Route::scopeBindings()->group(function () {
        // Poll: PUT replaces the user's whole vote (safe to resend).
        Route::put('/{announcement}/polls/{poll}/vote', [AnnouncementPollController::class, 'vote']);
        Route::delete('/{announcement}/polls/{poll}/vote', [AnnouncementPollController::class, 'retract']);
        Route::get('/{announcement}/polls/{poll}/voters', [AnnouncementPollController::class, 'voters']);

        // Question: PUT creates or edits the caller's answer (no delete).
        Route::put('/{announcement}/questions/{question}/answer', [AnnouncementQuestionController::class, 'answer']);
        // The others' answers, when the question's show_answers allows it.
        Route::get('/{announcement}/questions/{question}/answers', [AnnouncementQuestionController::class, 'answers']);
    });
});

Route::middleware(['throttle:api', 'auth.token.store'])->prefix('notifications')->group(function () {
    Route::get('/', [NotificationController::class, 'index']);
    Route::get('/unread', [NotificationController::class, 'unread'])->withoutMiddleware('throttle:api')->middleware('throttle:api-poll');
    Route::post('/read-all', [NotificationController::class, 'markAllAsRead']);
    Route::post('/{id}/read', [NotificationController::class, 'markAsRead']);
    // Browser push: save this browser's Firebase token / remove it on logout.
    Route::post('/push-tokens', [\App\Http\Controllers\WebPushTokenController::class, 'store']);
    Route::delete('/push-tokens', [\App\Http\Controllers\WebPushTokenController::class, 'destroy']);
});