<?php

namespace Tests\Feature\Announcement;

use App\Models\Announcement;
use App\Models\AnnouncementComment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/**
 * The chunked video upload and everything that attaches or removes the
 * finished file: bounds, retries, ownership, size/content checks, locking
 * results, cleanup, and the media_path rules.
 */
class AnnouncementVideoUploadHardeningTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    private const BASE = '/api/announcements/media/video/uploads';

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer();
        Storage::fake('public');
        Storage::fake('local');
    }

    /** A chunk whose first bytes look like an MP4 (ftyp box), padded to $length. */
    private function mp4(int $length = 16): string
    {
        return str_pad("\x00\x00\x00\x10ftypmp42", $length, 'x');
    }

    private function blob(string $bytes): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'chunk');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, 'blob', 'application/octet-stream', null, true);
    }

    private function init(int $chunks, int $size, string $name = 'promo.mp4')
    {
        return $this->postJson(self::BASE, [
            'total_chunks' => $chunks,
            'total_size' => $size,
            'original_filename' => $name,
        ], $this->headers());
    }

    private function chunk(string $uuid, int $index, string $bytes)
    {
        return $this->postJson(self::BASE."/{$uuid}/chunks/{$index}", ['chunk' => $this->blob($bytes)], $this->headers());
    }

    private function startUpload(int $chunks, int $size): string
    {
        return $this->init($chunks, $size)->assertCreated()->json('upload_uuid');
    }

    private function meta(string $uuid): array
    {
        return json_decode(Storage::disk('local')->get("announcement-chunks/chunks/{$uuid}/meta.json"), true);
    }

    public function test_init_tells_the_client_the_chunk_size_to_use(): void
    {
        $response = $this->init(1, 16)->assertCreated();

        $this->assertGreaterThan(0, $response->json('chunk_size'));
        $this->assertSame(1, $response->json('total_chunks'));
    }

    public function test_default_video_cap_is_two_gigabytes(): void
    {
        $config = require config_path('services.php');

        $this->assertSame(2 * 1024 ** 3, $config['announcements']['max_video_bytes']);
    }

    public function test_a_chunk_index_outside_the_declared_range_is_rejected(): void
    {
        $uuid = $this->startUpload(2, 20);

        $this->chunk($uuid, 2, $this->mp4(10))->assertUnprocessable()->assertJsonValidationErrors('chunk_index');
        $this->chunk($uuid, 99999, $this->mp4(10))->assertUnprocessable();
        // A negative or non-numeric index never reaches the controller.
        $this->postJson(self::BASE."/{$uuid}/chunks/-1", ['chunk' => $this->blob('x')], $this->headers())->assertNotFound();

        $this->assertSame([], $this->meta($uuid)['received']);
    }

    public function test_a_resent_chunk_does_not_count_twice(): void
    {
        $uuid = $this->startUpload(2, 20);

        $this->chunk($uuid, 0, $this->mp4(12))->assertStatus(202)->assertJson(['received' => 1]);
        $this->chunk($uuid, 0, $this->mp4(12))->assertStatus(202)->assertJson(['received' => 1, 'total' => 2]);

        $this->chunk($uuid, 1, str_repeat('y', 8))->assertCreated()->assertJson(['status' => 'complete']);
    }

    public function test_a_malformed_upload_id_never_reaches_the_service(): void
    {
        foreach (['..', '..%2F..%2Fetc', 'not-a-uuid', '12345'] as $bad) {
            $this->postJson(self::BASE."/{$bad}/chunks/0", ['chunk' => $this->blob('x')], $this->headers())->assertNotFound();
            $this->deleteJson(self::BASE."/{$bad}", [], $this->headers())->assertNotFound();
        }
    }

    public function test_chunks_merge_in_order_and_the_last_request_can_be_retried(): void
    {
        $first = $this->mp4(12);
        $uuid = $this->startUpload(3, 12 + 5 + 7);

        $this->chunk($uuid, 2, 'GGGGGGG')->assertStatus(202);
        $this->chunk($uuid, 0, $first)->assertStatus(202);
        $done = $this->chunk($uuid, 1, 'HHHHH')->assertCreated()->assertJson(['status' => 'complete', 'file_size' => 24]);

        $path = $done->json('media_path');
        $this->assertSame($first.'HHHHH'.'GGGGGGG', Storage::disk('public')->get($path));
        // The chunk files are gone, and no half-merged file is left in the public folder.
        $this->assertSame([], array_filter(
            Storage::disk('local')->files("announcement-chunks/chunks/{$uuid}"),
            fn ($f) => str_contains($f, 'chunk_') || str_contains($f, '.part'),
        ));
        $this->assertSame([$path], Storage::disk('public')->files('announcements/media'));

        // The reply to the last chunk got lost and the client sends it again:
        // same answer, no second merge, no error.
        $retry = $this->chunk($uuid, 1, 'HHHHH')->assertCreated();
        $this->assertSame($path, $retry->json('media_path'));
        $this->assertCount(1, Storage::disk('public')->files('announcements/media'));
    }

    public function test_a_declared_size_that_does_not_match_is_rejected_and_nothing_is_published(): void
    {
        $uuid = $this->startUpload(1, 30);

        $this->chunk($uuid, 0, $this->mp4(16))->assertUnprocessable()->assertJsonValidationErrors('total_size');

        $this->assertSame([], Storage::disk('public')->files('announcements/media'));
        $this->assertSame([], Storage::disk('local')->directories('announcement-chunks/chunks'));
    }

    public function test_more_bytes_than_declared_stop_the_upload_early(): void
    {
        $uuid = $this->startUpload(2, 20);

        $this->chunk($uuid, 0, $this->mp4(30))->assertUnprocessable()->assertJsonValidationErrors('chunk');

        $this->assertSame([], Storage::disk('local')->directories('announcement-chunks/chunks'));
    }

    public function test_a_renamed_non_video_is_rejected(): void
    {
        $uuid = $this->startUpload(1, 20);

        $this->chunk($uuid, 0, '<?php echo "hi"; ?> not a video')->assertUnprocessable()->assertJsonValidationErrors('chunk');
        $this->assertSame([], Storage::disk('public')->files('announcements/media'));

        // And a "webm" has to start like a WebM, not like an MP4.
        $webm = $this->init(1, 16, 'clip.webm')->assertCreated()->json('upload_uuid');
        $this->chunk($webm, 0, $this->mp4(16))->assertUnprocessable();

        $ok = $this->init(1, 16, 'clip.webm')->assertCreated()->json('upload_uuid');
        $this->chunk($ok, 0, str_pad("\x1A\x45\xDF\xA3", 16, 'x'))->assertCreated();
    }

    public function test_a_chunk_over_the_chunk_limit_is_rejected(): void
    {
        config(['services.announcements.max_video_chunk_bytes' => 4096]);

        $uuid = $this->startUpload(3, 9000);

        $this->chunk($uuid, 0, $this->mp4(5000))->assertUnprocessable();
        $this->chunk($uuid, 0, $this->mp4(4000))->assertStatus(202);
    }

    public function test_the_declared_chunk_count_must_be_possible_for_the_size(): void
    {
        config(['services.announcements.max_video_chunk_bytes' => 4096]);

        // 3 chunks of at most 4096 bytes cannot carry 100000 bytes.
        $this->init(3, 100000)->assertUnprocessable()->assertJsonValidationErrors('total_chunks');
        // More chunks than bytes is impossible too.
        $this->init(50, 10)->assertUnprocessable()->assertJsonValidationErrors('total_chunks');
    }

    public function test_an_upload_belongs_to_the_user_who_started_it(): void
    {
        $uuid = $this->startUpload(2, 20);

        // Pretend somebody else started it.
        $path = "announcement-chunks/chunks/{$uuid}/meta.json";
        $meta = $this->meta($uuid);
        $meta['user_id'] = 12345;
        Storage::disk('local')->put($path, json_encode($meta));

        $this->chunk($uuid, 0, $this->mp4(10))->assertUnprocessable()->assertJsonValidationErrors('upload_uuid');

        // Revert from the wrong user does nothing either.
        $this->deleteJson(self::BASE."/{$uuid}", [], $this->headers())->assertOk();
        $this->assertTrue(Storage::disk('local')->exists($path));
    }

    public function test_revert_removes_chunks_and_an_unattached_finished_video_but_not_an_attached_one(): void
    {
        $pending = $this->startUpload(2, 20);
        $this->chunk($pending, 0, $this->mp4(10))->assertStatus(202);
        $this->deleteJson(self::BASE."/{$pending}", [], $this->headers())->assertOk();
        $this->assertFalse(Storage::disk('local')->exists("announcement-chunks/chunks/{$pending}/meta.json"));

        $loose = $this->startUpload(1, 16);
        $loosePath = $this->chunk($loose, 0, $this->mp4(16))->assertCreated()->json('media_path');
        $this->deleteJson(self::BASE."/{$loose}", [], $this->headers())->assertOk();
        Storage::disk('public')->assertMissing($loosePath);

        $kept = $this->startUpload(1, 16);
        $keptPath = $this->chunk($kept, 0, $this->mp4(16))->assertCreated()->json('media_path');
        Announcement::create(['title' => 'A', 'body' => 'B', 'media_path' => $keptPath, 'media_type' => 'video']);
        $this->deleteJson(self::BASE."/{$kept}", [], $this->headers())->assertOk();
        Storage::disk('public')->assertExists($keptPath);
    }

    public function test_a_finished_video_attaches_to_an_announcement_as_video_only(): void
    {
        $uuid = $this->startUpload(1, 16);
        $path = $this->chunk($uuid, 0, $this->mp4(16))->assertCreated()->json('media_path');

        $base = ['title' => 'T', 'body' => 'B'];

        $this->postJson('/api/announcements', $base + ['media_path' => $path, 'media_type' => 'image'], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('media_type');

        $this->postJson('/api/announcements', $base + [
            'media_path' => $path, 'media_type' => 'video',
            'media_width' => 1280, 'media_height' => 720, 'media_duration_seconds' => 42,
        ], $this->headers())->assertCreated()->assertJson([
            'media_type' => 'video', 'media_width' => 1280, 'media_height' => 720, 'media_duration_seconds' => 42,
        ]);
    }

    public function test_media_path_must_be_one_of_our_uploads_or_an_external_url(): void
    {
        $base = ['title' => 'T', 'body' => 'B', 'media_type' => 'image'];
        $ghost = 'announcements/media/'.Str::uuid().'.png';

        foreach (['config/app.php', 'announcements/media/../../.env', 'announcements/media/other.png', $ghost, '/'.$ghost] as $bad) {
            $this->postJson('/api/announcements', $base + ['media_path' => $bad], $this->headers())
                ->assertUnprocessable()->assertJsonValidationErrors('media_path');
        }

        Storage::disk('public')->put($ghost, 'png');
        $this->postJson('/api/announcements', $base + ['media_path' => $ghost], $this->headers())->assertCreated();

        $this->postJson('/api/announcements', ['media_type' => 'gif', 'media_path' => 'https://media.giphy.com/a.gif'] + $base, $this->headers())
            ->assertCreated();
    }

    public function test_a_video_cannot_be_an_external_url_or_appear_in_a_comment(): void
    {
        $this->postJson('/api/announcements', [
            'title' => 'T', 'body' => 'B', 'media_type' => 'video', 'media_path' => 'https://example.com/v.mp4',
        ], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('media_type');

        $uuid = $this->startUpload(1, 16);
        $path = $this->chunk($uuid, 0, $this->mp4(16))->assertCreated()->json('media_path');
        $announcement = Announcement::create(['title' => 'A', 'body' => 'B']);

        $this->postJson("/api/announcements/{$announcement->id}/comments", [
            'media_path' => $path, 'media_type' => 'image',
        ], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('media_path');
    }

    public function test_a_file_still_used_elsewhere_is_not_deleted_and_foreign_paths_never_are(): void
    {
        $path = 'announcements/media/'.Str::uuid().'.mp4';
        Storage::disk('public')->put($path, 'video');

        $one = Announcement::create(['title' => 'A', 'body' => 'B', 'media_path' => $path, 'media_type' => 'video']);
        $two = Announcement::create(['title' => 'C', 'body' => 'D', 'media_path' => $path, 'media_type' => 'video']);

        $this->deleteJson("/api/announcements/{$one->id}", [], $this->headers())->assertOk();
        Storage::disk('public')->assertExists($path);

        $this->deleteJson("/api/announcements/{$two->id}", [], $this->headers())->assertOk();
        Storage::disk('public')->assertMissing($path);

        // A stored value that is not one of our upload names is never deleted.
        Storage::disk('public')->put('other/keep.txt', 'keep');
        $stray = Announcement::create(['title' => 'E', 'body' => 'F', 'media_path' => 'other/keep.txt', 'media_type' => 'image']);
        $this->deleteJson("/api/announcements/{$stray->id}", [], $this->headers())->assertOk();
        Storage::disk('public')->assertExists('other/keep.txt');
    }

    public function test_an_image_is_stored_under_an_extension_taken_from_its_content(): void
    {
        $response = $this->postJson('/api/announcements/media/image', [
            'media' => UploadedFile::fake()->image('shell.php'),
        ], $this->headers());

        if ($response->status() === 201) {
            $this->assertMatchesRegularExpression('/\.(png|jpg|jpeg|gif|webp)$/', $response->json('media_path'));
        } else {
            $response->assertUnprocessable();
        }
    }

    public function test_cleanup_removes_idle_uploads_and_old_unattached_finished_videos(): void
    {
        $idle = $this->startUpload(2, 20);
        $this->chunk($idle, 0, $this->mp4(10))->assertStatus(202);
        $fresh = $this->startUpload(2, 20);

        $loose = $this->startUpload(1, 16);
        $loosePath = $this->chunk($loose, 0, $this->mp4(16))->assertCreated()->json('media_path');
        $attached = $this->startUpload(1, 16);
        $attachedPath = $this->chunk($attached, 0, $this->mp4(16))->assertCreated()->json('media_path');
        AnnouncementComment::create(['announcement_id' => Announcement::create(['title' => 'A', 'body' => 'B'])->id, 'user_id' => 9, 'body' => 'x', 'media_path' => $attachedPath, 'media_type' => 'image']);

        $age = function (string $uuid, int $seconds) {
            $dir = Storage::disk('local')->path("announcement-chunks/chunks/{$uuid}");
            touch($dir.'/meta.json', time() - $seconds);
            touch($dir, time() - $seconds);
        };

        $age($idle, 2 * 3600);
        $age($loose, 2 * 3600);     // finished 2h ago: kept (grace is a day)
        $age($attached, 3 * 86400); // finished 3 days ago

        Artisan::call('app:cleanup-abandoned-announcement-chunks');

        $this->assertFalse(Storage::disk('local')->exists("announcement-chunks/chunks/{$idle}/meta.json"));
        $this->assertTrue(Storage::disk('local')->exists("announcement-chunks/chunks/{$fresh}/meta.json"));
        $this->assertTrue(Storage::disk('local')->exists("announcement-chunks/chunks/{$loose}/meta.json"));
        Storage::disk('public')->assertExists($loosePath);
        $this->assertFalse(Storage::disk('local')->exists("announcement-chunks/chunks/{$attached}/meta.json"));
        Storage::disk('public')->assertExists($attachedPath);

        $age($loose, 3 * 86400);
        Artisan::call('app:cleanup-abandoned-announcement-chunks');

        $this->assertFalse(Storage::disk('local')->exists("announcement-chunks/chunks/{$loose}/meta.json"));
        Storage::disk('public')->assertMissing($loosePath);
    }
}
