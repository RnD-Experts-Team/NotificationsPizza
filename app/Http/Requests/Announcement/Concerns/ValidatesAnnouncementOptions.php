<?php

namespace App\Http\Requests\Announcement\Concerns;

use Illuminate\Contracts\Validation\Validator;

/**
 * The per-post `settings` and the optional `poll`, shared by the create and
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
     * The optional written question: `{ text, required? }`; null removes it
     * (with its answers). `required` defaults to true on a new question and
     * is left unchanged on edit when not sent.
     */
    protected function questionRules(): array
    {
        return [
            'question' => ['sometimes', 'nullable', 'array'],
            'question.text' => ['required_with:question', 'string', 'min:5', 'max:500'],
            'question.required' => ['sometimes', 'boolean'],
        ];
    }

    /** On update, `poll.options` may be left out to change only the poll's settings. */
    protected function pollRules(bool $optionsRequired): array
    {
        $maxOptions = (int) config('services.announcements.poll.max_options', 10);
        $maxLength = (int) config('services.announcements.poll.option_max_length', 200);

        return [
            'poll' => ['sometimes', 'nullable', 'array'],
            'poll.question' => [$optionsRequired ? 'required_with:poll' : 'sometimes', 'string', 'max:500'],
            'poll.options' => [$optionsRequired ? 'required_with:poll' : 'sometimes', 'array', 'min:2', 'max:'.$maxOptions],
            'poll.options.*' => ['required', 'string', 'max:'.$maxLength, 'distinct'],
            // max_choices: 1 = single choice, null = no limit.
            'poll.min_choices' => ['sometimes', 'integer', 'min:1'],
            'poll.max_choices' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'poll.show_results' => ['sometimes', 'boolean'],
            'poll.show_results_before_vote' => ['sometimes', 'boolean'],
            'poll.show_voters' => ['sometimes', 'boolean'],
            'poll.allow_vote_change' => ['sometimes', 'boolean'],
            'poll.closes_at' => ['sometimes', 'nullable', 'date', 'after:now'],
        ];
    }

    protected function validatePollChoices(Validator $validator): void
    {
        $poll = $this->input('poll');

        if (!is_array($poll)) {
            return;
        }

        $min = $poll['min_choices'] ?? null;
        $max = $poll['max_choices'] ?? null;
        $optionCount = is_array($poll['options'] ?? null) ? count($poll['options']) : null;

        if ($min !== null && $max !== null && (int) $min > (int) $max) {
            $validator->errors()->add('poll.min_choices', 'min_choices cannot be greater than max_choices.');
        }

        if ($optionCount !== null && $max !== null && (int) $max > $optionCount) {
            $validator->errors()->add('poll.max_choices', 'max_choices cannot be greater than the number of options.');
        }

        if ($optionCount !== null && $min !== null && (int) $min > $optionCount) {
            $validator->errors()->add('poll.min_choices', 'min_choices cannot be greater than the number of options.');
        }

        // "Before voting" only means something when results are shown at all.
        if (filter_var($poll['show_results_before_vote'] ?? false, FILTER_VALIDATE_BOOL)
            && array_key_exists('show_results', $poll)
            && !filter_var($poll['show_results'], FILTER_VALIDATE_BOOL)) {
            $validator->errors()->add('poll.show_results_before_vote', 'show_results_before_vote needs show_results to be true.');
        }
    }
}
