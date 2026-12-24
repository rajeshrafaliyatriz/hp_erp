<?php

namespace App\Http\Controllers\Api\EmployeeRecord;

use App\Domain\EmployeeRecord\Access;
use App\Domain\EmployeeRecord\EmergencyContacts;
use App\Domain\EmployeeRecord\EmergencyContactRules;
use App\Domain\EmployeeRecord\Options;
use App\Domain\EmployeeRecord\RecordSchema;
use App\Domain\EmployeeRecord\Refusal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The emergency contacts of an employee (CONTRACT 4.2):
 *
 *   GET    api/employee-record/{id}/emergency-contacts                  the person, their managers and HR (Access::READ); `can_edit` says whether this caller may change them
 *   POST   api/employee-record/{id}/emergency-contacts                  admin, HR, or the person themselves (Access::WRITE_OR_SELF)
 *   PUT    api/employee-record/{id}/emergency-contacts/{contactId}      the same
 *   DELETE api/employee-record/{id}/emergency-contacts/{contactId}      the same
 *
 * The rules live in EmergencyContactRules and EmergencyContacts; this class only asks Access, calls them and turns a Refusal into the one plain sentence the person is shown.
 */
class EmergencyContactController extends EmployeeRecordController
{
    public function __construct(private readonly EmergencyContacts $contacts)
    {
    }

    public function index(Request $request, string $id): JsonResponse
    {
        $grant = $this->guard($request, $id, Access::READ);

        if ($grant instanceof JsonResponse) {
            return $grant;
        }

        return $this->ok('Emergency contacts loaded.', [
            'items' => $this->contacts->list($grant->tenantId, $grant->personId),
            'can_edit' => $grant->canWriteOrSelf() && RecordSchema::hasEmergencyContacts(),
            'max' => Options::MAX_EMERGENCY_CONTACTS,
        ]);
    }

    public function store(Request $request, string $id): JsonResponse
    {
        $grant = $this->guard($request, $id, Access::WRITE_OR_SELF);

        if ($grant instanceof JsonResponse) {
            return $grant;
        }

        try {
            return $this->ok('Emergency contact added.', ['item' => $this->contacts->add($grant, $this->body($request))], 201);
        } catch (Refusal $refusal) {
            return $this->refuse($refusal->getMessage(), $refusal->status, $refusal->errors);
        }
    }

    public function update(Request $request, string $id, string $contactId): JsonResponse
    {
        $grant = $this->guard($request, $id, Access::WRITE_OR_SELF);

        if ($grant instanceof JsonResponse) {
            return $grant;
        }

        try {
            return $this->ok('Emergency contact saved.', ['item' => $this->contacts->update($grant, $this->wholeNumber($contactId), $this->body($request))]);
        } catch (Refusal $refusal) {
            return $this->refuse($refusal->getMessage(), $refusal->status, $refusal->errors);
        }
    }

    public function destroy(Request $request, string $id, string $contactId): JsonResponse
    {
        $grant = $this->guard($request, $id, Access::WRITE_OR_SELF);

        if ($grant instanceof JsonResponse) {
            return $grant;
        }

        try {
            $this->contacts->remove($grant, $this->wholeNumber($contactId));

            return $this->ok('Emergency contact removed.');
        } catch (Refusal $refusal) {
            return $this->refuse($refusal->getMessage(), $refusal->status, $refusal->errors);
        }
    }

    /** Only the details of a contact are read from the body; the person, the organisation and the author are never taken from it. @return array<string, mixed> */
    private function body(Request $request): array
    {
        return $request->only(EmergencyContactRules::FIELDS);
    }
}
