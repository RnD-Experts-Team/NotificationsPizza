<?php

namespace App\Http\Requests\Announcement\Concerns;

use App\Rules\AttachmentDocumentPath;
use Illuminate\Validation\Rule;

/**
 * The optional `attachments` list, shared by the create and update requests.
 * Absent = no attachments (create) or unchanged (update); present = the
 * complete new list in display order. An item is either an existing
 * attachment of this announcement ({id, download_required}) or a new upload
 * ({path, name, download_required}).
 */
trait ValidatesAnnouncementAttachments
{
    /** @param int|null $announcementId null on create: there is nothing to keep yet. */
    protected function attachmentRules(?int $announcementId): array
    {
        return [
            'attachments' => ['sometimes', 'array'],
            'attachments.*' => ['array'],
            'attachments.*.id' => $announcementId === null
                ? ['prohibited']
                : [
                    'required_without:attachments.*.path', 'prohibits:attachments.*.path', 'integer', 'distinct',
                    Rule::exists('announcement_attachments', 'id')->where('announcement_id', $announcementId),
                ],
            'attachments.*.path' => [
                'required_without:attachments.*.id', 'string', 'max:255', 'distinct', new AttachmentDocumentPath(),
            ],
            'attachments.*.name' => ['required_with:attachments.*.path', 'string', 'max:255'],
            'attachments.*.download_required' => ['sometimes', 'boolean'],
        ];
    }
}
