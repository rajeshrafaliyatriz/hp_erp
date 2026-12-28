<?php

namespace App\Services\Talent;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * THE CLOCK OF A TIMED TEST (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7b).
 *
 * A timed test is timed by the SERVER, from the moment the candidate presses Start: `deadline_at` on the sitting is written once, at that moment, as the real start plus the limit, and every
 * question about "how long is left" and "is it over" is answered HERE, in PHP, in one place. A browser that is slow, wrong or closed never decides anything: it is told the seconds and corrects
 * its own clock with `server_time`.
 *
 * ── THE APPLICATION'S CLOCK, NEVER THE DATABASE'S ────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Every time of a sitting and of its attempt is written by PHP in the application's timezone (`config('app.timezone')`, UTC). The live database server runs in India time and its `NOW()` is five
 * and a half hours away from every value this application stores (AiAssessmentController::submit() has the long comment: a comparison against `NOW()` made every timed assessment of the
 * employees unsubmittable). So nothing here, and nothing that uses this class, compares a column with the database's clock: a query that narrows by time binds a time computed from this class.
 *
 * ── THE NUMBERS ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   GRACE_SECONDS         30   an answer is still taken this long after the deadline: the browser's own auto-submit fires AT zero and then needs a network round trip. After it, the answer is
 *                              refused (HTTP 409 `time_over`); Submit is NEVER refused (it grades what was saved) and a late one is only flagged for HR.
 *   SWEEP_AFTER_MINUTES    5   the sweeper (`talent:assessment-sweep`) closes a started test nobody handed in this long AFTER its deadline, so nothing sits "In progress" for ever and a candidate
 *                              whose browser died is never closed under their feet a second after the time ran out.
 *   EXTEND_*           5..240  how many minutes HR can give in one go.
 *
 * AiAssessmentController keeps its own private `secondsRemaining()` (the employees' timed tests): it is not changed here. This class is written so that a later change can point it here.
 */
final class AssessmentClock
{
    /** An answer is still taken this long after the deadline. */
    public const GRACE_SECONDS = 30;

    /** The sweeper closes a started test nobody handed in this long after its deadline. */
    public const SWEEP_AFTER_MINUTES = 5;

    /** The least and the most minutes HR can give a candidate in one go. */
    public const EXTEND_MIN_MINUTES = 5;

    public const EXTEND_MAX_MINUTES = 240;

    public static function graceSeconds(): int
    {
        return self::GRACE_SECONDS;
    }

    public static function sweepAfterSeconds(): int
    {
        return self::SWEEP_AFTER_MINUTES * 60;
    }

    /** A stored date-time (written by PHP in the application's timezone) as a Carbon, or null for a blank or something that is not a date. */
    public static function at(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (! is_string($value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /** ISO-8601 in UTC with a trailing Z (`2026-12-26T12:00:00Z`), the form the candidate's page and HR's screens read; null for no time. */
    public static function iso(?CarbonInterface $time): ?string
    {
        return $time === null ? null : Carbon::instance($time)->setTimezone('UTC')->toIso8601ZuluString();
    }

    /** The end of a test that was started at `$start` and may last `$minutes`; null when it has no limit (no minutes, or none above zero). */
    public static function deadlineFor(CarbonInterface $start, ?int $minutes): ?Carbon
    {
        if ($minutes === null || $minutes <= 0) {
            return null;
        }

        return Carbon::instance($start)->addMinutes($minutes);
    }

    /**
     * Whole seconds left until the deadline: null when there is no deadline, never negative, rounded DOWN (a candidate is never told they have a second they do not have: `$now` carries
     * microseconds and the deadline does not).
     */
    public static function secondsRemaining(?CarbonInterface $deadline, ?CarbonInterface $now = null): ?int
    {
        if ($deadline === null) {
            return null;
        }

        $now ??= Carbon::now();

        return max(0, $deadline->getTimestamp() - $now->getTimestamp() - ($now->micro > 0 ? 1 : 0));
    }

    /** Is `$at` (the moment now when left out) more than the grace after the deadline? No deadline is never late. */
    public static function isPastGrace(?CarbonInterface $deadline, ?CarbonInterface $at = null): bool
    {
        if ($deadline === null) {
            return false;
        }

        return ($at ?? Carbon::now())->getTimestamp() > $deadline->getTimestamp() + self::GRACE_SECONDS;
    }

    /** Is `$at` (the moment now when left out) at least the sweeper's wait after the deadline? No deadline is never swept. */
    public static function isPastSweepLine(?CarbonInterface $deadline, ?CarbonInterface $at = null): bool
    {
        if ($deadline === null) {
            return false;
        }

        return ($at ?? Carbon::now())->getTimestamp() >= $deadline->getTimestamp() + self::sweepAfterSeconds();
    }

    /**
     * Was the deadline of a test moved LATER than its real start plus its limit, that is, did HR give more time? Derived from the three times (an extension is the only thing that moves a deadline, and
     * the shortest one is five minutes), so no column or log line has to be read. False when any of the three is not known.
     */
    public static function isExtended(?CarbonInterface $deadline, ?CarbonInterface $start, ?int $limitMinutes): bool
    {
        if ($deadline === null || $start === null || $limitMinutes === null || $limitMinutes <= 0) {
            return false;
        }

        return $deadline->getTimestamp() > $start->getTimestamp() + $limitMinutes * 60;
    }

    /**
     * The limit of a sitting, in minutes, or null for a test with no limit. A sitting with a test number holds the limit FROZEN on it at the invitation (whatever the paper or the template says
     * today, and null when it was sent with none); a sitting made before test numbers (or on a host without them) never froze one, and keeps the limit of its paper, which is what the candidate
     * has always been told.
     *
     * @param  object  $sitting  a row of `talent_candidate_assessments`
     * @param  object|null  $paper  its `competency_assessment_test` row (only `time_limit_minutes` is read)
     */
    public static function limitMinutes(object $sitting, ?object $paper = null): ?int
    {
        $value = ! empty($sitting->round_no ?? null) ? ($sitting->time_limit_minutes ?? null) : ($paper->time_limit_minutes ?? null);

        return (is_numeric($value) && (int) $value > 0) ? (int) $value : null;
    }
}
