<?php

namespace App\Http\Controllers\Api\TaskManagement;

use App\Http\Controllers\Api\TaskManagement\Concerns\ResolvesTaskContext;
use App\Http\Controllers\Controller;
use App\Services\TaskManagement\TaskScheduleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * A task's schedule window: planned start, due date and the effort envelope.
 * Reads and writes columns on `task` itself - the planning columns exist for
 * exactly this, so a separate store would just duplicate them.
 *
 * The WRITE is TaskScheduleService (Docs/support-projects/CONTRACT.md D5), shared with the batch route: this class only turns the request into its arguments and its answer into JSON.
 * A request with neither `expected` nor `via` is the old route, byte for byte (tests/Feature/SupportProjects/ScheduleRouteCharacterisationTest.php).
 */
class TaskScheduleController extends Controller
{
    use ResolvesTaskContext;

    public function __construct(
        private readonly TaskScheduleService $schedule,
    ) {
    }

    public function show(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $task = $this->find($context, $id);
        if (!$task) {
            return $this->fail('Task not found.', 404);
        }

        return $this->ok('Schedule retrieved successfully.', ['schedule' => $this->schedule->resource($task)]);
    }

    public function update(Request $request, int $id)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $outcome = $this->schedule->update($context, $id, $request->all());

        if ($outcome['ok']) {
            return $this->ok($outcome['message'], $outcome['data']);
        }

        // The refusal in the old route's own shape ({status, message, errors?}); a conflict adds its `code` and the dates that are there now.
        $body = ['status' => 0, 'message' => $outcome['message']];
        if (isset($outcome['errors'])) {
            $body['errors'] = $outcome['errors'];
        }

        return response()->json($body + ($outcome['extra'] ?? []), $outcome['status']);
    }

    private function find(array $context, int $id): ?object
    {
        return DB::table('task')
            ->where('id', $id)
            ->where('sub_institute_id', $context['sub_institute_id'])
            ->whereNull('deleted_at')
            ->first();
    }
}
