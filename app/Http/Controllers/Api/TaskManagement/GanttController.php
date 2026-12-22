<?php

namespace App\Http\Controllers\Api\TaskManagement;

use App\Http\Controllers\Api\TaskManagement\Concerns\ResolvesTaskContext;
use App\Http\Controllers\Controller;
use App\Services\TaskManagement\GanttFeedService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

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
 *   include=tickets,milestones,dependencies   what comes with the tasks (these three when absent; `none` for none); `unfiled` and `events` are asked for by name (below)
 *
 * AND, FOR THE UNIFIED TIMELINE (Docs/project-management-merge/CONTRACT.md 3.4; every one optional: a call without them is answered exactly as it always was):
 *   all_visible=1                   a third way to say what to draw: every project that is not archived and that this viewer may see
 *   workstream_id | workstream_id[] only these workstreams (and the ones under them); the workstreams above them stay so the tree holds together
 *   types | types[]                 the lenses to keep, OR-combined: project, personal, assigned, ticket, event, milestone. One task is one row however many lenses it has
 *   include=...,unfiled             tasks that are filed in no project, under one group row per person: the viewer's OWN (assigned to, given by or made by her) unless `assignee_id[]`
 *                                   names people, then theirs (the ones whose calendar she may see)
 *   include=...,events              the calendar events linked to a project in scope (display only, locked)
 * When all_visible=1 or `unfiled` is asked and no `from`/`to` is given, the window is 30 days back to 120 days ahead (undated tasks pass); `meta.range` says what was applied.
 *
 * At least one of a project, a person, a department and all_visible is needed: "everything the organisation has" is not a Gantt. The answer is {meta, rows, dependencies, unscheduled};
 * see GanttFeedService for what each row carries and for what it never shows.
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
        $input['workstream_id'] = $this->list($request->input('workstream_id'));
        $input['types'] = array_map('strtolower', $this->list($request->input('types')));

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
            'all_visible' => 'nullable|boolean',
            'workstream_id' => 'nullable|array|max:100',
            'workstream_id.*' => 'integer|min:1',
            'types' => 'nullable|array|max:6',
            'types.*' => ['string', Rule::in(GanttFeedService::TYPES)],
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
        $allVisible = $request->boolean('all_visible');

        if ($projectIds === [] && $assignees === [] && $departmentId === null && ! $allVisible) {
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
            'all_visible' => $allVisible,
            'workstream_ids' => array_values(array_unique(array_map('intval', $input['workstream_id']))),
            'types' => array_values(array_unique($input['types'])),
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
        // Absent = the three it always had. `unfiled` and `events` come only when they are named.
        if (trim($include) === '') {
            return GanttFeedService::DEFAULT_INCLUDE;
        }

        return array_values(array_intersect(GanttFeedService::INCLUDES, array_map('trim', explode(',', strtolower($include)))));
    }
}
