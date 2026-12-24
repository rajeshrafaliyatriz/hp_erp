<?php

namespace Tests\Feature\Help;

use App\Models\Help\HelpGuideEntry;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * `php artisan help:seed-guides` (contract 6), on the in-memory database with a throwaway manifest in a temporary folder. The command is only ever pointed at `sqlite` here: the tests
 * name that connection in config('help_guides.seed_connections'), exactly as the real run names `mysql`. Nothing in this file can reach dev or db3.
 *
 * EXPECTED, written before the assertions (guide slugs: a = Start here: tasks, b = Create a task, c = Post a job (Talent), d = a draft, e = a feature not built):
 *
 *   dry run (the default)    prints "would" for each guide; writes NOTHING: no row, no folder, no file, no undo file
 *   --apply                  per guide: a master-organisation document (owner NULL, `help_guide`, organisation-visible, key help_guide / manifest / crc32(slug)), filed under
 *                            "Help Guides" > the module's name, its history row, its text, its platform entry; `unfinished-feature` is published, `draft` stays a draft;
 *                            an undo file is written
 *   a second run             everything "same": no row written, no new file
 *   a changed PDF            a NEW VERSION of the same document (version 2, the old file and its history row kept)
 *   a changed summary        the entry is updated, the document is not touched; a changed title renames the document
 *   a guide not in the manifest   reported, never deleted
 *   a guide with a wrong checksum, a module that is not the organisation's, or a document deleted in the library   reported on its own, the others are written, the exit code is failure
 *   --rollback=<file>        a dry run until --apply; then the created documents, entries, files and folders are gone and a new version is back to the old file
 *   guards                   a connection that is not listed is refused; writing on a db3 connection needs --i-confirm-db3 as well as --apply, and with neither nothing is written
 */
class HelpGuideSeedCommandTest extends TestCase
{
    use BuildsHelpGuideWorld;

    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildHelpGuideWorld();
        config(['help_guides.seed_connections' => ['sqlite'], 'help_guides.db3_connections' => ['live', 'db3']]);
        $this->folder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'help-manifest-' . uniqid();
        mkdir($this->folder . DIRECTORY_SEPARATOR . 'pdf', 0775, true);
    }

    protected function tearDown(): void
    {
        $this->tearDownHelpGuideWorld();
        parent::tearDown();
    }

    /** @return array<string, mixed> a manifest guide, with its PDF written next to the manifest */
    private function mg(string $slug, string $title, array $over = [], string $bytes = ''): array
    {
        $bytes = $bytes !== '' ? $bytes : "%PDF-1.4\n% {$slug}\n" . str_repeat('x', 40);
        file_put_contents($this->folder . DIRECTORY_SEPARATOR . 'pdf' . DIRECTORY_SEPARATOR . $slug . '.pdf', $bytes);

        return $over + [
            'slug' => $slug, 'title' => $title, 'file' => "pdf/{$slug}.pdf", 'sha256' => hash('sha256', $bytes), 'module_link' => self::TASKS, 'place_link' => null, 'content_type' => 'task',
            'required_link' => null, 'summary' => "About {$title}", 'sort_order' => 0, 'status' => 'published', 'verified_commit' => 'hp_erp@abc1234 g2gv0@def5678',
        ];
    }

    /** @param  list<array<string, mixed>>  $guides */
    private function manifest(array $guides): string
    {
        $path = $this->folder . DIRECTORY_SEPARATOR . 'manifest.json';
        file_put_contents($path, json_encode(['generated' => '2026-12-21T10:00:00Z', 'commit' => 'hp_erp@abc1234 g2gv0@def5678', 'guides' => $guides]));

        return $path;
    }

    /** @return list<array<string, mixed>> */
    private function standard(): array
    {
        return [
            $this->mg('start-here-tasks', 'Start here: tasks', ['content_type' => 'start_here', 'sort_order' => 0]),
            $this->mg('create-a-task', 'Create a task', ['place_link' => self::MY_TASKS, 'sort_order' => 1]),
            $this->mg('post-a-job', 'Post a job', ['module_link' => self::TALENT, 'place_link' => self::RECRUITMENT]),
            $this->mg('draft-guide', 'A draft', ['status' => 'draft']),
            $this->mg('not-built', 'A feature that is not built', ['status' => 'unfinished-feature', 'summary' => 'This feature is not built yet.']),
        ];
    }

    /** @return array{0: int, 1: string} */
    private function seedGuides(array $options): array
    {
        $code = Artisan::call('help:seed-guides', ['--connection' => 'sqlite'] + $options);

        return [$code, Artisan::output()];
    }

    /** @return list<string> */
    private function undoFiles(): array
    {
        return glob(rtrim((string) config('help_guides.work_dir'), '/\\') . DIRECTORY_SEPARATOR . 'undo-sqlite-*.json') ?: [];
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return [
            'documents' => DB::table('document_library')->count(), 'history' => DB::table('document_library_history')->count(), 'entries' => DB::table('help_guide_entries')->count(),
            'folders' => DB::table('document_folders')->count(), 'files' => count(Storage::disk((string) config('documents.disk'))->allFiles()),
        ];
    }

    public function test_a_dry_run_says_what_it_would_do_and_writes_nothing_at_all(): void
    {
        $path = $this->manifest($this->standard());
        $before = $this->counts();

        [$code, $out] = $this->seedGuides(['--manifest' => $path]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('DRY RUN (nothing is written)', $out);
        $this->assertSame(5, preg_match_all('/^\s+would\s+\S+: document create, placement create/m', $out), $out);
        $this->assertStringContainsString('document create, placement create', $out);
        $this->assertStringContainsString('Nothing was written. Add --apply to write.', $out);
        $this->assertSame($before, $this->counts());
        $this->assertSame([], $this->undoFiles());
    }

    public function test_apply_files_each_guide_under_help_guides_and_its_module_and_places_it(): void
    {
        $path = $this->manifest($this->standard());

        [$code, $out] = $this->seedGuides(['--manifest' => $path, '--apply' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertSame(5, substr_count($out, 'WRITTEN'), $out);

        $doc = DB::table('document_library')->where('source_id', crc32('create-a-task'))->first();
        $this->assertSame([self::MASTER, null, 'help_guide', 'organization', 'organization', 'done', 'Create a task', 'Create a task.pdf', 'application/pdf', 1, 'help_guide', 'manifest', null],
            [(int) $doc->sub_institute_id, $doc->owner_id, $doc->document_type, $doc->category, $doc->visibility, $doc->processing_status, $doc->title, $doc->original_file_name, $doc->mime_type, (int) $doc->current_version,
                $doc->source_system, $doc->source_table, $doc->created_by]);
        $this->assertSame(hash('sha256', file_get_contents($this->folder . '/pdf/create-a-task.pdf')), $doc->checksum_sha256);
        Storage::disk((string) config('documents.disk'))->assertExists($doc->storage_path);

        $folders = DB::table('document_folders')->orderBy('id')->get();
        $this->assertSame(['Help Guides', 'Task Management', 'Talent Management'], $folders->pluck('name')->all());
        $this->assertSame([null, (int) $folders[0]->id, (int) $folders[0]->id], $folders->map(fn ($f) => $f->parent_id === null ? null : (int) $f->parent_id)->all(), 'a root and one folder per module under it');
        $this->assertSame([self::MASTER, null, 'organization'], [(int) $folders[0]->sub_institute_id, $folders[0]->owner_id, $folders[0]->visibility]);
        $this->assertSame((int) $folders[1]->id, (int) $doc->folder_id);

        $this->assertSame(1, DB::table('document_library_history')->where('document_id', $doc->id)->where('entry_type', 'version')->count());

        $entry = HelpGuideEntry::where('document_id', $doc->id)->first();
        $this->assertSame(['platform', self::MASTER, self::TASKS, self::MY_TASKS, 'task', 'published', 1, 'About Create a task', 'hp_erp@abc1234 g2gv0@def5678'],
            [$entry->scope, $entry->sub_institute_id, $entry->module_link, $entry->place_link, $entry->content_type, $entry->status, $entry->sort_order, $entry->summary, $entry->verified_commit]);
        $this->assertNotNull($entry->verified_at);

        $status = fn (string $slug) => HelpGuideEntry::where('document_id', DB::table('document_library')->where('source_id', crc32($slug))->value('id'))->value('status');
        $this->assertSame(['draft', 'published'], [$status('draft-guide'), $status('not-built')], 'a feature that is not built is still published, so readers are told the truth');

        $this->assertCount(1, $this->undoFiles());

        // and it is readable: every other organisation reads the published platform guides, from the very first moment
        $reader = $this->person(self::ORG_B, 'employee', ['view']);
        $seen = $this->titles($this->help('GET', '', $reader)->json('data.entries'));
        sort($seen);
        $this->assertSame(['A feature that is not built', 'Create a task', 'Post a job', 'Start here: tasks'], $seen, 'the draft is not shown');
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $path = $this->manifest($this->standard());
        $this->seedGuides(['--manifest' => $path, '--apply' => true]);
        $after = $this->counts();

        [$code, $out] = $this->seedGuides(['--manifest' => $path, '--apply' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertSame(5, preg_match_all('/^\s+same\s+\S+: document same, placement same/m', $out), $out);
        $this->assertStringContainsString('0 guide(s) written', $out);
        $this->assertSame($after, $this->counts());
    }

    public function test_a_changed_pdf_is_a_new_version_a_changed_summary_updates_the_entry_and_a_changed_title_renames_the_document(): void
    {
        $this->seedGuides(['--manifest' => $this->manifest($this->standard()), '--apply' => true]);
        $document = (int) DB::table('document_library')->where('source_id', crc32('create-a-task'))->value('id');
        $oldPath = (string) DB::table('document_library')->where('id', $document)->value('storage_path');

        $changed = $this->standard();
        $changed[1] = $this->mg('create-a-task', 'Create a task', ['place_link' => self::MY_TASKS, 'sort_order' => 1], "%PDF-1.4\n% create-a-task, second edition\n" . str_repeat('y', 60));
        $changed[0] = $this->mg('start-here-tasks', 'Start here: tasks', ['content_type' => 'start_here', 'summary' => 'A better summary']);
        $changed[2] = $this->mg('post-a-job', 'Hire somebody', ['module_link' => self::TALENT, 'place_link' => self::RECRUITMENT]);

        [$code, $out] = $this->seedGuides(['--manifest' => $this->manifest($changed), '--apply' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('document new_version', $out);
        $this->assertStringContainsString('document same, placement update (summary)', $out);
        $this->assertStringContainsString('document rename', $out);

        $row = DB::table('document_library')->where('id', $document)->first();
        $this->assertSame([2, 'Create a task'], [(int) $row->current_version, $row->title]);
        $this->assertNotSame($oldPath, $row->storage_path);
        Storage::disk((string) config('documents.disk'))->assertExists($oldPath);   // the old file is kept: the history row points at it
        $this->assertSame([1, 2], DB::table('document_library_history')->where('document_id', $document)->where('entry_type', 'version')->orderBy('version_number')->pluck('version_number')->map(fn ($v) => (int) $v)->all());
        $this->assertSame('A better summary', HelpGuideEntry::where('document_id', DB::table('document_library')->where('source_id', crc32('start-here-tasks'))->value('id'))->value('summary'));
        $renamed = DB::table('document_library')->where('source_id', crc32('post-a-job'))->first();
        $this->assertSame(['Hire somebody', 'Hire somebody.pdf', 1], [$renamed->title, $renamed->original_file_name, (int) $renamed->current_version], 'a rename is not a new version');
        $this->assertSame(5, DB::table('document_library')->count(), 'no document was added');
    }

    public function test_a_guide_that_is_no_longer_in_the_manifest_is_reported_and_never_deleted(): void
    {
        $this->seedGuides(['--manifest' => $this->manifest($this->standard()), '--apply' => true]);
        $before = $this->counts();

        $fewer = array_slice($this->standard(), 0, 3);
        [$code, $out] = $this->seedGuides(['--manifest' => $this->manifest($fewer), '--apply' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertSame(2, substr_count($out, 'NOT IN THE MANIFEST'), $out);
        $this->assertStringContainsString('A draft', $out);
        $this->assertSame($before, $this->counts());
        $this->assertNull(DB::table('document_library')->where('source_id', crc32('draft-guide'))->value('deleted_at'));
    }

    public function test_a_bad_guide_is_reported_on_its_own_and_the_others_are_still_written(): void
    {
        $guides = $this->standard();
        $guides[0]['sha256'] = str_repeat('0', 64);                                            // changed after the manifest was made
        $guides[1]['module_link'] = '/module/nope';                                            // not a module of the master organisation
        $guides[2]['file'] = '../outside.pdf';                                                 // leaves the manifest's folder
        $guides[3]['verified_commit'] = str_repeat('a', 41);                                   // the column holds 40

        [$code, $out] = $this->seedGuides(['--manifest' => $this->manifest($guides), '--apply' => true]);

        $this->assertSame(1, $code, 'a manifest with a bad guide is a failed run');
        $this->assertStringContainsString('REFUSED   start-here-tasks: The file "pdf/start-here-tasks.pdf" does not match its sha256', $out);
        $this->assertStringContainsString('REFUSED   post-a-job', $out);
        $this->assertStringContainsString('REFUSED   draft-guide', $out);
        $this->assertStringContainsString('PROBLEM   create-a-task', $out);
        $this->assertSame(1, DB::table('document_library')->count(), 'only the one good guide was written');
        $this->assertSame(1, DB::table('help_guide_entries')->count());
    }

    public function test_a_document_deleted_in_the_library_is_not_brought_back_by_the_seed(): void
    {
        $this->seedGuides(['--manifest' => $this->manifest($this->standard()), '--apply' => true]);
        DB::table('document_library')->where('source_id', crc32('create-a-task'))->update(['deleted_at' => now()]);
        $before = $this->counts();

        [$code, $out] = $this->seedGuides(['--manifest' => $this->manifest($this->standard()), '--apply' => true]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('PROBLEM   create-a-task: document blocked, placement none', $out);
        $this->assertStringContainsString('The document was deleted in the library', $out);
        $this->assertSame($before, $this->counts());
    }

    public function test_the_rollback_is_a_dry_run_until_apply_and_then_puts_everything_back(): void
    {
        $this->seedGuides(['--manifest' => $this->manifest($this->standard()), '--apply' => true]);
        $document = (int) DB::table('document_library')->where('source_id', crc32('create-a-task'))->value('id');
        $firstPath = (string) DB::table('document_library')->where('id', $document)->value('storage_path');
        $firstChecksum = (string) DB::table('document_library')->where('id', $document)->value('checksum_sha256');
        $afterFirst = $this->counts();

        $changed = $this->standard();
        $changed[1] = $this->mg('create-a-task', 'Create a task', ['place_link' => self::MY_TASKS, 'sort_order' => 1], "%PDF-1.4\n% second edition\n" . str_repeat('y', 60));
        $changed[4]['summary'] = 'Now it is built.';
        $this->seedGuides(['--manifest' => $this->manifest($changed), '--apply' => true]);
        $this->assertCount(2, $this->undoFiles());
        $files = $this->undoFiles();
        sort($files);

        // undo the SECOND run: the new version goes back, the summary goes back, nothing is lost of the first run
        [$dryCode, $dry] = $this->seedGuides(['--rollback' => $files[1]]);
        $this->assertSame(0, $dryCode);
        $this->assertStringContainsString('DRY RUN (nothing is changed)', $dry);
        $this->assertStringContainsString('would put the document ' . $document . ' back to version 1', $dry);
        $this->assertSame(2, (int) DB::table('document_library')->where('id', $document)->value('current_version'), 'a dry rollback changes nothing');

        [$code, $out] = $this->seedGuides(['--rollback' => $files[1], '--apply' => true]);
        $this->assertSame(0, $code, $out);
        $row = DB::table('document_library')->where('id', $document)->first();
        $this->assertSame([1, $firstPath, $firstChecksum], [(int) $row->current_version, $row->storage_path, $row->checksum_sha256]);
        $this->assertSame($afterFirst['history'], DB::table('document_library_history')->count(), 'the version\'s history row is gone');
        $this->assertSame($afterFirst['files'], $this->counts()['files'], 'the second file is gone, the first is back in use');
        $this->assertSame('This feature is not built yet.', HelpGuideEntry::where('document_id', DB::table('document_library')->where('source_id', crc32('not-built'))->value('id'))->value('summary'), 'the summary of the second run is back to what the first run wrote');

        // undo the FIRST run: everything the seed made is gone
        [$code, $out] = $this->seedGuides(['--rollback' => $files[0], '--apply' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertSame(['documents' => 0, 'history' => 0, 'entries' => 0, 'folders' => 0, 'files' => 0], $this->counts());
    }

    public function test_a_document_that_somebody_changed_after_the_run_is_left_alone_by_the_rollback(): void
    {
        $this->seedGuides(['--manifest' => $this->manifest($this->standard()), '--apply' => true]);
        $document = (int) DB::table('document_library')->where('source_id', crc32('create-a-task'))->value('id');
        DB::table('document_library')->where('id', $document)->update(['checksum_sha256' => str_repeat('f', 64)]);
        $file = $this->undoFiles()[0];

        [$code, $out] = $this->seedGuides(['--rollback' => $file, '--apply' => true]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('create-a-task: LEFT ALONE, the document was changed after the seed run wrote it', $out);
        $this->assertNotNull(DB::table('document_library')->where('id', $document)->first());
        $this->assertSame(1, DB::table('document_library')->count(), 'the other four were undone');
    }

    public function test_a_rollback_file_of_another_connection_or_not_ours_is_refused(): void
    {
        $this->seedGuides(['--manifest' => $this->manifest($this->standard()), '--apply' => true]);
        $file = $this->undoFiles()[0];
        $undo = json_decode((string) file_get_contents($file), true);
        $undo['connection'] = 'live';
        file_put_contents($file, json_encode($undo));
        $before = $this->counts();

        [$code, $out] = $this->seedGuides(['--rollback' => $file, '--apply' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('written on the connection "live", not "sqlite"', $out);

        file_put_contents($file, '{"format":"something else"}');
        [$code] = $this->seedGuides(['--rollback' => $file, '--apply' => true]);
        $this->assertSame(1, $code);
        $this->assertSame($before, $this->counts());
    }

    public function test_the_guards_refuse_before_anything_is_touched(): void
    {
        $path = $this->manifest($this->standard());
        $before = $this->counts();

        // a connection that is not listed
        $code = Artisan::call('help:seed-guides', ['--connection' => 'pgsql', '--manifest' => $path, '--apply' => true]);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('is not one this command works on', Artisan::output());

        // a db3 connection needs --i-confirm-db3 as well as --apply (here the in-memory database stands in for db3, by name)
        config(['help_guides.db3_connections' => ['sqlite']]);
        [$code, $out] = $this->seedGuides(['--manifest' => $path, '--apply' => true]);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('--i-confirm-db3', $out);
        $this->assertSame($before, $this->counts());

        // a dry run on db3 is fine: it only reads
        [$code] = $this->seedGuides(['--manifest' => $path]);
        $this->assertSame(0, $code);

        // and the rollback is a write too
        [$code, $out] = $this->seedGuides(['--rollback' => 'whatever.json', '--apply' => true]);
        $this->assertSame(2, $code);

        // with the flag it goes on
        [$code, $out] = $this->seedGuides(['--manifest' => $path, '--apply' => true, '--i-confirm-db3' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertSame(5, DB::table('document_library')->count());
    }

    public function test_a_second_name_for_the_db3_server_is_still_db3(): void
    {
        config([
            'database.connections.live.host' => 'db3.example.test', 'database.connections.live.database' => 'hp',
            'database.connections.zz_alias' => ['driver' => 'mysql', 'host' => 'db3.example.test', 'database' => 'hp'],
            'help_guides.seed_connections' => ['zz_alias'],
        ]);

        $code = Artisan::call('help:seed-guides', ['--connection' => 'zz_alias', '--manifest' => $this->manifest($this->standard()), '--apply' => true]);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('shared live database', Artisan::output());
    }

    public function test_a_manifest_that_cannot_be_read_stops_the_run(): void
    {
        [$code, $out] = $this->seedGuides(['--manifest' => $this->folder . '/nothing.json']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('There is no manifest at', $out);

        file_put_contents($this->folder . '/broken.json', '{not json');
        [$code, $out] = $this->seedGuides(['--manifest' => $this->folder . '/broken.json']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('not valid JSON', $out);
    }

    public function test_the_same_slug_twice_and_a_file_that_is_not_a_pdf_are_refused(): void
    {
        $guides = [$this->mg('one', 'One'), $this->mg('one', 'One again'), $this->mg('word', 'A word file', [], 'PK this is a zip, not a pdf')];

        [$code, $out] = $this->seedGuides(['--manifest' => $this->manifest($guides)]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('The slug is used twice', $out);
        $this->assertStringContainsString('is not a PDF', $out);
        $this->assertSame(1, preg_match_all('/^\s+would\s+one: /m', $out), 'only the first "one" is usable');
    }
}
