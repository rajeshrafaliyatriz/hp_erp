<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use App\Services\Crm\OutreachLimits;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The reader of Master Setup > Outreach limits, with every boundary worked out by hand.
 *
 * The pure functions first (`inQuiet` at every edge of a window that crosses midnight and of one that does not, the time and number checkers, the words), then the lookup of an
 * organisation's limits through the real Resolver (a missing table, nothing saved, a saved version, a version that applies from a day, a hand-edited row that is impossible, another
 * organisation), the organisation's OWN clock, and `refusal` where it needs no message at all. The counting of messages already sent is in OutreachLimitsRefusalTest. The
 * organisations: 10 (the one under test) and 11 (another one, whose limits must never be read for 10).
 */
class OutreachLimitsTest extends TestCase
{
    private const T = 10;

    private const T2 = 11;

    /** A day long before any test run, so a version saved from it is in force whatever today is. */
    private const LONG_AGO = '2020-01-01';

    private PolicyStore $store;

    private OutreachLimits $limits;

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
        $this->limits = new OutreachLimits(new Resolver($this->store, $facts));
    }

    /** The policy table exists on every host that has Master Setup; the "no table" tests are the ones that do not call this. */
    private function table(): void
    {
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
    }

    /** @param array<string, mixed> $payload */
    private function save(array $payload, string $from = self::LONG_AGO, int $tenant = self::T): void
    {
        $this->store->append($tenant, OutreachLimits::AREA, Scope::ORGANISATION, '', Version::SET, $payload, $from, min($from, self::LONG_AGO), null, 1);
        $this->limits->forget();
    }

    /** @return array<string, mixed> the four limits of an organisation that saved only what it names */
    private function own(array $over = []): array
    {
        return array_replace(['daily_cap' => null, 'weekly_per_contact' => null, 'quiet_from' => null, 'quiet_to' => null], $over);
    }

    // ── inQuiet, the pure function ───────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string, 1: bool}> a time of day => whether it is quiet in 21:00 to 08:00 (the window crosses midnight) */
    public static function acrossMidnight(): array
    {
        return [
            '20:59 is the last minute before the window' => ['20:59', false],
            '21:00 is the first quiet minute' => ['21:00', true],
            '21:01' => ['21:01', true],
            '23:59 is quiet' => ['23:59', true],
            '00:00 is quiet (the window crosses midnight)' => ['00:00', true],
            '03:00 is quiet' => ['03:00', true],
            '07:59 is the last quiet minute' => ['07:59', true],
            '08:00 is the first minute after the window' => ['08:00', false],
            '08:01' => ['08:01', false],
            'noon' => ['12:00', false],
            '17:30' => ['17:30', false],
        ];
    }

    #[DataProvider('acrossMidnight')]
    public function test_a_window_that_crosses_midnight_is_quiet_from_its_start_up_to_but_not_including_its_end(string $time, bool $quiet): void
    {
        $this->assertSame($quiet, OutreachLimits::inQuiet($time, '21:00', '08:00'));
    }

    /** @return array<string, array{0: string, 1: bool}> a time of day => whether it is quiet in 13:00 to 15:00 (the window stays in one day) */
    public static function withinOneDay(): array
    {
        return [
            '12:59' => ['12:59', false],
            '13:00 is the first quiet minute' => ['13:00', true],
            '14:59 is the last quiet minute' => ['14:59', true],
            '15:00 is the first minute after the window' => ['15:00', false],
            'midnight' => ['00:00', false],
            '23:59' => ['23:59', false],
        ];
    }

    #[DataProvider('withinOneDay')]
    public function test_a_window_inside_one_day_is_quiet_from_its_start_up_to_but_not_including_its_end(string $time, bool $quiet): void
    {
        $this->assertSame($quiet, OutreachLimits::inQuiet($time, '13:00', '15:00'));
    }

    public function test_a_window_that_starts_at_midnight_and_one_that_ends_at_midnight(): void
    {
        $this->assertTrue(OutreachLimits::inQuiet('00:00', '00:00', '06:00'));
        $this->assertTrue(OutreachLimits::inQuiet('05:59', '00:00', '06:00'));
        $this->assertFalse(OutreachLimits::inQuiet('06:00', '00:00', '06:00'));
        $this->assertTrue(OutreachLimits::inQuiet('23:59', '22:00', '00:00'));
        $this->assertTrue(OutreachLimits::inQuiet('22:00', '22:00', '00:00'));
        $this->assertFalse(OutreachLimits::inQuiet('00:00', '22:00', '00:00'), 'the end is not quiet, and midnight is where it ends');
        $this->assertFalse(OutreachLimits::inQuiet('21:59', '22:00', '00:00'));
    }

    public function test_no_window_is_never_quiet(): void
    {
        $this->assertFalse(OutreachLimits::inQuiet('23:00', null, null));
        $this->assertFalse(OutreachLimits::inQuiet('23:00', '21:00', null), 'a start with no end is not a window');
        $this->assertFalse(OutreachLimits::inQuiet('23:00', null, '08:00'));
        $this->assertFalse(OutreachLimits::inQuiet('21:00', '21:00', '21:00'), 'a window of no length holds nothing');
        $this->assertFalse(OutreachLimits::inQuiet('23:00', 'late', 'early'), 'text that is not a time is not a window');
        $this->assertFalse(OutreachLimits::inQuiet('noon', '21:00', '08:00'), 'a time that is not a time is not quiet');
    }

    public function test_times_are_read_as_a_person_types_them(): void
    {
        $this->assertTrue(OutreachLimits::inQuiet('21:00:00', '21:00:00', '08:00:00'), 'seconds of zero are read');
        $this->assertTrue(OutreachLimits::inQuiet('22:00', '9:00', '23:00'), 'a window from 9:00 to 23:00 holds 22:00');
        $this->assertTrue(OutreachLimits::inQuiet('09:30', '9:00', '10:00'), '"9:00" is 09:00');
        $this->assertFalse(OutreachLimits::inQuiet('08:59', ' 9:00 ', '10:00'), 'spaces are read');
        $this->assertTrue(OutreachLimits::inQuiet('09:00', ' 9:00 ', '10:00'));
    }

    // ── the checkers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: mixed, 1: ?string}> */
    public static function times(): array
    {
        return [
            'midnight' => ['00:00', '00:00'],
            'the last minute' => ['23:59', '23:59'],
            'one digit hour' => ['9:00', '09:00'],
            'spaces' => [' 21:00 ', '21:00'],
            'zero seconds' => ['21:00:00', '21:00'],
            '24:00' => ['24:00', null],
            '12:60' => ['12:60', null],
            'seconds that are not zero' => ['21:00:30', null],
            'no colon' => ['2100', null],
            'with pm' => ['9:00 pm', null],
            'a word' => ['night', null],
            'empty' => ['', null],
            'null' => [null, null],
            'a number' => [21, null],
            'true' => [true, null],
            'a list' => [['21:00'], null],
            'a one digit minute' => ['9:5', null],
        ];
    }

    #[DataProvider('times')]
    public function test_a_time_is_hours_and_minutes_on_the_24_hour_clock(mixed $given, ?string $expected): void
    {
        $this->assertSame($expected, OutreachLimits::time($given));
    }

    /** @return array<string, array{0: mixed, 1: ?int}> */
    public static function dailyNumbers(): array
    {
        return [
            '1 is the lowest' => [1, 1],
            '10000 is the highest' => [10000, 10000],
            'typed text' => [' 50 ', 50],
            'a whole float' => [50.0, 50],
            'zero' => [0, null],
            '10001' => [10001, null],
            'negative' => [-5, null],
            'a fraction' => [50.5, null],
            'text' => ['many', null],
            'true' => [true, null],
            'empty' => ['', null],
            'null' => [null, null],
            'a list' => [[50], null],
        ];
    }

    #[DataProvider('dailyNumbers')]
    public function test_the_most_messages_a_day_is_a_whole_number_from_1_to_10000(mixed $given, ?int $expected): void
    {
        $this->assertSame($expected, OutreachLimits::cap($given));
    }

    /** @return array<string, array{0: mixed, 1: ?int}> */
    public static function contactNumbers(): array
    {
        return [
            '1 is the lowest' => [1, 1],
            '2 is the owner\'s number' => [2, 2],
            '50 is the highest' => [50, 50],
            'typed text' => ['3', 3],
            'zero' => [0, null],
            '51' => [51, null],
            'a fraction' => [2.5, null],
            'text' => ['two', null],
            'empty' => ['', null],
            'null' => [null, null],
        ];
    }

    #[DataProvider('contactNumbers')]
    public function test_the_most_messages_per_contact_is_a_whole_number_from_1_to_50(mixed $given, ?int $expected): void
    {
        $this->assertSame($expected, OutreachLimits::perContact($given));
    }

    public function test_an_empty_box_is_nothing_typed_or_only_spaces(): void
    {
        foreach ([null, '', '   ', "\t"] as $empty) {
            $this->assertTrue(OutreachLimits::blank($empty));
        }
        foreach ([0, '0', 'x', false, [], 2] as $filled) {
            $this->assertFalse(OutreachLimits::blank($filled), 'a zero or a wrong value is not an empty box');
        }
    }

    public function test_times_are_said_as_a_person_says_them(): void
    {
        $this->assertSame('9:00 PM', OutreachLimits::say('21:00'));
        $this->assertSame('8:00 AM', OutreachLimits::say('08:00'));
        $this->assertSame('12:00 AM', OutreachLimits::say('00:00'));
        $this->assertSame('12:05 AM', OutreachLimits::say('00:05'));
        $this->assertSame('12:00 PM', OutreachLimits::say('12:00'));
        $this->assertSame('12:30 PM', OutreachLimits::say('12:30'));
        $this->assertSame('1:15 PM', OutreachLimits::say('13:15'));
        $this->assertSame('11:59 PM', OutreachLimits::say('23:59'));
        $this->assertSame('between 9:00 PM and 8:00 AM', OutreachLimits::window('21:00', '08:00'));
    }

    // ── the defaults ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_defaults_are_nothing_set_which_is_exactly_what_the_code_did_before(): void
    {
        $this->assertSame(['daily_cap' => null, 'weekly_per_contact' => null, 'quiet_from' => null, 'quiet_to' => null, 'source' => 'default'], OutreachLimits::defaults());
    }

    public function test_the_systems_daily_number_is_the_larger_of_the_two_installation_numbers(): void
    {
        config(['gtm.outreach.daily_cap' => 50, 'crm.email_daily_cap' => 50]);
        $this->assertSame(50, OutreachLimits::systemDailyCap());

        config(['gtm.outreach.daily_cap' => 30, 'crm.email_daily_cap' => 80]);
        $this->assertSame(80, OutreachLimits::systemDailyCap(), '"at most N a day" is never untrue');
    }

    // ── the lookup ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_host_without_the_policy_table_has_nothing_set_and_every_question_is_answered(): void
    {
        $this->assertFalse(Schema::hasTable(PolicyStore::TABLE));

        $this->assertSame(OutreachLimits::defaults(), $this->limits->for(self::T));
        $this->assertSame(50, $this->limits->dailyCap(self::T, 50));
        $this->assertNull($this->limits->quiet(self::T, CarbonImmutable::parse('2026-12-23 16:30:00', 'UTC')));
        $this->assertNull($this->limits->refusal(self::T, 'someone@example.test', CarbonImmutable::parse('2026-12-23 16:30:00', 'UTC')), 'nothing is refused because Master Setup is not there');
    }

    public function test_nothing_saved_is_the_defaults_and_the_installations_own_daily_number(): void
    {
        $this->table();

        $this->assertSame(OutreachLimits::defaults(), $this->limits->for(self::T));
        $this->assertSame(50, $this->limits->dailyCap(self::T, 50));
        $this->assertSame(0, $this->limits->dailyCap(self::T, 0), 'the installation\'s number is passed through as it is, even a zero');
        $this->assertNull($this->limits->refusal(self::T, 'someone@example.test', CarbonImmutable::parse('2026-12-23 16:30:00', 'UTC')), 'late in the evening and still no quiet hours');
    }

    public function test_a_saved_version_is_the_organisations_own_and_another_organisation_is_not_touched(): void
    {
        $this->table();
        $this->save($this->own(['daily_cap' => 80, 'weekly_per_contact' => 2, 'quiet_from' => '21:00', 'quiet_to' => '08:00']));

        $this->assertSame(
            ['daily_cap' => 80, 'weekly_per_contact' => 2, 'quiet_from' => '21:00', 'quiet_to' => '08:00', 'source' => 'organisation'],
            $this->limits->for(self::T),
        );
        $this->assertSame(80, $this->limits->dailyCap(self::T, 50));
        $this->assertSame(OutreachLimits::defaults(), $this->limits->for(self::T2), 'another organisation has nothing saved');
        $this->assertSame(50, $this->limits->dailyCap(self::T2, 50));
    }

    public function test_a_version_saved_with_nothing_set_is_the_organisations_own_and_changes_nothing(): void
    {
        $this->table();
        $this->save($this->own());

        $this->assertSame('organisation', $this->limits->for(self::T)['source']);
        $this->assertSame(50, $this->limits->dailyCap(self::T, 50));
        $this->assertNull($this->limits->refusal(self::T, 'someone@example.test', CarbonImmutable::parse('2026-12-23 16:30:00', 'UTC')));
    }

    public function test_a_version_that_starts_on_a_day_applies_from_that_day(): void
    {
        $this->table();
        $this->save($this->own(['weekly_per_contact' => 3]), '2027-06-01');

        $this->assertSame(OutreachLimits::defaults(), $this->limits->for(self::T, '2027-05-31'), 'the day before: nothing yet');
        $this->assertSame(3, $this->limits->for(self::T, '2027-06-01')['weekly_per_contact'], 'from the day it starts');
        $this->assertSame(3, $this->limits->for(self::T, '2027-09-01')['weekly_per_contact']);
    }

    public function test_the_newest_version_in_force_wins(): void
    {
        $this->table();
        $this->save($this->own(['daily_cap' => 10]));
        $this->save($this->own(['daily_cap' => 20]));

        $this->assertSame(20, $this->limits->for(self::T)['daily_cap']);
    }

    /** @return array<string, array{0: array<string, mixed>}> a stored row nobody could have saved through the area */
    public static function impossibleRows(): array
    {
        return [
            'a daily number of zero' => [['daily_cap' => 0, 'weekly_per_contact' => 2, 'quiet_from' => '21:00', 'quiet_to' => '08:00']],
            'a daily number of 99999' => [['daily_cap' => 99999]],
            'a daily number that is text' => [['daily_cap' => 'lots']],
            'a contact number of 51' => [['weekly_per_contact' => 51]],
            'a start with no end' => [['quiet_from' => '21:00', 'quiet_to' => null]],
            'an end with no start' => [['quiet_from' => null, 'quiet_to' => '08:00']],
            'equal times' => [['quiet_from' => '08:00', 'quiet_to' => '08:00']],
            'a time that is not a time' => [['quiet_from' => '25:00', 'quiet_to' => '08:00']],
        ];
    }

    /** @param array<string, mixed> $row */
    #[DataProvider('impossibleRows')]
    public function test_a_hand_edited_row_that_is_impossible_is_not_a_policy_so_nothing_is_set_at_all(array $row): void
    {
        $this->table();
        $this->save($this->own($row + ['daily_cap' => 5]));

        $this->assertSame(OutreachLimits::defaults(), $this->limits->for(self::T), 'all four fall back together, they are one policy');
        $this->assertNull($this->limits->refusal(self::T, 'someone@example.test', CarbonImmutable::parse('2026-12-23 16:30:00', 'UTC')), 'a bad row refuses nothing');
    }

    public function test_a_date_that_is_not_a_day_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->limits->for(self::T, '23/12/2026');
    }

    public function test_an_organisation_that_does_not_exist_has_nothing_set(): void
    {
        $this->assertSame(OutreachLimits::defaults(), $this->limits->for(0));
        $this->assertSame(OutreachLimits::defaults(), $this->limits->for(-3));
    }

    public function test_one_lookup_per_organisation_and_day_until_it_is_forgotten(): void
    {
        $this->table();
        $this->save($this->own(['daily_cap' => 10]));

        $this->assertSame(10, $this->limits->for(self::T)['daily_cap']);

        // saved behind the reader's back: it still has its answer, until it is told to forget it
        $this->store->append(self::T, OutreachLimits::AREA, Scope::ORGANISATION, '', Version::SET, $this->own(['daily_cap' => 99]), self::LONG_AGO, self::LONG_AGO, null, 1);
        $this->assertSame(10, $this->limits->for(self::T)['daily_cap']);

        $this->limits->forget();
        $this->assertSame(99, $this->limits->for(self::T)['daily_cap']);
    }

    // ── the organisation's own clock ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_quiet_is_asked_on_the_organisations_clock_not_the_servers(): void
    {
        $this->table();
        $this->save($this->own(['quiet_from' => '21:00', 'quiet_to' => '08:00']));

        // the organisation's clock is India's (UTC+05:30) unless it says otherwise: 20:59 there is 15:29 UTC
        $this->assertNull($this->limits->quiet(self::T, CarbonImmutable::parse('2026-12-23 15:29:00', 'UTC')), '20:59 in India');
        $this->assertSame(['from' => '21:00', 'to' => '08:00'], $this->limits->quiet(self::T, CarbonImmutable::parse('2026-12-23 15:30:00', 'UTC')), '21:00 in India');
        $this->assertSame(['from' => '21:00', 'to' => '08:00'], $this->limits->quiet(self::T, CarbonImmutable::parse('2026-12-24 02:29:00', 'UTC')), '07:59 in India');
        $this->assertNull($this->limits->quiet(self::T, CarbonImmutable::parse('2026-12-24 02:30:00', 'UTC')), '08:00 in India');

        // an instant given in another zone is the same instant
        $this->assertSame(['from' => '21:00', 'to' => '08:00'], $this->limits->quiet(self::T, CarbonImmutable::parse('2026-12-23 22:00:00', 'Asia/Kolkata')));
        $this->assertNull($this->limits->quiet(self::T, CarbonImmutable::parse('2026-12-23 20:59:00', 'Asia/Kolkata')));
    }

    public function test_an_organisation_in_another_zone_has_its_own_hours(): void
    {
        $this->table();
        Schema::create('tenant_setting', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key', 96);
            $t->text('setting_value')->nullable();
            $t->timestamps();
        });
        DB::table('tenant_setting')->insert(['sub_institute_id' => self::T2, 'setting_key' => 'org.timezone', 'setting_value' => 'America/New_York']);
        $this->save($this->own(['quiet_from' => '21:00', 'quiet_to' => '08:00']), self::LONG_AGO, self::T);
        $this->save($this->own(['quiet_from' => '21:00', 'quiet_to' => '08:00']), self::LONG_AGO, self::T2);

        // 15:30 UTC is 21:00 in India and 10:30 in New York (UTC-05:00 in December)
        $now = CarbonImmutable::parse('2026-12-23 15:30:00', 'UTC');
        $this->assertNotNull($this->limits->quiet(self::T, $now), 'India: quiet');
        $this->assertNull($this->limits->quiet(self::T2, $now), 'New York: the same instant is morning');

        // 02:00 UTC is 07:30 in India (quiet) and 21:00 the evening before in New York (quiet too, by its own clock)
        $late = CarbonImmutable::parse('2026-12-24 02:00:00', 'UTC');
        $this->assertNotNull($this->limits->quiet(self::T, $late));
        $this->assertNotNull($this->limits->quiet(self::T2, $late));

        // 13:00 UTC is 18:30 in India and 08:00 in New York: the end of the quiet hours there
        $noon = CarbonImmutable::parse('2026-12-23 13:00:00', 'UTC');
        $this->assertNull($this->limits->quiet(self::T, $noon));
        $this->assertNull($this->limits->quiet(self::T2, $noon), '08:00 is the first minute after the window');
        $this->assertNotNull($this->limits->quiet(self::T2, CarbonImmutable::parse('2026-12-23 12:59:00', 'UTC')), '07:59 in New York');
    }

    // ── refusal, where it needs no message ───────────────────────────────────────────────────────────────────────────────────────

    public function test_quiet_hours_refuse_with_the_code_the_status_and_the_words(): void
    {
        $this->table();
        $this->save($this->own(['weekly_per_contact' => 1, 'quiet_from' => '21:00', 'quiet_to' => '08:00']));

        $refused = $this->limits->refusal(self::T, 'someone@example.test', CarbonImmutable::parse('2026-12-23 16:30:00', 'UTC'));

        $this->assertSame(['code' => 'quiet_hours', 'http' => 429, 'message' => 'Messages are not sent between 9:00 PM and 8:00 AM.'], $refused);
    }

    public function test_the_words_follow_the_organisations_own_times(): void
    {
        $this->table();
        $this->save($this->own(['quiet_from' => '12:30', 'quiet_to' => '00:00']));

        $refused = $this->limits->refusal(self::T, 'someone@example.test', CarbonImmutable::parse('2026-12-23 09:00:00', 'UTC'));   // 14:30 in India

        $this->assertSame('Messages are not sent between 12:30 PM and 12:00 AM.', $refused['message']);
    }

    public function test_outside_the_quiet_hours_with_no_contact_limit_nothing_is_refused_and_nothing_is_counted(): void
    {
        $this->table();
        $this->save($this->own(['quiet_from' => '21:00', 'quiet_to' => '08:00']));

        $this->assertFalse(Schema::hasTable('gtm_outreach_messages'));
        $this->assertNull($this->limits->refusal(self::T, 'someone@example.test', CarbonImmutable::parse('2026-12-23 04:30:00', 'UTC')), '10:00 in India');
    }

    public function test_a_host_without_either_outreach_table_counts_none_and_refuses_nothing(): void
    {
        $this->table();
        $this->save($this->own(['weekly_per_contact' => 1]));

        $now = CarbonImmutable::parse('2026-12-23 04:30:00', 'UTC');
        $this->assertSame(0, $this->limits->sentInLastWeek(self::T, 'someone@example.test', $now));
        $this->assertNull($this->limits->refusal(self::T, 'someone@example.test', $now));
    }

    public function test_an_empty_address_is_never_counted(): void
    {
        $this->table();
        $this->save($this->own(['weekly_per_contact' => 1]));

        $now = CarbonImmutable::parse('2026-12-23 04:30:00', 'UTC');
        $this->assertNull($this->limits->refusal(self::T, '', $now));
        $this->assertNull($this->limits->refusal(self::T, '   ', $now));
        $this->assertSame(0, $this->limits->sentInLastWeek(self::T, '', $now));
        $this->assertSame(0, $this->limits->sentInLastWeek(0, 'someone@example.test', $now));
    }
}
