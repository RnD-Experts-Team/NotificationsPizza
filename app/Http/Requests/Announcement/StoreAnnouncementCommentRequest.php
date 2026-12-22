<?php

namespace App\Http\Requests\Announcement;

use App\Http\Requests\Announcement\Concerns\ValidatesMediaKind;
use App\Http\Requests\Announcement\Concerns\ValidatesMentions;
use App\Rules\MediaUrl;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class StoreAnnouncementCommentRequest extends FormRequest
{
    use ValidatesMediaKind;
    use ValidatesMentions;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return array_merge([
            'body' => ['nullable', 'string', 'max:'.(int) config('services.announcements.comment_max_length', 2000)],
            'media_path' => ['nullable', 'string', 'max:255', new MediaUrl()],
            // No video in comments — the manager only asked for image/GIF here,
            // unlike the announcement itself which also allows video.
            'media_type' => ['nullable', 'string', 'in:image,gif', 'required_with:media_path'],
            // A reply: the comment it answers, on the same announcement (checked by the service).
            'parent_id' => ['nullable', 'integer', 'min:1'],
        ], $this->mentionRules());
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            if (!$this->filled('body') && !$this->filled('media_path')) {
                $validator->errors()->add('body', 'A comment needs either text or media.');
            }

            $this->validateMentions($validator);
            $this->validateMediaKind($validator, allowVideo: false);
        });
    }
}
