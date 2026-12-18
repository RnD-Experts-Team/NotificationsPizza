<?php

namespace App\Services\EventConsume\Handlers;

use App\Services\AnnouncementService;
use App\Services\EventConsume\EventHandlerInterface;

/** notifications.v1.announcement.recipients.remove - an unknown announcement is a no-op. */
class AnnouncementRemoveRecipientsHandler implements EventHandlerInterface
{
    public function __construct(
        private readonly AnnouncementService $service
    ) {
    }

    public function handle(array $event): void
    {
        $data = data_get($event, 'data', []);

        foreach (['source', 'source_ref'] as $field) {
            $value = data_get($data, $field);

            if (!is_string($value) && !is_int($value) || trim((string) $value) === '') {
                throw new \Exception("AnnouncementRemoveRecipientsHandler: data.{$field} is required");
            }
        }

        $this->service->removeTargetedRecipients(
            (string) $data['source'],
            (string) $data['source_ref'],
            self::userIds($data),
            self::version($data),
        );
    }

    /** data.version: ms since epoch, an int; orders events that arrive out of order. */
    public static function version(mixed $data): int
    {
        $version = data_get($data, 'version');

        if (!is_int($version) || $version < 0) {
            throw new \Exception('Announcement event: data.version must be an integer (ms since epoch)');
        }

        return $version;
    }

    /**
     * data.users as a list of ints (numeric strings accepted); anything else is malformed.
     *
     * @return array<int, int>
     */
    public static function userIds(mixed $data): array
    {
        $users = data_get($data, 'users');

        if (!is_array($users) || !array_is_list($users)) {
            throw new \Exception('Announcement event: data.users must be an array of user ids');
        }

        return array_values(array_unique(array_map(function (mixed $id): int {
            if (is_int($id) && $id > 0) {
                return $id;
            }

            if (is_string($id) && ctype_digit($id) && (int) $id > 0) {
                return (int) $id;
            }

            throw new \Exception('Announcement event: data.users must be an array of user ids');
        }, $users)));
    }
}
