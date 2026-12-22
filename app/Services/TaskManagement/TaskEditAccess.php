<?php

namespace App\Services\TaskManagement;

use App\Support\SubjectAuthority;
use Illuminate\Support\Facades\DB;

/**
 * Who may change a task: its assignee, the person who gave it, the person who created it, a TASK_PRIVILEGED user, or the person who runs a live project that holds it.
 *
 * This is the rule the Dashboard's own save (WorkspaceController::canEditTask) and the task panel's `can.manage` flag already use. The Edit modal's save
 * route (`PUT /legacy-tasks/{id}`) and the schedule route (`PUT /workspace/{id}/schedule`) asked for no more than the `task.update` ability, which every
 * employee holds, so any employee could rewrite or re-date any task of the organisation by id - and for a task that stands for a CRM record or a
 * ticket, that edit is then quietly written back by the next sweep. One rule, in one place, for the writers that did not have it.
 */
final class TaskEditAccess
{
    public static function can(int $userId, object $task): bool
    {
        if ((int) $task->task_allocated_to === $userId
            || (int) ($task->task_allocated ?? 0) === $userId
            || (int) ($task->created_by ?? 0) === $userId) {
            return true;
        }

        if (SubjectAuthority::userSatisfies($userId, SubjectAuthority::TASK_PRIVILEGED)) {
            return true;
        }

        return self::runsAProjectHolding($userId, $task);
    }

    /**
     * The person who CREATED, MANAGES or SPONSORS a project that holds this task may re-date and edit it (Docs/support-projects/CONTRACT.md D5, owner decision 2: a project's manager
     * plans the project's work, not only the work they created or gave). One rule for the schedule route, the Edit modal's save and the Gantt, so the three can never disagree.
     *
     * The project must be of the TASK'S organisation and school year and not archived (an archived project plans nothing). Anything that cannot be read from the task row, a missing
     * year included, grants nothing: the answer is deny by default.
     */
    private static function runsAProjectHolding(int $userId, object $task): bool
    {
        $taskId = (int) ($task->id ?? 0);
        $tenant = (int) ($task->sub_institute_id ?? 0);
        $year = trim((string) ($task->SYEAR ?? $task->syear ?? ''));
        if ($userId <= 0 || $taskId <= 0 || $tenant <= 0 || $year === '' || ! SupportProjects::projectTablesReady()) {
            return false;
        }

        return DB::table('task_management_project_tasks as pt')
            ->join('task_management_projects as p', 'p.id', '=', 'pt.project_id')
            ->where('pt.task_id', $taskId)
            ->where('p.sub_institute_id', $tenant)
            ->where('p.syear', $year)
            ->whereNull('p.archived_at')
            ->whereRaw("UPPER(COALESCE(p.status, '')) <> 'ARCHIVED'")
            ->where(fn ($q) => $q->where('p.created_by', $userId)->orWhere('p.manager_id', $userId)->orWhere('p.sponsor_id', $userId))
            ->exists();
    }
}
