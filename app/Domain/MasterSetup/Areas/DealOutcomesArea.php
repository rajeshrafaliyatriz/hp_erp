<?php

namespace App\Domain\MasterSetup\Areas;

use App\Domain\Ask\AskRecords;
use App\Domain\Crm\Automation\LeadAutomationInstaller;
use App\Domain\Crm\Sales\ForecastSnapshots;
use App\Domain\Crm\Sales\OpportunityEvents;
use App\Domain\Crm\Sales\OpportunityGtmSyncBridge;
use App\Domain\Crm\Sales\OpportunityRules;
use App\Domain\Crm\Sales\OpportunitySweep;
use App\Domain\Crm\Sales\OpportunityWon;
use App\Domain\Gtm\Workflows\WorkflowActions;
use App\Domain\Gtm\Workflows\WorkflowCatalog;
use App\Domain\Gtm\Workflows\WorkflowContext;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Domain\Reports\SystemReportSeeds;
use App\Http\Controllers\Api\Crm\CrmOpportunityController;
use App\Http\Controllers\Api\Gtm\DealController;
use App\Services\Crm\DealOutcomes;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * CRM > Won and lost stages: which stage means a deal was won and which means it was lost.
 *
 * The owner's answers of 23 Dec 2026 (`02-DECISIONS-GUJARATI.md` D26 and D30): the organisation says which stage means WON and which means LOST, chosen among the stages that already exist in the
 * shared stage list (`crm_picklist_values`, module `opportunities`, field `sales_stage`: one list for every organisation; an organisation's own list of stages is not this area). Until an
 * organisation saves a version nothing changes: `Closed Won` and `Closed Lost`. Not an area with an on / off (`liveState` stays null), not per department, and it offers no example
 * (`presets` is empty): there are only two stages to choose.
 *
 * The payload is `{won_stage, lost_stage}` and nothing else, each the `value` of an ACTIVE stage of the shared list, the two different. A missing or empty stage is today's word for it. A stage
 * the organisation already has, and the two standard words, are also accepted even when the shared list does not hold them as active stages any more, so saving the other box never
 * strands the organisation (the stage written on a deal is free text, and a stage that is no longer in the list is still used as saved).
 *
 * Two settings, each with the code that obeys it (named in `settings()`; until those exist the area is invisible). Every one is read through `DealOutcomes`, which the preview below also uses, so
 * what the screen shows is what the pipeline does. The words are taken from the reader and each site keeps its OWN way of comparing them (exact, without regard to case, a list in SQL, a part
 * of a word), so with nothing saved every site behaves exactly as it did:
 *   - `won_stage`: the win that makes the customer (`OpportunityWon::isWin` and `::afterChange`, called after every stage write), whether a deal is still open (`OpportunityEvents::isOpen`, the
 *     forecast record `ForecastSnapshots::compute`, the weekly check `OpportunitySweep::run`), the bridge to the GTM deals (`OpportunityGtmSyncBridge::mapSalesStageToGtmStage` and
 *     `::mapGtmStageToSalesStage`, which the GTM deal's "convert to CRM" `DealController::convertToCrm` uses), and the answer the board reads (`CrmOpportunityController::pipeline`);
 *   - `lost_stage`: the loss rules (`OpportunityRules::isClosedLost`, which `CrmOpportunityController::store`, `::update` and `::changeStage` ask before a lost deal needs a reason), the
 *     same open / closed sites and the bridge, the workflow check that a stage which needs a reason has one (`WorkflowCatalog::validate`).
 * The workflow field "still open" (`WorkflowContext::load`) and the workflow action that moves a deal (`WorkflowActions::run`), the starter report (`SystemReportSeeds::ensure`), Ask
 * (`AskRecords::onlyOpen`) and the recommended workflow that waits for a won deal (`LeadAutomationInstaller::withOutcomes`) read them the same way, and are flipped in the ledger too. The
 * Organisation 360 (`OrgAccountPresenter`), the deal-health finding (`DealHealthDetector`), the task mirror and its reconcile report (`CrmAssignmentMirror`, `ReconcileTaskLinks`), the quote builder and the
 * GTM resync are wired the same way and proved in their own tests (their worlds cannot be built inside the ledger's); the pipeline answer, the 360's deal lines and the board carry the
 * organisation's words only once it has saved some.
 *
 * REPORTS AND AUTOMATIONS MADE BEFORE THIS CHANGE KEEP THEIR OWN WORDS: the starter report "Closed Opportunities" is copied for an organisation the first time Reports is opened, and a recommended
 * workflow is stored with its stage when it is added. A copy made earlier keeps the stage it was made with; a new copy takes the organisation's own. The screen says so beside Save. A change is never
 * silent: the preview counts how many deals of the organisation would start counting as won, as lost and as open.
 */
final class DealOutcomesArea extends Area
{
    public const KEY = DealOutcomes::AREA;

    /** The fields of a saved version, in the order a person fills them in, each with the word it has until the organisation chooses. */
    private const FIELDS = ['won_stage' => DealOutcomes::DEFAULT_WON, 'lost_stage' => DealOutcomes::DEFAULT_LOST];

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'crm';
    }

    public function title(): string
    {
        return 'Won and lost stages';
    }

    public function purpose(): string
    {
        return 'Which stage means a deal was won and which means it was lost.';
    }

    /** The two stages are not per department: the organisation has one pair. */
    public function scopes(): array
    {
        return [Scope::ORGANISATION];
    }

    public function settings(): array
    {
        $reader = DealOutcomes::class;
        $bridge = OpportunityGtmSyncBridge::class;
        $events = OpportunityEvents::class;
        $opportunities = CrmOpportunityController::class;

        // the places that decide whether a deal is still open, the bridge to the GTM deals, the workflow field and action, the starter report and Ask: both stages are read by every one of them
        $shared = [
            $reader . '::closedStages', $reader . '::gtmStageOf', $reader . '::crmStageOf',
            $events . '::isOpen', ForecastSnapshots::class . '::compute', OpportunitySweep::class . '::run',
            $bridge . '::mapSalesStageToGtmStage', $bridge . '::mapGtmStageToSalesStage', DealController::class . '::convertToCrm',
            $opportunities . '::pipeline',
            WorkflowContext::class . '::load', WorkflowActions::class . '::run', SystemReportSeeds::class . '::ensure', AskRecords::class . '::onlyOpen',
        ];

        return [
            new SettingDef(
                'won_stage', 'Stage that counts as won', 'choice',
                array_merge([$reader . '::wonStage', $reader . '::isWon', OpportunityWon::class . '::isWin', OpportunityWon::class . '::afterChange', $opportunities . '::changeStage', LeadAutomationInstaller::class . '::withOutcomes'], $shared),
                null, null, null, DealOutcomes::DEFAULT_WON, [],
                'Choose one of the stages in the list. A deal that moves into it makes the company a customer.',
            ),
            new SettingDef(
                'lost_stage', 'Stage that counts as lost', 'choice',
                array_merge([
                    $reader . '::lostStage', $reader . '::isLost', OpportunityRules::class . '::isClosedLost', WorkflowCatalog::class . '::validate',
                    $opportunities . '::store', $opportunities . '::update', $opportunities . '::changeStage',
                ], $shared),
                null, null, null, DealOutcomes::DEFAULT_LOST, [],
                'Choose a different stage from the one that counts as won. A deal that moves into it needs a reason.',
            ),
        ];
    }

    // ── cleaning and checking ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * `{won_stage, lost_stage}` and nothing else, every key stored. A missing or empty box is today's word for that stage (`Closed Won`, `Closed Lost`), which is how an organisation goes back.
     * Each stage is tidied (outer spaces gone) and must be the value of an active stage of the shared list; the stage the organisation already has and the standard word are accepted too (see the
     * class comment). The two must be different stages (capitals do not count). Every mistake is named next to its own box at once, and none hides another.
     */
    public function normalise(int $tenant, array $payload): array
    {
        $errors = [];

        foreach (array_diff(array_map('strval', array_keys($payload)), array_keys(self::FIELDS)) as $extra) {
            $errors[$extra] = 'This is not a setting of the won and lost stages.';
        }

        $active = array_column(DealOutcomes::stages(), 'value');
        $current = app(DealOutcomes::class)->for($tenant);

        $words = [];
        foreach (self::FIELDS as $key => $default) {
            $word = DealOutcomes::word($payload[$key] ?? null, $default);
            if ($word === null) {
                $tidy = DealOutcomes::tidy($payload[$key] ?? null);
                $errors[$key] = $tidy !== null && DealOutcomes::problem($tidy) === DealOutcomes::TOO_LONG
                    ? 'Use a stage of at most ' . DealOutcomes::MAX_STAGE . ' characters.'
                    : 'Choose one of the stages in the list.';
                continue;
            }
            if (! in_array($word, $active, true) && $word !== $default && $word !== $current[$key]) {
                $errors[$key] = 'Choose one of the stages in the list.';
                continue;
            }
            $words[$key] = $word;
        }

        if (isset($words['won_stage'], $words['lost_stage']) && DealOutcomes::same($words['won_stage'], $words['lost_stage'])) {
            $errors['lost_stage'] = 'Choose a different stage from the one that counts as won.';
        }

        if ($errors !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', $errors);
        }

        return ['won_stage' => $words['won_stage'], 'lost_stage' => $words['lost_stage']];
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What the version says, in the words people read on the board (the label of each stage). The same three sentences for the list row, the history drawer, the audit log and the preview:
     * nothing in them depends on the deals the organisation has today (the counts are the preview's).
     */
    public function sentences(int $tenant, array $payload): array
    {
        $own = DealOutcomes::resolved($payload);

        $won = 'A deal in ' . DealOutcomes::labelOf($own['won_stage']) . ' counts as won.';
        $lost = 'A deal in ' . DealOutcomes::labelOf($own['lost_stage']) . ' counts as lost.';
        $open = 'A deal in any other stage counts as open.';

        return [
            ['key' => 'won', 'label' => 'Won', 'sentence' => $won, 'short' => $won],
            ['key' => 'lost', 'label' => 'Lost', 'sentence' => $lost, 'short' => $lost],
            ['key' => 'open', 'label' => 'Open', 'sentence' => $open, 'short' => $open],
        ];
    }

    /**
     * What these two stages do to the organisation's deals, counted from `crm_opportunities` of the organisation (deleted ones excluded) and worked out with the SAME words and the same way of
     * comparing them (`DealOutcomes::same`) as the pipeline. The stages are the organisation's, not a person's: nobody is named, `typical` is always true and `person` null (the screen sends today
     * as `as_of`).
     *
     * `won` and `lost` are the stages on screen (`stage` is what a deal stores, `label` what people read) and how many deals sit in each now. `changes` says how many deals would COUNT differently
     * the moment these stages are saved, against what applies today: `to_won` deals that are not counted as won now and would be, `to_lost` the same for lost, `to_open` deals that count as won or
     * lost now and would count as open. `notes` says the same in plain sentences, only for what would change (an empty list when nothing does, so a first save of today's two words is quiet).
     *
     * @param  array<string, mixed>  $payload  clean
     * @param  array<string, mixed>  $subject  `user_id` (ignored), `as_of`
     * @return array<string, mixed>
     */
    public function preview(int $tenant, array $payload, array $subject): array
    {
        $asOf = is_string($subject['as_of'] ?? null) && self::isDay($subject['as_of']) ? $subject['as_of'] : TenantClock::today($tenant);
        $own = DealOutcomes::resolved($payload);
        $now = app(DealOutcomes::class)->for($tenant);
        $counts = $this->dealsByStage($tenant);
        $in = static fn (string $stage): int => $counts[mb_strtolower(trim($stage))] ?? 0;

        $newWon = $own['won_stage'];
        $newLost = $own['lost_stage'];
        $oldWon = $now['won_stage'];
        $oldLost = $now['lost_stage'];

        // a deal counts as won, lost or open by the stage it sits in: it changes when its stage means something else under the new words than under the old
        $toWon = DealOutcomes::same($newWon, $oldWon) ? 0 : $in($newWon);
        $toLost = DealOutcomes::same($newLost, $oldLost) ? 0 : $in($newLost);
        $stays = static fn (string $stage): bool => DealOutcomes::same($stage, $newWon) || DealOutcomes::same($stage, $newLost);
        $toOpen = ($stays($oldWon) ? 0 : $in($oldWon)) + ($stays($oldLost) ? 0 : $in($oldLost));

        $wonLabel = DealOutcomes::labelOf($newWon);
        $lostLabel = DealOutcomes::labelOf($newLost);
        $notes = [];
        if ($toWon > 0) {
            $notes[] = self::deals($toWon) . ' ' . ($toWon === 1 ? 'is' : 'are') . ' in ' . $wonLabel . ' now; ' . ($toWon === 1 ? 'it' : 'they') . ' will count as won.';
        }
        if ($toLost > 0) {
            $notes[] = self::deals($toLost) . ' ' . ($toLost === 1 ? 'is' : 'are') . ' in ' . $lostLabel . ' now; ' . ($toLost === 1 ? 'it' : 'they') . ' will count as lost.';
        }
        if ($toOpen > 0) {
            $notes[] = self::deals($toOpen) . ' that ' . ($toOpen === 1 ? 'counts' : 'count') . ' as won or lost today would count as open.';
        }

        return [
            'as_of' => $asOf,
            'typical' => true,
            'person' => null,
            'won' => ['stage' => $newWon, 'label' => $wonLabel, 'deals' => $in($newWon)],
            'lost' => ['stage' => $newLost, 'label' => $lostLabel, 'deals' => $in($newLost)],
            'changes' => ['to_won' => $toWon, 'to_lost' => $toLost, 'to_open' => $toOpen],
            'notes' => $notes,
        ];
    }

    /** No example: there are only two stages to choose, and a stage the owner has not chosen is not offered as one. */
    public function presets(): array
    {
        return [];
    }

    // ── pickers served to the screen ───────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The stages of the shared list that can be chosen (the active ones, in the order the board shows them, each `{value, label}`): the two boxes are drawn from this and nothing is typed. Every
     * other list is empty so the screen's one `AreaPickers` shape holds for every area.
     */
    public function pickers(int $tenant): array
    {
        return ['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false, 'stages' => DealOutcomes::stages()];
    }

    // ── small helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * How many live deals of the organisation sit in each stage, by the stage in lower case with outer spaces gone (the way the words are compared). A host without the table, or with deals
     * of no stage, counts none for them.
     *
     * @return array<string, int>
     */
    private function dealsByStage(int $tenant): array
    {
        if ($tenant <= 0) {
            return [];
        }

        $counts = [];
        try {
            foreach (DB::table('crm_opportunities')->where('sub_institute_id', $tenant)->whereNull('deleted_at')->whereNotNull('sales_stage')->selectRaw('sales_stage, COUNT(*) AS deals')->groupBy('sales_stage')->get() as $row) {
                $key = mb_strtolower(trim((string) $row->sales_stage));
                $counts[$key] = ($counts[$key] ?? 0) + (int) $row->deals;
            }
        } catch (QueryException $e) {
            // A host without the opportunity table has no deals to count. Any other database error is a real error and is not hidden here.
            if (($e->errorInfo[0] ?? '') !== '42S02' && (int) ($e->errorInfo[1] ?? 0) !== 1146 && ! str_contains($e->getMessage(), 'no such table')) {
                throw $e;
            }
        }

        return $counts;
    }

    /** "1 deal" or "3 deals". */
    private static function deals(int $n): string
    {
        return $n . ($n === 1 ? ' deal' : ' deals');
    }

    private static function isDay(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }
}
