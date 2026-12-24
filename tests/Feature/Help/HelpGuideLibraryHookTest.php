<?php

namespace Tests\Feature\Help;

use App\Jobs\ProcessDocumentPipelineJob;
use App\Models\Help\HelpGuideEntry;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The two hooks in the Document Library (contract 5.1 to 5.3), through the real routes of DocumentLibraryController.
 *
 * EXPECTED, written before the assertions:
 *
 *   UPLOAD WITH A PLACEMENT  (POST /api/account/documents with `help_module_link` ...)
 *     holds Help ADD, a PDF, a valid placement   -> 200; ONE library row (`help_guide`, category and visibility `organization`, in the organisation's "Help Guides" folder), its version
 *                                                   history row, and the entry, all or nothing; the answer carries `data.help_entry_id`
 *     no Help add                                -> 403, nothing stored, no file on the disk
 *     not a PDF (a Word file, a text that says .pdf, a PDF that says .txt) -> 422, nothing stored
 *     a placement that is wrong (module not in the menu, no kind)         -> 422, nothing stored
 *     filed on somebody else's behalf                                     -> refused (a guide is filed by its author)
 *     the entry cannot be written                -> the document, its history, the folder and the file are taken back (500)
 *     the master organisation                    -> scope platform, and the document is `organization` whatever was asked
 *     another organisation                       -> scope tenant, and a visibility the person chose (private) is kept
 *     no `help_*` field at all                   -> exactly the upload of before: nothing about Help is touched
 *
 *   A NEW VERSION  (POST /api/account/documents/{id}/versions)
 *     the owner: as before.   Somebody who holds Help EDIT in the document's organisation and may read it, when the document has a live entry: allowed.
 *     NOT allowed (404 as ever): Help view only; Help edit but the document has no entry; Help edit in another organisation; Help edit but the document is private to someone else.
 *     a guide's new version must be a PDF (422), whoever sends it; a document that is not a guide takes any version as before.
 */
class HelpGuideLibraryHookTest extends TestCase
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
        return $over + ['help_module_link' => self::TASKS, 'help_place_link' => self::MY_TASKS, 'help_content_type' => 'task', 'help_summary' => 'Create and assign a task', 'help_status' => 'published'];
    }

    /** @return array{documents: int, history: int, entries: int, folders: int, files: int} */
    private function counts(): array
    {
        return [
            'documents' => DB::table('document_library')->count(), 'history' => DB::table('document_library_history')->count(), 'entries' => Schema::hasTable('help_guide_entries') ? DB::table('help_guide_entries')->count() : 0,
            'folders' => DB::table('document_folders')->count(), 'files' => count(Storage::disk((string) config('documents.disk'))->allFiles()),
        ];
    }

    public function test_an_upload_with_a_placement_writes_the_document_its_history_the_folder_and_the_entry_together(): void
    {
        $res = $this->upload($this->adminA, $this->pdfUpload('Create a task.pdf'), $this->placement())->assertOk()->assertJsonPath('status', 1);

        $documentId = (int) $res->json('data.id');
        $entryId = (int) $res->json('data.help_entry_id');
        $this->assertGreaterThan(0, $entryId);

        $document = DB::table('document_library')->where('id', $documentId)->first();
        $this->assertSame([self::ORG_A, $this->adminA['id'], 'help_guide', 'organization', 'organization', 'done', 'Create a task', 'application/pdf', 1],
            [(int) $document->sub_institute_id, (int) $document->owner_id, $document->document_type, $document->category, $document->visibility, $document->processing_status, $document->title, $document->mime_type, (int) $document->current_version]);

        $folder = DB::table('document_folders')->where('id', $document->folder_id)->first();
        $this->assertSame(['Help Guides', self::ORG_A, null, null, 'organization'], [$folder->name, (int) $folder->sub_institute_id, $folder->parent_id, $folder->owner_id, $folder->visibility], 'the organisation\'s own, organisation-wide, belongs to nobody');

        $this->assertSame(1, DB::table('document_library_history')->where('document_id', $documentId)->where('entry_type', 'version')->count());
        $this->assertSame(1, DB::table('document_library_history')->where('document_id', $documentId)->where('action', 'uploaded')->count());

        $entry = HelpGuideEntry::find($entryId);
        $this->assertSame([$documentId, 'tenant', self::ORG_A, self::TASKS, self::MY_TASKS, 'task', 'published', 'Create and assign a task'],
            [$entry->document_id, $entry->scope, $entry->sub_institute_id, $entry->module_link, $entry->place_link, $entry->content_type, $entry->status, $entry->summary]);

        // and the guide is simply there for the people of the organisation, with no second step
        $reader = $this->person(self::ORG_A, 'employee', ['view']);
        $this->assertSame(['Create a task'], $this->titles($this->help('GET', '', $reader)->json('data.entries')));
        $this->assertStringStartsWith('%PDF-', $this->help('GET', "/{$entryId}/file", $reader)->streamedContent());

        // a second guide goes into the SAME folder
        $second = $this->upload($this->adminA, $this->pdfUpload('Post a job.pdf'), $this->placement(['help_module_link' => self::TALENT, 'help_place_link' => self::RECRUITMENT]))->assertOk();
        $this->assertSame(1, DB::table('document_folders')->count());
        $this->assertSame((int) $document->folder_id, (int) DB::table('document_library')->where('id', $second->json('data.id'))->value('folder_id'));
    }

    public function test_a_folder_the_person_chose_is_kept_and_a_visibility_chosen_in_an_ordinary_organisation_too(): void
    {
        $chosen = DB::table('document_folders')->insertGetId(['sub_institute_id' => self::ORG_A, 'owner_id' => $this->adminA['id'], 'name' => 'Mine', 'visibility' => 'private']);

        $res = $this->upload($this->adminA, $this->pdfUpload('A private guide.pdf'), $this->placement(['folder_id' => $chosen, 'visibility' => 'private']))->assertOk();

        $row = DB::table('document_library')->where('id', $res->json('data.id'))->first();
        $this->assertSame([$chosen, 'private', 'help_guide'], [(int) $row->folder_id, $row->visibility, $row->document_type]);
        $this->assertSame(0, DB::table('document_folders')->where('name', 'Help Guides')->count(), 'no Help Guides folder was needed');

        // a private guide stays private: the entry exists and is readable by nobody but its owner and the HR roles
        $reader = $this->person(self::ORG_A, 'employee', ['view']);
        $this->assertSame([], $this->titles($this->help('GET', '', $reader)->json('data.entries')));
        $this->assertSame(['A private guide'], $this->titles($this->help('GET', '', $this->adminA)->json('data.entries')));
    }

    public function test_in_the_master_organisation_the_entry_is_platform_and_the_document_is_the_organisations_whatever_was_asked(): void
    {
        $master = $this->person(self::MASTER, 'administrator', ['view', 'add', 'edit', 'delete']);

        $res = $this->upload($master, $this->pdfUpload('Start here.pdf'), $this->placement(['visibility' => 'private', 'category' => 'personnel', 'help_content_type' => 'start_here', 'help_place_link' => '']))->assertOk();

        $document = DB::table('document_library')->where('id', $res->json('data.id'))->first();
        $this->assertSame(['organization', 'organization'], [$document->visibility, $document->category]);
        $this->assertSame(['platform', self::MASTER, null], [HelpGuideEntry::find($res->json('data.help_entry_id'))->scope, (int) $document->sub_institute_id, HelpGuideEntry::find($res->json('data.help_entry_id'))->place_link]);

        $elsewhere = $this->person(self::ORG_B, 'employee', ['view']);
        $this->assertSame(['Start here'], $this->titles($this->help('GET', '', $elsewhere)->json('data.entries')), 'every organisation reads a published platform guide');
    }

    public function test_an_upload_with_no_help_field_is_exactly_the_upload_of_before(): void
    {
        $employee = $this->person(self::ORG_A, 'employee', []);   // not even a row on the Help screen
        $before = $this->counts();

        $res = $this->upload($employee, UploadedFile::fake()->createWithContent('Notes.docx', 'plain words'), ['document_type' => 'policy', 'visibility' => 'private'])->assertOk();

        $this->assertSame('Document uploaded.', $res->json('message'));
        $this->assertSame(['id'], array_keys($res->json('data')), 'no Help key in the answer');
        $row = DB::table('document_library')->where('id', $res->json('data.id'))->first();
        $this->assertSame(['policy', 'private', 'personnel', null], [$row->document_type, $row->visibility, $row->category, $row->folder_id]);
        $this->assertSame(0, DB::table('help_guide_entries')->count());
        $this->assertSame(0, DB::table('document_folders')->count());
        $this->assertSame($before['documents'] + 1, $this->counts()['documents']);
    }

    public function test_without_the_right_to_add_a_guide_nothing_is_stored(): void
    {
        $viewer = $this->person(self::ORG_A, 'employee', ['view']);
        $before = $this->counts();

        $this->upload($viewer, $this->pdfUpload(), $this->placement())->assertStatus(403)->assertJsonPath('status', 0)->assertJsonPath('message', 'Your role may not add help guides.');

        $this->assertSame($before, $this->counts());
    }

    public function test_only_a_real_pdf_is_a_guide(): void
    {
        $before = $this->counts();

        $word = UploadedFile::fake()->createWithContent('Guide.docx', 'PK word')->mimeType('application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $textCalledPdf = UploadedFile::fake()->createWithContent('Guide.pdf', 'this is only text')->mimeType('application/pdf');
        $pdfCalledText = UploadedFile::fake()->createWithContent('Guide.txt', self::PDF_BYTES)->mimeType('application/pdf');
        $pdfCalledImage = UploadedFile::fake()->createWithContent('Guide.pdf', self::PDF_BYTES)->mimeType('image/png');

        foreach ([$word, $textCalledPdf, $pdfCalledText, $pdfCalledImage] as $file) {
            $this->upload($this->adminA, $file, $this->placement())->assertStatus(422)->assertJsonPath('message', 'A help guide must be a PDF.');
        }

        $this->assertSame($before, $this->counts());
    }

    public function test_a_wrong_placement_is_refused_before_anything_is_stored(): void
    {
        $before = $this->counts();

        $this->upload($this->adminA, $this->pdfUpload(), $this->placement(['help_module_link' => '/module/nope']))->assertStatus(422);
        $this->upload($this->adminA, $this->pdfUpload(), $this->placement(['help_module_link' => self::SUPPORT]))->assertStatus(422);
        $this->upload($this->adminA, $this->pdfUpload(), $this->placement(['help_place_link' => self::RECRUITMENT]))->assertStatus(422);
        $this->upload($this->adminA, $this->pdfUpload(), $this->placement(['help_content_type' => 'banana']))->assertStatus(422);
        $this->upload($this->adminA, $this->pdfUpload(), $this->placement(['help_required_link' => '/module/a-screen-nobody-made']))->assertStatus(422);
        $this->upload($this->adminA, $this->pdfUpload(), $this->placement(['help_status' => 'archived']))->assertStatus(422);
        $this->upload($this->adminA, $this->pdfUpload(), ['help_module_link' => self::TASKS])->assertStatus(422)->assertJsonPath('message', 'Choose what kind of guide this is.');
        $this->upload($this->adminA, $this->pdfUpload(), ['help_content_type' => 'task', 'help_summary' => 'a placement with no module'])->assertStatus(422)->assertJsonPath('message', 'Choose the module this guide belongs to.');

        $this->assertSame($before, $this->counts());
    }

    public function test_a_guide_is_filed_by_its_author_not_on_somebody_elses_behalf(): void
    {
        $request = \Illuminate\Http\Request::create('/x', 'POST', $this->placement());

        $placement = \App\Services\Help\HelpGuidePlacement::fromRequest($request, self::ORG_A, $this->adminA['id'], $this->adminA['id'] + 1);

        $refusal = $placement->refusal($this->pdfUpload());
        $this->assertNotNull($refusal);
        $this->assertSame(422, $refusal->getStatusCode());
        $this->assertSame('A help guide is filed by its author, not on behalf of somebody else.', $refusal->getData(true)['message']);
        $this->assertNull(\App\Services\Help\HelpGuidePlacement::fromRequest(\Illuminate\Http\Request::create('/x', 'POST', []), self::ORG_A, 1, 1), 'a request with no placement field is not a Help request at all');
    }

    public function test_when_the_entry_cannot_be_written_the_document_its_history_the_folder_and_the_file_are_taken_back(): void
    {
        // the entry's table is what fails: the placement was valid, the library row was written, then the entry could not be
        Schema::drop('help_guide_entries');
        $before = $this->counts();

        $this->upload($this->adminA, $this->pdfUpload(), $this->placement())->assertStatus(500);

        $this->assertSame($before, $this->counts(), 'no document, no history, no folder, no file');
        $this->assertSame(0, DB::transactionLevel(), 'and no transaction is left open');
    }

    // ------------------------------------------------------------------------------------------------------------------------ new versions

    /** A guide of organisation A made by its owner (an ordinary employee) with a live placement. @return array{doc: int, owner: array<string, mixed>} */
    private function ownedGuide(string $title = 'Create a task', array $document = []): array
    {
        $owner = $this->person(self::ORG_A, 'employee', ['view', 'add']);
        $doc = $this->guideDocument(self::ORG_A, $title, ['owner_id' => $owner['id'], 'created_by' => $owner['id']] + $document);
        $this->entry($doc, ['place_link' => self::MY_TASKS]);

        return ['doc' => $doc, 'owner' => $owner];
    }

    private function newVersion(array $as, int $document, ?UploadedFile $file = null): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders($as['h'])->post("/api/account/documents/{$document}/versions", ['document' => $file ?? $this->pdfUpload('Create a task.pdf', 21), 'change_note' => 'Fixed step 3'], ['Accept' => 'application/json']);
    }

    public function test_somebody_who_holds_help_edit_may_give_a_guide_they_do_not_own_a_new_version_and_the_title_stays(): void
    {
        $guide = $this->ownedGuide();
        $editor = $this->person(self::ORG_A, 'employee', ['view', 'edit'], [], null, 'Esha Editor');

        $this->newVersion($editor, $guide['doc'])->assertOk()->assertJsonPath('message', 'New version uploaded.');

        $row = DB::table('document_library')->where('id', $guide['doc'])->first();
        $this->assertSame([2, 'Create a task', 'application/pdf'], [(int) $row->current_version, $row->title, $row->mime_type], 'the filename is the title: kept, so the title is kept');
        $version = DB::table('document_library_history')->where('document_id', $guide['doc'])->where('entry_type', 'version')->first();
        $this->assertSame([2, $editor['id'], 'Fixed step 3'], [(int) $version->version_number, (int) $version->created_by, $version->change_note]);

        $reader = $this->person(self::ORG_A, 'employee', ['view']);
        $this->assertSame(2, $this->help('GET', '', $reader)->json('data.entries.0.version'), 'the guide shows the update');
    }

    public function test_the_owner_still_may_and_the_others_still_may_not(): void
    {
        $guide = $this->ownedGuide();
        $this->newVersion($guide['owner'], $guide['doc'])->assertOk();

        $viewOnly = $this->person(self::ORG_A, 'employee', ['view']);
        $elsewhere = $this->person(self::ORG_B, 'administrator', ['view', 'add', 'edit', 'delete']);
        $addOnly = $this->person(self::ORG_A, 'employee', ['view', 'add']);
        $noRow = $this->person(self::ORG_A, 'employee', []);
        foreach ([$viewOnly, $elsewhere, $addOnly, $noRow] as $other) {
            $this->newVersion($other, $guide['doc'])->assertNotFound();
        }

        $this->assertSame(2, (int) DB::table('document_library')->where('id', $guide['doc'])->value('current_version'), 'only the owner\'s version was written');
    }

    public function test_help_edit_is_not_a_key_to_a_document_that_is_not_a_guide_or_that_the_person_cannot_read(): void
    {
        $editor = $this->person(self::ORG_A, 'employee', ['view', 'edit']);

        // no placement: just somebody else's document
        $plain = $this->guideDocument(self::ORG_A, 'Not a guide', ['owner_id' => $this->adminA['id']]);
        $this->newVersion($editor, $plain)->assertNotFound();

        // a guide, but private to somebody else
        $private = $this->ownedGuide('Private guide', ['visibility' => 'private']);
        $this->newVersion($editor, $private['doc'])->assertNotFound();

        // a guide whose placement was taken off is not a guide any more
        $gone = $this->ownedGuide('Taken off');
        HelpGuideEntry::where('document_id', $gone['doc'])->delete();
        $this->newVersion($editor, $gone['doc'])->assertNotFound();

        $this->assertSame([1, 1, 1], array_map(fn ($id) => (int) DB::table('document_library')->where('id', $id)->value('current_version'), [$plain, $private['doc'], $gone['doc']]));
    }

    public function test_a_guide_stays_a_pdf_whoever_replaces_it_and_a_document_that_is_not_a_guide_takes_any_version(): void
    {
        $guide = $this->ownedGuide();
        $docx = UploadedFile::fake()->createWithContent('Create a task.docx', 'PK word')->mimeType('application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        $disguised = UploadedFile::fake()->createWithContent('Create a task.pdf', 'only text')->mimeType('application/pdf');

        foreach ([$docx, $disguised] as $file) {
            $this->newVersion($guide['owner'], $guide['doc'], $file)->assertStatus(422)->assertJsonPath('message', 'This document is a help guide, so a new version must also be a PDF.');
        }
        $this->assertSame(1, (int) DB::table('document_library')->where('id', $guide['doc'])->value('current_version'));

        $plain = $this->person(self::ORG_A, 'employee', ['view']);
        $notes = $this->guideDocument(self::ORG_A, 'Notes', ['owner_id' => $plain['id'], 'document_type' => null]);
        $this->newVersion($plain, $notes, UploadedFile::fake()->createWithContent('Notes.docx', 'PK word'))->assertOk();
        $this->assertSame(2, (int) DB::table('document_library')->where('id', $notes)->value('current_version'));
    }

    public function test_a_host_that_has_no_help_tables_yet_still_takes_a_version(): void
    {
        // the code is deployed before the migration is run: a version upload must not depend on a table that is not there
        $plain = $this->person(self::ORG_A, 'employee', ['view']);
        $notes = $this->guideDocument(self::ORG_A, 'Notes', ['owner_id' => $plain['id'], 'document_type' => null]);
        Schema::drop('help_guide_entries');

        $this->newVersion($plain, $notes, UploadedFile::fake()->createWithContent('Notes.pdf', self::PDF_BYTES)->mimeType('application/pdf'))->assertOk();
    }

    public function test_deleting_a_guide_document_in_the_library_makes_its_entry_stop_resolving(): void
    {
        $guide = $this->ownedGuide();
        $reader = $this->person(self::ORG_A, 'employee', ['view']);
        $this->assertSame(['Create a task'], $this->titles($this->help('GET', '', $reader)->json('data.entries')));

        $this->withHeaders($guide['owner']['h'])->deleteJson("/api/account/documents/{$guide['doc']}")->assertOk();

        $this->assertNotNull(DB::table('document_library')->where('id', $guide['doc'])->value('deleted_at'));
        $this->assertSame([], $this->titles($this->help('GET', '', $reader)->json('data.entries')));
        $this->assertSame(1, HelpGuideEntry::where('document_id', $guide['doc'])->count(), 'the placement row is untouched: no cascade code, the read rule is what stops it');
    }
}
