<?php

namespace App\Services\EventConsume\Concerns;

use App\Services\AnnouncementService;
use Illuminate\Support\Facades\Log;

/**
 * After a role change: brings the user's "roles" announcements up to date
 * (added + belled, or removed). A failure here is logged, never thrown, so
 * the role itself is still saved and the event isn't retried for it.
 */
trait SyncsRoleAudiences
{
    protected function syncRoleAudiences(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        try {
            app(AnnouncementService::class)->syncRoleAudiencesForUser($userId);
        } catch (\Throwable $e) {
            Log::error('Role announcements not synced for user', ['user_id' => $userId, 'error' => $e->getMessage()]);
            report($e);
        }
    }
}
