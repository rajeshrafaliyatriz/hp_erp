<?php

namespace App\Http\Controllers\Api\EmployeeRecord;

use App\Domain\EmployeeRecord\Access;
use App\Domain\EmployeeRecord\HistoryReader;
use App\Domain\EmployeeRecord\Refusal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The history of an employee's record (CONTRACT 4.6):
 *
 *   GET api/employee-record/{id}/history?cursor=&group=     the person, their managers and HR (Access::READ)
 *
 * Read only. 30 items a page, newest first; `cursor` is the `next_cursor` of the page before, `group` limits the list to one of the nine groups. The transfer reasons are only in the answer
 * for HR (administrators, HR, executives, auditors).
 */
class HistoryController extends EmployeeRecordController
{
    public function __construct(private readonly HistoryReader $history)
    {
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $grant = $this->guard($request, $id, Access::READ);

        if ($grant instanceof JsonResponse) {
            return $grant;
        }

        $cursor = $request->query('cursor');
        $group = $request->query('group');

        // `?group[]=x` is not a group and `?cursor[]=x` is not a marker; both are answered like any other value that is not one.
        if ($group !== null && ! is_string($group)) {
            return $this->refuse('Choose one of the listed groups.', 422, ['group' => ['Choose one of the listed groups.']]);
        }

        if ($cursor !== null && ! is_string($cursor)) {
            return $this->refuse('The page marker is not valid.', 422, ['cursor' => ['The page marker is not valid.']]);
        }

        try {
            return $this->ok('History loaded.', $this->history->read($grant, $cursor, $group));
        } catch (Refusal $refusal) {
            return $this->refuse($refusal->getMessage(), $refusal->status, $refusal->errors);
        }
    }
}
