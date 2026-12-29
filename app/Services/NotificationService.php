<?php

namespace App\Services;

use App\Jobs\SendMobileNotificationJob;
use App\Jobs\SendWebNotificationJob;
use App\Jobs\SendWebPushJob;

class NotificationService
{
    public function send(int $userId, array $channels, array $payload): void
    {
        if (in_array('web', $channels, true)) {
            dispatch(new SendWebNotificationJob($userId, $payload));
        }

        if (in_array('mobile', $channels, true)) {
            dispatch(new SendMobileNotificationJob($userId, $payload));
        }

        // Browser push (Firebase), to every browser where the user turned it on.
        if (in_array('push', $channels, true)) {
            dispatch(new SendWebPushJob($userId, $payload));
        }
    }
}