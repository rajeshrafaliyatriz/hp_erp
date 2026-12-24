<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\LeavePolicyArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\Crm\DocumentNumbers;
use App\Services\Leave\Policy\LeaveEngineSwitch;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\BuildsDocumentNumbersWorld;
use Tests\TestCase;

/**
 * The reader of Master Setup > Document numbers (`DocumentNumbers`): the pure format and the financial year, worked out by hand; the organisation's policy and what it falls back to; and the claim, which
 * must give the 1st, 2nd and 3rd number of a year, start a new financial year at 1, keep two organisations apart (and let them hold the SAME number), give a number back when a save is rolled back,
 * step over a number somebody made by hand, and leave the random code exactly as it was until a series is chosen.
 */
class DocumentNumbersTest extends TestCase
{
    use BuildsDocumentNumbersWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDocumentNumbersWorld();
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        LeaveEngineSwitch::flush();
        parent::tearDown();
    }

    /** A fresh object: its memo holds nothing (the real code asks `app()` each time). */
    private function numbers(): DocumentNumbers
    {
        return new DocumentNumbers();
    }

    private function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, 'UTC');
    }

    /** The old random code of a type, as every creation site writes it. */
    private function random(string $prefix = 'INV'): \Closure
    {
        return fn () => $prefix . '-RANDOM01';
    }

    // ── the pure parts, worked out by hand ───────────────────────────────────────────────────────────────────────────────────────

    public function test_a_number_is_the_prefix_the_year_and_the_sequence_padded_with_zeros(): void
    {
        $this->assertSame('INV/2026-27/00042', DocumentNumbers::format('INV', '/', 5, 42, '2026-27'));
        $this->assertSame('INV-2026-27-00042', DocumentNumbers::format('INV', '-', 5, 42, '2026-27'));
        $this->assertSame('INV/00042', DocumentNumbers::format('INV', '/', 5, 42));
        $this->assertSame('SO-007', DocumentNumbers::format('SO', '-', 3, 7));
        $this->assertSame('QT/2027/00000001', DocumentNumbers::format('QT', '/', 8, 1, '2027'));
        $this->assertSame('INV/2026-27/100000', DocumentNumbers::format('INV', '/', 5, 100000, '2026-27'), 'a number that outgrows the digits is simply wider');
        $this->assertSame('INV/2026-27/', DocumentNumbers::head('INV', '/', '2026-27'));
        $this->assertSame('INV-', DocumentNumbers::head('INV', '-'));
    }

    /** @return array<string, array{0: string, 1: int, 2: string, 3: int}> date, start month, label, the year the financial year starts in */
    public static function financialYears(): array
    {
        return [
            // start month 4 (April, what the platform has always had)
            '14 Feb 2027 is 2026-27' => ['2027-02-14', 4, '2026-27', 2026],
            '31 Mar 2027 is still 2026-27' => ['2027-03-31', 4, '2026-27', 2026],
            '1 Apr 2027 is 2027-28' => ['2027-04-01', 4, '2027-28', 2027],
            '1 Apr 2026 is 2026-27' => ['2026-04-01', 4, '2026-27', 2026],
            '31 Dec 2026 is 2026-27' => ['2026-12-31', 4, '2026-27', 2026],
            '1 Jan 2027 is 2026-27' => ['2027-01-01', 4, '2026-27', 2026],
            'leap day 29 Feb 2028 is 2027-28' => ['2028-02-29', 4, '2027-28', 2027],
            'the day after the leap day is still 2027-28' => ['2028-03-01', 4, '2027-28', 2027],
            'the label wraps the century' => ['2099-06-01', 4, '2099-00', 2099],
            // start month 1: the financial year is the calendar year and the label says so
            '1 Jan 2027 with start month 1 is 2027' => ['2027-01-01', 1, '2027', 2027],
            '31 Dec 2027 with start month 1 is 2027' => ['2027-12-31', 1, '2027', 2027],
            'leap day with start month 1 is 2028' => ['2028-02-29', 1, '2028', 2028],
            // another month: July to June
            '30 Jun 2027 with start month 7 is 2026-27' => ['2027-06-30', 7, '2026-27', 2026],
            '1 Jul 2027 with start month 7 is 2027-28' => ['2027-07-01', 7, '2027-28', 2027],
        ];
    }

    #[DataProvider('financialYears')]
    public function test_the_financial_year_of_a_date_is_worked_out_from_the_month_it_starts_in(string $date, int $startMonth, string $label, int $startYear): void
    {
        $this->assertSame($label, DocumentNumbers::fiscalYearLabel($date, $startMonth));
        $this->assertSame($startYear, DocumentNumbers::fiscalYearStart($date, $startMonth));
        $this->assertSame($label, DocumentNumbers::fiscalYearLabel($this->day($date), $startMonth), 'a Carbon date gives the same answer as its text');
    }

    public function test_a_start_month_that_is_not_a_month_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DocumentNumbers::fiscalYearLabel('2027-02-14', 13);
    }

    public function test_the_counter_key_names_the_kind_the_organisation_and_for_a_series_with_the_year_the_year_it_starts_in(): void
    {
        $this->assertSame('doc:invoice:6:2026', DocumentNumbers::counterKey('invoice', 6, 2026));
        $this->assertSame('doc:quote:6', DocumentNumbers::counterKey('quote', 6));
        $this->assertSame('doc:order:12:2027', DocumentNumbers::counterKey('order', 12, 2027));
        $this->assertLessThanOrEqual(60, strlen(DocumentNumbers::counterKey('invoice', 4294967295, 2026)), 'the key fits the counter table\'s VARCHAR(60)');
    }

    public function test_a_slash_in_a_number_never_reaches_a_file_name_and_a_random_code_is_left_as_it_is(): void
    {
        $this->assertSame('INV-2026-27-00042', DocumentNumbers::fileSafe('INV/2026-27/00042'));
        $this->assertSame('QT-AB12CD34', DocumentNumbers::fileSafe('QT-AB12CD34'), 'byte for byte what the file name was');
        $this->assertSame('SO-2027-00001', DocumentNumbers::fileSafe('SO/2027/00001'));
        $this->assertSame('a-b-c-d', DocumentNumbers::fileSafe('a"b\\c;d'));
        $this->assertSame('x-y', DocumentNumbers::fileSafe("x\r\ny"), 'a line break cannot reach a download header');
    }

    public function test_the_day_a_document_counts_as_made_on_is_its_own_date_or_today_on_the_organisations_clock(): void
    {
        $this->assertSame('2027-03-31', DocumentNumbers::dayOf('2027-03-31', self::DOC_T)->toDateString());
        $this->assertSame('2027-03-31', DocumentNumbers::dayOf('2027-03-31T18:30:00.000Z', self::DOC_T)->toDateString(), 'the time of day is ignored');
        $this->assertSame('2027-03-31', DocumentNumbers::dayOf($this->day('2027-03-31')->setTime(23, 59), self::DOC_T)->toDateString());

        // 20:00 UTC on 31 March is 01:30 on 1 April in India, which is the organisation's day (no timezone is saved here: the default is Asia/Kolkata)
        $this->travelTo(CarbonImmutable::parse('2027-03-31 20:00:00', 'UTC'));
        foreach ([null, '', 'not a date', '2027-02-30', 12345] as $notADate) {
            $this->assertSame('2027-04-01', DocumentNumbers::dayOf($notADate, self::DOC_T)->toDateString(), 'no usable date: today on the organisation\'s clock (' . json_encode($notADate) . ')');
        }
    }

    // ── the small checkers ───────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: mixed, 1: ?string}> */
    public static function prefixes(): array
    {
        return [
            'capitals' => ['INV', 'INV'], 'small letters are read as capitals' => ['inv', 'INV'], 'outer spaces' => ['  Bill ', 'BILL'], 'a dash inside' => ['TAX-INV', 'TAX-INV'],
            'digits' => ['2027', '2027'], 'a number from a form' => [2027, '2027'], 'one character' => ['A', 'A'], 'twelve characters' => ['ABCDEFGHIJKL', 'ABCDEFGHIJKL'],
            'thirteen characters' => ['ABCDEFGHIJKLM', null], 'a space inside' => ['IN V', null], 'a slash' => ['IN/V', null], 'starts with a dash' => ['-INV', null],
            'ends with a dash' => ['INV-', null], 'only a dash' => ['-', null], 'empty' => ['', null], 'only spaces' => ['   ', null], 'null' => [null, null],
            'a word with an accent' => ['FÄCTURA', null], 'a list' => [['INV'], null], 'true' => [true, null], 'a line break' => ["INV\n", 'INV'],
        ];
    }

    #[DataProvider('prefixes')]
    public function test_a_prefix_is_one_to_twelve_letters_digits_and_dashes_in_capitals(mixed $given, ?string $clean): void
    {
        $this->assertSame($clean, DocumentNumbers::prefix($given));
    }

    public function test_digits_are_a_whole_number_from_3_to_8(): void
    {
        foreach ([[3, 3], [8, 8], ['5', 5], [' 6 ', 6], [5.0, 5], ['7.0', 7]] as [$given, $clean]) {
            $this->assertSame($clean, DocumentNumbers::digits($given), json_encode($given));
        }
        foreach ([2, 9, 0, -5, 5.5, 'five', '', null, true, false, [5]] as $given) {
            $this->assertNull(DocumentNumbers::digits($given), json_encode($given));
        }
    }

    public function test_a_flag_a_separator_and_a_mode_accept_only_what_a_screen_sends(): void
    {
        foreach ([[true, true], [false, false], [1, true], [0, false], ['1', true], ['0', false], ['true', true], [' FALSE ', false]] as [$given, $clean]) {
            $this->assertSame($clean, DocumentNumbers::flag($given), json_encode($given));
        }
        foreach ([2, 'yes', '', null, [1], 1.5] as $given) {
            $this->assertNull(DocumentNumbers::flag($given), json_encode($given));
        }

        $this->assertSame('/', DocumentNumbers::separator(' / '));
        $this->assertSame('-', DocumentNumbers::separator('-'));
        foreach (['.', '', '//', null, 5, '\\'] as $given) {
            $this->assertNull(DocumentNumbers::separator($given), json_encode($given));
        }

        $this->assertSame('series', DocumentNumbers::mode(' Series '));
        $this->assertSame('random', DocumentNumbers::mode('random'));
        foreach (['serial', '', null, true, 1] as $given) {
            $this->assertNull(DocumentNumbers::mode($given), json_encode($given));
        }
    }

    // ── the policy ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_nothing_saved_every_kind_is_a_random_code(): void
    {
        $policy = $this->numbers()->policy(self::DOC_T);

        $this->assertSame('default', $policy['source']);
        $this->assertSame('/', $policy['separator']);
        foreach (['invoice' => 'INV', 'quote' => 'QT', 'order' => 'SO'] as $type => $prefix) {
            $this->assertSame(['mode' => 'random', 'prefix' => $prefix, 'digits' => 5, 'with_year' => true], $policy[$type]);
        }
        $this->assertSame($policy, DocumentNumbers::defaults());
        $this->assertSame($policy, $this->numbers()->policy(0), 'no organisation: the defaults');
    }

    public function test_a_saved_version_is_what_the_organisation_numbers_by_and_nobody_elses(): void
    {
        $this->saveNumbering(self::DOC_T, ['separator' => '-', 'invoice' => ['mode' => 'series', 'prefix' => 'bill', 'digits' => 6, 'with_year' => false]]);

        $policy = $this->numbers()->policy(self::DOC_T);
        $this->assertSame('organisation', $policy['source']);
        $this->assertSame('-', $policy['separator']);
        $this->assertSame(['mode' => 'series', 'prefix' => 'BILL', 'digits' => 6, 'with_year' => false], $policy['invoice']);
        $this->assertSame('random', $policy['quote']['mode'], 'a kind left out is a random code');

        $this->assertSame('default', $this->numbers()->policy(self::DOC_T2)['source'], 'another organisation has saved nothing');
    }

    public function test_a_version_that_starts_later_is_not_in_force_yet(): void
    {
        $clean = (new \App\Domain\MasterSetup\Areas\DocumentNumbersArea())->normalise(self::DOC_T, ['invoice' => ['mode' => 'series']]);
        (new PolicyStore())->append(self::DOC_T, DocumentNumbers::AREA, Scope::ORGANISATION, '', Version::SET, $clean, '2099-01-01', self::DOC_LONG_AGO, null, 1);

        $this->assertSame('default', $this->numbers()->policy(self::DOC_T)['source']);
    }

    public function test_a_stored_version_that_was_hand_edited_into_something_impossible_never_stops_a_document(): void
    {
        $store = new PolicyStore();
        $bad = static fn (array $payload) => $store->append(self::DOC_T, DocumentNumbers::AREA, Scope::ORGANISATION, '', Version::SET, $payload, self::DOC_LONG_AGO, self::DOC_LONG_AGO, null, 1);
        $series = ['mode' => 'series', 'prefix' => 'INV', 'digits' => 5, 'with_year' => true];

        // a separator that is neither / nor -: the whole thing is the defaults
        $bad(['separator' => '.', 'invoice' => $series]);
        $this->assertSame(DocumentNumbers::defaults(), $this->numbers()->policy(self::DOC_T));

        // one kind whose own numbers are impossible is a random code, the others stay what they were
        DB::table(PolicyStore::TABLE)->delete();
        $bad(['separator' => '/', 'invoice' => ['prefix' => 'IN V'] + $series, 'quote' => ['digits' => 2] + $series, 'order' => $series]);
        $policy = $this->numbers()->policy(self::DOC_T);
        $this->assertSame('random', $policy['invoice']['mode'], 'a prefix with a space');
        $this->assertSame('random', $policy['quote']['mode'], '2 digits');
        $this->assertSame('series', $policy['order']['mode']);
        $this->assertSame('organisation', $policy['source']);
    }

    public function test_a_host_without_the_policy_table_has_no_policy_and_any_other_error_is_not_hidden(): void
    {
        Schema::drop(PolicyStore::TABLE);
        $this->assertSame(DocumentNumbers::defaults(), $this->numbers()->policy(self::DOC_T), 'the policy table is not there: the defaults');
        $this->assertSame('INV-RANDOM01', $this->numbers()->claim(self::DOC_T, 'invoice', $this->day('2027-02-14'), $this->random()), 'and a document is made with its random code');

        // a different failure is a real one: the database refuses the lookup for some other reason
        Schema::create(PolicyStore::TABLE, function ($t) {
            $t->bigIncrements('id');
        });
        DB::listen(function ($query) {
            if (str_contains($query->sql, PolicyStore::TABLE)) {
                throw new \Illuminate\Database\QueryException('sqlite', $query->sql, [], new \PDOException('SQLSTATE[HY000]: General error: 8 attempt to write a readonly database'));
            }
        });
        $this->expectException(\Illuminate\Database\QueryException::class);
        $this->expectExceptionMessage('readonly database');
        $this->numbers()->policy(self::DOC_T);
    }

    public function test_one_object_asks_the_policy_once_per_organisation_and_forget_asks_again(): void
    {
        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'series']]);
        $numbers = $this->numbers();

        $asked = 0;
        DB::listen(function ($query) use (&$asked) {
            if (str_contains($query->sql, PolicyStore::TABLE)) {
                $asked++;
            }
        });

        $numbers->policy(self::DOC_T);
        $numbers->policy(self::DOC_T);
        $numbers->policy(self::DOC_T);
        $this->assertSame(1, $asked, 'three questions, one lookup');

        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'random']]);
        $this->assertSame('series', $numbers->policy(self::DOC_T)['invoice']['mode'], 'the object remembers what it was told');
        $numbers->forget();
        $this->assertSame('random', $numbers->policy(self::DOC_T)['invoice']['mode']);
    }

    // ── the claim: a random code stays exactly as it was ──────────────────────────────────────────────────────────────────────────

    public function test_until_a_series_is_chosen_the_creation_sites_own_random_code_is_returned_untouched_and_no_counter_is_made(): void
    {
        $calls = 0;
        $random = function () use (&$calls) {
            $calls++;

            return 'INV-AB12CD34';
        };

        $this->assertSame('INV-AB12CD34', $this->numbers()->claim(self::DOC_T, 'invoice', $this->day('2027-02-14'), $random));
        $this->assertSame(1, $calls, 'the old expression runs once, here');

        // a kind that is saved as random, another kind that is a series: the random one is still the old code and makes no counter
        $this->saveNumbering(self::DOC_T, ['quote' => ['mode' => 'series']]);
        $this->assertSame('INV-AB12CD34', $this->numbers()->claim(self::DOC_T, 'invoice', $this->day('2027-02-14'), $random));
        $this->assertNull($this->counterOf('doc:invoice:' . self::DOC_T . ':2026'));
        $this->assertNull($this->counterOf('doc:invoice:' . self::DOC_T));

        // an unknown kind and an unknown organisation
        $this->assertSame('X-1', $this->numbers()->claim(self::DOC_T, 'opportunity', $this->day('2027-02-14'), fn () => 'X-1'));
        $this->assertSame('X-2', $this->numbers()->claim(0, 'quote', $this->day('2027-02-14'), fn () => 'X-2'));
    }

    // ── the claim: a series ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_first_second_and_third_number_of_a_year_count_up_from_one(): void
    {
        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'series']]);
        $numbers = $this->numbers();

        $got = [];
        foreach ([1, 2, 3] as $ignored) {
            $got[] = $numbers->claim(self::DOC_T, 'invoice', $this->day('2027-02-14'), $this->random());
        }

        $this->assertSame(['INV/2026-27/00001', 'INV/2026-27/00002', 'INV/2026-27/00003'], $got);
        $this->assertSame(4, $this->counterOf('doc:invoice:' . self::DOC_T . ':2026'));
    }

    public function test_the_closure_is_not_run_for_a_series_so_no_random_code_is_made(): void
    {
        $this->saveNumbering(self::DOC_T, ['quote' => ['mode' => 'series']]);

        $this->assertSame('QT/2026-27/00001', $this->numbers()->claim(self::DOC_T, 'quote', $this->day('2027-02-14'), function () {
            $this->fail('a series has no random code');
        }));
    }

    public function test_the_three_kinds_each_have_their_own_series_and_their_own_letters(): void
    {
        $this->saveNumbering(self::DOC_T, ['separator' => '-', 'invoice' => ['mode' => 'series'], 'quote' => ['mode' => 'series', 'prefix' => 'offer', 'digits' => 3], 'order' => ['mode' => 'series', 'with_year' => false]]);
        $numbers = $this->numbers();
        $day = $this->day('2027-02-14');

        $this->assertSame('INV-2026-27-00001', $numbers->claim(self::DOC_T, 'invoice', $day, $this->random()));
        $this->assertSame('OFFER-2026-27-001', $numbers->claim(self::DOC_T, 'quote', $day, $this->random('QT')));
        $this->assertSame('SO-00001', $numbers->claim(self::DOC_T, 'order', $day, $this->random('SO')));
        $this->assertSame('INV-2026-27-00002', $numbers->claim(self::DOC_T, 'invoice', $day, $this->random()), 'one kind never moves another');
    }

    public function test_a_new_financial_year_starts_again_at_one_and_the_old_one_goes_on_where_it_was(): void
    {
        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'series']]);
        $numbers = $this->numbers();

        $this->assertSame('INV/2026-27/00001', $numbers->claim(self::DOC_T, 'invoice', $this->day('2027-03-30'), $this->random()));
        $this->assertSame('INV/2026-27/00002', $numbers->claim(self::DOC_T, 'invoice', $this->day('2027-03-31'), $this->random()));
        $this->assertSame('INV/2027-28/00001', $numbers->claim(self::DOC_T, 'invoice', $this->day('2027-04-01'), $this->random()), '1 April is the new year');
        $this->assertSame('INV/2027-28/00002', $numbers->claim(self::DOC_T, 'invoice', $this->day('2027-04-02'), $this->random()));
        // an invoice dated back into the old year belongs to the old year's series, which goes on where it was
        $this->assertSame('INV/2026-27/00003', $numbers->claim(self::DOC_T, 'invoice', $this->day('2027-03-15'), $this->random()));
    }

    public function test_without_the_year_the_counter_never_starts_again(): void
    {
        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'series', 'with_year' => false]]);
        $numbers = $this->numbers();

        $this->assertSame('INV/00001', $numbers->claim(self::DOC_T, 'invoice', $this->day('2027-03-31'), $this->random()));
        $this->assertSame('INV/00002', $numbers->claim(self::DOC_T, 'invoice', $this->day('2027-04-01'), $this->random()));
        $this->assertSame('INV/00003', $numbers->claim(self::DOC_T, 'invoice', $this->day('2028-04-01'), $this->random()));
        $this->assertSame(4, $this->counterOf('doc:invoice:' . self::DOC_T));
    }

    public function test_the_year_is_the_calendar_year_when_the_organisations_financial_year_starts_in_january(): void
    {
        // the one reader the platform has: the leave engine is on for the organisation and its leave policy says the year starts in January
        DB::statement('CREATE TABLE tenant_setting (id INTEGER PRIMARY KEY AUTOINCREMENT, sub_institute_id INTEGER, setting_key TEXT, setting_value TEXT, created_at TEXT, updated_at TEXT)');
        DB::table('tenant_setting')->insert([
            ['sub_institute_id' => self::DOC_T, 'setting_key' => 'ms.leave.engine', 'setting_value' => 'on'],
            ['sub_institute_id' => self::DOC_T, 'setting_key' => 'ms.leave.engine_from', 'setting_value' => '2020-01-01'],
        ]);
        (new PolicyStore())->append(self::DOC_T, LeavePolicyArea::KEY, Scope::ORGANISATION, '', Version::SET, ['cycle_start_month' => 1], self::DOC_LONG_AGO, self::DOC_LONG_AGO, null, 1);
        LeaveEngineSwitch::flush();
        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'series']]);
        $numbers = $this->numbers();

        $this->assertSame(1, $numbers->startMonth(self::DOC_T));
        $this->assertSame('INV/2027/00001', $numbers->claim(self::DOC_T, 'invoice', $this->day('2027-03-31'), $this->random()), '31 March is in the same year as 1 January');
        $this->assertSame('INV/2027/00002', $numbers->claim(self::DOC_T, 'invoice', $this->day('2027-12-31'), $this->random()));
        $this->assertSame('INV/2028/00001', $numbers->claim(self::DOC_T, 'invoice', $this->day('2028-01-01'), $this->random()));
        $this->assertSame(4, (new DocumentNumbers())->startMonth(self::DOC_T2), 'an organisation whose leave engine is off keeps April');
    }

    public function test_two_organisations_count_separately_and_both_hold_the_same_number(): void
    {
        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'series']]);
        $this->saveNumbering(self::DOC_T2, ['invoice' => ['mode' => 'series']]);
        $numbers = $this->numbers();
        $day = $this->day('2027-02-14');

        foreach ([self::DOC_T, self::DOC_T2, self::DOC_T, self::DOC_T2, self::DOC_T2] as $tenant) {
            $number = $numbers->claim($tenant, 'invoice', $day, $this->random());
            $this->document('invoice', $tenant, $number);
        }

        $this->assertSame(['INV/2026-27/00001', 'INV/2026-27/00002'], $this->numbersOf('invoice', self::DOC_T));
        $this->assertSame(['INV/2026-27/00001', 'INV/2026-27/00002', 'INV/2026-27/00003'], $this->numbersOf('invoice', self::DOC_T2), 'the SAME number in two organisations: the database accepted both');
    }

    public function test_a_number_given_back_by_a_rolled_back_save_is_the_next_number_claimed(): void
    {
        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'series']]);
        $numbers = $this->numbers();
        $day = $this->day('2027-02-14');

        $this->document('invoice', self::DOC_T, $numbers->claim(self::DOC_T, 'invoice', $day, $this->random()));

        $claimed = null;
        try {
            DB::transaction(function () use ($numbers, $day, &$claimed) {
                $claimed = $numbers->claim(self::DOC_T, 'invoice', $day, $this->random());
                throw new RuntimeException('the save failed');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame('INV/2026-27/00002', $claimed);
        $this->assertSame('INV/2026-27/00002', $numbers->claim(self::DOC_T, 'invoice', $day, $this->random()), 'the number went back with the rollback');
        $this->assertSame(3, $this->counterOf('doc:invoice:' . self::DOC_T . ':2026'));
    }

    public function test_a_first_claim_that_is_rolled_back_leaves_no_counter_behind_either(): void
    {
        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'series']]);
        $numbers = $this->numbers();

        try {
            DB::transaction(function () use ($numbers) {
                $numbers->claim(self::DOC_T, 'invoice', $this->day('2027-02-14'), $this->random());
                throw new RuntimeException('the save failed');
            });
        } catch (RuntimeException) {
        }

        $this->assertNull($this->counterOf('doc:invoice:' . self::DOC_T . ':2026'), 'not even the row that seeds the counter survives');
        $this->assertSame('INV/2026-27/00001', $numbers->claim(self::DOC_T, 'invoice', $this->day('2027-02-14'), $this->random()));
    }

    public function test_an_insert_that_fails_leaves_no_gap(): void
    {
        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'series']]);
        $numbers = $this->numbers();
        $day = $this->day('2027-02-14');
        $save = function (array $over) use ($numbers, $day): void {
            DB::transaction(function () use ($numbers, $day, $over) {
                $this->document('invoice', self::DOC_T, $numbers->claim(self::DOC_T, 'invoice', $day, $this->random()), $over);
            });
        };

        $save([]);
        try {
            $save(['subject' => null]);   // the table refuses a document with no subject
            $this->fail('the insert should have failed');
        } catch (\Illuminate\Database\QueryException) {
        }
        $save([]);
        $save([]);

        $this->assertSame(['INV/2026-27/00001', 'INV/2026-27/00002', 'INV/2026-27/00003'], $this->numbersOf('invoice', self::DOC_T), 'a failed save took no number with it');
    }

    // ── the claim: starting a counter, stepping over ─────────────────────────────────────────────────────────────────────────────

    public function test_the_first_claim_starts_after_the_highest_number_already_in_that_exact_series(): void
    {
        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'series']]);
        $this->document('invoice', self::DOC_T, 'INV/2026-27/00007');
        $this->document('invoice', self::DOC_T, 'INV/2026-27/00031');
        $gone = $this->document('invoice', self::DOC_T, 'INV/2026-27/00040');
        DB::table('crm_invoices')->where('id', $gone)->update(['deleted_at' => now()]);
        // none of these is in the series: another financial year, no year at all, the same text with something after it, another organisation, another prefix, a random code
        $this->document('invoice', self::DOC_T, 'INV/2025-26/00099');
        $this->document('invoice', self::DOC_T, 'INV/00098');
        $this->document('invoice', self::DOC_T, 'INV/2026-27/00097-A');
        $this->document('invoice', self::DOC_T, 'INV/2026-27/0096X');
        $this->document('invoice', self::DOC_T2, 'INV/2026-27/00095');
        $this->document('invoice', self::DOC_T, 'BILL/2026-27/00094');
        $this->document('invoice', self::DOC_T, 'INV-AB12CD34');

        $numbers = $this->numbers();
        $this->assertSame('INV/2026-27/00041', $numbers->claim(self::DOC_T, 'invoice', $this->day('2027-02-14'), $this->random()), 'the highest is 40, which belongs to a deleted row: its number is still taken');
        $this->assertSame('INV/2026-27/00042', $numbers->claim(self::DOC_T, 'invoice', $this->day('2027-02-14'), $this->random()));
    }

    public function test_the_highest_is_numeric_not_alphabetical_and_ignores_capitals(): void
    {
        $this->document('invoice', self::DOC_T, 'INV/2026-27/99999');
        $this->document('invoice', self::DOC_T, 'inv/2026-27/100003');   // typed in small letters: the column does not tell them apart
        $this->document('invoice', self::DOC_T, 'INV/2026-27/');
        $this->document('invoice', self::DOC_T, 'INV/2026-27/1234567890123456');   // too long to be one of ours: ignored, not overflowed

        $this->assertSame(100003, DocumentNumbers::highest(self::DOC_T, 'invoice', 'INV/2026-27/'));
        $this->assertSame(0, DocumentNumbers::highest(self::DOC_T2, 'invoice', 'INV/2026-27/'), 'another organisation\'s numbers are not counted');
        $this->assertSame(0, DocumentNumbers::highest(self::DOC_T, 'quote', 'INV/2026-27/'), 'and neither are another kind\'s');
    }

    public function test_a_number_somebody_made_by_hand_is_stepped_over(): void
    {
        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'series']]);
        $numbers = $this->numbers();
        $day = $this->day('2027-02-14');

        $this->document('invoice', self::DOC_T, $numbers->claim(self::DOC_T, 'invoice', $day, $this->random()));
        $this->document('invoice', self::DOC_T, $numbers->claim(self::DOC_T, 'invoice', $day, $this->random()));
        // a script writes 00003 and 00004 without asking the counter
        $this->document('invoice', self::DOC_T, 'INV/2026-27/00003');
        $this->document('invoice', self::DOC_T, 'INV/2026-27/00004');

        $this->assertSame('INV/2026-27/00005', $numbers->claim(self::DOC_T, 'invoice', $day, $this->random()));
        $this->assertSame('INV/2026-27/00006', $numbers->claim(self::DOC_T, 'invoice', $day, $this->random()));
    }

    public function test_changing_the_prefix_or_the_digits_keeps_counting(): void
    {
        $day = $this->day('2027-02-14');
        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'series']]);
        $this->document('invoice', self::DOC_T, $this->numbers()->claim(self::DOC_T, 'invoice', $day, $this->random()));
        $this->document('invoice', self::DOC_T, $this->numbers()->claim(self::DOC_T, 'invoice', $day, $this->random()));

        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'series', 'prefix' => 'bill', 'digits' => 7]]);
        $this->assertSame('BILL/2026-27/0000003', $this->numbers()->claim(self::DOC_T, 'invoice', $day, $this->random()));
    }

    public function test_a_series_that_starts_in_the_middle_of_a_year_starts_after_the_numbers_already_there(): void
    {
        // the organisation had been typing numbers of its own in the same shape; the series picks up after them
        $this->document('invoice', self::DOC_T, 'INV/2026-27/00012');
        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'series']]);

        $this->assertSame('INV/2026-27/00013', $this->numbers()->claim(self::DOC_T, 'invoice', $this->day('2027-02-14'), $this->random()));
    }

    // ── the claim: a host that cannot hold a series ──────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_counter_table_makes_the_random_code(): void
    {
        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'series']]);
        Schema::drop('g2g_number_sequences');

        $this->assertSame('INV-RANDOM01', $this->numbers()->claim(self::DOC_T, 'invoice', $this->day('2027-02-14'), $this->random()));
        $this->assertNull($this->numbers()->peek(self::DOC_T, 'invoice', $this->day('2027-02-14')), 'and there is no next number to show');
    }

    public function test_while_the_old_global_index_is_on_a_table_a_series_is_not_honoured_and_a_document_is_never_refused(): void
    {
        Schema::dropIfExists('crm_invoices');
        Schema::dropIfExists('crm_sales_orders');
        Schema::dropIfExists('crm_quotes');
        $this->buildDocumentNumbersWorld(false);   // the three tables as the host has them until the migration runs: unique on the number alone
        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'series'], 'quote' => ['mode' => 'series']]);

        $numbers = $this->numbers();
        $this->assertFalse($numbers->perOrganisationIndexes());
        $this->assertSame('INV-RANDOM01', $numbers->claim(self::DOC_T, 'invoice', $this->day('2027-02-14'), $this->random()));
        $this->assertNull($this->counterOf('doc:invoice:' . self::DOC_T . ':2026'), 'no counter is touched');

        $this->widenDocumentIndexes();
        $widened = $this->numbers();
        $this->assertTrue($widened->perOrganisationIndexes());
        $this->assertSame('INV/2026-27/00001', $widened->claim(self::DOC_T, 'invoice', $this->day('2027-02-14'), $this->random()));
    }

    public function test_the_old_index_is_what_refuses_the_same_number_in_two_organisations(): void
    {
        Schema::dropIfExists('crm_invoices');
        Schema::dropIfExists('crm_sales_orders');
        Schema::dropIfExists('crm_quotes');
        $this->buildDocumentNumbersWorld(false);

        $this->document('invoice', self::DOC_T, 'INV/2026-27/00001');
        $this->expectException(UniqueConstraintViolationException::class);
        $this->document('invoice', self::DOC_T2, 'INV/2026-27/00001');
    }

    // ── peek: what the preview shows, without claiming ───────────────────────────────────────────────────────────────────────────

    public function test_peek_shows_the_next_number_and_claims_nothing(): void
    {
        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'series']]);
        $numbers = $this->numbers();
        $day = $this->day('2027-02-14');

        $this->assertSame('INV/2026-27/00001', $numbers->peek(self::DOC_T, 'invoice', $day), 'a counter that does not exist yet starts at 1');
        $this->assertSame('INV/2026-27/00001', $numbers->peek(self::DOC_T, 'invoice', $day), 'asking twice is the same answer');
        $this->assertNull($this->counterOf('doc:invoice:' . self::DOC_T . ':2026'), 'and made no counter');

        $this->document('invoice', self::DOC_T, $numbers->claim(self::DOC_T, 'invoice', $day, $this->random()));
        $this->document('invoice', self::DOC_T, $numbers->claim(self::DOC_T, 'invoice', $day, $this->random()));
        $this->assertSame('INV/2026-27/00003', $numbers->peek(self::DOC_T, 'invoice', $day));
        $this->assertSame(3, $this->counterOf('doc:invoice:' . self::DOC_T . ':2026'), 'peeking left the counter where it was');
        $this->assertSame('INV/2026-27/00003', $numbers->claim(self::DOC_T, 'invoice', $day, $this->random()), 'what peek showed is what claim gives');

        $this->assertSame('INV/2027-28/00001', $numbers->peek(self::DOC_T, 'invoice', $this->day('2027-04-01')), 'the next year is its own series');
    }

    public function test_peek_steps_over_what_claim_would_step_over(): void
    {
        $this->saveNumbering(self::DOC_T, ['invoice' => ['mode' => 'series']]);
        $numbers = $this->numbers();
        $day = $this->day('2027-02-14');
        $this->document('invoice', self::DOC_T, $numbers->claim(self::DOC_T, 'invoice', $day, $this->random()));
        $this->document('invoice', self::DOC_T, 'INV/2026-27/00002');
        $this->document('invoice', self::DOC_T, 'INV/2026-27/00003');

        $shown = $numbers->peek(self::DOC_T, 'invoice', $day);
        $this->assertSame('INV/2026-27/00004', $shown);
        $this->assertSame($shown, $numbers->claim(self::DOC_T, 'invoice', $day, $this->random()));
    }

    public function test_peek_is_nothing_for_a_random_code_and_works_from_a_policy_it_is_given(): void
    {
        $numbers = $this->numbers();
        $day = $this->day('2027-02-14');

        $this->assertNull($numbers->peek(self::DOC_T, 'invoice', $day), 'nothing saved: a random code has no next number');
        $this->assertNull($numbers->peek(0, 'invoice', $day));
        $this->assertNull($numbers->peek(self::DOC_T, 'nonsense', $day));

        $asked = DocumentNumbers::from(['separator' => '-', 'quote' => ['mode' => 'series', 'prefix' => 'OFFER', 'digits' => 4, 'with_year' => false]]);
        $this->assertSame('OFFER-0001', $numbers->peek(self::DOC_T, 'quote', $day, $asked), 'the policy being looked at, not the saved one');
        $this->assertNull($numbers->peek(self::DOC_T, 'invoice', $day, $asked));
    }
}
