<?php

namespace App\Http\Controllers\Api\TaskManagement;

use App\Http\Controllers\Api\TaskManagement\Concerns\ResolvesTaskContext;
use App\Http\Controllers\Controller;
use App\Services\TaskManagement\GanttFeedService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

/**
 * GET /task-management/gantt (Docs/support-projects/CONTRACT.md D7, section 5): the one read behind the reusable Gantt.
 *
 *   project_id | project_ids[]      the projects to draw (a hidden or missing one makes the answer 404)
 *   include_children=1              a main project's Support Projects too, as a group beside its own work
 *   include_archived=1              ... including the archived ones
 *   assignee_id | assignee_id[]     only these people's tasks
 *   status | status[]               only these statuses (PENDING, IN-PROGRESS, ON HOLD, COMPLETED, or the organisation's own)
 *   department_id                   only the tasks of people of that department (the assignee's department, as every other task reader means it)
 *   from, to                        a window (YYYY-MM-DD): tasks that touch it, and undated ones; milestones inside it
 *   include=tickets,milestones,dependencies   what comes with the tasks (all three when absent; `none` for none)
 *
 * At least one of a project, a person and a department is needed: "everything the organisation has" is not a Gantt. The answer is {meta, rows, dependencies, unscheduled}; see GanttFeedService
 * for what each row carries and for what it never shows.
 */
class GanttController extends Controller
{
    use ResolvesTaskContext;

    public function __construct(private readonly GanttFeedService $feed)
    {
    }

    public function index(Request $request)
    {
        $context = $this->taskContext($request);
        if (! is_array($context)) {
            return $context;
        }

        $input = $request->all();
        $input['assignee_id'] = $this->list($request->input('assignee_id'));
        $input['status'] = $this->list($request->input('status'));

        $validator = Validator::make($input, [
            'project_id' => 'nullable|integer|min:1',
            'project_ids' => 'nullable|array|max:50',
            'project_ids.*' => 'integer|min:1',
            'include_children' => 'nullable|boolean',
            'include_archived' => 'nullable|boolean',
            'assignee_id' => 'nullable|array|max:100',
            'assignee_id.*' => 'integer|min:1',
            'status' => 'nullable|array|max:20',
            'status.*' => 'string|max:50',
            'department_id' => 'nullable|integer|min:1',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'include' => 'nullable|string|max:100',
        ]);
        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        $projectIds = array_values(array_unique(array_map('intval', array_merge(
            $request->filled('project_id') ? [$request->integer('project_id')] : [],
            (array) ($input['project_ids'] ?? [])
        ))));
        $assignees = array_values(array_unique(array_map('intval', $input['assignee_id'])));
        $departmentId = $request->filled('department_id') ? $request->integer('department_id') : null;

        if ($projectIds === [] && $assignees === [] && $departmentId === null) {
            return $this->fail('Choose a project, a person or a department to draw.', 422);
        }

        $outcome = $this->feed->build($context, [
            'project_ids' => $projectIds,
            'include_children' => $request->boolean('include_children'),
            'include_archived' => $request->boolean('include_archived'),
            'assignee_ids' => $assignees,
            'statuses' => array_values(array_filter($input['status'], fn ($s) => trim((string) $s) !== '')),
            'department_id' => $departmentId,
            'from' => $request->filled('from') ? (string) $request->input('from') : null,
            'to' => $request->filled('to') ? (string) $request->input('to') : null,
            'include' => $this->includes((string) $request->input('include', '')),
        ]);

        return $outcome['ok'] ? $this->ok($outcome['message'], $outcome['data']) : $this->fail($outcome['message'], $outcome['status']);
    }

    /**
     * A value that may come as one value, a comma list or an array, as a list.
     *
     * @return list<string>
     */
    private function list($value): array
    {
        $out = [];
        foreach (Arr::wrap($value) as $item) {
            foreach (is_string($item) ? explode(',', $item) : [$item] as $part) {
                if ($part !== null && trim((string) $part) !== '') {
                    $out[] = trim((string) $part);
                }
            }
        }

        return $out;
    }

    /** @return list<string> */
    private function includes(string $include): array
    {
        $all = ['tickets', 'milestones', 'dependencies'];
        $asked = array_map('trim', explode(',', strtolower($include)));
        if (trim($include) === '') {
            return $all;
        }

        return array_values(array_intersect($all, $asked));
    }
}
