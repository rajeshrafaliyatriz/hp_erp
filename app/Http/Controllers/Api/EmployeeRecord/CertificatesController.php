<?php

namespace App\Http\Controllers\Api\EmployeeRecord;

use App\Domain\EmployeeRecord\Access;
use App\Domain\EmployeeRecord\CertificatesReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The certificates of an employee, from the Learning area, the competency register and the Document Library, as one list (CONTRACT 4.5):
 *
 *   GET api/employee-record/{id}/certificates     the person, their managers and HR (Access::READ)
 *
 * Read only. The files are downloaded through the `download.path` of each item, with the bearer header, by the route that owns the file (Learning, the competency register, the Library).
 */
class CertificatesController extends EmployeeRecordController
{
    public function __construct(private readonly CertificatesReader $certificates)
    {
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $grant = $this->guard($request, $id, Access::READ);

        if ($grant instanceof JsonResponse) {
            return $grant;
        }

        return $this->ok('Certificates loaded.', $this->certificates->read($grant));
    }
}
