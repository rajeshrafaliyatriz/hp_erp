<?php

namespace App\Services\TaskManagement;

use App\Support\SubjectAuthority;
use Illuminate\Support\Facades\DB;

/**
 * Put a person's own task in a project (Docs/task-integration/CONTRACT.md C5).
 *
 * `POST /projects/{id}/tasks` links ANY task and so needs the `project.manage` role AND being the project's creator, manager or
 * sponsor. That is the right rule for linking other people's work, and the wrong one for an employee putting their own new task
 * in a project they take part in: measured on dev, an Employee who was the project's own MANAGER got 403, and the Calendar swallowed it.
 *
 * This is the narrow path for the owner of the task. The caller must have created the task or hold it (or be a task-privileged
 * role), and must take part in the project (creator, manager, sponsor or member, or be task-privileged). The project is read
 * through the tenant and school year, so another organisation's project is "not found".
 */
class ProjectTaskLinker
{
    /**
     * @param  ?int  $projectId  null removes every project link of the task
     * @return array{ok: bool, code: int, message: string, data?: array<string,mixed>}
     */
    public function link(int $tenantId, string $syear, int $userId, int $taskId, ?int $projectId, ?int $workstreamId = null): array
    {
        $task = DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')
            ->first(['id', 'created_by', 'task_allocated', 'task_allocated_to']);
        if (! $task) {
            return $this->refuse(404, 'Task not found.');
        }

        $privileged = SubjectAuthority::userSatisfies($userId, SubjectAuthority::TASK_PRIVILEGED);
        $holdsIt = $userId === (int) $task->created_by || $userId === (int) $task->task_allocated || $userId === (int) $task->task_allocated_to;
        if (! $holdsIt && ! $privileged) {
            return $this->refuse(403, 'You can only put your own task in a project.');
        }

        if ($projectId === null) {
            $removed = DB::table('task_management_project_tasks')->where('task_id', $taskId)
                ->whereIn('project_id', DB::table('task_management_projects')->where('sub_institute_id', $tenantId)->select('id'))
                ->delete();

            return ['ok' => true, 'code' => 200, 'message' => 'Task removed from its project.', 'data' => ['task_id' => (string) $taskId, 'project_id' => null, 'workstream_id' => null, 'removed' => $removed]];
        }

        // An ongoing responsibility belongs to the customer, not to a project: it can never be finished, so it would hold the project below 100% for ever. Asked BEFORE any write.
        $ongoing = app(LinkedTaskService::class)->ongoingRefusal($tenantId, $taskId, 'project');
        if ($ongoing !== null) {
            return $this->refuse(422, $ongoing);
        }

        $project = DB::table('task_management_projects')->where('id', $projectId)->where('sub_institute_id', $tenantId)->where('syear', $syear)
            ->first(['id', 'status', 'created_by', 'manager_id', 'sponsor_id']);
        if (! $project) {
            return $this->refuse(404, 'Project not found.');
        }
        if (strtoupper((string) $project->status) === 'ARCHIVED') {
            return $this->refuse(422, 'That project is archived, so tasks cannot be added to it.');
        }

        $takesPart = $privileged
            || in_array($userId, [(int) $project->created_by, (int) $project->manager_id, (int) $project->sponsor_id], true)
            || DB::table('task_management_project_members')->where('project_id', $projectId)->where('user_id', $userId)->exists();
        if (! $takesPart) {
            return $this->refuse(403, 'You are not part of that project, so you cannot add a task to it.');
        }

        if ($workstreamId !== null && ! DB::table('task_management_workstreams')->where('id', $workstreamId)->where('project_id', $projectId)->exists()) {
            return $this->refuse(422, 'That workstream does not belong to this project.');
        }

        // A task has one home (CONTRACT D2): a Support Project takes only a task that is filed nowhere else, and a task that lives in one is not filed in a second project.
        $home = $this->homeRefusal($tenantId, $projectId, $taskId);
        if ($home !== null) {
            return $this->refuse(422, $home);
        }

        $existing = DB::table('task_management_project_tasks')->where('project_id', $projectId)->where('task_id', $taskId)->first(['id']);
        if ($existing) {
            DB::table('task_management_project_tasks')->where('id', $existing->id)->update(['workstream_id' => $workstreamId, 'updated_at' => now()]);
        } else {
            DB::table('task_management_project_tasks')->insert([
                'project_id' => $projectId, 'task_id' => $taskId, 'workstream_id' => $workstreamId,
                'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return [
            'ok' => true,
            'code' => $existing ? 200 : 201,
            'message' => 'Task added to the project.',
            'data' => ['task_id' => (string) $taskId, 'project_id' => (string) $projectId, 'workstream_id' => $workstreamId !== null ? (string) $workstreamId : null],
        ];
    }

    /**
     * THE ONE-HOME RULE (Docs/support-projects/CONTRACT.md D2), asked before any write by every writer of a project link.
     *
     * `task_management_project_tasks` allows a task in several projects, but its readers label such a task with the LOWER project id (`MIN(project_id)`) and the report builder's join
     * repeats its row: a task in a Support Project and in its main project would be counted twice and named after the wrong one. So, when a Support Project is involved on either side:
     *   - filing a task INTO a Support Project is refused while the task is filed in another project ("This task already belongs to <project>.");
     *   - filing a task into another project is refused while the task lives in a Support Project ("This task belongs to the Support Project <name>.").
     * Between two ordinary projects nothing changes (the one real two-project task keeps working). Filing a task into the project it is already in is not "a second home": it moves it
     * between workstreams and is allowed. Null = no objection (and always null while the Support Projects migration has not run).
     */
    public function homeRefusal(int $tenantId, int $projectId, int $taskId): ?string
    {
        if (! SupportProjects::ready()) {
            return null;
        }

        $others = DB::table('task_management_project_tasks as pt')
            ->join('task_management_projects as p', 'p.id', '=', 'pt.project_id')
            ->where('pt.task_id', $taskId)->where('pt.project_id', '<>', $projectId)->where('p.sub_institute_id', $tenantId)
            ->orderBy('p.id')->get(['p.id', 'p.name', 'p.project_kind']);
        if ($others->isEmpty()) {
            return null;
        }

        $target = DB::table('task_management_projects')->where('id', $projectId)->where('sub_institute_id', $tenantId)->first(['id', 'project_kind']);
        if (SupportProjects::isSupport($target)) {
            return 'This task already belongs to ' . $others->first()->name . '.';
        }

        $support = $others->first(fn ($project) => SupportProjects::isSupport($project));

        return $support ? 'This task belongs to the Support Project ' . $support->name . '.' : null;
    }

    /** @return array{ok: bool, code: int, message: string} */
    private function refuse(int $code, string $message): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message];
    }
}
