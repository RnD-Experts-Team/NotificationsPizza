<?php

namespace App\Http\Requests\Announcement\Concerns;

use App\Models\AnnouncementQuestion;
use Illuminate\Contracts\Validation\Validator;

/**
 * The per-post `settings` and the questions / polls (`items`), shared by the create and
 * update requests. Every key is optional: what isn't sent keeps its default
 * (create) or its current value (update).
 */
trait ValidatesAnnouncementOptions
{
    protected function settingsRules(): array
    {
        return [
            'settings' => ['sometimes', 'nullable', 'array'],
            'settings.comments_enabled' => ['sometimes', 'boolean'],
            'settings.likes_enabled' => ['sometimes', 'boolean'],
            'settings.mentions_enabled' => ['sometimes', 'boolean'],
            'settings.show_likes_count' => ['sometimes', 'boolean'],
            'settings.notify_enabled' => ['sometimes', 'boolean'],
            'settings.require_reading' => ['sometimes', 'boolean'],
            'settings.allow_snooze' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * The post's questions and polls: one ordered list, `items`, where the
     * order is the order on screen. Each is `{ type: "question" | "poll", ... }`.
     * On update the list replaces the old one: an item with its `id` is
     * edited (answers / votes kept), one without is new, one left out is
     * deleted. `items` left out = unchanged; null or [] = none.
     */
    protected function itemsRules(bool $isUpdate): array
    {
        $maxItems = max(1, (int) config('services.announcements.max_items', 10));
        $maxOptions = (int) config('services.announcements.poll.max_options', 10);
        $maxLength = (int) config('services.announcements.poll.option_max_length', 200);
        $question = 'exclude_unless:items.*.type,question';
        $poll = 'exclude_unless:items.*.type,poll';
        // A new poll needs its question and options; an existing one may send only what changes.
        $newPollNeeds = $isUpdate ? 'required_without:items.*.id' : 'required';

        return [
            'items' => ['sometimes', 'nullable', 'array', 'max:'.$maxItems],
            'items.*' => ['array'],
            'items.*.type' => ['required', 'string', 'in:question,poll'],
            'items.*.id' => $isUpdate ? ['sometimes', 'nullable', 'integer'] : ['prohibited'],
            'items.*.required' => ['sometimes', 'boolean'],

            'items.*.text' => [$question, 'required', 'string', 'min:5', 'max:500'],
            'items.*.show_answers' => [$question, 'sometimes', 'string', 'in:'.implode(',', AnnouncementQuestion::SHOW_ANSWERS)],
            'items.*.show_names' => [$question, 'sometimes', 'boolean'],

            'items.*.question' => [$poll, $newPollNeeds, 'string', 'max:500'],
            'items.*.options' => [$poll, $newPollNeeds, 'array', 'min:2', 'max:'.$maxOptions],
            'items.*.options.*' => [$poll, 'required', 'string', 'max:'.$maxLength],
            // max_choices: 1 = single choice, null = no limit.
            'items.*.min_choices' => [$poll, 'sometimes', 'integer', 'min:1'],
            'items.*.max_choices' => [$poll, 'sometimes', 'nullable', 'integer', 'min:1'],
            'items.*.show_results' => [$poll, 'sometimes', 'boolean'],
            'items.*.show_results_before_vote' => [$poll, 'sometimes', 'boolean'],
            'items.*.show_voters' => [$poll, 'sometimes', 'boolean'],
            'items.*.allow_vote_change' => [$poll, 'sometimes', 'boolean'],
            'items.*.closes_at' => [$poll, 'sometimes', 'nullable', 'date', 'after:now'],
        ];
    }

    protected function validateItems(Validator $validator): void
    {
        foreach (['question', 'poll'] as $old) {
            if ($this->has($old)) {
                $validator->errors()->add($old, "`{$old}` was replaced by `items`: send questions and polls as items: [{ type: \"question\", ... }, { type: \"poll\", ... }].");
            }
        }

        $items = $this->input('items');

        if (!is_array($items)) {
            return;
        }

        $seenIds = [];

        foreach (array_values($items) as $i => $item) {
            if (!is_array($item)) {
                continue;
            }

            $key = "items.{$i}";
            $type = $item['type'] ?? null;

            if (isset($item['id']) && is_scalar($item['id']) && in_array($type, ['question', 'poll'], true)) {
                if (isset($seenIds[$type][(int) $item['id']])) {
                    $validator->errors()->add("{$key}.id", "This {$type} is in the list twice.");
                }

                $seenIds[$type][(int) $item['id']] = true;
            }

            if ($type === 'poll') {
                $this->validatePollItem($validator, $item, $key);
            }
        }
    }

    private function validatePollItem(Validator $validator, array $poll, string $key): void
    {
        $min = $poll['min_choices'] ?? null;
        $max = $poll['max_choices'] ?? null;
        $options = is_array($poll['options'] ?? null) ? $poll['options'] : null;
        $optionCount = $options !== null ? count($options) : null;

        if ($options !== null) {
            $labels = array_map(fn ($o) => is_string($o) ? mb_strtolower(trim($o)) : $o, $options);

            if (count($labels) !== count(array_unique($labels, SORT_REGULAR))) {
                $validator->errors()->add("{$key}.options", 'Each answer must be different.');
            }
        }

        if (is_numeric($min) && is_numeric($max) && (int) $min > (int) $max) {
            $validator->errors()->add("{$key}.min_choices", 'min_choices cannot be greater than max_choices.');
        }

        if ($optionCount !== null && is_numeric($max) && (int) $max > $optionCount) {
            $validator->errors()->add("{$key}.max_choices", 'max_choices cannot be greater than the number of options.');
        }

        if ($optionCount !== null && is_numeric($min) && (int) $min > $optionCount) {
            $validator->errors()->add("{$key}.min_choices", 'min_choices cannot be greater than the number of options.');
        }

        // "Before voting" only means something when results are shown at all.
        if (filter_var($poll['show_results_before_vote'] ?? false, FILTER_VALIDATE_BOOL)
            && array_key_exists('show_results', $poll)
            && !filter_var($poll['show_results'], FILTER_VALIDATE_BOOL)) {
            $validator->errors()->add("{$key}.show_results_before_vote", 'show_results_before_vote needs show_results to be true.');
        }
    }
}
