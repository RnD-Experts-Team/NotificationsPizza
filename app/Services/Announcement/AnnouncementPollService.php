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
        'required',
        'min_choices',
        'max_choices',
        'show_results',
        'show_results_before_vote',
        'show_voters',
        'allow_vote_change',
        'closes_at',
    ];

    /**
     * Eager loads that let present() build every poll in a list without a
     * query per announcement. `myVotes` is loaded for $userId only.
     */
    public static function eagerLoadsFor(int $userId): array
    {
        return [
            'polls' => fn ($q) => $q->withCount(['votes as total_voters' => fn ($v) => $v->select(DB::raw('count(distinct user_id)'))]),
            'polls.options' => fn ($q) => $q->withCount('votes'),
            'polls.myVotes' => fn ($q) => $q->where('user_id', $userId),
        ];
    }

    /**
     * Creates or edits one poll at $position (see AnnouncementItemService).
     * $key is where its errors go (items.N). Called inside the announcement's
     * own transaction.
     */
    public function saveOne(Announcement $announcement, ?AnnouncementPoll $poll, array $data, int $position, string $key): AnnouncementPoll
    {
        $fields = array_intersect_key($data, array_flip(self::SETTING_KEYS)) + ['position' => $position];

        if ($poll === null) {
            if (empty($data['question']) || empty($data['options'])) {
                throw ValidationException::withMessages([
                    "{$key}.options" => 'A new poll needs a question and at least 2 options.',
                ]);
            }

            $poll = $announcement->polls()->create($fields);
            $this->replaceOptions($poll, $data['options']);
        } else {
            $poll->update($fields);

            if (array_key_exists('options', $data) && array_values($data['options']) !== $poll->options()->pluck('label')->all()) {
                // Changing answers after votes would silently move people's
                // votes to different text.
                if ($poll->votes()->exists()) {
                    throw ValidationException::withMessages([
                        "{$key}.options" => 'The answers cannot change once people have voted.',
                    ]);
                }

                $this->replaceOptions($poll, $data['options']);
            }
        }

        $this->assertChoiceLimits($poll, $key);

        return $poll;
    }

    /** Replaces the user's whole vote with $optionIds — safe to resend. */
    public function vote(AnnouncementPoll $poll, int $userId, array $optionIds): void
    {
        $this->assertOpen($poll);

        $optionIds = collect($optionIds)->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        $count = count($optionIds);
        $min = $poll->min_choices;
        $max = $poll->max_choices;

        if ($count < $min || ($max !== null && $count > $max)) {
            $message = match (true) {
                $max === 1 => 'This poll allows exactly one choice.',
                $max === null => "Pick at least {$min} options.",
                $min === $max => "Pick exactly {$min} options.",
                default => "Pick between {$min} and {$max} options.",
            };

            throw ValidationException::withMessages(['option_ids' => $message]);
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

        if (!$poll->allow_vote_change) {
            throw ValidationException::withMessages(['option_ids' => 'Votes on this poll cannot be removed.']);
        }

        $poll->votes()->where('user_id', $userId)->delete();
    }

    /**
     * The poll as $userId may see it. Counts are left out (null) — not just
     * flagged — when the poll's show_results flags say this user can't see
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
            'position' => (int) $poll->position,
            'question' => $poll->question,
            'required' => (bool) ($poll->required ?? true),
            'allow_multiple' => $poll->allowsMultiple(),
            'min_choices' => $poll->min_choices,
            'max_choices' => $poll->max_choices,
            'show_results' => $poll->show_results,
            'show_results_before_vote' => $poll->show_results_before_vote,
            'show_voters' => $poll->show_voters,
            'allow_vote_change' => $poll->allow_vote_change,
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
     * Checked against the final option count, since a partial update may
     * change one side without the other.
     */
    private function assertChoiceLimits(AnnouncementPoll $poll, string $key): void
    {
        $poll->refresh(); // picks up column defaults (max_choices = 1) on a new poll

        $optionCount = $poll->options()->count();
        $min = $poll->min_choices ?? 1;
        $max = $poll->max_choices;

        if ($min > $optionCount || ($max !== null && ($max < $min || $max > $optionCount))) {
            throw ValidationException::withMessages([
                "{$key}.max_choices" => "min_choices/max_choices must fit within the {$optionCount} options.",
            ]);
        }
    }
}
