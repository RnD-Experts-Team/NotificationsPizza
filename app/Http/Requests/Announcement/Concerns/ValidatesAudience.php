<?php

namespace App\Http\Requests\Announcement\Concerns;

use App\Models\Announcement;
use App\Models\User;
use Illuminate\Contracts\Validation\Validator;

/**
 * Who a post is for: `audience` "everyone" (default) or "users", with
 * `recipient_user_ids` = the full list of picked people. The post's author is
 * always added by the service, so they never need to pick themselves.
 */
trait ValidatesAudience
{
    public const MAX_RECIPIENTS = 500;

    protected function audienceRules(): array
    {
        return [
            'audience' => ['sometimes', 'string', 'in:everyone,users'],
            'recipient_user_ids' => ['sometimes', 'array', 'max:'.self::MAX_RECIPIENTS],
            'recipient_user_ids.*' => ['integer', 'distinct'],
        ];
    }

    /** `$existing`: the post being edited, null when creating. */
    protected function validateAudience(Validator $validator, ?Announcement $existing): void
    {
        $sentAudience = $this->has('audience') || $this->has('recipient_user_ids');

        if ($existing?->source !== null && $sentAudience) {
            $validator->errors()->add('audience', 'This announcement is managed by Courses: its audience can\'t be changed here.');

            return;
        }

        $current = $existing?->targeted ? 'users' : 'everyone';
        $audience = $this->input('audience', $current);
        $ids = $this->input('recipient_user_ids');

        if ($audience === 'everyone' && $this->has('recipient_user_ids') && $ids !== []) {
            $validator->errors()->add('recipient_user_ids', 'recipient_user_ids is only used with audience "users".');

            return;
        }

        // Picking "users" needs the list, unless the post already has one.
        $needsList = $audience === 'users' && ($current !== 'users' || $this->has('recipient_user_ids'));

        if ($needsList && (!is_array($ids) || $ids === [])) {
            $validator->errors()->add('recipient_user_ids', 'Pick at least one person.');

            return;
        }

        if (!is_array($ids) || $ids === [] || $validator->errors()->has('recipient_user_ids.*')) {
            return;
        }

        $ids = array_unique(array_map('intval', $ids));

        if (User::query()->whereIn('id', $ids)->count() !== count($ids)) {
            $validator->errors()->add('recipient_user_ids', 'One or more picked users do not exist.');
        }
    }
}
