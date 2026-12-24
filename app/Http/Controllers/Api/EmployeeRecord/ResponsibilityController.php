<?php

namespace App\Http\Controllers\Api\EmployeeRecord;

use App\Domain\EmployeeRecord\Access;
use App\Domain\EmployeeRecord\Refusal;
use App\Domain\EmployeeRecord\ResponsibilityRules;
use App\Domain\EmployeeRecord\Responsibilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The level of responsibility and the responsibilities of an employee (CONTRACT 4.3):
 *
 *   GET    api/employee-record/{id}/responsibility                     the person, their managers and HR (Access::READ): the level, the seven levels, the items, `can_edit`, `max`
 *   PUT    api/employee-record/{id}/level                              admin, HR (route middleware `profile:admin,hr` and Access::WRITE): `{level: 1..7 | null}`
 *   POST   api/employee-record/{id}/responsibilities                   admin, HR
 *   PUT    api/employee-record/{id}/responsibilities/{rid}             admin, HR
 *   DELETE api/employee-record/{id}/responsibilities/{rid}             admin, HR
 *
 * The rules live in ResponsibilityRules and Responsibilities; this class only asks Access, calls them and turns a Refusal into the one plain sentence the person is shown.
 */
class ResponsibilityController extends EmployeeRecordController
{
    public function __construct(private readonly Responsibilities $responsibilities)
    {
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $grant = $this->guard($request, $id, Access::READ);

        if ($grant instanceof JsonResponse) {
            return $grant;
        }

        return $this->ok('Responsibilities loaded.', $this->responsibilities->read($grant));
    }

    public function setLevel(Request $request, string $id): JsonResponse
    {
        $grant = $this->guard($request, $id, Access::WRITE);

        if ($grant instanceof JsonResponse) {
            return $grant;
        }

        // The key must be there: a body without it is a mistake, not a request to clear the level (that is `{"level": null}`).
        if (! array_key_exists('level', $request->all())) {
            return $this->refuse('Choose a level from 1 to 7, or clear it.', 422, ['level' => ['Choose a level from 1 to 7, or clear it.']]);
        }

        try {
            return $this->ok('Level of responsibility saved.', ['level' => $this->responsibilities->setLevel($grant, $request->input('level'))]);
        } catch (Refusal $refusal) {
            return $this->refuse($refusal->getMessage(), $refusal->status, $refusal->errors);
        }
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $grant = $this->guard($request, $id, Access::WRITE);

        if ($grant instanceof JsonResponse) {
            return $grant;
        }

        try {
            return $this->ok('Responsibility added.', ['item' => $this->responsibilities->add($grant, $this->body($request))], 201);
        } catch (Refusal $refusal) {
            return $this->refuse($refusal->getMessage(), $refusal->status, $refusal->errors);
        }
    }

    public function update(Request $request, string $id, string $rid): JsonResponse
    {
        $grant = $this->guard($request, $id, Access::WRITE);

        if ($grant instanceof JsonResponse) {
            return $grant;
        }

        try {
            return $this->ok('Responsibility saved.', ['item' => $this->responsibilities->update($grant, $this->wholeNumber($rid), $this->body($request))]);
        } catch (Refusal $refusal) {
            return $this->refuse($refusal->getMessage(), $refusal->status, $refusal->errors);
        }
    }

    public function destroy(Request $request, string $id, string $rid): JsonResponse
    {
        $grant = $this->guard($request, $id, Access::WRITE);

        if ($grant instanceof JsonResponse) {
            return $grant;
        }

        try {
            $this->responsibilities->remove($grant, $this->wholeNumber($rid));

            return $this->ok('Responsibility removed.');
        } catch (Refusal $refusal) {
            return $this->refuse($refusal->getMessage(), $refusal->status, $refusal->errors);
        }
    }

    /** Only the details of a responsibility are read from the body; the person, the organisation and the author are never taken from it. @return array<string, mixed> */
    private function body(Request $request): array
    {
        return $request->only(ResponsibilityRules::FIELDS);
    }
}
