<?php

namespace App\Http\Requests\Announcement;

use Illuminate\Foundation\Http\FormRequest;

/** One post ("this one") or the whole popup ("all"): `announcement_ids`. */
class SnoozeAnnouncementsRequest extends FormRequest
{
    public const MAX_IDS = 100;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'announcement_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_IDS],
            'announcement_ids.*' => ['integer', 'distinct'],
        ];
    }
}
