<?php

namespace App\Services\TaskManagement;

use App\Support\MenuRight;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * THE TICKETS OF A SUPPORT PROJECT (Docs/support-projects/CONTRACT.md D3): which tickets belong to which project, and nothing more.
 *
 * A ticket is LINKED to a project, never copied and never turned into work by being linked:
 *   - linking creates no task, files no task in `task_management_project_tasks` and touches neither `task_links` nor the ticket. The ticket's own task (the one the support queue makes
 *     when somebody picks the ticket up, `TASK_LINKS_ENABLED`) is NOT filed in the project: filing would make it visible to the whole organisation (LinkedTaskService::visibleToSql
 *     says "anyone when it is on a project") and leak the ticket's text. The Gantt feed DERIVES it: a ticket is a row, and when it has a live task the viewer may see, that task's bar
 *     is drawn on the ticket's row.
 *   - a ticket belongs to AT MOST ONE project of its organisation (the unique key (tenant, ticket) says so; the code answers in words before the database has to).
 *   - the customer must agree: if the ticket names an organisation, it must be the project's.
 *   - the ticket must be of this organisation and not deleted; the project must be a live Support Project the viewer may see.
 *   - the TEXT of a ticket (its number and its title) is shown only to a person who holds the VIEW right on Support -> Tickets (the same right that opens the tickets screen); anyone who
 *     may read the project sees that a ticket is there, what state it is in and whether it has work, not what it says.
 *
 * The people who may link are decided by the routes (Support Projects EDIT and Tickets VIEW); what a person may SEE is decided here and by ProjectVisibility.
 */
final class SupportProjectTickets
{
    /** Does this person's profile hold the VIEW right on the Support Tickets menu row? */
    public static function mayReadTickets(int $userId, int $tenantId): bool
    {
        $menuId = MenuRight::idForAccessLink(SupportProjects::TICKETS_LINK);
        $profileId = (int) DB::table('tbluser')->where('id', $userId)->value('user_profile_id');

        return $menuId !== null && $profileId > 0 && MenuRight::can($profileId, (int) $menuId, $tenantId, 'view');
    }

    /**
     * The VIEW right on the Support Projects row AND on the Tickets row, decided by the one precedence of rights (MenuRight::viewable) in ONE query when the caller already knows the two
     * menu ids (the Gantt feed reads them together with the person), in two otherwise. For a caller that needs both and has a query budget.
     *
     * @return array{projects: bool, tickets: bool}
     */
    public static function viewRights(?int $profileId, int $tenantId, ?int $projectsMenuId = null, ?int $ticketsMenuId = null, bool $idsKnown = false): array
    {
        if ($profileId === null || $profileId <= 0) {
            return ['projects' => false, 'tickets' => false];
        }

        if (! $idsKnown) {
            $ids = DB::table('tblmenumaster_g2g')->whereIn('access_link', [SupportProjects::MENU_LINK, SupportProjects::TICKETS_LINK])->whereNull('deleted_at')->pluck('id', 'access_link')->all();
            $projectsMenuId = isset($ids[SupportProjects::MENU_LINK]) ? (int) $ids[SupportProjects::MENU_LINK] : null;
            $ticketsMenuId = isset($ids[SupportProjects::TICKETS_LINK]) ? (int) $ids[SupportProjects::TICKETS_LINK] : null;
        }

        $asked = array_values(array_filter([$projectsMenuId, $ticketsMenuId], fn ($id) => $id !== null && $id > 0));
        $viewable = $asked === [] ? [] : MenuRight::viewable($profileId, $tenantId, $asked);

        return [
            'projects' => $projectsMenuId !== null && in_array($projectsMenuId, $viewable, true),
            'tickets' => $ticketsMenuId !== null && in_array($ticketsMenuId, $viewable, true),
        ];
    }

    /**
     * The tickets linked to a project, oldest link first.
     *
     * @param  array{user_id:int, sub_institute_id:int, syear:string}  $context
     * @return list<array<string,mixed>>
     */
    public function listFor(array $context, int $projectId, bool $mayReadText): array
    {
        if (! SupportProjects::ticketsReady()) {
            return [];
        }

        $rows = DB::table('task_management_project_tickets as l')
            ->join('crm_tickets as k', function ($join) {
                $join->on('k.id', '=', 'l.ticket_id')->on('k.sub_institute_id', '=', 'l.sub_institute_id');
            })
            ->leftJoin('crm_organizations as o', 'o.id', '=', 'k.organization_id')
            ->leftJoin('tbluser as owner', 'owner.id', '=', 'k.assigned_to')
            ->where('l.sub_institute_id', $context['sub_institute_id'])
            ->where('l.project_id', $projectId)
            ->whereNull('k.deleted_at')
            ->orderBy('l.id')
            ->get([
                'k.id', 'k.ticket_no', 'k.title', 'k.status', 'k.priority', 'k.organization_id', 'o.name as organization_name', 'k.assigned_to',
                DB::raw("TRIM(CONCAT_WS(' ', owner.first_name, owner.middle_name, owner.last_name)) as owner_name"), 'l.created_at as linked_at',
            ]);

        $withTask = $this->ticketsWithATaskThisViewerMaySee($context, $rows->pluck('id')->map(fn ($id) => (int) $id)->all());

        return $rows->map(fn ($row) => [
            'id' => (string) $row->id,
            'ticket_no' => $mayReadText ? $row->ticket_no : null,
            'title' => $mayReadText ? $row->title : null,
            'status' => $row->status,
            'priority' => $row->priority,
            'organization' => $mayReadText && $row->organization_id ? ['id' => (string) $row->organization_id, 'name' => $row->organization_name] : null,
            'owner' => $row->assigned_to ? ['id' => (string) $row->assigned_to, 'name' => $row->owner_name ?: null] : null,
            'has_task' => isset($withTask[(int) $row->id]),
            'task_id' => isset($withTask[(int) $row->id]) ? (string) $withTask[(int) $row->id] : null,
            // Said out loud, so a screen can show "a ticket" rather than an empty line.
            'redacted' => ! $mayReadText,
            'linked_at' => $row->linked_at,
        ])->values()->all();
    }

    /**
     * Link a ticket to a project.
     *
     * @param  array{user_id:int, sub_institute_id:int, syear:string}  $context
     * @return array{ok:bool, status:int, message:string, data?:array<string,mixed>}
     */
    public function link(array $context, object $project, int $ticketId): array
    {
        if (! SupportProjects::ticketsReady()) {
            return $this->refuse(503, 'Support Projects is not set up on this server yet.');
        }

        if ($project->archived_at !== null || strtoupper((string) $project->status) === 'ARCHIVED') {
            return $this->refuse(422, 'That project is archived, so tickets cannot be linked to it.');
        }

        $ticket = DB::table('crm_tickets as k')->leftJoin('crm_organizations as o', 'o.id', '=', 'k.organization_id')
            ->where('k.id', $ticketId)->where('k.sub_institute_id', $context['sub_institute_id'])->whereNull('k.deleted_at')
            ->first(['k.id', 'k.organization_id', 'o.name as organization_name']);
        if (! $ticket) {
            return $this->refuse(404, 'Ticket not found.');
        }

        // The customer must agree when BOTH name one: a ticket of another customer's is not part of this implementation.
        if ($ticket->organization_id !== null && $project->crm_organization_id !== null && (int) $ticket->organization_id !== (int) $project->crm_organization_id) {
            $project_org = DB::table('crm_organizations')->where('id', $project->crm_organization_id)->value('name');

            return $this->refuse(422, 'This ticket belongs to ' . ($ticket->organization_name ?: 'another customer') . ', and this project is for ' . ($project_org ?: 'another customer') . '.');
        }

        $existing = DB::table('task_management_project_tickets')->where('sub_institute_id', $context['sub_institute_id'])->where('ticket_id', $ticketId)->first(['id', 'project_id']);
        if ($existing) {
            return (int) $existing->project_id === (int) $project->id
                ? ['ok' => true, 'status' => 200, 'message' => 'That ticket is already linked to this project.', 'data' => ['ticket_id' => (string) $ticketId, 'project_id' => (string) $project->id, 'already_linked' => true]]
                : $this->refuse(422, 'This ticket is already linked to ' . $this->projectName((int) $existing->project_id, (int) $context['sub_institute_id']) . '.');
        }

        try {
            DB::table('task_management_project_tickets')->insert([
                'sub_institute_id' => $context['sub_institute_id'], 'project_id' => $project->id, 'ticket_id' => $ticketId,
                'created_by' => $context['user_id'], 'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (QueryException $e) {
            // Somebody linked it between our read and our insert: the unique key did its job. Say who got there first.
            $winner = DB::table('task_management_project_tickets')->where('sub_institute_id', $context['sub_institute_id'])->where('ticket_id', $ticketId)->first(['project_id']);
            if (! $winner) {
                throw $e;
            }

            return (int) $winner->project_id === (int) $project->id
                ? ['ok' => true, 'status' => 200, 'message' => 'That ticket is already linked to this project.', 'data' => ['ticket_id' => (string) $ticketId, 'project_id' => (string) $project->id, 'already_linked' => true]]
                : $this->refuse(422, 'This ticket is already linked to ' . $this->projectName((int) $winner->project_id, (int) $context['sub_institute_id']) . '.');
        }

        return ['ok' => true, 'status' => 201, 'message' => 'Ticket linked to the project.', 'data' => ['ticket_id' => (string) $ticketId, 'project_id' => (string) $project->id, 'already_linked' => false]];
    }

    /**
     * Take a ticket out of a project. The ticket, and any task it has, are not touched. Idempotent: a ticket that is not linked is "removed: 0", not an error.
     *
     * @param  array{user_id:int, sub_institute_id:int, syear:string}  $context
     * @return array{ok:bool, status:int, message:string, data:array<string,mixed>}
     */
    public function unlink(array $context, int $projectId, int $ticketId): array
    {
        $removed = SupportProjects::ticketsReady()
            ? DB::table('task_management_project_tickets')->where('sub_institute_id', $context['sub_institute_id'])->where('project_id', $projectId)->where('ticket_id', $ticketId)->delete()
            : 0;

        return [
            'ok' => true, 'status' => 200,
            'message' => $removed ? 'Ticket unlinked from the project.' : 'That ticket was not linked to this project.',
            'data' => ['ticket_id' => (string) $ticketId, 'project_id' => (string) $projectId, 'removed' => $removed],
        ];
    }

    /**
     * The picker: open tickets of this organisation that could be linked, those of the project's own customer first. A ticket already linked to ANOTHER project is offered with the
     * project's name (so the screen can say "already in ..."); one already linked to THIS project is left out.
     *
     * @param  array{user_id:int, sub_institute_id:int, syear:string}  $context
     * @return array{tickets: list<array<string,mixed>>, capped: bool}
     */
    public function options(array $context, ?object $project, string $search): array
    {
        $customer = $project?->crm_organization_id !== null ? (int) $project->crm_organization_id : null;

        $query = DB::table('crm_tickets as k')
            ->leftJoin('crm_organizations as o', 'o.id', '=', 'k.organization_id')
            ->where('k.sub_institute_id', $context['sub_institute_id'])
            ->whereNull('k.deleted_at')
            ->whereRaw("UPPER(COALESCE(k.status, '')) <> 'CLOSED'")
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('k.ticket_no', 'like', '%' . $search . '%')->orWhere('k.title', 'like', '%' . $search . '%')));

        if (SupportProjects::ticketsReady()) {
            $query->leftJoin('task_management_project_tickets as l', function ($join) {
                $join->on('l.ticket_id', '=', 'k.id')->on('l.sub_institute_id', '=', 'k.sub_institute_id');
            })->leftJoin('task_management_projects as lp', 'lp.id', '=', 'l.project_id');
            if ($project !== null) {
                $query->where(fn ($q) => $q->whereNull('l.project_id')->orWhere('l.project_id', '<>', $project->id));
            }
            $select = ['k.id', 'k.ticket_no', 'k.title', 'k.status', 'k.priority', 'k.organization_id', 'o.name as organization_name', 'lp.id as linked_project_id', 'lp.name as linked_project_name'];
        } else {
            $select = ['k.id', 'k.ticket_no', 'k.title', 'k.status', 'k.priority', 'k.organization_id', 'o.name as organization_name'];
        }

        // The project's own customer first (a plain comparison, true = 1, so the descending order puts them at the top on both databases), then the newest.
        if ($customer !== null) {
            $query->orderByRaw('CASE WHEN k.organization_id = ? THEN 0 ELSE 1 END', [$customer]);
        }
        $rows = $query->orderByDesc('k.id')->limit(51)->get($select);

        return [
            'tickets' => $rows->take(50)->map(fn ($row) => [
                'id' => (string) $row->id,
                'ticket_no' => $row->ticket_no,
                'title' => $row->title,
                'status' => $row->status,
                'priority' => $row->priority,
                'organization' => $row->organization_id ? ['id' => (string) $row->organization_id, 'name' => $row->organization_name] : null,
                'same_customer' => $customer !== null && (int) $row->organization_id === $customer,
                'linked_project' => ($row->linked_project_id ?? null) ? ['id' => (string) $row->linked_project_id, 'name' => $row->linked_project_name] : null,
            ])->values()->all(),
            // Said out loud rather than letting a capped list look complete.
            'capped' => $rows->count() > 50,
        ];
    }

    /**
     * The tickets (of this list) whose linked task is alive AND may be seen by this viewer: ticket id => task id. Nothing is asked while linked tasks are off.
     *
     * @param  list<int>  $ticketIds
     * @return array<int,int>
     */
    private function ticketsWithATaskThisViewerMaySee(array $context, array $ticketIds): array
    {
        if ($ticketIds === [] || ! LinkedTaskService::enabled()) {
            return [];
        }

        $query = DB::table('task_links as tl')
            ->join('task as t', 't.id', '=', 'tl.task_id')
            ->where('tl.sub_institute_id', $context['sub_institute_id'])
            ->where('tl.source_type', LinkedTaskService::TICKET)
            ->whereIn('tl.source_id', $ticketIds)
            ->whereNull('t.deleted_at');
        LinkedTaskService::whereVisibleTo($query, 't', (int) $context['user_id'], ProjectVisibility::for((int) $context['user_id'], (int) $context['sub_institute_id'])->isPrivileged());

        return $query->pluck('t.id', 'tl.source_id')->map(fn ($id) => (int) $id)->mapWithKeys(fn ($taskId, $ticketId) => [(int) $ticketId => $taskId])->all();
    }

    private function projectName(int $projectId, int $tenantId): string
    {
        return (string) (DB::table('task_management_projects')->where('id', $projectId)->where('sub_institute_id', $tenantId)->value('name') ?: 'another project');
    }

    /** @return array{ok:bool, status:int, message:string} */
    private function refuse(int $status, string $message): array
    {
        return ['ok' => false, 'status' => $status, 'message' => $message];
    }
}
