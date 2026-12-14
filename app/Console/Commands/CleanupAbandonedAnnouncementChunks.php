<?php

namespace App\Console\Commands;

use App\Services\Announcement\AnnouncementVideoChunkUploadService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

#[Signature('app:cleanup-abandoned-announcement-chunks {--minutes=60 : Delete unfinished upload directories idle longer than this} {--finished-minutes=1440 : Delete finished uploads (and their video, if still attached to nothing) after this}')]
#[Description('Deletes leftover chunks/{uuid} directories from video uploads that were never finalized or reverted (closed tab, network drop), and finished videos that were never attached to an announcement or comment.')]
class CleanupAbandonedAnnouncementChunks extends Command
{
    private const CHUNKS_DIR = 'announcement-chunks/chunks';

    public function handle(AnnouncementVideoChunkUploadService $uploads): int
    {
        $disk = Storage::disk('local');
        $now = time();

        $deleted = 0;
        $finished = 0;

        foreach ($disk->directories(self::CHUNKS_DIR) as $directory) {
            $uuid = basename($directory);
            $meta = json_decode((string) $disk->get($directory.'/meta.json'), true);
            $isFinished = is_array($meta) && is_array($meta['result'] ?? null);

            $threshold = ((int) $this->option($isFinished ? 'finished-minutes' : 'minutes')) * 60;

            // Every chunk and every state change rewrites meta.json, so the
            // newest of it and the folder is when the upload was last touched.
            // (A folder's own time only moves when files are added or removed.)
            $realPath = $disk->path($directory);
            $touched = max(
                is_dir($realPath) ? (int) filemtime($realPath) : 0,
                is_file($realPath.'/meta.json') ? (int) filemtime($realPath.'/meta.json') : 0,
            );

            if ($touched === 0 || $now - $touched < $threshold) {
                continue;
            }

            // Skipped (picked up next run) when a request is working on it.
            if ($uploads->discardExpired($uuid, deleteUnattachedVideo: $isFinished)) {
                $deleted++;
                $finished += $isFinished ? 1 : 0;
            }
        }

        $this->info("Deleted {$deleted} abandoned upload director".($deleted === 1 ? 'y' : 'ies')." ({$finished} finished).");

        return self::SUCCESS;
    }
}
