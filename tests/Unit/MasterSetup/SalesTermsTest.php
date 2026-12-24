<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use App\Services\Crm\SalesTerms;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The reader of Master Setup > Quote and invoice terms, with every date worked out by hand (plain PHP date arithmetic made the expected days, not the code under test).
 *
 * The two pure functions first (month ends, the 29th of February, the end of a year, 0 days, the two ranges, a time of day and a zone that must not move the day), the small checkers, then the
 * lookup of an organisation's terms through the real Resolver (a missing table, nothing saved, a saved version, a version that applies from a day, a hand-edited row that is impossible, another
 * organisation, the organisation's OWN clock), the two dates a document is made with, and the rule that fills a date and never overwrites one. The creation routes themselves are in
 * SalesTermsDocumentsTest. The organisations: 10 (the one under test) and 11 (another one, whose terms must never be read for 10).
 */
class SalesTermsTest extends TestCase
{
    private const T = 10;

    private const T2 = 11;

    /** A day long before any test run, so a version saved from it is in force whatever today is. */
    private const LONG_AGO = '2020-01-01';

    private PolicyStore $store;

    private SalesTerms $terms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        $facts = new class implements SubjectFacts {
            public function many(int $tenant, array $userIds): array
            {
                return [];
            }
        };
        $this->store = new PolicyStore();
        $this->terms = new SalesTerms(new Resolver($this->store, $facts));
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    /** The policy table exists on every host that has Master Setup; the "no table" test is the one that does not call this. */
    private function table(): void
    {
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
    }

    /** @param array<string, mixed> $payload */
    private function save(array $payload, string $from = self::LONG_AGO, int $tenant = self::T): void
    {
        $this->store->append($tenant, SalesTerms::AREA, Scope::ORGANISATION, '', Version::SET, $payload, $from, min($from, self::LONG_AGO), null, 1);
        $this->terms->forget();
    }

    /** The organisation's own timezone, a row of its settings. */
    private function zone(int $tenant, string $zone): void
    {
        if (! Schema::hasTable('tenant_setting')) {
            Schema::create('tenant_setting', function ($t) {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('sub_institute_id');
                $t->string('setting_key', 96);
                $t->text('setting_value')->nullable();
                $t->timestamps();
            });
        }
        DB::table('tenant_setting')->insert(['sub_institute_id' => $tenant, 'setting_key' => 'org.timezone', 'setting_value' => $zone, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function day(string $date, string $zone = 'UTC'): CarbonImmutable
    {
        return CarbonImmutable::parse($date, $zone);
    }

    // ── validTill, the pure function ─────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: int, 2: string}> the day a quote is made, the days it stays valid, and the last day it is valid, worked out with plain PHP dates */
    public static function validTillCases(): array
    {
        return [
            'an ordinary day' => ['2027-02-14', 15, '2027-03-01'],
            'one day' => ['2027-02-14', 1, '2027-02-15'],
            'across the end of February' => ['2027-02-14', 30, '2027-03-16'],
            'a month end into the next month' => ['2027-03-31', 30, '2027-04-30'],
            'from the 31st of January in a year with a short February' => ['2027-01-31', 30, '2027-03-02'],
            'from the 31st of January in a leap year' => ['2028-01-31', 30, '2028-03-01'],
            'from the 29th of February' => ['2028-02-29', 1, '2028-03-01'],
            'a year after the 29th of February' => ['2028-02-29', 365, '2029-02-28'],
            'a year and a day after the 29th of February' => ['2028-02-29', 366, '2029-03-01'],
            'across the end of the year' => ['2026-12-31', 1, '2027-01-01'],
            'the example of the preview' => ['2026-12-21', 15, '2027-01-05'],
            'a year of days from a day in a year with no 29th of February ahead' => ['2027-02-14', 365, '2028-02-14'],
            'the most days a quote may stay valid' => ['2026-12-21', 3650, '2036-12-18'],
        ];
    }

    #[DataProvider('validTillCases')]
    public function test_a_quote_is_valid_till_its_day_plus_whole_days(string $madeOn, int $days, string $expected): void
    {
        $this->assertSame($expected, SalesTerms::validTill($this->day($madeOn), $days));
    }

    // ── dueDate, the pure function ───────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: int, 2: string}> the invoice date, the days after it, and the day it is due */
    public static function dueDateCases(): array
    {
        return [
            '0 days is the invoice date itself' => ['2027-02-14', 0, '2027-02-14'],
            'one day' => ['2027-02-28', 1, '2027-03-01'],
            'the example of the preview' => ['2026-12-21', 45, '2027-02-04'],
            'thirty days from the end of January' => ['2027-01-31', 30, '2027-03-02'],
            'thirty days from the end of January in a leap year' => ['2028-01-31', 30, '2028-03-01'],
            'from the 28th of February in a leap year' => ['2028-02-28', 1, '2028-02-29'],
            'from the 29th of February' => ['2028-02-29', 365, '2029-02-28'],
            'across the end of the year' => ['2026-12-23', 45, '2027-02-06'],
            'the most days after the date' => ['2027-02-14', 365, '2028-02-14'],
            '45 days' => ['2027-02-14', 45, '2027-03-31'],
        ];
    }

    #[DataProvider('dueDateCases')]
    public function test_an_invoice_is_due_its_date_plus_whole_days(string $dated, int $days, string $expected): void
    {
        $this->assertSame($expected, SalesTerms::dueDate($this->day($dated), $days));
    }

    public function test_zero_days_is_a_due_date_for_an_invoice_and_no_date_for_a_quote(): void
    {
        $this->assertSame('2027-02-14', SalesTerms::dueDate($this->day('2027-02-14'), 0), 'an invoice may be due on its own date');
        $this->assertNull(SalesTerms::validTill($this->day('2027-02-14'), 0), 'a quote valid for no days is not a validity at all');
    }

    public function test_no_number_and_a_number_outside_its_range_are_no_date(): void
    {
        $day = $this->day('2027-02-14');

        $this->assertNull(SalesTerms::validTill($day, null));
        $this->assertNull(SalesTerms::validTill($day, -1));
        $this->assertNull(SalesTerms::validTill($day, 3651));
        $this->assertSame('2027-02-15', SalesTerms::validTill($day, 1), 'the fewest');
        $this->assertNotNull(SalesTerms::validTill($day, 3650), 'the most');

        $this->assertNull(SalesTerms::dueDate($day, null));
        $this->assertNull(SalesTerms::dueDate($day, -1));
        $this->assertNull(SalesTerms::dueDate($day, 366));
        $this->assertNotNull(SalesTerms::dueDate($day, 365), 'the most');
    }

    public function test_the_calendar_day_a_date_shows_is_what_counts_not_its_time_or_its_zone(): void
    {
        // 23:59:59 on the 14th and 00:00:00 on the 14th are the same day; so are the same wall-clock day in two zones that are a whole day apart in UTC
        $this->assertSame('2027-03-01', SalesTerms::validTill($this->day('2027-02-14 23:59:59'), 15));
        $this->assertSame('2027-03-01', SalesTerms::validTill($this->day('2027-02-14 00:00:00'), 15));
        $this->assertSame('2027-03-01', SalesTerms::validTill($this->day('2027-02-14 00:30:00', 'Asia/Kolkata'), 15), '00:30 on the 14th in India is still the 14th, though it is the 13th in UTC');
        $this->assertSame('2027-03-01', SalesTerms::validTill($this->day('2027-02-14 23:30:00', 'America/Los_Angeles'), 15), '23:30 on the 14th in Los Angeles is still the 14th, though it is the 15th in UTC');
        $this->assertSame('2027-03-14', SalesTerms::dueDate($this->day('2027-02-14 23:30:00', 'America/Los_Angeles'), 28));
        $this->assertSame('2027-03-14', SalesTerms::dueDate($this->day('2027-02-14 00:30:00', 'Asia/Kolkata'), 28));
    }

    public function test_a_clock_change_cannot_move_the_day(): void
    {
        // the United States moved its clocks forward on 14 March 2027; a day and its 30th day after it are plain calendar days
        $this->assertSame('2027-03-31', SalesTerms::dueDate($this->day('2027-03-01 00:00:00', 'America/New_York'), 30));
        $this->assertSame('2027-04-13', SalesTerms::dueDate($this->day('2027-03-14 02:30:00', 'America/New_York'), 30));
        $this->assertSame('2027-03-14', SalesTerms::dueDate($this->day('2027-02-12 00:00:00', 'America/New_York'), 30));
    }

    public function test_the_date_it_is_given_is_not_changed(): void
    {
        $mutable = Carbon::parse('2027-02-14 10:00:00', 'UTC');
        $immutable = CarbonImmutable::parse('2027-02-14 10:00:00', 'UTC');

        SalesTerms::validTill($mutable, 15);
        SalesTerms::dueDate($mutable, 15);
        SalesTerms::validTill($immutable, 15);
        SalesTerms::dueDate($immutable, 15);

        $this->assertSame('2027-02-14 10:00:00', $mutable->format('Y-m-d H:i:s'));
        $this->assertSame('2027-02-14 10:00:00', $immutable->format('Y-m-d H:i:s'));
    }

    // ── the small checkers ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_box_left_empty_is_nothing_or_only_spaces(): void
    {
        $this->assertTrue(SalesTerms::blank(null));
        $this->assertTrue(SalesTerms::blank(''));
        $this->assertTrue(SalesTerms::blank("  \t "));
        $this->assertFalse(SalesTerms::blank('0'), '"0" is a typed number');
        $this->assertFalse(SalesTerms::blank(0), '0 is a number');
        $this->assertFalse(SalesTerms::blank('2027-03-01'));
        $this->assertFalse(SalesTerms::blank(false), 'not an empty box');
    }

    /** @return array<string, array{0: mixed, 1: ?int}> a value => the days a quote may stay valid it reads as */
    public static function quoteDayValues(): array
    {
        return [
            '1 is the fewest' => [1, 1],
            '3650 is the most' => [3650, 3650],
            'text is read' => [' 15 ', 15],
            'a whole float' => [15.0, 15],
            'a numeric string' => ['30', 30],
            '0 is not a validity' => [0, null],
            '3651 is too many' => [3651, null],
            'negative' => [-5, null],
            'a fraction' => [1.5, null],
            'a fraction as text' => ['1.5', null],
            'a word' => ['fifteen', null],
            'true' => [true, null],
            'false' => [false, null],
            'an empty box' => ['', null],
            'nothing' => [null, null],
            'a list' => [[15], null],
        ];
    }

    #[DataProvider('quoteDayValues')]
    public function test_the_days_a_quote_stays_valid_are_a_whole_number_from_1_to_3650(mixed $value, ?int $expected): void
    {
        $this->assertSame($expected, SalesTerms::quoteDays($value));
    }

    /** @return array<string, array{0: mixed, 1: ?int}> a value => the days after its date an invoice is due it reads as */
    public static function paymentDayValues(): array
    {
        return [
            '0 is the invoice date' => [0, 0],
            '0 as text' => ['0', 0],
            '365 is the most' => [365, 365],
            'text is read' => [' 45 ', 45],
            '366 is too many' => [366, null],
            'negative' => [-1, null],
            'a fraction' => [0.5, null],
            'a word' => ['soon', null],
            'true' => [true, null],
            'an empty box' => ['  ', null],
            'nothing' => [null, null],
        ];
    }

    #[DataProvider('paymentDayValues')]
    public function test_the_days_after_its_date_an_invoice_is_due_are_a_whole_number_from_0_to_365(mixed $value, ?int $expected): void
    {
        $this->assertSame($expected, SalesTerms::paymentDays($value));
    }

    // ── the lookup ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_policy_table_has_nothing_saved_and_every_question_still_answers(): void
    {
        $this->assertFalse(Schema::hasTable('g2g_ms_policy_version'));

        $this->assertSame(SalesTerms::defaults(), $this->terms->for(self::T));
        $this->assertNull($this->terms->quoteValidTill(self::T, '2027-02-14'));
        $this->assertNull($this->terms->invoiceDueDate(self::T, '2027-02-14'));
        $this->assertFalse($this->terms->expiresQuotes(self::T));
        $this->assertSame('', $this->terms->fillValidTill(self::T, ''), 'what the site gave is what comes back');
    }

    public function test_nothing_saved_is_nothing_set(): void
    {
        $this->table();

        $this->assertSame(['quote_valid_days' => null, 'payment_days' => null, 'source' => 'default'], SalesTerms::defaults());
        $this->assertSame(SalesTerms::defaults(), $this->terms->for(self::T));
        $this->assertNull($this->terms->quoteValidTill(self::T));
        $this->assertNull($this->terms->invoiceDueDate(self::T, '2027-02-14'));
        $this->assertFalse($this->terms->expiresQuotes(self::T));
    }

    public function test_a_saved_version_is_what_the_organisation_gets(): void
    {
        $this->table();
        $this->save(['quote_valid_days' => 15, 'payment_days' => 45]);

        $this->assertSame(['quote_valid_days' => 15, 'payment_days' => 45, 'source' => 'organisation'], $this->terms->for(self::T));
        $this->assertTrue($this->terms->expiresQuotes(self::T));
        $this->assertSame('2027-03-01', $this->terms->quoteValidTill(self::T, '2027-02-14'));
        $this->assertSame('2027-03-31', $this->terms->invoiceDueDate(self::T, '2027-02-14'));
    }

    public function test_either_number_may_be_left_empty_on_its_own(): void
    {
        $this->table();

        $this->save(['quote_valid_days' => 15, 'payment_days' => null]);
        $this->assertSame(['quote_valid_days' => 15, 'payment_days' => null, 'source' => 'organisation'], $this->terms->for(self::T));
        $this->assertSame('2027-03-01', $this->terms->quoteValidTill(self::T, '2027-02-14'));
        $this->assertNull($this->terms->invoiceDueDate(self::T, '2027-02-14'));

        $this->save(['quote_valid_days' => null, 'payment_days' => 0]);
        $this->assertSame(['quote_valid_days' => null, 'payment_days' => 0, 'source' => 'organisation'], $this->terms->for(self::T));
        $this->assertFalse($this->terms->expiresQuotes(self::T), 'no number for quotes: nothing is marked Expired');
        $this->assertNull($this->terms->quoteValidTill(self::T, '2027-02-14'));
        $this->assertSame('2027-02-14', $this->terms->invoiceDueDate(self::T, '2027-02-14'), '0 days: due on the invoice date');
    }

    public function test_a_version_saved_with_both_boxes_empty_is_the_organisations_own_choice_and_changes_nothing(): void
    {
        $this->table();
        $this->save(['quote_valid_days' => null, 'payment_days' => null]);

        $this->assertSame(['quote_valid_days' => null, 'payment_days' => null, 'source' => 'organisation'], $this->terms->for(self::T));
        $this->assertFalse($this->terms->expiresQuotes(self::T));
    }

    public function test_a_later_version_replaces_an_earlier_one_whole(): void
    {
        $this->table();
        $this->save(['quote_valid_days' => 15, 'payment_days' => 45]);
        $this->save(['quote_valid_days' => 30, 'payment_days' => null]);

        $this->assertSame(['quote_valid_days' => 30, 'payment_days' => null, 'source' => 'organisation'], $this->terms->for(self::T));
    }

    public function test_a_version_that_starts_later_applies_only_from_its_day(): void
    {
        $this->table();
        $this->save(['quote_valid_days' => 15, 'payment_days' => 45]);
        $this->save(['quote_valid_days' => 60, 'payment_days' => 10], '2027-03-01');

        $this->travelTo($this->day('2027-02-28 12:00:00'));
        $this->terms->forget();
        $this->assertSame(15, $this->terms->for(self::T)['quote_valid_days'], 'before its day the earlier terms hold');

        $this->travelTo($this->day('2027-03-01 12:00:00'));
        $this->terms->forget();
        $this->assertSame(['quote_valid_days' => 60, 'payment_days' => 10, 'source' => 'organisation'], $this->terms->for(self::T), 'on its day the new terms hold');
        $this->assertSame('2027-04-30', $this->terms->quoteValidTill(self::T, '2027-03-01'));
    }

    public function test_a_day_may_be_asked_about_and_one_that_is_not_a_day_is_refused(): void
    {
        $this->table();
        $this->save(['quote_valid_days' => 15, 'payment_days' => null]);
        $this->save(['quote_valid_days' => 60, 'payment_days' => null], '2027-03-01');

        $this->assertSame(15, $this->terms->for(self::T, '2027-02-28')['quote_valid_days']);
        $this->assertSame(60, $this->terms->for(self::T, '2027-03-01')['quote_valid_days']);

        $this->expectException(InvalidArgumentException::class);
        $this->terms->for(self::T, '1 March 2027');
    }

    public function test_a_stored_row_that_is_not_a_policy_anybody_could_have_saved_loses_only_the_number_that_is_wrong(): void
    {
        $this->table();

        // hand-edited rows: 0 days of validity, 4000, a word, a fraction; a due date number that is fine next to a validity that is not
        foreach ([[0, 30], [4000, 30], ['long', 30], [1.5, 30]] as [$bad, $good]) {
            $this->save(['quote_valid_days' => $bad, 'payment_days' => $good]);
            $this->assertSame(['quote_valid_days' => null, 'payment_days' => 30, 'source' => 'organisation'], $this->terms->for(self::T), 'quote days ' . json_encode($bad));
        }
        foreach ([[15, 400], [15, -1], [15, 'soon'], [15, true]] as [$good, $bad]) {
            $this->save(['quote_valid_days' => $good, 'payment_days' => $bad]);
            $this->assertSame(['quote_valid_days' => 15, 'payment_days' => null, 'source' => 'organisation'], $this->terms->for(self::T), 'payment days ' . json_encode($bad));
        }

        $this->save(['something_else' => 7]);
        $this->assertSame(['quote_valid_days' => null, 'payment_days' => null, 'source' => 'organisation'], $this->terms->for(self::T), 'a payload with neither key is two empty boxes');
    }

    public function test_another_organisations_terms_are_never_read_for_this_one(): void
    {
        $this->table();
        $this->save(['quote_valid_days' => 15, 'payment_days' => 45], self::LONG_AGO, self::T2);

        $this->assertSame(SalesTerms::defaults(), $this->terms->for(self::T), 'T has saved nothing');
        $this->assertNull($this->terms->quoteValidTill(self::T, '2027-02-14'));
        $this->assertFalse($this->terms->expiresQuotes(self::T));

        $this->assertSame(15, $this->terms->for(self::T2)['quote_valid_days']);
        $this->assertSame('2027-03-01', $this->terms->quoteValidTill(self::T2, '2027-02-14'));

        $this->save(['quote_valid_days' => 30, 'payment_days' => null], self::LONG_AGO, self::T);
        $this->assertSame(15, $this->terms->for(self::T2)['quote_valid_days'], 'saving for T does not touch T2');
    }

    public function test_no_organisation_is_nothing_set(): void
    {
        $this->table();

        $this->assertSame(SalesTerms::defaults(), $this->terms->for(0));
        $this->assertSame(SalesTerms::defaults(), $this->terms->for(-3));
        $this->assertNull($this->terms->quoteValidTill(0, '2027-02-14'));
    }

    public function test_the_answer_is_kept_for_the_life_of_the_object_and_forget_asks_again(): void
    {
        $this->table();
        $this->save(['quote_valid_days' => 15, 'payment_days' => null]);

        $this->assertSame(15, $this->terms->for(self::T)['quote_valid_days']);

        DB::enableQueryLog();
        $this->terms->for(self::T);
        $this->terms->quoteValidTill(self::T, '2027-02-14');
        $this->terms->expiresQuotes(self::T);
        $asked = array_filter(DB::getQueryLog(), fn (array $q) => str_contains($q['query'], 'g2g_ms_policy_version'));
        DB::disableQueryLog();
        $this->assertCount(0, $asked, 'the policy is asked once per organisation and day, not on every question');

        // a new version saved behind its back is not seen until it forgets
        $this->store->append(self::T, SalesTerms::AREA, Scope::ORGANISATION, '', Version::SET, ['quote_valid_days' => 90, 'payment_days' => null], self::LONG_AGO, self::LONG_AGO, null, 1);
        $this->assertSame(15, $this->terms->for(self::T)['quote_valid_days']);
        $this->terms->forget();
        $this->assertSame(90, $this->terms->for(self::T)['quote_valid_days']);
    }

    // ── the organisation's own clock ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_quote_made_near_midnight_counts_as_made_on_the_organisations_day_not_the_servers(): void
    {
        $this->table();
        $this->save(['quote_valid_days' => 15, 'payment_days' => 45]);
        $this->zone(self::T, 'Asia/Kolkata');
        $this->zone(self::T2, 'America/Los_Angeles');
        $this->save(['quote_valid_days' => 15, 'payment_days' => 45], self::LONG_AGO, self::T2);

        // 19:00 UTC on 14 Feb is 00:30 on 15 Feb in India and 11:00 on 14 Feb in Los Angeles
        $this->travelTo($this->day('2027-02-14 19:00:00'));
        $this->terms->forget();

        $this->assertSame('2027-03-02', $this->terms->quoteValidTill(self::T), 'India: made on the 15th, valid till the 2nd of March');
        $this->assertSame('2027-03-01', $this->terms->quoteValidTill(self::T2), 'Los Angeles: made on the 14th, valid till the 1st of March');
        $this->assertSame('2027-04-01', $this->terms->invoiceDueDate(self::T, null), 'an invoice with no date is dated today on the organisation\'s clock: the 15th + 45');
        $this->assertSame('2027-03-31', $this->terms->invoiceDueDate(self::T2, ''), 'an empty date is no date: the 14th + 45');
    }

    public function test_a_date_the_document_carries_is_used_as_it_is_whatever_the_clock_says(): void
    {
        $this->table();
        $this->save(['quote_valid_days' => 15, 'payment_days' => 45]);
        $this->travelTo($this->day('2027-02-14 19:00:00'));
        $this->terms->forget();

        $this->assertSame('2027-03-31', $this->terms->invoiceDueDate(self::T, '2027-02-14'), 'a typed invoice date, however late in the evening it is made');
        $this->assertSame('2027-03-31', $this->terms->invoiceDueDate(self::T, $this->day('2027-02-14 23:59:59')), 'a date object counts by its calendar day');
        $this->assertSame('2027-03-31', $this->terms->invoiceDueDate(self::T, '2027-02-14T08:00:00+05:30'), 'a date and a time count by the date');
        $this->assertSame('2027-03-01', $this->terms->quoteValidTill(self::T, '2027-02-14'), 'a quote made on a given day');
        $this->assertSame('2000-01-31', $this->terms->invoiceDueDate(self::T, '1999-12-17'), 'a date long ago is used as it is');
        $this->assertSame('2027-04-01', $this->terms->invoiceDueDate(self::T, 'not a date'), 'a text that is not a date is no date: today on the organisation\'s clock, the 15th');
        $this->assertSame('2027-04-01', $this->terms->invoiceDueDate(self::T, '2027-02-30'), 'a day that does not exist is no date either');
    }

    public function test_a_version_that_starts_on_the_organisations_next_day_is_already_in_force_there(): void
    {
        $this->table();
        $this->zone(self::T, 'Asia/Kolkata');
        $this->zone(self::T2, 'America/Los_Angeles');
        $this->save(['quote_valid_days' => 15, 'payment_days' => null], '2027-02-15', self::T);
        $this->save(['quote_valid_days' => 15, 'payment_days' => null], '2027-02-15', self::T2);

        // 19:00 UTC on the 14th is already the 15th in India and still the 14th in Los Angeles
        $this->travelTo($this->day('2027-02-14 19:00:00'));
        $this->terms->forget();

        $this->assertSame(15, $this->terms->for(self::T)['quote_valid_days'], 'India is on the 15th');
        $this->assertNull($this->terms->for(self::T2)['quote_valid_days'], 'Los Angeles is still on the 14th');
    }

    // ── fill, never overwrite ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_quote_without_a_date_gets_its_day_plus_the_days_and_a_typed_date_always_wins(): void
    {
        $this->table();
        $this->save(['quote_valid_days' => 15, 'payment_days' => 45]);

        $this->assertSame('2027-03-01', $this->terms->fillValidTill(self::T, null, '2027-02-14'), 'nothing typed');
        $this->assertSame('2027-03-01', $this->terms->fillValidTill(self::T, '', '2027-02-14'), 'an empty string counts as none');
        $this->assertSame('2027-03-01', $this->terms->fillValidTill(self::T, '   ', '2027-02-14'), 'only spaces count as none');
        $this->assertSame('2027-12-31', $this->terms->fillValidTill(self::T, '2027-12-31', '2027-02-14'), 'a typed date wins, even a later one');
        $this->assertSame('2027-02-20', $this->terms->fillValidTill(self::T, '2027-02-20', '2027-02-14'), 'and an earlier one');
        $this->assertSame('2020-01-01', $this->terms->fillValidTill(self::T, '2020-01-01', '2027-02-14'), 'even one in the past');
        $this->assertSame('tomorrow', $this->terms->fillValidTill(self::T, 'tomorrow', '2027-02-14'), 'text that is not a date is still what a person typed: it is not replaced');
        $this->assertSame('2027-03-01', $this->terms->fillValidTill(self::T, null, $this->day('2027-02-14 05:00:00')), 'the day it is made on may be a date object');
    }

    public function test_an_invoice_without_a_due_date_gets_its_date_plus_the_days_and_a_typed_date_always_wins(): void
    {
        $this->table();
        $this->save(['quote_valid_days' => 15, 'payment_days' => 45]);
        $this->travelTo($this->day('2027-02-14 10:00:00'));   // 15:30 on the 14th on the organisation's clock

        $this->assertSame('2027-03-31', $this->terms->fillDueDate(self::T, null, '2027-02-14'), 'nothing typed');
        $this->assertSame('2027-03-31', $this->terms->fillDueDate(self::T, '', '2027-02-14'), 'an empty string counts as none');
        $this->assertSame('2027-03-31', $this->terms->fillDueDate(self::T, " \t", '2027-02-14'), 'only spaces count as none');
        $this->assertSame('2027-02-20', $this->terms->fillDueDate(self::T, '2027-02-20', '2027-02-14'), 'a typed date wins');
        $this->assertSame('2030-01-01', $this->terms->fillDueDate(self::T, '2030-01-01', '2027-02-14'));
        $this->assertSame('2027-03-31', $this->terms->fillDueDate(self::T, null, null), 'an invoice with no date at all is dated today, the 14th on the organisation\'s clock: + 45 days');
    }

    public function test_with_nothing_saved_what_the_site_was_given_comes_back_exactly(): void
    {
        $this->table();

        foreach ([null, '', '   ', '2027-12-31', 'tomorrow', 0] as $given) {
            $this->assertSame($given, $this->terms->fillValidTill(self::T, $given, '2027-02-14'), 'a quote: ' . json_encode($given));
            $this->assertSame($given, $this->terms->fillDueDate(self::T, $given, '2027-02-14'), 'an invoice: ' . json_encode($given));
        }
    }

    public function test_a_number_saved_for_one_kind_of_document_does_not_fill_the_other(): void
    {
        $this->table();
        $this->save(['quote_valid_days' => 15, 'payment_days' => null]);

        $this->assertSame('2027-03-01', $this->terms->fillValidTill(self::T, null, '2027-02-14'));
        $this->assertNull($this->terms->fillDueDate(self::T, null, '2027-02-14'), 'no number for invoices: no due date');
        $this->assertSame('', $this->terms->fillDueDate(self::T, '', '2027-02-14'));

        $this->save(['quote_valid_days' => null, 'payment_days' => 30]);
        $this->assertNull($this->terms->fillValidTill(self::T, null, '2027-02-14'));
        $this->assertSame('2027-03-16', $this->terms->fillDueDate(self::T, null, '2027-02-14'));
    }
}
