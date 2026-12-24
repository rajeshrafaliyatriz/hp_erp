<?php

namespace App\Domain\MasterSetup\Areas;

use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Http\Controllers\Api\TalentDashboardController;
use App\Http\Controllers\talent\HiringStagesController;
use App\Http\Controllers\talent\TalentAcquisition\CandidateDropoffController;
use App\Http\Controllers\talent\talent_jobapplicationcontroller;
use App\Services\Dashboard\HrDashboardService;
use App\Services\Talent\ApplicationTrackingService;
use App\Services\Talent\HiringStages;

/**
 * Talent > Hiring stages: the words recruiters and reports use for each step of hiring.
 *
 * The owner's answer of 22 Dec 2026 (`02-DECISIONS-GUJARATI.md` D21): ONE standard list for every organisation, Applied, Screened, Assessment, Interview, Offer, Hired, Rejected. What each
 * stage MEANS and the order are fixed (`HiringStages::STATUS_STAGE`: which stored status is in which stage, the same for the board, the reports and the dashboards); an organisation may
 * rename the WORDS and nothing else. Not an area with an on / off (`liveState` stays null) and not per department: a saved version applies from its effective day to the whole organisation,
 * and before any version the owner's seven words apply (`HiringStages::DEFAULT_LABELS`). A stage with no word of its own simply keeps its standard word, so a payload names only the stages
 * it renames.
 *
 * Seven settings, one for each stage's word, each with the code that shows that word (named in `settings()`; until those exist the area is invisible). Every one is read through
 * `HiringStages`, which the preview below also uses, so what the screen shows is what the modules say:
 *   - on the Recruitment screen: `GET /api/talent/hiring-stages` (`HiringStagesController::index`) and the application list's `options.stages` (`talent_jobapplicationcontroller::index`),
 *     which the board draws its columns and counts from;
 *   - in the reports: the drop-off analytics, one bucket for each stage (`CandidateDropoffController::getDropoff`);
 *   - on the dashboards: the Talent dashboard's hiring pipeline (`TalentDashboardController::pipeline`) and the HR dashboard's funnel (`HrDashboardService::talentFunnel`), whose steps are
 *     named by the words of the Screened, Interview, Offer and Hired stages;
 *   - on the candidate's own tracking page (`ApplicationTrackingService::timeline`), which keeps its five coarser stages and their present words until the organisation has saved a word for
 *     that stage (Screening is Screened's, Applied, Assessment, Interview and Offer their own). Hired and Rejected are not shown to a candidate.
 * The interview-schedule pipeline (`talent_interviewschedulescontroller::candidatepipeline`) reads which statuses are in a stage, never a word, so it is not a reader of any setting here.
 */
final class HiringStagesArea extends Area
{
    public const KEY = HiringStages::AREA;

    /** What each stage means, in the words of the person who names it (the screen shows the same line next to the box). */
    private const MEANING = [
        'applied' => 'Someone has applied',
        'screened' => 'The application was looked at and is going on',
        'assessment' => 'A test is set or taken',
        'interview' => 'An interview is booked or done',
        'offer' => 'An offer has been made',
        'hired' => 'The person has been hired',
        'rejected' => 'The application was turned down',
    ];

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
        return 'Hiring stages';
    }

    public function purpose(): string
    {
        return 'The words recruiters and reports use for each step of hiring. The steps and their order are fixed.';
    }

    /** The words are not per department: the organisation has one set. */
    public function scopes(): array
    {
        return [Scope::ORGANISATION];
    }

    public function settings(): array
    {
        // every reader that shows ALL seven words
        $everywhere = [
            HiringStages::class . '::labels',
            HiringStages::class . '::labelOf',
            HiringStages::class . '::stages',
            HiringStagesController::class . '::index',
            talent_jobapplicationcontroller::class . '::index',
            CandidateDropoffController::class . '::getDropoff',
        ];
        $tracking = ApplicationTrackingService::class . '::timeline';
        $pipeline = TalentDashboardController::class . '::pipeline';
        $funnel = HrDashboardService::class . '::talentFunnel';

        // the readers that show only SOME of the words: the candidate's page (five coarser stages), the Talent dashboard's pipeline and the HR dashboard's funnel
        $also = [
            'applied' => [$tracking],
            'screened' => [$tracking, $pipeline, $funnel],
            'assessment' => [$tracking],
            'interview' => [$tracking, $pipeline, $funnel],
            'offer' => [$tracking, $pipeline],
            'hired' => [$pipeline, $funnel],
            'rejected' => [],
        ];

        $settings = [];
        foreach (HiringStages::STAGES as $stage) {
            $settings[] = new SettingDef(
                'labels.' . $stage, 'Word for ' . HiringStages::DEFAULT_LABELS[$stage], 'text', array_merge($everywhere, $also[$stage]),
                'characters', 1, HiringStages::MAX_LENGTH, HiringStages::DEFAULT_LABELS[$stage], [], self::MEANING[$stage],
            );
        }

        return $settings;
    }

    // ── cleaning and checking ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * `{labels: {applied: "...", screened: "...", ...}}` and nothing else. A box that is left out, null or empty keeps its standard word (and is not stored); a word that is typed is tidied
     * (outer spaces gone, any run of spaces one space) and must be 1 to 30 characters with no `<` or `>`. The seven words (typed or standard) must all be different, capitals not counting:
     * renaming Screened to "Applied" is refused while Applied is still called that. Every mistake is named next to its own box.
     */
    public function normalise(int $tenant, array $payload): array
    {
        $errors = [];

        foreach (array_diff(array_keys($payload), ['labels']) as $extra) {
            $errors[(string) $extra] = 'This is not a setting of the hiring stages.';
        }

        $given = $payload['labels'] ?? [];
        if (! is_array($given)) {
            $errors['labels'] = 'Send the words as one entry for each step.';
            $given = [];
        }
        foreach (array_diff(array_map('strval', array_keys($given)), HiringStages::STAGES) as $extra) {
            $errors['labels.' . $extra] = 'This is not a step of hiring: the steps are fixed.';
        }

        // the words that were typed, stage by stage; a box that is empty is no word and keeps the standard one
        $typed = [];
        foreach (HiringStages::STAGES as $stage) {
            $tidy = HiringStages::tidy($given[$stage] ?? null);
            if ($tidy === null) {
                if (($given[$stage] ?? null) !== null) {
                    $errors['labels.' . $stage] = 'Enter the word as text, 1 to ' . HiringStages::MAX_LENGTH . ' characters.';
                }
            } elseif ($tidy !== '') {
                $problem = HiringStages::problem($tidy);
                if ($problem === HiringStages::TOO_LONG) {
                    $errors['labels.' . $stage] = 'Use at most ' . HiringStages::MAX_LENGTH . ' characters.';
                } elseif ($problem === HiringStages::BAD_CHARACTERS) {
                    $errors['labels.' . $stage] = 'Do not use < or > in a word.';
                } else {
                    $typed[$stage] = $tidy;
                }
            }
        }

        // the word every stage would have, so a typed word that is another stage's standard word is caught too; a stage whose box is wrong is left out, so one mistake does not hide another
        $effective = [];
        foreach (HiringStages::STAGES as $stage) {
            if (! isset($errors['labels.' . $stage])) {
                $effective[$stage] = $typed[$stage] ?? HiringStages::DEFAULT_LABELS[$stage];
            }
        }
        foreach (HiringStages::shared($effective) as $stage) {
            if (isset($typed[$stage])) {
                $errors['labels.' . $stage] = 'Two stages cannot have the same word.';
            }
        }

        if ($errors !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', $errors);
        }

        return ['labels' => $typed];
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function sentences(int $tenant, array $payload): array
    {
        $called = 'The steps of hiring are called ' . self::list(array_values(self::wordsOf($payload))) . '.';
        $fixed = 'The steps and their order are fixed.';

        return [
            ['key' => 'words', 'label' => 'Words for each step', 'sentence' => $called, 'short' => $called],
            ['key' => 'order', 'label' => 'Steps and order', 'sentence' => $fixed, 'short' => $fixed],
        ];
    }

    /**
     * What this naming does, worked out by the SAME functions the modules use (`HiringStages::stageOf`, which the board, the reports and the dashboards place a status by). The words are the
     * organisation's, not a person's: nobody is named, `typical` is always true and `person` null (the screen sends today as `as_of`).
     *
     * `examples` are the seven stages in the fixed order, each with its word under THESE settings; `sentence` says where a shortlisted candidate is.
     *
     * @param  array<string, mixed>  $payload  clean
     * @param  array<string, mixed>  $subject  `user_id` (ignored), `as_of`
     * @return array<string, mixed>
     */
    public function preview(int $tenant, array $payload, array $subject): array
    {
        $asOf = is_string($subject['as_of'] ?? null) && self::isDay($subject['as_of']) ? $subject['as_of'] : TenantClock::today($tenant);
        $words = self::wordsOf($payload);

        return [
            'as_of' => $asOf,
            'typical' => true,
            'person' => null,
            'examples' => array_map(static fn (string $stage): array => ['key' => $stage, 'label' => $words[$stage]], HiringStages::STAGES),
            'sentence' => 'A candidate who is shortlisted is in ' . $words[HiringStages::stageOf('Shortlisted')] . '.',
        ];
    }

    // ── pickers served to the screen ───────────────────────────────────────────────────────────────────────────────────────────────

    /** Nothing to pick: the words are the organisation's own. Every list is empty so the screen's one `AreaPickers` shape holds for every area. */
    public function pickers(int $tenant): array
    {
        return ['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false];
    }

    // ── small helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The seven words of a clean (or stored) payload, in the fixed order, falling back to the standard word where the payload names none, so a sentence or a preview can always be made.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    private static function wordsOf(array $payload): array
    {
        return array_replace(HiringStages::DEFAULT_LABELS, HiringStages::cleanLabels($payload['labels'] ?? null));
    }

    /** "Applied", "Applied and Hired", "Applied, Screened and Hired": the words as a person says them. @param list<string> $words */
    private static function list(array $words): string
    {
        $last = array_pop($words);

        return $words === [] ? (string) $last : implode(', ', $words) . ' and ' . $last;
    }

    private static function isDay(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }
}
