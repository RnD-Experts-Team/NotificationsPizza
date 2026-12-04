<?php

namespace App\Models\Concerns;

use App\Models\AnnouncementMention;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

trait Mentionable
{
    /**
     * Polymorphic rows have no FK to cascade on. No return value: a
     * non-null return from a `deleting` listener stops the listeners after it.
     */
    public static function bootMentionable(): void
    {
        static::deleting(function ($model): void {
            $model->mentions()->delete();
        });
    }

    public function mentions(): MorphMany
    {
        return $this->morphMany(AnnouncementMention::class, 'mentionable');
    }

    public function mentionedUsers(): MorphToMany
    {
        return $this->morphToMany(User::class, 'mentionable', 'announcement_mentions');
    }

    /**
     * Records mentions of $userIds by $authorId and returns the ids actually
     * mentioned: duplicates and the author themselves are dropped.
     *
     * @param  array<int|string>  $userIds
     * @return array<int>
     */
    public function addMentions(array $userIds, int $authorId): array
    {
        $ids = collect($userIds)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->reject(fn (int $id) => $id === $authorId)
            ->values()
            ->all();

        foreach ($ids as $id) {
            $this->mentions()->firstOrCreate(['user_id' => $id], ['mentioned_by' => $authorId]);
        }

        return $ids;
    }

    /**
     * Makes the mentions exactly $userIds (for an edited text): people no
     * longer listed are removed. Returns only the NEWLY mentioned ids, so an
     * edit doesn't notify people who were already mentioned.
     *
     * @param  array<int|string>  $userIds
     * @return array<int>
     */
    public function syncMentions(array $userIds, int $authorId): array
    {
        $existing = $this->mentions()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $wanted = collect($userIds)->map(fn ($id) => (int) $id)->unique()->reject(fn (int $id) => $id === $authorId)->values()->all();

        $this->mentions()->whereNotIn('user_id', $wanted)->delete();

        return $this->addMentions(array_values(array_diff($wanted, $existing)), $authorId);
    }

    /** `mentions: [{id, name}]` in the JSON instead of the raw relation with its pivot. */
    public function exposeMentions(): static
    {
        $users = $this->relationLoaded('mentionedUsers') ? $this->mentionedUsers : $this->mentionedUsers()->get(['users.id', 'users.name']);

        $this->setAttribute('mentions', $users->map->only(['id', 'name'])->values()->all());
        $this->makeHidden('mentionedUsers');

        return $this;
    }
}
