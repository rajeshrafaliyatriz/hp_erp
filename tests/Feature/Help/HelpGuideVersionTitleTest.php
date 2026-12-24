<?php

namespace Tests\Feature\Help;

use App\Jobs\ProcessDocumentPipelineJob;
use App\Models\Help\HelpGuideEntry;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * THE TITLE OF A GUIDE ON A NEW VERSION (DocumentLibraryController::writeNewVersion, through HelpGuidePlacement::keepsTitle).
 *
 * The library resets a document's title to the file name without its extension on every new version. For a guide that would let an author who replaces the PDF with `final_v2.pdf` retitle
 * it for every organisation without knowing it. EXPECTED, written before the assertions:
 *
 *   a document with a live entry     keeps its `title` AND its `title_source` on a new version and on the restore of an older one, whatever the file is called; the new file name is still
 *                                    stored (`original_file_name` of the document, and of the version's history row)
 *   every other document             exactly as before: title = file name without extension, title_source = filename; this includes a document whose placement was taken off, and a host
 *                                    that has no Help tables yet
 *   who                              the owner, a person who holds Help EDIT and does not own it, and the master organisation's platform guide read by another organisation: the same
 */
class HelpGuideVersionTitleTest extends TestCase
{
    use BuildsHelpGuideWorld;

    /** @var array{id: int, profile: int, org: int, h: array<string, string>} */
    private array $adminA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildHelpGuideWorld();
        Bus::fake([ProcessDocumentPipelineJob::class]);
        $this->adminA = $this->person(self::ORG_A, 'administrator', ['view', 'add', 'edit', 'delete']);
    }

    protected function tearDown(): void
    {
        $this->tearDownHelpGuideWorld();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $fields */
    private function upload(array $as, UploadedFile $file, array $fields = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->post('/api/account/documents', $fields + ['document' => $file], ['Accept' => 'application/json']);
    }

    /** @return array<string, string> */
    private function placement(array $over = []): array
    {
        return $over + ['help_module_link' => self::TASKS, 'help_place_link' => self::MY_TASKS, 'help_content_type' => 'task', 'help_status' => 'published'];
    }

    private function versionNamed(array $as, int $document, string $fileName): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->post("/api/account/documents/{$document}/versions", ['document' => $this->pdfUpload($fileName, 21), 'change_note' => 'A new edition'], ['Accept' => 'application/json']);
    }

    /** @return array{doc: int, owner: array<string, mixed>} a guide of organisation A owned by an ordinary employee, with a live placement */
    private function ownedGuide(string $title = 'Create a task'): array
    {
        $owner = $this->person(self::ORG_A, 'employee', ['view', 'add']);
        $doc = $this->guideDocument(self::ORG_A, $title, ['owner_id' => $owner['id'], 'created_by' => $owner['id']]);
        $this->entry($doc, ['place_link' => self::MY_TASKS]);

        return ['doc' => $doc, 'owner' => $owner];
    }

    public function test_a_guide_keeps_its_title_and_its_title_source_when_the_new_version_has_another_file_name_but_the_new_name_is_stored(): void
    {
        $guide = $this->ownedGuide();
        DB::table('document_library')->where('id', $guide['doc'])->update(['title_source' => 'user']);

        $this->versionNamed($guide['owner'], $guide['doc'], 'final_v2.pdf')->assertOk();

        $row = DB::table('document_library')->where('id', $guide['doc'])->first();
        $this->assertSame(['Create a task', 'user', 'final_v2.pdf', 2], [$row->title, $row->title_source, $row->original_file_name, (int) $row->current_version], 'the title stays, the file name is the new one');
        $history = DB::table('document_library_history')->where('document_id', $guide['doc'])->where('entry_type', 'version')->where('version_number', 2)->first();
        $this->assertSame('final_v2.pdf', $history->original_file_name, 'the version row remembers the real file name');

        $reader = $this->person(self::ORG_A, 'employee', ['view']);
        $shown = $this->help('GET', '', $reader)->json('data.entries.0');
        $this->assertSame(['Create a task', 2], [$shown['title'], $shown['version']], 'the guide shows the new version under its own title');
    }

    public function test_a_platform_guide_is_not_retitled_for_every_organisation_by_a_differently_named_version(): void
    {
        $master = $this->person(self::MASTER, 'administrator', ['view', 'add', 'edit', 'delete']);
        $document = (int) $this->upload($master, $this->pdfUpload('Start here.pdf'), $this->placement(['help_content_type' => 'start_here', 'help_place_link' => '']))->assertOk()->json('data.id');
        $elsewhere = $this->person(self::ORG_B, 'employee', ['view']);

        $this->versionNamed($master, $document, 'final_v2.pdf')->assertOk();

        $this->assertSame(['Start here'], $this->titles($this->help('GET', '', $elsewhere)->json('data.entries')), 'organisation B still reads the guide under its own title');
        $this->assertSame('final_v2.pdf', DB::table('document_library')->where('id', $document)->value('original_file_name'));
        $this->assertSame(2, (int) DB::table('document_library')->where('id', $document)->value('current_version'));
    }

    public function test_a_help_author_who_does_not_own_the_guide_cannot_retitle_it_either(): void
    {
        $guide = $this->ownedGuide();
        $editor = $this->person(self::ORG_A, 'employee', ['view', 'edit']);

        $this->versionNamed($editor, $guide['doc'], 'something else.pdf')->assertOk();

        $row = DB::table('document_library')->where('id', $guide['doc'])->first();
        $this->assertSame(['Create a task', 'something else.pdf'], [$row->title, $row->original_file_name]);
    }

    public function test_a_document_that_is_not_a_guide_is_still_retitled_by_its_new_version(): void
    {
        $owner = $this->person(self::ORG_A, 'employee', ['view']);
        $notes = $this->guideDocument(self::ORG_A, 'Notes', ['owner_id' => $owner['id'], 'document_type' => null, 'title_source' => 'user']);

        $this->versionNamed($owner, $notes, 'Renamed notes.pdf')->assertOk();

        $row = DB::table('document_library')->where('id', $notes)->first();
        $this->assertSame(['Renamed notes', 'filename', 'Renamed notes.pdf'], [$row->title, $row->title_source, $row->original_file_name], 'exactly the behaviour of before');
    }

    public function test_a_document_whose_placement_was_taken_off_is_a_normal_document_again(): void
    {
        $guide = $this->ownedGuide();
        HelpGuideEntry::where('document_id', $guide['doc'])->delete();

        $this->versionNamed($guide['owner'], $guide['doc'], 'Now just a file.pdf')->assertOk();

        $this->assertSame('Now just a file', DB::table('document_library')->where('id', $guide['doc'])->value('title'));
    }

    public function test_a_host_with_no_help_tables_yet_still_retitles_as_before(): void
    {
        $owner = $this->person(self::ORG_A, 'employee', ['view']);
        $notes = $this->guideDocument(self::ORG_A, 'Notes', ['owner_id' => $owner['id'], 'document_type' => null]);
        Schema::drop('help_guide_entries');

        $this->versionNamed($owner, $notes, 'Another name.pdf')->assertOk();

        $this->assertSame('Another name', DB::table('document_library')->where('id', $notes)->value('title'));
    }

    public function test_restoring_an_older_version_of_a_guide_keeps_the_title_and_a_normal_document_follows_the_name_as_before(): void
    {
        // a guide made through the real upload, then two versions with other names, then the second one restored
        $guide = (int) $this->upload($this->adminA, $this->pdfUpload('Create a task.pdf'), $this->placement())->assertOk()->json('data.id');
        $this->versionNamed($this->adminA, $guide, 'second_edition.pdf')->assertOk();
        $this->versionNamed($this->adminA, $guide, 'third_edition.pdf')->assertOk();
        $second = (int) DB::table('document_library_history')->where('document_id', $guide)->where('entry_type', 'version')->where('version_number', 2)->value('id');

        $this->withHeaders($this->adminA['h'])->postJson("/api/account/documents/{$guide}/versions/{$second}/restore")->assertOk()->assertJsonPath('message', 'Version restored.');

        $row = DB::table('document_library')->where('id', $guide)->first();
        $this->assertSame([4, 'Create a task', 'second_edition.pdf'], [(int) $row->current_version, $row->title, $row->original_file_name], 'version 4 is the restored second edition, under the guide\'s own title');
        $this->assertSame('second_edition.pdf', DB::table('document_library_history')->where('document_id', $guide)->where('entry_type', 'version')->where('version_number', 4)->value('original_file_name'));

        // the same steps on a document that is not a guide: restoring puts the restored file's name in the title, as it always did
        $plain = (int) $this->upload($this->adminA, $this->pdfUpload('Plain notes.pdf'))->assertOk()->json('data.id');
        $this->versionNamed($this->adminA, $plain, 'second_notes.pdf')->assertOk();
        $this->versionNamed($this->adminA, $plain, 'third_notes.pdf')->assertOk();
        $plainSecond = (int) DB::table('document_library_history')->where('document_id', $plain)->where('entry_type', 'version')->where('version_number', 2)->value('id');

        $this->withHeaders($this->adminA['h'])->postJson("/api/account/documents/{$plain}/versions/{$plainSecond}/restore")->assertOk();

        $this->assertSame('second_notes', DB::table('document_library')->where('id', $plain)->value('title'));
    }
}
