<?php

namespace App\Http\Controllers\Api\TaskManagement;

use App\Http\Controllers\Api\TaskManagement\Concerns\ResolvesTaskContext;
use App\Http\Controllers\Controller;
use App\Services\TaskManagement\LinkedTaskService;
use App\Support\SubjectAuthority;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * One search box over the whole task module: tasks, projects and people,
 * grouped so the client can render sectioned results.
 */
class GlobalSearchController extends Controller
{
    use ResolvesTaskContext;


    /**
     * Escape LIKE wildcards in a user-supplied search term.
     *
     * Without this, searching for "%" matches every row (the audit measured
     * 417 of 417) and "_" matches any single character - the term stops being
     * a search and becomes a table dump.
     */
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $value);
    }

    public function index(Request $request)
    {
        $context = $this->taskContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $validator = Validator::make($request->all(), [
            'q' => 'required|string|min:2|max:191',
            'limit' => 'nullable|integer|min:1|max:25',
        ]);

        if ($validator->fails()) {
            return $this->fail($validator->errors()->first(), 422, $validator->errors()->toArray());
        }

        $term = '%' . $this->escapeLike(trim((string) $request->input('q'))) . '%';
        $limit = (int) $request->input('limit', 10);
        $sid = $context['sub_institute_id'];

        $taskQuery = DB::table('task')
            ->where('sub_institute_id', $sid)
            ->where('SYEAR', $context['syear'])
            ->whereNull('deleted_at')
            ->where(fn ($q) => $q->where('task_title', 'like', $term)->orWhere('task_description', 'like', $term));
        // A task that stands for a CRM record or a ticket carries that record's text in its description, which this search reads: such a task the caller may not see is ABSENT, so a
        // match on its description (an e-mail address, a phone number) is no oracle (CONTRACT C10.4). A task made by hand is untouched.
        if (LinkedTaskService::enabled()) {
            LinkedTaskService::whereVisibleTo($taskQuery, 'task', $context['user_id'], SubjectAuthority::userSatisfies($context['user_id'], SubjectAuthority::TASK_PRIVILEGED));
        }
        $taskRows = $taskQuery->orderByDesc('id')->limit($limit)->get(['id', 'task_title', 'status', 'task_date']);
        // Where each hit came from, and whether it is an ongoing responsibility (kind): one query for the lot; null for a task made by hand.
        $sources = app(LinkedTaskService::class)->describeMany($sid, $taskRows->pluck('id')->map(fn ($id) => (int) $id)->all());
        $tasks = $taskRows->map(fn ($row) => [
            'id' => (string) $row->id,
            'title' => (string) $row->task_title,
            'status' => $row->status,
            'due_date' => $row->task_date,
            'source' => $sources[(int) $row->id] ?? null,
        ]);

        $projectsQuery = DB::table('task_management_projects')
            ->where('sub_institute_id', $sid)
            ->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('code', 'like', $term));
        // A Support Project is named only to the people who may see it (Docs/support-projects/CONTRACT.md D12).
        \App\Services\TaskManagement\ProjectVisibility::for((int) $context['user_id'], (int) $sid)->whereVisible($projectsQuery, 'task_management_projects');
        $projects = $projectsQuery
            ->orderBy('name')
            ->limit($limit)
            ->get(['id', 'code', 'name', 'status'])
            ->map(fn ($row) => [
                'id' => (string) $row->id,
                'code' => (string) $row->code,
                'name' => (string) $row->name,
                'status' => $row->status,
            ]);

        $users = DB::table('tbluser')
            ->where('sub_institute_id', $sid)
            ->where('status', 1)
            ->whereNull('deleted_at')
            ->whereRaw("TRIM(CONCAT_WS(' ', first_name, middle_name, last_name)) like ?", [$term])
            ->orderBy('first_name')
            ->limit($limit)
            ->selectRaw("id, TRIM(CONCAT_WS(' ', first_name, middle_name, last_name)) as name")
            ->get()
            ->map(fn ($row) => ['id' => (string) $row->id, 'name' => (string) $row->name]);

        return $this->ok('Search results.', [
            'tasks' => $tasks->all(),
            'projects' => $projects->all(),
            'users' => $users->all(),
        ]);
    }
}
