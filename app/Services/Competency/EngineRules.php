<?php

namespace App\Services\Competency;

use DateTimeImmutable;
use DateTimeZone;

/**
 * WHAT A REQUIREMENT'S STATE IS, WHEN THE ENGINE TELLS THE TRUTH (FO1a, FO1b, FO1c - decisions DEC15 and DEC18, 5 Dec 2026). Pure: no database, no clock except `today()`.
 *
 * ResolvesCompetencyGap (the gap report, the plan gaps, career readiness, the course audience), CapabilityCoverage (the Dashboard's arithmetic) and the capability:engine-preview
 * command all decide a state HERE, so a screen, a count and a preview cannot give three answers - the lesson the header of ResolvesCompetencyGap records.
 *
 * ── THE SIX STATES ──────────────────────────────────────────────────────────
 *
 *   today (every switch off - what the engine has always said)
 *     unmeasured   nothing is rated                                         (neither zero nor a pass)
 *     met          level >= target, a missing target counting as 0          (so a requirement nobody gave a level passes for everyone)
 *     gap          level < target
 *
 *   new, each behind its own per-organisation switch (EngineSwitches), all OFF until an organisation turns one on
 *     no_target    no_target_is_not_met    the requirement has no level (NULL or 0): nobody can meet or miss it, so it is never "met"
 *     unverified   self_rating_is_unverified   something is rated, EVERY rating behind the level is the person's own and it would PASS: input, not proof (DEC23: a self-rated SHORTFALL stays a gap)
 *     stale        stale_after_days = N     the NEWEST rating behind the level is more than N whole days old: it may no longer be true, so it is re-checked, not acted on
 *
 * ── WHICH WINS WHEN SEVERAL APPLY ───────────────────────────────────────────
 *
 *   no_target  >  unmeasured  >  unverified  >  stale  >  met / gap
 *
 * - no_target first, as CapabilityCoverage::classify has always done: with no bar there is nothing to be unmeasured against.
 * - unverified before stale: a self-rating that is also old needs somebody else to rate it, not the person to repeat it. The row still reports `stale` = true.
 * - `met` means one thing once a switch is on: measured by someone other than the person (when self_rating_is_unverified is on) and recently enough (when stale_after_days is set).
 *   DEC23 (owner, 5 Dec evening): a self-rating can raise a flag but can never clear a requirement - so a self-rated SHORTFALL stays a `gap` (a course can be offered), and only a
 *   self-rated reading that would pass is `unverified`. DEC24: a reading older than the window is `stale` whether it passes or falls short ("re-check first", not "assign a course").
 *   On live tenant 7 this means the 193 gaps stay 193 and the 657 self-rated passes turn unverified (the first build hid 180 of the gaps), which is still the rule that moves real
 *   numbers most - which is why the preview exists and why every switch starts OFF.
 *
 * ── WHAT COUNTS AS THE PERSON'S OWN RATING ──────────────────────────────────
 *
 * QF29's rule from CommandCenterService::evidenceQuality(): the source says so (self, self_assessment) OR the person who gave it is the person it is about (the HR rating panel
 * writes source 'manual' with assessor = the person). ONE DIFFERENCE, found in the data on 5 Dec: a quiz result (source lms_quiz) is a test, which GAP1 keeps as verified evidence,
 * but QuizScoringService stores the learner who triggered the scoring as `assessor_id` - 4 live tenant-6 rows - so under QF29's rule a passed quiz would read as self-reported.
 * TEST_SOURCES lists the sources that are never "self" whatever the assessor column says.
 *
 * ── HOW OLD IS OLD ──────────────────────────────────────────────────────────
 *
 * In whole CALENDAR days, from the date of the newest rating to today: a rating given exactly N days ago is not stale, one given N + 1 days ago is. (Calendar days, not 24-hour
 * blocks, so "180 days" means what a person counting on a calendar would count.)
 */
final class EngineRules
{
    public const MET = 'met';
    public const GAP = 'gap';
    public const UNMEASURED = 'unmeasured';
    public const NO_TARGET = 'no_target';
    public const UNVERIFIED = 'unverified';
    public const STALE = 'stale';

    /** Sources whose rating is the person's own claim whatever the assessor column holds. */
    public const SELF_SOURCES = ['self', 'self_assessment'];

    /** Sources that are a test result, never "self" even when the learner is the stored assessor. */
    public const TEST_SOURCES = ['lms_quiz'];

    /** All switches off: the engine as it has always been. */
    public static function off(): array
    {
        return EngineSwitches::DEFAULTS;
    }

    /** Is any switch on? (When none is, nothing in this class may change an answer.) */
    public static function anyOn(array $switches): bool
    {
        return !empty($switches[EngineSwitches::NO_TARGET])
            || !empty($switches[EngineSwitches::SELF_RATING])
            || (int) ($switches[EngineSwitches::STALE_DAYS] ?? 0) > 0;
    }

    /** Today's date in the application's timezone ('Y-m-d'). One place, so a test can freeze it with Carbon::setTestNow. */
    public static function today(): string
    {
        return now()->toDateString();
    }

    /** The QF29 rule, in PHP (the same words as the SQL in CommandCenterService::evidenceQuality, plus the test-source exception above). */
    public static function isSelfRating(?string $source, $assessorId, int $userId): bool
    {
        $source = $source === null ? '' : strtolower(trim($source));

        if (in_array($source, self::SELF_SOURCES, true)) {
            return true;
        }
        if (in_array($source, self::TEST_SOURCES, true)) {
            return false;
        }

        return $assessorId !== null && $assessorId !== '' && (int) $assessorId === $userId;
    }

    /** Whole calendar days from the date of $ratedAt to $today (0 when it is today or in the future); null when there is no rating. */
    public static function ageInDays(?string $ratedAt, string $today): ?int
    {
        if ($ratedAt === null || strlen($ratedAt) < 10) {
            return null;
        }

        $utc = new DateTimeZone('UTC');
        $from = new DateTimeImmutable(substr($ratedAt, 0, 10) . ' 00:00:00', $utc);
        $to = new DateTimeImmutable(substr($today, 0, 10) . ' 00:00:00', $utc);
        $diff = $from->diff($to);

        return $diff->invert === 1 ? 0 : (int) $diff->days;
    }

    /** More than $days whole days old? $days <= 0 means "never goes stale". */
    public static function isStale(?string $newestRatedAt, int $days, string $today): bool
    {
        if ($days <= 0) {
            return false;
        }

        $age = self::ageInDays($newestRatedAt, $today);

        return $age !== null && $age > $days;
    }

    /**
     * Why a measured reading cannot be called met or gap yet: 'unverified' (switch on and only the person's own ratings), 'stale' (switch on and too old), or null.
     * unverified wins over stale (see the class comment).
     *
     * DEC23 (the owner, 5 Dec evening): "a self-rating can raise a flag but can never clear a requirement". $reading is what the reading says on its own (todaysState: met or gap).
     * A self-rated reading that would PASS is unverified; one that falls SHORT stays a gap (it is then still subject to the window below: an old shortfall is stale, DEC24). A caller
     * that does not say what the reading is ($reading null) gets the original rule - every self-only reading is unverified - which only the pure tests use.
     */
    public static function unreliable(bool $selfOnly, ?string $newestRatedAt, array $switches, string $today, ?string $reading = null): ?string
    {
        if ($selfOnly && !empty($switches[EngineSwitches::SELF_RATING]) && $reading !== self::GAP) {
            return self::UNVERIFIED;
        }
        if (self::isStale($newestRatedAt, (int) ($switches[EngineSwitches::STALE_DAYS] ?? 0), $today)) {
            return self::STALE;
        }

        return null;
    }

    /** What the engine has always said: unmeasured / met / gap, a missing target counting as 0. */
    public static function todaysState(?int $required, ?float $level): string
    {
        if ($level === null) {
            return self::UNMEASURED;
        }

        return $level >= (float) ($required ?? 0) ? self::MET : self::GAP;
    }

    /**
     * The state of one requirement for one person.
     *
     * @param ?int   $required        the role's target level (NULL or 0 = no target)
     * @param ?float $level           the ProficiencyService roll-up (null = nothing measured)
     * @param bool   $selfOnly        something is rated and every rating behind the level is the person's own
     * @param ?string $newestRatedAt  when the newest rating behind the level was given (null = none)
     * @param array  $switches        EngineSwitches values (an empty array = every switch off)
     */
    public static function classify(?int $required, ?float $level, bool $selfOnly, ?string $newestRatedAt, array $switches, string $today): string
    {
        if (!empty($switches[EngineSwitches::NO_TARGET]) && ($required === null || $required <= 0)) {
            return self::NO_TARGET;
        }
        if ($level === null) {
            return self::UNMEASURED;
        }

        $reading = self::todaysState($required, $level);

        return self::unreliable($selfOnly, $newestRatedAt, $switches, $today, $reading) ?? $reading;
    }
}
