<?php

namespace App\Domain\MasterSetup\Areas;

use App\Domain\Crm\Sales\OpportunityLinkBackfill;
use App\Domain\Crm\Sales\OpportunityRules;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\Registry\Area;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\TenantClock;
use App\Http\Controllers\Api\Crm\CrmOpportunityController;
use App\Services\Crm\LossReasons;

/**
 * CRM > Loss reasons: why a deal can be lost, and whether a reason must be given.
 *
 * The owner's answer of 23 Dec 2026 (`02-DECISIONS-GUJARATI.md` D27): the organisation keeps its OWN list of reasons a deal is lost, and a switch "a reason is required" (a deal cannot be
 * marked Lost without one from the list). Until an organisation saves a version nothing changes: the installation's seven reasons (`config/crm_sales.php`) and its switch, off. The seven
 * are a one-click EXAMPLE on the screen (`presets`, "Standard reasons"), never a copy made behind anybody's back. Not an area with an on / off (`liveState` stays null) and not per
 * department: a saved version applies from its effective day to the whole organisation.
 *
 * The payload is `{reasons: [{code?, label}, ...], required}` and nothing else. The reasons are kept in the order the organisation wrote them. THE SERVER MAKES THE CODE (the
 * reader's `LossReasons::codeFor`): a row that comes with a `code` keeps it, whatever its words are now (a deal saved with `price` stays meaningful when "Price too high" is reworded), and
 * a code is only accepted if the organisation already has it (it is in a version it saved, or it is one of the standard seven): a client cannot invent one. A row without a code is
 * given a lower-case slug of its words, a short numeric suffix on a clash. A list that is empty or missing is the standard seven, never "no reasons".
 *
 * Two settings, each with the code that obeys it (named in `settings()`; until those exist the area is invisible). Every one is read through `LossReasons` (by way of
 * `OpportunityRules`), which the preview below also uses, so what the screen shows is what the pipeline does:
 *   - `reasons`: the list the pipeline offers (`CrmOpportunityController::pipeline`), the codes a deal may be saved with (the validation in `store`, `update` and `changeStage`), the words
 *     of a deal's reason (`OpportunityRules::lossReason`, on `index`, `show` and every row a write answers with), and the reasons the backfill finds in a deal's written reason
 *     (`OpportunityLinkBackfill::plan`);
 *   - `required`: the 422 `loss_reason_required` a move into Closed Lost gets when no reason from the list is given (`store`, `update`, `changeStage`).
 *
 * WHAT THIS DOES NOT COVER, and stays exactly as it was: deals moved by the CSV import (`CrmOpportunityController::import`), by the sync between Outreach and CRM
 * (`OpportunityGtmSyncBridge`), by `Gtm\DealController::convertToCrm` and by the workflow action "set stage" (`WorkflowActions`) are not checked for a reason. The screen says so in one sentence.
 * The rule that a lost deal needs SOME reason, written or chosen (`reason_required`), does not change either, and "is lost" is still the one stage `Closed Lost` (`OpportunityRules::isClosedLost`).
 */
final class LossReasonsArea extends Area
{
    public const KEY = LossReasons::AREA;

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
        return 'Loss reasons';
    }

    public function purpose(): string
    {
        return 'Why a deal can be lost, and whether a reason must be given.';
    }

    /** The reasons are not per department: the organisation has one list. */
    public function scopes(): array
    {
        return [Scope::ORGANISATION];
    }

    public function settings(): array
    {
        $reader = LossReasons::class;
        $rules = OpportunityRules::class;
        $opportunities = CrmOpportunityController::class;

        return [
            new SettingDef(
                'reasons', 'Reasons a deal can be lost', 'label_list',
                [
                    $reader . '::reasons',
                    $reader . '::labelOf',
                    $rules . '::lossReasons',
                    $rules . '::lossReasonCodes',
                    $rules . '::lossReason',
                    $opportunities . '::pipeline',
                    $opportunities . '::store',
                    $opportunities . '::update',
                    $opportunities . '::changeStage',
                    $opportunities . '::index',
                    $opportunities . '::show',
                    OpportunityLinkBackfill::class . '::plan',
                ],
                'characters', 1, LossReasons::MAX_LABEL, LossReasons::standard(), [],
                'Up to ' . LossReasons::MAX_REASONS . ' reasons, each up to ' . LossReasons::MAX_LABEL . ' characters, in the order people should see them. Leave the list empty to use the standard reasons.',
            ),
            new SettingDef(
                'required', 'A reason is required before a deal can be marked Lost', 'flag',
                [
                    $reader . '::required',
                    $rules . '::lossReasonRequired',
                    $opportunities . '::store',
                    $opportunities . '::update',
                    $opportunities . '::changeStage',
                ],
                null, null, null, OpportunityRules::lossReasonRequired(), [],
                'On: nobody can mark a deal Lost without choosing one of the reasons. Off: a reason written in words is enough.',
            ),
        ];
    }

    // ── cleaning and checking ──────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * `{reasons: [{code, label}, ...], required: true|false}` and nothing else, every key stored.
     *
     * The words of each reason are tidied (outer spaces gone, any run of spaces one space) and must be 1 to 60 characters with no `<` or `>`; no two reasons may have the same words
     * (capitals do not count). A row that comes with a `code` keeps it (it must be a code this organisation already has, see the class comment); a row without one is given a code the
     * server makes, different from every other code in the list. Up to 20 rows; a list that is empty or missing is stored as an empty list, which is the standard seven. A missing or empty
     * switch is no. Every mistake is named next to its own row at once, and none hides another: a row's words and its code are filed under `reasons.<row>.label`.
     */
    public function normalise(int $tenant, array $payload): array
    {
        $errors = [];

        foreach (array_diff(array_keys($payload), ['reasons', 'required']) as $extra) {
            $errors[(string) $extra] = 'This is not a setting of the loss reasons.';
        }

        $required = false;
        if (($payload['required'] ?? null) !== null && $payload['required'] !== '') {
            $flag = LossReasons::flag($payload['required']);
            if ($flag === null) {
                $errors['required'] = 'Choose yes or no.';
            } else {
                $required = $flag;
            }
        }

        $given = $payload['reasons'] ?? [];
        if ($given === null || $given === '') {
            $given = [];
        }
        $rows = [];
        if (! is_array($given) || ! array_is_list($given)) {
            $errors['reasons'] = 'Send the reasons as a list, one entry for each reason.';
        } else {
            if (count($given) > LossReasons::MAX_REASONS) {
                $errors['reasons'] = 'A deal can be lost for at most ' . LossReasons::MAX_REASONS . ' reasons.';
            }
            $rows = array_slice($given, 0, LossReasons::MAX_REASONS);
        }

        $known = null;
        $words = [];   // row => tidied words that can be saved
        $codes = [];   // row => the code the row came with, when the organisation has it
        foreach ($rows as $i => $row) {
            $path = 'reasons.' . $i;
            if (! is_array($row)) {
                $errors[$path . '.label'] = 'Write the reason as text, 1 to ' . LossReasons::MAX_LABEL . ' characters.';
                continue;
            }
            foreach (array_diff(array_keys($row), ['code', 'label']) as $extra) {
                $errors[$path . '.' . $extra] = 'This is not part of a reason.';
            }

            $label = LossReasons::tidy($row['label'] ?? '');
            if ($label === null) {
                $errors[$path . '.label'] = 'Write the reason as text, 1 to ' . LossReasons::MAX_LABEL . ' characters.';
            } elseif ($label === '') {
                $errors[$path . '.label'] = 'Write the reason, or remove this row.';
            } elseif (($problem = LossReasons::problem($label)) !== null) {
                $errors[$path . '.label'] = $problem === LossReasons::TOO_LONG ? 'Use at most ' . LossReasons::MAX_LABEL . ' characters.' : 'Do not use < or > in a reason.';
            } else {
                $words[$i] = $label;
            }

            $code = $row['code'] ?? null;
            if ($code !== null && $code !== '') {
                $known ??= $this->known($tenant);
                if (is_string($code) && isset($known[$code])) {
                    $codes[$i] = $code;
                } else {
                    $errors[$path . '.label'] ??= 'This reason is no longer available. Remove it and add it again.';
                }
            }
        }

        // the same words twice, the same code twice: the later row is the one that is wrong
        $seenWords = [];
        foreach ($words as $i => $label) {
            $lower = mb_strtolower($label);
            if (isset($seenWords[$lower])) {
                $errors['reasons.' . $i . '.label'] ??= 'Two reasons cannot have the same words.';
            }
            $seenWords[$lower] = true;
        }
        $seenCodes = [];
        foreach ($codes as $i => $code) {
            if (isset($seenCodes[$code])) {
                $errors['reasons.' . $i . '.label'] ??= 'This reason is in the list twice.';
            }
            $seenCodes[$code] = true;
        }

        // the codes the server makes, for the rows that came without one: different from every code already in the list
        $taken = array_values(array_unique(array_map('strval', $codes)));
        $clean = [];
        foreach ($rows as $i => $row) {
            if (! isset($words[$i])) {
                continue;
            }
            $code = $codes[$i] ?? null;
            if ($code === null && ! (is_array($row) && ($row['code'] ?? null) !== null && $row['code'] !== '')) {
                $code = LossReasons::codeFor($words[$i], $taken);
                if ($code === null) {
                    $errors['reasons.' . $i . '.label'] ??= 'Use at least one letter or number in this reason.';
                    continue;
                }
                $taken[] = $code;
            }
            if ($code !== null) {
                $clean[] = ['code' => $code, 'label' => $words[$i]];
            }
        }

        if ($errors !== []) {
            throw PolicyException::invalid('Some of these settings need attention.', $errors);
        }

        return ['reasons' => $clean, 'required' => $required];
    }

    /** @return array<string, true> the codes this organisation may keep, as keys */
    private function known(int $tenant): array
    {
        return array_fill_keys(app(LossReasons::class)->knownCodes($tenant), true);
    }

    // ── words ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function sentences(int $tenant, array $payload): array
    {
        $own = LossReasons::resolved($payload);
        $count = count($own['reasons']);

        $reasons = match (true) {
            $count === 0 => 'There are no reasons to choose from.',
            $count === 1 => 'A lost deal gets one reason.',
            default => 'A lost deal gets one of ' . $count . ' reasons.',
        };
        $required = $own['required']
            ? 'A reason is required before a deal can be marked Lost.'
            : 'A reason from the list is not required. A written reason is enough.';

        return [
            ['key' => 'reasons', 'label' => 'Reasons', 'sentence' => $reasons, 'short' => $reasons],
            ['key' => 'required', 'label' => 'Reason required', 'sentence' => $required, 'short' => $required],
        ];
    }

    /**
     * What this list does, worked out by the SAME reader the pipeline uses (`LossReasons::resolved`, which `fromPayload` backs). The reasons are the organisation's, not a person's: nobody
     * is named, `typical` is always true and `person` null (the screen sends today as `as_of`).
     *
     * `reasons` are the reasons a lost deal will offer, in order, each with the code the server gives it (an empty list is the standard seven); `required` is the switch.
     *
     * @param  array<string, mixed>  $payload  clean
     * @param  array<string, mixed>  $subject  `user_id` (ignored), `as_of`
     * @return array<string, mixed>
     */
    public function preview(int $tenant, array $payload, array $subject): array
    {
        $asOf = is_string($subject['as_of'] ?? null) && self::isDay($subject['as_of']) ? $subject['as_of'] : TenantClock::today($tenant);
        $own = LossReasons::resolved($payload);

        return [
            'as_of' => $asOf,
            'typical' => true,
            'person' => null,
            'reasons' => $own['reasons'],
            'required' => $own['required'],
        ];
    }

    /**
     * One example, the seven reasons the system offers today (the config's, read now) with the switch off. An example to start from, not a rule: it fills the rows and saves nothing. With
     * no reasons in the config there is nothing to offer.
     */
    public function presets(): array
    {
        $standard = LossReasons::standard();
        if ($standard === []) {
            return [];
        }

        $count = count($standard);
        $first = $standard[0]['label'];
        $last = $standard[$count - 1]['label'];
        $offered = $count === 1 ? 'the 1 reason the system offers today: ' . $first : 'the ' . $count . ' reasons the system offers today, from ' . $first . ' to ' . $last;

        return [
            [
                'key' => 'standard',
                'label' => 'Standard reasons',
                'hint' => 'Example: ' . $offered . '. Choosing one from the list is not required.',
                'rules' => ['reasons' => $standard, 'required' => false],
            ],
        ];
    }

    // ── pickers served to the screen ───────────────────────────────────────────────────────────────────────────────────────────────

    /** Nothing to pick: the reasons are the organisation's own. Every list is empty so the screen's one `AreaPickers` shape holds for every area. */
    public function pickers(int $tenant): array
    {
        return ['months' => [], 'leave_types' => [], 'departments' => [], 'categories' => [], 'category_field' => false];
    }

    // ── small helpers ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private static function isDay(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4));
    }
}
