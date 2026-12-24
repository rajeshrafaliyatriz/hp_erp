<?php

namespace App\Http\Controllers\Api\EmployeeRecord;

use App\Domain\EmployeeRecord\Access;
use App\Domain\EmployeeRecord\ReportingReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Who an employee reports to and who reports to them (CONTRACT 4.4):
 *
 *   GET api/employee-record/{id}/reporting     the person, their managers and HR (Access::READ)
 *
 * Read only: the manager and the method are changed through the Employee Directory (`PUT api/employees-management/{id}`) and the reporting-line screen, as before.
 */
class ReportingController extends EmployeeRecordController
{
    public function __construct(private readonly ReportingReader $reporting)
    {
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $grant = $this->guard($request, $id, Access::READ);

        if ($grant instanceof JsonResponse) {
            return $grant;
        }

        return $this->ok('Reporting loaded.', $this->reporting->read($grant));
    }
}
