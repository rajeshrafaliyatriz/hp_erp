<?php

namespace App\Services\Platform;

use App\Domain\Fields\AnswerValidator;
use App\Domain\Fields\FieldDefinition;
use App\Support\ColumnExists;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reading and writing the answers to custom fields.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * WHY THIS IS A SERVICE AND NOT A CONTROLLER METHOD
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * A custom field is only worth defining if a form renders it, and the employee
 * record is the first form to do so — but it will not be the last. Putting the
 * read and the write on the employee controller would mean the second form
 * copies them, and the copy is where the tenant filter gets forgotten.
 *
 * So any form asks the same two questions here: what fields apply to this
 * record, and what are its current answers.
 *
 * ── DEFINITIONS AND ANSWERS ARE SEPARATE, DELIBERATELY ──────────────────────
 *
 * `tblcustom_fields` says a field exists; `g2g_custom_field_values` says what
 * somebody put in it. A field removed from the definition table is soft-deleted,
 * and its answers stay — deleting a field must not destroy the data captured
 * under it, because "we removed the field by mistake" is a recoverable error and
 * "we deleted everybody's answers" is not.
 *
 * The consequence to know: `valuesFor()` returns answers keyed by field id
 * including ones whose field is gone. `formFor()` joins them to live definitions
 * and so shows only what is still defined, which is what a form wants.
 */
class CustomFieldValues
{
    private const FIELDS = 'tblcustom_fields';
    private const OPTIONS = 'tblfields_data';
    private const VALUES = 'g2g_custom_field_values';

    public function __construct(private readonly PlatformRegistry $registry)
    {
    }

    /**
     * The fields that apply to a record type for a tenant, with this record's
     * answers filled in — everything a form needs to render them.
     *
     * @return array<int, array<string, mixed>>
     */
    public function formFor(string $recordTable, int $recordId, int $tenantId): array
    {
        if (! $this->usable($recordTable)) {
            return [];
        }

        $fields = DB::table(self::FIELDS)
            /*
             * A tenant sees its own fields and the platform-wide ones.
             * `common_to_all` rows belong to the product, not to an organisation,
             * and are answered per record like any other.
             */
            ->where(function ($query) use ($tenantId) {
                $query->where('sub_institute_id', $tenantId)
                    ->orWhere('common_to_all', 1);
            })
            ->where('table_name', $recordTable)
            ->where('status', 1)
            ->where('is_deleted', 'N')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        if ($fields->isEmpty()) {
            return [];
        }

        $values = $this->valuesFor($recordTable, $recordId, $tenantId);
        $options = $this->optionsFor($fields->pluck('id')->all());

        return $fields->map(fn ($field) => [
            'id' => (int) $field->id,
            'field_name' => $field->field_name,
            'field_label' => $field->field_label,
            'field_type' => $field->field_type,
            'field_message' => $field->field_message,
            'required' => (bool) $field->required,
            'sort_order' => (int) $field->sort_order,
            'min_value' => $field->min_value ?? null,
            'max_value' => $field->max_value ?? null,
            'validation_pattern' => $field->validation_pattern ?? null,
            'options' => $options[(int) $field->id] ?? [],
            // Null means unanswered, which is different from an empty answer only
            // in a form that distinguishes them. Neither is an error.
            'value' => $values[(int) $field->id] ?? null,
        ])->values()->all();
    }

    /**
     * This record's answers, keyed by field id.
     *
     * @return array<int, string|null>
     */
    public function valuesFor(string $recordTable, int $recordId, ?int $tenantId = null): array
    {
        if (! Schema::hasTable(self::VALUES)) {
            return [];
        }

        return DB::table(self::VALUES)
            ->where('record_table', $recordTable)
            ->where('record_id', $recordId)
            // An answer carries its record's organisation; a read that names the organisation never returns another's (a record id is a guessable number).
            ->when($tenantId !== null, fn ($query) => $query->where('sub_institute_id', $tenantId))
            ->pluck('value', 'field_id')
            ->mapWithKeys(fn ($value, $fieldId) => [(int) $fieldId => $value])
            ->all();
    }

    /**
     * Save a record's answers.
     *
     * `$answers` is field id => value. A field not present is left alone rather
     * than blanked: a form that renders three of a record's five fields must not
     * silently erase the other two.
     *
     * @param  array<int|string, mixed>  $answers
     * @return array{saved: int, ignored: array<int, int>, invalid: array<int, string>}
     */
    public function save(string $recordTable, int $recordId, int $tenantId, array $answers, ?int $actorId): array
    {
        if ($answers === [] || ! $this->usable($recordTable)) {
            return ['saved' => 0, 'ignored' => [], 'invalid' => []];
        }

        /*
         * ONLY FIELDS THAT EXIST, ON THIS RECORD TYPE, FOR THIS TENANT.
         *
         * The ids arrive from a form, which means they arrive from the caller.
         * Without this an answer could be written against another organisation's
         * field, or against a field belonging to a different record type — and
         * the value would then surface on a form nobody expected it on.
         *
         * Unknown ids are IGNORED and reported rather than refused: a stale form
         * naming a field somebody deleted a minute ago should save the rest of its
         * answers, not fail wholesale. A value that fails ITS OWN field's min/max or
         * pattern rule (Round 2) is treated the same way and for the same reason — see
         * `invalidReason()`.
         */
        $allowed = DB::table(self::FIELDS)
            ->where(function ($query) use ($tenantId) {
                $query->where('sub_institute_id', $tenantId)
                    ->orWhere('common_to_all', 1);
            })
            ->where('table_name', $recordTable)
            ->where('status', 1)
            ->where('is_deleted', 'N')
            ->get(['id', 'field_name', 'field_type', 'min_value', 'max_value', 'validation_pattern'])
            ->keyBy(fn ($field) => (int) $field->id);

        // Every answer is checked by the same rules the new Field settings uses (type, choices, dates, limits, formats): a dropdown answer that is not one of its choices, or a date
        // that is not a date, used to be stored as typed (FS-005). The choices are read once, with their "taken away" flag.
        $choices = $this->choicesFor($allowed->keys()->all());

        $saved = 0;
        $ignored = [];
        $invalid = [];
        $now = now();

        foreach ($answers as $fieldId => $value) {
            $fieldId = (int) $fieldId;
            $field = $allowed->get($fieldId);

            if ($field === null) {
                $ignored[] = $fieldId;
                continue;
            }

            $definition = $this->definitionOf($field, $recordTable, $tenantId, $choices[$fieldId] ?? []);
            $reason = $this->invalidReason($definition, $value);

            if ($reason !== null) {
                $invalid[$fieldId] = $reason;
                continue;
            }

            $value = AnswerValidator::normalise($definition, $value);

            /*
             * An upsert on the unique key, so two saves race into one row rather
             * than two the next read would have to choose between.
             */
            DB::table(self::VALUES)->updateOrInsert(
                [
                    'record_table' => $recordTable,
                    'record_id' => $recordId,
                    'field_id' => $fieldId,
                ],
                [
                    'sub_institute_id' => $tenantId,
                    'value' => $value === null || $value === '' ? null : (string) $value,
                    'updated_by' => $actorId,
                    'updated_at' => $now,
                    'created_at' => $now,
                ]
            );

            $saved++;
        }

        return ['saved' => $saved, 'ignored' => $ignored, 'invalid' => $invalid];
    }

    /**
     * Why this value cannot be saved against this field, or null when it can.
     *
     * An empty value is never invalid here — `required` is a separate, form-level
     * question this service does not answer, and a min/max/pattern rule on an
     * unanswered field would wrongly block clearing it.
     */
    private function invalidReason(FieldDefinition $field, mixed $value): ?string
    {
        // One set of rules for every kind of answer, shared with the new Field settings (App\Domain\Fields\AnswerValidator): an empty answer is always acceptable here (whether a field is
        // required is the form's question), a number is held to its limits, a date must be a date, a choice must be one of the field's live choices, and a free-form pattern that does not
        // compile REFUSES the answer instead of letting it through.
        return AnswerValidator::validate($field, $value);
    }

    /**
     * A definition of the old kind, as the shared validator wants to see it. Only what the rules look at is filled in; who may see or change the field is not this service's question.
     *
     * @param  list<array{value: string, label: string, active: bool}>  $choices
     */
    private function definitionOf(object $field, string $recordTable, int $tenantId, array $choices): FieldDefinition
    {
        $text = static fn (mixed $v): ?string => trim((string) ($v ?? '')) === '' ? null : trim((string) $v);

        return new FieldDefinition(
            id: (int) $field->id,
            entity: $recordTable,
            key: (string) ($field->field_name ?? ''),
            label: '',
            type: (string) $field->field_type,
            scope: 'org',
            ownerOrgId: $tenantId,
            state: 'active',
            required: false,
            sortOrder: 0,
            helpText: null,
            options: $choices,
            numberMin: $text($field->min_value ?? null),
            numberMax: $text($field->max_value ?? null),
            preset: null,
            pattern: $text($field->validation_pattern ?? null),
            viewRoles: [],
            editRoles: [],
            sensitive: false,
            section: null,
            legacyCommonToAll: false,
            originOrgId: null,
        );
    }

    /**
     * The choices of these fields WITH their "taken away" flag, for validation: a choice that was taken away still reads in an old answer but is refused for a new one.
     *
     * @param  array<int, mixed>  $fieldIds
     * @return array<int, list<array{value: string, label: string, active: bool}>>
     */
    private function choicesFor(array $fieldIds): array
    {
        if ($fieldIds === [] || ! Schema::hasTable(self::OPTIONS)) {
            return [];
        }

        $hasFlag = ColumnExists::has(self::OPTIONS, 'is_active');
        $out = [];

        foreach (DB::table(self::OPTIONS)->whereIn('field_id', $fieldIds)->orderBy('id')->get() as $row) {
            $out[(int) $row->field_id][] = [
                'value' => (string) $row->display_value,
                'label' => (string) $row->display_text,
                'active' => ! $hasFlag || (int) ($row->is_active ?? 1) === 1,
            ];
        }

        return $out;
    }

    /**
     * Whether custom fields can be used on this record type at all.
     *
     * The same allowlist the definition API enforces. Checked again here because
     * this is a second door to the same data, and a rule enforced at one door is
     * not a rule.
     */
    private function usable(string $recordTable): bool
    {
        return Schema::hasTable(self::FIELDS)
            && $this->registry->allowsCustomFieldTable($recordTable);
    }

    /**
     * Options for a set of fields, in one query.
     *
     * @param  array<int, mixed>  $fieldIds
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function optionsFor(array $fieldIds): array
    {
        if ($fieldIds === [] || ! Schema::hasTable(self::OPTIONS)) {
            return [];
        }

        $out = [];

        $hasFlag = ColumnExists::has(self::OPTIONS, 'is_active');

        foreach (DB::table(self::OPTIONS)->whereIn('field_id', $fieldIds)->orderBy('id')->get() as $row) {
            // A form offers only the live choices; one that was taken away is not offered again.
            if ($hasFlag && (int) ($row->is_active ?? 1) !== 1) {
                continue;
            }

            $out[(int) $row->field_id][] = [
                'display_text' => $row->display_text,
                'display_value' => $row->display_value,
            ];
        }

        return $out;
    }
}
