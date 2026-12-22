<?php

namespace Tests\Unit\Attendance;

use App\Services\Attendance\ShiftWeek;
use PHPUnit\Framework\TestCase;

/**
 * ShiftWeek (Track A's class, contract section 2), written first against the signatures. Pure.
 *
 * The facts it must honour (all from the stage-0 evidence):
 *  - "no time" is stored two ways in tbluser: NULL and 00:00:00 (Sunday 00:00:00 for 200 people, Saturday for 52). Both mean no time, and a non-working day is written as
 *    flag 0 + NULL times, exactly like EmployeeDirectoryController::scheduleColumns.
 *  - a Saturday that is shorter than the weekdays (09:00-14:00) must be representable.
 *  - a night shift runs into the next day (out <= in).
 *
 * If the class is not on disk yet these tests are skipped with the reason "pending Track A" (a skipped test is not a passed test; the report counts them).
 */
final class ShiftWeekTest extends TestCase
{
    use WeekFixtures;

    protected function setUp(): void
    {
        if (! class_exists(ShiftWeek::class)) {
            $this->markTestSkipped('pending Track A: App\\Services\\Attendance\\ShiftWeek is not on disk yet');
        }
    }

    /** A tbluser row (array) from a plain map weekday => [in, out]; `$raw` overrides single cells verbatim. */
    private static function row(array $days, array $raw = []): array
    {
        $row = [];
        foreach (self::$weekdays as $d) {
            $t = $days[$d] ?? null;
            $row[$d] = $t ? 1 : 0;
            $row[$d.'_in_date'] = $t ? $t[0].':00' : null;
            $row[$d.'_out_date'] = $t ? $t[1].':00' : null;
        }

        return $raw + $row;
    }

    public function test_the_days_are_monday_first_and_lower_case(): void
    {
        $this->assertSame(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'], ShiftWeek::DAYS);
    }

    // ── normalise ───────────────────────────────────────────────────────────────────────────────────

    public function test_normalise_sorts_fills_missing_days_and_trims_times(): void
    {
        $messy = [
            ['weekday' => 'friday', 'is_working' => 1, 'in_time' => '09:00:00', 'out_time' => '18:00:00'],
            ['weekday' => 'monday', 'is_working' => true, 'in_time' => '09:00', 'out_time' => '18:00'],
        ];

        $week = ShiftWeek::normalise($messy);

        $this->assertCount(7, $week);
        $this->assertSame(ShiftWeek::DAYS, array_column($week, 'weekday'), 'sorted to Monday..Sunday');
        $this->assertSame(['monday' => true, 'tuesday' => false, 'wednesday' => false, 'thursday' => false, 'friday' => true, 'saturday' => false, 'sunday' => false], array_column($week, 'is_working', 'weekday'), 'a missing day is off; the flag is a bool');
        $byDay = array_column($week, null, 'weekday');
        $this->assertSame('09:00', $byDay['friday']['in_time'], 'HH:MM:SS becomes HH:MM');
        $this->assertSame('18:00', $byDay['friday']['out_time']);
        $this->assertNull($byDay['tuesday']['in_time']);
        $this->assertNull($byDay['tuesday']['out_time']);
        foreach ($week as $entry) {
            $this->assertSame(['weekday', 'is_working', 'in_time', 'out_time'], array_keys($entry));
        }
    }

    public function test_normalise_reads_empty_and_midnight_zero_as_no_time_and_clears_times_of_a_day_off(): void
    {
        $week = ShiftWeek::normalise([
            ['weekday' => 'monday', 'is_working' => true, 'in_time' => '00:00:00', 'out_time' => ''],
            ['weekday' => 'tuesday', 'is_working' => false, 'in_time' => '09:00', 'out_time' => '18:00'],
        ]);
        $byDay = array_column($week, null, 'weekday');

        $this->assertNull($byDay['monday']['in_time'], '00:00:00 is the stored form of "no time"');
        $this->assertNull($byDay['monday']['out_time'], 'an empty string is no time');
        $this->assertTrue($byDay['monday']['is_working'], 'a working day without times stays a working day (flags with no times exist: tenants 2 and 7)');
        $this->assertFalse($byDay['tuesday']['is_working']);
        $this->assertNull($byDay['tuesday']['in_time'], 'a day off carries no times');
        $this->assertNull($byDay['tuesday']['out_time']);
    }

    public function test_normalise_is_idempotent(): void
    {
        $once = ShiftWeek::normalise(self::monSatHalf());

        $this->assertSame($once, ShiftWeek::normalise($once));
        $this->assertSame($once, ShiftWeek::normalise(array_reverse($once)));
    }

    // ── fromUserRow ─────────────────────────────────────────────────────────────────────────────────

    public function test_from_user_row_reads_the_21_columns_with_a_half_day_saturday(): void
    {
        $days = $this->monToSat();
        $week = ShiftWeek::fromUserRow(self::row($days));
        $byDay = array_column($week, null, 'weekday');

        $this->assertCount(7, $week);
        $this->assertSame(ShiftWeek::DAYS, array_column($week, 'weekday'));
        $this->assertTrue($byDay['monday']['is_working']);
        $this->assertSame(['09:00', '18:00'], [$byDay['monday']['in_time'], $byDay['monday']['out_time']]);
        $this->assertSame(['09:00', '14:00'], [$byDay['saturday']['in_time'], $byDay['saturday']['out_time']], 'Saturday ends earlier than the weekdays');
        $this->assertFalse($byDay['sunday']['is_working']);
        $this->assertNull($byDay['sunday']['in_time']);
    }

    /** @return array<string,array{0:string,1:string}> */
    private function monToSat(): array
    {
        return array_fill_keys(['monday', 'tuesday', 'wednesday', 'thursday', 'friday'], ['09:00', '18:00']) + ['saturday' => ['09:00', '14:00']];
    }

    public function test_from_user_row_takes_an_object_and_an_array_alike(): void
    {
        $row = self::row($this->monToSat());

        $this->assertSame(ShiftWeek::fromUserRow($row), ShiftWeek::fromUserRow((object) $row));
    }

    public function test_from_user_row_treats_a_null_flag_as_off(): void
    {
        $row = self::row(['monday' => ['09:00', '18:00']], ['tuesday' => null, 'tuesday_in_date' => '09:00:00', 'tuesday_out_date' => '18:00:00']);
        $byDay = array_column(ShiftWeek::fromUserRow($row), null, 'weekday');

        $this->assertFalse($byDay['tuesday']['is_working'], 'flag NULL means off');
        $this->assertNull($byDay['tuesday']['in_time'], 'and an off day carries no times even if the columns still hold some');
        $this->assertFalse($byDay['wednesday']['is_working']);
    }

    public function test_null_and_zero_zero_zero_are_the_same_thing_in_a_row(): void
    {
        $a = ShiftWeek::fromUserRow(self::row(['monday' => ['09:00', '18:00']], ['sunday_in_date' => null, 'sunday_out_date' => null]));
        $b = ShiftWeek::fromUserRow(self::row(['monday' => ['09:00', '18:00']], ['sunday_in_date' => '00:00:00', 'sunday_out_date' => '00:00:00', 'saturday_in_date' => '00:00:00', 'saturday_out_date' => '00:00:00']));

        $this->assertSame($a, $b);
        $this->assertTrue(ShiftWeek::equals($a, $b));
    }

    public function test_a_working_flag_with_no_times_is_kept_as_working_without_times(): void
    {
        // Tenant 7: 93 people with Mon-Sat flags and every time NULL.
        $row = self::row([], ['monday' => 1, 'tuesday' => 1]);
        $byDay = array_column(ShiftWeek::fromUserRow($row), null, 'weekday');

        $this->assertTrue($byDay['monday']['is_working']);
        $this->assertNull($byDay['monday']['in_time']);
        $this->assertNull($byDay['monday']['out_time']);
    }

    // ── toUserColumns ───────────────────────────────────────────────────────────────────────────────

    public function test_to_user_columns_writes_all_21_columns_and_an_off_day_is_flag_zero_and_null_times(): void
    {
        $week = ShiftWeek::fromUserRow(self::row($this->monToSat()));

        $cols = ShiftWeek::toUserColumns($week);

        $this->assertCount(21, $cols);
        $this->assertSame(1, $cols['monday']);
        $this->assertSame('09:00:00', $cols['monday_in_date']);
        $this->assertSame('18:00:00', $cols['monday_out_date']);
        $this->assertSame('14:00:00', $cols['saturday_out_date']);
        $this->assertSame(0, $cols['sunday']);
        $this->assertNull($cols['sunday_in_date'], 'off is NULL, never 00:00:00');
        $this->assertNull($cols['sunday_out_date']);
        foreach (ShiftWeek::DAYS as $d) {
            $this->assertArrayHasKey($d, $cols);
            $this->assertArrayHasKey($d.'_in_date', $cols);
            $this->assertArrayHasKey($d.'_out_date', $cols);
        }
    }

    public function test_to_user_columns_can_be_limited_to_some_weekdays(): void
    {
        $week = ShiftWeek::fromUserRow(self::row($this->monToSat()));

        $cols = ShiftWeek::toUserColumns($week, ['saturday', 'sunday']);

        $this->assertSame(['saturday', 'saturday_in_date', 'saturday_out_date', 'sunday', 'sunday_in_date', 'sunday_out_date'], array_keys($cols));
        $this->assertSame('14:00:00', $cols['saturday_out_date']);
    }

    public function test_a_week_survives_the_round_trip_through_the_columns(): void
    {
        $week = ShiftWeek::fromUserRow(self::row($this->monToSat()));

        $this->assertTrue(ShiftWeek::equals($week, ShiftWeek::fromUserRow(ShiftWeek::toUserColumns($week))));
        $this->assertSame($week, ShiftWeek::fromUserRow(ShiftWeek::toUserColumns($week)));
    }

    public function test_a_shift_starting_at_midnight_survives_a_trip_through_the_columns(): void
    {
        // CONTRACT QUESTION, found by Track C and reported to the lead (not asserted as right or wrong here): D2(c)/D4 say NULL and 00:00:00 both mean "no time", and the columns
        // are `time`, so a day that really starts at 00:00 (a 00:00-08:00 night shift) is stored as '00:00:00' and read back as "no time": it would never be late and would show
        // as drifting from its shift. normalise('00:00') keeps midnight but normalise('00:00:00') drops it, so the answer depends on which form arrives. The stage-0 data has no
        // such person (no time between 00:00:01 and 03:59:59 exists, and 00:00:00 is only ever a Saturday/Sunday placeholder), so nothing is wrong today.
        $week = ShiftWeek::normalise([['weekday' => 'monday', 'is_working' => true, 'in_time' => '00:00', 'out_time' => '08:00']]);
        $back = array_column(ShiftWeek::fromUserRow(ShiftWeek::toUserColumns($week)), null, 'weekday')['monday'];

        if ($back['in_time'] !== '00:00') {
            $this->markTestIncomplete('contract question: a 00:00 start reads back as '.var_export($back['in_time'], true).' because 00:00:00 means "no time" (see the comment above)');
        }
        $this->assertSame('00:00', $back['in_time']);
    }

    // ── equals ──────────────────────────────────────────────────────────────────────────────────────

    public function test_equals_compares_after_normalising(): void
    {
        $a = ShiftWeek::normalise(self::monFri('09:00', '18:00'));
        $b = array_reverse(self::monFri('09:00:00', '18:00:00'));

        $this->assertTrue(ShiftWeek::equals($a, $b), 'order and HH:MM:SS do not matter');
        $this->assertFalse(ShiftWeek::equals($a, self::monFri('09:00', '18:30')), 'one minute is a difference');
        $this->assertFalse(ShiftWeek::equals($a, self::monSat('09:00', '18:00')), 'a different working day is a difference');
    }

    // ── overnight and span ──────────────────────────────────────────────────────────────────────────

    public function test_is_overnight_is_out_not_after_in(): void
    {
        $this->assertTrue(ShiftWeek::isOvernight('22:00', '06:00'));
        $this->assertTrue(ShiftWeek::isOvernight('23:59', '07:59'));
        $this->assertFalse(ShiftWeek::isOvernight('09:00', '18:00'));
        $this->assertFalse(ShiftWeek::isOvernight('00:00', '08:00'));
        $this->assertTrue(ShiftWeek::isOvernight('09:00', '09:00'), 'out <= in includes equal: a 24 hour span');
        $this->assertFalse(ShiftWeek::isOvernight(null, '06:00'), 'both must be set');
        $this->assertFalse(ShiftWeek::isOvernight('22:00', null));
        $this->assertFalse(ShiftWeek::isOvernight(null, null));
    }

    public function test_worked_span_minutes_adds_a_day_when_the_shift_runs_past_midnight(): void
    {
        $this->assertSame(540, ShiftWeek::workedSpanMinutes('09:00', '18:00'));
        $this->assertSame(300, ShiftWeek::workedSpanMinutes('09:00', '14:00'), 'the half day Saturday');
        $this->assertSame(480, ShiftWeek::workedSpanMinutes('22:00', '06:00'));
        $this->assertSame(480, ShiftWeek::workedSpanMinutes('23:59', '07:59'));
        $this->assertSame(899, ShiftWeek::workedSpanMinutes('09:00', '23:59'));
        $this->assertSame(1440, ShiftWeek::workedSpanMinutes('09:00', '09:00'), 'equal times are a full day, by the same out <= in rule');
        $this->assertSame(0, ShiftWeek::workedSpanMinutes(null, '18:00'), 'no time, no span');
        $this->assertSame(0, ShiftWeek::workedSpanMinutes('09:00', null));
    }

    // ── headline ────────────────────────────────────────────────────────────────────────────────────

    public function test_headline_is_the_first_working_weekdays_times(): void
    {
        $this->assertSame(['start_time' => '09:00', 'end_time' => '18:00'], ShiftWeek::headline(ShiftWeek::fromUserRow(self::row($this->monToSat()))));

        // A week that starts on Wednesday: the headline is Wednesday's, not Monday's blank.
        $week = ShiftWeek::fromUserRow(self::row(['wednesday' => ['10:00', '19:00'], 'saturday' => ['09:00', '14:00']]));
        $this->assertSame(['start_time' => '10:00', 'end_time' => '19:00'], ShiftWeek::headline($week));
    }

    public function test_headline_of_a_week_with_nobody_working_is_empty(): void
    {
        $this->assertSame(['start_time' => null, 'end_time' => null], ShiftWeek::headline(ShiftWeek::fromUserRow(self::row([]))));
    }
}
