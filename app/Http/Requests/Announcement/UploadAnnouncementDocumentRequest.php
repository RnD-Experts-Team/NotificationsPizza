<?php

namespace App\Http\Requests\Announcement;

use Illuminate\Foundation\Http\FormRequest;

class UploadAnnouncementDocumentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * No `mimes:` rule on purpose: it compares guessExtension(), which comes
     * back as "zip" (docx/xlsx) or nothing (doc/xls) for real Office files.
     * The type is decided from the content in
     * AnnouncementMediaService::uploadDocument() instead.
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'max:'.(int) config('services.announcements.max_document_kb', 25600)],
        ];
    }
}
