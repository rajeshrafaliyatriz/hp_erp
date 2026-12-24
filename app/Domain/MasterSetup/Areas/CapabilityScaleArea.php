<?php

namespace App\Domain\MasterSetup\Areas;

use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Http\Controllers\Api\Competency\AiAssessmentController;
use App\Http\Controllers\Api\Competency\AssessmentReviewController;
use App\Services\Competency\AssessmentScoringService;
use App\Services\Competency\CapabilityScale;
use App\Services\Competency\EvidenceRules;
use App\Services\Competency\ProficiencyWords;
use App\Services\Lms\CourseQuizGenerator;
use App\Services\Lms\QuizScoringService;

/**
 * Capability > Capability scale and scoring: how a test score becomes a level from 1 to 5.
 *
 * The owner's answer of 22 Dec 2026 (`02-DECISIONS-GUJARATI.md` D18): the scale is FIXED at five levels; an organisation may move where levels 2 to 5 start (level 1 is everything below
 * level 2) and how many scored questions an item needs before a level is proposed, never the number of levels. The level WORDS are not set here: they have one editor, the Levels
 * screen of Frameworks and requirements, and this area only NAMES each level with the organisation's own word in its sentences (`ProficiencyWords`, which every other screen asks too).
 * Not an area with an on / off (`liveState` stays null) and not per department: a saved version applies from its effective day to the whole
 * organisation, and before any version the defaults apply (`CapabilityScale::defaults`: 90 / 75 / 60 / 40 percent and 2 questions, exactly what the code did before).
 *
 * Five settings, each with the code that obeys it (named in `settings()`; until those exist the area is invisible). Every one is read through `CapabilityScale`, which the preview
 * below also uses, so what the screen shows is what the modules do:
 *   - `bands.5` to `bands.2`: a test result becomes a proposed level (`AssessmentScoringService::ratingFor`, `::finalise`), a quiz result becomes a per-item level (`QuizScoringService::
 *     proposeRatings`, levels 4 to 2 only: an automatic level never reaches 5) and the course statistic (`::recordEffectiveness`), the band behind an automatic level
 *     (`EvidenceRules::scoreBand`), and the bands are shown to the person reading a result or a proposal (`AiAssessmentController::myResult`, `AssessmentReviewController::proposals`,
 *     `CourseQuizGenerator::bands`);
 *   - `min_questions`: an item with fewer scored questions gets no proposed level (`AssessmentScoringService::finalise`, `::autoApplyEligible`, `EvidenceRules::forAssessment`,
 *     `QuizScoringService::proposeRatings`), and a test that asks fewer questions of an item is refused when it is written (`AiAssessmentController::author`).
 */
final class CapabilityScaleArea extends Area
{
    public const KEY = CapabilityScale::AREA;

    /** The percents the preview tries, one in each level of the default scale. */
    public const EXAMPLE_PERCENTS = [95, 80, 65, 45, 20];

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'competency';
    }

    public function title(): string
    {
        return 'Capability scale and scoring';
    }

    public function purpose(): string
    {
        return 'How a test score becomes a level from 1 to 5.';
    }

    /** A score band is not per department: the organisation has one scale. */
    public function scopes(): array
    {
        return [Scope::ORGANISATION];
    }

    public function settings(): array
    {
        $scoring = AssessmentScoringService::class;
        $quiz = QuizScoringService::class;
        $bandReaders = [
            CapabilityScale::class . '::ratingFor',
            $scoring . '::ratingFor',
            $scoring . '::finalise',
            $quiz . '::proposeRatings',
            $quiz . '::recordEffectiveness',
            EvidenceRules::class . '::scoreBand',
            AiAssessmentController::class . '::myResult',
            AssessmentReviewController::class . '::proposals',
            CourseQuizGenerator::class . '::bands',
        ];

        $settings = [];
        foreach (CapabilityScale::DEFAULT_BANDS as $level => $from) {
            // A quiz never writes level 5 (an automatic level stops at `EvidenceSettings::HARD_CAP`, 4), so where level 5 starts changes nothing a quiz result does: it is not a reader of that setting.
            $readers = $level === 5 ? array_values(array_diff($bandReaders, [$quiz . '::proposeRatings'])) : $bandReaders;
            $settings[] = new SettingDef(
                'bands.' . $level, 'Level ' . $level . ' starts at', 'number', $readers,
                'percent', 1, 100, $from, [], 'A score at or above this percent is level ' . $level . '.',
            );
        }

        $settings[] = new SettingDef(
            'min_questions', 'Scored questions needed before a level is proposed', 'whole',
            [
                CapabilityScale::class . '::minQuestions',
                $scoring . '::finalise',
                $scoring . '::autoApplyEligible',
                EvidenceRules::class . '::forAssessment',
                $quiz . '::proposeRatings',
                AiAssessmentController::class . '::author',
                AssessmentReviewController::class . '::proposals',
            ],
            'questions', 1, CapabilityScale::MAX_MIN_QUESTIONS, CapabilityScale::DEFAULT_MIN_QUESTIONS,
        );

        return $settings;
    }

    // ── cleaning and checking ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * `{bands: {"5": percent, "4": percent, "3": percent, "2": percent}, min_questions: 1..10}` and nothing else. Each percent is a number from 1 to 100 (halves are fine) and they must go
     * strictly down from level 5 to level 2: a level that starts at or above the one above it could never be reached. Every box must be filled in; an empty one is a mistake, not a default.
     */
    public function normalise(int $tenant, array $payload): array
    {
        $errors = [];

        foreach (array_diff(array_keys($payload), ['bands', 'min_questions']) as $extra) {
            $errors[(string) $extra] = 'This is not a setting of the capability scale.';
        }

        $given = $payload['bands'] ?? null;
        $given = is_array($given) ? $given : [];
        foreach (array_diff(array_map('strval', array_keys($given)), array_map('strval', array_keys(CapabilityScale::DEFAULT_BANDS))) as $extra) {
            $errors['bands.' . $extra] = 'Only Levels 2 to 5 start at a percent: Level 1 is everything below Level 2.';
        }

        // each level is compared with the nearest level above it that was filled in properly, so one wrong box does not hide a second mistake below it
        $bands = [];
        $aboveLevel = null;
        foreach (array_keys(CapabilityScale::DEFAULT_BANDS) as $level) {
            $from = CapabilityScale::percent($given[$level] ?? null);
            if ($from === null) {
                $errors['bands.' . $level] = 'Enter the percent where Level ' . $level . ' starts, a number from 1 to 100 (halves are fine, like 82.5).';
            } elseif ($aboveLevel !== null && $from >= $bands[$aboveLevel]) {
                $errors['bands.' . $level] = 'Level ' . $level . ' must start below Level ' . $aboveLevel . ' (' . self::pct($bands[$aboveLevel]) . '%).';
            } else {
                $bands[$level] = $from;
                $aboveLevel = $level;
            }
        }

        $questions = CapabilityScale::questions($payload['min_questions'] ?? null);
        if ($questions === null) {
            $errors['min_questions'] = 'Enter the number of scored questions, a whole number from 1 to ' . CapabilityScale::MAX_MIN_QUESTIONS . '.';
        }

        if ($errors !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', $errors);
        }

        return ['bands' => $bands, 'min_questions' => $questions];
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function sentences(int $tenant, array $payload): array
    {
        $bands = self::bandsOf($payload);
        $questions = (int) ($payload['min_questions'] ?? CapabilityScale::DEFAULT_MIN_QUESTIONS);
        // each level is named with the organisation's own word for it (the Levels screen sets it; the default set until it rewords one), asked once for all five
        $words = app(ProficiencyWords::class)->words($tenant);

        $levels = [];
        foreach ($bands as $level => $from) {
            $levels[] = 'A score of ' . self::pct($from) . '% or more is level ' . $level . ' (' . $words[$level] . ').';
        }
        $levels[] = 'A score below ' . self::pct($bands[2]) . '% is level ' . CapabilityScale::LOWEST_LEVEL . ' (' . $words[CapabilityScale::LOWEST_LEVEL] . ').';

        $minimum = 'A level is proposed only when at least ' . $questions . ' scored ' . ($questions === 1 ? 'question was' : 'questions were') . ' marked.';

        return [
            ['key' => 'bands', 'label' => 'Score to level', 'sentence' => implode(' ', $levels), 'short' => implode(' ', array_slice($levels, 0, 2))],
            ['key' => 'minimum', 'label' => 'Questions needed', 'sentence' => $minimum, 'short' => $minimum],
        ];
    }

    /**
     * What this scale does, worked out by the SAME function the modules use (`CapabilityScale::ratingFor`, which `AssessmentScoringService::ratingFor` and `EvidenceRules::scoreBand`
     * both call). The scale is the organisation's, not a person's: nobody is named, `typical` is always true and `person` null (the screen sends today as `as_of`).
     *
     * `bands` lists the five levels from the top: `from` is where the level starts (level 1 from 0) and `to` is where the next level up starts, so level 4 on 75 / 90 covers 75 up to but
     * not including 90; level 5 runs to 100. `examples` are the levels of 95, 80, 65, 45 and 20 percent under THIS scale.
     *
     * @param  array<string, mixed>  $payload  clean
     * @param  array<string, mixed>  $subject  `user_id` (ignored), `as_of`
     * @return array<string, mixed>
     */
    public function preview(int $tenant, array $payload, array $subject): array
    {
        $asOf = is_string($subject['as_of'] ?? null) && self::isDay($subject['as_of']) ? $subject['as_of'] : TenantClock::today($tenant);
        $bands = self::bandsOf($payload);

        $ranges = [];
        $to = 100.0;
        foreach ($bands + [CapabilityScale::LOWEST_LEVEL => 0.0] as $level => $from) {
            $ranges[] = ['level' => $level, 'from' => $from, 'to' => $to];
            $to = $from;
        }

        return [
            'as_of' => $asOf,
            'typical' => true,
            'person' => null,
            'bands' => $ranges,
            'examples' => array_map(static fn (int $percent): array => ['percent' => $percent, 'level' => CapabilityScale::ratingFor((float) $percent, $bands)], self::EXAMPLE_PERCENTS),
            'min_questions' => (int) ($payload['min_questions'] ?? CapabilityScale::DEFAULT_MIN_QUESTIONS),
        ];
    }

    // ── pickers served to the screen ───────────────────────────────────────────────────────────────────────────────────────────────

    /** Nothing to pick: the scale is the organisation's own. Every list is empty so the screen's one `AreaPickers` shape holds for every area. */
    public function pickers(int $tenant): array
    {
        return ['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false];
    }

    // ── small helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The four starts of a clean (or stored) payload, falling back to today's scale where the payload has none, so a sentence or a preview can always be made.
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, float>
     */
    private static function bandsOf(array $payload): array
    {
        return CapabilityScale::cleanBands($payload['bands'] ?? null) ?? CapabilityScale::DEFAULT_BANDS;
    }

    private static function isDay(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }

    /** "90" and "82.5": a percent as a person writes it. */
    private static function pct(float $percent): string
    {
        return rtrim(rtrim(number_format($percent, 1, '.', ''), '0'), '.');
    }
}
