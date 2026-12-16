<?php

namespace App\Http\Controllers\Api\Fields;

use App\Services\Fields\ActorFactory;
use App\Services\Fields\EntityRegistry;
use App\Services\Fields\FieldService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Making and changing the DEFINITIONS of custom fields (`routes/fields.php`). Every method is a thin door onto `FieldService`, which holds the rules; the route has already checked that the
 * person holds the Field settings verb, and the service checks it again for THIS kind of record.
 *
 * Nothing is ever deleted: "hide" keeps the field and every answer.
 */
class FieldDefinitionController extends FieldsController
{
    public function __construct(EntityRegistry $registry, ActorFactory $actors, private readonly FieldService $service)
    {
        parent::__construct($registry, $actors);
    }

    public function store(Request $request): JsonResponse
    {
        try {
            $id = $this->service->create($this->actor($request), $this->entity((string) $request->input('entity', '')), $request->all());

            return $this->success('Field added.', ['id' => $id], 201);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function update(Request $request, int $id): JsonResponse
    {
        try {
            return $this->success('Field updated.', ['id' => $this->service->update($this->actor($request), $id, $request->all())]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function hide(Request $request, int $id): JsonResponse
    {
        try {
            return $this->success('Field hidden. Everything already saved in it is kept.', ['id' => $this->service->hide($this->actor($request), $id)]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function show(Request $request, int $id): JsonResponse
    {
        try {
            return $this->success('Field shown again.', ['id' => $this->service->show($this->actor($request), $id)]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function move(Request $request, int $id): JsonResponse
    {
        try {
            return $this->success('Field moved.', ['id' => $this->service->move($this->actor($request), $id, (string) $request->input('direction', ''))]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** `POST /fields/{id}/offer`: `?dry=1` says what would happen and changes nothing. */
    public function offer(Request $request, int $id): JsonResponse
    {
        try {
            $dry = $request->boolean('dry');
            $result = $this->service->offer($this->actor($request), $id, $dry);

            return $dry
                ? $this->success('This is what offering the field would do. Nothing was changed.', $result)
                : $this->success('Field offered to every organisation. Each one decides whether to use it.', ['id' => $result]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function withdraw(Request $request, int $id): JsonResponse
    {
        try {
            return $this->success('Field taken back.', ['id' => $this->service->withdraw($this->actor($request), $id)]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** `POST /fields/{id}/org-state`: this organisation switches an offered field on or off for itself. */
    public function orgState(Request $request, int $id): JsonResponse
    {
        try {
            $result = $this->service->setOrgState($this->actor($request), $id, $request->boolean('enabled'));

            return $this->success($result['enabled'] ? 'Field switched on for your organisation.' : 'Field switched off for your organisation. Answers already saved are kept.', $result);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    public function impact(Request $request, int $id): JsonResponse
    {
        try {
            return $this->success('Saved answers.', ['answers' => $this->service->impact($this->actor($request), $id)]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }
}
