<?php

namespace App\Rules;

use App\Services\Announcement\AnnouncementMediaService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Accepts either a full absolute URL (http(s)://..., what an external GIF
 * provider's CDN link looks like) or the disk-relative path one of our own
 * uploads returned ("announcements/media/<uuid>.<ext>" — see
 * AnnouncementMediaService). A relative path must be exactly that shape and
 * must be a file that exists: the value ends up passed to
 * Storage::disk(...)->delete(), so a made-up path (another folder, a file
 * somebody else owns by guessing a name) is rejected here.
 */
class MediaUrl implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (!is_string($value) || $value === '' || strlen($value) > 255 || str_contains($value, '..')) {
            $fail('The :attribute must be a valid URL or storage path.');

            return;
        }

        if (preg_match('#^https?://\S+$#', $value)) {
            return;
        }

        $media = app(AnnouncementMediaService::class);

        if (!$media->isManagedPath($value) || !$media->existsOnDisk($value)) {
            $fail('The :attribute must be a valid URL or the path of an uploaded file.');
        }
    }
}
