<?php

namespace Tests\Unit\Attendance;

use App\Services\Attendance\AttendanceDayStatus;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * AttendanceDayStatus: the one rule that replaces the nine lateness rules (contract section 2). Pure; no database, no application.
 *
 * Calendar used (December 2026): Mon 14, Tue 15, Wed 16, Thu 17, Fri 18, Sat 19, Sun 20, Mon 21, Tue 22 (today), Wed 23, Sun 27.
 * Every expected number below is worked out by hand in the comment next to the case.
 *
 * Order of the rule (first match wins), as the contract lists it: unset, weekend (a punch makes it present), holiday, leave, upcoming, then the punch rules.
 * Decisions the contract leaves open are marked DECISION; the report to the lead lists them.
 */
final class AttendanceDayStatusTest extends TestCase
{
    use WeekFixtures;

    private const TODAY = '2026-12-22';

    /** @return array<string,mixed> */
    private static function ctx(string $date, array $over = []): array
    {
        return $over + ['date' => $date, 'today' => self::TODAY, 'is_holiday' => false, 'leave' => null, 'grace_minutes' => 0, 'has_assignment' => false];
    }

    public function test_the_calendar_of_this_file_is_what_the_comments_say(): void
    {
        $expected = ['2026-12-14' => 'Mon', '2026-12-18' => 'Fri', '2026-12-19' => 'Sat', '2026-12-20' => 'Sun', '2026-12-21' => 'Mon', '2026-12-22' => 'Tue', '2026-12-27' => 'Sun'];
        foreach ($expected as $date => $day) {
            $this->assertSame($day, gmdate('D', strtotime($date.' 00:00:00 UTC')), $date);
        }
    }

    /**
     * Every case: [week, punch in, punch out, ctx overrides + date, expected subset of the result].
     *
     * @return iterable<string,array{0:array,1:?string,2:?string,3:array,4:array<string,mixed>}>
     */
    public static function cases(): iterable
    {
        $monFri = self::monFri();
        $monSat = self::monSatHalf();
        $night = self::week(self::on(['monday', 'tuesday', 'wednesday', 'thursday', 'friday'], '22:00', '06:00'));
        $midnight = self::week(self::on(['monday', 'tuesday', 'wednesday', 'thursday', 'friday'], '00:00', '08:00'));
        $late2359 = self::week(self::on(['monday', 'tuesday', 'wednesday', 'thursday', 'friday'], '23:59', '07:59'));
        $dayEnd = self::week(self::on(['monday', 'tuesday', 'wednesday', 'thursday', 'friday'], '09:00', '23:59'));
        $evening = self::week(self::on(['monday', 'tuesday', 'wednesday', 'thursday', 'friday'], '14:00', '00:00'));
        $noTimes = self::week(self::on(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'], null, null));
        $mon = '2026-12-14';

        // ── present / late, to the minute ───────────────────────────────────────────────────────────────
        // 08:55 -> 18:05 is 9 h 10 min = 550 min.
        yield 'on time with a margin' => [$monFri, "$mon 08:55:00", "$mon 18:05:00", self::ctx($mon), ['status' => 'present', 'is_late' => false, 'late_minutes' => 0, 'expected_in' => '09:00', 'expected_out' => '18:00', 'worked_minutes' => 550, 'overnight' => false]];
        yield 'exactly at the start' => [$monFri, "$mon 09:00:00", "$mon 18:00:00", self::ctx($mon), ['status' => 'present', 'is_late' => false, 'late_minutes' => 0, 'worked_minutes' => 540]];
        // The minute comparison (D7): 09:00:30 is NOT late against 09:00, the old Tracking calendar rule (L-3) said late.
        yield '09:00:30 is not late' => [$monFri, "$mon 09:00:30", "$mon 18:00:00", self::ctx($mon), ['status' => 'present', 'is_late' => false, 'late_minutes' => 0]];
        yield '09:00:59 is not late' => [$monFri, "$mon 09:00:59", null, self::ctx($mon, ['today' => $mon]), ['status' => 'present', 'is_late' => false, 'late_minutes' => 0]];
        yield '09:01:00 is one minute late' => [$monFri, "$mon 09:01:00", "$mon 18:00:00", self::ctx($mon), ['status' => 'late', 'is_late' => true, 'late_minutes' => 1]];
        yield '09:01:59 is still one minute late' => [$monFri, "$mon 09:01:59", "$mon 18:00:00", self::ctx($mon), ['status' => 'late', 'is_late' => true, 'late_minutes' => 1]];
        yield 'forty-five minutes late' => [$monFri, "$mon 09:45:00", "$mon 18:00:00", self::ctx($mon), ['status' => 'late', 'is_late' => true, 'late_minutes' => 45, 'worked_minutes' => 495]];

        // ── grace on / off ──────────────────────────────────────────────────────────────────────────────
        yield 'grace off: 09:08 is 8 late' => [$monFri, "$mon 09:08:00", "$mon 18:00:00", self::ctx($mon, ['grace_minutes' => 0]), ['status' => 'late', 'late_minutes' => 8]];
        yield 'grace 10: 09:08 is on time' => [$monFri, "$mon 09:08:00", "$mon 18:00:00", self::ctx($mon, ['grace_minutes' => 10]), ['status' => 'present', 'is_late' => false, 'late_minutes' => 0]];
        yield 'grace 10: 09:10:59 is on time (minute 09:10 is not after 09:10)' => [$monFri, "$mon 09:10:59", "$mon 18:00:00", self::ctx($mon, ['grace_minutes' => 10]), ['status' => 'present', 'late_minutes' => 0]];
        // DECISION: late_minutes counts from the START of the shift, not from the end of the grace: 09:11 is 11 minutes after 09:00.
        yield 'grace 10: 09:11 is late, counted from the start (11)' => [$monFri, "$mon 09:11:00", "$mon 18:00:00", self::ctx($mon, ['grace_minutes' => 10]), ['status' => 'late', 'is_late' => true, 'late_minutes' => 11]];
        yield 'a negative grace is read as none' => [$monFri, "$mon 09:01:00", "$mon 18:00:00", self::ctx($mon, ['grace_minutes' => -5]), ['status' => 'late', 'late_minutes' => 1]];

        // ── Saturday half day (tenants 3 and 7) ─────────────────────────────────────────────────────────
        $sat = '2026-12-19';
        // 09:00 -> 14:00 is 300 min; the old Monday-only readers would have compared with 09:00 too, but expected_out here is the Saturday 14:00.
        yield 'Saturday half day on time' => [$monSat, "$sat 09:00:00", "$sat 14:00:00", self::ctx($sat), ['status' => 'present', 'expected_in' => '09:00', 'expected_out' => '14:00', 'worked_minutes' => 300]];
        yield 'Saturday half day late by 30' => [$monSat, "$sat 09:30:00", "$sat 13:55:00", self::ctx($sat), ['status' => 'late', 'late_minutes' => 30, 'worked_minutes' => 265]];
        yield 'Saturday half day, nobody came (past)' => [$monSat, null, null, self::ctx($sat), ['status' => 'absent', 'expected_out' => '14:00']];

        // ── weekend (day off), with and without a punch ─────────────────────────────────────────────────
        yield 'Saturday of a Mon-Fri week, no punch' => [$monFri, null, null, self::ctx($sat), ['status' => 'weekend', 'is_late' => false, 'expected_in' => null, 'expected_out' => null, 'worked_minutes' => null]];
        yield 'Sunday, no punch' => [$monFri, null, null, self::ctx('2026-12-20'), ['status' => 'weekend']];
        // A punch on a day off means the person worked: present, never late (there is no expected time), hours still reported (10:00 -> 13:00 = 180).
        yield 'punch on a day off is present, never late' => [$monFri, "$sat 10:00:00", "$sat 13:00:00", self::ctx($sat), ['status' => 'present', 'is_late' => false, 'late_minutes' => 0, 'expected_in' => null, 'worked_minutes' => 180]];
        yield 'future Sunday is a weekend, not upcoming' => [$monFri, null, null, self::ctx('2026-12-27'), ['status' => 'weekend']];

        // ── overnight: 22:00-06:00 ──────────────────────────────────────────────────────────────────────
        // 22:00 -> 06:00 next day is 8 h = 480 min; the punch belongs to Monday, the day it started.
        yield 'night shift on time' => [$night, "$mon 22:00:00", '2026-12-15 06:00:00', self::ctx($mon), ['status' => 'present', 'overnight' => true, 'expected_in' => '22:00', 'expected_out' => '06:00', 'worked_minutes' => 480, 'late_minutes' => 0]];
        // 22:05 -> 06:02 is 7 h 57 min = 477 min.
        yield 'night shift 5 minutes late' => [$night, "$mon 22:05:00", '2026-12-15 06:02:00', self::ctx($mon), ['status' => 'late', 'is_late' => true, 'late_minutes' => 5, 'worked_minutes' => 477, 'overnight' => true]];
        yield 'night shift early arrival' => [$night, "$mon 21:50:00", '2026-12-15 06:00:00', self::ctx($mon), ['status' => 'present', 'late_minutes' => 0, 'worked_minutes' => 490]];
        // A punch at 00:30 the next morning for a shift that started Monday 22:00: 00:30 next day is 24 h 30 min after Monday midnight, shift start is 22:00, so 150 late.
        yield 'night shift punched after midnight' => [$night, '2026-12-15 00:30:00', '2026-12-15 06:00:00', self::ctx($mon), ['status' => 'late', 'late_minutes' => 150, 'worked_minutes' => 330]];
        yield 'night shift, nobody came' => [$night, null, null, self::ctx($mon), ['status' => 'absent', 'overnight' => true, 'expected_out' => '06:00']];
        yield 'night shift still on, no punch-out, today' => [$night, "$mon 22:00:00", null, self::ctx($mon, ['today' => $mon]), ['status' => 'present', 'worked_minutes' => null, 'overnight' => true]];
        yield 'the day after a night shift is not part of it (Saturday)' => [$night, null, null, self::ctx($sat), ['status' => 'weekend', 'overnight' => false]];

        // ── 23:59 and 00:00 edges ───────────────────────────────────────────────────────────────────────
        // 23:59:30 truncates to the minute 23:59, so it is on time. 07:59 - 23:59 next day = 8 h = 480.
        yield '23:59 start, 23:59:30 is on time' => [$late2359, "$mon 23:59:30", '2026-12-15 07:59:00', self::ctx($mon), ['status' => 'present', 'overnight' => true, 'expected_in' => '23:59', 'expected_out' => '07:59', 'worked_minutes' => 480]];
        yield '23:59 start, 00:00 next day is one minute late' => [$late2359, '2026-12-15 00:00:00', '2026-12-15 07:59:00', self::ctx($mon), ['status' => 'late', 'late_minutes' => 1, 'worked_minutes' => 479]];
        // 09:00 -> 23:59 is 14 h 59 min = 899 min and does NOT cross midnight.
        yield 'a day that ends at 23:59 is not overnight' => [$dayEnd, "$mon 09:00:00", "$mon 23:59:00", self::ctx($mon), ['status' => 'present', 'overnight' => false, 'expected_out' => '23:59', 'worked_minutes' => 899]];
        yield '00:00 start, 00:00:30 is on time' => [$midnight, "$mon 00:00:30", "$mon 08:00:00", self::ctx($mon), ['status' => 'present', 'overnight' => false, 'expected_in' => '00:00', 'expected_out' => '08:00', 'late_minutes' => 0]];
        yield '00:00 start, 00:01 is late by one' => [$midnight, "$mon 00:01:00", "$mon 08:00:00", self::ctx($mon), ['status' => 'late', 'late_minutes' => 1, 'worked_minutes' => 479]];
        // out <= in runs into the next day, so a shift that ends at 00:00 is overnight.
        // Equal times are out <= in too: a 24 hour shift that ends the next day at the same minute (found by the mutation run: "out < in" passed every other case).
        yield 'a shift whose end equals its start is overnight' => [self::week(self::on(['monday'], '09:00', '09:00')), "$mon 09:00:00", '2026-12-15 09:00:00', self::ctx($mon), ['status' => 'present', 'overnight' => true, 'expected_in' => '09:00', 'expected_out' => '09:00', 'worked_minutes' => 1440]];
        yield 'a shift ending at 00:00 is overnight' => [$evening, null, null, self::ctx($mon), ['status' => 'absent', 'overnight' => true, 'expected_in' => '14:00', 'expected_out' => '00:00']];

        // ── unset (D3): no roster is "not set", never absent / late / weekend ──────────────────────────
        yield 'no roster, a past weekday' => [self::allOff(), null, null, self::ctx($mon), ['status' => 'unset', 'is_late' => false, 'late_minutes' => 0, 'expected_in' => null, 'expected_out' => null]];
        yield 'no roster, a Saturday' => [self::allOff(), null, null, self::ctx($sat), ['status' => 'unset']];
        yield 'no roster, a Sunday' => [self::allOff(), null, null, self::ctx('2026-12-20'), ['status' => 'unset']];
        yield 'no roster, a future day' => [self::allOff(), null, null, self::ctx('2026-12-23'), ['status' => 'unset']];
        // DECISION (contract order): "unset" is the first rule, so it also wins over a holiday; the punch hours are still reported (09:00 -> 17:00 = 480).
        yield 'no roster beats a holiday' => [self::allOff(), null, null, self::ctx($mon, ['is_holiday' => true]), ['status' => 'unset']];
        yield 'no roster with a punch stays unset but keeps the hours' => [self::allOff(), "$mon 09:00:00", "$mon 17:00:00", self::ctx($mon), ['status' => 'unset', 'worked_minutes' => 480, 'is_late' => false]];
        // An assignment whose days are all off is a real schedule: a weekend, not "not set".
        yield 'all-off week WITH an assignment is a weekend' => [self::allOff(), null, null, self::ctx($mon, ['has_assignment' => true]), ['status' => 'weekend']];

        // ── holiday and leave precedence ────────────────────────────────────────────────────────────────
        yield 'holiday on a working day, nobody punched' => [$monFri, null, null, self::ctx($mon, ['is_holiday' => true]), ['status' => 'holiday', 'is_late' => false, 'expected_in' => '09:00']];
        yield 'holiday with a late punch is still a holiday, not late' => [$monFri, "$mon 11:00:00", "$mon 15:00:00", self::ctx($mon, ['is_holiday' => true]), ['status' => 'holiday', 'is_late' => false, 'late_minutes' => 0, 'worked_minutes' => 240]];
        yield 'leave on a working day' => [$monFri, null, null, self::ctx($mon, ['leave' => 'Casual leave']), ['status' => 'leave', 'is_late' => false]];
        yield 'leave in the future is leave, not upcoming' => [$monFri, null, null, self::ctx('2026-12-23', ['leave' => 'Casual leave']), ['status' => 'leave']];
        yield 'holiday beats leave' => [$monFri, null, null, self::ctx($mon, ['is_holiday' => true, 'leave' => 'Casual leave']), ['status' => 'holiday']];
        yield 'an empty leave string is no leave' => [$monFri, null, null, self::ctx($mon, ['leave' => '  ']), ['status' => 'absent']];
        // DECISION (contract order): the weekday check comes before the holiday check, so a holiday that falls on a day off reads "weekend".
        yield 'holiday on a day off reads weekend' => [$monFri, null, null, self::ctx($sat, ['is_holiday' => true]), ['status' => 'weekend']];
        yield 'future holiday' => [$monFri, null, null, self::ctx('2026-12-23', ['is_holiday' => true]), ['status' => 'holiday']];

        // ── upcoming, absent, incomplete ────────────────────────────────────────────────────────────────
        yield 'a future working day' => [$monFri, null, null, self::ctx('2026-12-23'), ['status' => 'upcoming', 'is_late' => false, 'expected_in' => '09:00']];
        // DECISION: today with no punch yet is not "absent" (the day is not over) and not a past day, so it stays upcoming.
        yield 'today, nothing punched yet' => [$monFri, null, null, self::ctx(self::TODAY), ['status' => 'upcoming']];
        yield 'today, punched in on time, still at work' => [$monFri, '2026-12-22 08:59:00', null, self::ctx(self::TODAY), ['status' => 'present', 'worked_minutes' => null]];
        yield 'today, punched in late, still at work' => [$monFri, '2026-12-22 09:20:00', null, self::ctx(self::TODAY), ['status' => 'late', 'late_minutes' => 20]];
        yield 'a past working day with no punch' => [$monFri, null, null, self::ctx($mon), ['status' => 'absent', 'is_late' => false, 'late_minutes' => 0, 'worked_minutes' => null]];
        yield 'a past day, in but never out' => [$monFri, "$mon 09:00:00", null, self::ctx($mon), ['status' => 'incomplete', 'is_late' => false, 'worked_minutes' => null]];
        yield 'a past day, late and never out: incomplete, late flag kept' => [$monFri, "$mon 09:20:00", null, self::ctx($mon), ['status' => 'incomplete', 'is_late' => true, 'late_minutes' => 20]];
        // Bad data (3 rows on each host): punch-out before punch-in. The row has a punch-out so it is not "incomplete"; the hours cannot be computed, so null.
        yield 'punch-out before punch-in (AM/PM slip)' => [$monFri, "$mon 09:30:00", "$mon 05:55:00", self::ctx($mon), ['status' => 'late', 'late_minutes' => 30, 'worked_minutes' => null]];

        // ── flags without times (tenants 2 and 7): never late ───────────────────────────────────────────
        yield 'working day with no times, punch at noon' => [$noTimes, "$mon 12:00:00", "$mon 18:00:00", self::ctx($mon), ['status' => 'present', 'is_late' => false, 'late_minutes' => 0, 'expected_in' => null, 'expected_out' => null, 'worked_minutes' => 360]];
        yield 'working day with no times, nobody came' => [$noTimes, null, null, self::ctx($mon), ['status' => 'absent', 'expected_in' => null]];
        yield 'flags only, Sunday is still a weekend' => [$noTimes, null, null, self::ctx('2026-12-20'), ['status' => 'weekend']];

        // ── input forms ─────────────────────────────────────────────────────────────────────────────────
        yield 'week times given as HH:MM:SS read as HH:MM' => [self::monFri('09:00:00', '18:00:00'), "$mon 09:00:30", "$mon 18:00:00", self::ctx($mon), ['status' => 'present', 'expected_in' => '09:00', 'expected_out' => '18:00']];
        yield 'punch times given without seconds' => [$monFri, "$mon 09:05", "$mon 18:00", self::ctx($mon), ['status' => 'late', 'late_minutes' => 5, 'worked_minutes' => 535]];
        yield 'empty punch strings are no punch' => [$monFri, '', '', self::ctx($mon), ['status' => 'absent']];
        yield 'no today in the context means the date itself' => [$monFri, null, null, ['date' => $mon], ['status' => 'upcoming']];
    }

    #[DataProvider('cases')]
    public function test_the_day_status(array $week, ?string $in, ?string $out, array $ctx, array $expected): void
    {
        $actual = AttendanceDayStatus::evaluate($week, $in, $out, $ctx);

        $this->assertSame(['status', 'is_late', 'late_minutes', 'expected_in', 'expected_out', 'worked_minutes', 'overnight'], array_keys($actual), 'the result has exactly the contract keys');
        foreach ($expected as $key => $value) {
            $this->assertSame($value, $actual[$key], "$key of ".json_encode($actual));
        }
    }

    /**
     * An independent oracle for the lateness maths: for every punch minute from 08:30 to 10:30, with and without seconds, and graces 0 / 5 / 15, the result must equal the
     * plain formula "late when minute-of-day > 540 + grace; late_minutes = minute - 540". Written inline, not shared with the class.
     */
    public function test_lateness_matches_the_formula_for_every_minute_and_grace(): void
    {
        $week = self::monFri();
        $mon = '2026-12-14';
        $checked = 0;
        foreach ([0, 5, 15] as $grace) {
            for ($m = 8 * 60 + 30; $m <= 10 * 60 + 30; $m++) {
                foreach ([0, 59] as $sec) {
                    $stamp = sprintf('%s %02d:%02d:%02d', $mon, intdiv($m, 60), $m % 60, $sec);
                    $r = AttendanceDayStatus::evaluate($week, $stamp, "$mon 18:30:00", self::ctx($mon, ['grace_minutes' => $grace]));
                    $late = $m > 540 + $grace;
                    $this->assertSame($late, $r['is_late'], "$stamp grace $grace");
                    $this->assertSame($late ? $m - 540 : 0, $r['late_minutes'], "$stamp grace $grace");
                    $this->assertSame($late ? 'late' : 'present', $r['status'], "$stamp grace $grace");
                    $this->assertSame($r['is_late'], $r['late_minutes'] > 0, 'is_late <=> late_minutes > 0');
                    $checked++;
                }
            }
        }
        $this->assertSame(726, $checked, '3 graces x 121 minutes (08:30..10:30) x 2 second values');
    }

    public function test_the_order_of_the_days_in_the_week_array_does_not_matter(): void
    {
        $week = array_reverse(self::monFri());
        $r = AttendanceDayStatus::evaluate($week, '2026-12-14 09:05:00', '2026-12-14 18:00:00', self::ctx('2026-12-14'));
        $this->assertSame('late', $r['status']);
        $this->assertSame(5, $r['late_minutes']);
    }

    public function test_a_bad_date_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AttendanceDayStatus::evaluate(self::monFri(), null, null, ['date' => '14/12/2026']);
    }

    public function test_an_impossible_calendar_date_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AttendanceDayStatus::evaluate(self::monFri(), null, null, ['date' => '2026-02-30']);
    }

    public function test_an_unreadable_punch_is_refused_rather_than_guessed(): void
    {
        $this->expectException(InvalidArgumentException::class);
        AttendanceDayStatus::evaluate(self::monFri(), 'half past nine', null, self::ctx('2026-12-14'));
    }
}
