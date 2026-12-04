<?php

namespace App\Http\Requests\Announcement\Concerns;

use App\Models\User;
use Illuminate\Contracts\Validation\Validator;

/**
 * `mention_user_ids`: ids, not names — names aren't unique. How a mention is
 * written inside the text is the frontend's choice; the text is stored as-is.
 */
trait ValidatesMentions
{
    protected function mentionRules(): array
    {
        return [
            'mention_user_ids' => ['sometimes', 'array', 'max:'.(int) config('services.announcements.mentions.max_per_comment', 10)],
            'mention_user_ids.*' => ['integer', 'distinct'],
        ];
    }

    /** Every id must be a user the author is allowed to mention (see User::scopeMentionableBy). */
    protected function validateMentions(Validator $validator): void
    {
        $ids = array_unique(array_map('intval', (array) $this->input('mention_user_ids', [])));

        if ($ids === [] || $validator->errors()->has('mention_user_ids.*')) {
            return;
        }

        $found = User::query()->mentionableBy((int) $this->user()->id)->whereIn('id', $ids)->count();

        if ($found !== count($ids)) {
            $validator->errors()->add('mention_user_ids', 'One or more mentioned users do not exist or cannot be mentioned.');
        }
    }
}
