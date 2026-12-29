<?php

namespace App\Http\Requests\Announcement;

use App\Http\Requests\Announcement\Concerns\ValidatesAnnouncementAttachments;
use App\Http\Requests\Announcement\Concerns\ValidatesAnnouncementOptions;
use App\Http\Requests\Announcement\Concerns\ValidatesAudience;
use App\Http\Requests\Announcement\Concerns\ValidatesMediaKind;
use App\Http\Requests\Announcement\Concerns\ValidatesMentions;
use App\Models\Announcement;
use App\Rules\MediaPosterPath;
use App\Rules\MediaUrl;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class UpdateAnnouncementRequest extends FormRequest
{
    use ValidatesAnnouncementAttachments;
    use ValidatesAnnouncementOptions;
    use ValidatesAudience;
    use ValidatesMediaKind;
    use ValidatesMentions;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return array_merge([
            'type' => ['sometimes', 'nullable', 'string', 'max:50'],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'body' => ['sometimes', 'required', 'string'],
            'version' => ['sometimes', 'nullable', 'string', 'max:50'],
            // A button: a path inside the app (not //host or /\host) or an https link.
            'action_label' => ['sometimes', 'nullable', 'string', 'max:80'],
            'action_url' => ['sometimes', 'nullable', 'string', 'max:500', 'regex:'.Announcement::ACTION_URL_REGEX],
            'is_active' => ['sometimes', 'boolean'],
            'is_pinned' => ['sometimes', 'boolean'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:starts_at'],
            'media_path' => ['sometimes', 'nullable', 'string', 'max:255', new MediaUrl()],
            'media_type' => ['sometimes', 'nullable', 'string', 'in:image,gif,video'],
            'media_poster_path' => ['sometimes', 'nullable', 'string', 'max:255', new MediaPosterPath()],
            'media_width' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'media_height' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'media_duration_seconds' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'color_start' => ['sometimes', 'nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'color_end' => ['sometimes', 'nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ], $this->settingsRules(), $this->attachmentRules($this->route('announcement')?->id), $this->pollRules(optionsRequired: false), $this->questionRules(), $this->mentionRules(), $this->audienceRules());
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $this->validatePollChoices($validator);
            $this->validateMentions($validator);
            $this->validateAudience($validator, $this->route('announcement'));
            $this->validateMediaKind($validator);
            $this->validatePosterKind($validator, $this->route('announcement')?->media_type);

            if ($this->filled('color_end') && !$this->filled('color_start')) {
                $validator->errors()->add('color_end', 'color_end requires color_start to also be set.');
            }
        });
    }
}