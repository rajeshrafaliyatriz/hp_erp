<?php

namespace App\Http\Controllers\Api\Fields;

use App\Services\Fields\ActorFactory;
use App\Services\Fields\EntityRegistry;
use App\Services\Fields\ValueStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * The ANSWERS to custom fields (`routes/fields.php`). These routes carry no Platform Services right on purpose: whoever may edit an employee fills in that employee's fields, and an HR
 * person never needs a right to Field settings for that. What a person may see or change is decided inside `ValueStore`: the organisation from the token, the record proven to be real and
 * theirs, the record's own rule, the field's own roles, and the answer's own rules.
 */
class FieldValueController extends FieldsController
{
    public function __construct(EntityRegistry $registry, ActorFactory $actors, private readonly ValueStore $values)
    {
        parent::__construct($registry, $actors);
    }

    /** `GET /resolve/{entity}/{surface}?record=`: the fields of one screen for this person, with the record's answers when asked. */
    public function resolve(Request $request, string $entity, string $surface): JsonResponse
    {
        try {
            $record = $request->query('record');

            return $this->success('Custom fields.', $this->values->form(
                $this->entity($entity),
                $this->actor($request),
                $surface,
                is_numeric($record) ? (int) $record : null,
            ));
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** `GET /values/{entity}?ids=1,2,3[&fields=11,12]`: the answers of a list of records, for every field the person may see in a list or only for the ones named. */
    public function batch(Request $request, string $entity): JsonResponse
    {
        try {
            $positive = static fn (string $csv): array => array_values(array_filter(array_map('intval', explode(',', $csv)), static fn (int $id): bool => $id > 0));
            $ids = $positive((string) $request->query('ids', ''));
            $only = array_slice($positive((string) $request->query('fields', '')), 0, 100);

            return $this->success('Custom field answers.', $this->values->batch($this->entity($entity), $this->actor($request), $ids, $only));
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** `GET /values/{entity}/{id}`: one record's answers. */
    public function record(Request $request, string $entity, int $id): JsonResponse
    {
        try {
            return $this->success('Custom field answers.', $this->values->record($this->entity($entity), $this->actor($request), $id));
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * `POST /values/{entity}/{id}`: saves the answers of one existing record. A field left out is left alone.
     *
     * HTTP 200 when at least one answer was kept (or none was sent); 422 when every answer that was sent was refused, so a screen never says "saved" over a refusal.
     */
    public function save(Request $request, string $entity, int $id): JsonResponse
    {
        try {
            $answers = $request->input('values');

            if (! is_array($answers)) {
                return $this->failure('Send the answers as an object of field id to answer.', 422, ['values' => ['Expected an object.']]);
            }

            $result = $this->values->save($this->entity($entity), $this->actor($request), $id, $answers);
            $refused = $result['invalid'];
            $reply = ['saved' => $result['saved'], 'ignored' => $result['ignored'], 'invalid' => $refused === [] ? new \stdClass() : $refused, 'warnings' => $result['warnings']];

            if ($answers !== [] && $result['saved'] === 0 && ($result['ignored'] !== [] || $refused !== [])) {
                $errors = [];

                foreach ($refused as $fieldId => $sentence) {
                    $errors['custom_fields.' . $fieldId] = [$sentence];
                }

                return response()->json([
                    'success' => false,
                    'message' => $refused !== [] ? 'None of the answers could be saved. Check the fields marked below.' : 'None of those fields belong on this record, so nothing was saved.',
                    'data' => $reply,
                    'errors' => $errors === [] ? null : $errors,
                ], 422);
            }

            return $this->success($result['saved'] > 0 ? 'Saved.' : 'Nothing to save.', $reply);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }
}
