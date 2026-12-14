<?php

namespace App\Http\Requests\Announcement\Concerns;

use App\Services\Announcement\AnnouncementMediaService;
use Illuminate\Contracts\Validation\Validator;

/**
 * Keeps `media_type` and `media_path` telling the same story. A video only
 * ever comes from our own chunked upload (never an external URL, which would
 * make every viewer's browser fetch it from somewhere else), and an uploaded
 * video file is never passed off as an image/GIF (or, in a comment, at all).
 */
trait ValidatesMediaKind
{
    protected function validateMediaKind(Validator $validator, bool $allowVideo = true): void
    {
        $path = $this->input('media_path');
        $type = $this->input('media_type');

        if (!is_string($path) || $path === '' || $validator->errors()->hasAny(['media_path', 'media_type'])) {
            return;
        }

        $isVideoFile = app(AnnouncementMediaService::class)->isVideoPath($path);

        if ($isVideoFile && !$allowVideo) {
            $validator->errors()->add('media_path', 'Video is not allowed here.');

            return;
        }

        if ($type === 'video' && !$isVideoFile) {
            $validator->errors()->add('media_type', 'A video must be a file uploaded through the video upload endpoint.');
        } elseif ($isVideoFile && is_string($type) && $type !== 'video') {
            $validator->errors()->add('media_type', 'This media_path is a video, so media_type must be "video".');
        }
    }
}
