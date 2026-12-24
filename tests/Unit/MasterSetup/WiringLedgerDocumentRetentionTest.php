<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\DocumentRetentionArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Http\Controllers\Documents\DocumentFolderController;
use App\Http\Controllers\Documents\DocumentLibraryController;
use App\Http\Controllers\Documents\DocumentStarController;
use App\Http\Controllers\Documents\MyDepartmentDocumentsController;
use App\Services\Documents\DocumentRetention;
use App\Services\Documents\Search\DocumentSearchService;
use App\Support\RoleKey;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "No setting without a reader", proved by flipping, for the area Keeping time of documents (the twin of `WiringLedgerCredentialRemindersTest`).
 *
 * Each setting names the `Class::method` list that obeys it. This test takes the setting, sets it to two different values (through the area's own cleaning, so both are values a person
 * could really save), SAVES each as the organisation's version, and asks EVERY reader the setting names the same question twice: the answers must differ.
 *   - a setting with no flip case fails `test_every_setting_of_the_area_has_a_flip_case`,
 *   - a reader a setting names that this test does not flip (and one it flips that the setting does not name) fails `test_each_setting_is_flipped_through_exactly_the_readers_it_names`,
 *   - a reader that ignores its setting fails `test_flipping_a_setting_changes_what_its_reader_does`.
 * The readers are the real ones, in the world they run in (in-memory sqlite): the lookup, the two words of a row and the filter's cut-off, the library's own list, an employee's list, one
 * document, the recently opened, the search (through its controller and on its own), the department's list and its folders, the starred and the folder browser. Every one is asked about
 * ONE document a person put in the library 400 days ago: over when the keeping time is 365 days, not over when it is 730.
 *
 * The organisation under test is T. Where a controller identifies its caller from a token, this test says who is calling (user 61 of T, who owns the document): the method the setting names
 * is the one that is called. "Today" is pinned to 1 Jan 2028, 10:00 UTC.
 */
class WiringLedgerDocumentRetentionTest extends TestCase
{
    /** The organisation under test: a sentinel; every table below is this test's own in-memory one. */
    public const T = 7701;

    public const USER = 61;

    public const DEPARTMENT = 5;

    /** A day long before the pinned today, so the saved version is in force. */
    private const LONG_AGO = '2020-01-01';

    private DocumentRetentionArea $area;

    private PolicyStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2028-01-01 10:00:00', 'UTC'));
        RoleKey::flushCache();
        $this->buildWorld();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();

        $this->area = new DocumentRetentionArea();
        $this->store = new PolicyStore();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        RoleKey::flushCache();
        parent::tearDown();
    }

    /** The library's own tables (a superset of the columns the readers touch), the person who asks and the department they are in. */
    private function buildWorld(): void
    {
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        Schema::create('tbluser', function ($t) {
            $t->unsignedBigInteger('id')->primary();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_profile_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        DB::table('tbluserprofilemaster')->insert(['id' => 1, 'name' => 'Employee', 'role_key' => 'employee', 'sub_institute_id' => self::T]);
        DB::table('tbluser')->insert(['id' => self::USER, 'sub_institute_id' => self::T, 'user_profile_id' => 1, 'department_id' => self::DEPARTMENT, 'first_name' => 'Asha', 'last_name' => 'Rao']);

        Schema::create('document_library', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('owner_id');
            $t->unsignedBigInteger('folder_id')->nullable();
            $t->string('title')->nullable();
            $t->string('original_file_name')->nullable();
            $t->string('mime_type')->nullable();
            $t->unsignedBigInteger('size')->nullable();
            $t->string('category')->nullable();
            $t->string('document_type')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->date('document_date')->nullable();
            $t->string('period_label')->nullable();
            $t->string('visibility')->nullable();
            $t->text('view_principals')->nullable();
            $t->text('tags')->nullable();
            $t->string('processing_status')->nullable();
            $t->string('processing_step')->nullable();
            $t->string('source_system')->nullable();
            $t->longText('extracted_text')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('document_library_history', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('document_id');
            $t->string('entry_type')->nullable();
            $t->string('action')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('document_library_stars', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('document_id');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('document_folders', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('name')->nullable();
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('visibility')->nullable();
            $t->integer('sort_order')->default(0);
            $t->timestamp('created_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
    }

    // ── the world and a version ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The one document every reader is asked about: a person's own, in their department, added `$daysAgo` days before today; and what the recent and starred lists need to find it.
     */
    private function addedDaysAgo(int $daysAgo): void
    {
        foreach (['document_library', 'document_library_history', 'document_library_stars'] as $table) {
            DB::table($table)->delete();
        }
        $added = CarbonImmutable::now()->subDays($daysAgo)->format('Y-m-d H:i:s');

        DB::table('document_library')->insert([
            'id' => 1, 'sub_institute_id' => self::T, 'owner_id' => self::USER, 'folder_id' => null, 'title' => 'Offer letter', 'original_file_name' => 'offer.pdf',
            'mime_type' => 'application/pdf', 'size' => 10, 'category' => 'personnel', 'document_type' => 'offer_letter', 'department_id' => self::DEPARTMENT,
            'visibility' => 'private', 'processing_status' => 'done', 'source_system' => null, 'created_by' => self::USER, 'created_at' => $added, 'updated_at' => $added,
        ]);
        DB::table('document_library_history')->insert(['document_id' => 1, 'entry_type' => 'audit', 'action' => 'downloaded', 'created_by' => self::USER, 'created_at' => $added]);
        DB::table('document_library_stars')->insert(['user_id' => self::USER, 'document_id' => 1, 'created_at' => $added]);
    }

    /**
     * Save the cleaned number as the organisation's own version (replacing any earlier flip), then check the lookup sees it.
     *
     * @param  array<string, mixed>  $clean
     */
    private function saved(array $clean): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->delete();   // the test's own reset; the application never deletes a version
        $this->store->append(self::T, DocumentRetention::AREA, Scope::ORGANISATION, '', Version::SET, $clean, self::LONG_AGO, self::LONG_AGO, null, 1);

        $this->assertSame($clean['keep_days'] ?? null, (new DocumentRetention())->keepDaysFor(self::T), 'the flipped version is read through the organisation level');
    }

    /**
     * The number the flip starts from, with the one setting under test set to `$value`, cleaned by the area itself so only values a person could really save are ever used.
     *
     * @return array<string, mixed>
     */
    private function cleanWith(string $key, mixed $value): array
    {
        return $this->area->normalise(self::T, [$key => $value]);
    }

    // ── the readers, each asked its own question ──────────────────────────────────────────────────────────────────────────────────

    /** The controllers know their caller from a token; here the caller is user 61 of T. */
    private function identity(): array
    {
        return ['user' => (object) ['id' => self::USER], 'user_id' => self::USER, 'sub_institute_id' => self::T];
    }

    private function library(): DocumentLibraryController
    {
        return new class($this->identity()) extends DocumentLibraryController {
            public function __construct(private array $who) {}

            protected function resolveApiIdentity(Request $request)
            {
                return $this->who;
            }
        };
    }

    private function department(): MyDepartmentDocumentsController
    {
        return new class($this->identity()) extends MyDepartmentDocumentsController {
            public function __construct(private array $who) {}

            protected function resolveApiIdentity(Request $request)
            {
                return $this->who;
            }
        };
    }

    private function stars(): DocumentStarController
    {
        return new class($this->identity()) extends DocumentStarController {
            public function __construct(private array $who) {}

            protected function resolveApiIdentity(Request $request)
            {
                return $this->who;
            }
        };
    }

    private function folders(): DocumentFolderController
    {
        return new class($this->identity()) extends DocumentFolderController {
            public function __construct(private array $who) {}

            protected function resolveApiIdentity(Request $request)
            {
                return $this->who;
            }
        };
    }

    /** What a row of a list says about its keeping time: the two words, or `none` when the row carries no such key (nothing saved). */
    private static function words(?array $row): mixed
    {
        if ($row === null) {
            return 'no row';
        }

        return array_key_exists('retention_over', $row) ? [$row['retention_due_on'], $row['retention_over']] : 'none';
    }

    private function viaKeepDays(int $daysAgo): ?int
    {
        return (new DocumentRetention())->keepDaysFor(self::T);
    }

    /** The two words the lookup gives a row added `$daysAgo` days ago. */
    private function viaMarked(int $daysAgo): mixed
    {
        $row = ['id' => 1, 'source_system' => null, 'created_at' => CarbonImmutable::now()->subDays($daysAgo)->format('Y-m-d H:i:s')];

        return self::words(app(DocumentRetention::class)->marked(self::T, $row));
    }

    private function viaOverBefore(int $daysAgo): ?string
    {
        return (new DocumentRetention())->overBeforeFor(self::T);
    }

    private function viaMine(int $daysAgo): mixed
    {
        $this->addedDaysAgo($daysAgo);

        return self::words($this->library()->mine(Request::create('/api/account/documents', 'GET'))->getData(true)['data'][0] ?? null);
    }

    private function viaForEmployee(int $daysAgo): mixed
    {
        $this->addedDaysAgo($daysAgo);

        return self::words($this->library()->forEmployee(Request::create('/api/employees-management/' . self::USER . '/documents', 'GET'), self::USER)->getData(true)['data'][0] ?? null);
    }

    private function viaShow(int $daysAgo): mixed
    {
        $this->addedDaysAgo($daysAgo);

        return self::words($this->library()->show(Request::create('/api/documents/1', 'GET'), 1)->getData(true)['data'] ?? null);
    }

    private function viaRecent(int $daysAgo): mixed
    {
        $this->addedDaysAgo($daysAgo);

        return self::words($this->library()->recent(Request::create('/api/documents/recent', 'GET'))->getData(true)['data'][0] ?? null);
    }

    /** The search endpoint with its filter on: how many documents are over, and the words of the first row. */
    private function viaSearch(int $daysAgo): mixed
    {
        $this->addedDaysAgo($daysAgo);
        $answer = $this->library()->search(Request::create('/api/documents', 'GET', ['retention' => 'over']))->getData(true);

        return [$answer['meta']['total'], self::words($answer['data'][0] ?? null)];
    }

    /** The search endpoint with no filter: the words of the first row. */
    private function viaSearchRows(int $daysAgo): mixed
    {
        $this->addedDaysAgo($daysAgo);

        return self::words($this->library()->search(Request::create('/api/documents', 'GET'))->getData(true)['data'][0] ?? null);
    }

    /** The search service on its own, filter on: how many are over, and the words of the first row. */
    private function viaService(int $daysAgo): mixed
    {
        $this->addedDaysAgo($daysAgo);
        $answer = (new DocumentSearchService())->search(['retention' => 'over'], self::T, self::USER, self::DEPARTMENT);

        return [$answer['total'], self::words($answer['data'][0] ?? null)];
    }

    private function viaServiceRows(int $daysAgo): mixed
    {
        $this->addedDaysAgo($daysAgo);
        $answer = (new DocumentSearchService())->search([], self::T, self::USER, self::DEPARTMENT);

        return [$answer['total'], self::words($answer['data'][0] ?? null)];
    }

    private function viaDepartment(int $daysAgo): mixed
    {
        $this->addedDaysAgo($daysAgo);

        return self::words($this->department()->index(Request::create('/api/account/department-documents', 'GET'))->getData(true)['data'][0] ?? null);
    }

    private function viaDepartmentFolders(int $daysAgo): mixed
    {
        $this->addedDaysAgo($daysAgo);

        return self::words($this->department()->folderIndex(Request::create('/api/account/department-documents/folders', 'GET'))->getData(true)['data']['documents'][0] ?? null);
    }

    private function viaStarred(int $daysAgo): mixed
    {
        $this->addedDaysAgo($daysAgo);

        return self::words($this->stars()->starred(Request::create('/api/documents/starred', 'GET'))->getData(true)['data'][0] ?? null);
    }

    private function viaFolderBrowser(int $daysAgo): mixed
    {
        $this->addedDaysAgo($daysAgo);

        return self::words($this->folders()->index(Request::create('/api/documents/folders', 'GET'))->getData(true)['data']['documents'][0] ?? null);
    }

    // ── the cases ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * setting key => value A, value B, the days ago the document was added (between the two) and every reader the setting names with what it is asked, given those days
     *
     * @return array<string, array{a: mixed, b: mixed, probe: int, readers: array<string, callable(int): mixed>}>
     */
    private function cases(): array
    {
        $library = DocumentLibraryController::class;

        return [
            // a document added 400 days ago is over when the keeping time is 365 days and not over when it is 730
            'keep_days' => ['a' => 365, 'b' => 730, 'probe' => 400, 'readers' => [
                DocumentRetention::class . '::keepDaysFor' => fn (int $d) => $this->viaKeepDays($d),
                DocumentRetention::class . '::marked' => fn (int $d) => $this->viaMarked($d),
                DocumentRetention::class . '::overBeforeFor' => fn (int $d) => $this->viaOverBefore($d),
                $library . '::mine' => fn (int $d) => $this->viaMine($d),
                $library . '::forEmployee' => fn (int $d) => $this->viaForEmployee($d),
                $library . '::show' => fn (int $d) => $this->viaShow($d),
                $library . '::recent' => fn (int $d) => $this->viaRecent($d),
                $library . '::search' => fn (int $d) => $this->viaSearch($d),
                DocumentSearchService::class . '::search' => fn (int $d) => $this->viaService($d),
                MyDepartmentDocumentsController::class . '::index' => fn (int $d) => $this->viaDepartment($d),
                MyDepartmentDocumentsController::class . '::folderIndex' => fn (int $d) => $this->viaDepartmentFolders($d),
                DocumentStarController::class . '::starred' => fn (int $d) => $this->viaStarred($d),
                DocumentFolderController::class . '::index' => fn (int $d) => $this->viaFolderBrowser($d),
            ]],
        ];
    }

    // ── the tests ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_setting_of_the_area_has_a_flip_case(): void
    {
        $declared = array_map(static fn (SettingDef $s) => $s->key, $this->area->settings());
        $cased = array_keys($this->cases());

        sort($declared);
        sort($cased);

        $this->assertSame($declared, $cased, 'a setting added to the area needs a flip case here (and a reader); a flip case for a setting that is gone must go');
        $this->assertSame(['keep_days'], $declared);
    }

    public function test_each_setting_is_flipped_through_exactly_the_readers_it_names(): void
    {
        $byKey = [];
        foreach ($this->area->settings() as $setting) {
            $byKey[$setting->key] = $setting;
        }

        foreach ($this->cases() as $key => $case) {
            $named = $byKey[$key]->readers;
            $flipped = array_keys($case['readers']);
            sort($named);
            sort($flipped);

            $this->assertSame($named, $flipped, "{$key}: every reader it names is flipped here, and nothing is flipped that it does not name");
        }
    }

    public function test_every_reader_a_setting_names_exists(): void
    {
        foreach ($this->area->settings() as $setting) {
            $this->assertNotSame([], $setting->readers, "{$setting->key} names a reader");
            foreach ($setting->readers as $reader) {
                $this->assertTrue(DocumentRetentionArea::readerExists($reader), "{$reader} exists");
            }
        }
        $this->assertSame([], $this->area->missingReaders());
    }

    /** @return array<string, array{0: string}> */
    public static function settingKeys(): array
    {
        $out = [];
        foreach ((new DocumentRetentionArea())->settings() as $setting) {
            $out[$setting->key] = [$setting->key];
        }

        return $out;
    }

    #[DataProvider('settingKeys')]
    public function test_flipping_a_setting_changes_what_its_reader_does(string $key): void
    {
        $case = $this->cases()[$key];

        foreach ($case['readers'] as $reader => $observe) {
            $this->saved($this->cleanWith($key, $case['a']));
            $withA = $observe($case['probe']);
            $this->saved($this->cleanWith($key, $case['b']));
            $withB = $observe($case['probe']);

            $this->assertNotEquals($withA, $withB, "setting {$key} to " . json_encode($case['a']) . ' or ' . json_encode($case['b']) . " gives the same answer from {$reader}: nothing reads it");
        }
    }

    public function test_the_same_value_gives_the_same_answer_so_a_difference_is_the_settings(): void
    {
        foreach ($this->cases() as $key => $case) {
            foreach ($case['readers'] as $reader => $observe) {
                $this->saved($this->cleanWith($key, $case['a']));
                $first = $observe($case['probe']);
                $this->saved($this->cleanWith($key, $case['a']));

                $this->assertEquals($first, $observe($case['probe']), "{$key} through {$reader}: the reader is steady for one value");
            }
        }
    }

    public function test_the_answers_of_the_flip_are_the_hand_worked_ones(): void
    {
        // today is 1 Jan 2028; the document was added 400 days before: 27 Nov 2026 (10:00 UTC, 15:30 in Kolkata)
        // a year: due 27 Nov 2027, over. Two years: due 26 Nov 2028 (a leap day in between), not over.
        $this->saved($this->cleanWith('keep_days', 365));
        $over = ['2027-11-27', true];
        $this->assertSame(365, $this->viaKeepDays(400));
        $this->assertSame($over, $this->viaMarked(400));
        $this->assertSame('2026-12-31 18:30:00', $this->viaOverBefore(400));
        foreach (['viaMine', 'viaForEmployee', 'viaShow', 'viaRecent', 'viaSearchRows', 'viaDepartment', 'viaDepartmentFolders', 'viaStarred', 'viaFolderBrowser'] as $reader) {
            $this->assertSame($over, $this->{$reader}(400), $reader);
        }
        $this->assertSame([1, $over], $this->viaSearch(400));
        $this->assertSame([1, $over], $this->viaService(400));

        $this->saved($this->cleanWith('keep_days', 730));
        $notOver = ['2028-11-26', false];
        $this->assertSame(730, $this->viaKeepDays(400));
        $this->assertSame($notOver, $this->viaMarked(400));
        $this->assertSame('2025-12-31 18:30:00', $this->viaOverBefore(400));
        foreach (['viaMine', 'viaForEmployee', 'viaShow', 'viaRecent', 'viaSearchRows', 'viaDepartment', 'viaDepartmentFolders', 'viaStarred', 'viaFolderBrowser'] as $reader) {
            $this->assertSame($notOver, $this->{$reader}(400), $reader);
        }
        $this->assertSame([0, 'no row'], $this->viaSearch(400), 'nothing is over, so the filter finds nothing');
        $this->assertSame([0, 'no row'], $this->viaService(400));
    }

    public function test_nothing_saved_every_reader_says_exactly_what_it_said_before_this_area_existed(): void
    {
        $this->assertNull($this->viaKeepDays(400));
        $this->assertSame('none', $this->viaMarked(400), 'the row comes back with no key added');
        $this->assertNull($this->viaOverBefore(400));
        foreach (['viaMine', 'viaForEmployee', 'viaShow', 'viaRecent', 'viaSearchRows', 'viaDepartment', 'viaDepartmentFolders', 'viaStarred', 'viaFolderBrowser'] as $reader) {
            $this->assertSame('none', $this->{$reader}(400), "{$reader}: no key on the row");
        }
        $this->assertSame([1, 'none'], $this->viaServiceRows(400), 'the service lists the document as before');
        $this->assertSame([0, 'no row'], $this->viaSearch(400), 'asking for "over" when nothing is marked finds nothing');
    }

    public function test_the_wiring_ledger_command_lists_every_reader_of_the_area_and_names_this_class_as_its_flip_test(): void
    {
        $exit = Artisan::call('master-setup:wiring', ['--csv' => true]);
        $lines = array_values(array_filter(explode("\n", Artisan::output()), static fn (string $line): bool => str_starts_with($line, '"documents.retention"')));

        $pairs = 0;
        foreach ($this->area->settings() as $setting) {
            $pairs += count($setting->readers);
        }

        $this->assertIsInt($exit);
        $this->assertCount($pairs, $lines, 'one line for every setting and reader');
        foreach ($lines as $line) {
            $this->assertStringContainsString('","yes","WiringLedgerDocumentRetentionTest::test_flipping_a_setting_changes_what_its_reader_does with data set "', $line, 'the reader exists and the flip test is named');
        }
    }
}
