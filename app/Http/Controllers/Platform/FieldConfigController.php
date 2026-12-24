<?php

namespace App\Http\Controllers\Platform;

use App\Services\Fields\ActorFactory;
use App\Services\Fields\EntityRegistry;
use App\Services\Fields\FieldRights;
use App\Services\Platform\PlatformRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Custom fields, over the `tblcustom_fields` table that has existed for a year with no
 * API in front of it.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * THE ALLOWLIST, AND WHY IT IS THE POINT OF THIS CLASS
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * LMS K-12's equivalent, `CustomFieldApiController::ensureColumnExists()`, runs
 *
 *     ALTER TABLE <table_name> ADD COLUMN <field_name> VARCHAR NULL
 *
 * where `table_name` is validated only as `required|string|max:50`. There is no
 * allowlist. Any authorised caller can add a column to ANY table in that schema —
 * including the ones holding credentials and rights — and because the DDL is global
 * while the field row is tenant-scoped, one tenant's configuration silently alters
 * every tenant's table.
 *
 * This port does not do that. `config('platform_services.custom_field_tables')` names
 * the tables a field may be attached to, and a request naming anything else is refused
 * whatever it claims. The list is deliberately short — one table — because the honest
 * default is that nothing is writable until somebody has thought about it.
 *
 * ── AND IT STILL DOES NOT RUN DDL ───────────────────────────────────────────
 *
 * Even allowlisted, this controller adds no columns. `tblcustom_fields` describes a
 * field and `tblfields_data` holds its options; the VALUES live in the existing
 * key-value store the legacy screens already use. Adding a real column per custom field
 * is a schema change per tenant per field, which is how a product ends up unable to
 * migrate. The allowlist exists to bound a future that needs it, not to enable one now.
 */
class FieldConfigController extends PlatformController
{
    private const TABLE = 'tblcustom_fields';
    private const OPTIONS = 'tblfields_data';

    /** What `field_type` may be. Anything else has no renderer on either side. */
    private const TYPES = ['text', 'textarea', 'number', 'date', 'checkbox', 'dropdown', 'file'];

    /** The types that carry a list of options. */
    private const OPTION_TYPES = ['checkbox', 'dropdown'];

    public function __construct(
        private readonly PlatformRegistry $registry,
        private readonly EntityRegistry $entities,
        private readonly ActorFactory $actors,
        private readonly FieldRights $rights,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        try {
            $scope = $this->scope($request);
            $module = trim((string) $request->input('module', ''));

            if (! Schema::hasTable(self::TABLE)) {
                return $this->success('Custom fields.', ['rows' => [], 'installed' => false, 'tables' => []]);
            }

            /*
             * A DECENTRALIZED TAB SEES ONLY ITS OWN MODULE'S TABLES.
             *
             * An empty `$tableNames` (a module with nothing allowlisted, e.g. Talent)
             * is not an error — `whereIn('table_name', [])` correctly returns no rows,
             * and the screen shows the honest "nothing configured for this module yet"
             * state rather than the whole platform's fields.
             */
            $tableNames = $module !== '' ? $this->registry->customFieldTableNamesOfModule($module) : null;

            $rows = DB::table(self::TABLE)
                /*
                 * `common_to_all` rows belong to the platform, not to a tenant, and are
                 * readable by every organisation. They are returned with `editable`
                 * false rather than hidden: a field somebody can see on a form and
                 * cannot find on this screen reads as a missing feature.
                 */
                ->where(function ($query) use ($scope) {
                    $query->where('sub_institute_id', $scope->selectedInstituteId)
                        ->orWhere('common_to_all', 1);
                })
                ->where('status', 1)
                ->where('is_deleted', 'N')
                ->when($tableNames !== null, fn ($query) => $query->whereIn('table_name', $tableNames))
                ->orderBy('table_name')
                ->orderBy('sort_order')
                ->get();

            // Only the records this person may open Field settings for: the route's own gate lets in a holder of the view verb on ANY module row (FS-022).
            $actor = $this->actors->fromRequest($request);
            $rows = $rows->filter(function ($row) use ($actor) {
                $entity = $this->entities->findByTable((string) $row->table_name);

                return $actor !== null && $entity !== null && $this->rights->allows($actor, 'view', $entity);
            })->values();

            $options = $this->optionsFor($rows->pluck('id')->all());

            return $this->success('Custom fields.', [
                'installed' => true,
                'tables' => $this->registry->customFieldTableOptions($module !== '' ? $module : null),
                'rows' => $rows->map(fn ($row) => [
                    'id' => (int) $row->id,
                    'table_name' => $row->table_name,
                    'table_alias' => $row->table_alias,
                    'field_name' => $row->field_name,
                    'field_label' => $row->field_label,
                    'column_header' => $row->column_header,
                    'field_type' => $row->field_type,
                    'field_message' => $row->field_message,
                    'user_type' => $row->user_type,
                    'required' => (bool) $row->required,
                    'common_to_all' => (bool) $row->common_to_all,
                    'sort_order' => (int) $row->sort_order,
                    'tab_sort_order' => $row->tab_sort_order === null ? null : (int) $row->tab_sort_order,
                    'file_size_max' => $row->file_size_max,
                    'min_value' => $row->min_value ?? null,
                    'max_value' => $row->max_value ?? null,
                    'validation_pattern' => $row->validation_pattern ?? null,
                    // A platform-wide field is not this organisation's to change.
                    'editable' => ! (bool) $row->common_to_all,
                    'options' => $options[(int) $row->id] ?? [],
                ])->all(),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function store(Request $request): JsonResponse
    {
        try {
            $scope = $this->scope($request);

            $table = trim((string) $request->input('table_name', ''));

            // THE GATE. See the class note.
            if (! $this->registry->allowsCustomFieldTable($table)) {
                return $this->failure(
                    'Custom fields cannot be added to that record.',
                    422,
                    ['table_name' => ['This platform does not allow custom fields on "' . $table . '".']]
                );
            }

            if ($denied = $this->refuseUnlessMay($request, 'add', $table)) {
                return $denied;
            }

            $problem = $this->validateField($request);

            if ($problem !== null) {
                return $this->failure($problem, 422, ['field' => [$problem]]);
            }

            $fieldName = $this->slug((string) $request->input('field_name'));

            $clash = DB::table(self::TABLE)
                ->where('table_name', $table)
                ->where('field_name', $fieldName)
                ->where('is_deleted', 'N')
                ->where(function ($query) use ($scope) {
                    $query->where('sub_institute_id', $scope->selectedInstituteId)
                        ->orWhere('common_to_all', 1);
                })
                ->exists();

            if ($clash) {
                return $this->failure('A field with that name already exists on this record.', 422, [
                    'field_name' => ['Already in use.'],
                ]);
            }

            $id = DB::table(self::TABLE)->insertGetId([
                'table_name' => $table,
                'table_alias' => $this->text($request, 'table_alias', 10),
                'field_name' => $fieldName,
                'field_label' => $this->text($request, 'field_label', 50),
                'column_header' => $this->text($request, 'column_header', 50),
                'field_type' => (string) $request->input('field_type'),
                'field_message' => $this->text($request, 'field_message', 50),
                'user_type' => $this->text($request, 'user_type', 50),
                'file_size_max' => $this->text($request, 'file_size_max', 50),
                'required' => (int) (bool) $request->input('required', false),
                ...$this->validationRuleColumns($request, (string) $request->input('field_type')),
                // NOT settable by a tenant. A platform-wide field affects every
                // organisation, and this endpoint is scoped to one.
                'common_to_all' => 0,
                'sort_order' => (int) $request->input('sort_order', 0),
                'tab_sort_order' => $request->input('tab_sort_order') === null
                    ? null
                    : (int) $request->input('tab_sort_order'),
                'status' => 1,
                'is_deleted' => 'N',
                'sub_institute_id' => $scope->selectedInstituteId,
                'created_by' => $scope->userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->replaceOptions($id, $request);

            return $this->success('Field added.', ['id' => $id], 201);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function update(Request $request, int $id): JsonResponse
    {
        try {
            $scope = $this->scope($request);
            $row = $this->ownRow($scope->selectedInstituteId, $id);

            if ($row === null) {
                return $this->failure('That field no longer exists.', 404);
            }

            if ($denied = $this->refuseUnlessMay($request, 'edit', (string) $row->table_name)) {
                return $denied;
            }

            $problem = $this->validateField($request, $row);

            if ($problem !== null) {
                return $this->failure($problem, 422, ['field' => [$problem]]);
            }

            /*
             * `table_name`, `field_name` and `field_type` are NOT editable.
             *
             * Every one of them changes what stored values mean. Renaming a field is
             * orphaning its data; changing a text field to a dropdown makes every
             * existing value invalid. Delete and re-create is the honest path, and it is
             * honest precisely because it makes the data loss visible.
             *
             * ONLY THE COLUMNS THE REQUEST CARRIES ARE WRITTEN (FS-027). A drag-reorder sends nothing but
             * `sort_order`; writing the other columns from the request as well erased the field's help
             * text, its header text, its file-size limit and its minimum, maximum and pattern.
             */
            $set = ['updated_by' => $scope->userId, 'updated_at' => now()];

            if ($request->has('field_label')) {
                $set['field_label'] = $this->text($request, 'field_label', 50) ?? $row->field_label;
            }

            foreach (['column_header', 'field_message', 'file_size_max'] as $column) {
                if ($request->has($column)) {
                    $set[$column] = $this->text($request, $column, 50);
                }
            }

            if ($request->has('required')) {
                $set['required'] = (int) (bool) $request->input('required');
            }

            // `field_type` is fixed at creation (see the note above on why), so the rule columns are
            // always resolved against the ROW's own type, never a type the request could smuggle in on an edit.
            $rules = $this->validationRuleColumns($request, $row->field_type);

            foreach (['min_value', 'max_value', 'validation_pattern'] as $column) {
                if ($request->has($column)) {
                    $set[$column] = $rules[$column];
                }
            }

            if ($request->has('sort_order')) {
                $set['sort_order'] = (int) $request->input('sort_order');
            }

            if ($request->input('tab_sort_order') !== null) {
                $set['tab_sort_order'] = (int) $request->input('tab_sort_order');
            }

            DB::table(self::TABLE)->where('id', $id)->update($set);

            if ($request->has('options')) {
                $this->replaceOptions($id, $request);
            }

            return $this->success('Field updated.', ['id' => $id]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Soft delete, matching what the legacy screens do.
     *
     * The row stays so any value already captured against it can still be explained.
     * A hard delete would leave stored values pointing at a field nobody can name.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        try {
            $scope = $this->scope($request);

            $row = $this->ownRow($scope->selectedInstituteId, $id);

            if ($row === null) {
                return $this->failure('That field no longer exists.', 404);
            }

            if ($denied = $this->refuseUnlessMay($request, 'delete', (string) $row->table_name)) {
                return $denied;
            }

            DB::table(self::TABLE)->where('id', $id)->update([
                'status' => 0,
                'is_deleted' => 'Y',
                'deleted_by' => $scope->userId,
                'updated_at' => now(),
            ] + (\App\Services\Fields\FieldSchema::editorReady() ? ['live_key' => null] : []));   // a removed field frees its name: the unique key covers live fields only

            return $this->success('Field removed.', ['deleted' => $id]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * May this person do `$verb` to the fields of THIS kind of record? Asked per record, not per route (FS-004, FS-022): the route's own gate needs only the `view` verb on ANY
     * module row, so a holder of view on the CRM row could add or remove a field on the employee. The same question the new Field settings API asks (`FieldRights`).
     */
    private function refuseUnlessMay(Request $request, string $verb, string $table): ?JsonResponse
    {
        $entity = $this->entities->findByTable($table);
        $actor = $this->actors->fromRequest($request);

        if ($entity !== null && $actor !== null && $this->rights->allows($actor, $verb, $entity)) {
            return null;
        }

        return $this->failure('Your role can look at Field settings for this record but not change them. Ask your administrator.', 403);
    }

    /**
     * This organisation's own, editable row.
     *
     * A `common_to_all` row is excluded here even though `index` returns it: readable
     * and writable are different questions, and one tenant editing a platform-wide
     * field would change it for everybody.
     */
    private function ownRow(int $tenantId, int $id): ?object
    {
        return DB::table(self::TABLE)
            ->where('id', $id)
            ->where('sub_institute_id', $tenantId)
            ->where('common_to_all', 0)
            ->where('is_deleted', 'N')
            ->first();
    }

    private function validateField(Request $request, ?object $existing = null): ?string
    {
        $type = (string) $request->input('field_type', $existing->field_type ?? '');

        if ($existing === null) {
            if (trim((string) $request->input('field_name', '')) === '') {
                return 'A field needs a name.';
            }

            if (trim((string) $request->input('field_label', '')) === '') {
                return 'A field needs a label.';
            }

            if (! in_array($type, self::TYPES, true)) {
                return 'That is not a field type this platform can render.';
            }
        }

        if ($type === 'number' && ($request->has('min_value') || $request->has('max_value'))) {
            $min = $request->input('min_value');
            $max = $request->input('max_value');

            if ($min !== null && $min !== '' && ! is_numeric($min)) {
                return 'The minimum must be a number.';
            }

            if ($max !== null && $max !== '' && ! is_numeric($max)) {
                return 'The maximum must be a number.';
            }

            if ($min !== null && $min !== '' && $max !== null && $max !== '' && (float) $min > (float) $max) {
                return 'The minimum cannot be greater than the maximum.';
            }
        }

        if (in_array($type, ['text', 'textarea'], true) && $request->filled('validation_pattern')) {
            if (! self::isValidPattern((string) $request->input('validation_pattern'))) {
                return 'That pattern is not a valid regular expression.';
            }
        }

        if (in_array($type, self::OPTION_TYPES, true)) {
            $options = $request->input('options', $existing === null ? [] : null);

            // On an edit, absent options mean unchanged — only a supplied empty list is
            // a problem.
            if ($options !== null) {
                if (! is_array($options) || count($options) === 0) {
                    return 'A ' . $type . ' field needs at least one option.';
                }

                foreach (array_values($options) as $index => $option) {
                    $label = trim((string) ($option['display_text'] ?? ''));
                    $value = trim((string) ($option['display_value'] ?? ''));

                    if ($label === '' || $value === '') {
                        return 'Option ' . ($index + 1) . ' needs both a label and a value.';
                    }
                }
            }
        }

        return null;
    }

    /**
     * Options are replaced wholesale, inside a transaction.
     *
     * Delete-then-insert rather than a diff: the list is short, ordering is positional,
     * and a diff would have to answer "is this the same option renamed, or a new one"
     * with no stable id to answer it from.
     */
    private function replaceOptions(int $fieldId, Request $request): void
    {
        if (! Schema::hasTable(self::OPTIONS)) {
            return;
        }

        $options = $request->input('options', []);

        if (! is_array($options)) {
            return;
        }

        DB::transaction(function () use ($fieldId, $options) {
            DB::table(self::OPTIONS)->where('field_id', $fieldId)->delete();

            foreach ($options as $option) {
                $label = trim((string) ($option['display_text'] ?? ''));
                $value = trim((string) ($option['display_value'] ?? ''));

                if ($label === '' || $value === '') {
                    continue;
                }

                DB::table(self::OPTIONS)->insert([
                    'field_id' => $fieldId,
                    'display_text' => mb_substr($label, 0, 50),
                    'display_value' => mb_substr($value, 0, 50),
                ]);
            }
        });
    }

    /**
     * Options for a page of fields, in one query.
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

        foreach (DB::table(self::OPTIONS)->whereIn('field_id', $fieldIds)->get() as $row) {
            $out[(int) $row->field_id][] = [
                'id' => (int) $row->id,
                'display_text' => $row->display_text,
                'display_value' => $row->display_value,
            ];
        }

        return $out;
    }

    /** A column-safe identifier. Never interpolated into SQL, but kept clean anyway. */
    private function slug(string $value): string
    {
        return mb_substr(preg_replace('/[^a-z0-9_]/', '', strtolower(str_replace(' ', '_', trim($value)))) ?? '', 0, 50);
    }

    private function text(Request $request, string $key, int $max): ?string
    {
        $value = trim((string) $request->input($key, ''));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    /**
     * `min_value`/`max_value`/`validation_pattern` for the row being written, scoped to
     * the field's OWN type — a `number` field's min/max are meaningless on a `text`
     * field and vice versa, so writing all three columns unconditionally would let a
     * request set a rule the renderer on the other side has no way to apply.
     *
     * @return array<string, string|null>
     */
    private function validationRuleColumns(Request $request, string $type): array
    {
        if ($type === 'number') {
            return [
                'min_value' => $this->text($request, 'min_value', 32),
                'max_value' => $this->text($request, 'max_value', 32),
                'validation_pattern' => null,
            ];
        }

        if (in_array($type, ['text', 'textarea'], true)) {
            return [
                'min_value' => null,
                'max_value' => null,
                'validation_pattern' => $this->text($request, 'validation_pattern', 191),
            ];
        }

        return ['min_value' => null, 'max_value' => null, 'validation_pattern' => null];
    }

    /**
     * Whether a string compiles as a PCRE pattern.
     *
     * Delimiter-free by convention here — see the migration's note on
     * `validation_pattern` — so this wraps it in the same `#...#u` `CustomFieldValues`
     * will use to actually test a value, rather than validating a shape the value-time
     * check does not use.
     */
    public static function isValidPattern(string $pattern): bool
    {
        return @preg_match('#' . str_replace('#', '\#', $pattern) . '#u', '') !== false;
    }
}
