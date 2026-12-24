<?php

namespace App\Services\Competency;

use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * THE READER of Master Setup > Capability scale and scoring (`capability.scale`): how a test score becomes a level from 1 to 5, and how many scored questions an item needs before a
 * level is proposed at all.
 *
 * The scale itself is FIXED at five levels (the owner's decision of 22 Dec 2026): an organisation chooses where the levels START, never how many there are. Level 1 is everything below
 * the start of level 2, so only levels 5, 4, 3 and 2 have a number of their own. Everything that turns a percent into a level or asks "enough questions?" asks HERE, so the screen's
 * preview and the modules can never disagree:
 *   - `ratingFor`  a percent -> a level 1 to 5 (a pure function: the bands come in as an argument, so `EvidenceRules` can stay pure);
 *   - `for`        the bands and the minimum that apply to an organisation (one lookup through the Master Setup `Resolver`), with `bands` and `minQuestions` as the short forms.
 * `AssessmentScoringService` (proposals, the screens' published bands), `QuizScoringService` (the per-item level and the course statistic) and `EvidenceRules` (the band behind an
 * automatic level) all read it.
 *
 * Until an organisation saves a version the answer is the DEFAULTS, which are exactly what the code did before this area existed: 90 / 75 / 60 / 40 percent and 2 scored questions.
 * A host that has not made the policy table yet gives the same answer (a missing table is recognised, any other database error is not hidden), so scoring never fails because Master
 * Setup is not there. Not per department: the question is asked of the organisation's own version only. The level WORDS are not here (they are `ProficiencyWords`', read from the Levels
 * screen's own rows); neither is the automatic cap of 4 (`EvidenceSettings::HARD_CAP`), which stays fixed.
 */
final class CapabilityScale
{
    public const AREA = 'capability.scale';

    /** Where each level starts, in percent correct. Today's scale: 90 / 75 / 60 / 40 (level 1 is everything below the last). */
    public const DEFAULT_BANDS = [5 => 90.0, 4 => 75.0, 3 => 60.0, 2 => 40.0];

    /** One question is a coin toss, not a measurement: an item needs at least this many SCORED questions before a level is proposed. */
    public const DEFAULT_MIN_QUESTIONS = 2;

    public const MAX_MIN_QUESTIONS = 10;

    /** The `source` of an answer that came from no saved policy at all. */
    public const SOURCE_DEFAULT = 'default';

    /** The level at the bottom of the scale: there is no start for it, it is everything below level 2. */
    public const LOWEST_LEVEL = 1;

    public function __construct(private readonly ?Resolver $resolver = null)
    {
    }

    /** @return array{bands: array<int, float>, min_questions: int, source: string} what applies when nothing has been saved */
    public static function defaults(): array
    {
        return ['bands' => self::DEFAULT_BANDS, 'min_questions' => self::DEFAULT_MIN_QUESTIONS, 'source' => self::SOURCE_DEFAULT];
    }

    /**
     * The level a percent falls in: the highest level whose start it reaches, else level 1. A percent exactly ON a start belongs to that level (90 is level 5 when level 5 starts at 90).
     *
     * @param  array<int|string, int|float>  $bands  level (5 to 2) => the percent where it starts; a level 1 entry, if one is given, is just the floor
     */
    public static function ratingFor(float $percent, array $bands): int
    {
        krsort($bands);
        foreach ($bands as $level => $from) {
            if ($percent >= (float) $from) {
                return (int) $level;
            }
        }

        return self::LOWEST_LEVEL;
    }

    /**
     * A percent for the start of a level: a number from 1 to 100 in steps of one half (82.5 is fine, 82.25 is not). Anything else, a bool and an empty box included, is null.
     * Typed-in text is read (" 82.5 ").
     */
    public static function percent(mixed $v): ?float
    {
        if (is_string($v)) {
            $v = trim($v);
        }
        if (is_bool($v) || $v === null || $v === '' || ! is_numeric($v)) {
            return null;
        }
        $n = (float) $v;

        return $n >= 1 && $n <= 100 && fmod($n * 2, 1.0) === 0.0 ? $n : null;
    }

    /** A whole number of scored questions from 1 to `MAX_MIN_QUESTIONS`, or null. */
    public static function questions(mixed $v): ?int
    {
        if (is_string($v)) {
            $v = trim($v);
        }
        if (is_bool($v) || $v === null || $v === '' || ! is_numeric($v) || (float) $v != (int) (float) $v) {
            return null;
        }
        $n = (int) (float) $v;

        return $n >= 1 && $n <= self::MAX_MIN_QUESTIONS ? $n : null;
    }

    /**
     * The bands and the minimum that apply to an organisation on a day (today, in the organisation's own timezone, unless a day is given).
     *
     * The numbers are re-checked on the way out: a stored version that was hand-edited into something impossible (a percent out of range, bands that do not go strictly down from
     * level 5 to level 2, a minimum of 0) falls back to the default for that part, so a bad row can never stop a test from being marked. The bands are taken as a SET: one bad
     * percent makes all four fall back, because three of one scale and one of another would be a scale nobody chose.
     *
     * @return array{bands: array<int, float>, min_questions: int, source: string}  `source` is `organisation`, or `default` when no version applies
     */
    public function for(int $tenant, ?string $onDate = null): array
    {
        if ($onDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $onDate) !== 1) {
            throw new InvalidArgumentException('"' . $onDate . '" is not a date written as year-month-day.');
        }
        if ($tenant <= 0) {
            return self::defaults();
        }

        try {
            $resolver = $this->resolver ?? app(Resolver::class);
            $version = $resolver->organisationDefault($tenant, self::AREA, $onDate ?? TenantClock::today($tenant));

            return $version === null ? self::defaults() : self::from($version->payload ?? []);
        } catch (QueryException $e) {
            // A host that has not made the policy table yet (a migration that never ran) has no policy: the defaults. Any other database error is a real error and is not hidden here.
            if (self::isMissingTable($e)) {
                return self::defaults();
            }

            throw $e;
        }
    }

    /** @return array<int, float> level (5 to 2) => the percent where it starts */
    public function bands(int $tenant): array
    {
        return $this->for($tenant)['bands'];
    }

    public function minQuestions(int $tenant): int
    {
        return $this->for($tenant)['min_questions'];
    }

    /**
     * `bands` as stored (levels 5 to 2, each a percent), or null when they are not a scale: a level missing or a percent not valid, or a level that does not start strictly below
     * the one above it. The area uses it to say whether what it was given can be saved; `for` to decide whether what was stored can be trusted.
     *
     * @return array<int, float>|null
     */
    public static function cleanBands(mixed $bands): ?array
    {
        if (! is_array($bands)) {
            return null;
        }

        $clean = [];
        foreach (array_keys(self::DEFAULT_BANDS) as $level) {
            $from = self::percent($bands[$level] ?? null);
            if ($from === null || ($clean !== [] && $from >= end($clean))) {
                return null;
            }
            $clean[$level] = $from;
        }

        return count($bands) === count($clean) ? $clean : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{bands: array<int, float>, min_questions: int, source: string}
     */
    private static function from(array $payload): array
    {
        return [
            'bands' => self::cleanBands($payload['bands'] ?? null) ?? self::DEFAULT_BANDS,
            'min_questions' => self::questions($payload['min_questions'] ?? null) ?? self::DEFAULT_MIN_QUESTIONS,
            'source' => Scope::ORGANISATION,
        ];
    }

    /** "The table is not there": MySQL / MariaDB SQLSTATE 42S02 (error 1146), sqlite "no such table". */
    private static function isMissingTable(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? '') === '42S02' || (int) ($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), 'no such table');
    }
}
