<?php

namespace App\Http\Controllers\Api\Crm;

use App\Domain\Crm\Support\TicketSlaCalculator;
use App\Domain\Crm\Support\TicketStatusLedger;
use App\Domain\CustomerPortal\CustomerProducts;
use App\Domain\CustomerPortal\TicketConversation;
use App\Http\Controllers\Api\Concerns\ResolvesApiIdentity;
use App\Http\Controllers\Api\Crm\Concerns\HasCrmAuditTrail;
use App\Http\Controllers\Api\Crm\Concerns\HasCrmBulkActions;
use App\Http\Controllers\Api\Crm\Concerns\HasCrmDocuments;
use App\Http\Controllers\Api\Crm\Concerns\HasCrmEmailLinks;
use App\Http\Controllers\Api\Crm\Concerns\HasCrmExport;
use App\Http\Controllers\Controller;
use App\Services\TaskManagement\LinkedTaskService;
use App\Support\ColumnExists;
use App\Support\SubjectAuthority;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Tickets - the legacy CRM's "HelpDesk" module, relabeled. The centerpiece of
 * the Support phase: the only entity here with real cross-entity business
 * logic (see applyContractConsumption()/adjustContractUsedUnits() below).
 *
 * No duplicate-detection/merge pair - a Support ticket is a unique incident,
 * never a "same record entered twice" the way a Lead/Contact/Organization/
 * Product is.
 *
 * service_contract_id/asset_id are read/written as plain foreign keys here,
 * validated with rejectUnknownReference() the same way every other CRM
 * controller validates its own references - this controller never imports or
 * depends on CrmServiceContractController/CrmAssetController as classes
 * (those are sibling controllers built in parallel, each its own isolated
 * file); crm_service_contracts is read/written directly via DB::table() in
 * adjustContractUsedUnits() below for exactly that reason.
 */
class CrmTicketController extends Controller
{
    use ResolvesApiIdentity;
    use HasCrmBulkActions;
    use HasCrmExport;
    use HasCrmDocuments;
    use HasCrmEmailLinks;
    use HasCrmAuditTrail;

    /** @var array<string, string> db column => CSV header, in export column order. */
    private const EXPORT_COLUMNS = [
        'title' => 'Title', 'status' => 'Status', 'priority' => 'Priority', 'severity' => 'Severity',
        'category' => 'Category', 'hours' => 'Hours', 'days' => 'Days',
        'description' => 'Description', 'solution' => 'Solution', 'assigned_to' => 'Assigned To (user id)',
    ];

    public function index(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));
        $page = max(1, (int) $request->input('page', 1));

        $query = $this->baseQuery($identity['sub_institute_id']);

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where('t.title', 'like', "%{$search}%");
        }

        if ($status = $request->input('status')) {
            $query->where('t.status', $status);
        }

        if ($priority = $request->input('priority')) {
            $query->where('t.priority', $priority);
        }

        if ($severity = $request->input('severity')) {
            $query->where('t.severity', $severity);
        }

        if ($category = $request->input('category')) {
            $query->where('t.category', $category);
        }

        if ($organizationId = $request->input('organization_id')) {
            $query->where('t.organization_id', $organizationId);
        }

        if ($contactId = $request->input('contact_id')) {
            $query->where('t.contact_id', $contactId);
        }

        if ($assetId = $request->input('asset_id')) {
            $query->where('t.asset_id', $assetId);
        }

        if ($serviceContractId = $request->input('service_contract_id')) {
            $query->where('t.service_contract_id', $serviceContractId);
        }

        if ($assignedTo = $request->input('assigned_to')) {
            $query->where('t.assigned_to', $assignedTo);
        }

        // `source=portal`: the tickets customers raised themselves in the portal.
        if ($request->input('source') === 'portal') {
            ColumnExists::has('crm_tickets', 'source') ? $query->where('t.source', 'portal') : $query->whereRaw('1 = 0');
        }

        // `customer_product_id` and `open=1`: the tickets about one product a customer bought, and only the ones not Closed. The "Open tickets: N" chip of an organisation's Products tab opens
        // them in the Tickets tab, so `open` is the very rule that chip counted with (CustomerProducts: status empty or not 'Closed'). A host without the portal's column has no such tickets.
        if ($customerProductId = $request->input('customer_product_id')) {
            ColumnExists::has('crm_tickets', 'customer_product_id') ? $query->where('t.customer_product_id', (int) $customerProductId) : $query->whereRaw('1 = 0');
        }

        if ($request->boolean('open')) {
            $query->where(fn ($open) => $open->whereNull('t.status')->orWhere('t.status', '<>', 'Closed'));
        }

        $sortableColumns = ['title', 'status', 'priority', 'created_at'];
        $sortBy = in_array($request->input('sort_by'), $sortableColumns, true) ? $request->input('sort_by') : 'created_at';
        $sortDir = strtolower((string) $request->input('sort_dir')) === 'desc' ? 'desc' : 'asc';

        $total = (clone $query)->count();
        $rows = $query->orderBy('t.' . $sortBy, $sortDir)->forPage($page, $perPage)->get();
        $policies = TicketSlaCalculator::policiesFor($identity['sub_institute_id']);
        // The finish time of the Closed tickets of this page: ONE read of the status history for the whole page, and none when no ticket on it needs it.
        $closedAt = TicketSlaCalculator::finishMomentsFor($rows, $policies);

        return response()->json([
            'status' => 1,
            'message' => 'Tickets.',
            'data' => [
                'items' => $rows->map(fn ($row) => $this->resource($row, $policies, $closedAt))->all(),
                'pagination' => [
                    'current_page' => $page,
                    'last_page' => (int) max(1, ceil($total / $perPage)),
                    'per_page' => $perPage,
                    'total' => $total,
                ],
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $row = $this->ownRowJoined($identity['sub_institute_id'], $id);

        if (! $row) {
            return response()->json(['status' => 0, 'message' => 'Ticket not found.'], 404);
        }

        return response()->json(['status' => 1, 'message' => 'Ticket.', 'data' => $this->singleResource($row, $identity['sub_institute_id'])]);
    }

    /**
     * GET tickets/{id}/task: the task that stands for this ticket, for the card on the ticket page (chain effort W6). Read only; the right is the ticket's own view right.
     *
     *  - `enabled` is false while linked tasks are switched off (or the tables are not there): the page then shows no card at all.
     *  - `task` is the live task of the ticket, or null. An assigned open ticket gets its task from the assignment mirror, a closed ticket has none by design. It carries no description (the
     *    ticket page already shows the ticket's own), and `canOpen` says whether this viewer may open it in My Tasks (LinkedTaskService::visibleToSql): a task they may not open is shown, not opened.
     *  - `canPickUp` is the very rule of the claim (SupportQueueController::claim): the ticket is not deleted, has nobody, and is not Closed. Picking up is that existing self-service call; nothing new is written here.
     */
    public function task(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $ticket = $this->ownRow($identity['sub_institute_id'], $id);

        if (! $ticket) {
            return response()->json(['status' => 0, 'message' => 'Ticket not found.'], 404);
        }

        if (! LinkedTaskService::enabled()) {
            return response()->json(['status' => 1, 'message' => 'Ticket task.', 'data' => ['enabled' => false, 'task' => null, 'canPickUp' => false]]);
        }

        $viewer = (int) $identity['user_id'];
        $task = app(LinkedTaskService::class)->taskForSource(
            $identity['sub_institute_id'], LinkedTaskService::TICKET, $id, $viewer, SubjectAuthority::userSatisfies($viewer, SubjectAuthority::TASK_PRIVILEGED),
        );
        $status = $ticket->status === null ? null : trim((string) $ticket->status);

        return response()->json(['status' => 1, 'message' => 'Ticket task.', 'data' => [
            'enabled' => true,
            'task' => $task,
            'canPickUp' => $ticket->assigned_to === null && $status !== null && strcasecmp($status, 'Closed') !== 0,
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:191',
            'organizationId' => 'nullable|integer',
            'contactId' => 'nullable|integer',
            'productId' => 'nullable|integer',
            'assetId' => 'nullable|integer',
            'serviceContractId' => 'nullable|integer',
            'status' => 'nullable|string|max:50',
            'priority' => 'nullable|string|max:50',
            'severity' => 'nullable|string|max:50',
            'category' => 'nullable|string|max:100',
            'description' => 'nullable|string',
            'solution' => 'nullable|string',
            'hours' => 'nullable|numeric|min:0',
            'days' => 'nullable|numeric|min:0',
            'assignedTo' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        foreach ([
            ['organizationId', 'crm_organizations', 'Organization'],
            ['contactId', 'crm_contacts', 'Contact'],
            ['productId', 'crm_products', 'Product'],
            ['assetId', 'crm_assets', 'Asset'],
            ['serviceContractId', 'crm_service_contracts', 'Service contract'],
        ] as [$field, $table, $label]) {
            if (($rejection = $this->rejectUnknownReference($request, $identity['sub_institute_id'], $field, $table, $label)) !== null) {
                return $rejection;
            }
        }

        $data = $this->payload($request);
        $data['status'] = $data['status'] !== null && $data['status'] !== '' ? $data['status'] : 'Open';
        $data['ticket_no'] = 'TT-' . Str::upper(Str::random(8));
        $data['sub_institute_id'] = $identity['sub_institute_id'];
        $data['created_by'] = $identity['user_id'];
        $data['created_at'] = now();
        $data['updated_at'] = now();

        $id = DB::transaction(function () use ($data) {
            $id = DB::table('crm_tickets')->insertGetId($data);

            // $oldTicket is null here - a ticket created already Closed has no
            // "old state" to diff against, same reasoning applyContractConsumption()'s
            // own docblock gives for every other call site.
            $this->applyContractConsumption(null, $data);

            return $id;
        });

        $row = $this->ownRowJoined($identity['sub_institute_id'], $id);

        return response()->json(['status' => 1, 'message' => 'Ticket created.', 'data' => $this->singleResource($row, $identity['sub_institute_id'])], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        // Fetched BEFORE any change is applied - applyContractConsumption()
        // needs the ticket's state as it stood before this request, not
        // after, to correctly diff old-vs-new contract consumption.
        $oldTicket = $this->ownRow($identity['sub_institute_id'], $id);

        if (! $oldTicket) {
            return response()->json(['status' => 0, 'message' => 'Ticket not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'title' => 'sometimes|required|string|max:191',
            'organizationId' => 'nullable|integer',
            'contactId' => 'nullable|integer',
            'productId' => 'nullable|integer',
            'assetId' => 'nullable|integer',
            'serviceContractId' => 'nullable|integer',
            'status' => 'nullable|string|max:50',
            'priority' => 'nullable|string|max:50',
            'severity' => 'nullable|string|max:50',
            'category' => 'nullable|string|max:100',
            'description' => 'nullable|string',
            'solution' => 'nullable|string',
            'hours' => 'nullable|numeric|min:0',
            'days' => 'nullable|numeric|min:0',
            'assignedTo' => 'nullable|integer',
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        foreach ([
            ['organizationId', 'crm_organizations', 'Organization'],
            ['contactId', 'crm_contacts', 'Contact'],
            ['productId', 'crm_products', 'Product'],
            ['assetId', 'crm_assets', 'Asset'],
            ['serviceContractId', 'crm_service_contracts', 'Service contract'],
        ] as [$field, $table, $label]) {
            if (($rejection = $this->rejectUnknownReference($request, $identity['sub_institute_id'], $field, $table, $label)) !== null) {
                return $rejection;
            }
        }

        $data = $this->payload($request, forUpdate: true);
        $data['updated_by'] = $identity['user_id'];
        $data['updated_at'] = now();

        // Showing a ticket to a customer was decided for ITS organisation. Moved to another one, it is hidden again (and loses the other
        // organisation's product) until somebody decides for the new one.
        if (array_key_exists('organization_id', $data) && (int) $data['organization_id'] !== (int) $oldTicket->organization_id
            && ColumnExists::has('crm_tickets', 'portal_visible')) {
            $data['portal_visible'] = 0;
            $data['customer_product_id'] = null;
        }

        // The FULL new state of the 4 fields applyContractConsumption() cares
        // about - not just whatever this request happened to touch. A plain
        // PUT that only changes `priority`, say, must still see the ticket's
        // own already-Closed status/contract/hours/days as they stand, or
        // this would wrongly read them as reset to null.
        $merged = [
            'service_contract_id' => array_key_exists('service_contract_id', $data) ? $data['service_contract_id'] : $oldTicket->service_contract_id,
            'status' => array_key_exists('status', $data) ? $data['status'] : $oldTicket->status,
            'hours' => array_key_exists('hours', $data) ? $data['hours'] : $oldTicket->hours,
            'days' => array_key_exists('days', $data) ? $data['days'] : $oldTicket->days,
        ];

        DB::transaction(function () use ($id, $data, $oldTicket, $merged, $identity) {
            $this->maybeWriteStatusHistory($id, $oldTicket->status, $merged['status'], $identity['user_id']);

            DB::table('crm_tickets')->where('id', $id)->update($data);

            $this->applyContractConsumption($oldTicket, $merged);
        });

        // Deliberately outside the transaction above (matches this trait's own
        // post-commit convention) - $oldTicket, not $existing, since that is
        // the name this controller's own update() already captures the
        // pre-write row under.
        $this->recordCrmAudit('crm.ticket.updated', $identity['sub_institute_id'], $this->auditEntityType(), $id, $identity['user_id'], (array) $oldTicket, array_merge((array) $oldTicket, $data));

        $row = $this->ownRowJoined($identity['sub_institute_id'], $id);

        return response()->json(['status' => 1, 'message' => 'Ticket updated.', 'data' => $this->singleResource($row, $identity['sub_institute_id'])]);
    }

    /** Dedicated status-change endpoint (e.g. a list/detail-page status dropdown) - same history-writing + contract-consumption rule as update(), just a narrower, purpose-built surface. */
    public function changeStatus(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $oldTicket = $this->ownRow($identity['sub_institute_id'], $id);

        if (! $oldTicket) {
            return response()->json(['status' => 0, 'message' => 'Ticket not found.'], 404);
        }

        $validator = Validator::make($request->all(), ['status' => 'required|string|max:50']);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $newStatus = $request->input('status');

        // service_contract_id/hours/days are untouched by this endpoint - only
        // `status` itself changes - so the merged "new state" reuses the
        // ticket's own current values for the other 3 fields.
        $merged = [
            'service_contract_id' => $oldTicket->service_contract_id,
            'status' => $newStatus,
            'hours' => $oldTicket->hours,
            'days' => $oldTicket->days,
        ];

        DB::transaction(function () use ($id, $oldTicket, $newStatus, $merged, $identity) {
            $this->maybeWriteStatusHistory($id, $oldTicket->status, $newStatus, $identity['user_id']);

            DB::table('crm_tickets')->where('id', $id)->update([
                'status' => $newStatus,
                'updated_by' => $identity['user_id'],
                'updated_at' => now(),
            ]);

            $this->applyContractConsumption($oldTicket, $merged);
        });

        $row = $this->ownRowJoined($identity['sub_institute_id'], $id);

        return response()->json(['status' => 1, 'message' => 'Status updated.', 'data' => $this->singleResource($row, $identity['sub_institute_id'])]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $existing = $this->ownRow($identity['sub_institute_id'], $id);

        if (! $existing) {
            return response()->json(['status' => 0, 'message' => 'Ticket not found.'], 404);
        }

        DB::table('crm_tickets')->where('id', $id)->update([
            'deleted_at' => now(),
            'deleted_by' => $identity['user_id'],
        ]);

        $this->recordCrmAudit(
            'crm.ticket.deleted', $identity['sub_institute_id'], $this->auditEntityType(), $id, $identity['user_id'],
            (array) $existing,
            array_merge((array) $existing, ['deleted_at' => now()->toDateTimeString(), 'deleted_by' => $identity['user_id']]),
        );

        return response()->json(['status' => 1, 'message' => 'Ticket moved to Recycle Bin.']);
    }

    public function bulkDelete(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        return $this->bulkDeleteRows($request, 'crm_tickets', $identity['sub_institute_id'], $identity['user_id'], 'Ticket');
    }

    public function bulkAssign(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        return $this->bulkAssignRows($request, 'crm_tickets', $identity['sub_institute_id'], $identity['user_id'], 'Ticket');
    }

    // ── Comments sub-resource (flat, append-only - no soft-deletes) ────────

    public function getComments(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        if (! $this->ownRow($identity['sub_institute_id'], $id)) {
            return response()->json(['status' => 0, 'message' => 'Ticket not found.'], 404);
        }

        $rows = $this->commentQuery($id)->orderBy('tc.created_at')->orderBy('tc.id')->get();
        $files = $this->filesByComment($identity['sub_institute_id'], $id);

        return response()->json([
            'status' => 1,
            'message' => 'Ticket comments.',
            'data' => $rows->map(fn ($row) => $this->commentResource($row, $files))->all(),
        ]);
    }

    public function addComment(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $ticket = $this->ownRow($identity['sub_institute_id'], $id);

        if (! $ticket) {
            return response()->json(['status' => 0, 'message' => 'Ticket not found.'], 404);
        }

        $validator = Validator::make($request->all(), [
            'comment' => 'required|string',
            'visibility' => ['nullable', Rule::in([TicketConversation::INTERNAL, TicketConversation::CUSTOMER])],
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        // A reply is an internal note unless somebody says it is for the customer, and the customer can only be written to on a ticket they see.
        $visibility = $request->input('visibility') === TicketConversation::CUSTOMER ? TicketConversation::CUSTOMER : TicketConversation::INTERNAL;

        if ($visibility === TicketConversation::CUSTOMER && ! ($ticket->portal_visible ?? false)) {
            return response()->json(['status' => 0, 'message' => 'The customer does not see this ticket. Show it in the portal first, or keep the reply internal.'], 422);
        }

        // Checked before anything is written, so a refused file never leaves half a reply behind.
        $files = array_values(array_filter(Arr::wrap($request->file('files'))));

        if (($problem = TicketConversation::fileProblem($files)) !== null) {
            return response()->json(['status' => 0, 'message' => $problem], 422);
        }

        $commentId = DB::transaction(function () use ($request, $identity, $ticket, $id, $visibility, $files) {
            $comment = [
                'ticket_id' => $id,
                'sub_institute_id' => $identity['sub_institute_id'],
                'comment' => $request->input('comment'),
                'created_by' => $identity['user_id'],
                'created_at' => now(),
                'updated_at' => now(),
            ];

            if (ColumnExists::has('crm_ticket_comments', 'visibility')) {
                $comment['visibility'] = $visibility;
            }

            $commentId = DB::table('crm_ticket_comments')->insertGetId($comment);
            TicketConversation::storeFiles($identity['sub_institute_id'], $id, $commentId, $files, $visibility, null, $identity['user_id']);

            // The SLA "first response": set once and never overwritten. On a ticket the customer raised in the portal it is our first reply THEY
            // can read (an internal note answers nobody); on every other ticket it is the first comment, as before.
            $answers = ($ticket->source ?? null) !== 'portal' || $visibility === TicketConversation::CUSTOMER;

            if ($answers && $ticket->first_response_at === null) {
                DB::table('crm_tickets')->where('id', $id)->whereNull('first_response_at')->update(['first_response_at' => now()]);
            }

            return $commentId;
        });

        $row = $this->commentQuery($id)->where('tc.id', $commentId)->first();

        return response()->json(['status' => 1, 'message' => 'Comment added.', 'data' => $this->commentResource($row, $this->filesByComment($identity['sub_institute_id'], $id))], 201);
    }

    // ── The customer portal's side of a ticket (docs/customer-portal/CONTRACT.md 4.2) ──

    /** PATCH tickets/{id}/portal: whether the customer sees this ticket in their portal, and which of their products it is about. */
    public function portal(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $ticket = $this->ownRow($identity['sub_institute_id'], $id);

        if (! $ticket) {
            return response()->json(['status' => 0, 'message' => 'Ticket not found.'], 404);
        }

        $validator = Validator::make($request->all(), ['portalVisible' => 'nullable|boolean', 'customerProductId' => 'nullable|integer']);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $changes = [];

        if ($request->has('customerProductId')) {
            $productId = $request->filled('customerProductId') ? (int) $request->input('customerProductId') : null;

            if ($productId !== null
                && (int) (CustomerProducts::find($identity['sub_institute_id'], $productId)->organization_id ?? 0) !== (int) ($ticket->organization_id ?: -1)) {
                return response()->json(['status' => 0, 'message' => "That product does not belong to the ticket's organisation."], 422);
            }

            $changes['customer_product_id'] = $productId;
        }

        if ($request->filled('portalVisible')) {
            $visible = $request->boolean('portalVisible');

            if ($visible && ! $ticket->organization_id) {
                return response()->json(['status' => 0, 'message' => 'Give the ticket an organisation before showing it to the customer.'], 422);
            }

            $changes['portal_visible'] = $visible ? 1 : 0;
        }

        if ($changes !== []) {
            DB::table('crm_tickets')->where('id', $id)->update($changes + ['updated_by' => $identity['user_id'], 'updated_at' => now()]);
            $this->recordCrmAudit('crm.ticket.updated', $identity['sub_institute_id'], $this->auditEntityType(), $id, $identity['user_id'], (array) $ticket, array_merge((array) $ticket, $changes));
        }

        return response()->json(['status' => 1, 'message' => 'Saved.', 'data' => $this->singleResource($this->ownRowJoined($identity['sub_institute_id'], $id), $identity['sub_institute_id'])]);
    }

    /** GET tickets/{id}/files/{fileId}: staff may download every file of their organisation's ticket, internal ones included. */
    public function downloadFile(Request $request, int $id, int $fileId): Response
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        if (! $this->ownRow($identity['sub_institute_id'], $id)) {
            return response()->json(['status' => 0, 'message' => 'Ticket not found.'], 404);
        }

        $file = TicketConversation::find($identity['sub_institute_id'], $id, $fileId, false);

        return ($file ? TicketConversation::download($file) : null) ?? response()->json(['status' => 0, 'message' => 'File not found.'], 404);
    }

    // ── Status history sub-resource (append-only - no soft-deletes) ────────

    public function statusHistory(Request $request, int $id): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        if (! $this->ownRow($identity['sub_institute_id'], $id)) {
            return response()->json(['status' => 0, 'message' => 'Ticket not found.'], 404);
        }

        $rows = DB::table('crm_ticket_status_history as h')
            ->leftJoin('tbluser as u', 'u.id', '=', 'h.changed_by')
            ->where('h.ticket_id', $id)
            ->orderByDesc('h.created_at')
            ->select('h.*', DB::raw("TRIM(CONCAT(u.first_name, ' ', u.last_name)) as changed_by_name"))
            ->get();

        return response()->json([
            'status' => 1,
            'message' => 'Ticket status history.',
            'data' => $rows->map(fn ($row) => $this->statusHistoryResource($row))->all(),
        ]);
    }

    /** Exports the same rows index() would list (search applied). */
    public function export(Request $request): StreamedResponse|JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $query = DB::table('crm_tickets')
            ->where('sub_institute_id', $identity['sub_institute_id'])
            ->whereNull('deleted_at');

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where('title', 'like', "%{$search}%");
        }

        return $this->exportCsv($query, self::EXPORT_COLUMNS, 'tickets.csv');
    }

    /** CSV import - header fields only, same as every other CRM import. A ticket created already-Closed via import still runs applyContractConsumption() - see store()'s own docblock for why $oldTicket is null here too. */
    public function import(Request $request): JsonResponse
    {
        $identity = $this->resolveApiIdentity($request);

        if (! is_array($identity)) {
            return $identity;
        }

        $validator = Validator::make($request->all(), ['rows' => 'required|array|min:1|max:500']);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $created = 0;
        $results = [];

        foreach ($request->input('rows') as $index => $row) {
            $rowRequest = Request::create('/', 'POST', is_array($row) ? $row : []);

            $rowValidator = Validator::make($rowRequest->all(), [
                'title' => 'required|string|max:191',
                'organizationId' => 'nullable|integer',
            ]);

            if ($rowValidator->fails()) {
                $results[] = ['row' => $index + 1, 'ok' => false, 'reason' => $rowValidator->errors()->first()];
                continue;
            }

            if (($reason = $this->unknownReferenceReason($rowRequest, $identity['sub_institute_id'], 'organizationId', 'crm_organizations')) !== null) {
                $results[] = ['row' => $index + 1, 'ok' => false, 'reason' => "Organization {$reason}"];
                continue;
            }

            $data = $this->payload($rowRequest);
            $data['status'] = $data['status'] !== null && $data['status'] !== '' ? $data['status'] : 'Open';
            $data['ticket_no'] = 'TT-' . Str::upper(Str::random(8));
            $data['sub_institute_id'] = $identity['sub_institute_id'];
            $data['created_by'] = $identity['user_id'];
            $data['created_at'] = now();
            $data['updated_at'] = now();

            DB::transaction(function () use ($data) {
                DB::table('crm_tickets')->insert($data);
                $this->applyContractConsumption(null, $data);
            });

            $created++;
            $results[] = ['row' => $index + 1, 'ok' => true];
        }

        return response()->json([
            'status' => 1,
            'message' => $created === count($results) ? "{$created} ticket(s) imported." : "{$created} of " . count($results) . ' row(s) imported.',
            'data' => ['created' => $created, 'results' => $results],
        ]);
    }

    /**
     * Writes a crm_ticket_status_history row only when the status genuinely
     * changed - shared by update() and changeStatus() so the two can never
     * drift apart on when a history row is (or isn't) written.
     */
    private function maybeWriteStatusHistory(int $ticketId, ?string $fromStatus, ?string $toStatus, int $userId): void
    {
        TicketStatusLedger::writeHistory($ticketId, $fromStatus, $toStatus, $userId);
    }

    /**
     * The one place a ticket's Closed/contract/hours/days state is translated
     * into a change to its service contract's used_units bucket - symmetric
     * and diff-based (not transition-triggered), so the exact same call
     * correctly handles a ticket created already Closed ($oldTicket === null,
     * treated as status=null/contract=null/hours=null/days=null), a plain
     * close, a reopen, editing hours/days while staying Closed, and
     * reassigning service_contract_id while staying Closed. Always called
     * from inside a DB::transaction() that also contains the ticket row
     * write itself, so a crash mid-operation can never leave a ticket Closed
     * with its contract never adjusted.
     */
    private function applyContractConsumption(?object $oldTicket, array $newData): void
    {
        // The rule lives in TicketStatusLedger so a task linked to a ticket
        // closes it through the same code (history + contract hours).
        TicketStatusLedger::applyContractConsumption($oldTicket, $newData);
    }

    private function rejectUnknownReference(Request $request, int $tenantId, string $field, string $table, string $label): ?JsonResponse
    {
        $reason = $this->unknownReferenceReason($request, $tenantId, $field, $table);

        return $reason === null ? null : response()->json(['status' => 0, 'message' => "{$label} {$reason}"], 422);
    }

    private function unknownReferenceReason(Request $request, int $tenantId, string $field, string $table): ?string
    {
        if (! $request->filled($field)) {
            return null;
        }

        $exists = DB::table($table)
            ->where('id', (int) $request->input($field))
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->exists();

        return $exists ? null : 'not found.';
    }

    /** A ticket's comments with who wrote them: a member of staff, or (on a host with the portal's columns) a contact of the customer. */
    private function commentQuery(int $ticketId)
    {
        $query = DB::table('crm_ticket_comments as tc')
            ->leftJoin('tbluser as u', 'u.id', '=', 'tc.created_by')
            ->where('tc.ticket_id', $ticketId)
            ->select('tc.*', DB::raw("TRIM(CONCAT(u.first_name, ' ', u.last_name)) as created_by_name"));

        if (ColumnExists::has('crm_ticket_comments', 'contact_id')) {
            $query->leftJoin('crm_contacts as cc', fn ($join) => $join->on('cc.id', '=', 'tc.contact_id')->on('cc.sub_institute_id', '=', 'tc.sub_institute_id'))
                // A contact may have no first name, and on MariaDB one NULL part turns the whole CONCAT into NULL.
                ->addSelect(DB::raw("TRIM(CONCAT(COALESCE(cc.first_name, ''), ' ', COALESCE(cc.last_name, ''))) as contact_author_name"));
        }

        return $query;
    }

    /** @return array<string, list<array<string, mixed>>> the files sent with a comment, by comment id */
    private function filesByComment(int $tenantId, int $ticketId): array
    {
        $files = [];

        foreach (TicketConversation::filesFor($tenantId, $ticketId, false) as $file) {
            if ($file['commentId'] !== null) {
                $files[$file['commentId']][] = ['id' => $file['id'], 'name' => $file['name'], 'size' => $file['size'], 'mimeType' => $file['mimeType']];
            }
        }

        return $files;
    }

    private function baseQuery(int $tenantId)
    {
        $query = DB::table('crm_tickets as t')
            ->leftJoin('crm_organizations as o', 'o.id', '=', 't.organization_id')
            ->leftJoin('crm_contacts as c', 'c.id', '=', 't.contact_id')
            ->leftJoin('crm_products as p', 'p.id', '=', 't.product_id')
            ->leftJoin('crm_assets as a', 'a.id', '=', 't.asset_id')
            ->leftJoin('crm_service_contracts as sc', 'sc.id', '=', 't.service_contract_id')
            ->leftJoin('tbluser as u', 'u.id', '=', 't.assigned_to')
            ->where('t.sub_institute_id', $tenantId)
            ->whereNull('t.deleted_at')
            ->select(
                't.*',
                'o.name as organization_name',
                DB::raw("TRIM(CONCAT(c.first_name, ' ', c.last_name)) as contact_name"),
                'p.name as product_name',
                'a.asset_name as asset_name',
                'sc.contract_no as service_contract_no',
                DB::raw("TRIM(CONCAT(u.first_name, ' ', u.last_name)) as assigned_to_name"),
            );

        // The customer's product the ticket is about, on a host that has the portal's columns.
        if (ColumnExists::has('crm_tickets', 'customer_product_id') && Schema::hasTable('crm_customer_products') && Schema::hasTable('g2g_product_master')) {
            $query->leftJoin('crm_customer_products as cp', fn ($join) => $join->on('cp.id', '=', 't.customer_product_id')->on('cp.sub_institute_id', '=', 't.sub_institute_id'))
                ->leftJoin('g2g_product_master as pm', fn ($join) => $join->on('pm.id', '=', 'cp.product_master_id')->on('pm.sub_institute_id', '=', 'cp.sub_institute_id'))
                ->addSelect('pm.name as customer_product_name');
        }

        return $query;
    }

    private function ownRow(int $tenantId, int $id): ?object
    {
        return DB::table('crm_tickets')
            ->where('id', $id)
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->first();
    }

    private function ownRowJoined(int $tenantId, int $id): ?object
    {
        return $this->baseQuery($tenantId)->where('t.id', $id)->first();
    }

    protected function documentsLinkedType(): string
    {
        return 'TICKET';
    }

    protected function emailsLinkedType(): string
    {
        return 'TICKET';
    }

    protected function auditEntityType(): string
    {
        return 'crm_tickets';
    }

    /** @return array<string, mixed> */
    private function payload(Request $request, bool $forUpdate = false): array
    {
        $map = [
            'title' => 'title', 'organizationId' => 'organization_id', 'contactId' => 'contact_id',
            'productId' => 'product_id', 'assetId' => 'asset_id', 'serviceContractId' => 'service_contract_id',
            'status' => 'status', 'priority' => 'priority', 'severity' => 'severity', 'category' => 'category',
            'description' => 'description', 'solution' => 'solution', 'hours' => 'hours', 'days' => 'days',
            'assignedTo' => 'assigned_to',
        ];

        $data = [];

        foreach ($map as $requestKey => $column) {
            if ($forUpdate && ! $request->has($requestKey)) {
                continue;
            }

            $data[$column] = $request->input($requestKey);
        }

        foreach (['organization_id', 'contact_id', 'product_id', 'asset_id', 'service_contract_id', 'assigned_to'] as $nullableIdColumn) {
            if (array_key_exists($nullableIdColumn, $data) && $data[$nullableIdColumn] === '') {
                $data[$nullableIdColumn] = null;
            }
        }

        return $data;
    }

    /**
     * One ticket's answer (detail, create, update, status change): the organisation's SLA policies are read once for it, and so is the moment it was last closed when its finish time needs one.
     *
     * @return array<string, mixed>
     */
    private function singleResource(object $row, int $tenantId): array
    {
        $policies = TicketSlaCalculator::policiesFor($tenantId);
        $answer = $this->resource($row, $policies, TicketSlaCalculator::finishMomentsFor([$row], $policies));
        if (! $this->hasPortalColumns($row)) {
            return $answer;
        }

        $files = TicketConversation::filesFor($tenantId, (int) $row->id, false);

        return $answer + [
            // Files attached to the ticket itself (a portal ticket is raised with them); a reply's files are on the reply.
            'files' => array_values(array_filter($files, fn (array $file) => $file['commentId'] === null)),
        ];
    }

    /**
     * Whether this host has run the customer portal's ticket migration. Without it the answer stays exactly what it was before the portal.
     */
    private function hasPortalColumns(object $row): bool
    {
        return property_exists($row, 'portal_visible');
    }

    /** @return array<string, mixed> */
    private function portalFields(object $row): array
    {
        if (! $this->hasPortalColumns($row)) {
            return [];
        }

        return [
            'source' => $row->source,
            'portalVisible' => (bool) $row->portal_visible,
            'customerProductId' => $row->customer_product_id ? (string) $row->customer_product_id : null,
            'customerProductName' => $row->customer_product_name ?? null,
            'lastCustomerReplyAt' => $row->last_customer_reply_at,
        ];
    }

    /**
     * @param  array<string, object>  $policies  From TicketSlaCalculator::policiesFor() -
     *                                            fetched once per request by the caller, never refetched per row.
     * @param  array<int, string>  $closedAt  From TicketSlaCalculator::finishMomentsFor() - ticket id => the moment it was last closed;
     *                                         fetched once per list by the caller (one read for the page), used only by the finish time.
     * @return array<string, mixed>
     */
    private function resource(object $row, array $policies = [], array $closedAt = []): array
    {
        $sla = TicketSlaCalculator::forTicket($row, $policies, $closedAt);

        return [
            'id' => (string) $row->id,
            'legacyId' => $row->legacy_id !== null ? (string) $row->legacy_id : null,
            'ticketNo' => $row->ticket_no,
            'title' => $row->title,
            'organizationId' => $row->organization_id ? (string) $row->organization_id : null,
            'organizationName' => $row->organization_name ?? null,
            'contactId' => $row->contact_id ? (string) $row->contact_id : null,
            'contactName' => ($row->contact_name ?? '') !== '' ? $row->contact_name : null,
            'productId' => $row->product_id ? (string) $row->product_id : null,
            'productName' => $row->product_name ?? null,
            'assetId' => $row->asset_id ? (string) $row->asset_id : null,
            'assetName' => $row->asset_name ?? null,
            'serviceContractId' => $row->service_contract_id ? (string) $row->service_contract_id : null,
            'serviceContractNo' => $row->service_contract_no ?? null,
            'status' => $row->status,
            'priority' => $row->priority,
            'severity' => $row->severity,
            'category' => $row->category,
            'description' => $row->description,
            'solution' => $row->solution,
            'hours' => $row->hours !== null ? (float) $row->hours : null,
            'days' => $row->days !== null ? (float) $row->days : null,
            'firstResponseAt' => $row->first_response_at,
            'slaDueAt' => $sla['dueAt'],
            'slaStatus' => $sla['status'],
            'slaResponseHours' => $sla['responseHours'],
            // Sales & Marketing gap-closure, Wave 6: set once by the hourly
            // crm:tickets-escalate-sla sweep the moment this ticket's SLA
            // breaches with no response - never cleared, never guessed.
            'slaEscalatedAt' => $row->sla_escalated_at ?? null,
            // Master Setup B9: the time to FINISH the ticket, per priority, on the same clock as the reply time. Visible only (a badge and a "finish by" line):
            // `slaResolutionStatus` is no_target | within | met | breached, and nobody is told, escalated or reassigned because of it.
            'slaResolutionDueAt' => $sla['resolutionDueAt'],
            'slaResolutionStatus' => $sla['resolutionStatus'],
            'slaResolutionHours' => $sla['resolutionHours'],
            'assignedTo' => $row->assigned_to ? (string) $row->assigned_to : null,
            'assignedToName' => ($row->assigned_to_name ?? '') !== '' ? $row->assigned_to_name : null,
            'createdAt' => $row->created_at,
            'updatedAt' => $row->updated_at,
        ] + $this->portalFields($row);
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $files  From filesByComment().
     * @return array<string, mixed>
     */
    private function commentResource(object $row, array $files = []): array
    {
        $fromCustomer = ! empty($row->contact_id);
        $author = (string) ($fromCustomer ? ($row->contact_author_name ?? '') : ($row->created_by_name ?? ''));

        return [
            'id' => (string) $row->id,
            'comment' => $row->comment,
            'createdBy' => $row->created_by ? (string) $row->created_by : null,
            'createdByName' => ($row->created_by_name ?? '') !== '' ? $row->created_by_name : null,
            'createdAt' => $row->created_at,
            'visibility' => $row->visibility ?? TicketConversation::INTERNAL,
            'authorType' => $fromCustomer ? 'customer' : 'staff',
            'authorName' => $author !== '' ? $author : null,
            'files' => $files[(string) $row->id] ?? [],
        ];
    }

    /** @return array<string, mixed> */
    private function statusHistoryResource(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'fromStatus' => $row->from_status,
            'toStatus' => $row->to_status,
            'changedBy' => $row->changed_by ? (string) $row->changed_by : null,
            'changedByName' => ($row->changed_by_name ?? '') !== '' ? $row->changed_by_name : null,
            'createdAt' => $row->created_at,
        ];
    }
}
