<?php

namespace App\Rules;

use App\Services\Announcement\AnnouncementMediaService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A video's cover photo: one of our own uploaded pictures
 * (announcements/media/<uuid>.jpg|jpeg|png|webp) that exists. Never an
 * external URL and never a video — it is shown as the <video poster>.
 */
class MediaPosterPath implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $media = app(AnnouncementMediaService::class);

        if (!is_string($value) || !$media->isImagePath($value) || !$media->existsOnDisk($value)) {
            $fail('The :attribute must be the path of an uploaded picture.');
        }
    }
}
