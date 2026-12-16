<?php

namespace App\Rules;

use App\Models\AnnouncementAttachment;
use App\Services\Announcement\AnnouncementMediaService;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A newly uploaded document to attach: one of our own files
 * (announcements/documents/<uuid>/<name>.pdf|doc|docx|xls|xlsx|csv) that exists
 * and is not attached to any announcement yet — a file belongs to one row.
 */
class AttachmentDocumentPath implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $media = app(AnnouncementMediaService::class);

        if (!is_string($value) || !$media->isDocumentPath($value) || !$media->existsOnDisk($value)) {
            $fail('The :attribute must be the path of an uploaded document.');

            return;
        }

        if (AnnouncementAttachment::query()->where('path', $value)->exists()) {
            $fail('The :attribute is already attached to an announcement.');
        }
    }
}
