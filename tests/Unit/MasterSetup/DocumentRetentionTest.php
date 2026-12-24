<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use App\Services\Documents\DocumentRetention;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The reader of Master Setup > Keeping time of documents, with every boundary worked out by hand.
 *
 * The pure day arithmetic first (the day before, the due day and the day after; a leap day; a month end; the organisation's own calendar day of a stored time; and that the filter's
 * stored cut-off agrees with every row's mark), then the lookup of an organisation's number through the real Resolver (a missing table, nothing saved, a saved number, a number cleared,
 * a version that starts later, a hand-edited row, another organisation), the cost of that lookup, and the two words of a row.
 *
 * "Today" is pinned to 1 Jan 2028, 10:00 in London (UTC), which is 15:30 on 1 Jan 2028 in Kolkata, the organisation's timezone unless a test says otherwise. The organisations: 10 (the one
 * under test) and 11 (another one, whose number must never be read for 10).
 */
class DocumentRetentionTest extends TestCase
{
    private const T = 10;

    private const OTHER = 11;

    /** A day long before the pinned today, so a version saved from it is in force. */
    private const LONG_AGO = '2020-01-01';

    private PolicyStore $store;

    private DocumentRetention $retention;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2028-01-01 10:00:00', 'UTC'));
        $this->store = new PolicyStore();
        $this->retention = $this->fresh();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** A reader with nothing remembered (what a new request gets). */
    private function fresh(?PolicyStore $store = null): DocumentRetention
    {
        $facts = new class implements SubjectFacts {
            public function many(int $tenant, array $userIds): array
            {
                return [];
            }
        };
        $store ??= $this->store;

        return new DocumentRetention(new Resolver($store, $facts), $store);
    }

    /** The policy table exists on every host that has Master Setup; the "no table" test is the one that does not call this. */
    private function table(): void
    {
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
    }

    private function settings(): void
    {
        Schema::create('tenant_setting', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key', 96);
            $t->text('setting_value')->nullable();
            $t->timestamps();
        });
    }

    private function zone(string $timezone, int $tenant = self::T): void
    {
        DB::table('tenant_setting')->insert(['sub_institute_id' => $tenant, 'setting_key' => 'org.timezone', 'setting_value' => $timezone]);
    }

    /** @param array<string, mixed> $payload */
    private function save(array $payload, string $from = self::LONG_AGO, int $tenant = self::T): void
    {
        $this->store->append($tenant, DocumentRetention::AREA, Scope::ORGANISATION, '', Version::SET, $payload, $from, min($from, self::LONG_AGO), null, 1);
    }

    // ── the pure core: the due day ───────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: int, 2: string}> added, days, the due day */
    public static function dueDays(): array
    {
        return [
            'a year from a new year\'s day (the brief\'s example)' => ['2027-01-01', 365, '2028-01-01'],
            'the shortest keeping time, 30 days' => ['2027-01-01', 30, '2027-01-31'],
            'across a month end' => ['2027-01-31', 30, '2027-03-02'],
            'across the end of February in a year with no leap day' => ['2027-02-28', 1, '2027-03-01'],
            'across the end of February in a leap year' => ['2028-02-28', 1, '2028-02-29'],
            'a leap day as the day it was added' => ['2024-02-29', 365, '2025-02-28'],
            'a leap day as the due day' => ['2023-03-01', 365, '2024-02-29'],
            'a year that holds a leap day is one day longer' => ['2027-03-01', 366, '2028-03-01'],
            'across a year end' => ['2027-12-31', 30, '2028-01-30'],
            'the longest keeping time, 36500 days' => ['2027-01-01', 36500, '2126-12-08'],
            'zero days is the day itself' => ['2027-06-15', 0, '2027-06-15'],
            'a stored time is read as the day it starts with' => ['2027-01-01 23:59:59', 365, '2028-01-01'],
            'a time written with a T is read the same way' => ['2027-01-01T00:00:00+00:00', 30, '2027-01-31'],
        ];
    }

    #[DataProvider('dueDays')]
    public function test_the_due_day_is_the_day_added_plus_the_days(string $added, int $days, string $due): void
    {
        $this->assertSame($due, DocumentRetention::dueOn($added, $days));
    }

    /** @return array<string, array{0: string}> */
    public static function notDays(): array
    {
        return [
            'nothing' => [''],
            'a word' => ['today'],
            'a month that does not exist' => ['2027-13-01'],
            'a day that does not exist' => ['2027-02-30'],
            'the leap day of a year that has none' => ['2027-02-29'],
            'a day written the other way round' => ['01-01-2027'],
            'a time only' => ['10:00:00'],
        ];
    }

    #[DataProvider('notDays')]
    public function test_something_that_is_not_a_day_is_refused_in_a_sentence(string $given): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('is not a date written as year-month-day');

        DocumentRetention::dueOn($given, 30);
    }

    public function test_a_negative_keeping_time_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        DocumentRetention::dueOn('2027-01-01', -1);
    }

    // ── the pure core: over means AFTER the due day ──────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: int, 2: string, 3: bool}> added, days, today, over */
    public static function overDays(): array
    {
        return [
            'the day before the due day is not over' => ['2027-01-01', 365, '2027-12-31', false],
            'the due day itself is not yet over' => ['2027-01-01', 365, '2028-01-01', false],
            'the day after the due day is over' => ['2027-01-01', 365, '2028-01-02', true],
            'long after is over' => ['2027-01-01', 365, '2031-06-30', true],
            'the day it was added is not over' => ['2027-01-01', 30, '2027-01-01', false],
            'a month end: the due day is the 2nd of March' => ['2027-01-31', 30, '2027-03-02', false],
            'a month end: the 3rd of March is over' => ['2027-01-31', 30, '2027-03-03', true],
            'a leap day as the due day is not over' => ['2023-03-01', 365, '2024-02-29', false],
            'the day after a leap day due day is over' => ['2023-03-01', 365, '2024-03-01', true],
            'a document added on a leap day, on its due day' => ['2024-02-29', 365, '2025-02-28', false],
            'a document added on a leap day, the day after' => ['2024-02-29', 365, '2025-03-01', true],
            'a year end' => ['2027-12-31', 30, '2028-01-30', false],
            'a year end, the day after' => ['2027-12-31', 30, '2028-01-31', true],
            'a time of the day is ignored' => ['2027-01-01 23:59:59', 30, '2027-01-31 00:00:00', false],
        ];
    }

    #[DataProvider('overDays')]
    public function test_a_keeping_time_is_over_only_after_its_due_day(string $added, int $days, string $today, bool $over): void
    {
        $this->assertSame($over, DocumentRetention::isOver($added, $days, $today));
    }

    public function test_the_day_before_the_due_day_and_the_day_after_are_the_only_flip(): void
    {
        $due = DocumentRetention::dueOn('2027-05-05', 90);

        $this->assertFalse(DocumentRetention::isOver('2027-05-05', 90, CarbonImmutable::parse($due)->subDay()->toDateString()));
        $this->assertFalse(DocumentRetention::isOver('2027-05-05', 90, $due));
        $this->assertTrue(DocumentRetention::isOver('2027-05-05', 90, CarbonImmutable::parse($due)->addDay()->toDateString()));
    }

    // ── the pure core: what a keeping time is ────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: mixed, 1: ?int}> */
    public static function typedDays(): array
    {
        return [
            '29 is too few' => [29, null],
            '30 is the fewest' => [30, 30],
            '365' => [365, 365],
            '36500 is the most' => [36500, 36500],
            '36501 is too many' => [36501, null],
            'typed-in text is read' => [' 365 ', 365],
            'text with only digits' => ['30', 30],
            'a whole number with a decimal point' => [365.0, 365],
            'a fraction is not a whole number' => [365.5, null],
            'a word' => ['a year', null],
            'an empty box' => ['', null],
            'nothing' => [null, null],
            'a yes' => [true, null],
            'a no' => [false, null],
            'a list' => [[365], null],
            'zero' => [0, null],
            'a negative number' => [-365, null],
        ];
    }

    #[DataProvider('typedDays')]
    public function test_a_keeping_time_is_a_whole_number_of_days_from_30_to_36500(mixed $given, ?int $expected): void
    {
        $this->assertSame($expected, DocumentRetention::days($given));
    }

    // ── the pure core: the day a document was added, on the organisation's calendar ──────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: string, 2: string}> stored (UTC), the organisation's timezone, the day on its calendar */
    public static function addedDays(): array
    {
        return [
            'the same day in London' => ['2027-06-15 12:00:00', 'Europe/London', '2027-06-15'],
            'late evening in London is the next day in Kolkata' => ['2027-12-31 22:30:00', 'Asia/Kolkata', '2028-01-01'],
            'the last minute of the day before in Kolkata' => ['2027-12-31 18:29:59', 'Asia/Kolkata', '2027-12-31'],
            'the first minute of the next day in Kolkata' => ['2027-12-31 18:30:00', 'Asia/Kolkata', '2028-01-01'],
            'early morning in London is the day before in New York' => ['2027-01-01 03:00:00', 'America/New_York', '2026-12-31'],
            'the far east of the calendar (14 hours ahead)' => ['2027-12-31 10:00:00', 'Pacific/Kiritimati', '2028-01-01'],
            'the far west of the calendar (11 hours behind)' => ['2027-01-01 10:59:59', 'Pacific/Pago_Pago', '2026-12-31'],
            'a leap day in Kolkata' => ['2028-02-28 19:00:00', 'Asia/Kolkata', '2028-02-29'],
        ];
    }

    #[DataProvider('addedDays')]
    public function test_the_day_added_is_read_on_the_organisations_own_calendar(string $stored, string $timezone, string $day): void
    {
        $this->assertSame($day, DocumentRetention::addedDay($stored, $timezone));
    }

    public function test_a_time_stored_in_another_timezone_is_read_there(): void
    {
        // an application that stores its times in Kolkata: 01:00 on 1 January there is 31 December in London
        $this->assertSame('2027-01-01', DocumentRetention::addedDay('2027-01-01 01:00:00', 'Asia/Kolkata', 'Asia/Kolkata'));
        $this->assertSame('2026-12-31', DocumentRetention::addedDay('2027-01-01 01:00:00', 'Europe/London', 'Asia/Kolkata'));
    }

    // ── the pure core: the filter's cut-off agrees with every row's mark ─────────────────────────────────────────────────────────

    public function test_the_cut_off_of_the_filter_is_the_first_moment_of_the_last_kept_day_on_the_organisations_calendar(): void
    {
        // today 1 Jan 2028, a year: the last day still not over was added on 1 Jan 2027, so a document added before the start of 1 Jan 2027 in Kolkata (18:30 on 31 Dec in London) is over
        $this->assertSame('2026-12-31 18:30:00', DocumentRetention::overBefore('2028-01-01', 365, 'Asia/Kolkata'));
        $this->assertSame('2027-01-01 00:00:00', DocumentRetention::overBefore('2028-01-01', 365, 'UTC'));
        $this->assertSame('2027-01-01 05:00:00', DocumentRetention::overBefore('2028-01-01', 365, 'America/New_York'));
        $this->assertSame('2026-12-31 10:00:00', DocumentRetention::overBefore('2028-01-01', 365, 'Pacific/Kiritimati'));
        $this->assertSame('2027-01-01 00:00:00', DocumentRetention::overBefore('2028-01-01', 365, 'Asia/Kolkata', 'Asia/Kolkata'), 'stored in the organisation\'s own timezone, the cut-off is its midnight');
    }

    /** @return array<string, array{0: string}> */
    public static function zones(): array
    {
        return [
            'London' => ['Europe/London'],
            'Kolkata, half an hour off' => ['Asia/Kolkata'],
            'New York, behind, with summer time' => ['America/New_York'],
            'Kiritimati, 14 hours ahead' => ['Pacific/Kiritimati'],
            'Pago Pago, 11 hours behind' => ['Pacific/Pago_Pago'],
            'Lord Howe, half an hour of summer time' => ['Australia/Lord_Howe'],
            'Sao Paulo' => ['America/Sao_Paulo'],
            'Sydney, south of the equator' => ['Australia/Sydney'],
        ];
    }

    #[DataProvider('zones')]
    public function test_a_document_is_over_by_the_cut_off_exactly_when_its_mark_says_over(string $timezone): void
    {
        $edge = ['2028-01-01', '2028-02-29', '2028-03-26', '2028-10-29', '2028-12-31'];

        foreach ($edge as $today) {
            foreach ([30, 365, 366, 1000] as $days) {
                $cutoff = CarbonImmutable::parse(DocumentRetention::overBefore($today, $days, $timezone), 'UTC');

                // a sweep of the stored times around the cut-off: a minute either side, an hour, a day, two days
                foreach ([-172800, -86400, -3600, -60, -1, 0, 1, 60, 3600, 86400, 172800] as $offset) {
                    $created = $cutoff->addSeconds($offset)->format('Y-m-d H:i:s');
                    $byCutoff = $created < $cutoff->format('Y-m-d H:i:s');
                    $byMark = DocumentRetention::isOver(DocumentRetention::addedDay($created, $timezone), $days, $today);

                    $this->assertSame($byMark, $byCutoff, "{$timezone}, today {$today}, {$days} days, stored {$created}: the filter and the mark agree");
                }
            }
        }
    }

    // ── the lookup of an organisation's number ───────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_policy_table_has_no_keeping_time(): void
    {
        $this->assertFalse(Schema::hasTable(PolicyStore::TABLE));

        $this->assertNull($this->retention->keepDaysFor(self::T));
        $this->assertNull($this->retention->marksFor(self::T, (object) ['source_system' => null, 'created_at' => '2020-01-01 00:00:00']));
        $this->assertNull($this->retention->overBeforeFor(self::T));
    }

    public function test_any_other_database_error_is_not_hidden(): void
    {
        $this->table();
        // the database refuses the question for a reason that is not "the table is not there": a real error, which must reach the caller
        DB::beforeExecuting(function (): void {
            throw new QueryException('sqlite', 'select * from ' . PolicyStore::TABLE, [], new PDOException('database is locked'));
        });

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('database is locked');

        $this->fresh()->keepDaysFor(self::T);
    }

    public function test_nothing_saved_is_no_keeping_time_and_costs_one_small_question(): void
    {
        $this->table();
        $this->settings();
        $this->zone('Asia/Kolkata');

        DB::enableQueryLog();
        $answers = [];
        for ($i = 0; $i < 200; $i++) {
            $answers[] = $this->retention->keepDaysFor(self::T);
            $this->assertNull($this->retention->marksFor(self::T, (object) ['source_system' => null, 'created_at' => '2020-01-01 00:00:00']));
        }
        $this->assertNull($this->retention->overBeforeFor(self::T));
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertSame([null], array_values(array_unique($answers)));
        $this->assertCount(1, $queries, 'one small question for 200 rows, and none for the timezone or the policy in force: ' . implode(' | ', $queries));
        $this->assertStringContainsString(PolicyStore::TABLE, $queries[0]);
    }

    public function test_a_saved_number_is_read_and_asked_once_for_a_list_of_rows(): void
    {
        $this->table();
        $this->settings();
        $this->save(['keep_days' => 365]);

        DB::enableQueryLog();
        for ($i = 0; $i < 200; $i++) {
            $this->assertSame(365, $this->retention->keepDaysFor(self::T));
            $this->retention->marksFor(self::T, (object) ['source_system' => null, 'created_at' => '2020-01-01 00:00:00']);
        }
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(3, $count, 'the saved-or-not question, the timezone and the policy in force: once each for 200 rows');
    }

    public function test_a_saved_number_is_the_organisations_and_another_organisation_is_unaffected(): void
    {
        $this->table();
        $this->save(['keep_days' => 365]);

        $this->assertSame(365, $this->retention->keepDaysFor(self::T));
        $this->assertNull($this->retention->keepDaysFor(self::OTHER));
        $this->assertNull($this->retention->keepDaysFor(0), 'no organisation, no keeping time');
    }

    public function test_the_newest_version_wins_and_a_cleared_number_is_no_keeping_time_again(): void
    {
        $this->table();
        $this->save(['keep_days' => 365]);
        $this->assertSame(365, $this->fresh()->keepDaysFor(self::T));

        $this->save(['keep_days' => 730], '2027-06-01');
        $this->assertSame(730, $this->fresh()->keepDaysFor(self::T));

        $this->save([], '2027-09-01');   // what a cleared box is stored as: no number at all
        $this->assertNull($this->fresh()->keepDaysFor(self::T));
        $this->assertNull($this->fresh()->overBeforeFor(self::T));
        $this->assertNull($this->fresh()->marksFor(self::T, ['source_system' => null, 'created_at' => '2020-01-01 00:00:00']));
    }

    public function test_a_version_that_starts_later_is_not_in_force_yet(): void
    {
        $this->table();
        $this->save(['keep_days' => 365], '2028-01-02', self::T);   // tomorrow, on the organisation's calendar

        $this->assertNull($this->fresh()->keepDaysFor(self::T));

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2028-01-02 10:00:00', 'UTC'));
        $this->assertSame(365, $this->fresh()->keepDaysFor(self::T));
    }

    public function test_the_organisations_own_calendar_decides_which_version_is_in_force(): void
    {
        $this->table();
        $this->settings();
        // 22:00 on 1 Jan in London is already 2 Jan in Kolkata: a version that starts on 2 Jan is in force there and not in New York
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2028-01-01 22:00:00', 'UTC'));
        $this->zone('Asia/Kolkata', self::T);
        $this->zone('America/New_York', self::OTHER);
        $this->save(['keep_days' => 365], '2028-01-02', self::T);
        $this->save(['keep_days' => 365], '2028-01-02', self::OTHER);

        $this->assertSame(365, $this->fresh()->keepDaysFor(self::T));
        $this->assertNull($this->fresh()->keepDaysFor(self::OTHER));
    }

    /** @return array<string, array{0: mixed}> */
    public static function impossibleStored(): array
    {
        return [
            'below the fewest' => [29],
            'above the most' => [36501],
            'a word' => ['a year'],
            'a fraction' => [365.5],
            'a yes' => [true],
            'a list' => [[365]],
            'null' => [null],
        ];
    }

    #[DataProvider('impossibleStored')]
    public function test_a_hand_edited_version_that_is_not_a_keeping_time_marks_nothing(mixed $stored): void
    {
        $this->table();
        $this->save(['keep_days' => $stored]);

        $this->assertNull($this->fresh()->keepDaysFor(self::T));
    }

    public function test_forget_makes_the_next_question_go_to_the_policy_again(): void
    {
        $this->table();
        $this->save(['keep_days' => 365]);
        $this->assertSame(365, $this->retention->keepDaysFor(self::T));

        $this->save(['keep_days' => 730], '2027-06-01');
        $this->assertSame(365, $this->retention->keepDaysFor(self::T), 'what was asked once is remembered for the life of the object');

        $this->retention->forget();
        $this->assertSame(730, $this->retention->keepDaysFor(self::T));
    }

    // ── the two words of a row ───────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> a document a person put in the library, added on `$created` (UTC) */
    private function row(string $created, array $over = []): array
    {
        return array_replace(['id' => 1, 'title' => 'Offer letter', 'source_system' => null, 'created_at' => $created], $over);
    }

    public function test_a_document_added_a_year_ago_is_marked_on_the_day_after_its_due_day(): void
    {
        $this->table();
        $this->save(['keep_days' => 365]);   // today is 1 Jan 2028 in Kolkata

        // added on 31 Dec 2026: due 31 Dec 2027, over
        $this->assertSame(['retention_due_on' => '2027-12-31', 'retention_over' => true], $this->retention->marksFor(self::T, $this->row('2026-12-31 10:00:00')));
        // added on 1 Jan 2027: due today, not over yet
        $this->assertSame(['retention_due_on' => '2028-01-01', 'retention_over' => false], $this->retention->marksFor(self::T, $this->row('2027-01-01 10:00:00')));
        // added on 2 Jan 2027: due tomorrow
        $this->assertSame(['retention_due_on' => '2028-01-02', 'retention_over' => false], $this->retention->marksFor(self::T, $this->row('2027-01-02 10:00:00')));
        // added today (2028 has a leap day: a year of 365 days from 1 Jan 2028 ends on 31 Dec 2028)
        $this->assertSame(['retention_due_on' => '2028-12-31', 'retention_over' => false], $this->retention->marksFor(self::T, $this->row('2028-01-01 08:00:00')));
    }

    public function test_the_day_added_is_the_organisations_calendar_day_not_the_stored_one(): void
    {
        $this->table();
        $this->save(['keep_days' => 365]);   // Kolkata, 15:30 on 1 Jan 2028

        // 00:30 on 1 Jan 2027 in Kolkata is still 31 Dec 2026 in London: the organisation's day is 1 Jan 2027, due today, not over
        $this->assertSame(['retention_due_on' => '2028-01-01', 'retention_over' => false], $this->retention->marksFor(self::T, $this->row('2026-12-31 19:00:00')));
        // one hour and one second earlier it is still 31 Dec in Kolkata: over
        $this->assertSame(['retention_due_on' => '2027-12-31', 'retention_over' => true], $this->retention->marksFor(self::T, $this->row('2026-12-31 18:29:59')));
    }

    public function test_the_organisations_own_timezone_is_used_when_it_has_one(): void
    {
        $this->table();
        $this->settings();
        $this->zone('America/New_York');   // 05:00 on 1 Jan 2028
        $this->save(['keep_days' => 365]);

        // 03:00 UTC on 1 Jan 2027 is 22:00 on 31 Dec 2026 in New York: due 31 Dec 2027, over
        $this->assertSame(['retention_due_on' => '2027-12-31', 'retention_over' => true], $this->retention->marksFor(self::T, $this->row('2027-01-01 03:00:00')));
    }

    public function test_the_filters_cut_off_is_the_one_every_mark_agrees_with(): void
    {
        $this->table();
        $this->save(['keep_days' => 365]);

        $cutoff = $this->retention->overBeforeFor(self::T);
        $this->assertSame('2026-12-31 18:30:00', $cutoff);

        $this->assertTrue($this->retention->marksFor(self::T, $this->row('2026-12-31 18:29:59'))['retention_over']);
        $this->assertFalse($this->retention->marksFor(self::T, $this->row($cutoff))['retention_over']);
    }

    public function test_a_document_another_feature_indexed_is_never_marked(): void
    {
        $this->table();
        $this->save(['keep_days' => 365]);

        foreach (['onboarding', 'lms', 'task', 'offboarding', 'competency', 'help_guide', 'staff_document'] as $source) {
            $this->assertSame(['retention_due_on' => null, 'retention_over' => false], $this->retention->marksFor(self::T, $this->row('2020-01-01 10:00:00', ['source_system' => $source])), $source);
        }
        $this->assertSame(['retention_due_on' => '2020-12-31', 'retention_over' => true], $this->retention->marksFor(self::T, $this->row('2020-01-01 10:00:00', ['source_system' => ''])), 'an empty source is no source');
    }

    public function test_a_document_in_the_trash_is_never_marked(): void
    {
        $this->table();
        $this->save(['keep_days' => 365]);

        $this->assertSame(['retention_due_on' => null, 'retention_over' => false], $this->retention->marksFor(self::T, $this->row('2020-01-01 10:00:00', ['deleted_at' => '2027-12-01 10:00:00'])));
        $this->assertSame(['retention_due_on' => '2020-12-31', 'retention_over' => true], $this->retention->marksFor(self::T, $this->row('2020-01-01 10:00:00', ['deleted_at' => null])));
    }

    public function test_a_row_that_does_not_say_where_it_came_from_or_when_is_not_marked(): void
    {
        $this->table();
        $this->save(['keep_days' => 365]);
        $none = ['retention_due_on' => null, 'retention_over' => false];

        $this->assertSame($none, $this->retention->marksFor(self::T, ['id' => 1, 'created_at' => '2020-01-01 10:00:00']), 'no source_system at all: not known, so not marked');
        $this->assertSame($none, $this->retention->marksFor(self::T, ['id' => 1, 'source_system' => null]), 'no day added');
        $this->assertSame($none, $this->retention->marksFor(self::T, $this->row('')), 'an empty day added');
        $this->assertSame($none, $this->retention->marksFor(self::T, $this->row('not a date')), 'a day added that is not a date');
        $this->assertSame($none, $this->retention->marksFor(self::T, $this->row('2020-13-45 10:00:00')), 'a day added that does not exist');
    }

    public function test_a_row_may_be_an_object_an_array_or_carry_a_date_object(): void
    {
        $this->table();
        $this->save(['keep_days' => 365]);
        $expected = ['retention_due_on' => '2027-12-31', 'retention_over' => true];

        $this->assertSame($expected, $this->retention->marksFor(self::T, (object) $this->row('2026-12-31 10:00:00')));
        $this->assertSame($expected, $this->retention->marksFor(self::T, $this->row('2026-12-31 10:00:00')));
        $this->assertSame($expected, $this->retention->marksFor(self::T, $this->row('2026-12-31 10:00:00', ['created_at' => CarbonImmutable::parse('2026-12-31 10:00:00', 'UTC')])));
    }

    public function test_marked_adds_the_two_keys_to_a_copy_and_leaves_the_row_it_was_given_alone(): void
    {
        $this->table();
        $this->save(['keep_days' => 365]);

        $array = $this->row('2026-12-31 10:00:00');
        $marked = $this->retention->marked(self::T, $array);
        $this->assertSame(['id', 'title', 'source_system', 'created_at', 'retention_due_on', 'retention_over'], array_keys($marked), 'the two keys come last; no key is renamed or removed');
        $this->assertSame(['id', 'title', 'source_system', 'created_at'], array_keys($array), 'the row given is not changed');

        $object = (object) $this->row('2026-12-31 10:00:00');
        $markedObject = $this->retention->marked(self::T, $object);
        $this->assertSame(['id', 'title', 'source_system', 'created_at', 'retention_due_on', 'retention_over'], array_keys(get_object_vars($markedObject)));
        $this->assertSame(['id', 'title', 'source_system', 'created_at'], array_keys(get_object_vars($object)));
        $this->assertNotSame($object, $markedObject);
    }

    public function test_marked_hands_back_the_very_same_row_when_the_organisation_has_no_keeping_time(): void
    {
        $this->table();

        $object = (object) $this->row('2020-01-01 10:00:00');
        $array = $this->row('2020-01-01 10:00:00');

        $this->assertSame($object, $this->retention->marked(self::T, $object), 'nothing saved: the same object, untouched');
        $this->assertSame($array, $this->retention->marked(self::T, $array));

        $this->save([]);   // opened and cleared
        $this->assertSame($object, $this->fresh()->marked(self::T, $object));
        $this->assertSame($array, $this->fresh()->marked(self::T, $array));
    }
}
