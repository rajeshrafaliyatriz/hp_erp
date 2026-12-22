<?php

namespace App\Services\TaskManagement;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A Support Project as the Support screens read it (Docs/support-projects/CONTRACT.md section 5): the row, in the contract's own shape.
 *
 * The rules (who may create or change one, what it must name, where it may hang) live ONCE, in ProjectController, which both the generic project routes and the Support routes reach.
 * This class only SHAPES what that controller read: it adds no rule and writes nothing. Everything it needs for a page of projects is read in a fixed number of queries (departments,
 * overdue tasks, open tickets), never one per project, so the list costs the same for 12 projects as for 100.
 *
 * The generic project screens keep their own shape (`ProjectController::resource`); a Support Project seen there is that shape plus `project_kind` and the parent. The two shapes agree on the
 * stored facts and differ only in how a name is written (a string on one, `{id, name}` on the other).
 */
final class SupportProjectPresenter
{
    public function __construct(private readonly ProjectVisibility $visibility)
    {
    }

    /**
     * @param  array{user_id:int, sub_institute_id:int, syear:string}  $context
     * @param  iterable<object>  $rows  rows of ProjectController::projectQuery()
     * @param  array<int, array{percent:int, basis:array<string,mixed>}>  $progress  from ProjectProgress::evaluate(), keyed by project id
     * @return list<array<string,mixed>>
     */
    public function items(array $context, iterable $rows, array $progress): array
    {
        $rows = collect($rows)->values();
        if ($rows->isEmpty()) {
            return [];
        }

        $ids = $rows->pluck('id')->map(fn ($id) => (int) $id)->all();
        $departments = $this->departments($ids);
        $overdue = $this->overdueTasks($context, $ids);
        $ticketsOpen = $this->openTickets($context, $ids);
        $holdsEdit = $this->visibility->holds('edit');
        $user = (int) $context['user_id'];

        return $rows->map(function ($row) use ($progress, $departments, $overdue, $ticketsOpen, $holdsEdit, $user) {
            $id = (int) $row->id;
            $basis = $progress[$id]['basis'] ?? null;
            $total = (int) ($basis['total'] ?? $row->tasks_total ?? 0);
            $done = (int) ($basis['done'] ?? $row->tasks_completed ?? 0);
            $percent = (int) ($progress[$id]['percent'] ?? ($total > 0 ? round($done * 100 / $total) : 0));

            $parentId = ($row->parent_project_id ?? null) ? (int) $row->parent_project_id : null;

            return [
                'id' => (string) $id,
                'code' => $row->code,
                'name' => $row->name,
                'status' => $row->status,
                'project_kind' => SupportProjects::kindOf($row),
                'description' => $row->description ?? null,
                'priority' => $row->priority ?? null,
                'customer' => $this->customer($row),
                'crm_organization_id' => ($row->crm_organization_id ?? null) ? (string) $row->crm_organization_id : null,
                'parent_project_id' => $parentId !== null ? (string) $parentId : null,
                'parent' => $this->parent($row, $parentId),
                'outside_parent_window' => $parentId !== null && $this->outside($row),
                'manager' => ($row->manager_id ?? null) ? ['id' => (string) $row->manager_id, 'name' => $row->manager_name ?: null] : null,
                'sponsor' => ($row->sponsor_id ?? null) ? ['id' => (string) $row->sponsor_id, 'name' => $row->sponsor_name ?: null] : null,
                'departments' => $this->departmentList($departments[$id] ?? collect()),
                'start' => $row->start_date,
                'due' => $row->due_date,
                'start_date' => $row->start_date,
                'due_date' => $row->due_date,
                'progress' => ['percent' => $percent, 'done' => $done, 'total' => $total],
                'counts' => $this->counts($row, $overdue[$id] ?? 0, $ticketsOpen[$id] ?? 0),
                'members_count' => (int) ($row->members_count ?? 0),
                'archived_at' => $row->archived_at ?? null,
                // What this viewer may do: the right AND the authority over the project (the same creator / manager / sponsor rule canManage() applies).
                'can' => ['edit' => $holdsEdit && $this->runs($row, $user)],
            ];
        })->all();
    }

    /**
     * The keys the GENERIC project resource gains from the Support shape (Docs/project-management-merge/CONTRACT.md 3.1): `customer`, `parent`, `departments`, `counts` and `can`, with the same
     * names and shapes `items()` gives them (the same helpers build both), for a whole page of projects in the same fixed number of queries as `items()` (departments, overdue tasks, open
     * tickets: never one per project). `project_kind` and `parent_project_id` are already on the generic resource and are not repeated.
     *
     * `$mayEdit` is the RIGHT to edit that the caller's door asks for (the generic door asks for the tier `task.permission:project.manage` stands for; the Support door asks for the Support Projects
     * edit right); this class adds the project's own authority to it (creator, manager or sponsor), as `items()` does.
     *
     * @param  array{user_id:int, sub_institute_id:int, syear:string}  $context
     * @param  iterable<object>  $rows  rows of ProjectController::projectQuery()
     * @return array<int, array<string,mixed>>  project id => the additional keys
     */
    public function additions(array $context, iterable $rows, bool $mayEdit): array
    {
        $rows = collect($rows)->values();
        if ($rows->isEmpty()) {
            return [];
        }

        $ids = $rows->pluck('id')->map(fn ($id) => (int) $id)->all();
        $departments = $this->departments($ids);
        $overdue = $this->overdueTasks($context, $ids);
        $ticketsOpen = $this->openTickets($context, $ids);
        $user = (int) $context['user_id'];

        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $parentId = ($row->parent_project_id ?? null) ? (int) $row->parent_project_id : null;
            $out[$id] = [
                'customer' => $this->customer($row),
                'parent' => $this->parent($row, $parentId),
                'departments' => $this->departmentList($departments[$id] ?? collect()),
                'counts' => $this->counts($row, $overdue[$id] ?? 0, $ticketsOpen[$id] ?? 0),
                'can' => ['edit' => $mayEdit && $this->runs($row, $user)],
            ];
        }

        return $out;
    }

    /** @return array{id:string, name:?string}|null */
    private function customer(object $row): ?array
    {
        return ($row->crm_organization_id ?? null) ? ['id' => (string) $row->crm_organization_id, 'name' => $row->crm_organization_name ?? null] : null;
    }

    /** @return array{id:string, name:?string, code:?string, start:?string, due:?string}|null */
    private function parent(object $row, ?int $parentId): ?array
    {
        return $parentId !== null
            ? ['id' => (string) $parentId, 'name' => $row->parent_project_name ?? null, 'code' => $row->parent_project_code ?? null, 'start' => $row->parent_start_date ?? null, 'due' => $row->parent_due_date ?? null]
            : null;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, object>  $rows  this project's rows of task_management_project_departments, primary first
     * @return list<array{id:string, name:?string, primary:bool}>
     */
    private function departmentList($rows): array
    {
        return $rows->map(fn ($d) => [
            'id' => (string) $d->department_id, 'name' => $d->name, 'primary' => (bool) $d->is_primary,
        ])->values()->all();
    }

    /** @return array{tasks:int, overdue:int, tickets_open:int} */
    private function counts(object $row, int|string $overdue, int|string $ticketsOpen): array
    {
        return ['tasks' => (int) $row->tasks_total, 'overdue' => (int) $overdue, 'tickets_open' => (int) $ticketsOpen];
    }

    /** The project's own authority: its creator, its manager or its sponsor (the rule ProjectController::canManage() applies). */
    private function runs(object $row, int $user): bool
    {
        return $user > 0 && in_array($user, [(int) $row->created_by, (int) $row->manager_id, (int) $row->sponsor_id], true);
    }

    /** A project that runs outside its main project's window: allowed, shown with a soft note (CONTRACT D1, SP-16). */
    private function outside(object $row): bool
    {
        $parentStart = $row->parent_start_date ?? null;
        $parentDue = $row->parent_due_date ?? null;

        return ($parentDue !== null && $row->due_date !== null && (string) $row->due_date > (string) $parentDue)
            || ($parentStart !== null && $row->start_date !== null && (string) $row->start_date < (string) $parentStart)
            || ($parentDue !== null && $row->start_date !== null && (string) $row->start_date > (string) $parentDue);
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, \Illuminate\Support\Collection<int, object>>
     */
    private function departments(array $ids): array
    {
        return DB::table('task_management_project_departments as pd')
            ->leftJoin('hrms_departments as d', 'd.id', '=', 'pd.department_id')
            ->whereIn('pd.project_id', $ids)
            ->orderByDesc('pd.is_primary')->orderBy('d.department')
            ->get(['pd.project_id', 'pd.department_id', 'd.department as name', 'pd.is_primary'])
            ->groupBy('project_id')->all();
    }

    /**
     * Tasks past their due date and not completed, per project (an ongoing responsibility is not work and is never late).
     *
     * @param  list<int>  $ids
     * @return array<int,int>
     */
    private function overdueTasks(array $context, array $ids): array
    {
        return DB::table('task_management_project_tasks as pt')
            ->join('task as t', 't.id', '=', 'pt.task_id')
            ->whereIn('pt.project_id', $ids)
            ->where('t.sub_institute_id', $context['sub_institute_id'])
            ->where('t.SYEAR', $context['syear'])
            ->whereNull('t.deleted_at')
            ->whereRaw(LinkedTaskService::notOngoingSql('t'))
            ->whereRaw("UPPER(COALESCE(t.status, '')) <> 'COMPLETED'")
            ->whereNotNull('t.task_date')
            ->where('t.task_date', '<', Carbon::today()->toDateString())
            ->groupBy('pt.project_id')
            ->selectRaw('pt.project_id as project_id, COUNT(*) as c')
            ->pluck('c', 'project_id')->map(fn ($c) => (int) $c)->all();
    }

    /**
     * Linked tickets that are not closed, per project.
     *
     * @param  list<int>  $ids
     * @return array<int,int>
     */
    private function openTickets(array $context, array $ids): array
    {
        if (! SupportProjects::ticketsReady()) {
            return [];
        }

        return DB::table('task_management_project_tickets as l')
            ->join('crm_tickets as k', function ($join) {
                $join->on('k.id', '=', 'l.ticket_id')->on('k.sub_institute_id', '=', 'l.sub_institute_id');
            })
            ->where('l.sub_institute_id', $context['sub_institute_id'])
            ->whereIn('l.project_id', $ids)
            ->whereNull('k.deleted_at')
            ->whereRaw("UPPER(COALESCE(k.status, '')) <> 'CLOSED'")
            ->groupBy('l.project_id')
            ->selectRaw('l.project_id as project_id, COUNT(*) as c')
            ->pluck('c', 'project_id')->map(fn ($c) => (int) $c)->all();
    }
}
