<?php

namespace App\Jobs;

use App\Models\Announcement;
use App\Services\AnnouncementService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends a scheduled post's "new announcement" bell (and its @mention bells)
 * at its start time. Queued with a delay when the post is saved
 * (AnnouncementService::scheduleAnnouncement), so the queue worker runs it
 * then: no scheduler or cron is needed.
 *
 * Safe to run at any time and any number of times: it sends only if the post
 * is live and not yet announced (notified_at). When the admin moves the start
 * time, a new job is queued for the new time and this one finds the post not
 * live yet and does nothing. A deleted or turned-off post is skipped too.
 */
class AnnounceScheduledAnnouncementJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** Ran a little early (clock drift between workers): wait it out, up to this many seconds. */
    private const EARLY_GRACE_SECONDS = 120;

    public function __construct(public int $announcementId)
    {
    }

    public function handle(AnnouncementService $announcements): void
    {
        $announcement = Announcement::query()->find($this->announcementId);

        if ($announcement === null || $announcement->notified_at !== null) {
            return;
        }

        $secondsEarly = $announcement->starts_at ? (int) ceil(now()->diffInSeconds($announcement->starts_at, false)) : 0;

        if ($announcement->is_active && $secondsEarly > 0 && $secondsEarly <= self::EARLY_GRACE_SECONDS) {
            $this->release($secondsEarly);

            return;
        }

        $announcements->announceIfLive($announcement);
    }
}
