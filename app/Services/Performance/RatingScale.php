<?php

namespace App\Services\Performance;

use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

/**
 * THE READER of Master Setup > Performance rating scale (`performance.rating_scale`): how many points a NEW review cycle is rated on, and the five words a rating is called whatever
 * the number of points.
 *
 * The owner's answer of 22 Dec 2026 (`02-DECISIONS-GUJARATI.md` D19): every review cycle chooses its own scale of 3 to 10 points (`performance_cycle.rating_scale_max`), and a review that was
 * already made keeps the scale it was made on. So there are two different questions and each has its own answer here:
 *   - `defaultPoints`  what a cycle that was made WITHOUT choosing a scale gets (the organisation's setting, one lookup through the Master Setup `Resolver`); the cycle then keeps its own
 *     number for ever, and the organisation changing its default later never moves a cycle that exists;
 *   - `labelFor` / `bandOf` / `bandFor`  the words of a rating on a given scale (a pure function: the scale comes in as an argument, so a review on a 10-point cycle is never worded by
 *     the organisation's default of today).
 * The cycle form's default (`PerformanceOverviewController::filters`), a cycle made without a scale (`PerformanceCycleController::store`) and the preview of the screen all ask HERE.
 *
 * The five words are fixed (a level's words are slice 2 of the same idea). A rating is first rounded to a whole point (a half rounds up) and held to 1 to the scale's points, as it always
 * was. On the default 5-point scale that point IS the word (exactly as it always was); on any other scale the whole point is mapped to a word by the end-preserving straight line
 * `word = 1 + round((point - 1) * 4 / (points - 1))` (a half rounds up), so point 1 is always "Below Expectations" and the top point is always "Outstanding": on 3 points they are
 * Below Expectations, Meets, Outstanding; on 10 points 1 and 2 are Below Expectations, 5 and 6 are Meets, 9 and 10 are Outstanding.
 *
 * Until an organisation saves a version the answer is the DEFAULT of 5 points, which is exactly what the code did before this area existed. A host that has not made the policy table
 * yet gives the same answer (a missing table is recognised, any other database error is not hidden), so a cycle can always be made.
 */
final class RatingScale
{
    public const AREA = 'performance.rating_scale';

    /** What a cycle is rated on until an organisation says otherwise: the five points the cycle form always offered first. */
    public const DEFAULT_POINTS = 5;

    public const MIN_POINTS = 3;

    public const MAX_POINTS = 10;

    /** The `source` of an answer that came from no saved policy at all. */
    public const SOURCE_DEFAULT = 'default';

    /** The five words, from the top. A rating on any scale is called one of these. */
    public const WORDS = [5 => 'Outstanding', 4 => 'Exceeds', 3 => 'Meets', 2 => 'Needs Improvement', 1 => 'Below Expectations'];

    public function __construct(private readonly ?Resolver $resolver = null)
    {
    }

    /** @return array{points: int, source: string} what applies when nothing has been saved */
    public static function defaults(): array
    {
        return ['points' => self::DEFAULT_POINTS, 'source' => self::SOURCE_DEFAULT];
    }

    /** A whole number of points from 3 to 10 (typed-in text is read), or null. A bool, an empty box and a number with a fraction are null. */
    public static function points(mixed $v): ?int
    {
        if (is_string($v)) {
            $v = trim($v);
        }
        if (is_bool($v) || $v === null || $v === '' || ! is_numeric($v) || (float) $v != (int) (float) $v) {
            return null;
        }
        $n = (int) (float) $v;

        return $n >= self::MIN_POINTS && $n <= self::MAX_POINTS ? $n : null;
    }

    /** The points a cycle really is rated on: its own stored number, or the default 5 when the stored number is missing or not a scale (a hand-edited row can never stop a review). */
    public static function scaleOf(mixed $stored): int
    {
        return self::points($stored) ?? self::DEFAULT_POINTS;
    }

    /**
     * The position on the five-word scale a rating falls in. The rating is rounded to a whole point first (a half rounds up). On the default 5 points that point is the band and it is NOT
     * held to 1 to 5 (today's count of a rating band); on any other scale the point is held to 1 to `$points` and mapped by the end-preserving line (see the class note), always 1 to 5.
     */
    public static function bandOf(float $rating, int $points = self::DEFAULT_POINTS): int
    {
        $whole = (int) round($rating);

        if ($points === self::DEFAULT_POINTS) {
            return $whole;
        }

        return self::wordOf(max(1, min($points, $whole)), $points);
    }

    /**
     * The word band (1 to 5) of a WHOLE point from 1 to `$points`: `1 + round((point - 1) * 4 / (points - 1))`, a half rounding up. Worked in whole numbers (a half-up rounding of
     * a / b is `intdiv(2a + b, 2b)`), so there is no floating point to push a point that sits exactly on a half into the wrong word.
     */
    private static function wordOf(int $point, int $points): int
    {
        return 1 + intdiv(8 * ($point - 1) + ($points - 1), 2 * ($points - 1));
    }

    /**
     * The ratings that fall in a word band on a scale of `$points`, as `[from, to]`: `from` is where the band starts (a rating of `from` or more) and `to` where the next one starts (a
     * rating below `to`), either is null when the band has no limit on that side (the lowest band starts at 0, the highest has no top). Null when no whole point of that scale is
     * called that word (on 3 points nobody is "Needs Improvement" or "Exceeds"). Made from the same mapping a label uses, a half rounding up, so a count of reviews by band and the
     * label shown on each review can never disagree.
     *
     * @return array{0: ?float, 1: ?float}|null
     */
    public static function ratingRange(int $band, int $points): ?array
    {
        $wholes = [];
        for ($point = 1; $point <= $points; $point++) {
            if (self::wordOf($point, $points) === $band) {
                $wholes[] = $point;
            }
        }
        if ($wholes === []) {
            return null;
        }

        return [min($wholes) === 1 ? null : min($wholes) - 0.5, max($wholes) === $points ? null : max($wholes) + 0.5];
    }

    /**
     * The rating from which someone counts as a top performer on a scale of `$points`: the same straight line as the words, from the 4 of 5 the team comparison always used (4 on 5
     * points, 7.75 on 10).
     */
    public static function topFrom(int $points): int|float
    {
        return 1 + 3 * ($points - 1) / 4;
    }

    /** The rating below which someone counts as a low performer: the 2.5 of 5 the team comparison always used, on the same straight line (2.5 on 5 points, 4.375 on 10). */
    public static function lowBelow(int $points): int|float
    {
        return 1 + 1.5 * ($points - 1) / 4;
    }

    /** The word band of a rating, always 1 to 5 (a stored rating above its scale, which older cycles could be given, is called the top word). */
    public static function bandFor(float $rating, int $points = self::DEFAULT_POINTS): int
    {
        return max(1, min(5, self::bandOf($rating, $points)));
    }

    /** "4 - Exceeds": the label a rating is shown with (one decimal only when the rating is not a whole number); null for no rating. */
    public static function labelFor(?float $rating, int $points = self::DEFAULT_POINTS): ?string
    {
        if ($rating === null) {
            return null;
        }

        $display = floor($rating) == $rating ? (string) (int) $rating : number_format($rating, 1);

        return $display . ' - ' . self::WORDS[self::bandFor($rating, $points)];
    }

    /** The sentence a rating above (or below) its cycle's scale is refused with. */
    public static function refusal(int $points): string
    {
        return 'A rating on this cycle is from 0 to ' . $points . '.';
    }

    /**
     * The points a new cycle gets when it is made without choosing a scale, for an organisation on a day (today, in the organisation's own timezone, unless a day is given).
     *
     * The number is re-checked on the way out: a stored version that was hand-edited into something impossible (2 points, 12, text) falls back to the default, so a bad row can never
     * stop a cycle from being made.
     *
     * @return array{points: int, source: string}  `source` is `organisation`, or `default` when no version applies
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

            return $version === null ? self::defaults() : ['points' => self::points($version->payload['default_points'] ?? null) ?? self::DEFAULT_POINTS, 'source' => Scope::ORGANISATION];
        } catch (QueryException $e) {
            // A host that has not made the policy table yet (a migration that never ran) has no policy: the default. Any other database error is a real error and is not hidden here.
            if (self::isMissingTable($e)) {
                return self::defaults();
            }

            throw $e;
        }
    }

    /** What a new review cycle is rated on when its maker does not choose. */
    public function defaultPoints(int $tenant): int
    {
        return $this->for($tenant)['points'];
    }

    /** "The table is not there": MySQL / MariaDB SQLSTATE 42S02 (error 1146), sqlite "no such table". */
    private static function isMissingTable(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? '') === '42S02' || (int) ($e->errorInfo[1] ?? 0) === 1146 || str_contains($e->getMessage(), 'no such table');
    }
}
