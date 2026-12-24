<?php

namespace Tests\Feature\Performance;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `storeAttachment` took a bare `file_name` + `file_path` and stored them as they came (found in the cold review of 23 Dec 2026, closed 24 Dec 2026).
 *
 * A client could store ANY string as the address of an attachment, and the list then handed it back as `url` (the public disk's address of that path): another organisation's folder, a path with
 * `..`, a script, an address on somebody else's server. The screen has only ever uploaded the file itself (the real upload is unchanged); a reference to a file is accepted now only when it can be
 * a file the server itself wrote for THIS organisation: `performance_attachments/{organisation}/{one file name}` (letters, digits, dot, dash and underscore; no `..`; at most 150 characters;
 * one of the kinds of file people attach). Anything else is a 422 in a plain sentence and nothing is stored. A reference is not looked up on the disk: whether the file is there is not asked.
 *
 * Real requests over the real route table, as the person the review is about (they may attach to their own review).
 */
class ClosureBe3AttachmentReferenceTest extends TeamScopeWorldTestCase
{
    private const NOT_ACCEPTED = 'That file reference is not accepted. Upload the file itself, or point at a file already stored for your organisation.';

    private const ASK_FOR_A_FILE = 'Provide a file upload, or file_name + file_path';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    /** @param array<string, mixed> $body */
    private function attach(array $body, ?int $caller = null, ?int $review = null): \Illuminate\Testing\TestResponse
    {
        return $this->api($caller ?? $this->eve, 'POST', '/performance/reviews/' . ($review ?? $this->reviewOf[$this->eve]) . '/attachments', $body);
    }

    private function stored(): int
    {
        return DB::table('s_performance_attachments')->count();
    }

    private function assertRefusedWith(string $sentence, \Illuminate\Testing\TestResponse $response, string $why): void
    {
        $this->assertSame(422, $response->getStatusCode(), $why . ': ' . $response->getContent());
        $this->assertSame($sentence, $response->json('message'), $why);
        $this->assertSame(0, $response->json('status'), $why);
        $this->assertSame(0, $this->stored(), $why . ': nothing was stored');
        $this->assertSame(0, DB::table('s_performance_activity_log')->where('action', 'uploaded_attachment')->count(), $why . ': nothing was recorded');
        $this->assertSame([], Storage::disk('public')->allFiles(), $why . ': nothing was written to the disk');
    }

    /* ------------------------------------------------------------------ what is accepted */

    public function test_a_real_upload_is_stored_in_the_organisations_own_folder_as_before(): void
    {
        $response = $this->api($this->eve, 'POST', '/performance/reviews/' . $this->reviewOf[$this->eve] . '/attachments', ['title' => 'Evidence', 'file' => UploadedFile::fake()->create('evidence.pdf', 12)]);

        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
        $this->assertMatchesRegularExpression('#^performance_attachments/6/perf_[A-Za-z0-9._]+\.pdf$#', $response->json('data.file_path'));
        $this->assertSame('evidence.pdf', $response->json('data.file_name'));
        $this->assertTrue(Storage::disk('public')->exists($response->json('data.file_path')));
    }

    /** @return array<string, array{0: string}> references to files the server could have written for organisation 6 */
    public static function referencesThatAreAccepted(): array
    {
        return [
            'the name the server gives an upload'     => ['performance_attachments/6/perf_6581c0a1b2c3d4.12345678.pdf'],
            'a short name'                            => ['performance_attachments/6/letter.pdf'],
            'upper case letters and an upper case extension' => ['performance_attachments/6/Review-2026_FINAL.DOCX'],
            'every kind of file people attach: png'   => ['performance_attachments/6/scan.png'],
            'every kind of file people attach: jpg'   => ['performance_attachments/6/scan.jpg'],
            'every kind of file people attach: xlsx'  => ['performance_attachments/6/figures.xlsx'],
            'every kind of file people attach: pptx'  => ['performance_attachments/6/deck.pptx'],
            'every kind of file people attach: csv'   => ['performance_attachments/6/scores.csv'],
            'every kind of file people attach: txt'   => ['performance_attachments/6/notes.txt'],
            'a name of exactly 150 characters'        => ['performance_attachments/6/' . 'a' . str_repeat('b', 145) . '.pdf'],
        ];
    }

    #[DataProvider('referencesThatAreAccepted')]
    public function test_a_reference_into_the_organisations_own_folder_is_accepted_and_stored_as_it_was_sent(string $path): void
    {
        $response = $this->attach(['file_name' => 'Letter.pdf', 'file_path' => $path]);

        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
        $this->assertSame($path, $response->json('data.file_path'));
        $this->assertSame($path, DB::table('s_performance_attachments')->value('file_path'));
        $this->assertSame(1, $this->stored());
    }

    public function test_an_upload_wins_over_a_reference_sent_with_it(): void
    {
        $response = $this->api($this->eve, 'POST', '/performance/reviews/' . $this->reviewOf[$this->eve] . '/attachments', [
            'file' => UploadedFile::fake()->create('real.pdf', 12), 'file_name' => 'Fake.pdf', 'file_path' => '../../etc/passwd',
        ]);

        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
        $this->assertSame('real.pdf', $response->json('data.file_name'));
        $this->assertStringStartsWith('performance_attachments/6/perf_', $response->json('data.file_path'), 'the path is the one the server wrote, never the one that was sent');
    }

    /* ------------------------------------------------------------------ what is refused */

    /** @return array<string, array{0: string}> */
    public static function referencesThatAreRefused(): array
    {
        return [
            'a path outside the folder'                          => ['documents/offer.pdf'],
            'another organisation\'s folder'                     => ['performance_attachments/7/offer.pdf'],
            'the folder of an organisation whose number starts with ours' => ['performance_attachments/66/offer.pdf'],
            'the folder with no organisation'                    => ['performance_attachments/offer.pdf'],
            'the folder name without the slash after it'         => ['performance_attachments/6offer.pdf'],
            'the right folder under another folder'              => ['archive/performance_attachments/6/offer.pdf'],
            'the right folder after a web address'               => ['https://evil.example/performance_attachments/6/offer.pdf'],
            'a web address'                                      => ['https://evil.example/offer.pdf'],
            'a web address with no scheme'                       => ['//evil.example/offer.pdf'],
            'http'                                               => ['http://evil.example/offer.pdf'],
            'ftp'                                                => ['ftp://evil.example/offer.pdf'],
            'a file address'                                     => ['file:///etc/passwd'],
            'a script address'                                   => ['javascript:alert(1)'],
            'a data address'                                     => ['data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=='],
            'a path that climbs out of the folder'               => ['performance_attachments/6/../7/offer.pdf'],
            'a path that climbs out and back in'                 => ['performance_attachments/6/../6/offer.pdf'],
            'two dots inside the file name'                      => ['performance_attachments/6/a..b.pdf'],
            'a folder inside the folder'                         => ['performance_attachments/6/sub/offer.pdf'],
            'a backslash'                                        => ['performance_attachments/6/..\\offer.pdf'],
            'a backslash folder'                                 => ['performance_attachments/6/sub\\offer.pdf'],
            'an encoded slash'                                   => ['performance_attachments/6/%2e%2e%2f7%2foffer.pdf'],
            'an encoded dot'                                     => ['performance_attachments/6/%2e%2e.pdf'],
            'an absolute path'                                   => ['/etc/passwd'],
            'a drive path'                                       => ['C:\\Windows\\offer.pdf'],
            'a hidden file'                                      => ['performance_attachments/6/.htaccess'],
            'a hidden file of an allowed kind'                   => ['performance_attachments/6/.hidden.pdf'],
            'any 26 characters in front of a clean name'         => ['abcdefghijklmnopqrstuvwxyzoffer.pdf'],
            'a web address whose end looks like a clean name'    => ['https://evil.example/abcdeoffer.pdf'],
            'a script'                                           => ['performance_attachments/6/shell.php'],
            'a script that looks like a document'                => ['performance_attachments/6/shell.pdf.php'],
            'a script of another spelling'                       => ['performance_attachments/6/shell.phtml'],
            'a web page'                                         => ['performance_attachments/6/page.html'],
            'a vector image that can carry a script'             => ['performance_attachments/6/image.svg'],
            'a file with no kind'                                => ['performance_attachments/6/offer'],
            'a kind nobody attaches'                             => ['performance_attachments/6/archive.zip'],
            'a space in the name'                                => ['performance_attachments/6/my offer.pdf'],
            'a new line inside the name'                         => ["performance_attachments/6/offer\n.pdf"],
            'a null byte'                                        => ["performance_attachments/6/offer.pdf\0.php"],
            'a query'                                            => ['performance_attachments/6/offer.pdf?download=1'],
            'a fragment'                                         => ['performance_attachments/6/offer.pdf#x'],
            'a name one character too long (151)'                => ['performance_attachments/6/' . 'a' . str_repeat('b', 146) . '.pdf'],
            'a very long path'                                   => ['performance_attachments/6/' . str_repeat('a', 600) . '.pdf'],
            'nothing but the folder'                             => ['performance_attachments/6/'],
        ];
    }

    #[DataProvider('referencesThatAreRefused')]
    public function test_a_reference_that_cannot_be_a_file_the_server_wrote_for_this_organisation_is_refused_in_a_sentence(string $path): void
    {
        $this->assertRefusedWith(self::NOT_ACCEPTED, $this->attach(['file_name' => 'Letter.pdf', 'file_path' => $path]), $path);
    }

    public function test_a_reference_the_validator_cannot_read_as_text_is_refused_too(): void
    {
        $response = $this->attach(['file_name' => 'Letter.pdf', 'file_path' => ['performance_attachments/6/offer.pdf']]);

        $this->assertSame(422, $response->getStatusCode(), $response->getContent());
        $this->assertSame(0, $this->stored());
    }

    public function test_a_name_with_no_path_and_a_path_with_no_name_each_ask_for_a_file(): void
    {
        $this->assertRefusedWith(self::ASK_FOR_A_FILE, $this->attach(['file_name' => 'Letter.pdf']), 'a name and no path: a record with no file behind it');
        $this->assertRefusedWith(self::ASK_FOR_A_FILE, $this->attach(['file_path' => 'performance_attachments/6/offer.pdf']), 'a path and no name');
        $this->assertRefusedWith(self::ASK_FOR_A_FILE, $this->attach([]), 'nothing at all');
    }

    /* ------------------------------------------------------------------ the order of the refusals is unchanged */

    public function test_a_person_who_may_not_attach_to_the_review_is_told_that_before_the_reference_is_looked_at(): void
    {
        $response = $this->attach(['file_name' => 'Letter.pdf', 'file_path' => 'https://evil.example/x.pdf'], $this->eve, $this->reviewOf[$this->asha]);

        $this->assertSame(403, $response->getStatusCode(), $response->getContent());
        $this->assertSame('You may only comment on your own review.', $response->json('message'));
        $this->assertSame(0, $this->stored());
    }

    public function test_a_review_that_is_not_there_is_a_404_before_the_reference_is_looked_at(): void
    {
        $response = $this->attach(['file_name' => 'Letter.pdf', 'file_path' => 'https://evil.example/x.pdf'], $this->eve, 99999);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Review not found', $response->json('message'));
    }

    public function test_the_other_organisation_may_point_into_its_own_folder_and_not_into_ours(): void
    {
        $ownFolder = $this->attach(['file_name' => 'Letter.pdf', 'file_path' => 'performance_attachments/7/letter.pdf'], $this->olga, $this->reviewOf[$this->olga]);
        $ours = $this->attach(['file_name' => 'Letter.pdf', 'file_path' => 'performance_attachments/6/letter.pdf'], $this->olga, $this->reviewOf[$this->olga]);

        $this->assertSame(201, $ownFolder->getStatusCode(), $ownFolder->getContent());
        $this->assertSame(422, $ours->getStatusCode(), 'the folder of organisation 6 is not organisation 7\'s to point into');
        $this->assertSame(self::NOT_ACCEPTED, $ours->json('message'));
        $this->assertSame(1, $this->stored());
    }

    public function test_the_list_gives_back_the_address_of_an_accepted_reference_and_nothing_else_can_be_in_it(): void
    {
        $this->attach(['file_name' => 'Letter.pdf', 'file_path' => 'performance_attachments/6/letter.pdf']);
        $this->attach(['file_name' => 'Evil.pdf', 'file_path' => 'https://evil.example/x.pdf']);

        $list = $this->api($this->eve, 'GET', '/performance/reviews/' . $this->reviewOf[$this->eve] . '/attachments');

        $this->assertSame(200, $list->getStatusCode());
        $this->assertSame(['performance_attachments/6/letter.pdf'], array_column($list->json('data'), 'file_path'));
        foreach ($list->json('data') as $row) {
            $this->assertStringContainsString('performance_attachments/6/', (string) $row['url']);
            $this->assertStringNotContainsString('evil.example', (string) $row['url']);
        }
    }
}
