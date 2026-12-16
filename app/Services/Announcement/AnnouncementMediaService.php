<?php

namespace App\Services\Announcement;

use App\Models\Announcement;
use App\Models\AnnouncementComment;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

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
    private const DOCUMENT_PREFIX = 'announcements/documents';
    /** The only attachable documents: extension => mime type. */
    private const DOCUMENT_MIME_TYPES = [
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'csv' => 'text/csv',
    ];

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
     * Direct, single-request upload of a document to attach to a post (pdf,
     * word, excel). Stored at announcements/documents/<uuid>/<name>.<ext>:
     * the uuid keeps two files with the same name apart, and the readable
     * name keeps the public URL (and so a browser's default download name)
     * meaningful. `path` is what the frontend sends back inside `attachments`;
     * `name` is the original file name, shown to users.
     */
    public function uploadDocument(UploadedFile $file): array
    {
        $extension = $this->documentExtension($file);

        if ($extension === null) {
            throw ValidationException::withMessages([
                'file' => 'Unsupported document type. Use pdf, doc, docx, xls, xlsx or csv.',
            ]);
        }

        $clientName = trim($file->getClientOriginalName());
        $slug = mb_substr(Str::slug(pathinfo($clientName, PATHINFO_FILENAME)), 0, 100);
        $directory = self::DOCUMENT_PREFIX.'/'.Str::uuid()->toString();
        $relativePath = $directory.'/'.($slug !== '' ? $slug : 'file').'.'.$extension;

        Storage::disk(self::DISK)->putFileAs($directory, $file, basename($relativePath));

        return [
            'path' => $relativePath,
            'url' => $this->toUrl($relativePath),
            'name' => mb_substr($clientName !== '' ? $clientName : 'file.'.$extension, 0, 255),
        ] + $this->documentInfo($relativePath);
    }

    /**
     * The document type from the file's real content, never from the client's
     * file name (this folder is served as static files). Office files and CSV are the
     * catch: the content sniffer often reports docx/xlsx as a plain zip and
     * doc/xls as a generic OLE container, so those are told apart by what is
     * inside (zip) or by the client extension (OLE, which can only be doc or
     * xls here). Anything else is null.
     */
    private function documentExtension(UploadedFile $file): ?string
    {
        $mime = strtolower((string) $file->getMimeType());
        $extension = array_search($mime, self::DOCUMENT_MIME_TYPES, true);

        if ($extension !== false && $extension !== 'csv') {
            return $extension;
        }

        if (in_array($mime, ['application/zip', 'application/x-zip-compressed'], true)) {
            $zip = new ZipArchive();

            if ($zip->open((string) $file->getRealPath()) !== true) {
                return null;
            }

            $extension = match (true) {
                $zip->locateName('word/document.xml') !== false => 'docx',
                $zip->locateName('xl/workbook.xml') !== false => 'xlsx',
                default => null,
            };
            $zip->close();

            return $extension;
        }

        if (in_array($mime, ['application/x-ole-storage', 'application/cdfv2', 'application/vnd.ms-office'], true)) {
            $clientExtension = strtolower($file->getClientOriginalExtension());

            return in_array($clientExtension, ['doc', 'xls'], true) ? $clientExtension : null;
        }

        // A CSV is plain text to the sniffer (text/csv when it guesses well):
        // taken as csv only when the client also named it .csv. A script renamed
        // .csv sniffs as code, not text, and is refused above.
        if (in_array($mime, ['text/csv', 'text/plain', 'application/csv'], true)) {
            return strtolower($file->getClientOriginalExtension()) === 'csv' ? 'csv' : null;
        }

        return null;
    }

    /**
     * mime_type and size_bytes of a stored document, read from the file
     * itself (the mime type from the extension the upload was stored with):
     * never taken from what a client sends.
     */
    public function documentInfo(string $path): array
    {
        return [
            'mime_type' => self::DOCUMENT_MIME_TYPES[strtolower(pathinfo($path, PATHINFO_EXTENSION))],
            'size_bytes' => Storage::disk(self::DISK)->size($path),
        ];
    }

    /** One of our own uploaded documents: announcements/documents/<uuid>/<name>.<ext>. */
    public function isDocumentPath(string $value): bool
    {
        $extensions = implode('|', array_keys(self::DOCUMENT_MIME_TYPES));

        return (bool) preg_match(
            '#^'.preg_quote(self::DOCUMENT_PREFIX, '#').'/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/[a-z0-9-]{1,100}\.('.$extensions.')$#',
            $value
        );
    }

    /**
     * Deletes a stored attachment file together with its own uuid folder.
     * No-ops for anything that is not one of our document paths.
     */
    public function deleteDocument(?string $value): void
    {
        if (!$value || !$this->isDocumentPath($value)) {
            return;
        }

        Storage::disk(self::DISK)->deleteDirectory(dirname($value));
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
