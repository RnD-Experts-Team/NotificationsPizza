<?php

namespace App\Services\EventConsume\Handlers;

use App\Models\Announcement;
use App\Services\AnnouncementService;
use App\Services\EventConsume\EventHandlerInterface;

/**
 * notifications.v1.announcement.upsert - one targeted announcement per
 * (source, source_ref), e.g. a course. Repeats add recipients to the same one;
 * `version` (ms since epoch) orders them, `notify` (default true) sends the bell.
 *
 * `audience` (default "users"): "everyone" shows it to all - a public course -
 * and rings everyone once when it turns so (with `notify`). Its recipients
 * are still kept, so going back to "users" shows it to them again.
 */
class AnnouncementUpsertHandler implements EventHandlerInterface
{
    public function __construct(
        private readonly AnnouncementService $service
    ) {
    }

    public function handle(array $event): void
    {
        $data = data_get($event, 'data', []);

        foreach (['source', 'source_ref', 'title'] as $field) {
            $value = data_get($data, $field);

            if (!is_string($value) && !is_int($value) || trim((string) $value) === '') {
                throw new \Exception("AnnouncementUpsertHandler: data.{$field} is required");
            }
        }

        foreach (['type', 'body', 'action_label', 'action_url'] as $field) {
            if (data_get($data, $field) !== null && !is_string(data_get($data, $field))) {
                throw new \Exception("AnnouncementUpsertHandler: data.{$field} must be a string");
            }
        }

        $audience = data_get($data, 'audience', 'users');

        if (!in_array($audience, ['users', 'everyone'], true)) {
            throw new \Exception('AnnouncementUpsertHandler: data.audience must be "users" or "everyone"');
        }

        $notify = data_get($data, 'notify', true);

        if (!is_bool($notify)) {
            throw new \Exception('AnnouncementUpsertHandler: data.notify must be a boolean');
        }

        $actionUrl = data_get($data, 'action_url');

        if ($actionUrl !== null && !preg_match(Announcement::ACTION_URL_REGEX, $actionUrl)) {
            throw new \Exception('AnnouncementUpsertHandler: data.action_url must be an in-app path or an https link');
        }

        $this->service->upsertTargeted([
            'source' => (string) $data['source'],
            'source_ref' => (string) $data['source_ref'],
            'version' => AnnouncementRemoveRecipientsHandler::version($data),
            'notify' => $notify,
            'audience' => $audience,
            'type' => data_get($data, 'type'),
            'title' => (string) $data['title'],
            'body' => data_get($data, 'body'),
            'action_label' => data_get($data, 'action_label'),
            'action_url' => $actionUrl,
            'is_active' => (bool) data_get($data, 'is_active', true),
            'users' => AnnouncementRemoveRecipientsHandler::userIds($data),
        ]);
    }
}
