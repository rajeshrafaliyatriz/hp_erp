<?php

namespace App\Http\Controllers\Platform;

use App\Services\Fields\EntityRegistry;
use App\Services\Fields\RecordLocator;
use App\Services\Platform\CustomFieldValues;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * The answers to custom fields, for one record.
 *
 * ── WHY THIS IS SEPARATE FROM `FieldConfigController` ───────────────────────
 *
 * That one manages DEFINITIONS and is administrator-only: deciding what fields
 * the organisation captures is an administrator's job. This one manages ANSWERS,
 * which is ordinary work — whoever may edit an employee may fill in that
 * employee's fields.
 *
 * They are in the same route group today, so both are administrator-gated. That
 * is the safe direction to start in and it is deliberately noted here: when the
 * employee form is opened to HR, this controller moves to a group that allows
 * them and `FieldConfigController` does not.
 *
 * ── THE RECORD TYPE IS ALWAYS CHECKED ───────────────────────────────────────
 *
 * `record_table` arrives from the caller and is validated against the registry
 * allowlist inside `CustomFieldValues`. Nothing here trusts it, and the
 * controller never interpolates it into a query.
 */
class CustomFieldValueController extends PlatformController
{
    public function __construct(
        private readonly CustomFieldValues $values,
        private readonly EntityRegistry $entities,
        private readonly RecordLocator $records,
    ) {
    }

    /**
     * The fields that apply to a record, with its current answers.
     *
     * Returns an empty list rather than a 404 when the record type has no fields:
     * "this organisation has defined none" is a normal answer, and a form that
     * treats it as an error would refuse to render for every tenant that has not
     * configured any.
     */
    public function show(Request $request, string $recordTable, int $recordId): JsonResponse
    {
        try {
            $scope = $this->scope($request);

            // Record 0 is "a record that is not saved yet" (an Add form): the organisation's field definitions, with no values. Nothing of any record is read.
            // Saving (store) still needs a real record of the caller's organisation.
            if ($recordId !== 0 && ! $this->recordBelongsToTenant($recordTable, $recordId, $scope->selectedInstituteId)) {
                return $this->failure('That record no longer exists.', 404);
            }

            return $this->success('Custom fields.', [
                'record_table' => $recordTable,
                'record_id' => $recordId,
                'fields' => $this->values->formFor($recordTable, $recordId, $scope->selectedInstituteId),
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Save a record's answers.
     *
     * `values` is `{field_id: value}`. A field left out is unchanged, not cleared.
     */
    public function store(Request $request, string $recordTable, int $recordId): JsonResponse
    {
        try {
            $scope = $this->scope($request);

            if (! $this->recordBelongsToTenant($recordTable, $recordId, $scope->selectedInstituteId)) {
                return $this->failure('That record no longer exists.', 404);
            }

            $answers = $request->input('values');

            if (! is_array($answers)) {
                return $this->failure('Send the answers as an object of field id to value.', 422, [
                    'values' => ['Expected an object.'],
                ]);
            }

            $result = $this->values->save(
                $recordTable,
                $recordId,
                $scope->selectedInstituteId,
                $answers,
                $scope->userId
            );

            /*
             * `ignored` is reported rather than swallowed.
             *
             * It means the form sent a field that no longer exists, or one
             * belonging to another record type or organisation. Silently dropping
             * those would make a stale form look like it saved everything.
             */
            // Every answer that was sent was refused (a field that is not this record's, or an answer its field will not take): that is not "Saved." (FS-020). The ones that were
            // kept still come back in `saved`, so a screen that sent three and had one refused says so.
            if ($answers !== [] && $result['saved'] === 0 && ($result['ignored'] !== [] || $result['invalid'] !== [])) {
                $errors = [];

                foreach ($result['invalid'] as $fieldId => $sentence) {
                    $errors['custom_fields.' . $fieldId] = [$sentence];
                }

                return response()->json([
                    'success' => false,
                    'message' => $result['invalid'] !== [] ? 'None of the answers could be saved. Check the fields marked.' : 'None of those fields belong on this record, so nothing was saved.',
                    'data' => $result,
                    'errors' => $errors === [] ? null : $errors,
                ], 422);
            }

            return $this->success('Saved.', $result);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Whether the record exists, is a real record (not deleted, not a group delegate's login) AND belongs to the caller's organisation.
     *
     * Without this an administrator could read or write custom field answers against a record in another tenant simply by changing the id in the URL: the values table would
     * happily store the row, and the answer would then appear on somebody else's employee. A cross-tenant id reads as 404, never 403: 403 would confirm the record exists somewhere,
     * which is a fact about another organisation.
     *
     * Which tables there are, and which column says whose a row is, comes from the ONE registry (`config/fields.php`); this used to be a second hand-kept list (FS-008), and ignored
     * `deleted_at` (FS-021).
     */
    private function recordBelongsToTenant(string $recordTable, int $recordId, int $tenantId): bool
    {
        $entity = $this->entities->findByTable($recordTable);

        return $entity !== null && $this->records->orgOf($entity, $recordId) === $tenantId;
    }
}
