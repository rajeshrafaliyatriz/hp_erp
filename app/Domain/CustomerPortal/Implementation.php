<?php

namespace App\Domain\CustomerPortal;

use App\Services\TaskManagement\CrmMirror\TenantSyear;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\Tasks\TaskPublisher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * How one customer's implementation is planned, started and tracked (docs/customer-portal/CONTRACT.md section 3).
 *
 * An implementation is an ORDINARY Task Management project: this class raises it once, with real tasks, so My Tasks, the Calendar and the Gantt work on it
 * unchanged. `crm_implementation_items` is the customer's view of that work: one row per step, hidden from the customer unless `customer_visible`.
 *
 * ONE SOURCE OF TRUTH PER FACT. An item with a task takes its state and its due date from the task (a due date written on the item overrides the task's,
 * for the case where the customer is told a different day). An item without a task keeps its own.
 */
final class Implementation
{
    public const ITEM_STATES = ['upcoming', 'in_progress', 'on_hold', 'done'];

    public const DEFAULT_DAYS = 20;

    /** The plan a product follows until somebody writes its own: title => needs something from the customer. All are shown to the customer. */
    private const DEFAULT_STEPS = ['Setup' => false, 'Configuration' => false, 'Data' => true, 'Users' => true, 'Training' => false, 'Handover' => false];

    // ── what an item says ────────────────────────────────────────────────────────

    public static function stateFromTask(?string $status): string
    {
        return match (strtoupper(trim((string) $status))) {
            'COMPLETED' => 'done',
            'IN-PROGRESS' => 'in_progress',
            'ON HOLD' => 'on_hold',
            default => 'upcoming',
        };
    }

    /**
     * The items of these customer products that are not removed, in plan order. Each row is the item plus: `has_task` (a live task stands behind it),
     * `state`, `due`, `done_on` (all resolved as the class comment says), `start` (the task's planned start, only while it is not after `due`), `task_title` and `assignee_name` (staff only; CustomerView reads neither).
     *
     * `done_on` of a task item is the day the finished task was last saved: `task` keeps no completion date.
     *
     * @param  list<int>  $customerProductIds
     * @return Collection<int, object>
     */
    public static function itemsFor(int $tenant, array $customerProductIds): Collection
    {
        if ($customerProductIds === []) {
            return collect();
        }

        return DB::table('crm_implementation_items as i')
            ->leftJoin('task as t', fn ($join) => $join->on('t.id', '=', 'i.task_id')->on('t.sub_institute_id', '=', 'i.sub_institute_id')->whereNull('t.deleted_at'))
            ->leftJoin('tbluser as u', 'u.id', '=', 't.task_allocated_to')
            ->where('i.sub_institute_id', $tenant)
            ->whereIn('i.customer_product_id', $customerProductIds)
            ->whereNull('i.deleted_at')
            ->orderBy('i.sort_order')->orderBy('i.id')
            ->get([
                'i.*', 't.id as live_task_id', 't.task_title', 't.status as task_status', 't.task_date', 't.planned_start_date', 't.updated_at as task_updated_at',
                'u.first_name', 'u.middle_name', 'u.last_name',
            ])
            ->map(function (object $item) {
                $item->has_task = $item->live_task_id !== null;
                $item->state = $item->has_task ? self::stateFromTask($item->task_status) : (string) $item->state;
                $item->due = CustomerProducts::day($item->due_date) ?? ($item->has_task ? CustomerProducts::day($item->task_date) : null);
                $start = $item->has_task ? CustomerProducts::day($item->planned_start_date) : null;
                $item->start = $start !== null && $item->due !== null && $start <= $item->due ? $start : null;
                $item->done_on = $item->state === 'done' ? CustomerProducts::day($item->has_task ? $item->task_updated_at : $item->done_at) : null;
                $item->assignee_name = CustomerProducts::personName($item->first_name, $item->middle_name, $item->last_name);

                return $item;
            });
    }

    // ── the plan a product follows ───────────────────────────────────────────────

    /** @return list<array{title: string, customerLabel: ?string, customerVisible: bool, needsCustomer: bool, offsetDays: ?int}> */
    public static function defaultSteps(): array
    {
        $steps = [];
        foreach (self::DEFAULT_STEPS as $title => $needsCustomer) {
            $steps[] = ['title' => $title, 'customerLabel' => null, 'customerVisible' => true, 'needsCustomer' => $needsCustomer, 'offsetDays' => null];
        }

        return $steps;
    }

    /** One step as a request or a template gives it. Visible unless it says otherwise, like the built-in steps. */
    public static function step(array $raw): array
    {
        $label = trim((string) ($raw['customerLabel'] ?? ''));
        $offset = $raw['offsetDays'] ?? null;

        return [
            'title' => trim((string) ($raw['title'] ?? '')),
            'customerLabel' => $label !== '' ? $label : null,
            'customerVisible' => filter_var($raw['customerVisible'] ?? true, FILTER_VALIDATE_BOOL),
            'needsCustomer' => filter_var($raw['needsCustomer'] ?? false, FILTER_VALIDATE_BOOL),
            'offsetDays' => $offset === null || $offset === '' ? null : (int) $offset,
        ];
    }

    /** @return array{isDefault: bool, steps: list<array<string, mixed>>} */
    public static function plan(int $tenant, int $productId): array
    {
        $rows = DB::table('crm_implementation_steps')
            ->where('sub_institute_id', $tenant)->where('product_master_id', $productId)->whereNull('deleted_at')
            ->orderBy('sort_order')->orderBy('id')->get();

        if ($rows->isEmpty()) {
            return ['isDefault' => true, 'steps' => self::defaultSteps()];
        }

        return ['isDefault' => false, 'steps' => $rows->map(fn (object $row) => [
            'title' => $row->title,
            'customerLabel' => $row->customer_label,
            'customerVisible' => (bool) $row->customer_visible,
            'needsCustomer' => (bool) $row->needs_customer,
            'offsetDays' => $row->offset_days !== null ? (int) $row->offset_days : null,
        ])->values()->all()];
    }

    /** Replaces the product's own plan; an empty list removes it, so the built-in one applies again. Implementations already started are not touched. */
    public static function savePlan(int $tenant, int $actorId, int $productId, array $steps): void
    {
        DB::transaction(function () use ($tenant, $actorId, $productId, $steps) {
            DB::table('crm_implementation_steps')->where('sub_institute_id', $tenant)->where('product_master_id', $productId)->whereNull('deleted_at')
                ->update(['deleted_at' => now(), 'updated_by' => $actorId, 'updated_at' => now()]);

            foreach (array_values($steps) as $index => $raw) {
                $step = self::step($raw);
                DB::table('crm_implementation_steps')->insert([
                    'sub_institute_id' => $tenant,
                    'product_master_id' => $productId,
                    'title' => mb_substr($step['title'], 0, 191),
                    'customer_label' => $step['customerLabel'] === null ? null : mb_substr($step['customerLabel'], 0, 191),
                    'offset_days' => $step['offsetDays'],
                    'sort_order' => $index + 1,
                    'customer_visible' => $step['customerVisible'],
                    'needs_customer' => $step['needsCustomer'],
                    'created_by' => $actorId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });
    }

    // ── starting it ──────────────────────────────────────────────────────────────

    /**
     * Once per customer product (409 when its project exists). One project, one workstream "Implementation", and per step one milestone, one task and one item.
     * A project that was deleted in Task Management no longer counts, so the implementation can be started again; the first promised date still stands.
     *
     * @param  array{startDate: string, ownerId: int, durationDays?: ?int, steps?: ?array, syear?: ?string}  $input  already validated for shape
     * @return array{ok: bool, code: int, message: string}
     */
    public static function start(int $tenant, int $actorId, int $customerProductId, array $input): array
    {
        return DB::transaction(function () use ($tenant, $actorId, $customerProductId, $input) {
            // Locked: two people pressing Start get one project.
            $record = DB::table('crm_customer_products')->where('sub_institute_id', $tenant)->where('id', $customerProductId)->whereNull('deleted_at')->lockForUpdate()->first();
            if ($record === null) {
                return self::refuse(404, 'Customer product not found.');
            }
            if ($record->project_id !== null && self::project($tenant, (int) $record->project_id) !== null) {
                return self::refuse(409, 'The implementation of this product has already been started.');
            }
            if ($record->status === 'cancelled') {
                return self::refuse(422, 'This product is cancelled.');
            }

            $product = DB::table('g2g_product_master')->where('sub_institute_id', $tenant)->where('id', $record->product_master_id)->value('name');
            $organisation = DB::table('crm_organizations')->where('sub_institute_id', $tenant)->where('id', $record->organization_id)->whereNull('deleted_at')->first(['id', 'name']);
            if ($product === null || $organisation === null) {
                return self::refuse(422, 'The product or the organisation of this record no longer exists.');
            }

            $ownerId = (int) $input['ownerId'];
            if (! CustomerProducts::isStaff($tenant, $ownerId)) {
                return self::refuse(422, 'The owner is not an active user of your organisation.');
            }
            // Never the calendar year: a task in the wrong school year appears in nobody's list.
            $syear = trim((string) ($input['syear'] ?? '')) ?: TenantSyear::for($tenant);
            if ($syear === null) {
                return self::refuse(422, 'No school year is set up for your organisation, so the project and its tasks would not show. Send syear.');
            }

            $start = Carbon::parse($input['startDate'])->startOfDay();
            $days = (int) ($input['durationDays'] ?? 0) ?: self::DEFAULT_DAYS;
            $due = $start->copy()->addDays($days);
            $steps = ! empty($input['steps'])
                ? array_map(fn (array $raw) => self::step($raw), array_values($input['steps']))
                : self::plan($tenant, (int) $record->product_master_id)['steps'];

            $projectId = DB::table('task_management_projects')->insertGetId([
                // The same code rule as ProjectController::nextCode().
                'code' => 'PRJ-' . str_pad((string) ((int) DB::table('task_management_projects')->where('sub_institute_id', $tenant)->max('id') + 1), 5, '0', STR_PAD_LEFT),
                'name' => mb_substr("{$product} - {$organisation->name}", 0, 191),
                'category' => 'implementation',
                'description' => "Implementation of {$product} for {$organisation->name}.",
                'manager_id' => $ownerId,
                'priority' => 'Medium',
                'status' => 'IN PROGRESS',
                'start_date' => $start->toDateString(),
                'due_date' => $due->toDateString(),
                'client_name' => mb_substr($organisation->name, 0, 191),
                'crm_organization_id' => $organisation->id,
                'crm_opportunity_id' => $record->opportunity_id,
                'regulatory_flags' => '[]',
                'sub_institute_id' => $tenant,
                'syear' => $syear,
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('task_management_project_members')->insert([
                'project_id' => $projectId, 'user_id' => $ownerId, 'role' => 'MEMBER', 'created_by' => $actorId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $workstreamId = DB::table('task_management_workstreams')->insertGetId([
                'project_id' => $projectId, 'name' => 'Implementation', 'owner_id' => $ownerId, 'status' => 'IN PROGRESS',
                'start_date' => $start->toDateString(), 'due_date' => $due->toDateString(), 'sort_order' => 1,
                'created_by' => $actorId, 'created_at' => now(), 'updated_at' => now(),
            ]);

            // The plan of an earlier, deleted project is replaced; items somebody added by hand stay.
            DB::table('crm_implementation_items')->where('sub_institute_id', $tenant)->where('customer_product_id', $record->id)->whereNotNull('milestone_id')->whereNull('deleted_at')
                ->update(['deleted_at' => now(), 'updated_by' => $actorId, 'updated_at' => now()]);

            // Spread evenly, the last step on the due date, unless a step names its own day (never past the due date).
            $offsets = array_map(
                fn (array $step, int $index) => $step['offsetDays'] !== null ? min($step['offsetDays'], $days) : (int) round($days * ($index + 1) / count($steps)),
                $steps,
                array_keys($steps),
            );

            foreach ($steps as $index => $step) {
                $offset = $offsets[$index];
                $stepDue = $start->copy()->addDays($offset);
                $title = mb_substr($step['title'], 0, 191);
                // The work of a step begins when the last step due before it ends (steps due the same day run together), so it has a window: the
                // team's Gantt and the customer's both draw a bar from these two dates, and a person can move either of them there.
                $earlier = array_filter($offsets, fn (int $other) => $other < $offset);
                $stepStart = $start->copy()->addDays($earlier === [] ? 0 : max($earlier) + 1);

                $milestoneId = DB::table('task_management_milestones')->insertGetId([
                    'project_id' => $projectId, 'workstream_id' => $workstreamId, 'name' => $title, 'target_date' => $stepDue->toDateString(), 'status' => 'UPCOMING',
                    'sub_institute_id' => $tenant, 'syear' => $syear, 'created_by' => $actorId, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $taskId = app(TaskPublisher::class)->publish(
                    "{$title} - {$organisation->name}",
                    "Implementation step \"{$title}\" of {$product} for {$organisation->name}.",
                    $stepDue,
                    $ownerId,
                    $actorId,
                    $tenant,
                    $syear,
                    "cp{$record->id}-p{$projectId}-s{$index}",
                    'Medium',
                );
                DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->update(['planned_start_date' => $stepStart->toDateString()]);
                DB::table('task_management_project_tasks')->insert([
                    'project_id' => $projectId, 'workstream_id' => $workstreamId, 'task_id' => $taskId, 'created_by' => $actorId, 'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('crm_implementation_items')->insert([
                    'sub_institute_id' => $tenant,
                    'customer_product_id' => $record->id,
                    'kind' => 'step',
                    'title' => $title,
                    'customer_label' => $step['customerLabel'] === null ? null : mb_substr($step['customerLabel'], 0, 191),
                    'customer_visible' => $step['customerVisible'],
                    'needs_customer' => $step['needsCustomer'],
                    'state' => 'upcoming',
                    'task_id' => $taskId,
                    'milestone_id' => $milestoneId,
                    'sort_order' => $index + 1,
                    'created_by' => $actorId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('crm_customer_products')->where('id', $record->id)->update([
                'project_id' => $projectId,
                'status' => 'in_progress',
                'owner_id' => $ownerId,
                'start_date' => $start->toDateString(),
                'promised_date' => CustomerProducts::day($record->promised_date) ?? $due->toDateString(),
                'target_date' => $due->toDateString(),
                'delay_reason' => null,
                'went_live_on' => null,
                'updated_by' => $actorId,
                'updated_at' => now(),
            ]);

            return ['ok' => true, 'code' => 201, 'message' => 'Implementation started.'];
        });
    }

    // ── items after the start ────────────────────────────────────────────────────

    /** Project tasks that are not an item yet, earliest due first. @return list<array{id: string, title: string, assigneeName: ?string, dueDate: ?string, state: string}> */
    public static function unlistedTasks(int $tenant, object $record): array
    {
        if ($record->project_id === null) {
            return [];
        }
        $listed = DB::table('crm_implementation_items')->where('sub_institute_id', $tenant)->where('customer_product_id', $record->id)
            ->whereNull('deleted_at')->whereNotNull('task_id')->pluck('task_id')->all();

        return DB::table('task_management_project_tasks as pt')
            ->join('task_management_projects as p', 'p.id', '=', 'pt.project_id')
            ->join('task as t', 't.id', '=', 'pt.task_id')
            ->leftJoin('tbluser as u', 'u.id', '=', 't.task_allocated_to')
            ->where('pt.project_id', $record->project_id)
            ->where('p.sub_institute_id', $tenant)
            ->where('t.sub_institute_id', $tenant)
            ->whereNull('t.deleted_at')
            ->whereNotIn('t.id', $listed)
            ->whereRaw(LinkedTaskService::notOngoingSql('t'))
            ->orderBy('t.task_date')->orderBy('t.id')
            ->get(['t.id', 't.task_title', 't.task_date', 't.status', 'u.first_name', 'u.middle_name', 'u.last_name'])
            ->map(fn (object $task) => [
                'id' => (string) $task->id,
                'title' => (string) $task->task_title,
                'assigneeName' => CustomerProducts::personName($task->first_name, $task->middle_name, $task->last_name),
                'dueDate' => CustomerProducts::day($task->task_date),
                'state' => self::stateFromTask($task->status),
            ])->all();
    }

    /**
     * A step or a thing the customer has to do, with an existing task, a new task, or none.
     *
     * @param  array<string, mixed>  $data  title, customerLabel?, customerNote?, customerVisible?, needsCustomer?, dueDate?, taskId?, createTask? {assigneeId, dueDate}
     * @return array{ok: bool, code: int, message: string}
     */
    public static function addItem(int $tenant, int $actorId, object $record, array $data): array
    {
        $taskId = isset($data['taskId']) ? (int) $data['taskId'] : null;
        $create = $data['createTask'] ?? null;
        if ($taskId !== null && $create !== null) {
            return self::refuse(422, 'Choose an existing task or create one, not both.');
        }

        if ($taskId !== null) {
            if (! DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->exists()) {
                return self::refuse(422, 'Task not found.');
            }
            if (DB::table('crm_implementation_items')->where('sub_institute_id', $tenant)->where('customer_product_id', $record->id)->where('task_id', $taskId)->whereNull('deleted_at')->exists()) {
                return self::refuse(422, 'That task is already in the list.');
            }
            // A responsibility ("look after this customer") is never finished, so it cannot be a step.
            $ongoing = app(LinkedTaskService::class)->ongoingRefusal($tenant, $taskId, 'project');
            if ($ongoing !== null) {
                return self::refuse(422, $ongoing);
            }
        }

        $project = $record->project_id === null ? null : self::project($tenant, (int) $record->project_id);
        $syear = null;
        if ($create !== null) {
            if (! CustomerProducts::isStaff($tenant, (int) $create['assigneeId'])) {
                return self::refuse(422, 'The assignee is not an active user of your organisation.');
            }
            $syear = $project->syear ?? TenantSyear::for($tenant);
            if ($syear === null) {
                return self::refuse(422, 'No school year is set up for your organisation, so the task would not show.');
            }
        }

        DB::transaction(function () use ($tenant, $actorId, $record, $data, $taskId, $create, $project, $syear) {
            $title = mb_substr(trim((string) $data['title']), 0, 191);
            if ($create !== null) {
                $organisation = DB::table('crm_organizations')->where('sub_institute_id', $tenant)->where('id', $record->organization_id)->value('name');
                $taskId = app(TaskPublisher::class)->publish(
                    $organisation === null ? $title : "{$title} - {$organisation}",
                    "Implementation task for {$organisation}.",
                    Carbon::parse($create['dueDate']),
                    (int) $create['assigneeId'],
                    $actorId,
                    $tenant,
                    $syear,
                );
                if ($project !== null) {
                    DB::table('task_management_project_tasks')->insert([
                        'project_id' => $project->id,
                        'workstream_id' => DB::table('task_management_workstreams')->where('project_id', $project->id)->where('name', 'Implementation')->orderBy('id')->value('id'),
                        'task_id' => $taskId,
                        'created_by' => $actorId,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            $needsCustomer = (bool) ($data['needsCustomer'] ?? false);
            DB::table('crm_implementation_items')->insert([
                'sub_institute_id' => $tenant,
                'customer_product_id' => $record->id,
                'kind' => $taskId !== null ? 'task' : ($needsCustomer ? 'action' : 'step'),
                'title' => $title,
                'customer_label' => self::clean($data['customerLabel'] ?? null, 191),
                'customer_note' => self::clean($data['customerNote'] ?? null, 1000),
                // Hidden unless the person adding it says the customer may see it.
                'customer_visible' => (bool) ($data['customerVisible'] ?? false),
                'needs_customer' => $needsCustomer,
                'state' => 'upcoming',
                'task_id' => $taskId,
                'due_date' => CustomerProducts::day($data['dueDate'] ?? null),
                'sort_order' => (int) DB::table('crm_implementation_items')->where('sub_institute_id', $tenant)->where('customer_product_id', $record->id)->max('sort_order') + 1,
                'created_by' => $actorId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return ['ok' => true, 'code' => 201, 'message' => 'Added.'];
    }

    /** An item of this tenant whose customer product still exists, with its resolved state (see itemsFor). */
    public static function findItem(int $tenant, int $itemId): ?object
    {
        $productId = DB::table('crm_implementation_items as i')
            ->join('crm_customer_products as cp', fn ($join) => $join->on('cp.id', '=', 'i.customer_product_id')->on('cp.sub_institute_id', '=', 'i.sub_institute_id'))
            ->where('i.sub_institute_id', $tenant)->where('i.id', $itemId)->whereNull('i.deleted_at')->whereNull('cp.deleted_at')
            ->value('cp.id');

        return $productId === null ? null : self::itemsFor($tenant, [(int) $productId])->firstWhere('id', $itemId);
    }

    /**
     * Only the keys present are changed. The state of an item with a task comes from the task.
     *
     * @return array{ok: bool, code: int, message: string}
     */
    public static function updateItem(int $tenant, int $actorId, object $item, array $data): array
    {
        $changes = [];
        if (array_key_exists('state', $data) && $data['state'] !== null) {
            if ($item->has_task) {
                return self::refuse(422, 'This item follows its task. Change the task instead.');
            }
            $changes['state'] = $data['state'];
            $changes['done_at'] = $data['state'] === 'done' ? ($item->done_at ?? now()) : null;
        }
        if (array_key_exists('title', $data)) {
            $changes['title'] = mb_substr(trim((string) $data['title']), 0, 191);
        }
        if (array_key_exists('customerLabel', $data)) {
            $changes['customer_label'] = self::clean($data['customerLabel'], 191);
        }
        if (array_key_exists('customerNote', $data)) {
            $changes['customer_note'] = self::clean($data['customerNote'], 1000);
        }
        if (array_key_exists('customerVisible', $data)) {
            $changes['customer_visible'] = (bool) $data['customerVisible'];
        }
        if (array_key_exists('needsCustomer', $data)) {
            $changes['needs_customer'] = (bool) $data['needsCustomer'];
        }
        if (array_key_exists('dueDate', $data)) {
            $changes['due_date'] = CustomerProducts::day($data['dueDate']);
        }
        if (array_key_exists('sortOrder', $data) && $data['sortOrder'] !== null) {
            $changes['sort_order'] = (int) $data['sortOrder'];
        }

        if ($changes !== []) {
            DB::table('crm_implementation_items')->where('sub_institute_id', $tenant)->where('id', $item->id)
                ->update($changes + ['updated_by' => $actorId, 'updated_at' => now()]);
        }

        return ['ok' => true, 'code' => 200, 'message' => 'Saved.'];
    }

    /** Takes the item off the list. Its task stays where it is. */
    public static function removeItem(int $tenant, int $actorId, object $item): void
    {
        DB::table('crm_implementation_items')->where('sub_institute_id', $tenant)->where('id', $item->id)
            ->update(['deleted_at' => now(), 'updated_by' => $actorId, 'updated_at' => now()]);
    }

    private static function project(int $tenant, int $projectId): ?object
    {
        return DB::table('task_management_projects')->where('sub_institute_id', $tenant)->where('id', $projectId)->first(['id', 'syear']);
    }

    private static function clean(mixed $value, int $length): ?string
    {
        $text = trim((string) $value);

        return $text !== '' ? mb_substr($text, 0, $length) : null;
    }

    /** @return array{ok: bool, code: int, message: string} */
    private static function refuse(int $code, string $message): array
    {
        return ['ok' => false, 'code' => $code, 'message' => $message];
    }
}
