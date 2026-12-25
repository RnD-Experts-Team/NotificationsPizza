<?php

namespace App\Jobs;

use App\Models\UserDevice;
use App\Services\FirebaseService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The `mobile` channel: a push to the user's phones (tokens synced from
 * pizzasys). Uses the same FCM v1 sender as browser push; nothing is sent
 * while Firebase isn't configured. A dead token is skipped, not deleted:
 * these rows belong to pizzasys and come back with the next login.
 */
class SendMobileNotificationJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public int $userId,
        public array $payload
    ) {
    }

    public function handle(FirebaseService $firebase): void
    {
        if (!$firebase->isConfigured()) {
            return;
        }

        $tokens = UserDevice::query()
            ->where('user_id', $this->userId)
            ->pluck('fcm_token')
            ->filter()
            ->unique()
            ->values()
            ->toArray();

        foreach ($tokens as $token) {
            $firebase->send($token, $this->payload);
        }
    }
}
