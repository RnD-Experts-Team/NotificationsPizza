<?php

namespace App\Services\Announcement;

use App\Models\Announcement;
use App\Models\AnnouncementComment;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Uses the existing 'public' disk rather than a dedicated one — no new
 * filesystem config needed, just a subfolder within it.
 */
class AnnouncementMediaService
{
    private const DISK = 'public';
    private const PREFIX = 'announcements/media';
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
    private const VIDEO_EXTENSIONS = ['mp4', 'mov', 'webm'];

    /**
     * Direct, single-request upload for a self-made image or GIF (small
     * files only). GIFs picked from the provider library go through
     * GifProviderService instead and never touch this method.
     *
     * Returns both the relative `media_path` (what the frontend must send
     * back when creating/updating the announcement or comment) and a
     * `media_url` (for immediate preview only — never resubmitted as-is).
     */
    public function uploadImage(UploadedFile $file): array
    {
        // The extension comes from the file's real content, never from the
        // client's file name: this folder is served as static files.
        $extension = strtolower((string) $file->guessExtension());

        if (!in_array($extension, self::IMAGE_EXTENSIONS, true)) {
            throw ValidationException::withMessages([
                'media' => 'Unsupported image type.',
            ]);
        }

        $filename = Str::uuid()->toString().'.'.$extension;
        $relativePath = self::PREFIX.'/'.$filename;

        Storage::disk(self::DISK)->putFileAs(self::PREFIX, $file, $filename);

        return [
            'media_path' => $relativePath,
            'media_url' => $this->toUrl($relativePath),
            'media_type' => $file->getMimeType() === 'image/gif' ? 'gif' : 'image',
        ];
    }

    /**
     * Builds the public URL from config directly rather than via
     * Storage::disk(...)->url() — Storage::fake() swaps the disk's URL
     * generator too, which would make this unreliable in tests. Using
     * config keeps it identical in both environments.
     */
    public function toUrl(string $relativePath): string
    {
        return rtrim((string) config('filesystems.disks.'.self::DISK.'.url'), '/').'/'.ltrim($relativePath, '/');
    }

    /**
     * Whether a stored value is a file this service wrote itself:
     * announcements/media/<uuid>.<ext>. Anything else (another folder, a
     * made-up name) is never treated as ours — so it is neither accepted as
     * a new attachment nor ever deleted.
     */
    public function isManagedPath(string $value): bool
    {
        $extensions = implode('|', array_merge(self::IMAGE_EXTENSIONS, self::VIDEO_EXTENSIONS));

        return (bool) preg_match(
            '#^'.preg_quote(self::PREFIX, '#').'/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.('.$extensions.')$#i',
            $value
        );
    }

    public function isVideoPath(string $value): bool
    {
        return $this->isManagedPath($value)
            && in_array(strtolower(pathinfo($value, PATHINFO_EXTENSION)), self::VIDEO_EXTENSIONS, true);
    }

    /** One of our own uploaded pictures (a video cover photo must be one). */
    public function isImagePath(string $value): bool
    {
        return $this->isManagedPath($value)
            && in_array(strtolower(pathinfo($value, PATHINFO_EXTENSION)), self::IMAGE_EXTENSIONS, true);
    }

    public function existsOnDisk(string $value): bool
    {
        return Storage::disk(self::DISK)->exists($value);
    }

    public function isExternal(string $value): bool
    {
        return (bool) preg_match('#^https?://#', $value);
    }

    /**
     * What gets rendered to the frontend: an external GIF-provider URL is
     * already absolute and passed through unchanged; our own upload is
     * stored as a disk-relative path and turned into a real URL on the fly,
     * so moving the app to a new host/APP_URL never invalidates a value
     * that was already saved (unlike storing the absolute URL itself).
     */
    public function toPublicUrl(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->isExternal($value) ? $value : $this->toUrl($value);
    }

    /**
     * Deletes a previously stored announcement media file given its stored
     * path value. No-ops for an external GIF-provider URL, which this
     * project never downloads or owns, for any value that is not one of our
     * own upload names, and while another announcement or comment still
     * points at the same file.
     */
    public function deleteByPath(?string $value): void
    {
        if (!$value || $this->isExternal($value) || !$this->isManagedPath($value)) {
            return;
        }

        if (Announcement::query()->where('media_path', $value)->exists()
            || Announcement::query()->where('media_poster_path', $value)->exists()
            || AnnouncementComment::query()->where('media_path', $value)->exists()) {
            return;
        }

        Storage::disk(self::DISK)->delete($value);
    }
}
