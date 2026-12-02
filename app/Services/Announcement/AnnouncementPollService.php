<?php

namespace App\Services\Announcement;

use App\Models\Announcement;
use App\Models\AnnouncementPoll;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AnnouncementPollService
{
    private const SETTING_KEYS = [
        'question',
        'allow_multiple',
        'min_choices',
        'max_choices',
        'results_visibility',
        'show_voters',
        'allow_vote_change',
        'allow_vote_retract',
        'closes_at',
    ];

    /**
     * Eager loads that let present() build every poll in a list without a
     * query per announcement. `myVotes` is loaded for $userId only.
     */
    public static function eagerLoadsFor(int $userId): array
    {
        return [
            'poll' => fn ($q) => $q->withCount(['votes as total_voters' => fn ($v) => $v->select(DB::raw('count(distinct user_id)'))]),
            'poll.options' => fn ($q) => $q->withCount('votes'),
            'poll.myVotes' => fn ($q) => $q->where('user_id', $userId),
        ];
    }

    /**
     * Creates, updates or (with $data === null) removes the announcement's
     * poll. Called inside the announcement's own transaction.
     */
    public function save(Announcement $announcement, ?array $data): void
    {
        $poll = $announcement->poll()->first();

        if ($data === null) {
            $poll?->delete();

            return;
        }

        $fields = array_intersect_key($data, array_flip(self::SETTING_KEYS));

        if ($poll === null) {
            if (empty($data['question']) || empty($data['options'])) {
                throw ValidationException::withMessages([
                    'poll.options' => 'A new poll needs a question and at least 2 options.',
                ]);
            }

            $poll = $announcement->poll()->create($fields);
            $this->replaceOptions($poll, $data['options']);
        } else {
            // Single choice stored max_choices = 1; switching to multiple
            // without a new limit means "no limit", not "still one".
            if (($data['allow_multiple'] ?? false) && !$poll->allow_multiple && !array_key_exists('max_choices', $data)) {
                $fields['max_choices'] = null;
            }

            $poll->update($fields);

            if (array_key_exists('options', $data) && $data['options'] !== $poll->options()->pluck('label')->all()) {
                // Changing answers after votes would silently move people's
                // votes to different text.
                if ($poll->votes()->exists()) {
                    throw ValidationException::withMessages([
                        'poll.options' => 'The answers cannot change once people have voted.',
                    ]);
                }

                $this->replaceOptions($poll, $data['options']);
            }
        }

        $this->normalizeChoiceLimits($poll);
    }

    /** Replaces the user's whole vote with $optionIds — safe to resend. */
    public function vote(AnnouncementPoll $poll, int $userId, array $optionIds): void
    {
        $this->assertOpen($poll);

        $optionIds = collect($optionIds)->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        $count = count($optionIds);

        if (!$poll->allow_multiple && $count !== 1) {
            throw ValidationException::withMessages(['option_ids' => 'This poll allows exactly one choice.']);
        }

        if ($poll->allow_multiple && ($count < $poll->min_choices || ($poll->max_choices !== null && $count > $poll->max_choices))) {
            $range = $poll->max_choices !== null
                ? "between {$poll->min_choices} and {$poll->max_choices}"
                : "at least {$poll->min_choices}";

            throw ValidationException::withMessages(['option_ids' => "Pick {$range} options."]);
        }

        DB::transaction(function () use ($poll, $userId, $optionIds) {
            $current = $poll->votes()
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->pluck('option_id')
                ->map(fn ($id) => (int) $id)
                ->sort()
                ->values()
                ->all();

            if ($current === $optionIds) {
                return;
            }

            if ($current !== [] && !$poll->allow_vote_change) {
                throw ValidationException::withMessages(['option_ids' => 'Votes on this poll cannot be changed.']);
            }

            $poll->votes()->where('user_id', $userId)->delete();

            foreach ($optionIds as $optionId) {
                $poll->votes()->create(['option_id' => $optionId, 'user_id' => $userId]);
            }
        });
    }

    public function retract(AnnouncementPoll $poll, int $userId): void
    {
        $this->assertOpen($poll);

        if (!$poll->allow_vote_retract) {
            throw ValidationException::withMessages(['option_ids' => 'Votes on this poll cannot be removed.']);
        }

        $poll->votes()->where('user_id', $userId)->delete();
    }

    /**
     * The poll as $userId may see it. Counts are left out (null) — not just
     * flagged — when the poll's results_visibility says this user can't see
     * them yet, so a client can't read them off the API. $fullResults is
     * for admin views.
     */
    public function present(AnnouncementPoll $poll, int $userId, bool $fullResults = false): array
    {
        $myVotes = $poll->relationLoaded('myVotes')
            ? $poll->myVotes
            : $poll->myVotes()->where('user_id', $userId)->get();

        $options = $poll->relationLoaded('options') && $poll->options->every(fn ($o) => isset($o->votes_count))
            ? $poll->options
            : $poll->options()->withCount('votes')->get();

        $myOptionIds = $myVotes->pluck('option_id')->map(fn ($id) => (int) $id)->values()->all();
        $canSee = $fullResults || $poll->canSeeResults($myOptionIds !== []);
        $totalVoters = $poll->total_voters ?? $poll->votes()->distinct()->count('user_id');

        return [
            'id' => $poll->id,
            'question' => $poll->question,
            'allow_multiple' => $poll->allow_multiple,
            'min_choices' => $poll->min_choices,
            'max_choices' => $poll->max_choices,
            'results_visibility' => $poll->results_visibility->value,
            'show_voters' => $poll->show_voters,
            'allow_vote_change' => $poll->allow_vote_change,
            'allow_vote_retract' => $poll->allow_vote_retract,
            'closes_at' => $poll->closes_at?->toIso8601String(),
            'is_closed' => $poll->isClosed(),
            'can_see_results' => $canSee,
            'total_voters' => $canSee ? (int) $totalVoters : null,
            'my_option_ids' => $myOptionIds,
            'options' => $options->map(fn ($option) => [
                'id' => $option->id,
                'label' => $option->label,
                'position' => $option->position,
                'votes_count' => $canSee ? (int) $option->votes_count : null,
            ])->values()->all(),
        ];
    }

    private function assertOpen(AnnouncementPoll $poll): void
    {
        if ($poll->isClosed()) {
            throw ValidationException::withMessages(['option_ids' => 'This poll is closed.']);
        }

        if (!$poll->announcement->isLive()) {
            throw ValidationException::withMessages(['option_ids' => 'This announcement is not active.']);
        }
    }

    private function replaceOptions(AnnouncementPoll $poll, array $labels): void
    {
        $poll->options()->delete();

        foreach (array_values($labels) as $position => $label) {
            $poll->options()->create(['label' => $label, 'position' => $position]);
        }
    }

    /**
     * Single choice is always exactly one pick. For multiple choice the
     * limits are checked against the final option count here too, since a
     * partial update may change one side without the other.
     */
    private function normalizeChoiceLimits(AnnouncementPoll $poll): void
    {
        if (!$poll->allow_multiple) {
            $poll->update(['min_choices' => 1, 'max_choices' => 1]);

            return;
        }

        $optionCount = $poll->options()->count();
        $min = $poll->min_choices ?? 1;
        $max = $poll->max_choices;

        if ($min > $optionCount || ($max !== null && ($max < $min || $max > $optionCount))) {
            throw ValidationException::withMessages([
                'poll.max_choices' => "min_choices/max_choices must fit within the {$optionCount} options.",
            ]);
        }
    }
}
