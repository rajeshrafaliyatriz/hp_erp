<?php

namespace Tests\Unit\Attendance;

use App\Services\Attendance\ShiftWeek;
use App\Services\Attendance\WorkingCalendar;
use App\Services\Attendance\WorkingDays;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * WorkingDays::classify and WorkingCalendar (S2, 30 Dec 2026): the pure half of the one working-days service. No database, no clock.
 *
 * Calendar facts used below (checked against Python's calendar): December 2026 starts on a Tuesday, so its Saturdays are 5, 12, 19, 26 and its Sundays 6, 13, 20, 27.
 * A seeded random sweep of the same rules, against an independent oracle written in Python, is WorkingDaysOracleTest.
 */
final class WorkingDaysTest extends TestCase
{
    use WeekFixtures;

    private const FROM = '2026-12-01';

    private const TO = '2026-12-31';

    /** The week for every date. */
    private static function always(array $week, bool $recorded = false, string $source = WorkingDays::SOURCE_LIVE_COLUMNS): \Closure
    {
        return static fn (string $date): array => ['week' => $week, 'source' => $source, 'recorded' => $recorded];
    }

    /**
     * @param  list<array{from:?string,week:array,source?:string,recorded?:bool}>  $segments  sorted by `from`, the first has from null
     */
    private static function segments(array $segments): \Closure
    {
        return static function (string $date) use ($segments): array {
            $chosen = $segments[0];
            foreach ($segments as $segment) {
                if ($segment['from'] === null || $segment['from'] <= $date) {
                    $chosen = $segment;
                }
            }

            return ['week' => $chosen['week'], 'source' => $chosen['source'] ?? WorkingDays::SOURCE_LIVE_COLUMNS, 'recorded' => $chosen['recorded'] ?? false];
        };
    }

    private static function holiday(string $from, ?string $to = null, ?array $departments = null, string $dayType = 'full', ?string $name = 'Holiday'): array
    {
        return ['from' => $from, 'to' => $to ?? $from, 'departments' => $departments, 'name' => $name, 'day_type' => $dayType];
    }

    private static function december(callable $weekOn, array $holidays = [], ?int $department = null, array $options = []): WorkingCalendar
    {
        return WorkingDays::classify($weekOn, $holidays, $department, self::FROM, self::TO, $options);
    }

    // ── the weekly off comes from the person's own week ─────────────────────────────────────────────

    public function test_a_five_day_person_has_saturday_and_sunday_off(): void
    {
        $calendar = self::december(self::always(self::monFri()));

        $this->assertSame(
            ['2026-12-05', '2026-12-06', '2026-12-12', '2026-12-13', '2026-12-19', '2026-12-20', '2026-12-26', '2026-12-27'],
            $calendar->weeklyOffDates(),
            'December 2026 has four Saturdays and four Sundays'
        );
        $this->assertSame(23, $calendar->count(WorkingDays::WORKING));
        $this->assertSame(31, $calendar->summary()['days']);
    }

    public function test_a_six_day_person_has_only_sunday_off_which_is_what_payroll_always_counted(): void
    {
        $calendar = self::december(self::always(self::monSat()));

        $this->assertSame(['2026-12-06', '2026-12-13', '2026-12-20', '2026-12-27'], $calendar->weeklyOffDates());
        $this->assertSame(27, $calendar->count(WorkingDays::WORKING));
        $this->assertSame(['live_columns' => 31], $calendar->sources());
    }

    public function test_a_shift_change_in_the_middle_of_the_month_splits_exactly_at_the_boundary(): void
    {
        $calendar = self::december(self::segments([
            ['from' => null, 'week' => self::monSat(), 'source' => WorkingDays::SOURCE_ASSIGNMENT],
            ['from' => '2026-12-15', 'week' => self::monFri(), 'source' => WorkingDays::SOURCE_LIVE_COLUMNS],
        ]));

        $this->assertSame(
            ['2026-12-06', '2026-12-13', '2026-12-19', '2026-12-20', '2026-12-26', '2026-12-27'],
            $calendar->weeklyOffDates(),
            'Saturday 12 was still a working day; Saturday 19 is the first Saturday off'
        );
        $this->assertSame(WorkingDays::SOURCE_ASSIGNMENT, $calendar->on('2026-12-14')['source']);
        $this->assertSame(WorkingDays::SOURCE_LIVE_COLUMNS, $calendar->on('2026-12-15')['source']);
    }

    // ── holidays ────────────────────────────────────────────────────────────────────────────────────

    public function test_a_holiday_on_a_weekly_off_is_one_holiday_and_not_also_a_weekly_off(): void
    {
        $calendar = self::december(self::always(self::monSat()), [self::holiday('2026-12-13', null, null, 'full', 'Sunday holiday')]);

        $this->assertSame(WorkingDays::HOLIDAY, $calendar->kindOn('2026-12-13'));
        $this->assertTrue($calendar->on('2026-12-13')['weekly_off'], 'the person\'s week still says Sunday is off');
        $this->assertSame(['2026-12-06', '2026-12-20', '2026-12-27'], $calendar->weeklyOffDates(), 'payroll has always removed a holiday Sunday from the weekly offs');
        $this->assertSame(['2026-12-13'], $calendar->holidayDates());
    }

    public function test_a_holiday_that_starts_before_the_range_counts_only_its_days_inside_the_range(): void
    {
        $calendar = self::december(self::always(self::monSat()), [self::holiday('2026-11-29', '2026-12-02')]);

        $this->assertSame(['2026-12-01', '2026-12-02'], $calendar->holidayDates());
    }

    public function test_a_department_holiday_applies_only_to_that_department_and_an_empty_list_applies_to_everybody(): void
    {
        $holidays = [
            self::holiday('2026-12-07', null, [7], 'full', 'Department 7 day'),
            self::holiday('2026-12-08', null, null, 'full', 'Everybody'),
        ];

        $seven = self::december(self::always(self::monSat()), $holidays, 7);
        $eight = self::december(self::always(self::monSat()), $holidays, 8);
        $none  = self::december(self::always(self::monSat()), $holidays, null);

        $this->assertSame(['2026-12-07', '2026-12-08'], $seven->holidayDates());
        $this->assertSame(['2026-12-08'], $eight->holidayDates());
        $this->assertSame(['2026-12-08'], $none->holidayDates(), 'a person with no department only gets the whole-organisation holidays');
    }

    public function test_a_full_day_holiday_beats_a_half_day_one_on_the_same_date(): void
    {
        $calendar = self::december(self::always(self::monSat()), [
            self::holiday('2026-12-10', null, null, 'half', 'Half'),
            self::holiday('2026-12-10', null, null, 'full', 'Full'),
            self::holiday('2026-12-11', null, null, 'half', 'Only half'),
        ]);

        $this->assertSame(['name' => 'Full', 'day_type' => 'full'], $calendar->on('2026-12-10')['holiday']);
        $this->assertSame(['name' => 'Only half', 'day_type' => 'half'], $calendar->on('2026-12-11')['holiday']);
    }

    public function test_holiday_rows_are_read_the_way_attendance_and_leave_read_them(): void
    {
        $whole = WorkingDays::holidayFromRow(['from_date' => '2026-12-25', 'to_date' => null, 'department' => '', 'holiday_name' => 'Christmas', 'day_type' => 'full']);
        $this->assertSame(['from' => '2026-12-25', 'to' => '2026-12-25', 'departments' => null, 'name' => 'Christmas', 'day_type' => 'full'], $whole, 'no to_date is a one-day holiday; empty department is the whole organisation');

        $zeroDepartment = WorkingDays::holidayFromRow((object) ['from_date' => '2026-12-25 00:00:00', 'to_date' => '2026-12-26', 'department' => '0']);
        $this->assertNull($zeroDepartment['departments'], '"0" is also the whole organisation');
        $this->assertSame('2026-12-26', $zeroDepartment['to']);

        $listed = WorkingDays::holidayFromRow(['from_date' => '2026-12-25', 'to_date' => '2026-12-25', 'department' => '3, 5,x', 'day_type' => 'HALF']);
        $this->assertSame([3, 5], $listed['departments']);
        $this->assertSame('half', $listed['day_type']);

        $nobody = WorkingDays::holidayFromRow(['from_date' => '2026-12-25', 'department' => 'x']);
        $this->assertSame([], $nobody['departments'], 'a list with no usable id applies to nobody, as FIND_IN_SET would');

        $this->assertNull(WorkingDays::holidayFromRow(['from_date' => '0000-00-00']), 'a zero date names no day');
        $this->assertNull(WorkingDays::holidayFromRow(['from_date' => null]));
        $this->assertSame('2026-12-25', WorkingDays::holidayFromRow(['from_date' => '2026-12-25', 'to_date' => '2026-12-01'])['to'], 'an end before the start is a one-day holiday');
    }

    // ── a person with no roster ─────────────────────────────────────────────────────────────────────

    public function test_with_the_sunday_fallback_a_person_with_no_roster_keeps_payrolls_rule(): void
    {
        $calendar = self::december(self::always(self::allOff()), [], null, ['fallback_week' => WorkingDays::sundayOffWeek()]);

        $this->assertSame(['2026-12-06', '2026-12-13', '2026-12-20', '2026-12-27'], $calendar->weeklyOffDates());
        $this->assertSame(['org_default' => 31], $calendar->sources());
        $this->assertFalse($calendar->hasNotSet());
    }

    public function test_without_a_fallback_a_person_with_no_roster_is_not_set_never_every_day_off(): void
    {
        $calendar = self::december(self::always(self::allOff()), [self::holiday('2026-12-25')]);

        $this->assertSame(30, $calendar->count(WorkingDays::NOT_SET));
        $this->assertSame(0, $calendar->count(WorkingDays::WEEKLY_OFF));
        $this->assertSame(WorkingDays::HOLIDAY, $calendar->kindOn('2026-12-25'), 'a company holiday is a holiday whether or not a roster exists');
        $this->assertSame(['none' => 31], $calendar->sources());
        $this->assertTrue($calendar->hasNotSet());
    }

    public function test_a_recorded_week_with_no_working_day_is_a_decision_so_every_date_is_a_weekly_off(): void
    {
        $calendar = self::december(self::always(self::allOff(), true), [], 7, [
            'department_week' => self::monFri(),
            'fallback_week'   => WorkingDays::sundayOffWeek(),
        ]);

        $this->assertSame(31, $calendar->count(WorkingDays::WEEKLY_OFF), 'neither the department default nor the fallback overrides a recorded schedule');
    }

    public function test_the_department_default_fills_a_gap_but_never_overrides_a_persons_own_week(): void
    {
        $options = ['department_week' => self::week(self::on(['monday', 'tuesday', 'wednesday', 'thursday'], '09:00', '18:00')), 'fallback_week' => WorkingDays::sundayOffWeek()];

        $gap = self::december(self::always(self::allOff()), [], 7, $options);
        $own = self::december(self::always(self::monFri()), [], 7, $options);

        $this->assertSame(['department_default' => 31], $gap->sources());
        $this->assertSame(['2026-12-04', '2026-12-05', '2026-12-06'], array_slice($gap->weeklyOffDates(), 0, 3), 'Friday, Saturday and Sunday are off on a Monday to Thursday default');
        $this->assertSame(['live_columns' => 31], $own->sources());
        $this->assertSame(23, $own->count(WorkingDays::WORKING));
    }

    public function test_a_department_default_with_no_working_day_is_ignored(): void
    {
        $calendar = self::december(self::always(self::allOff()), [], 7, ['department_week' => self::allOff(), 'fallback_week' => WorkingDays::sundayOffWeek()]);

        $this->assertSame(['org_default' => 31], $calendar->sources());
    }

    // ── employment window ───────────────────────────────────────────────────────────────────────────

    public function test_dates_outside_the_employment_window_are_not_employed(): void
    {
        $calendar = self::december(self::always(self::monSat()), [self::holiday('2026-12-05')], null, ['employed' => ['from' => '2026-12-10', 'to' => '2026-12-20']]);

        $this->assertSame(9 + 11, $calendar->count(WorkingDays::NOT_EMPLOYED), '1-9 December and 21-31 December');
        $this->assertSame(WorkingDays::NOT_EMPLOYED, $calendar->kindOn('2026-12-05'), 'a holiday before joining is not a holiday of this person');
        $this->assertSame(WorkingDays::WORKING, $calendar->kindOn('2026-12-10'), 'the first day of the window is a day of employment');
        $this->assertSame(WorkingDays::WEEKLY_OFF, $calendar->kindOn('2026-12-20'), 'the last day of the window is a day of employment (a Sunday here)');
        $this->assertSame(WorkingDays::NOT_EMPLOYED, $calendar->kindOn('2026-12-21'));
    }

    public function test_an_open_side_of_the_window_and_a_zero_date_mean_no_limit(): void
    {
        $calendar = self::december(self::always(self::monSat()), [], null, ['employed' => ['from' => '0000-00-00', 'to' => '2026-12-05']]);

        $this->assertSame(26, $calendar->count(WorkingDays::NOT_EMPLOYED));
        $this->assertSame(WorkingDays::WORKING, $calendar->kindOn('2026-12-01'));
    }

    // ── what always holds ───────────────────────────────────────────────────────────────────────────

    public function test_the_kinds_partition_the_range_and_adjacent_ranges_add_up(): void
    {
        mt_srand(30122026);

        for ($i = 0; $i < 150; $i++) {
            $days = [];
            foreach (self::$weekdays as $weekday) {
                if (mt_rand(0, 99) < 55) {
                    $days[$weekday] = ['09:00', '18:00'];
                }
            }
            $week     = $days === [] ? self::monFri() : self::week($days);
            $holidays = [self::holiday(date('Y-m-d', strtotime('2026-12-01 +' . mt_rand(0, 40) . ' days')), null, null, mt_rand(0, 1) ? 'full' : 'half')];

            $start = date('Y-m-d', strtotime('2026-11-20 +' . mt_rand(0, 30) . ' days'));
            $mid   = date('Y-m-d', strtotime($start . ' +' . mt_rand(1, 20) . ' days'));
            $end   = date('Y-m-d', strtotime($mid . ' +' . mt_rand(1, 20) . ' days'));
            $after = date('Y-m-d', strtotime($mid . ' +1 day'));

            $weekOn = self::always($week);
            $whole  = WorkingDays::classify($weekOn, $holidays, null, $start, $end);
            $first  = WorkingDays::classify($weekOn, $holidays, null, $start, $mid);
            $second = WorkingDays::classify($weekOn, $holidays, null, $after, $end);

            $summary = $whole->summary();
            $this->assertSame($summary['days'], $summary['working'] + $summary['weekly_off'] + $summary['holiday'] + $summary['not_set'] + $summary['not_employed'], "partition, case $i");
            $this->assertSame($whole->days(), $first->days() + $second->days(), "adjacent ranges add up, case $i ($start $mid $end)");
        }
    }

    public function test_the_same_inputs_always_give_the_same_answer(): void
    {
        $a = self::december(self::always(self::monSatHalf()), [self::holiday('2026-12-25')]);
        $b = self::december(self::always(self::monSatHalf()), [self::holiday('2026-12-25')]);

        $this->assertSame($a->days(), $b->days());
    }

    public function test_the_leap_day_is_a_day(): void
    {
        $calendar = WorkingDays::classify(self::always(self::monFri()), [], null, '2028-02-01', '2028-02-29');

        $this->assertSame(29, $calendar->summary()['days']);
        $this->assertSame(['2028-02-05', '2028-02-06', '2028-02-12', '2028-02-13', '2028-02-19', '2028-02-20', '2028-02-26', '2028-02-27'], $calendar->weeklyOffDates());
        $this->assertSame(WorkingDays::WORKING, $calendar->kindOn('2028-02-29'), '29 February 2028 is a Tuesday');
    }

    // ── limits and refusals ─────────────────────────────────────────────────────────────────────────

    public function test_a_week_cannot_say_second_and_fourth_saturday_off_so_this_is_a_documented_limit(): void
    {
        $entry = ['weekday' => 'saturday', 'is_working' => true, 'in_time' => '09:00', 'out_time' => '14:00', 'off_weeks_of_month' => [2, 4]];

        $kept = ShiftWeek::normalise([$entry])[5];

        $this->assertSame(['weekday', 'is_working', 'in_time', 'out_time'], array_keys($kept), 'every key but these four is dropped, so no week-of-month rule can be stored');
        $this->assertTrue($kept['is_working']);
    }

    public function test_the_sunday_off_week_is_monday_to_saturday(): void
    {
        $week = WorkingDays::sundayOffWeek();

        $this->assertSame([true, true, true, true, true, true, false], array_column($week, 'is_working'));
    }

    public function test_a_range_that_ends_before_it_starts_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        WorkingDays::classify(self::always(self::monFri()), [], null, '2026-12-10', '2026-12-09');
    }

    public function test_a_date_that_is_not_a_date_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        WorkingDays::classify(self::always(self::monFri()), [], null, '2026-02-30', '2026-03-05');
    }

    public function test_a_range_longer_than_the_guard_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        WorkingDays::classify(self::always(self::monFri()), [], null, '2026-01-01', '2028-12-31');
    }
}
