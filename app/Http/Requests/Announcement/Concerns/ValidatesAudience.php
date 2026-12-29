<?php

namespace App\Http\Requests\Announcement\Concerns;

use App\Models\Announcement;
use App\Models\User;
use App\Models\UserStoreRole;
use Illuminate\Contracts\Validation\Validator;

/**
 * Who a post is for: `audience` "everyone" (default), "users" with
 * `recipient_user_ids` = the full list of picked people, or "roles" with
 * `recipient_roles` (+ optional `recipient_store_ids`, empty = all stores).
 * The post's author is added by the service unless `include_author` is
 * false (default true), so they never need to pick themselves.
 */
trait ValidatesAudience
{
    public const MAX_RECIPIENTS = 500;
    public const MAX_ROLES = 20;
    public const MAX_STORES = 200;

    protected function audienceRules(): array
    {
        return [
            'audience' => ['sometimes', 'string', 'in:everyone,users,roles'],
            'recipient_user_ids' => ['sometimes', 'array', 'max:'.self::MAX_RECIPIENTS],
            'recipient_user_ids.*' => ['integer', 'distinct'],
            'recipient_roles' => ['sometimes', 'array', 'max:'.self::MAX_ROLES],
            'recipient_roles.*' => ['string', 'max:100', 'distinct'],
            'recipient_store_ids' => ['sometimes', 'nullable', 'array', 'max:'.self::MAX_STORES],
            'recipient_store_ids.*' => ['string', 'max:50', 'distinct'],
            'include_author' => ['sometimes', 'boolean'],
        ];
    }

    /** `$existing`: the post being edited, null when creating. */
    protected function validateAudience(Validator $validator, ?Announcement $existing): void
    {
        $sentAudience = $this->hasAny(['audience', 'recipient_user_ids', 'recipient_roles', 'recipient_store_ids', 'include_author']);

        if ($existing?->source !== null && $sentAudience) {
            $validator->errors()->add('audience', 'This announcement is managed by Courses: its audience can\'t be changed here.');

            return;
        }

        $current = $existing?->audience ?? 'everyone';
        $audience = $this->input('audience', $current);

        // (Empty role fields next to another audience are ignored.)
        if ($audience === 'roles' || !empty($this->input('recipient_roles')) || !empty($this->input('recipient_store_ids'))) {
            $this->validateRoleAudience($validator, $audience, $current);

            return;
        }

        $ids = $this->input('recipient_user_ids');

        if ($audience !== 'users' && $this->has('recipient_user_ids') && $ids !== []) {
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

    private function validateRoleAudience(Validator $validator, string $audience, string $current): void
    {
        if ($audience !== 'roles') {
            $field = $this->has('recipient_roles') ? 'recipient_roles' : 'recipient_store_ids';
            $validator->errors()->add($field, "{$field} is only used with audience \"roles\".");

            return;
        }

        if ($this->has('recipient_user_ids') && $this->input('recipient_user_ids') !== []) {
            $validator->errors()->add('recipient_user_ids', 'recipient_user_ids is only used with audience "users".');

            return;
        }

        // Picking "roles" needs the roles, unless the post already has them.
        $roles = $this->input('recipient_roles');
        $needsRoles = $current !== 'roles' || $this->has('recipient_roles');

        if ($needsRoles && (!is_array($roles) || $roles === [])) {
            $validator->errors()->add('recipient_roles', 'Pick at least one role.');

            return;
        }

        if (!is_array($roles) || $roles === [] || $validator->errors()->has('recipient_roles.*')) {
            return;
        }

        $known = UserStoreRole::query()->where('active', true)->whereIn('role_name', $roles)->distinct()->pluck('role_name')->all();
        $unknown = array_values(array_diff($roles, $known));

        if ($unknown !== []) {
            $validator->errors()->add('recipient_roles', 'Nobody has these roles: '.implode(', ', $unknown).'.');
        }
    }
}
