<?php

namespace App\Services\TaskManagement;

use App\Support\SubjectAuthority;

/**
 * Who may change a task: its assignee, the person who gave it, the person who created it, or a TASK_PRIVILEGED user.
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

        return SubjectAuthority::userSatisfies($userId, SubjectAuthority::TASK_PRIVILEGED);
    }
}
