<?php

namespace Tests\Feature\Talent;

use App\Services\Talent\AssessmentClock;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * THE CLOCK OF A TIMED TEST, as pure functions (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7b). No database: every number is worked out by hand from a fixed moment, 2026-12-23 10:00:00 UTC.
 *
 * What is pinned: the seconds left are never negative, are null for a test with no deadline and are rounded DOWN (a candidate is never told they have a second they do not have); the deadline is the start plus
 * the limit and is null for no limit; the grace is 30 seconds and the boundary is exact; the sweeper waits 5 minutes and the boundary is exact; the limit of a sitting is the one frozen on it when it has a test
 * number and the paper's when it does not; an extension is told from the three times; a stored time is read in the application's timezone and told in UTC with a Z.
 */
class AssessmentClockTest extends TestCase
{
    private const T0 = '2026-12-23 10:00:00';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function t(string $time = self::T0): Carbon
    {
        return Carbon::parse($time, 'UTC');
    }

    // ── the seconds left ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_seconds_remaining_is_null_without_a_deadline_and_never_negative(): void
    {
        $this->assertNull(AssessmentClock::secondsRemaining(null));
        $this->assertNull(AssessmentClock::secondsRemaining(null, $this->t()));

        $deadline = $this->t('2026-12-23 10:30:00');

        $this->assertSame(1800, AssessmentClock::secondsRemaining($deadline, $this->t()));
        $this->assertSame(1, AssessmentClock::secondsRemaining($deadline, $this->t('2026-12-23 10:29:59')));
        $this->assertSame(0, AssessmentClock::secondsRemaining($deadline, $this->t('2026-12-23 10:30:00')), 'at the deadline: none left');
        $this->assertSame(0, AssessmentClock::secondsRemaining($deadline, $this->t('2026-12-23 11:30:00')), 'long after: zero, never negative');
    }

    public function test_seconds_remaining_rounds_down_so_a_candidate_is_never_told_they_have_a_second_they_do_not_have(): void
    {
        $deadline = $this->t('2026-12-23 10:30:00');

        // 1799.3 seconds are left: 1799 are told
        $this->assertSame(1799, AssessmentClock::secondsRemaining($deadline, $this->t('2026-12-23 10:00:00.700000')));
        // a whole second boundary stays whole
        $this->assertSame(1800, AssessmentClock::secondsRemaining($deadline, $this->t('2026-12-23 10:00:00.000000')));
        // half a second before the end: none
        $this->assertSame(0, AssessmentClock::secondsRemaining($deadline, $this->t('2026-12-23 10:29:59.500000')));
    }

    public function test_the_default_moment_is_the_applications_clock(): void
    {
        Carbon::setTestNow($this->t('2026-12-23 10:10:00'));

        $this->assertSame(1200, AssessmentClock::secondsRemaining($this->t('2026-12-23 10:30:00')));
        $this->assertTrue(AssessmentClock::isPastGrace($this->t('2026-12-23 10:09:00')), 'a deadline a minute ago is past the grace');
        $this->assertFalse(AssessmentClock::isPastGrace($this->t('2026-12-23 10:09:45')), '15 seconds ago is inside the grace');
    }

    // ── the deadline ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_deadline_is_the_start_plus_the_limit_and_null_for_no_limit(): void
    {
        $start = $this->t();

        $this->assertSame('2026-12-23 10:30:00', AssessmentClock::deadlineFor($start, 30)->toDateTimeString());
        $this->assertSame('2026-12-23 11:00:00', AssessmentClock::deadlineFor($start, 60)->toDateTimeString());
        $this->assertSame(self::T0, $start->toDateTimeString(), 'the start is not moved');

        $this->assertNull(AssessmentClock::deadlineFor($start, null));
        $this->assertNull(AssessmentClock::deadlineFor($start, 0));
        $this->assertNull(AssessmentClock::deadlineFor($start, -5));

        // an immutable start is welcome too
        $this->assertSame('2026-12-23 10:15:00', AssessmentClock::deadlineFor(CarbonImmutable::parse(self::T0, 'UTC'), 15)->toDateTimeString());
    }

    // ── the grace ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_grace_is_thirty_seconds_and_the_boundary_is_exact(): void
    {
        $this->assertSame(30, AssessmentClock::GRACE_SECONDS);
        $this->assertSame(30, AssessmentClock::graceSeconds());

        $deadline = $this->t('2026-12-23 10:30:00');

        $this->assertFalse(AssessmentClock::isPastGrace($deadline, $this->t('2026-12-23 10:29:00')), 'before the deadline');
        $this->assertFalse(AssessmentClock::isPastGrace($deadline, $this->t('2026-12-23 10:30:00')), 'at the deadline');
        $this->assertFalse(AssessmentClock::isPastGrace($deadline, $this->t('2026-12-23 10:30:30')), 'exactly 30 seconds after is still inside');
        $this->assertTrue(AssessmentClock::isPastGrace($deadline, $this->t('2026-12-23 10:30:31')), '31 seconds after is not');
        $this->assertFalse(AssessmentClock::isPastGrace(null, $this->t('2030-01-01 00:00:00')), 'no deadline is never late');
    }

    public function test_the_sweeper_waits_five_minutes_and_the_boundary_is_exact(): void
    {
        $this->assertSame(5, AssessmentClock::SWEEP_AFTER_MINUTES);
        $this->assertSame(300, AssessmentClock::sweepAfterSeconds());

        $deadline = $this->t('2026-12-23 10:30:00');

        $this->assertFalse(AssessmentClock::isPastSweepLine($deadline, $this->t('2026-12-23 10:34:59')));
        $this->assertTrue(AssessmentClock::isPastSweepLine($deadline, $this->t('2026-12-23 10:35:00')), 'five minutes after: the line');
        $this->assertTrue(AssessmentClock::isPastSweepLine($deadline, $this->t('2026-12-24 10:00:00')));
        $this->assertFalse(AssessmentClock::isPastSweepLine(null, $this->t('2030-01-01 00:00:00')), 'no deadline is never swept');
        $this->assertGreaterThan(AssessmentClock::GRACE_SECONDS, AssessmentClock::sweepAfterSeconds(), 'the sweeper always comes after the grace, so it never closes a test a candidate can still answer');
    }

    // ── the limit of a sitting ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_sitting_with_a_test_number_holds_the_limit_frozen_on_it_whatever_the_paper_says(): void
    {
        $frozen30 = (object) ['round_no' => 1, 'time_limit_minutes' => 30];
        $frozenNone = (object) ['round_no' => 2, 'time_limit_minutes' => null];
        $paper45 = (object) ['time_limit_minutes' => 45];

        $this->assertSame(30, AssessmentClock::limitMinutes($frozen30, $paper45), 'the frozen limit beats the paper');
        $this->assertNull(AssessmentClock::limitMinutes($frozenNone, $paper45), 'a test sent with no limit stays untimed, whatever the paper says today');
        $this->assertNull(AssessmentClock::limitMinutes((object) ['round_no' => 1, 'time_limit_minutes' => 0], null));
    }

    public function test_a_sitting_made_before_test_numbers_keeps_the_limit_of_its_paper(): void
    {
        $legacy = (object) ['round_no' => null];

        $this->assertSame(45, AssessmentClock::limitMinutes($legacy, (object) ['time_limit_minutes' => 45]));
        $this->assertSame(45, AssessmentClock::limitMinutes($legacy, (object) ['time_limit_minutes' => '45']), 'a number in text');
        $this->assertNull(AssessmentClock::limitMinutes($legacy, (object) ['time_limit_minutes' => null]));
        $this->assertNull(AssessmentClock::limitMinutes($legacy, (object) ['time_limit_minutes' => 0]));
        $this->assertNull(AssessmentClock::limitMinutes($legacy, null));
        $this->assertNull(AssessmentClock::limitMinutes((object) [], null), 'a row of a host that has none of the columns');
    }

    // ── an extension ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_extension_is_told_from_the_three_times(): void
    {
        $start = $this->t();

        $this->assertFalse(AssessmentClock::isExtended($this->t('2026-12-23 10:30:00'), $start, 30), 'start plus the limit is the deadline as it was written');
        $this->assertTrue(AssessmentClock::isExtended($this->t('2026-12-23 10:45:00'), $start, 30), 'fifteen minutes more');
        $this->assertTrue(AssessmentClock::isExtended($this->t('2026-12-23 10:30:01'), $start, 30), 'a second more already is more');
        $this->assertFalse(AssessmentClock::isExtended($this->t('2026-12-23 10:20:00'), $start, 30), 'an earlier deadline is not an extension');

        $this->assertFalse(AssessmentClock::isExtended(null, $start, 30));
        $this->assertFalse(AssessmentClock::isExtended($this->t('2026-12-23 10:45:00'), null, 30));
        $this->assertFalse(AssessmentClock::isExtended($this->t('2026-12-23 10:45:00'), $start, null));
        $this->assertFalse(AssessmentClock::isExtended($this->t('2026-12-23 10:45:00'), $start, 0));
    }

    // ── stored times and told times ───────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_stored_time_is_read_in_the_applications_timezone_and_told_in_utc_with_a_z(): void
    {
        $this->assertSame('UTC', config('app.timezone'));

        $read = AssessmentClock::at('2026-12-23 10:00:00');

        $this->assertInstanceOf(Carbon::class, $read);
        $this->assertSame('2026-12-23T10:00:00Z', AssessmentClock::iso($read));
        $this->assertSame('2026-12-23T04:30:00Z', AssessmentClock::iso(Carbon::parse('2026-12-23 10:00:00', 'Asia/Kolkata')), 'a time in India is told in UTC');
        $this->assertNull(AssessmentClock::iso(null));
    }

    public function test_a_blank_or_broken_stored_time_is_nothing_and_never_an_error(): void
    {
        foreach ([null, '', 'not a date', [], 12.5, true] as $value) {
            $this->assertNull(AssessmentClock::at($value), var_export($value, true));
        }

        $this->assertSame('2026-12-23 10:00:00', AssessmentClock::at(new \DateTimeImmutable('2026-12-23 10:00:00', new \DateTimeZone('UTC')))->toDateTimeString(), 'a date object is taken as it is');
        $this->assertSame('2026-12-23 10:00:00', AssessmentClock::at($this->t())->toDateTimeString());
    }
}
