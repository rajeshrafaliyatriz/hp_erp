<?php

namespace App\Domain\CustomerPortal;

use App\Services\TaskManagement\LinkedTaskService;
use App\Support\ColumnExists;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "This organisation has this product" (crm_customer_products): the rule that records a purchase when a deal is won, and what staff read and change.
 * docs/customer-portal/CONTRACT.md sections 1, 3 and 4.1. Every read and write is scoped to the tenant given; callers take it from the token.
 */
final class CustomerProducts
{
    public const STATUS_LABELS = [
        'not_started' => 'Not started',
        'in_progress' => 'Being set up',
        'on_hold' => 'On hold',
        'live' => 'Live',
        'cancelled' => 'Cancelled',
    ];

    // ── small shared readings ────────────────────────────────────────────────────

    public static function statusLabel(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? $status;
    }

    /** Live or cancelled: nothing is waiting on anybody any more. */
    public static function isOver(string $status): bool
    {
        return in_array($status, ['live', 'cancelled'], true);
    }

    /** @return array{done: int, total: int, percent: int} */
    public static function ratio(int $done, int $total): array
    {
        return ['done' => $done, 'total' => $total, 'percent' => $total > 0 ? (int) round($done * 100 / $total) : 0];
    }

    /** `Y-m-d` or null, from a date, a datetime or a moment. */
    public static function day(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        $text = trim((string) $value);

        return $text === '' ? null : substr($text, 0, 10);
    }

    public static function personName(?string ...$parts): ?string
    {
        $name = trim(implode(' ', array_filter(array_map(fn (?string $part) => trim((string) $part), $parts))));

        return $name !== '' ? $name : null;
    }

    /** An active user of this organisation: who may own an implementation or take its tasks. */
    public static function isStaff(int $tenant, int $userId): bool
    {
        return DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')->exists();
    }

    // ── the purchase rule ────────────────────────────────────────────────────────

    /**
     * A won deal: the organisation now has the product, and the documents of the deal that were written before the organisation existed get it (the
     * customer would not see them otherwise). Safe to repeat: one row per deal, and only NULL organisation ids are filled.
     *
     * The caller decides what a failure means; OpportunityWon runs it inside a savepoint and keeps the win.
     *
     * @param  object  $opportunity  a row of crm_opportunities of this tenant
     * @param  string|null  $purchasedOn  null = today
     * @return array{created: bool, customerProductId: ?int, quotes: int, salesOrders: int, invoices: int} with $dryRun, what would be done
     */
    public static function applyPurchaseRule(int $tenant, object $opportunity, int $organizationId, ?int $actorId, bool $dryRun = false, ?string $purchasedOn = null): array
    {
        $done = ['created' => false, 'customerProductId' => null, 'quotes' => 0, 'salesOrders' => 0, 'invoices' => 0];
        if ($organizationId <= 0) {
            return $done;
        }
        $opportunityId = (int) $opportunity->id;
        $productId = (int) ($opportunity->product_master_id ?? 0);

        if ($productId > 0 && Schema::hasTable('crm_customer_products')
            && DB::table('g2g_product_master')->where('sub_institute_id', $tenant)->where('id', $productId)->exists()
            // Any row of this deal, a removed one included: whoever removed it decided, and the unique key holds its place.
            && ! DB::table('crm_customer_products')->where('sub_institute_id', $tenant)->where('opportunity_id', $opportunityId)->exists()) {
            $done['created'] = true;
            if (! $dryRun) {
                $done['customerProductId'] = DB::table('crm_customer_products')->insertGetId([
                    'sub_institute_id' => $tenant,
                    'organization_id' => $organizationId,
                    'product_master_id' => $productId,
                    'opportunity_id' => $opportunityId,
                    'status' => 'not_started',
                    'owner_id' => ((int) ($opportunity->assigned_to ?? 0)) ?: null,
                    'purchased_on' => $purchasedOn ?? now()->toDateString(),
                    'portal_visible' => 1,
                    'created_by' => $actorId ?: null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        return array_merge($done, self::fillDocumentOrganization($tenant, $opportunityId, $organizationId, $dryRun));
    }

    /** @return array{quotes: int, salesOrders: int, invoices: int} */
    private static function fillDocumentOrganization(int $tenant, int $opportunityId, int $organizationId, bool $dryRun): array
    {
        $filled = ['quotes' => 0, 'salesOrders' => 0, 'invoices' => 0];
        $blank = fn (string $table, array $ids) => DB::table($table)->where('sub_institute_id', $tenant)->whereIn('id', $ids)->whereNull('organization_id')->whereNull('deleted_at');
        $write = function (string $key, string $table, array $ids) use (&$filled, $blank, $organizationId, $dryRun) {
            if ($ids !== []) {
                $filled[$key] = $dryRun ? $blank($table, $ids)->count() : $blank($table, $ids)->update(['organization_id' => $organizationId, 'updated_at' => now()]);
            }
        };

        $quoteIds = Schema::hasTable('crm_quotes')
            ? DB::table('crm_quotes')->where('sub_institute_id', $tenant)->where('opportunity_id', $opportunityId)->pluck('id')->all()
            : [];
        $write('quotes', 'crm_quotes', $quoteIds);

        if (Schema::hasTable('crm_sales_orders')) {
            $orderIds = DB::table('crm_sales_orders')->where('sub_institute_id', $tenant)
                ->where(fn ($q) => $q->where('opportunity_id', $opportunityId)->orWhereIn('quote_id', $quoteIds))
                ->pluck('id')->all();
            $write('salesOrders', 'crm_sales_orders', $orderIds);

            if ($orderIds !== [] && Schema::hasTable('crm_invoices')) {
                $write('invoices', 'crm_invoices', DB::table('crm_invoices')->where('sub_institute_id', $tenant)->whereIn('sales_order_id', $orderIds)->pluck('id')->all());
            }
        }

        return $filled;
    }

    // ── staff reads ──────────────────────────────────────────────────────────────

    /**
     * @param  array{organizationId?: ?int, productId?: ?int, status?: ?string, search?: ?string, page?: int, perPage?: int}  $filters
     * @return array{items: list<array<string, mixed>>, pagination: array{current_page: int, last_page: int, per_page: int, total: int}}
     */
    public static function paginate(int $tenant, array $filters): array
    {
        $perPage = max(1, min(100, (int) ($filters['perPage'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $query = self::query($tenant);

        if (! empty($filters['organizationId'])) {
            $query->where('cp.organization_id', $filters['organizationId']);
        }
        if (! empty($filters['productId'])) {
            $query->where('cp.product_master_id', $filters['productId']);
        }
        if (! empty($filters['status'])) {
            $query->where('cp.status', $filters['status']);
        }
        if (($search = trim((string) ($filters['search'] ?? ''))) !== '') {
            $like = "%{$search}%";
            $query->where(fn ($q) => $q->where('o.name', 'like', $like)->orWhere('pm.name', 'like', $like)->orWhere('p.name', 'like', $like)->orWhere('p.code', 'like', $like));
        }

        $total = (clone $query)->count();
        $rows = $query->orderByDesc('cp.purchased_on')->orderByDesc('cp.id')->forPage($page, $perPage)->get()->all();

        return [
            'items' => self::resources($tenant, $rows),
            'pagination' => ['current_page' => $page, 'last_page' => (int) max(1, ceil($total / $perPage)), 'per_page' => $perPage, 'total' => $total],
        ];
    }

    /** The row itself, or null when it is another organisation's or removed. */
    public static function find(int $tenant, int $id): ?object
    {
        return DB::table('crm_customer_products')->where('sub_institute_id', $tenant)->where('id', $id)->whereNull('deleted_at')->first();
    }

    /** CustomerProductDetail: everything staff see, hidden items and draft updates included. */
    public static function detail(int $tenant, int $id): ?array
    {
        $row = self::query($tenant)->where('cp.id', $id)->first();
        if ($row === null) {
            return null;
        }
        $items = Implementation::itemsFor($tenant, [(int) $row->id]);

        return self::resources($tenant, [$row], $items)[0] + [
            'items' => $items->map(fn (object $item) => [
                'id' => (string) $item->id,
                'kind' => $item->kind,
                'title' => $item->title,
                'customerLabel' => $item->customer_label,
                'customerNote' => $item->customer_note,
                'customerVisible' => (bool) $item->customer_visible,
                'needsCustomer' => (bool) $item->needs_customer,
                'state' => $item->state,
                'stateSource' => $item->has_task ? 'task' : 'manual',
                'taskId' => $item->has_task ? (string) $item->task_id : null,
                'taskTitle' => $item->task_title,
                'assigneeName' => $item->assignee_name,
                'dueDate' => $item->due,
                'doneOn' => $item->done_on,
                'sortOrder' => (int) $item->sort_order,
            ])->values()->all(),
            'updates' => CustomerUpdates::forProduct($tenant, (int) $row->id),
        ];
    }

    // ── staff writes ─────────────────────────────────────────────────────────────

    /**
     * A product added by hand (no deal behind it).
     *
     * @param  array{organizationId: int, productId: int, purchasedOn?: ?string, ownerId?: ?int}  $data
     * @return array{ok: bool, code: int, message: string, id?: int}
     */
    public static function create(int $tenant, int $actorId, array $data): array
    {
        if (! DB::table('crm_organizations')->where('sub_institute_id', $tenant)->where('id', $data['organizationId'])->whereNull('deleted_at')->exists()) {
            return self::refuse(422, 'Organization not found.');
        }
        $product = DB::table('g2g_product_master')->where('sub_institute_id', $tenant)->where('id', $data['productId'])->first(['status']);
        if ($product === null) {
            return self::refuse(422, 'Product not found.');
        }
        if ($product->status === 'archived') {
            return self::refuse(422, 'That product is archived.');
        }
        $ownerId = empty($data['ownerId']) ? null : (int) $data['ownerId'];
        if ($ownerId !== null && ! self::isStaff($tenant, $ownerId)) {
            return self::refuse(422, 'The owner is not an active user of your organisation.');
        }

        $id = DB::table('crm_customer_products')->insertGetId([
            'sub_institute_id' => $tenant,
            'organization_id' => (int) $data['organizationId'],
            'product_master_id' => (int) $data['productId'],
            'status' => 'not_started',
            'owner_id' => $ownerId,
            'purchased_on' => self::day($data['purchasedOn'] ?? null) ?? now()->toDateString(),
            'portal_visible' => 1,
            'created_by' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return ['ok' => true, 'code' => 201, 'message' => 'Product added.', 'id' => $id];
    }

    /**
     * Only the keys present are changed. A different expected date publishes a `date_change` update to the customer, and one later than the promised date
     * needs a reason: a new one each time it slips further.
     *
     * @param  array<string, mixed>  $data  status?, ownerId?, targetDate?, delayReason?, notes?, portalVisible?
     * @return array{ok: bool, code: int, message: string}
     */
    public static function update(int $tenant, int $actorId, int $id, array $data): array
    {
        return DB::transaction(function () use ($tenant, $actorId, $id, $data) {
            $row = DB::table('crm_customer_products')->where('sub_institute_id', $tenant)->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first();
            if ($row === null) {
                return self::refuse(404, 'Customer product not found.');
            }
            $changes = [];
            $announce = null;

            if (! empty($data['status']) && $data['status'] !== $row->status) {
                $changes['status'] = $data['status'];
                $changes['went_live_on'] = $data['status'] === 'live' ? now()->toDateString() : null;
            }
            if (array_key_exists('ownerId', $data)) {
                $ownerId = empty($data['ownerId']) ? null : (int) $data['ownerId'];
                if ($ownerId !== null && $ownerId !== (int) $row->owner_id && ! self::isStaff($tenant, $ownerId)) {
                    return self::refuse(422, 'The owner is not an active user of your organisation.');
                }
                $changes['owner_id'] = $ownerId;
            }
            if (array_key_exists('notes', $data)) {
                $changes['notes'] = trim((string) $data['notes']) !== '' ? (string) $data['notes'] : null;
            }
            if (array_key_exists('portalVisible', $data) && $data['portalVisible'] !== null) {
                $changes['portal_visible'] = (bool) $data['portalVisible'];
            }

            $promised = self::day($row->promised_date);
            $old = self::day($row->target_date);
            $new = array_key_exists('targetDate', $data) ? self::day($data['targetDate']) : $old;
            $reason = trim((string) ($data['delayReason'] ?? ''));
            $late = $promised !== null && $new !== null && $new > $promised;

            if ($new !== $old) {
                if ($new === null && $promised !== null) {
                    return self::refuse(422, 'A started implementation needs an expected date.');
                }
                // Moving earlier while still late keeps the reason already given; slipping further needs a fresh one.
                if ($late && $reason === '' && $old !== null && $new < $old) {
                    $reason = trim((string) $row->delay_reason);
                }
                if ($late && $reason === '') {
                    return self::refuse(422, 'Say why the date is later than the promised one (delayReason).');
                }
                $changes['target_date'] = $new;
                $changes['delay_reason'] = $late ? $reason : null;
                if ($old !== null && $new !== null) {
                    $announce = [$old, $new, $late ? $reason : null];
                }
            } elseif (array_key_exists('delayReason', $data)) {
                if ($late && $reason === '') {
                    return self::refuse(422, 'Say why the date is later than the promised one (delayReason).');
                }
                $changes['delay_reason'] = $reason !== '' ? $reason : null;
            }

            if ($changes !== []) {
                DB::table('crm_customer_products')->where('id', $row->id)->update($changes + ['updated_by' => $actorId, 'updated_at' => now()]);
            }
            if ($announce !== null) {
                CustomerUpdates::announceDateChange($tenant, $actorId, $row, ...$announce);
            }

            return ['ok' => true, 'code' => 200, 'message' => 'Saved.'];
        });
    }

    /** Soft delete: the customer no longer sees it, and the deal it came from does not create it again. */
    public static function delete(int $tenant, int $actorId, int $id): bool
    {
        return (bool) DB::table('crm_customer_products')->where('sub_institute_id', $tenant)->where('id', $id)->whereNull('deleted_at')
            ->update(['deleted_at' => now(), 'updated_by' => $actorId, 'updated_at' => now()]);
    }

    // ── internals ────────────────────────────────────────────────────────────────

    private static function query(int $tenant)
    {
        $own = fn (string $alias, string $column) => fn ($join) => $join->on("{$alias}.id", '=', "cp.{$column}")->on("{$alias}.sub_institute_id", '=', 'cp.sub_institute_id');

        return DB::table('crm_customer_products as cp')
            ->leftJoin('crm_organizations as o', $own('o', 'organization_id'))
            ->leftJoin('g2g_product_master as pm', $own('pm', 'product_master_id'))
            ->leftJoin('task_management_projects as p', $own('p', 'project_id'))
            ->leftJoin('crm_opportunities as opp', $own('opp', 'opportunity_id'))
            ->leftJoin('tbluser as u', 'u.id', '=', 'cp.owner_id')
            ->where('cp.sub_institute_id', $tenant)
            ->whereNull('cp.deleted_at')
            ->select(
                'cp.*', 'o.name as organization_name', 'pm.name as product_name', 'p.id as live_project_id', 'p.name as project_name', 'p.code as project_code',
                'opp.name as opportunity_name', 'u.first_name as owner_first', 'u.middle_name as owner_middle', 'u.last_name as owner_last',
            );
    }

    /**
     * The CustomerProduct resource for these rows, with a fixed number of queries whatever the page size.
     *
     * @param  list<object>  $rows
     * @return list<array<string, mixed>>
     */
    private static function resources(int $tenant, array $rows, $items = null): array
    {
        $ids = array_map(fn (object $row) => (int) $row->id, $rows);
        $items = ($items ?? Implementation::itemsFor($tenant, $ids))->groupBy('customer_product_id');

        $work = [];
        $projectIds = array_values(array_filter(array_map(fn (object $row) => (int) $row->live_project_id, $rows)));
        if ($projectIds !== []) {
            $tasks = DB::table('task_management_project_tasks as pt')->join('task as t', 't.id', '=', 'pt.task_id')
                ->whereIn('pt.project_id', $projectIds)->where('t.sub_institute_id', $tenant)->whereNull('t.deleted_at')
                ->whereRaw(LinkedTaskService::notOngoingSql('t'))->get(['pt.project_id', 't.status']);
            foreach ($tasks as $task) {
                $work[(int) $task->project_id] ??= [0, 0];
                $work[(int) $task->project_id][0] += strtoupper((string) $task->status) === 'COMPLETED' ? 1 : 0;
                $work[(int) $task->project_id][1]++;
            }
        }

        $tickets = [];
        if ($ids !== [] && ColumnExists::has('crm_tickets', 'customer_product_id')) {
            $tickets = DB::table('crm_tickets')->where('sub_institute_id', $tenant)->whereIn('customer_product_id', $ids)->whereNull('deleted_at')
                ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '<>', 'Closed'))
                ->groupBy('customer_product_id')->selectRaw('customer_product_id, COUNT(*) as n')->pluck('n', 'customer_product_id')->all();
        }

        $today = Carbon::today()->toDateString();

        return array_map(function (object $row) use ($items, $work, $tickets, $today) {
            $visible = ($items->get($row->id) ?? collect())->where('customer_visible', 1);
            $open = ! self::isOver((string) $row->status);
            $target = self::day($row->target_date);
            [$done, $total] = $work[(int) $row->live_project_id] ?? [0, 0];

            return [
                'id' => (string) $row->id,
                'organizationId' => (string) $row->organization_id,
                'organizationName' => $row->organization_name,
                'productId' => (string) $row->product_master_id,
                'productName' => $row->product_name,
                'status' => $row->status,
                'statusLabel' => self::statusLabel((string) $row->status),
                'ownerId' => $row->owner_id ? (string) $row->owner_id : null,
                'ownerName' => self::personName($row->owner_first, $row->owner_middle, $row->owner_last),
                'purchasedOn' => self::day($row->purchased_on),
                'startDate' => self::day($row->start_date),
                'promisedDate' => self::day($row->promised_date),
                'targetDate' => $target,
                'delayReason' => $row->delay_reason,
                'wentLiveOn' => self::day($row->went_live_on),
                'projectId' => $row->live_project_id ? (string) $row->live_project_id : null,
                'projectName' => $row->project_name,
                'projectCode' => $row->project_code,
                'opportunityId' => $row->opportunity_id ? (string) $row->opportunity_id : null,
                'opportunityName' => $row->opportunity_name,
                'progress' => self::ratio($visible->where('state', 'done')->count(), $visible->count()),
                'work' => self::ratio($done, $total),
                'openTickets' => (int) ($tickets[$row->id] ?? 0),
                'waitingOnCustomer' => $open ? $visible->where('needs_customer', 1)->where('state', '<>', 'done')->count() : 0,
                'overdue' => $open && $target !== null && $target < $today,
                'portalVisible' => (bool) $row->portal_visible,
                'notes' => $row->notes,
                'createdAt' => $row->created_at,
            ];
        }, $rows);
    }

    /** @return array{ok: bool, code: int, message: string} */
    private static function refuse(int $code, string $message): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message];
    }
}
