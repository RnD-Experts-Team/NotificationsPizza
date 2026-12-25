<?php

namespace App\Jobs;

use App\Models\WebPushToken;
use App\Services\FirebaseService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The `push` channel: the notification as a browser push, to every browser
 * where this user turned push on. A token Firebase says is gone is deleted.
 * Firebase not configured → nothing to do.
 */
class SendWebPushJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [10, 60];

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

        $link = $this->clickLink();

        WebPushToken::query()->where('user_id', $this->userId)->get()->each(function (WebPushToken $row) use ($firebase, $link) {
            if ($firebase->send($row->token, $this->payload, $link) === FirebaseService::INVALID_TOKEN) {
                $row->delete();
            }
        });
    }

    /**
     * {dashboard}/push?type=...&announcement_id=...: the dashboard's /push page
     * turns it into the right page with the same routing the bell uses. Only
     * the type and ids go in the URL — never the text.
     */
    private function clickLink(): ?string
    {
        $base = rtrim((string) config('services.firebase.web_push_click_base'), '/');

        // FCM refuses a non-https link (the whole message fails), e.g. a
        // local http://localhost dashboard: then the click just opens nothing.
        if (!str_starts_with($base, 'https://')) {
            return null;
        }

        $query = array_filter([
            'type' => data_get($this->payload, 'type'),
            'announcement_id' => data_get($this->payload, 'announcement_id'),
            'comment_id' => data_get($this->payload, 'comment_id'),
            'parent_id' => data_get($this->payload, 'parent_id'),
            'action_url' => data_get($this->payload, 'action_url'),
        ], fn ($v) => $v !== null && $v !== '');

        return $base.'/push?'.http_build_query($query);
    }
}
