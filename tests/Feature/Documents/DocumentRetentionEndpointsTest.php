<?php

namespace Tests\Feature\Documents;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\Documents\DocumentRetention;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsRolePermissionsWorld;
use Tests\TestCase;

/**
 * Every endpoint that returns a document of the library, through the REAL routes, middleware and controllers (in-memory sqlite): what a row says about its keeping time (Master Setup >
 * Keeping time of documents) for an organisation that has a number, and that an organisation with nothing saved (or one that opened the screen and cleared the box) is answered byte for
 * byte as it always was.
 *
 * "Today" is pinned to 1 Jan 2028, 10:00 UTC, which is 15:30 on 1 Jan 2028 in Kolkata, the organisation's timezone. The keeping time is 365 days. Everything below is owned by e1 (user 4)
 * of T, and was added at the stored (UTC) times in `seedDocuments()`.
 */
class DocumentRetentionEndpointsTest extends TestCase
{
    use BuildsRolePermissionsWorld;

    /** @var array<string,string> */
    private array $tokens = [];

    /** @var array<int,array<string,mixed>> */
    private array $events = [];

    /** @var array<string, int> title => id */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2028-01-01 10:00:00', 'UTC'));
        $this->buildRolePermissionsWorld();
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();

        Schema::create('document_library', function ($t) {
            $t->id();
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
            $t->id();
            $t->unsignedBigInteger('document_id');
            $t->string('entry_type')->nullable();
            $t->string('action')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('document_library_stars', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('document_id');
            $t->timestamp('created_at')->nullable();
        });
        Schema::create('document_folders', function ($t) {
            $t->id();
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

        DB::table('tbluser')->where('id', 4)->update(['department_id' => 5]);
        DB::table('tbluser')->where('id', 12)->update(['department_id' => 6]);
        $this->seedDocuments();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    // ── the world ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * e1's documents, by the day they were added (stored in UTC; the organisation reads them on Kolkata's calendar). With a keeping time of 365 days and today 1 Jan 2028:
     *   Old offer letter       added 1 Jun 2026   due 1 Jun 2027   over
     *   Eve letter             added 23:59:59 on 31 Dec 2026 in Kolkata   due 31 Dec 2027   over (the last second of that day)
     *   Midnight letter        added 00:30 on 1 Jan 2027 in Kolkata (still 31 Dec in London)   due 1 Jan 2028 = today   NOT over
     *   Boundary letter        added 1 Jan 2027   due 1 Jan 2028 = today   NOT over (on the due day itself)
     *   New contract           added 20 Dec 2027   due 19 Dec 2028   not over
     *   Course certificate copy   indexed by another feature (`source_system` lms), added 2020: never marked
     *   Trashed old letter     in the trash, added 2020: never marked, and not in any list
     */
    private function seedDocuments(): void
    {
        $this->doc('Old offer letter', '2026-06-01 10:00:00');
        $this->doc('Eve letter', '2026-12-31 18:29:59');
        $this->doc('Midnight letter', '2026-12-31 19:00:00');
        $this->doc('Boundary letter', '2027-01-01 10:00:00');
        $this->doc('New contract', '2027-12-20 10:00:00');
        $this->doc('Course certificate copy', '2020-01-01 10:00:00', ['source_system' => 'lms', 'document_type' => 'lms_certificate']);
        $this->doc('Trashed old letter', '2020-02-01 10:00:00', ['deleted_at' => '2027-12-01 10:00:00']);
    }

    /** @param array<string, mixed> $over */
    private function doc(string $title, string $created, array $over = [], int $owner = 4, int $tenant = self::T): int
    {
        $id = (int) DB::table('document_library')->insertGetId($over + [
            'sub_institute_id' => $tenant, 'owner_id' => $owner, 'folder_id' => null, 'title' => $title, 'original_file_name' => $title . '.pdf', 'mime_type' => 'application/pdf',
            'size' => 10, 'category' => 'personnel', 'document_type' => 'offer_letter', 'department_id' => $tenant === self::T ? 5 : 6, 'visibility' => 'private',
            'processing_status' => 'done', 'source_system' => null, 'created_by' => $owner, 'created_at' => $created, 'updated_at' => $created,
        ]);

        return $this->ids[$title] = $id;
    }

    /** The organisation's keeping time, in force today. Null is "opened the screen and cleared the box": a version that holds no number. */
    private function keeping(?int $days, int $tenant = self::T): void
    {
        (new PolicyStore())->append($tenant, DocumentRetention::AREA, Scope::ORGANISATION, '', Version::SET, $days === null ? [] : ['keep_days' => $days], '2020-01-01', '2020-01-01', null, 1);
    }

    /** Every way an organisation can have no keeping time: nothing saved, and a saved version with the box empty. @return array<string, array{0: bool}> */
    public static function noKeepingTime(): array
    {
        return ['nothing saved' => [false], 'saved and then cleared' => [true]];
    }

    private function nothing(bool $cleared): void
    {
        if ($cleared) {
            $this->keeping(365);
            $this->keeping(null);   // opened the screen and cleared the box: a newer version that holds no number
        }
    }

    /** Move "today". */
    private function pinToday(string $when): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse($when, 'UTC'));
    }

    /** The marks of a list, by title: [retention_due_on, retention_over]. @param array<int, array<string, mixed>> $rows @return array<string, array{0: mixed, 1: mixed}> */
    private function marks(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[$row['title']] = [$row['retention_due_on'], $row['retention_over']];
        }
        ksort($out);

        return $out;
    }

    /** What the keeping time says about every seeded document that is in a list, by title. @return array<string, array{0: ?string, 1: bool}> */
    private function expectedMarks(): array
    {
        return [
            'Boundary letter' => ['2028-01-01', false],
            'Course certificate copy' => [null, false],
            'Eve letter' => ['2027-12-31', true],
            'Midnight letter' => ['2028-01-01', false],
            'New contract' => ['2028-12-19', false],
            'Old offer letter' => ['2027-06-01', true],
        ];
    }

    // ── an organisation with a keeping time ──────────────────────────────────────────────────────────────────────────────────────

    public function test_my_documents_carry_the_two_keys_on_every_row(): void
    {
        $this->keeping(365);

        $rows = $this->asPerson('e1', 'GET', '/api/account/documents')->assertOk()->json('data');

        $this->assertCount(6, $rows, 'the trashed one is not in the list');
        $this->assertSame($this->expectedMarks(), $this->marks($rows));
        foreach ($rows as $row) {
            $this->assertArrayHasKey('retention_due_on', $row);
            $this->assertArrayHasKey('retention_over', $row);
            $this->assertIsBool($row['retention_over']);
        }
    }

    public function test_the_exact_row_of_a_document_with_a_mark_and_one_without(): void
    {
        $this->keeping(365);

        $rows = collect($this->asPerson('e1', 'GET', '/api/account/documents')->assertOk()->json('data'))->keyBy('title');

        $this->assertSame(
            '{"id":' . $this->ids['Old offer letter'] . ',"title":"Old offer letter","document_type":"offer_letter","category":"personnel","original_file_name":"Old offer letter.pdf","mime_type":"application\/pdf","size":10,'
            . '"visibility":"private","processing_status":"done","processing_step":null,"source_system":null,"document_date":null,"created_at":"2026-06-01 10:00:00","retention_due_on":"2027-06-01","retention_over":true}',
            json_encode($rows['Old offer letter']),
        );
        $this->assertSame(
            '{"id":' . $this->ids['Course certificate copy'] . ',"title":"Course certificate copy","document_type":"lms_certificate","category":"personnel","original_file_name":"Course certificate copy.pdf","mime_type":"application\/pdf","size":10,'
            . '"visibility":"private","processing_status":"done","processing_step":null,"source_system":"lms","document_date":null,"created_at":"2020-01-01 10:00:00","retention_due_on":null,"retention_over":false}',
            json_encode($rows['Course certificate copy']),
        );
    }

    public function test_an_employees_documents_as_hr_carry_the_same_keys(): void
    {
        $this->keeping(365);

        $rows = $this->asPerson('a1', 'GET', '/api/employees-management/4/documents')->assertOk()->json('data');

        $this->assertSame($this->expectedMarks(), $this->marks($rows));

        $files = $this->asPerson('a1', 'GET', '/api/employees-management/4/documents?kind=files')->assertOk()->json('data');
        $this->assertSame(array_diff_key($this->expectedMarks(), ['Course certificate copy' => 1]), $this->marks($files), 'the same marks on a narrower list');
    }

    public function test_one_document_carries_the_two_keys_and_still_leaves_out_its_text(): void
    {
        $this->keeping(365);
        DB::table('document_library')->where('id', $this->ids['Old offer letter'])->update(['extracted_text' => 'some words']);

        $row = $this->asPerson('e1', 'GET', '/api/documents/' . $this->ids['Old offer letter'])->assertOk()->json('data');

        $this->assertSame('2027-06-01', $row['retention_due_on']);
        $this->assertTrue($row['retention_over']);
        $this->assertArrayNotHasKey('extracted_text', $row);
        $this->assertSame(['retention_due_on', 'retention_over'], array_slice(array_keys($row), -2), 'the two keys come last: no key was renamed or removed');

        $copy = $this->asPerson('e1', 'GET', '/api/documents/' . $this->ids['Course certificate copy'])->assertOk()->json('data');
        $this->assertNull($copy['retention_due_on']);
        $this->assertFalse($copy['retention_over']);

        $this->asPerson('e1', 'GET', '/api/documents/' . $this->ids['Trashed old letter'])->assertStatus(404);
    }

    public function test_recently_opened_documents_carry_the_two_keys(): void
    {
        $this->keeping(365);
        foreach (['Old offer letter', 'New contract', 'Course certificate copy'] as $i => $title) {
            DB::table('document_library_history')->insert(['document_id' => $this->ids[$title], 'entry_type' => 'audit', 'action' => 'downloaded', 'created_by' => 4, 'created_at' => '2027-12-2' . $i . ' 10:00:00']);
        }

        $rows = $this->asPerson('e1', 'GET', '/api/documents/recent')->assertOk()->json('data');

        $this->assertSame(
            ['Course certificate copy' => [null, false], 'New contract' => ['2028-12-19', false], 'Old offer letter' => ['2027-06-01', true]],
            $this->marks($rows),
        );
    }

    public function test_the_search_carries_the_two_keys_and_filters_to_the_documents_whose_time_is_over(): void
    {
        $this->keeping(365);

        $all = $this->asPerson('e1', 'GET', '/api/documents')->assertOk();
        $this->assertSame($this->expectedMarks(), $this->marks($all->json('data')));
        $this->assertSame(6, $all->json('meta.total'));

        $over = $this->asPerson('e1', 'GET', '/api/documents?retention=over')->assertOk();
        $this->assertSame(['Eve letter' => ['2027-12-31', true], 'Old offer letter' => ['2027-06-01', true]], $this->marks($over->json('data')), 'only the marked ones whose time is over');
        $this->assertSame(2, $over->json('meta.total'));

        // the filter and the marks agree: the very same documents are over in the unfiltered list
        $overInList = array_keys(array_filter($this->marks($all->json('data')), fn (array $m) => $m[1] === true));
        $this->assertSame($overInList, array_keys($this->marks($over->json('data'))));
    }

    public function test_the_filter_reads_the_organisations_calendar_at_its_midnight(): void
    {
        $this->keeping(365);

        $titles = collect($this->asPerson('e1', 'GET', '/api/documents?retention=over')->assertOk()->json('data'))->pluck('title')->all();

        $this->assertContains('Eve letter', $titles, 'one second before midnight in Kolkata is the day before');
        $this->assertNotContains('Midnight letter', $titles, 'half an hour after midnight in Kolkata is the next day, even though London is still on the day before');
        $this->assertNotContains('Boundary letter', $titles, 'on the due day itself a document is not yet over');
    }

    public function test_a_document_is_over_from_the_day_after_its_due_day(): void
    {
        $this->keeping(365);
        $this->pinToday('2028-01-02 10:00:00');   // the day after

        $titles = collect($this->asPerson('e1', 'GET', '/api/documents?retention=over')->assertOk()->json('data'))->pluck('title')->sort()->values()->all();

        $this->assertSame(['Boundary letter', 'Eve letter', 'Midnight letter', 'Old offer letter'], $titles);
        $this->assertNotContains('New contract', $titles);
    }

    public function test_the_filter_never_shows_an_indexed_copy_or_a_trashed_document_and_ignores_any_other_value(): void
    {
        $this->keeping(365);

        $titles = collect($this->asPerson('e1', 'GET', '/api/documents?retention=over')->assertOk()->json('data'))->pluck('title')->all();
        $this->assertNotContains('Course certificate copy', $titles, 'indexed by another feature');
        $this->assertNotContains('Trashed old letter', $titles, 'in the trash');

        foreach (['', 'all', 'OVER', 'under', '1', 'true'] as $other) {
            $this->assertSame(6, $this->asPerson('e1', 'GET', '/api/documents?retention=' . $other)->assertOk()->json('meta.total'), "retention={$other} is ignored");
        }
        $this->assertSame(6, $this->asPerson('e1', 'GET', '/api/documents?retention[]=over')->assertOk()->json('meta.total'), 'a list is not the word over');
    }

    public function test_the_filter_narrows_what_the_caller_may_see_and_never_widens_it(): void
    {
        $this->keeping(365);

        $this->assertSame(2, $this->asPerson('a1', 'GET', '/api/documents?retention=over')->assertOk()->json('meta.total'), 'HR sees every document of the organisation');
        $this->assertSame(0, $this->asPerson('e2', 'GET', '/api/documents?retention=over')->assertOk()->json('meta.total'), 'a colleague sees nobody else\'s private document');

        $this->asPerson('e1', 'GET', '/api/documents?retention=over&category=other')->assertOk()->assertJsonPath('meta.total', 0);
        $this->asPerson('e1', 'GET', '/api/documents?retention=over&source_system=lms')->assertOk()->assertJsonPath('meta.total', 0);
        $this->asPerson('e1', 'GET', '/api/documents?retention=over&per_page=1&page=2')->assertOk()->assertJsonPath('meta.total', 2)->assertJsonCount(1, 'data');
    }

    public function test_the_departments_list_and_its_folders_carry_the_two_keys_and_the_filter(): void
    {
        $this->keeping(365);

        $list = $this->asPerson('e1', 'GET', '/api/account/department-documents')->assertOk();
        $this->assertSame($this->expectedMarks(), $this->marks($list->json('data')));

        $over = $this->asPerson('e1', 'GET', '/api/account/department-documents?retention=over')->assertOk();
        $this->assertSame(['Eve letter', 'Old offer letter'], collect($over->json('data'))->pluck('title')->sort()->values()->all());
        $this->assertSame(2, $over->json('meta.total'));

        $folders = $this->asPerson('e1', 'GET', '/api/account/department-documents/folders')->assertOk()->json('data.documents');
        $this->assertSame($this->expectedMarks(), $this->marks($folders));
    }

    public function test_the_starred_list_and_the_folder_browser_carry_the_two_keys(): void
    {
        $this->keeping(365);
        foreach (['Old offer letter', 'Course certificate copy'] as $i => $title) {
            DB::table('document_library_stars')->insert(['user_id' => 4, 'document_id' => $this->ids[$title], 'created_at' => '2027-12-2' . $i . ' 10:00:00']);
        }

        $starred = $this->asPerson('e1', 'GET', '/api/documents/starred')->assertOk()->json('data');
        $this->assertSame(['Course certificate copy' => [null, false], 'Old offer letter' => ['2027-06-01', true]], $this->marks($starred));

        $browser = $this->asPerson('e1', 'GET', '/api/documents/folders')->assertOk()->json('data.documents');
        $this->assertSame($this->expectedMarks(), $this->marks($browser));
    }

    public function test_the_two_endpoints_that_do_not_return_a_document_to_mark_are_unchanged(): void
    {
        $this->keeping(365);

        $related = $this->asPerson('e1', 'GET', '/api/documents/' . $this->ids['Old offer letter'] . '/related')->assertOk();
        $this->assertStringNotContainsString('retention', $related->getContent(), 'the slim list of similar documents is not a document to mark');

        $trash = $this->asPerson('e1', 'GET', '/api/account/documents/trash')->assertOk();
        $this->assertSame(['Trashed old letter'], collect($trash->json('data'))->pluck('title')->all());
        $this->assertStringNotContainsString('retention', $trash->getContent(), 'a document in the trash gets no mark');
    }

    public function test_another_organisation_is_unaffected_by_this_ones_number(): void
    {
        $this->keeping(365);
        $this->doc('Their old letter', '2020-01-01 10:00:00', [], 12, self::OTHER);

        $theirs = $this->asPerson('e3', 'GET', '/api/account/documents')->assertOk();
        $this->assertSame(['Their old letter'], collect($theirs->json('data'))->pluck('title')->all());
        $this->assertStringNotContainsString('retention', $theirs->getContent());
        $this->assertSame(0, $this->asPerson('e3', 'GET', '/api/documents?retention=over')->assertOk()->json('meta.total'), 'nothing is over where nothing is marked');

        $this->keeping(30, self::OTHER);
        $theirs = $this->asPerson('e3', 'GET', '/api/account/documents')->assertOk()->json('data');
        $this->assertSame(['Their old letter' => ['2020-01-31', true]], $this->marks($theirs), 'their own number, not ours');
        $this->assertSame(6, count($this->asPerson('e1', 'GET', '/api/account/documents')->json('data')));
    }

    public function test_a_longer_keeping_time_marks_fewer_and_a_cleared_one_marks_none(): void
    {
        $this->keeping(36500);
        $this->assertSame(0, $this->asPerson('e1', 'GET', '/api/documents?retention=over')->json('meta.total'), '100 years: nothing is over');
        $this->assertSame(DocumentRetention::dueOn('2026-06-01', 36500), $this->asPerson('e1', 'GET', '/api/documents/' . $this->ids['Old offer letter'])->json('data.retention_due_on'), 'the due day is 36500 days on');

        $this->keeping(null);
        $answer = $this->asPerson('e1', 'GET', '/api/documents/' . $this->ids['Old offer letter'])->assertOk();
        $this->assertStringNotContainsString('retention', $answer->getContent(), 'cleared: the document is answered as before');
    }

    // ── an organisation with no keeping time: nothing changes ────────────────────────────────────────────────────────────────────

    /** The columns every list of "my documents" has always sent. */
    private const LIST_COLUMNS = ['id', 'title', 'document_type', 'category', 'original_file_name', 'mime_type', 'size', 'visibility', 'processing_status', 'processing_step', 'source_system', 'document_date', 'created_at'];

    /** The columns the search, the recent list and the starred list have always sent, in order. */
    private const SEARCH_KEYS = ['id', 'title', 'original_file_name', 'mime_type', 'size', 'category', 'document_type', 'department_id', 'document_date', 'period_label', 'visibility', 'owner_id', 'source_system', 'tags', 'created_at', 'folder_id', 'processing_status', 'snippet', 'starred', 'owner_name'];

    /** What the old code answered for e1's own list, built here from the table alone. */
    private function legacyMine(): string
    {
        return json_encode([
            'status' => 1,
            'data' => DB::table('document_library')->where('owner_id', 4)->where('sub_institute_id', self::T)->whereNull('deleted_at')->orderByDesc('created_at')->get(self::LIST_COLUMNS),
            'document_types' => config('documents.types'),
        ]);
    }

    #[DataProvider('noKeepingTime')]
    public function test_my_documents_are_answered_byte_for_byte_as_before(bool $cleared): void
    {
        $this->nothing($cleared);

        $answer = $this->asPerson('e1', 'GET', '/api/account/documents')->assertOk();

        $this->assertSame($this->legacyMine(), $answer->getContent());
        $this->assertStringNotContainsString('retention', $answer->getContent());
    }

    #[DataProvider('noKeepingTime')]
    public function test_an_employees_documents_one_document_and_the_folder_lists_are_answered_byte_for_byte_as_before(bool $cleared): void
    {
        $this->nothing($cleared);

        $this->assertSame($this->legacyMine(), $this->asPerson('a1', 'GET', '/api/employees-management/4/documents')->assertOk()->getContent());

        $id = $this->ids['Old offer letter'];
        $row = DB::table('document_library')->where('id', $id)->first();
        unset($row->extracted_text);
        $this->assertSame(json_encode(['status' => 1, 'data' => $row]), $this->asPerson('e1', 'GET', '/api/documents/' . $id)->assertOk()->getContent());

        $documents = DB::table('document_library')->whereNull('folder_id')->whereNull('deleted_at')->where('owner_id', 4)->orderByDesc('created_at')->get(self::LIST_COLUMNS);
        $this->assertSame(
            json_encode(['status' => 1, 'data' => ['folders' => [], 'documents' => $documents]]),
            $this->asPerson('e1', 'GET', '/api/documents/folders')->assertOk()->getContent(),
        );
        $this->assertSame(
            json_encode(['status' => 1, 'data' => ['folders' => [], 'documents' => $documents], 'department_id' => 5]),
            $this->asPerson('e1', 'GET', '/api/account/department-documents/folders')->assertOk()->getContent(),
        );
    }

    #[DataProvider('noKeepingTime')]
    public function test_the_search_the_recent_and_the_starred_lists_have_exactly_the_keys_they_always_had(bool $cleared): void
    {
        $this->nothing($cleared);
        DB::table('document_library_history')->insert(['document_id' => $this->ids['Old offer letter'], 'entry_type' => 'audit', 'action' => 'downloaded', 'created_by' => 4, 'created_at' => '2027-12-20 10:00:00']);
        DB::table('document_library_stars')->insert(['user_id' => 4, 'document_id' => $this->ids['Old offer letter'], 'created_at' => '2027-12-20 10:00:00']);

        foreach (['/api/documents', '/api/account/department-documents'] as $url) {
            $answer = $this->asPerson('e1', 'GET', $url)->assertOk();
            $this->assertCount(6, $answer->json('data'), $url);
            foreach ($answer->json('data') as $row) {
                $this->assertSame(self::SEARCH_KEYS, array_keys($row), $url);
            }
            $this->assertStringNotContainsString('retention', $answer->getContent(), $url);
            $this->assertSame(6, $answer->json('meta.total'));
        }

        foreach (['/api/documents/recent', '/api/documents/starred'] as $url) {
            $rows = $this->asPerson('e1', 'GET', $url)->assertOk()->json('data');
            $this->assertCount(1, $rows, $url);
            $this->assertStringNotContainsString('retention', json_encode($rows), $url);
            $this->assertSame(['id', 'title', 'original_file_name', 'mime_type', 'size', 'category', 'document_type', 'department_id', 'document_date', 'period_label', 'visibility', 'owner_id', 'source_system', 'tags', 'created_at', 'processing_status', 'snippet'], array_slice(array_keys($rows[0]), 0, 17), $url);
        }
    }

    #[DataProvider('noKeepingTime')]
    public function test_asking_for_the_documents_whose_time_is_over_finds_none_where_nothing_is_marked_and_any_other_value_changes_nothing(bool $cleared): void
    {
        $this->nothing($cleared);

        $this->asPerson('e1', 'GET', '/api/documents?retention=over')->assertOk()->assertJsonPath('meta.total', 0)->assertJsonPath('data', []);
        $this->asPerson('e1', 'GET', '/api/account/department-documents?retention=over')->assertOk()->assertJsonPath('meta.total', 0);

        $plain = $this->asPerson('e1', 'GET', '/api/documents')->assertOk()->getContent();
        $this->assertSame($plain, $this->asPerson('e1', 'GET', '/api/documents?retention=whatever')->assertOk()->getContent(), 'an unknown value is ignored, as an unknown filter always was');
    }

    // ── the cost ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @var list<string> the queries against the policy table the last request made, for a failure to show */
    private array $policyLog = [];

    /** @return int how many queries a request makes against the policy table */
    private function policyQueries(callable $request): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $this->policyLog = array_values(array_map(fn (array $q): string => $q['query'] . ' ' . json_encode($q['bindings']), array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], PolicyStore::TABLE))));
        DB::disableQueryLog();

        return count($this->policyLog);
    }

    public function test_a_list_of_200_documents_asks_the_policy_once_whatever_the_organisation_has_saved(): void
    {
        for ($i = 0; $i < 200; $i++) {
            $this->doc('Bulk ' . $i, '2026-0' . (1 + $i % 9) . '-1' . ($i % 9) . ' 10:00:00');
        }

        $this->assertSame(1, $this->policyQueries(fn () => $this->asPerson('e1', 'GET', '/api/account/documents')->assertOk()), 'nothing saved: one small question for 200 rows: ' . implode(' | ', $this->policyLog));
        $this->assertSame(1, $this->policyQueries(fn () => $this->asPerson('e1', 'GET', '/api/documents?per_page=100')->assertOk()), implode(' | ', $this->policyLog));

        $this->keeping(365);
        $this->assertSame(2, $this->policyQueries(fn () => $this->asPerson('e1', 'GET', '/api/account/documents')->assertOk()), 'a number: is anything saved, and what is in force today, once each: ' . implode(' | ', $this->policyLog));
        $this->assertSame(2, $this->policyQueries(fn () => $this->asPerson('e1', 'GET', '/api/documents?per_page=100')->assertOk()), implode(' | ', $this->policyLog));
    }
}
