<?php

namespace App\Http\Requests\Announcement;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class VoteAnnouncementPollRequest extends FormRequest
{
    public function rules(): array
    {
        $pollId = $this->route('poll')->id;

        return [
            'option_ids' => ['required', 'array', 'min:1'],
            'option_ids.*' => [
                'integer',
                'distinct',
                Rule::exists('announcement_poll_options', 'id')->where('poll_id', $pollId),
            ],
        ];
    }
}
