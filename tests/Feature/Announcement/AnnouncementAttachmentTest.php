<?php

namespace Tests\Feature\Announcement;

use App\Models\Announcement;
use App\Models\AnnouncementAttachment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\FakesAuthServer;
use Tests\TestCase;
use ZipArchive;

/** Documents (pdf, word, excel) attached to a post, uploaded one by one then sent as `attachments`. */
class AnnouncementAttachmentTest extends TestCase
{
    use FakesAuthServer, RefreshDatabase;

    private const DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    private const XLSX_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeAuthServer();
        Storage::fake('public');
    }

    /** A real file on disk (not UploadedFile::fake()): the type must be read from its content. */
    private function realFile(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'doc');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function zipFile(string $name, array $entries): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);

        foreach ($entries as $entry => $content) {
            $zip->addFromString($entry, $content);
        }

        $zip->close();

        return new UploadedFile($path, $name, null, null, true);
    }

    private function pdf(string $name = 'Handbook.pdf'): UploadedFile
    {
        return $this->realFile($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
    }

    private function docx(string $name = 'Menu.docx'): UploadedFile
    {
        return $this->zipFile($name, ['[Content_Types].xml' => '<Types/>', 'word/document.xml' => '<w:document/>']);
    }

    private function xlsx(string $name = 'Prices.xlsx'): UploadedFile
    {
        return $this->zipFile($name, ['[Content_Types].xml' => '<Types/>', 'xl/workbook.xml' => '<workbook/>']);
    }

    /** The OLE2 container header every old .doc/.xls starts with. */
    private function oleFile(string $name): UploadedFile
    {
        return $this->realFile($name, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1".str_repeat("\0", 600));
    }

    private function upload(UploadedFile $file)
    {
        return $this->post('/api/announcements/media/document', ['file' => $file], $this->headers());
    }

    /** Uploads and returns the item the frontend sends back inside `attachments`. */
    private function uploaded(UploadedFile $file, bool $downloadRequired = false): array
    {
        $response = $this->upload($file)->assertCreated();

        return [
            'path' => $response->json('path'),
            'name' => $response->json('name'),
            'download_required' => $downloadRequired,
        ];
    }

    private function createPost(array $attachments, array $extra = [])
    {
        return $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B', 'attachments' => $attachments] + $extra, $this->headers());
    }

    public function test_pdf_word_excel_and_csv_files_can_be_uploaded(): void
    {
        $cases = [
            [$this->pdf('Staff Handbook 2026.pdf'), 'pdf', 'application/pdf', 'Staff Handbook 2026.pdf', 'staff-handbook-2026'],
            [$this->docx('Menu.docx'), 'docx', self::DOCX_MIME, 'Menu.docx', 'menu'],
            [$this->xlsx('Prices.xlsx'), 'xlsx', self::XLSX_MIME, 'Prices.xlsx', 'prices'],
            [$this->oleFile('Old.doc'), 'doc', 'application/msword', 'Old.doc', 'old'],
            [$this->oleFile('Old.xls'), 'xls', 'application/vnd.ms-excel', 'Old.xls', 'old'],
            [$this->realFile('Shifts.csv', "store,date,hours\n03795-00001,2026-12-16,8\n"), 'csv', 'text/csv', 'Shifts.csv', 'shifts'],
        ];

        foreach ($cases as [$file, $extension, $mime, $name, $slug]) {
            $size = $file->getSize();

            $response = $this->upload($file)->assertCreated()
                ->assertJsonPath('name', $name)
                ->assertJsonPath('mime_type', $mime)
                ->assertJsonPath('size_bytes', $size);

            $this->assertMatchesRegularExpression('#^announcements/documents/[0-9a-f-]{36}/'.$slug.'\.'.$extension.'$#', $response->json('path'));
            $this->assertStringEndsWith('/'.$response->json('path'), $response->json('url'));
            Storage::disk('public')->assertExists($response->json('path'));
            $this->assertEqualsCanonicalizing(['path', 'url', 'name', 'mime_type', 'size_bytes'], array_keys($response->json()));
        }
    }

    public function test_the_stored_name_is_readable_and_falls_back_to_file(): void
    {
        $this->assertStringEndsWith('/q4-report-final.pdf', $this->upload($this->pdf('Q4 Report (final)!.pdf'))->json('path'));
        $this->assertStringEndsWith('/file.pdf', $this->upload($this->pdf('!!!.pdf'))->json('path'));
    }

    public function test_the_original_name_is_trimmed_to_255_characters(): void
    {
        $name = str_repeat('a', 300).'.pdf';

        $this->assertSame(255, mb_strlen($this->upload($this->pdf($name))->assertCreated()->json('name')));
    }

    public function test_other_file_types_are_rejected_whatever_their_name_says(): void
    {
        $png = $this->realFile('photo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
        $exe = $this->realFile('setup.pdf', "MZ\x90\x00\x03\x00\x00\x00\x04\x00\x00\x00\xff\xff".str_repeat("\0", 200));
        $text = $this->realFile('notes.docx', 'just text');
        $plainZip = $this->zipFile('archive.docx', ['readme.txt' => 'hi']);
        $php = $this->realFile('shell.pdf', '<?php echo 1;');
        $oleWithWrongName = $this->oleFile('macro.exe');
        $phpAsCsv = $this->realFile('data.csv', "<?php system(\$_GET['c']);");
        $textNotCsv = $this->realFile('notes.txt', "a,b\n1,2\n");

        foreach ([$png, $exe, $text, $plainZip, $php, $oleWithWrongName, $phpAsCsv, $textNotCsv] as $file) {
            $this->upload($file)->assertUnprocessable()->assertJsonValidationErrors('file');
        }

        $this->assertSame([], Storage::disk('public')->allFiles('announcements/documents'));
    }

    public function test_the_file_is_required_and_limited_by_config(): void
    {
        $this->post('/api/announcements/media/document', [], $this->headers() + ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('file');

        config(['services.announcements.max_document_kb' => 1]);
        $big = $this->realFile('big.pdf', "%PDF-1.4\n".str_repeat('x', 2048));

        $this->upload($big)->assertUnprocessable()->assertJsonValidationErrors('file');
    }

    public function test_a_post_is_created_with_attachments_in_order_and_the_response_shape(): void
    {
        $first = $this->uploaded($this->pdf('Handbook.pdf'), downloadRequired: true);
        $second = $this->uploaded($this->xlsx('Prices.xlsx'));
        $pdfSize = Storage::disk('public')->size($first['path']);

        $response = $this->createPost([$second, $first])->assertCreated();

        $this->assertSame(['Prices.xlsx', 'Handbook.pdf'], array_column($response->json('attachments'), 'name'));

        $attachment = $response->json('attachments.1');
        $this->assertEqualsCanonicalizing(['id', 'name', 'mime_type', 'size_bytes', 'download_required', 'url'], array_keys($attachment));
        $this->assertSame('application/pdf', $attachment['mime_type']);
        $this->assertSame($pdfSize, $attachment['size_bytes']);
        $this->assertTrue($attachment['download_required']);
        $this->assertFalse($response->json('attachments.0.download_required'));
        $this->assertStringEndsWith('/'.$first['path'], $attachment['url']);

        $this->assertSame([0, 1], AnnouncementAttachment::query()->orderBy('id')->pluck('position')->all());
    }

    public function test_the_size_and_type_come_from_the_stored_file_not_the_client(): void
    {
        $item = $this->uploaded($this->docx());

        $response = $this->createPost([$item + ['mime_type' => 'text/html', 'size_bytes' => 1]])->assertCreated();

        $this->assertSame(self::DOCX_MIME, $response->json('attachments.0.mime_type'));
        $this->assertSame(Storage::disk('public')->size($item['path']), $response->json('attachments.0.size_bytes'));
    }

    public function test_a_post_without_attachments_returns_an_empty_list(): void
    {
        $this->postJson('/api/announcements', ['title' => 'A', 'body' => 'B'], $this->headers())
            ->assertCreated()->assertJsonPath('attachments', []);
    }

    public function test_download_required_defaults_to_false_and_must_be_a_boolean(): void
    {
        $item = $this->uploaded($this->pdf());
        unset($item['download_required']);

        $this->createPost([$item])->assertCreated()->assertJsonPath('attachments.0.download_required', false);

        $other = $this->uploaded($this->pdf('b.pdf'));
        $this->createPost([['download_required' => 'maybe'] + $other])->assertUnprocessable()
            ->assertJsonValidationErrors('attachments.0.download_required');
    }

    public function test_every_response_carries_the_attachments(): void
    {
        $id = $this->createPost([$this->uploaded($this->pdf('Handbook.pdf'))])->json('id');

        $this->getJson("/api/announcements/{$id}", $this->headers())->assertOk()->assertJsonPath('attachments.0.name', 'Handbook.pdf');
        $this->getJson('/api/announcements/visible', $this->headers())->assertOk()->assertJsonPath('0.attachments.0.name', 'Handbook.pdf');
        $this->getJson('/api/announcements/unseen', $this->headers())->assertOk()->assertJsonPath('0.attachments.0.name', 'Handbook.pdf');
        $this->getJson('/api/announcements', $this->headers())->assertOk()->assertJsonPath('data.0.attachments.0.name', 'Handbook.pdf');
        $this->putJson("/api/announcements/{$id}", ['title' => 'New'], $this->headers())->assertOk()->assertJsonPath('attachments.0.name', 'Handbook.pdf');
    }

    public function test_an_update_without_attachments_leaves_them_alone(): void
    {
        $item = $this->uploaded($this->pdf());
        $id = $this->createPost([$item])->json('id');

        $this->putJson("/api/announcements/{$id}", ['title' => 'Renamed'], $this->headers())->assertOk();

        $this->assertSame(1, AnnouncementAttachment::count());
        Storage::disk('public')->assertExists($item['path']);
    }

    public function test_an_update_keeps_reorders_toggles_adds_and_removes(): void
    {
        $a = $this->uploaded($this->pdf('a.pdf'));
        $b = $this->uploaded($this->docx('b.docx'));
        $c = $this->uploaded($this->xlsx('c.xlsx'));
        $created = $this->createPost([$a, $b, $c])->assertCreated();
        $id = $created->json('id');
        [$idA, $idB, $idC] = array_column($created->json('attachments'), 'id');

        $d = $this->uploaded($this->pdf('d.pdf'), downloadRequired: true);

        // c first and now required, a kept (flag off again), b dropped, d new at the end.
        $response = $this->putJson("/api/announcements/{$id}", ['attachments' => [
            ['id' => $idC, 'download_required' => true],
            ['id' => $idA],
            $d,
        ]], $this->headers())->assertOk();

        $this->assertSame(['c.xlsx', 'a.pdf', 'd.pdf'], array_column($response->json('attachments'), 'name'));
        $this->assertSame([true, false, true], array_column($response->json('attachments'), 'download_required'));
        $this->assertSame([$idC, $idA], array_slice(array_column($response->json('attachments'), 'id'), 0, 2));

        $this->assertNull(AnnouncementAttachment::find($idB));
        Storage::disk('public')->assertMissing($b['path']);
        Storage::disk('public')->assertExists([$a['path'], $c['path'], $d['path']]);
        $this->assertSame(3, AnnouncementAttachment::count());
    }

    public function test_an_empty_list_removes_every_attachment_and_its_file(): void
    {
        $item = $this->uploaded($this->pdf());
        $id = $this->createPost([$item])->json('id');

        $this->putJson("/api/announcements/{$id}", ['attachments' => []], $this->headers())
            ->assertOk()->assertJsonPath('attachments', []);

        $this->assertSame(0, AnnouncementAttachment::count());
        Storage::disk('public')->assertMissing($item['path']);
    }

    public function test_an_attachment_of_another_announcement_cannot_be_kept(): void
    {
        $other = $this->createPost([$this->uploaded($this->pdf('other.pdf'))]);
        $foreignId = $other->json('attachments.0.id');
        $id = $this->createPost([])->json('id');

        $this->putJson("/api/announcements/{$id}", ['attachments' => [['id' => $foreignId]]], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('attachments.0.id');

        $this->assertSame(1, AnnouncementAttachment::count());
        $this->assertSame($other->json('id'), AnnouncementAttachment::first()->announcement_id);
    }

    public function test_an_id_means_nothing_on_create(): void
    {
        $this->createPost([['id' => 1]])->assertUnprocessable()->assertJsonValidationErrors('attachments.0.id');
    }

    public function test_a_path_that_is_already_attached_is_rejected(): void
    {
        $item = $this->uploaded($this->pdf());
        $this->createPost([$item])->assertCreated();

        $this->createPost([$item])->assertUnprocessable()->assertJsonValidationErrors('attachments.0.path');

        $id = $this->createPost([])->json('id');
        $this->putJson("/api/announcements/{$id}", ['attachments' => [$item]], $this->headers())
            ->assertUnprocessable()->assertJsonValidationErrors('attachments.0.path');

        $this->assertSame(1, AnnouncementAttachment::count());
    }

    public function test_a_bad_path_or_a_bad_item_is_rejected(): void
    {
        Storage::disk('public')->put('announcements/media/'.'11111111-1111-1111-1111-111111111111.png', 'x');
        Storage::disk('public')->put('announcements/documents/11111111-1111-1111-1111-111111111111/run.exe', 'x');
        $good = $this->uploaded($this->pdf());

        $bad = [
            'announcements/documents/22222222-2222-2222-2222-222222222222/missing.pdf',
            'announcements/media/11111111-1111-1111-1111-111111111111.png',
            'announcements/documents/11111111-1111-1111-1111-111111111111/run.exe',
            'announcements/documents/../media/x.pdf',
            'https://example.com/a.pdf',
        ];

        foreach ($bad as $path) {
            $this->createPost([['path' => $path, 'name' => 'x.pdf']])->assertUnprocessable()->assertJsonValidationErrors('attachments.0.path');
        }

        $this->createPost([['path' => $good['path']]])->assertUnprocessable()->assertJsonValidationErrors('attachments.0.name');
        $this->createPost([['name' => 'x.pdf']])->assertUnprocessable()->assertJsonValidationErrors('attachments.0.path');
        $this->createPost([$good, $good])->assertUnprocessable()->assertJsonValidationErrors('attachments.1.path');
        $this->createPost([['path' => $good['path'], 'name' => str_repeat('a', 256)]])->assertUnprocessable()->assertJsonValidationErrors('attachments.0.name');

        $this->assertSame(0, AnnouncementAttachment::count());
    }

    public function test_deleting_the_announcement_deletes_its_files(): void
    {
        $a = $this->uploaded($this->pdf('a.pdf'));
        $b = $this->uploaded($this->docx('b.docx'));
        $id = $this->createPost([$a, $b])->json('id');

        $this->deleteJson("/api/announcements/{$id}", [], $this->headers())->assertOk();

        $this->assertSame(0, AnnouncementAttachment::count());
        Storage::disk('public')->assertMissing([$a['path'], $b['path']]);
        $this->assertSame([], Storage::disk('public')->allFiles('announcements/documents'));
    }

    public function test_deleting_a_post_leaves_other_posts_files_alone(): void
    {
        $mine = $this->uploaded($this->pdf('mine.pdf'));
        $theirs = $this->uploaded($this->pdf('theirs.pdf'));
        $id = $this->createPost([$mine])->json('id');
        $this->createPost([$theirs])->assertCreated();

        $this->deleteJson("/api/announcements/{$id}", [], $this->headers())->assertOk();

        Storage::disk('public')->assertMissing($mine['path']);
        Storage::disk('public')->assertExists($theirs['path']);
        $this->assertSame(1, Announcement::count());
    }
}
