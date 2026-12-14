<?php

namespace Tests\Feature\Announcement;

use App\Models\Announcement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;

/** A video's cover photo (media_poster_path / media_poster_url). */
class AnnouncementVideoPosterTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeAuthServer();
        Storage::fake('public');
    }

    private function file(string $ext): string
    {
        $path = 'announcements/media/'.Str::uuid().'.'.$ext;
        Storage::disk('public')->put($path, 'x');

        return $path;
    }

    private function video(array $extra = []): array
    {
        return ['title' => 'T', 'body' => 'B', 'media_path' => $this->file('mp4'), 'media_type' => 'video'] + $extra;
    }

    public function test_a_video_is_created_with_its_cover_photo(): void
    {
        $poster = $this->file('jpg');

        $response = $this->postJson('/api/announcements', $this->video(['media_poster_path' => $poster]), $this->headers())
            ->assertCreated();

        $this->assertSame($poster, $response->json('media_poster_path') ?? $response->json('data.media_poster_path'));
        $this->assertStringEndsWith($poster, (string) ($response->json('media_poster_url') ?? $response->json('data.media_poster_url')));
    }

    public function test_a_cover_photo_is_refused_for_a_picture_post_a_video_file_or_a_made_up_path(): void
    {
        $this->postJson('/api/announcements', [
            'title' => 'T', 'body' => 'B', 'media_path' => $this->file('jpg'), 'media_type' => 'image', 'media_poster_path' => $this->file('jpg'),
        ], $this->headers())->assertUnprocessable()->assertJsonValidationErrors('media_poster_path');

        foreach ([$this->file('mp4'), 'announcements/media/'.Str::uuid().'.jpg', 'https://example.com/a.jpg', '../x.jpg'] as $bad) {
            $this->postJson('/api/announcements', $this->video(['media_poster_path' => $bad]), $this->headers())
                ->assertUnprocessable()->assertJsonValidationErrors('media_poster_path');
        }
    }

    public function test_update_keeps_replaces_or_removes_the_cover_photo(): void
    {
        $first = $this->file('jpg');
        $id = $this->postJson('/api/announcements', $this->video(['media_poster_path' => $first]), $this->headers())->json('id')
            ?? Announcement::query()->value('id');

        $this->putJson("/api/announcements/{$id}", ['title' => 'Renamed'], $this->headers())->assertOk();
        $this->assertSame($first, Announcement::find($id)->media_poster_path);

        $second = $this->file('png');
        $this->putJson("/api/announcements/{$id}", ['media_poster_path' => $second], $this->headers())->assertOk();
        $this->assertSame($second, Announcement::find($id)->media_poster_path);
        Storage::disk('public')->assertMissing($first);

        $this->putJson("/api/announcements/{$id}", ['media_poster_path' => null], $this->headers())->assertOk();
        $this->assertNull(Announcement::find($id)->media_poster_path);
        Storage::disk('public')->assertMissing($second);
    }

    public function test_a_new_video_or_removed_media_drops_the_old_cover_photo(): void
    {
        $poster = $this->file('jpg');
        $id = $this->postJson('/api/announcements', $this->video(['media_poster_path' => $poster]), $this->headers())->json('id')
            ?? Announcement::query()->value('id');

        $this->putJson("/api/announcements/{$id}", ['media_path' => $this->file('mp4'), 'media_type' => 'video'], $this->headers())->assertOk();
        $this->assertNull(Announcement::find($id)->media_poster_path);
        Storage::disk('public')->assertMissing($poster);

        $again = $this->file('jpg');
        $this->putJson("/api/announcements/{$id}", ['media_poster_path' => $again], $this->headers())->assertOk();
        $this->putJson("/api/announcements/{$id}", ['media_path' => null, 'media_type' => null], $this->headers())->assertOk();
        $this->assertNull(Announcement::find($id)->media_poster_path);
        Storage::disk('public')->assertMissing($again);
    }

    public function test_deleting_the_announcement_deletes_its_cover_photo(): void
    {
        $poster = $this->file('jpg');
        $id = $this->postJson('/api/announcements', $this->video(['media_poster_path' => $poster]), $this->headers())->json('id')
            ?? Announcement::query()->value('id');

        $this->deleteJson("/api/announcements/{$id}", [], $this->headers())->assertSuccessful();
        Storage::disk('public')->assertMissing($poster);
    }
}
