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

class StoreAnnouncementRequest extends FormRequest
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
            'type' => ['nullable', 'string', 'max:50'],
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string'],
            'version' => ['nullable', 'string', 'max:50'],
            // A button: a path inside the app (not //host or /\host) or an https link.
            'action_label' => ['nullable', 'string', 'max:80'],
            'action_url' => ['nullable', 'string', 'max:500', 'regex:'.Announcement::ACTION_URL_REGEX],
            'is_active' => ['nullable', 'boolean'],
            'is_pinned' => ['nullable', 'boolean'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'media_path' => ['nullable', 'string', 'max:255', new MediaUrl()],
            'media_type' => ['nullable', 'string', 'in:image,gif,video'],
            'media_poster_path' => ['nullable', 'string', 'max:255', new MediaPosterPath()],
            'media_width' => ['nullable', 'integer', 'min:1'],
            'media_height' => ['nullable', 'integer', 'min:1'],
            'media_duration_seconds' => ['nullable', 'integer', 'min:0'],
            'color_start' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'color_end' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ], $this->settingsRules(), $this->attachmentRules(null), $this->pollRules(optionsRequired: true), $this->questionRules(), $this->mentionRules(), $this->audienceRules());
    }

    /**
     * A single color (color_start only) means "solid color"; two colors
     * means "gradient". color_end without color_start has no meaning, so
     * it's rejected explicitly rather than silently ignored.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $this->validatePollChoices($validator);
            $this->validateMentions($validator);
            $this->validateAudience($validator, null);
            $this->validateMediaKind($validator);
            $this->validatePosterKind($validator);

            if ($this->filled('color_end') && !$this->filled('color_start')) {
                $validator->errors()->add('color_end', 'color_end requires color_start to also be set.');
            }
        });
    }
}