<?php

namespace App\Services\Announcement;

use App\Models\Announcement;
use Illuminate\Validation\ValidationException;

/**
 * A post's questions and polls as one ordered list (`items`): the order is
 * the order on screen (`position`, shared by both tables). Saving replaces
 * the list: an item with its `id` is edited (answers / votes kept), one
 * without is new, one left out is deleted with its answers / votes.
 */
class AnnouncementItemService
{
    public function __construct(
        private readonly AnnouncementQuestionService $questions,
        private readonly AnnouncementPollService $polls,
    ) {
    }

    /** Eager loads that let present() build every post in a list without a query per post. */
    public static function eagerLoadsFor(int $userId): array
    {
        return AnnouncementQuestionService::eagerLoadsFor($userId) + AnnouncementPollService::eagerLoadsFor($userId);
    }

    /** Called inside the announcement's own transaction; null or [] removes them all. */
    public function sync(Announcement $announcement, ?array $items): void
    {
        $items = array_values($items ?? []);
        $existing = [
            'question' => $announcement->questions()->get()->keyBy('id'),
            'poll' => $announcement->polls()->get()->keyBy('id'),
        ];
        $kept = ['question' => [], 'poll' => []];

        foreach ($items as $i => $item) {
            $id = isset($item['id']) ? (int) $item['id'] : null;

            if ($id !== null && !$existing[$item['type']]->has($id)) {
                throw ValidationException::withMessages([
                    "items.{$i}.id" => "This {$item['type']} isn't on this announcement.",
                ]);
            }

            if ($id !== null) {
                $kept[$item['type']][] = $id;
            }
        }

        foreach ($existing as $type => $rows) {
            $rows->except($kept[$type])->each->delete();
        }

        foreach ($items as $position => $item) {
            $id = isset($item['id']) ? (int) $item['id'] : null;
            $current = $id !== null ? $existing[$item['type']]->get($id) : null;

            $item['type'] === 'question'
                ? $this->questions->saveOne($announcement, $current, $item, $position)
                : $this->polls->saveOne($announcement, $current, $item, $position, "items.{$position}");
        }
    }

    /**
     * The list as $userId sees it, in order: each `{ type, ...the question or
     * poll }`. $fullResults (admin views) adds every count.
     */
    public function present(Announcement $announcement, int $userId, bool $fullResults = false): array
    {
        $questions = $announcement->relationLoaded('questions') ? $announcement->questions : $announcement->questions()->get();
        $polls = $announcement->relationLoaded('polls') ? $announcement->polls : $announcement->polls()->get();

        return collect()
            ->concat($questions->map(fn ($q) => ['type' => 'question'] + $this->questions->present($q, $userId, $fullResults)))
            ->concat($polls->map(fn ($p) => ['type' => 'poll'] + $this->polls->present($p, $userId, $fullResults)))
            ->sortBy([['position', 'asc'], ['type', 'desc'], ['id', 'asc']])
            ->values()
            ->all();
    }
}
