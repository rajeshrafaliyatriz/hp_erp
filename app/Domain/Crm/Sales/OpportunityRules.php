<?php

namespace App\Domain\Crm\Sales;

use App\Services\Crm\DealOutcomes;
use App\Services\Crm\LossReasons;

/**
 * The configurable rules of the opportunity pipeline (config/crm_sales.php, slice 11): the coded loss reasons and the fields a stage can ask for. Pure reading of
 * configuration; no database in it.
 *
 * EXCEPT which stage means "lost" (`isClosedLost`), which an organisation may choose for itself (Master Setup > Won and lost stages, `DealOutcomes`): it takes an OPTIONAL trailing organisation.
 * With none it is `Closed Lost`, as it has always been, so every caller that has no organisation to ask for is unchanged.
 *
 * EXCEPT the loss reasons and their switch, which an organisation may keep for itself (Master Setup > Loss reasons, `LossReasons`): `lossReasons`, `lossReasonCodes`, `lossReason`
 * and `lossReasonRequired` take an OPTIONAL trailing organisation. With none (the default) they answer from the config exactly as before, so every caller that has no organisation
 * to ask for, and every test that sets the config, is unchanged; with one they answer for that organisation, which is the config until it saves a list and a switch of its own.
 */
final class OpportunityRules
{
    public const CLOSED_LOST = 'Closed Lost';

    /** The fields a rule may ask for, and the name each goes by in the API (the key an error is filed under) and in a sentence. @var array<string, array{key: string, text: string}> */
    private const FIELDS = [
        'amount' => ['key' => 'amount', 'text' => 'an amount'],
        'closing_date' => ['key' => 'closingDate', 'text' => 'a closing date'],
        'probability' => ['key' => 'probability', 'text' => 'a probability'],
        'product_master_id' => ['key' => 'productMasterId', 'text' => 'a product'],
    ];

    /**
     * The reasons a deal may be lost for. With an organisation: ITS list (Master Setup > Loss reasons), which is the config's until it saves one; without: the config's.
     *
     * @return array<string, string> code => label
     */
    public static function lossReasons(?int $tenant = null): array
    {
        if ($tenant !== null && $tenant > 0) {
            $own = [];
            foreach (app(LossReasons::class)->reasons($tenant) as $reason) {
                $own[$reason['code']] = $reason['label'];
            }

            return $own;
        }

        $reasons = [];
        foreach ((array) config('crm_sales.loss_reasons', []) as $code => $label) {
            if (is_string($code) && $code !== '' && strlen($code) <= 30) {
                $reasons[$code] = (string) $label;
            }
        }

        return $reasons;
    }

    /** @return list<string> */
    public static function lossReasonCodes(?int $tenant = null): array
    {
        return array_map('strval', array_keys(self::lossReasons($tenant)));
    }

    /**
     * The label of a code; a code no longer in the list is its own label (it is never hidden). With an organisation the label is the one in ITS list; a page that draws many rows hands in
     * one `$reader` so the organisation's list is asked once.
     *
     * @return array{code: string, label: string}|null
     */
    public static function lossReason(?string $code, ?int $tenant = null, ?LossReasons $reader = null): ?array
    {
        $code = trim((string) $code);
        if ($code === '') {
            return null;
        }

        if ($tenant !== null && $tenant > 0) {
            return ['code' => $code, 'label' => ($reader ?? app(LossReasons::class))->labelOf($tenant, $code) ?? $code];
        }

        return ['code' => $code, 'label' => self::lossReasons()[$code] ?? $code];
    }

    /** Whether a move into Closed Lost needs one of the coded reasons. With an organisation: its own switch, which is the config's until it saves one. */
    public static function lossReasonRequired(?int $tenant = null): bool
    {
        if ($tenant !== null && $tenant > 0) {
            return app(LossReasons::class)->required($tenant);
        }

        return (bool) config('crm_sales.loss_reason_required', false);
    }

    /**
     * Whether a stage is the lost one (case and surrounding spaces do not matter). With an organisation it is ITS lost stage (`Closed Lost` until it saves another); a page that asks about many
     * rows hands in one `$reader` so the organisation's choice is asked once.
     */
    public static function isClosedLost(?string $stage, ?int $tenant = null, ?DealOutcomes $reader = null): bool
    {
        if ($tenant !== null && $tenant > 0) {
            return self::same($stage, ($reader ?? app(DealOutcomes::class))->lostStage($tenant));
        }

        return self::same($stage, self::CLOSED_LOST);
    }

    /** Two stage names are the same stage (case and surrounding spaces do not matter). */
    public static function same(?string $a, ?string $b): bool
    {
        return mb_strtolower(trim((string) $a)) === mb_strtolower(trim((string) $b));
    }

    /**
     * The fields that must have a value before an opportunity can enter $stage, as configured: db column names. Empty when the stage has no rule (the default).
     *
     * @return list<string>
     */
    public static function requiredToEnter(?string $stage): array
    {
        $stage = mb_strtolower(trim((string) $stage));
        if ($stage === '') {
            return [];
        }

        foreach ((array) config('crm_sales.required_to_enter', []) as $name => $fields) {
            if (mb_strtolower(trim((string) $name)) === $stage) {
                return array_values(array_filter((array) $fields, fn ($f) => is_string($f) && isset(self::FIELDS[$f])));
            }
        }

        return [];
    }

    /**
     * The required fields that have no value in $effective (db column => value). A value of null, '' or only spaces is no value; 0 is one.
     *
     * @param  array<string, mixed>  $effective
     * @return list<string> db column names
     */
    public static function missing(?string $stage, array $effective): array
    {
        $missing = [];
        foreach (self::requiredToEnter($stage) as $field) {
            $value = $effective[$field] ?? null;
            if ($value === null || (is_string($value) && trim($value) === '')) {
                $missing[] = $field;
            }
        }

        return $missing;
    }

    /** The 422 body for fields that are missing: a sentence, and each missing field filed under its API name. @param list<string> $missing @return array<string, mixed> */
    public static function missingBody(string $stage, array $missing): array
    {
        $texts = array_map(fn ($f) => self::FIELDS[$f]['text'], $missing);
        $last = array_pop($texts);
        $list = $texts === [] ? $last : implode(', ', $texts) . ' and ' . $last;
        $message = 'Add ' . $list . ' before moving this to ' . $stage . '.';

        $errors = [];
        foreach ($missing as $field) {
            $errors[self::FIELDS[$field]['key']] = ['Required before this can move to ' . $stage . '.'];
        }

        return ['status' => 0, 'code' => 'fields_required', 'message' => $message, 'errors' => $errors];
    }
}
