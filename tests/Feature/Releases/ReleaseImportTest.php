<?php

namespace Tests\Feature\Releases;

use App\Console\Commands\ReleasesImport;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsReleasesWorld;
use Tests\TestCase;

/**
 * `releases:import` (CONTRACT.md section 7): a dry run writes nothing, a real run is idempotent by version and never overwrites, one transaction per release, the same rules as the
 * editor, the moment and the person of a publication are the server's, and the shared live database needs its own flag before anything else happens.
 *
 * Every run here is on the in-memory test database (`--connection=sqlite`). The live and db3 connections are never opened: their refusals come before any connection is made.
 */
class ReleaseImportTest extends TestCase
{
    use BuildsReleasesWorld;

    /** @var array{id: int, profile: int, tenant: int, h: array<string, string>} */
    private array $owner;

    private string $scratch;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildReleasesWorld();
        $this->owner = $this->owner();
        $this->module('/module/hrit-solutions', 'HRIT Management');

        $this->scratch = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'releases-import-' . uniqid();
        $this->storage = $this->scratch . DIRECTORY_SEPARATOR . 'storage';
        mkdir($this->scratch, 0777, true);
        $this->app->useStoragePath($this->storage);     // the summary line goes here, never into the real storage folder
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->scratch);
        $this->tearDownReleasesWorld();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $overrides */
    private function sample(string $version = '1.0.0', array $overrides = []): array
    {
        return $overrides + [
            'version' => $version, 'title' => 'The first numbered release', 'summary' => 'It is the first. Earlier work is not itemised.', 'release_date' => '2026-12-23',
            'status' => 'published', 'source' => 'github',
            'items' => [
                ['kind' => 'new', 'module_link' => '/module/hrit-solutions', 'title' => 'A new screen', 'detail' => 'It does a thing', 'admin_action' => null, 'refs' => 'hp_erp#666 g2gv0#464'],
                ['kind' => 'fixed', 'module_link' => null, 'title' => 'A fix', 'detail' => null, 'admin_action' => 'Run the update once', 'refs' => null],
            ],
            'docs' => [['slug' => 'how-releases-work', 'title' => 'How releases work', 'module_link' => null, 'body' => "# How releases work\n\nA version is a number."]],
        ];
    }

    /** @param  list<mixed>  $releases */
    private function file(array $releases, string $name = 'seed.json'): string
    {
        $path = $this->scratch . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, json_encode(['releases' => $releases], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

        return $path;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{0: int, 1: string} the exit code and everything the command printed
     */
    private function runImport(string $path, array $options = []): array
    {
        $code = Artisan::call('releases:import', ['file' => $path, '--connection' => 'sqlite'] + $options);

        return [$code, Artisan::output()];
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return [
            'releases' => DB::table('g2g_releases')->count(), 'items' => DB::table('g2g_release_items')->count(),
            'docs' => DB::table('g2g_release_docs')->count(), 'events' => DB::table('g2g_event')->count(),
        ];
    }

    private function summaryLog(): string
    {
        $path = $this->storage . '/app/releases-import/summary.log';

        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    // ─── the dry run ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_dry_run_writes_nothing_at_all_and_says_what_it_would_do(): void
    {
        [$code, $out] = $this->runImport($this->file([$this->sample()]));

        $this->assertSame(0, $code);
        $this->assertStringContainsString('DRY RUN (nothing is written)', $out);
        $this->assertStringContainsString('would create  1.0.0: published, 2 change(s), 1 document(s)', $out);
        $this->assertStringContainsString('1 would be created, 0 kept as they are, 0 refused', $out);
        $this->assertStringContainsString('Nothing was written', $out);
        $this->assertSame(['releases' => 0, 'items' => 0, 'docs' => 0, 'events' => 0], $this->counts());
        $this->assertSame('', $this->summaryLog(), 'a dry run does not even write its summary line');
        $this->assertDirectoryDoesNotExist($this->storage . '/app/releases-import');
    }

    public function test_a_dry_run_judges_with_the_editors_rules_and_names_every_problem(): void
    {
        $bad = $this->sample('1.0', [
            'items' => [['kind' => 'bogus', 'title' => 'x', 'module_link' => '/module/nowhere'], ['kind' => 'new', 'title' => str_repeat('t', 201), 'refs' => 'see PR']],
            'docs' => [['title' => 'No text', 'body' => '']],
        ]);

        [$code, $out] = $this->runImport($this->file([$bad]));

        $this->assertSame(1, $code);
        $this->assertStringContainsString('REFUSED   1.0', $out);
        foreach ([
            'version: Use a version like 1.4.0: three numbers separated by dots, with no leading zeros',
            'items.0.kind: Choose what kind of change this is',
            'items.0.module_link: Choose a module from the list',
            'items.1.title: The title can be at most 200 characters',
            'items.1.refs: Write pull request numbers like hp_erp#677 or g2gv0#472, separated by spaces',
            'docs.0.body: Enter the document text',
        ] as $line) {
            $this->assertStringContainsString($line, $out);
        }
        $this->assertStringContainsString('0 would be created, 0 kept as they are, 1 refused', $out);
        $this->assertSame(0, array_sum($this->counts()));
    }

    public function test_a_title_a_change_or_a_document_with_nothing_in_it_a_person_could_see_is_refused_by_the_importer_as_by_the_editor(): void
    {
        // a file does not pass through the request filters of the editor's route, so what a zero width space or a byte order mark would be there is judged here
        $blank = $this->sample('1.0.0', [
            'title' => "\u{200B}\u{FEFF}",
            'items' => [['kind' => 'new', 'title' => "\u{200E}\u{200F}"], ['kind' => 'new', 'title' => 'Fine', 'detail' => "\u{2060}"]],
            'docs' => [['title' => 'Fine', 'body' => "\u{00A0}\u{200B}"]],
        ]);

        [$code, $out] = $this->runImport($this->file([$blank]), ['--apply' => true, '--as' => (string) $this->owner['id']]);

        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('REFUSED   1.0.0', $out);
        $this->assertStringContainsString('title: Enter the title', $out);
        $this->assertStringContainsString('items.0.title: Enter the title', $out);
        $this->assertStringContainsString('docs.0.body: Enter the document text', $out);
        $this->assertStringNotContainsString('items.1.detail', $out, 'an optional field with nothing in it is simply empty');
        $this->assertSame(0, array_sum($this->counts()), 'nothing was written');
    }

    public function test_the_importer_and_the_editor_say_the_same_thing_about_the_same_mistake(): void
    {
        $id = $this->releases('POST', '', $this->owner, ['version' => '3.0.0', 'title' => 'Editor'])->assertStatus(201)->json('data.id');
        $line = ['kind' => 'new', 'title' => str_repeat('t', 201), 'detail' => str_repeat('d', 601), 'module_link' => '/module/nowhere'];
        $doc = ['title' => 'x', 'body' => str_repeat('b', 200001), 'slug' => 'Not A Slug'];

        $editor = $this->releases('PUT', "/{$id}", $this->owner, ['rev' => 1, 'items' => [$line], 'docs' => [$doc]])->assertStatus(422)->json('errors');
        [, $out] = $this->runImport($this->file([$this->sample('4.0.0', ['items' => [$line], 'docs' => [$doc]])]));

        $this->assertNotEmpty($editor);
        foreach ($editor as $field => $messages) {
            foreach ($messages as $message) {
                $this->assertStringContainsString("{$field}: {$message}", $out, 'the importer says what the editor says');
            }
        }
    }

    // ─── a real run ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_real_run_needs_the_user_id_of_a_platform_owner_and_without_one_nothing_happens(): void
    {
        $file = $this->file([$this->sample()]);
        $reader = $this->person();
        $revoked = $this->owner(self::ORG);
        $this->revokeOwner($revoked);

        [$code, $out] = $this->runImport($file, ['--apply' => true]);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('Writing needs --as=<the user id of a platform owner>', $out);

        foreach ([$reader['id'], $revoked['id'], 987654, 'abc', '0', '-3'] as $as) {
            [$code, $out] = $this->runImport($file, ['--apply' => true, '--as' => (string) $as]);
            $this->assertSame(2, $code, "--as={$as}");
        }
        [$code, $out] = $this->runImport($file, ['--apply' => true, '--as' => (string) $reader['id']]);
        $this->assertStringContainsString("User {$reader['id']} is not a platform owner", $out);

        // a dry run says the same about a name that is wrong
        [$code] = $this->runImport($file, ['--as' => (string) $reader['id']]);
        $this->assertSame(2, $code, 'a dry run checks who it would act as, too');

        $this->assertSame(0, array_sum($this->counts()));
    }

    public function test_a_real_run_writes_the_release_its_changes_its_documents_and_the_audit_as_that_owner(): void
    {
        [$code, $out] = $this->runImport($this->file([$this->sample()]), ['--apply' => true, '--as' => (string) $this->owner['id']]);

        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('APPLY', $out);
        $this->assertMatchesRegularExpression('/CREATED   1\.0\.0 \(id \d+\): published, 2 change\(s\), 1 document\(s\)/', $out);
        $this->assertStringContainsString('1 created, 0 kept as they are, 0 refused', $out);

        $row = $this->row((int) DB::table('g2g_releases')->value('id'));
        $this->assertSame(['1.0.0', 'published', 'github', '2026-12-23', 1, $this->owner['id'], self::NOW, $this->owner['id'], $this->owner['id']], [
            $row['version'], $row['status'], $row['source'], substr((string) $row['release_date'], 0, 10), $row['rev'], $row['published_by'], $row['published_at'], $row['created_by'], $row['updated_by'],
        ], 'published now, by the owner the run was made as');
        $this->assertSame([1, 0, 0], [$row['ver_major'], $row['ver_minor'], $row['ver_patch']]);

        $items = DB::table('g2g_release_items')->orderBy('sort_order')->get();
        $this->assertSame(['A new screen', 'A fix'], $items->pluck('title')->all());
        $this->assertSame([0, 1], $items->pluck('sort_order')->map(fn ($n) => (int) $n)->all());
        $this->assertSame(['/module/hrit-solutions', 'HRIT Management', 'hp_erp#666 g2gv0#464'], [$items[0]->module_link, $items[0]->module_label, $items[0]->refs]);
        $this->assertSame('Run the update once', $items[1]->admin_action);
        $this->assertSame(['how-releases-work', 'How releases work', "# How releases work\n\nA version is a number."], [DB::table('g2g_release_docs')->value('slug'), DB::table('g2g_release_docs')->value('title'), DB::table('g2g_release_docs')->value('body')]);

        foreach (['releases.created', 'releases.published'] as $type) {
            $events = $this->events($type);
            $this->assertCount(1, $events, $type);
            $this->assertSame([1, $this->owner['id'], 'release', (int) $row['id']], [(int) $events[0]->sub_institute_id, (int) $events[0]->actor_id, $events[0]->entity_type, (int) $events[0]->entity_id], $type);
        }
        $this->assertSame('yes', json_decode((string) $this->events('releases.published')[0]->payload, true)['with']['imported']);

        $this->assertMatchesRegularExpression('/^2026-12-23T10:00:00Z connection=sqlite as=' . $this->owner['id'] . ' created=1 kept=0 refused=0 failed=0 file=seed\.json$/m', $this->summaryLog());
    }

    public function test_the_events_of_an_import_carry_no_title_no_change_and_no_document_only_the_version_the_status_and_the_counts(): void
    {
        $upcoming = $this->sample('1.1.0', ['status' => 'upcoming', 'release_date' => '2027-02-01', 'title' => 'Zulu-Imported-Marker', 'summary' => 'Zulu-Imported-Summary']);

        $this->runImport($this->file([$this->sample('1.0.0'), $upcoming]), ['--apply' => true, '--as' => (string) $this->owner['id']]);

        $stored = (string) json_encode(DB::table('g2g_event')->get(), JSON_UNESCAPED_UNICODE);

        foreach (['Zulu-Imported-Marker', 'Zulu-Imported-Summary', 'The first numbered release', 'A new screen', 'It does a thing', 'Run the update once', 'How releases work', 'A version is a number'] as $text) {
            $this->assertStringNotContainsString($text, $stored, "{$text} reached the Audit Log");
        }

        $created = $this->payload($this->events('releases.created')[0]);
        $this->assertSame(['1.0.0', 'published', 'github', 2, 1, 'yes'], [$created['with']['version'], $created['with']['status'], $created['with']['source'], $created['with']['changes'], $created['with']['documents'], $created['with']['imported']]);
        $this->assertArrayNotHasKey('title', $created['with']);

        $scheduled = $this->payload($this->events('releases.scheduled')[0]);
        $this->assertSame(['1.1.0', 'draft', 'upcoming', '2027-02-01', 'yes'], [$scheduled['with']['version'], $scheduled['with']['from'], $scheduled['with']['to'], $scheduled['with']['release_date'], $scheduled['with']['imported']]);
    }

    /** @return array<string, mixed> */
    private function payload(object $event): array
    {
        return json_decode((string) $event->payload, true);
    }

    public function test_an_imported_release_reads_exactly_like_one_written_in_the_editor(): void
    {
        $this->runImport($this->file([$this->sample()]), ['--apply' => true, '--as' => (string) $this->owner['id']]);

        $reader = $this->person(['/module/hrit-solutions' => ['view']]);
        $data = $this->releases('GET', '/1.0.0', $reader)->assertOk()->json('data');

        $this->assertSame(['published', '2026-12-23', '2026-12-23T10:00:00Z', true, 'The first numbered release'], [$data['status'], $data['release_date'], $data['published_at'], $data['is_current'], $data['title']]);
        $this->assertSame(['new' => 1, 'improved' => 0, 'fixed' => 1, 'security' => 0, 'deprecated' => 0, 'removed' => 0], $data['counts']);
        $this->assertSame([1, 1], [$data['admin_actions'], count($data['docs'])]);
        $this->assertNull($data['items'][0]['refs'], 'the pull request numbers are for platform owners');
        $this->assertSame('hp_erp#666 g2gv0#464', $this->releases('GET', '/1.0.0', $this->owner)->json('data.items.0.refs'));
        $this->assertSame("# How releases work\n\nA version is a number.", $this->releases('GET', '/1.0.0/docs/how-releases-work', $reader)->json('data.body'));
    }

    public function test_a_second_run_creates_nothing_and_never_overwrites_what_is_there(): void
    {
        $options = ['--apply' => true, '--as' => (string) $this->owner['id']];
        $this->runImport($this->file([$this->sample()]), $options);
        $before = $this->counts();
        $stored = DB::table('g2g_releases')->first();

        $changed = $this->sample('1.0.0', ['title' => 'A different title', 'items' => [['kind' => 'removed', 'title' => 'Another line']], 'docs' => [], 'status' => 'draft']);
        [$code, $out] = $this->runImport($this->file([$changed]), $options);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('kept      1.0.0: already there, left exactly as it is', $out);
        $this->assertStringContainsString('0 created, 1 kept as they are, 0 refused', $out);
        $this->assertSame($before, $this->counts(), 'not one row more, not one event more');
        $this->assertEquals($stored, DB::table('g2g_releases')->first(), 'the release is exactly as it was');
        $this->assertSame('A new screen', DB::table('g2g_release_items')->orderBy('sort_order')->value('title'));

        $this->assertCount(2, array_filter(explode("\n", $this->summaryLog())), 'one summary line per real run');
        $this->assertStringContainsString('created=0 kept=1 refused=0', $this->summaryLog());

        // and a dry run of the same file says "kept", not "would create"
        [, $dry] = $this->runImport($this->file([$changed]));
        $this->assertStringContainsString('kept      1.0.0', $dry);
        $this->assertStringNotContainsString('would create', $dry);
    }

    public function test_a_version_that_was_written_in_the_editor_is_kept_too(): void
    {
        $this->releases('POST', '', $this->owner, ['version' => '1.0.0', 'title' => 'By hand'])->assertStatus(201);

        [$code, $out] = $this->runImport($this->file([$this->sample()]), ['--apply' => true, '--as' => (string) $this->owner['id']]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('kept      1.0.0', $out);
        $this->assertSame('By hand', DB::table('g2g_releases')->value('title'));
    }

    public function test_every_release_is_its_own_transaction_a_refused_one_does_not_stop_the_good_ones_and_leaves_nothing(): void
    {
        $file = $this->file([
            $this->sample('1.0.0'),
            $this->sample('1.1.0', ['items' => [['kind' => 'bogus', 'title' => 'x']]]),
            $this->sample('1.2.0'),
            'not a release',
        ]);

        [$code, $out] = $this->runImport($file, ['--apply' => true, '--as' => (string) $this->owner['id']]);

        $this->assertSame(1, $code);
        $this->assertSame(['1.0.0', '1.2.0'], DB::table('g2g_releases')->orderBy('ver_minor')->pluck('version')->all());
        $this->assertStringContainsString('REFUSED   1.1.0', $out);
        $this->assertStringContainsString('items.0.kind: Choose what kind of change this is', $out);
        $this->assertStringContainsString('REFUSED   #4: a release must be an object', $out);
        $this->assertStringContainsString('2 created, 0 kept as they are, 2 refused', $out);
        $this->assertSame(0, DB::table('g2g_release_items')->whereNotIn('release_id', DB::table('g2g_releases')->pluck('id'))->count(), 'no orphan');
    }

    public function test_an_unexpected_failure_leaves_nothing_of_that_release_says_so_and_stops(): void
    {
        DB::unprepared("CREATE TRIGGER boom BEFORE INSERT ON g2g_release_docs WHEN NEW.slug = 'boom' BEGIN SELECT RAISE(ABORT, 'boom'); END");
        $file = $this->file([
            $this->sample('1.0.0'),
            $this->sample('1.1.0', ['docs' => [['slug' => 'boom', 'title' => 'Boom', 'body' => 'x']]]),
            $this->sample('1.2.0'),
        ]);

        [$code, $out] = $this->runImport($file, ['--apply' => true, '--as' => (string) $this->owner['id']]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('FAILED    1.1.0: nothing of it was written', $out);
        $this->assertStringContainsString('Stopping here', $out);
        $this->assertStringContainsString('1 created, 0 kept as they are, 0 refused, 1 failed', $out);
        $this->assertSame(['1.0.0'], DB::table('g2g_releases')->pluck('version')->all(), 'the one before is kept, the failed one is not there, the one after was not tried');
        $this->assertSame(2, DB::table('g2g_release_items')->count(), 'not a line of the failed release');
        $this->assertSame(1, DB::table('g2g_release_docs')->count());
        $this->assertSame(0, DB::table('g2g_event')->where('entity_id', '<>', DB::table('g2g_releases')->value('id'))->count());
        $this->assertStringContainsString('created=1 kept=0 refused=0 failed=1', $this->summaryLog());
    }

    public function test_the_same_version_twice_in_one_file_is_refused_the_second_time(): void
    {
        [$code, $out] = $this->runImport($this->file([$this->sample('1.0.0'), $this->sample('1.0.0', ['title' => 'Again'])]), ['--apply' => true, '--as' => (string) $this->owner['id']]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('REFUSED   1.0.0: the file lists this version twice', $out);
        $this->assertSame(['The first numbered release'], DB::table('g2g_releases')->pluck('title')->all());
    }

    // ─── what the file may and may not decide ──────────────────────────────────────────────────────────────────────────────────────

    public function test_the_file_cannot_decide_the_moment_the_person_or_the_numbers_of_a_publication(): void
    {
        $release = $this->sample('1.0.0', ['published_at' => '2020-01-01 00:00:00', 'published_by' => 999, 'rev' => 77, 'created_by' => 999, 'withdrawn_at' => '2020-01-01 00:00:00', 'id' => 5]);

        $this->runImport($this->file([$release]), ['--apply' => true, '--as' => (string) $this->owner['id']]);

        $row = DB::table('g2g_releases')->first();
        $this->assertSame([self::NOW, $this->owner['id'], 1, $this->owner['id'], null], [$row->published_at, (int) $row->published_by, (int) $row->rev, (int) $row->created_by, $row->withdrawn_at]);
    }

    public function test_status_and_source_are_checked_a_draft_is_the_default_and_an_upcoming_release_needs_a_date(): void
    {
        $file = $this->file([
            $this->sample('1.0.0', ['status' => 'withdrawn']),
            $this->sample('1.1.0', ['source' => 'svn']),
            $this->sample('1.2.0', ['status' => 'upcoming', 'release_date' => null]),
            $this->sample('1.3.0', ['status' => 'upcoming', 'release_date' => '2027-02-01']),
            array_diff_key($this->sample('1.4.0'), ['status' => 1, 'source' => 1, 'release_date' => 1]),
            $this->sample('1.5.0', ['release_date' => null]),
        ]);

        [$code, $out] = $this->runImport($file, ['--apply' => true, '--as' => (string) $this->owner['id']]);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('status: Use draft, upcoming or published', $out);
        $this->assertStringContainsString('source: Use manual or github', $out);
        $this->assertStringContainsString('release_date: An upcoming release needs a release date', $out);

        $rows = DB::table('g2g_releases')->orderBy('ver_minor')->get()->keyBy('version');
        $this->assertSame(['1.3.0', '1.4.0', '1.5.0'], $rows->keys()->all());
        $this->assertSame(['upcoming', 'github', null, '2027-02-01'], [$rows['1.3.0']->status, $rows['1.3.0']->source, $rows['1.3.0']->published_at, substr((string) $rows['1.3.0']->release_date, 0, 10)], 'the file said github');
        $this->assertSame(['draft', 'manual', null, null], [$rows['1.4.0']->status, $rows['1.4.0']->source, $rows['1.4.0']->published_at, $rows['1.4.0']->release_date], 'a draft and by hand unless the file says otherwise');
        $this->assertSame('2026-12-23', substr((string) $rows['1.5.0']->release_date, 0, 10), 'published with no date: today');

        $this->assertCount(1, $this->events('releases.scheduled'));
        $this->assertCount(1, $this->events('releases.published'));
        $this->assertCount(3, $this->events('releases.created'));
    }

    // ─── the file and the connection ───────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_file_that_cannot_be_used_is_refused_before_anything_happens(): void
    {
        $cases = [
            'no such file' => [$this->scratch . '/missing.json', 'There is no readable file'],
            'not json' => [$this->writeRaw('not json {'), 'The file is not valid JSON'],
            'a list' => [$this->writeRaw('[1, 2]'), 'The file must be {"releases": [ ... ]}'],
            'no releases key' => [$this->writeRaw('{"items": []}'), 'The file must be {"releases": [ ... ]}'],
            'releases is not a list' => [$this->writeRaw('{"releases": {"a": 1}}'), 'The file must be {"releases": [ ... ]}'],
            'releases is not an array' => [$this->writeRaw('{"releases": "x"}'), 'The file must be {"releases": [ ... ]}'],
            'too many' => [$this->writeRaw(json_encode(['releases' => array_fill(0, 101, ['version' => '1.0.0'])])), 'more than 100 releases'],
            'too large' => [$this->writeRaw(json_encode(['releases' => [['version' => '1.0.0', 'summary' => str_repeat('x', 5300000)]]])), 'larger than 5 MB'],
        ];

        foreach ($cases as $name => [$path, $message]) {
            [$code, $out] = $this->runImport($path, ['--apply' => true, '--as' => (string) $this->owner['id']]);

            $this->assertSame(2, $code, $name);
            $this->assertStringContainsString($message, $out, $name);
            $this->assertStringContainsString('Nothing was done', $out, $name);
        }

        $this->assertSame(0, array_sum($this->counts()));
    }

    public function test_a_file_that_starts_with_a_byte_order_mark_is_read(): void
    {
        $path = $this->writeRaw("\xEF\xBB\xBF" . json_encode(['releases' => [$this->sample()]]));

        [$code] = $this->runImport($path);

        $this->assertSame(0, $code);
    }

    private function writeRaw(string $content): string
    {
        $path = $this->scratch . DIRECTORY_SEPARATOR . uniqid('raw') . '.json';
        file_put_contents($path, $content);

        return $path;
    }

    public function test_a_connection_that_is_not_one_of_the_four_is_refused(): void
    {
        foreach (['mariadb', 'nonsense', 'mysql_Dev', ''] as $connection) {
            $code = Artisan::call('releases:import', ['file' => $this->file([$this->sample()]), '--connection' => $connection]);

            $this->assertSame(2, $code, $connection);
            $this->assertStringContainsString('is not one this command works on', Artisan::output());
        }
    }

    public function test_the_shared_live_database_needs_its_own_flag_before_anything_else_happens(): void
    {
        foreach (['live', 'db3'] as $connection) {
            $code = Artisan::call('releases:import', ['file' => $this->file([$this->sample()]), '--connection' => $connection, '--apply' => true, '--as' => '1']);
            $out = Artisan::output();

            $this->assertSame(2, $code, $connection);
            $this->assertStringContainsString('is the shared live database (db3)', $out);
            $this->assertStringContainsString('--i-confirm-db3', $out);
            $this->assertStringNotContainsString('APPLY', $out, 'it never got as far as saying it was applying');
        }

        $this->assertSame(0, array_sum($this->counts()));
    }

    public function test_a_second_name_for_the_same_server_as_live_is_live(): void
    {
        config([
            'database.connections.live.host' => 'db.example.invalid', 'database.connections.live.database' => 'shared',
            'database.connections.mysql.host' => 'db.example.invalid', 'database.connections.mysql.database' => 'shared',
        ]);

        $code = Artisan::call('releases:import', ['file' => $this->file([$this->sample()]), '--connection' => 'mysql', '--apply' => true, '--as' => '1']);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('is the shared live database (db3)', Artisan::output());
    }

    public function test_only_the_live_names_and_a_second_name_for_the_same_server_count_as_the_shared_live_database(): void
    {
        config([
            'database.connections.live.host' => 'db.example.invalid', 'database.connections.live.database' => 'shared',
            'database.connections.db3.host' => 'db.example.invalid', 'database.connections.db3.database' => 'shared',
            'database.connections.mysql.host' => 'dev.example.invalid', 'database.connections.mysql.database' => 'shared',
        ]);

        $command = new ReleasesImport();
        $isDb3 = new \ReflectionMethod($command, 'isDb3');
        $isDb3->setAccessible(true);

        $this->assertTrue($isDb3->invoke($command, 'live'));
        $this->assertTrue($isDb3->invoke($command, 'db3'));
        $this->assertFalse($isDb3->invoke($command, 'mysql'), 'the dev database is another server');
        $this->assertFalse($isDb3->invoke($command, 'sqlite'), 'a database with no host');

        config(['database.connections.mysql.host' => 'db.example.invalid', 'database.connections.mysql.database' => 'another']);
        $this->assertFalse($isDb3->invoke($command, 'mysql'), 'the same server but another database is not the live one');

        config(['database.connections.mysql.database' => 'shared']);
        $this->assertTrue($isDb3->invoke($command, 'mysql'), 'the same server and the same database');

        config(['database.connections.live.host' => '', 'database.connections.db3.host' => '', 'database.connections.mysql.host' => '']);
        $this->assertFalse($isDb3->invoke($command, 'mysql'), 'two empty hosts are not the same server');
    }

    public function test_an_owner_who_belongs_to_no_organisation_cannot_be_the_one_a_run_is_made_as(): void
    {
        $homeless = $this->owner(self::ORG, ['sub_institute_id' => null]);

        [$code, $out] = $this->runImport($this->file([$this->sample()]), ['--apply' => true, '--as' => (string) $homeless['id']]);

        $this->assertSame(2, $code);
        $this->assertStringContainsString('belongs to no organisation', $out);
        $this->assertStringContainsString('Nothing was done', $out);
        $this->assertSame(0, array_sum($this->counts()));
    }

    public function test_the_release_tables_must_be_there(): void
    {
        Schema::drop('g2g_release_docs');

        [$code, $out] = $this->runImport($this->file([$this->sample()]));

        $this->assertSame(2, $code);
        $this->assertStringContainsString('The release tables are not on connection sqlite', $out);
        $this->assertStringContainsString('2027_01_26_090000_create_release_tables.php', $out);
    }

    public function test_the_default_connection_is_the_one_it_was_before_the_run_whatever_happens(): void
    {
        $before = DB::getDefaultConnection();

        $this->runImport($this->file([$this->sample()]), ['--apply' => true, '--as' => (string) $this->owner['id']]);
        $this->runImport($this->scratch . '/missing.json');
        Schema::drop('g2g_release_docs');
        $this->runImport($this->file([$this->sample('2.0.0')]));

        $this->assertSame($before, DB::getDefaultConnection());
    }
}
