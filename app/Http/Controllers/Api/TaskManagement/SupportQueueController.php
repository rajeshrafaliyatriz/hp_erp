<?php

namespace App\Http\Controllers\Api\TaskManagement;

use App\Http\Controllers\Api\TaskManagement\Concerns\ResolvesTaskContext;
use App\Http\Controllers\Controller;
use App\Services\Events\EventRecorder;
use App\Services\TaskManagement\LinkedTaskService;
use App\Support\TaskManagement\ApiTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pick up a support ticket from Task Management (Docs/task-integration/CONTRACT.md C4).
 *
 * The queue is the open tickets nobody owns; claiming one makes the caller its assignee and puts a linked task in their My Tasks.
 *
 * Self-service by signature (the pattern behind My Tasks, My Learning and My Capability): the claim takes NO person parameter, so it can
 * only ever assign the caller. It is deliberately not behind the Support module's own edit right, which would also let the caller edit
 * any ticket - and which differs between hosts (on dev only the Administrator holds it; on live the Employee profile does).
 *
 * The claim is one conditional UPDATE: `assigned_to IS NULL` in the WHERE clause is the lock, so two people clicking at the same moment
 * get exactly one winner and one "already taken".
 */
class SupportQueueController extends Controller
{
    use ResolvesTaskContext;

    private const MAX_PER_PAGE = 50;

    public function __construct(private readonly LinkedTaskService $links)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $context = $this->taskContext($request);
        if (! is_array($context)) {
            return $context;
        }

        if (! $this->available()) {
            return $this->ok('Pick-up is not switched on.', ['enabled' => false, 'tickets' => [], 'meta' => ['total' => 0, 'page' => 1, 'per_page' => 0]]);
        }

        $perPage = max(1, min(self::MAX_PER_PAGE, (int) $request->input('per_page', 20)));
        $page = max(1, (int) $request->input('page', 1));

        $query = DB::table('crm_tickets as t')
            ->leftJoin('crm_organizations as o', 'o.id', '=', 't.organization_id')
            ->where('t.sub_institute_id', $context['sub_institute_id'])
            ->whereNull('t.deleted_at')
            ->whereNull('t.assigned_to')
            ->where('t.status', '<>', 'Closed');

        $total = (clone $query)->count();
        $rows = $query->orderBy('t.created_at')->orderBy('t.id')
            ->forPage($page, $perPage)
            ->get(['t.id', 't.ticket_no', 't.title', 't.priority', 't.status', 't.created_at', 'o.name as organization_name']);

        return $this->ok('Unassigned tickets retrieved successfully.', [
            'enabled' => true,
            'tickets' => $rows->map(fn ($r) => [
                'id' => (string) $r->id,
                'ticket_no' => $r->ticket_no,
                'title' => $r->title,
                'priority' => $r->priority,
                'status' => $r->status,
                'organization' => $r->organization_name,
                'created_at' => ApiTime::iso($r->created_at),
            ])->all(),
            'meta' => ['total' => $total, 'page' => $page, 'per_page' => $perPage],
        ]);
    }

    public function claim(Request $request, int $id): JsonResponse
    {
        $context = $this->taskContext($request);
        if (! is_array($context)) {
            return $context;
        }

        if (! $this->available()) {
            return response()->json(['status' => 0, 'message' => 'Picking up tickets is not switched on for this organisation yet.'], 503);
        }

        $tenantId = $context['sub_institute_id'];
        $me = $context['user_id'];

        $outcome = DB::transaction(function () use ($id, $tenantId, $me, $context) {
            $claimed = DB::table('crm_tickets')
                ->where('id', $id)
                ->where('sub_institute_id', $tenantId)
                ->whereNull('deleted_at')
                ->whereNull('assigned_to')
                ->where('status', '<>', 'Closed')
                ->update(['assigned_to' => $me, 'updated_by' => $me, 'updated_at' => now()]);

            if ($claimed === 0) {
                return null;
            }

            $ticket = DB::table('crm_tickets as t')
                ->leftJoin('crm_organizations as o', 'o.id', '=', 't.organization_id')
                ->leftJoin('crm_contacts as c', 'c.id', '=', 't.contact_id')
                ->leftJoin('crm_products as p', 'p.id', '=', 't.product_id')
                ->where('t.id', $id)
                ->first(['t.*', 'o.name as organization_name', DB::raw("TRIM(CONCAT(c.first_name, ' ', c.last_name)) as contact_name"), 'p.name as product_name']);

            // `revive`: a ticket whose earlier task was deleted must hand the claimant a live task, not the dead one's id.
            $fields = LinkedTaskService::ticketFields($ticket);
            $task = $this->links->ensure($tenantId, $context['syear'], LinkedTaskService::TICKET, $id, $me, $me, $fields + ['revive' => true]);

            // A ticket that was somebody else's, then unassigned, still has its OLD task. The ticket now says the claimant, so the task follows it (a task that
            // was finished is reopened first by the sync, because the ticket is open again, and then moves): the claimant must not be answered with another person's task.
            if (! $task['created']) {
                $this->links->syncFromSource($tenantId, $task['task_id'], $me, $me, $fields);
                $this->links->syncFromSource($tenantId, $task['task_id'], $me, $me, []);
            }

            app(EventRecorder::class)->record('crm.ticket.claimed', $tenantId, 'crm_ticket', $id, $me, ['task_id' => $task['task_id'], 'ticket_no' => $ticket->ticket_no]);

            return $task['task_id'];
        });

        if ($outcome === null) {
            $exists = DB::table('crm_tickets')->where('id', $id)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->exists();

            return $exists
                ? response()->json(['status' => 0, 'message' => 'This ticket has already been picked up by someone else, or is closed.'], 409)
                : response()->json(['status' => 0, 'message' => 'Ticket not found.'], 404);
        }

        return $this->ok('Ticket picked up. It is now in your tasks.', ['task_id' => (string) $outcome, 'ticket_id' => (string) $id], 201);
    }

    private function available(): bool
    {
        return LinkedTaskService::enabled() && Schema::hasTable('crm_tickets');
    }
}
