<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Fields\Surface;
use App\Http\Controllers\Api\Fields\FieldsController;
use App\Http\Controllers\Api\Fields\FieldValueController;
use App\Services\Fields\ActorFactory;
use App\Services\Fields\EntityRegistry;
use App\Services\Fields\ValueStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * THE OLDER ADDRESS OF THE ANSWERS TO CUSTOM FIELDS: `/api/platform/fields/values/{record}/{id}`.
 *
 * It is kept for one reason. The front end that is in production on the day this back end is deployed still calls it (the new front end calls `/api/platform/field-settings/values/...`), and
 * the back end is deployed first. Until no deployed front end asks for it, it has to keep answering, in the shape it always answered in.
 *
 * ── IT IS AN ADAPTER, NOT A SECOND IMPLEMENTATION ───────────────────────────
 *
 * This used to be a second set of rules, and a weaker one: it knew nothing of a field's own roles, of a sensitive field, of "required", or of the record's own rule (only that the record
 * belonged to the organisation), it was gated by "view" on ANY Platform Services module row, and it took the organisation from `scope()`, which lets a platform owner name any organisation
 * in a header. A role given one module row to open Workflows could therefore have read an HR-only answer to an employee, and overwritten it.
 *
 * Now every decision (who is asking, which record, may this person see or change it, which fields, whether an answer is acceptable) is made by the SAME `ValueStore` the new routes use, with
 * the organisation from the token and from nothing the caller typed (rule R5). Only the shape of the reply is the older one.
 *
 * When no deployed front end calls these two routes any more, delete this file, the two routes in `routes/platform.php` and `App\Services\Platform\CustomFieldValues`.
 */
class CustomFieldValueController extends FieldsController
{
    public function __construct(EntityRegistry $registry, ActorFactory $actors, private readonly ValueStore $values)
    {
        parent::__construct($registry, $actors);
    }

    /**
     * The fields that apply to a record, with its current answers, in the older reply shape.
     *
     * Record 0 is "a record that is not saved yet" (an Add form): the fields this person is asked on a new record, with no answers. Any other id has to be a real record this person may change:
     * a cross-organisation id, a deleted record and one the person's role may not open all read as "not found".
     */
    public function show(Request $request, string $recordTable, int $recordId): JsonResponse
    {
        try {
            $entity = $this->entity($recordTable);
            $form = $this->values->form($entity, $this->actor($request), $recordId === 0 ? Surface::CREATE : Surface::EDIT, $recordId === 0 ? null : $recordId);
            $fields = [];

            foreach (array_values($form['fields']) as $position => $field) {
                $fields[] = $this->older($field, $position + 1);
            }

            return $this->success('Custom fields.', ['record_table' => $recordTable, 'record_id' => $recordId, 'fields' => $fields]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * Saves a record's answers: the same save as `POST /api/platform/field-settings/values/{record}/{id}`, whose reply (`saved`, `ignored`, `invalid`, and `warnings` as well) is the older
     * reply plus one key. `values` is `{field_id: value}`; a field left out is left alone.
     */
    public function store(Request $request, string $recordTable, int $recordId): JsonResponse
    {
        return app(FieldValueController::class)->save($request, $recordTable, $recordId);
    }

    /**
     * One field as the older screens read it (`field_name`, `field_label`, `options[].display_text`, ...).
     *
     * The older screens know seven kinds of field; the newer ones add a few. A yes / no is offered as a two-choice list, and a phone number, an e-mail address and a pick-several are drawn
     * as a plain text box by an older screen: the answer is still checked by its own rule on the server, which is the point of the adapter.
     *
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>
     */
    private function older(array $field, int $position): array
    {
        $type = (string) $field['type'];
        $olderType = match ($type) {
            'text', 'textarea', 'number', 'date', 'dropdown', 'checkbox', 'file' => $type,
            'yesno' => 'dropdown',
            default => 'text',
        };

        $options = $type === 'yesno'
            ? [['display_text' => 'Yes', 'display_value' => 'yes'], ['display_text' => 'No', 'display_value' => 'no']]
            : array_map(static fn (array $option): array => ['display_text' => $option['label'], 'display_value' => $option['value']], (array) ($field['options'] ?? []));

        return [
            'id' => $field['id'],
            'field_name' => $field['key'],
            'field_label' => $field['label'],
            'field_type' => $olderType,
            'field_message' => $field['help_text'],
            'required' => (bool) $field['required'],
            'sort_order' => $position,
            'min_value' => $field['number_min'],
            'max_value' => $field['number_max'],
            'validation_pattern' => null,
            'options' => $options,
            'value' => $field['value'] ?? null,
        ];
    }
}
