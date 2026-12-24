<?php

namespace Tests\Feature\Performance;

use App\Http\Controllers\Api\Performance\PerformanceActivityController;
use App\Models\auth\tbluserModel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * What an Employee may upload to their review (cold review, 23 Dec 2026).
 *
 * `POST /api/performance/reviews/{id}/attachments` took any file up to 20 MB and wrote it to the public disk under the extension the client chose: an Employee could put a `.php` (or an
 * `.html` with a script in it) at an address the web server serves. A performance document is now one of the kinds people really attach (PDF, Word, Excel, PowerPoint, PNG, JPG, text, CSV);
 * anything else is a 422 with a sentence that says which kinds are accepted; and the file is stored under the extension of what it IS (its content type), never the one in the name it
 * was uploaded with.
 */
class PerformanceAttachmentUploadTest extends OwnReviewWorldTestCase
{
    private int $reviewId;

    /** @var list<string> real files made for a test, removed afterwards */
    private array $temporary = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->reviewId = $this->review($this->asha, 'self_review');
    }

    protected function tearDown(): void
    {
        foreach ($this->temporary as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function upload(UploadedFile $file, array $params = []): array
    {
        return $this->asPerson($this->asha, PerformanceActivityController::class, 'storeAttachment', 'POST', ['title' => 'My evidence'] + $params, ['reviewId' => $this->reviewId], ['file' => $file]);
    }

    /** A real file on disk (not Laravel's fake, which reports the type of the NAME), uploaded under another name. */
    private function realFile(string $content, string $clientName): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'bea');
        file_put_contents($path, $content);
        $this->temporary[] = $path;

        return new UploadedFile($path, $clientName, null, null, true);
    }

    private function assertRefused(array $answer, string $why): void
    {
        [$status, $body] = $answer;

        $this->assertSame(422, $status, $why);
        $this->assertSame(0, $body['status']);
        $this->assertStringContainsString('PDF', $body['message'], 'the sentence says which kinds are accepted');
        $this->assertSame([], Storage::disk('public')->allFiles(), $why . ': nothing was written to the disk');
        $this->assertSame(0, DB::table('s_performance_attachments')->count(), $why . ': nothing was recorded');
        $this->assertSame(0, DB::table('s_performance_activity_log')->where('action', 'uploaded_attachment')->count());
    }

    // ── what is refused ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_php_file_is_refused_and_nothing_is_stored(): void
    {
        $this->assertRefused($this->upload(UploadedFile::fake()->createWithContent('evidence.php', '<?php echo "owned"; ?>')), 'evidence.php');
    }

    public function test_a_kind_of_file_nobody_attaches_to_a_review_is_refused(): void
    {
        $names = [
            'evidence.phtml', 'evidence.php5', 'evidence.PHP', 'evidence.phar', 'evidence.html', 'evidence.htm', 'evidence.svg', 'evidence.js', 'evidence.exe', 'evidence.sh',
            'evidence.jsp', 'evidence.aspx', 'evidence.cgi', 'evidence.zip', 'evidence', '.htaccess',
        ];

        foreach ($names as $name) {
            $this->assertRefused($this->upload(UploadedFile::fake()->createWithContent($name, 'x')), $name);
        }
    }

    public function test_what_the_file_is_decides_not_what_it_is_called(): void
    {
        // a script saved as a PDF, a script saved as text, a web page saved as text
        $this->assertRefused($this->upload($this->realFile('<?php echo "owned"; ?>', 'report.pdf')), 'php as report.pdf');
        $this->assertRefused($this->upload($this->realFile('<?php echo "owned"; ?>', 'notes.txt')), 'php as notes.txt');
        $this->assertRefused($this->upload($this->realFile('<html><body><script>alert(1)</script></body></html>', 'notes.txt')), 'html as notes.txt');
    }

    public function test_a_file_over_the_size_limit_is_still_refused(): void
    {
        $this->expectException(ValidationException::class);

        $this->upload(UploadedFile::fake()->create('big.pdf', 21000, 'application/pdf'));
    }

    // ── what is accepted, and what it is stored as ─────────────────────────────────────────────────────────────────────────────

    public function test_every_kind_a_person_attaches_is_stored_under_its_own_extension(): void
    {
        // the name the person gave it => the extension it is stored under
        $kinds = [
            'a.pdf' => 'pdf', 'a.doc' => 'doc', 'a.docx' => 'docx', 'a.xls' => 'xls', 'a.xlsx' => 'xlsx', 'a.ppt' => 'ppt', 'a.pptx' => 'pptx', 'a.png' => 'png', 'a.jpg' => 'jpg',
            'a.jpeg' => 'jpg', 'a.txt' => 'txt', 'a.csv' => 'csv', 'Report.PDF' => 'pdf',
        ];

        $stored = 0;
        foreach ($kinds as $clientName => $extension) {
            [$status, $body] = $this->upload(UploadedFile::fake()->create($clientName, 12));

            $this->assertSame(201, $status, $clientName);
            $this->assertStringEndsWith('.' . $extension, $body['data']['file_path'], $clientName);
            $this->assertTrue(Storage::disk('public')->exists($body['data']['file_path']), $clientName);
            $this->assertSame($clientName, $body['data']['file_name'], 'the name shown is the one the person gave it');
            $this->assertSame(++$stored, DB::table('s_performance_attachments')->count());
        }
    }

    public function test_the_name_the_client_gave_never_reaches_the_path(): void
    {
        [$status, $body] = $this->upload(UploadedFile::fake()->create('archive.php.pdf', 12));

        $this->assertSame(201, $status);
        $this->assertStringNotContainsString('php', $body['data']['file_path']);
        $this->assertStringEndsWith('.pdf', $body['data']['file_path']);
        $this->assertSame('archive.php.pdf', $body['data']['file_name']);
    }

    public function test_real_files_are_recognised_by_their_content(): void
    {
        $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

        [$status, $body] = $this->upload($this->realFile($pdf, 'report.pdf'));
        $this->assertSame(201, $status);
        $this->assertStringEndsWith('.pdf', $body['data']['file_path']);
        $this->assertSame('application/pdf', $body['data']['mime_type'], 'the type that is recorded is the one the server found');

        [$status, $body] = $this->upload($this->realFile($png, 'a picture'));
        $this->assertSame(201, $status, 'a PNG with no extension in its name');
        $this->assertStringEndsWith('.png', $body['data']['file_path']);

        [$status, $body] = $this->upload($this->realFile("name,score\nAsha,4\n", 'scores.csv'));
        $this->assertSame(201, $status);
        $this->assertStringEndsWith('.csv', $body['data']['file_path'], 'plain text that the person called a CSV is stored as one');

        [$status, $body] = $this->upload($this->realFile("Notes from the review\n", 'notes.txt'));
        $this->assertSame(201, $status);
        $this->assertStringEndsWith('.txt', $body['data']['file_path']);
    }

    public function test_a_reference_to_a_document_that_is_already_hosted_still_works_without_a_file(): void
    {
        // a reference into the organisation's own folder (what the server itself writes uploads to); any other path is refused since 24 Dec 2026 (ClosureBe3AttachmentReferenceTest)
        [$status, $body] = $this->asPerson($this->asha, PerformanceActivityController::class, 'storeAttachment', 'POST', ['file_name' => 'offer.pdf', 'file_path' => 'performance_attachments/6/offer.pdf'], ['reviewId' => $this->reviewId]);

        $this->assertSame(201, $status);
        $this->assertSame('offer.pdf', $body['data']['file_name']);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    // ── through the real route ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_route_answers_a_refused_file_with_a_422_and_stores_nothing(): void
    {
        $headers = ['Authorization' => 'Bearer ' . tbluserModel::findOrFail($this->asha)->createToken('test')->plainTextToken, 'Accept' => 'application/json'];

        $refused = $this->withHeaders($headers)->post('/api/performance/reviews/' . $this->reviewId . '/attachments', [
            'title' => 'My evidence', 'file' => UploadedFile::fake()->createWithContent('evidence.php', '<?php echo "owned"; ?>'),
        ]);
        $refused->assertStatus(422);
        $this->assertStringContainsString('PDF', (string) $refused->json('message'));
        $this->assertSame([], Storage::disk('public')->allFiles());

        $accepted = $this->withHeaders($headers)->post('/api/performance/reviews/' . $this->reviewId . '/attachments', [
            'title' => 'My evidence', 'file' => UploadedFile::fake()->create('evidence.pdf', 12),
        ]);
        $accepted->assertStatus(201);
        $this->assertCount(1, Storage::disk('public')->allFiles());
    }
}
