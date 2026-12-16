<?php

namespace App\Http\Controllers\Api\TaskManagement;

use App\Http\Controllers\Api\TaskManagement\Concerns\ResolvesTaskContext;
use App\Http\Controllers\Controller;
use App\Services\TaskManagement\TaskScheduleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * POST /task-management/schedule/batch (Docs/support-projects/CONTRACT.md D5, DT-16): several date moves as ONE act, for "Move dependents".
 *
 * ALL OR NOTHING. Each move is judged by the same service, with the same refusals, as the single route (`PUT /workspace/{id}/schedule`): the person's authority over THAT task, a
 * completed task, an ongoing responsibility, a date the source record owns, a pair of dates that contradict each other, a version that is no longer the stored one. If any move is
 * refused, NOTHING is written and the answer lists every move with its own reason; if all pass they are written in one transaction, and a failure while writing (somebody moved a task
 * between the check and the write) rolls every row and every event back. A move changes only the task it names: a date is never rewritten as a side effect.
 *
 * One audit event per task, all carrying the same batch id.
 *
 *   request  {via, moves: [{task_id, planned_start_date?, due_date?, expected?: {planned_start_date, due_date}}]}   1 to 100 moves; dates only (hours and times are not batch fields)
 *   success  200 {status:1, message, data: {batch_id, results: [{index, task_id, ok:true, moved:true, schedule}]}}
 *   refusal  422 (409 when any move is a stale version) {status:0, message, code:"batch_refused", results: [{index, task_id, ok, moved:false, status?, code?, message?, current?}]}
 */
class ScheduleBatchController extends Controller
{
    use ResolvesTaskContext;

    private const MAX_MOVES = 100;

    public function __construct(private readonly TaskScheduleService $schedule)
    {
    }

    public function store(Request $request)
    {
        $context = $this->taskContext($request);
        if (! is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            // A batch is always a versioned act: it says where it came from, and its dates are strict days.
            'via' => ['required', 'string', 'max:20', 'regex:/^[a-z][a-z_]*$/'],
            'moves' => 'required|array|min:1|max:' . self::MAX_MOVES,
            'moves.*' => 'array',
            'moves.*.task_id' => 'required|integer|min:1',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        $outcome = $this->schedule->batch($context, (string) $request->input('via'), array_values((array) $request->input('moves')));

        if ($outcome['ok']) {
            return $this->ok($outcome['message'], $outcome['data']);
        }

        return response()->json(['status' => 0, 'message' => $outcome['message']] + ($outcome['extra'] ?? []), $outcome['status']);
    }
}
