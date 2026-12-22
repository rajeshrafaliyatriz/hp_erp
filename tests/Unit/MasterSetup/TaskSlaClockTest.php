<?php

namespace Tests\Unit\MasterSetup;

use App\Services\TaskManagement\TaskSla;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use UnexpectedValueException;

/**
 * The working-hours clock of Task priorities and deadlines, with NO database: `TaskSla::addWorkingHours` walks a calendar handed to it as a function.
 *
 * THE CALENDAR THE CASES ARE WORKED ON BY HAND (every weekday below was checked with a calendar function, not guessed):
 *
 *   December 2026:  Thu 31 Dec.
 *   January 2027:   Fri 1, Mon 4, Tue 5, Wed 6, Fri 8, Sat 9, Sun 10, Mon 11, Thu 28, Fri 29, Sat 30, Sun 31.
 *   February 2027:  Mon 1, Fri 26, Sat 27, Sun 28.   March 2027: Mon 1.   April 2027: Mon 12, Wed 14.
 *   February 2028 (a leap year): Mon 28, Tue 29.
 *
 * The working week used unless a case says otherwise: Monday to Friday full days, Saturday a HALF day (it works the first half of the day), Sunday off. Working hours 09:00 to 18:00:
 * a full day is 9 hours (540 minutes) and a Saturday is 4 hours 30 minutes, 09:00 to 13:30. A task finished exactly at closing is due AT closing.
 */
class TaskSlaClockTest extends TestCase
{
    private function week(): \Closure
    {
        return static fn (string $date): float => match (CarbonImmutable::parse($date)->dayOfWeek) {
            0 => 0.0,
            6 => 0.5,
            default => 1.0,
        };
    }

    private function due(string $made, int $hours, string $start = '09:00', string $end = '18:00', ?\Closure $calendar = null): string
    {
        return TaskSla::addWorkingHours(CarbonImmutable::parse($made), $hours, $start, $end, $calendar ?? $this->week())->format('Y-m-d H:i');
    }

    // ── the weekdays the cases stand on ──────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_calendar_the_cases_are_worked_on_has_the_weekdays_the_comments_say(): void
    {
        $expected = [
            '2026-12-31' => 'Thu', '2027-01-01' => 'Fri', '2027-01-04' => 'Mon', '2027-01-05' => 'Tue', '2027-01-06' => 'Wed', '2027-01-08' => 'Fri', '2027-01-09' => 'Sat',
            '2027-01-10' => 'Sun', '2027-01-11' => 'Mon', '2027-01-28' => 'Thu', '2027-01-29' => 'Fri', '2027-01-30' => 'Sat', '2027-01-31' => 'Sun', '2027-02-01' => 'Mon',
            '2027-02-26' => 'Fri', '2027-02-27' => 'Sat', '2027-02-28' => 'Sun', '2027-03-01' => 'Mon', '2027-04-12' => 'Mon', '2027-04-14' => 'Wed',
            '2028-02-28' => 'Mon', '2028-02-29' => 'Tue',
        ];
        foreach ($expected as $date => $weekday) {
            $this->assertSame($weekday, date('D', strtotime($date)), $date . ' is a ' . $weekday);
        }
    }

    // ── inside a day ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_task_made_and_finished_inside_one_day_is_due_the_same_day(): void
    {
        $this->assertSame('2027-01-04 14:00', $this->due('2027-01-04 10:00', 4), 'Mon 10:00 + 4 hours');
    }

    public function test_a_task_that_ends_exactly_at_closing_is_due_at_closing_not_at_the_next_opening(): void
    {
        $this->assertSame('2027-01-04 18:00', $this->due('2027-01-04 14:00', 4), 'Mon 14:00 + 4 hours is Mon 18:00');
    }

    public function test_one_hour_is_one_hour(): void
    {
        $this->assertSame('2027-01-04 11:00', $this->due('2027-01-04 10:00', 1));
        // 17:30 leaves 30 minutes of Monday, the other 30 minutes are the first of Tuesday
        $this->assertSame('2027-01-05 09:30', $this->due('2027-01-04 17:30', 1));
    }

    // ── across a night ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_task_runs_over_the_night_into_the_next_morning(): void
    {
        // the example of the brief: made Mon 4 Jan 16:00, 4 hours: 2 hours of Monday, then 2 hours from Tuesday's opening
        $this->assertSame('2027-01-05 11:00', $this->due('2027-01-04 16:00', 4));
    }

    public function test_a_task_made_before_opening_counts_from_opening(): void
    {
        $this->assertSame('2027-01-05 10:00', $this->due('2027-01-05 07:00', 1), 'Tue 07:00: the clock starts at 09:00');
    }

    public function test_a_task_made_after_closing_counts_from_the_next_window(): void
    {
        $this->assertSame('2027-01-06 10:00', $this->due('2027-01-05 19:30', 1), 'Tue 19:30: the clock starts Wed 09:00');
    }

    // ── weekly offs, half days and holidays ─────────────────────────────────────────────────────────────────────────────────────────

    public function test_eight_hours_made_on_a_friday_afternoon_use_the_half_saturday_and_skip_sunday(): void
    {
        // Fri 8 Jan 16:00: 2 hours of Friday (6 left), the Saturday half day 09:00 to 13:30 is 4.5 hours (1.5 left), Sunday is off, Mon 11 Jan 09:00 + 1.5 hours
        $this->assertSame('2027-01-11 10:30', $this->due('2027-01-08 16:00', 8));
    }

    public function test_a_task_made_after_the_half_day_has_closed_waits_for_monday(): void
    {
        // Sat 9 Jan 15:00: the Saturday window ended at 13:30, Sunday is off: Mon 11 Jan 09:00 + 1 hour
        $this->assertSame('2027-01-11 10:00', $this->due('2027-01-09 15:00', 1));
    }

    public function test_a_task_made_on_a_weekly_off_starts_at_the_next_opening(): void
    {
        $this->assertSame('2027-01-11 11:00', $this->due('2027-01-10 11:00', 2), 'Sun 11:00: Mon 09:00 + 2 hours');
    }

    public function test_a_half_day_works_the_first_half_so_a_morning_task_fits_in_it(): void
    {
        // Sat 9 Jan 09:00 + 4 hours is 13:00, inside the half day's 13:30
        $this->assertSame('2027-01-09 13:00', $this->due('2027-01-09 09:00', 4));
        // 5 hours do not fit in the 4 hours 30 minutes of the half day: the other 30 minutes are Mon 11 Jan 09:00 + 30 minutes (Sunday is off)
        $this->assertSame('2027-01-11 09:30', $this->due('2027-01-09 09:00', 5));
    }

    public function test_a_holiday_has_no_window(): void
    {
        $withTuesdayOff = fn (string $date): float => $date === '2027-01-05' ? 0.0 : ($this->week())($date);

        // Mon 4 Jan 16:00 + 4 hours: 2 hours of Monday, Tuesday 5 Jan is a holiday, Wed 6 Jan 09:00 + 2 hours
        $this->assertSame('2027-01-06 11:00', $this->due('2027-01-04 16:00', 4, '09:00', '18:00', $withTuesdayOff));
    }

    public function test_a_run_of_holidays_that_takes_in_the_half_saturday_is_skipped_whole(): void
    {
        $offFromFridayToSunday = fn (string $date): float => in_array($date, ['2027-01-08', '2027-01-09', '2027-01-10'], true) ? 0.0 : ($this->week())($date);

        // Thu 7 Jan 17:00 + 2 hours: 1 hour of Thursday, then Fri, Sat and Sun are all off: Mon 11 Jan 09:00 + 1 hour
        $this->assertSame('2027-01-11 10:00', $this->due('2027-01-07 17:00', 2, '09:00', '18:00', $offFromFridayToSunday));
    }

    // ── over a month and a year end ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_task_runs_over_the_end_of_a_month(): void
    {
        // Fri 29 Jan 16:00 + 8 hours: 2 hours of Friday, Sat 30 Jan 4.5 hours, Sun 31 Jan off, Mon 1 Feb 09:00 + 1.5 hours
        $this->assertSame('2027-02-01 10:30', $this->due('2027-01-29 16:00', 8));
        // the same shape one month later, through February's short end: Fri 26 Feb, Sat 27, Sun 28, Mon 1 Mar
        $this->assertSame('2027-03-01 10:30', $this->due('2027-02-26 16:00', 8));
    }

    public function test_a_task_runs_over_a_month_end_that_falls_on_a_weekday_and_into_the_half_saturday(): void
    {
        // Thu 28 Jan 17:00 + 11 hours: 1 hour of Thursday (10 left), 9 hours of Friday 29 Jan (1 left), Sat 30 Jan 09:00 + 1 hour
        $this->assertSame('2027-01-30 10:00', $this->due('2027-01-28 17:00', 11));
    }

    public function test_a_task_runs_over_the_end_of_a_year(): void
    {
        // Thu 31 Dec 2026 17:00 + 3 hours: 1 hour of Thursday, Fri 1 Jan 2027 09:00 + 2 hours
        $this->assertSame('2027-01-01 11:00', $this->due('2026-12-31 17:00', 3));
    }

    public function test_a_task_runs_over_a_leap_day(): void
    {
        // Mon 28 Feb 2028 17:00 + 3 hours: 1 hour of Monday, Tue 29 Feb 09:00 + 2 hours (the leap day exists)
        $this->assertSame('2028-02-29 11:00', $this->due('2028-02-28 17:00', 3));
    }

    public function test_720_hours_the_longest_clock_is_counted_week_by_week(): void
    {
        // a week is Mon to Fri 5 x 9 = 45 hours and the half Saturday 4.5 = 49.5 hours; 14 weeks from Mon 4 Jan are 693 hours and end on Mon 12 Apr;
        // the 27 hours left are Mon 12, Tue 13 and Wed 14 Apr, nine hours each: due Wed 14 Apr at closing
        $this->assertSame('2027-04-14 18:00', $this->due('2027-01-04 09:00', 720));
    }

    // ── other working hours ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_working_hours_come_from_the_policy_not_from_the_code(): void
    {
        // 10:00 to 16:00 is a 6 hour day and its Saturday is 10:00 to 13:00. Fri 8 Jan 14:00 + 5 hours: 2 hours of Friday, Sat 9 Jan 10:00 + 3 hours = 13:00 exactly at the half day's close
        $this->assertSame('2027-01-09 13:00', $this->due('2027-01-08 14:00', 5, '10:00', '16:00'));
    }

    public function test_half_of_an_odd_number_of_minutes_is_rounded_down(): void
    {
        // 09:00 to 17:30 is 510 minutes: the half day is 255 minutes, 09:00 to 13:15
        $this->assertSame('2027-01-09 13:00', $this->due('2027-01-09 09:00', 4));
        // 5 hours do not fit: 255 minutes of Saturday, the other 45 minutes are Mon 11 Jan 09:00 + 45 minutes
        $this->assertSame('2027-01-11 09:45', $this->due('2027-01-09 09:00', 5, '09:00', '17:30'));
    }

    public function test_the_window_of_a_day_is_worked_out_from_its_weight(): void
    {
        $this->assertSame([540, 1080], TaskSla::window('09:00', '18:00', 1.0));
        $this->assertSame([540, 810], TaskSla::window('09:00', '18:00', 0.5));
        $this->assertNull(TaskSla::window('09:00', '18:00', 0.0));
        $this->assertSame([600, 960], TaskSla::window('10:00', '16:00', 1.0));
    }

    // ── what is refused ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: int}> */
    public static function hoursBelowOne(): array
    {
        return ['zero' => [0], 'negative' => [-4]];
    }

    #[DataProvider('hoursBelowOne')]
    public function test_a_task_needs_at_least_one_working_hour(int $hours): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->due('2027-01-04 10:00', $hours);
    }

    public function test_a_calendar_with_no_working_time_ends_instead_of_looping(): void
    {
        $this->expectException(UnexpectedValueException::class);
        $this->due('2027-01-04 10:00', 1, '09:00', '18:00', static fn (string $date): float => 0.0);
    }

    public function test_the_clock_does_not_read_the_calendar_before_the_day_it_starts_on(): void
    {
        $asked = [];
        $calendar = function (string $date) use (&$asked): float {
            $asked[] = $date;

            return 1.0;
        };

        $this->due('2027-01-04 10:00', 4, '09:00', '18:00', $calendar);
        $this->assertSame(['2027-01-04'], $asked, 'a task that fits in its first day asks for that day only');
    }

    // ── what a time and an hour count are ────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: mixed, 1: ?string}> */
    public static function times(): array
    {
        return [
            'nine' => ['09:00', '09:00'], 'padded' => [' 18:30 ', '18:30'], 'midnight' => ['00:00', '00:00'], 'last minute' => ['23:59', '23:59'],
            'no leading zero' => ['9:00', null], 'seconds' => ['09:00:00', null], 'minute 60' => ['09:60', null], 'hour 24' => ['24:00', null], 'words' => ['nine', null],
            'a number' => [900, null], 'empty' => ['', null], 'null' => [null, null], 'a list' => [['09:00'], null],
        ];
    }

    #[DataProvider('times')]
    public function test_a_time_is_hours_and_minutes_written_with_two_digits_each_or_nothing(mixed $given, ?string $expected): void
    {
        $this->assertSame($expected, TaskSla::time($given));
    }

    /** @return array<string, array{0: mixed, 1: ?int}> */
    public static function hourCounts(): array
    {
        return [
            'one' => [1, 1], 'a text' => [' 24 ', 24], 'the most' => [720, 720], 'a whole float' => [4.0, 4],
            'zero' => [0, null], 'over' => [721, null], 'negative' => [-1, null], 'a fraction' => [1.5, null], 'a text fraction' => ['1.5', null], 'words' => ['four', null],
            'true' => [true, null], 'empty' => ['', null], 'null' => [null, null], 'a list' => [[4], null],
        ];
    }

    #[DataProvider('hourCounts')]
    public function test_working_hours_are_a_whole_number_from_1_to_720_or_nothing(mixed $given, ?int $expected): void
    {
        $this->assertSame($expected, TaskSla::hours($given));
    }

    public function test_the_working_day_is_one_to_sixteen_hours(): void
    {
        $this->assertTrue(TaskSla::dayLengthOk('09:00', '10:00'), 'exactly 1 hour');
        $this->assertTrue(TaskSla::dayLengthOk('06:00', '22:00'), 'exactly 16 hours');
        $this->assertFalse(TaskSla::dayLengthOk('09:00', '09:59'));
        $this->assertFalse(TaskSla::dayLengthOk('06:00', '22:01'));
        $this->assertFalse(TaskSla::dayLengthOk('18:00', '09:00'), 'closing before opening is not a day');
    }

    public function test_a_level_key_is_a_priority_name_in_any_capitals(): void
    {
        $this->assertSame('urgent', TaskSla::levelKey('Urgent'));
        $this->assertSame('urgent', TaskSla::levelKey(' URGENT '));
        $this->assertSame('low', TaskSla::levelKey('low'));
        $this->assertNull(TaskSla::levelKey('Critical'));
        $this->assertNull(TaskSla::levelKey(''));
        $this->assertSame(['urgent', 'high', 'medium', 'low'], TaskSla::LEVELS, 'the one order everything is listed in');
    }
}
