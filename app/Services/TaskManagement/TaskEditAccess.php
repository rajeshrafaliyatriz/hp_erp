<?php

namespace App\Services\TaskManagement;

use App\Support\SubjectAuthority;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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
    private const SCHEMA_MEMO = 'task_edit_access.project_tables_ready';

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
     * The person who CREATED, MANAGES or SPONSORS a project that holds this task may re-date and edit it (owner decision: a project's manager plans the project's work, not only the
     * work they created or gave). One rule for the schedule route, the Edit modal's save and the Gantt, so the three can never disagree.
     *
     * The project must be of the TASK'S organisation and school year and not archived (an archived project plans nothing). Anything that cannot be read from the task row, a missing
     * year included, grants nothing: the answer is deny by default.
     */
    private static function runsAProjectHolding(int $userId, object $task): bool
    {
        $taskId = (int) ($task->id ?? 0);
        $tenant = (int) ($task->sub_institute_id ?? 0);
        $year = trim((string) ($task->SYEAR ?? $task->syear ?? ''));
        if ($userId <= 0 || $taskId <= 0 || $tenant <= 0 || $year === '' || ! self::projectTablesReady()) {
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

    /**
     * Are the two tables a project and its task links live in there, WITH the columns the question reads? Every real host has them; a minimal test world builds a projects table with
     * only the columns it needs, and a permission check must not turn that into a 500: it answers "no project grants anything", which is what the check did before it existed.
     * Remembered for the life of the application instance (one request in production; one test in PHPUnit, where the container is rebuilt per test), never in a static.
     */
    private static function projectTablesReady(): bool
    {
        $app = app();
        if (! $app->bound(self::SCHEMA_MEMO)) {
            $app->instance(self::SCHEMA_MEMO, Schema::hasTable('task_management_project_tasks')
                && Schema::hasColumns('task_management_project_tasks', ['task_id', 'project_id'])
                && Schema::hasColumns('task_management_projects', ['sub_institute_id', 'syear', 'status', 'archived_at', 'created_by', 'manager_id', 'sponsor_id']));
        }

        return (bool) $app->make(self::SCHEMA_MEMO);
    }

    /** Forget what was learnt about the schema (a test that drops a column mid-way). */
    public static function forgetSchema(): void
    {
        if (function_exists('app') && app()->bound(self::SCHEMA_MEMO)) {
            app()->forgetInstance(self::SCHEMA_MEMO);
        }
    }
}
