<?php

namespace App\Http\Controllers\Api\EmployeeRecord;

use App\Domain\EmployeeRecord\Options;
use Illuminate\Http\JsonResponse;

/**
 * GET api/employee-record/options (CONTRACT 4.1): the fixed lists the Employee record screens choose from. Any signed-in person may read them (they hold nothing about anybody): the
 * route's `api.token` middleware is the only gate, and nothing here reads the database.
 */
class OptionsController extends EmployeeRecordController
{
    public function show(): JsonResponse
    {
        return $this->ok('Options loaded.', Options::all());
    }
}
