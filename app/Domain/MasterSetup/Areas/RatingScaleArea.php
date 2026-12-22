<?php

namespace App\Domain\MasterSetup\Areas;

use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Http\Controllers\Api\Performance\PerformanceCycleController;
use App\Http\Controllers\Api\Performance\PerformanceOverviewController;
use App\Services\Performance\RatingScale;

/**
 * Talent > Performance rating scale: how many points a NEW review cycle is rated on.
 *
 * The owner's answer of 22 Dec 2026 (`02-DECISIONS-GUJARATI.md` D19): every review cycle chooses its own scale of 3 to 10 points (what the cycle form already offered) and a review that was
 * already made keeps the scale it was made on. So this area is only the organisation's DEFAULT for a cycle that is made without choosing: it never changes a cycle that exists. Not an
 * area with an on / off (`liveState` stays null) and not per department: a saved version applies from its effective day to the whole organisation, and before any version the default
 * of 5 points applies (`RatingScale::defaults`, exactly what the code did before).
 *
 * One setting, with the code that obeys it (named in `settings()`; until those exist the area is invisible), read through `RatingScale`, which the preview below also uses:
 *   - `default_points`: a cycle created without a scale gets it (`PerformanceCycleController::store`), and the cycle form is told it to start from
 *     (`PerformanceOverviewController::filters`, the field `default_rating_scale_max`).
 * The words of a rating (`RatingScale::labelFor`) and the highest rating a review may be given (the cycle's own scale) are NOT settings of this area: they follow the cycle.
 */
final class RatingScaleArea extends Area
{
    public const KEY = RatingScale::AREA;

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'talent';
    }

    public function title(): string
    {
        return 'Performance rating scale';
    }

    public function purpose(): string
    {
        return 'How many points a new review cycle is rated on.';
    }

    /** A scale is not per department: the organisation has one default. */
    public function scopes(): array
    {
        return [Scope::ORGANISATION];
    }

    public function settings(): array
    {
        return [
            new SettingDef(
                'default_points', 'Points on a new review cycle\'s rating scale', 'whole',
                [
                    RatingScale::class . '::defaultPoints',
                    PerformanceCycleController::class . '::store',
                    PerformanceOverviewController::class . '::filters',
                ],
                'points', RatingScale::MIN_POINTS, RatingScale::MAX_POINTS, RatingScale::DEFAULT_POINTS, [], 'Each cycle can still choose its own.',
            ),
        ];
    }

    // ── cleaning and checking ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /** `{default_points: 3..10}` and nothing else. The box must be filled in: an empty one is a mistake, not "5". */
    public function normalise(int $tenant, array $payload): array
    {
        $errors = [];

        foreach (array_diff(array_keys($payload), ['default_points']) as $extra) {
            $errors[(string) $extra] = 'This is not a setting of the performance rating scale.';
        }

        $points = RatingScale::points($payload['default_points'] ?? null);
        if ($points === null) {
            $errors['default_points'] = 'Enter the points of the rating scale, a whole number from ' . RatingScale::MIN_POINTS . ' to ' . RatingScale::MAX_POINTS . '.';
        }

        if ($errors !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', $errors);
        }

        return ['default_points' => $points];
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function sentences(int $tenant, array $payload): array
    {
        $points = self::pointsOf($payload);

        $default = 'A new review cycle is rated on ' . $points . ' points.';
        $own = 'Each cycle can still choose its own.';

        return [
            ['key' => 'default', 'label' => 'New review cycles', 'sentence' => $default, 'short' => $default],
            ['key' => 'own', 'label' => 'Each cycle', 'sentence' => $own, 'short' => $own],
        ];
    }

    /**
     * What this default does, worked out by the SAME function the modules use (`RatingScale::labelFor`, which `ResolvesPerformanceContext::ratingLabel` calls for every rating
     * a review screen shows). The scale is the organisation's, not a person's: nobody is named, `typical` is always true and `person` null (the screen sends today as `as_of`).
     *
     * `examples` are the middle and the top rating of a cycle on THIS many points, each with the words the Performance screens call it.
     *
     * @param  array<string, mixed>  $payload  clean
     * @param  array<string, mixed>  $subject  `user_id` (ignored), `as_of`
     * @return array<string, mixed>
     */
    public function preview(int $tenant, array $payload, array $subject): array
    {
        $asOf = is_string($subject['as_of'] ?? null) && self::isDay($subject['as_of']) ? $subject['as_of'] : TenantClock::today($tenant);
        $points = self::pointsOf($payload);

        return [
            'as_of' => $asOf,
            'typical' => true,
            'person' => null,
            'points' => $points,
            'examples' => array_map(
                static fn (int $rating): array => ['rating' => $rating, 'label' => RatingScale::labelFor((float) $rating, $points)],
                [(int) ceil($points / 2), $points],
            ),
        ];
    }

    // ── pickers served to the screen ───────────────────────────────────────────────────────────────────────────────────────────────

    /** Nothing to pick: the default is the organisation's own. Every list is empty so the screen's one `AreaPickers` shape holds for every area. */
    public function pickers(int $tenant): array
    {
        return ['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false];
    }

    // ── small helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The points of a clean (or stored) payload, falling back to today's 5 where the payload has none, so a sentence or a preview can always be made.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function pointsOf(array $payload): int
    {
        return RatingScale::points($payload['default_points'] ?? null) ?? RatingScale::DEFAULT_POINTS;
    }

    private static function isDay(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }
}
