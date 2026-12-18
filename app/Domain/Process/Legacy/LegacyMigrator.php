<?php

namespace App\Domain\Process\Legacy;

use App\Domain\Process\Library\GraphShape;
use App\Domain\Process\Library\PlainText;
use App\Domain\Process\Library\Snapshot;
use App\Domain\Process\Scope\ModuleKeys;
use App\Models\tblmenumaster_g2gModel;
use App\Services\Events\EventRecorder;
use App\Services\TaskManagement\CrmMirror\TenantSyear;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moves the old Add process (`g2g_process`) into the one process model, without losing a thing (Docs/platform-services/process-builder/CONTRACT.md section 7).
 *
 * WHAT IT DOES, per organisation, in ONE transaction each:
 *
 *   - every old process becomes a `department_processes` row with `department_id` 0, `scope_type` `module` (`organization` for `events` and for a module nobody knows),
 *     its module key from the slug map, its objective as the description, and its trigger, completion and ORIGINAL TEXT kept in `canvas_meta.legacy`. It is marked
 *     `legacy_ref = 'g2g_process:<id>'`, which is UNIQUE per organisation: that is what makes a second run add nothing.
 *   - its steps become Start, one step per old step in the order written (an approval if the old text said `[approval]`, else a task), End, joined in a straight line.
 *     The doer is the person the old publish raised the task for; where there was none the step is "nobody yet" and the old "(Role)" is kept as `legacy_actor` (and as a
 *     suggestion): a role in prose is never turned into an assignment.
 *   - a PUBLISHED old process also gets version 1, written directly in the shape the old publish writes, and ONE run (a "legacy run") whose steps carry the tasks that already
 *     exist (`run_steps.task_id`) and are linked to them (`task_links`). The old publish raised every task at once, so the run starts with all of them open: the run engine
 *     skips a step it already tracks, so completing any one of them moves nothing it should not.
 *   - the same for the native runs of the Department process engine that already hold a task (run 1 and its task on live): they only get the link (`task_links`), nothing else.
 *
 * WHAT IT NEVER DOES. It never writes the old tables (they are frozen, read-only). It never touches a task: not its title, owner, status or school year. Tasks whose process
 * was deleted (the old destroy removed the record of what it had raised and kept the tasks), and tasks stamped with a school year their organisation does not run, are
 * REPORTED and left exactly as they are; fixing either is a separate, flagged action.
 *
 * `plan()` reads and decides, `apply()` writes what a plan says, `rollback()` removes exactly what `apply()` made (the rows that carry a `legacy_ref`, their children, and the
 * links it made, which are marked with `created_by = 0`). A dry run is `plan()` alone: it cannot write, because it holds nothing that writes.
 */
final class LegacyMigrator
{
    public const REF_PREFIX = 'g2g_process:';

    /** `task_links.created_by` of a link this class made: no real person has id 0, and nothing else writes it, so it is how `rollback()` finds exactly its own. */
    public const LINK_MARKER = 0;

    private const SOURCE_TYPE = 'process_step';

    public function __construct(private readonly EventRecorder $events)
    {
    }

    /** Null when the tables this needs are there; otherwise one sentence saying what to run first. */
    public function notReady(): ?string
    {
        $needs = ['department_processes' => ['legacy_ref', 'scope_type'], 'department_process_runs' => ['legacy_ref', 'start_key', 'scope_type']];
        foreach ($needs as $table => $columns) {
            foreach ($columns as $column) {
                if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                    return "The Process builder migrations have not run on this database ({$table}.{$column} is missing). Run them first.";
                }
            }
        }

        return null;
    }

    /**
     * The organisations that hold something this has to look at: an old process, a native run holding a task, or something already migrated (so a rollback finds it).
     *
     * @return list<int>
     */
    public function tenants(?int $only = null): array
    {
        if ($only !== null) {
            return [$only];
        }

        $ids = collect();
        if (Schema::hasTable('g2g_process')) {
            $ids = $ids->merge(DB::table('g2g_process')->distinct()->pluck('sub_institute_id'));
        }
        $ids = $ids->merge(DB::table('department_process_run_steps')->whereNotNull('task_id')->distinct()->pluck('sub_institute_id'))
            ->merge(DB::table('department_processes')->whereNotNull('legacy_ref')->distinct()->pluck('sub_institute_id'));
        if (Schema::hasTable('task_links')) {
            $ids = $ids->merge(DB::table('task_links')->where('source_type', self::SOURCE_TYPE)->where('created_by', self::LINK_MARKER)->distinct()->pluck('sub_institute_id'));
        }

        return $ids->map(fn ($id) => (int) $id)->filter(fn (int $id) => $id > 0)->unique()->sort()->values()->all();
    }

    // ─── plan: read, decide, write nothing ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Everything `apply()` would write for one organisation, and everything that is only to be reported.
     *
     * @return array{tenant: int, processes: list<array<string, mixed>>, s2_links: list<array<string, mixed>>, orphans: list<array<string, mixed>>, syear_mismatch: list<array<string, mixed>>}
     */
    public function plan(int $tenant): array
    {
        $plan = ['tenant' => $tenant, 'processes' => [], 's2_links' => $this->nativeLinks($tenant), 'orphans' => $this->orphans($tenant), 'syear_mismatch' => []];

        if (Schema::hasTable('g2g_process')) {
            $rows = DB::table('g2g_process')->where('sub_institute_id', $tenant)->orderBy('id')->get();
            $tasks = Schema::hasTable('g2g_process_task') ? $this->oldTasks($tenant, $rows->pluck('id')->all()) : collect();
            $migrated = DB::table('department_processes')->where('sub_institute_id', $tenant)->where('legacy_ref', 'like', self::REF_PREFIX . '%')->pluck('id', 'legacy_ref');

            foreach ($rows as $row) {
                $plan['processes'][] = $this->planProcess($tenant, $row, $tasks->get($row->id, collect()), $migrated[self::REF_PREFIX . $row->id] ?? null);
            }
        }

        $plan['syear_mismatch'] = $this->syearMismatch($tenant, $plan);

        return $plan;
    }

    /**
     * @param  Collection<int, object>  $tasks  the old task rows of this process, joined to their task
     * @return array<string, mixed>
     */
    private function planProcess(int $tenant, object $old, Collection $tasks, mixed $existingId): array
    {
        $ref = self::REF_PREFIX . $old->id;
        $issues = [];
        $spec = json_decode((string) $old->spec, true);
        if (! is_array($spec)) {
            $spec = [];
            $issues[] = 'The old process\'s structure could not be read, so it is migrated as an empty draft with its original text kept.';
        }

        [$scope, $moduleKey, $moduleLabel, $note] = $this->place($tenant, (string) $old->module);
        if ($note !== null) {
            $issues[] = $note;
        }

        $creator = $this->personOf($tenant, $old->created_by);
        $updater = $this->personOf($tenant, $old->updated_by) ?? $creator;
        $published = $old->status === 'published';

        [$steps, $edges] = $this->graph($spec, $tasks, $issues);

        $process = [
            'department_id' => 0, 'sub_institute_id' => $tenant, 'name' => PlainText::line((string) $old->name, 191) ?: 'Untitled process', 'code' => null, 'category' => null,
            'description' => ($objective = trim((string) ($spec['objective'] ?? ''))) === '' ? null : PlainText::block($objective, 5000),
            'status' => $published ? 'active' : 'draft', 'current_version' => $published ? 1 : 0, 'trigger_type' => 'manual',
            'canvas_meta' => json_encode(['legacy' => [
                'source' => 'g2g_process', 'id' => (int) $old->id, 'module' => $old->module, 'objective' => $spec['objective'] ?? null, 'trigger' => $spec['trigger'] ?? null,
                'completion' => $spec['completion'] ?? null, 'source_text' => $old->source_text, 'issues' => array_values((array) ($spec['issues'] ?? [])),
            ]]),
            'scope_type' => $scope, 'module_key' => $moduleKey, 'submodule_key' => null, 'module_label' => $moduleLabel, 'submodule_label' => null,
            'start_policy' => 'builders', 'is_template' => 0, 'legacy_ref' => $ref,
            'created_by' => $creator, 'updated_by' => $updater, 'created_at' => $old->created_at, 'updated_at' => $old->updated_at,
        ];

        $run = $published && $tasks->isNotEmpty() ? $this->planRun($tenant, $old, $process, $steps, $tasks, $updater ?? $creator) : null;

        $parity = [
            's1_steps' => count((array) ($spec['steps'] ?? [])),
            's2_steps' => count(array_filter($steps, fn (array $s) => ! in_array($s['step_type'], ['start', 'end'], true))),
            's1_tasks' => $tasks->count(),
            'run_steps_with_task' => $run === null ? 0 : count(array_filter($run['steps'], fn (array $s) => $s['task_id'] !== null)),
            'task_links' => $run === null ? 0 : count(array_filter($run['steps'], fn (array $s) => $s['link'])),
            'version_1' => $published,
        ];
        // Nothing lost: every old step is a step, and (for a published one) every old task that still exists is carried by a run step.
        $tasksCarried = $run === null || $parity['run_steps_with_task'] === $tasks->filter(fn ($t) => $this->taskUsable($tenant, $t))->count();
        $parity['match'] = $parity['s1_steps'] === $parity['s2_steps'] && $tasksCarried;

        return [
            'legacy_ref' => $ref, 'source_id' => (int) $old->id, 'name' => $process['name'], 'exists' => $existingId !== null, 'existing_id' => $existingId === null ? null : (int) $existingId,
            'old_status' => (string) $old->status, 'issues' => $issues, 'process' => $process, 'steps' => $steps, 'edges' => $edges, 'version' => $published, 'run' => $run, 'parity' => $parity,
        ];
    }

    /**
     * Start, each old step in the order written, End. The doer is the person the old publish raised the task for; with no task there is nobody (and the old "(Role)" is
     * kept, never turned into a role that matches no real one).
     *
     * @param  array<string, mixed>  $spec
     * @param  list<string>  $issues
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function graph(array $spec, Collection $tasks, array &$issues): array
    {
        $byRef = $tasks->keyBy('task_ref');
        $due = collect((array) ($spec['tasks'] ?? []))->keyBy('ref');

        $steps = [GraphShape::step(['node_key' => GraphShape::newKey(), 'step_type' => 'start', 'title' => mb_substr(trim((string) ($spec['trigger'] ?? '')), 0, 191) ?: 'Start'])];
        foreach ((array) ($spec['steps'] ?? []) as $i => $read) {
            $order = (int) ($read['order'] ?? $i + 1);
            $ref = 'step-' . $order;
            $task = $byRef->get($ref);

            $text = PlainText::line((string) ($read['text'] ?? ''), PHP_INT_MAX);
            if (mb_strlen($text) > 191) {
                $issues[] = "Step {$order}'s name was longer than 191 characters and was cut; the full text is in the process's original text.";
                $text = mb_substr($text, 0, 191);
            }

            $config = [];
            $actor = trim((string) ($read['actor'] ?? ''));
            if ($actor !== '') {
                $config['legacy_actor'] = $actor;
                if ($task === null || $task->assignee_id === null) {
                    $config['actor_hint'] = $actor;   // a suggestion for the editor, beside a step with nobody chosen
                }
            }
            if (! empty($read['workflow_key'])) {
                $config['workflow_key'] = (string) $read['workflow_key'];
            }

            $assigned = $task !== null && $task->assignee_id !== null;
            $days = isset($due[$ref]['due_in_days']) ? (int) $due[$ref]['due_in_days'] : null;
            $steps[] = GraphShape::step([
                'node_key' => GraphShape::newKey(), 'step_type' => ! empty($read['is_approval']) ? 'approval' : 'task', 'title' => $text === '' ? 'Step ' . $order : $text,
                'assignee_type' => $assigned ? 'specific_user' : null, 'assignee_value' => $assigned ? (string) (int) $task->assignee_id : null,
                'sla_value' => $days, 'sla_unit' => $days === null ? null : 'days', 'config' => $config === [] ? null : $config,
            ]) + ['ref' => $ref];
        }
        $steps[] = GraphShape::step(['node_key' => GraphShape::newKey(), 'step_type' => 'end', 'title' => mb_substr(trim((string) ($spec['completion'] ?? '')), 0, 191) ?: 'Done']);

        $steps = array_map(fn (array $s) => $s + ['ref' => null], GraphShape::stacked($steps));

        return [$steps, GraphShape::chain($steps)];
    }

    /**
     * The one legacy run of a published old process. Every step that had a task is tracked with it; a step that had none (no "(Role)" in the old text) is tracked as skipped
     * with a note, so the engine does not raise a task the old publish never raised.
     *
     * @param  array<string, mixed>  $process
     * @param  list<array<string, mixed>>  $steps
     * @return array<string, mixed>
     */
    private function planRun(int $tenant, object $old, array $process, array $steps, Collection $tasks, ?int $starter): array
    {
        $byRef = $tasks->keyBy('task_ref');
        $rows = [];
        $open = [];
        $allDone = true;
        $startedAt = $old->updated_at;

        foreach ($steps as $step) {
            if ($step['step_type'] === 'start') {
                $rows[] = $this->runStepRow($step, 'completed', null, null, $startedAt, $startedAt, null, null, false);

                continue;
            }
            if ($step['step_type'] === 'end') {
                continue;   // reached only when everything before it is done: added below
            }

            $task = $byRef->get($step['ref']);
            if ($task === null || ! $this->taskUsable($tenant, $task)) {
                // no task was ever raised for it (or the task is gone / not this organisation's): it is tracked, and not waiting for anybody
                $rows[] = $this->runStepRow($step, 'skipped', null, null, $startedAt, $startedAt, null, 'Not tracked: the old Add process raised no task for this step.', false);

                continue;
            }

            $done = strtoupper((string) $task->task_status) === 'COMPLETED';
            $allDone = $allDone && $done;
            if (! $done) {
                $open[] = $step['node_key'];
            }
            $rows[] = $this->runStepRow(
                $step, $done ? 'completed' : 'in_progress', $task->assignee_id === null ? null : (int) $task->assignee_id, (int) $task->task_id,
                $task->created_at, $done ? ($task->task_updated_at ?? $task->created_at) : null, $task->task_date ?? null, null, true, $done && $task->assignee_id !== null ? (int) $task->assignee_id : null
            );
        }

        $end = collect($steps)->firstWhere('step_type', 'end');
        if ($allDone && $end !== null) {
            $rows[] = $this->runStepRow($end, 'completed', null, null, $startedAt, $startedAt, null, null, false);
        }

        return [
            'row' => [
                'process_version' => 1, 'department_id' => 0, 'sub_institute_id' => $tenant, 'subject_type' => null, 'subject_id' => null, 'subject_label' => null,
                'name' => $process['name'], 'status' => $allDone ? 'completed' : 'running', 'current_step_node_keys' => json_encode($open), 'context' => json_encode([]),
                'scope_type' => $process['scope_type'], 'module_key' => $process['module_key'], 'submodule_key' => null, 'syear' => null, 'start_key' => null,
                'legacy_ref' => $process['legacy_ref'], 'started_by' => $starter, 'started_at' => $startedAt, 'completed_at' => $allDone ? $startedAt : null,
                'created_by' => $starter, 'created_at' => $startedAt, 'updated_at' => $old->updated_at,
            ],
            'steps' => $rows,
        ];
    }

    /** @param  array<string, mixed>  $step */
    private function runStepRow(array $step, string $status, ?int $assignee, ?int $taskId, mixed $startedAt, mixed $completedAt, mixed $dueAt, ?string $notes, bool $link, ?int $completedBy = null): array
    {
        return [
            'node_key' => $step['node_key'], 'title' => $step['title'], 'step_type' => $step['step_type'], 'status' => $status, 'assignee_user_id' => $assignee, 'task_id' => $taskId,
            'started_at' => $startedAt, 'completed_at' => $status === 'in_progress' ? null : $completedAt, 'completed_by' => $completedBy, 'due_at' => $dueAt, 'notes' => $notes, 'link' => $link,
        ];
    }

    /** A task row this organisation really has, to be tracked and linked. */
    private function taskUsable(int $tenant, object $old): bool
    {
        return $old->task_id !== null && $old->task_tenant !== null && (int) $old->task_tenant === $tenant && $old->task_deleted_at === null;
    }

    /**
     * The old module key as a place: a module for the seven that have one, the whole organisation for `events` (the Event Bus belongs to nobody's module) and for a key
     * nobody knows. The label is the menu's name today, or the fallback the product ships.
     *
     * @return array{0: string, 1: ?string, 2: ?string, 3: ?string}  scope, module key, label, a sentence to report or null
     */
    private function place(int $tenant, string $module): array
    {
        $slug = $module === 'events' ? null : ModuleKeys::slugForKey($module);
        if ($slug === null) {
            return ['organization', null, null, $module === 'events' ? null : "The old module \"{$module}\" is not one this organisation has, so the process belongs to the whole organisation."];
        }

        $label = Schema::hasTable('tblmenumaster_g2g')
            ? tblmenumaster_g2gModel::visibleToTenant($tenant)->where('parent_id', 0)->where('status', 1)->where('access_link', '/module/' . $slug)->orderBy('id')->value('menu_name')
            : null;

        return ['module', $slug, mb_substr((string) ($label ?: (ModuleKeys::FALLBACK_LABELS[$slug] ?? $slug)), 0, 100), null];
    }

    /** "Ann Assignee (28)": the id in the brackets, if that person is a member of this organisation. */
    private function personOf(int $tenant, mixed $stamp): ?int
    {
        if (preg_match('/\((\d+)\)\s*$/', (string) $stamp, $m) !== 1) {
            return null;
        }

        return DB::table('tbluser')->where('id', (int) $m[1])->where('sub_institute_id', $tenant)->exists() ? (int) $m[1] : null;
    }

    /**
     * @param  list<int|string>  $processIds
     * @return Collection<int, Collection<int, object>>  the old tasks grouped by process
     */
    private function oldTasks(int $tenant, array $processIds): Collection
    {
        return DB::table('g2g_process_task as pt')
            ->leftJoin('task as t', 't.id', '=', 'pt.task_id')
            ->where('pt.sub_institute_id', $tenant)->whereIn('pt.process_id', $processIds)
            ->orderBy('pt.id')
            ->get(['pt.process_id', 'pt.task_id', 'pt.task_ref', 'pt.title', 'pt.assignee_id', 'pt.created_at', 't.status as task_status', 't.SYEAR as task_syear', 't.task_date',
                't.updated_at as task_updated_at', 't.deleted_at as task_deleted_at', 't.sub_institute_id as task_tenant'])
            ->groupBy('process_id');
    }

    // ─── what is only reported ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Native runs that already hold a task but whose task has no link: they get the link and nothing else (run 1 and its task on live).
     *
     * @return list<array<string, mixed>>
     */
    private function nativeLinks(int $tenant): array
    {
        if (! Schema::hasTable('task_links') || ! Schema::hasTable('task')) {
            return [];
        }

        return DB::table('department_process_run_steps as rs')
            ->join('department_process_runs as r', 'r.id', '=', 'rs.run_id')
            ->join('task as t', 't.id', '=', 'rs.task_id')
            ->leftJoin('task_links as l', fn ($join) => $join->on('l.task_id', '=', 'rs.task_id')->on('l.sub_institute_id', '=', 'rs.sub_institute_id'))
            ->where('rs.sub_institute_id', $tenant)->where('r.sub_institute_id', $tenant)->where('t.sub_institute_id', $tenant)
            ->whereNotNull('rs.task_id')->whereNull('t.deleted_at')->whereNull('r.legacy_ref')->whereNull('l.id')
            ->orderBy('rs.id')
            ->get(['rs.id as run_step_id', 'rs.run_id', 'rs.task_id', 't.status as task_status', 't.SYEAR as task_syear'])
            ->map(fn ($row) => ['run_step_id' => (int) $row->run_step_id, 'run_id' => (int) $row->run_id, 'task_id' => (int) $row->task_id, 'task_status' => $row->task_status, 'task_syear' => $row->task_syear])
            ->all();
    }

    /**
     * Tasks the old publish raised for a process that no longer exists. The old destroy removed the record of what it had raised and left the tasks (and the idempotency keys
     * that remember them), so this finds them by those keys. REPORTED, never touched: they are real work in somebody's queue.
     *
     * @return list<array<string, mixed>>
     */
    private function orphans(int $tenant): array
    {
        if (! Schema::hasTable('task_management_idempotency_keys') || ! Schema::hasTable('task')) {
            return [];
        }

        $alive = Schema::hasTable('g2g_process') ? DB::table('g2g_process')->where('sub_institute_id', $tenant)->pluck('id')->map(fn ($id) => (int) $id)->flip()->all() : [];
        $out = [];
        foreach (DB::table('task_management_idempotency_keys')->where('sub_institute_id', $tenant)->where('idempotency_key', 'like', 'process-%')->orderBy('id')->get(['idempotency_key', 'task_id']) as $key) {
            if (preg_match('/^process-(\d+)-(step-\d+)$/', (string) $key->idempotency_key, $m) !== 1 || isset($alive[(int) $m[1]])) {
                continue;
            }
            $task = DB::table('task')->where('id', $key->task_id)->where('sub_institute_id', $tenant)->first(['id', 'status', 'SYEAR', 'task_allocated_to', 'deleted_at']);
            if ($task === null || $task->deleted_at !== null) {
                continue;
            }
            $out[] = ['process_id' => (int) $m[1], 'ref' => $m[2], 'task_id' => (int) $task->id, 'status' => $task->status, 'syear' => $task->SYEAR, 'assignee_id' => $task->task_allocated_to === null ? null : (int) $task->task_allocated_to];
        }

        return $out;
    }

    /**
     * Tasks of these processes (and of the native runs) stamped with a school year the organisation does not run: My Tasks matches the school year, so they cannot be seen.
     * The year is NOT put right here: restamping somebody's tasks is its own flagged action.
     *
     * @param  array<string, mixed>  $plan
     * @return list<array<string, mixed>>
     */
    private function syearMismatch(int $tenant, array $plan): array
    {
        $year = TenantSyear::for($tenant);
        if ($year === null || ! Schema::hasTable('task')) {
            return [];
        }

        $found = [];
        foreach ($plan['processes'] as $p) {
            foreach ($p['run']['steps'] ?? [] as $step) {
                $this->noteYear($found, $tenant, $year, $step['task_id'], 'old process ' . $p['legacy_ref']);
            }
        }
        // every task a native run holds, linked yet or not: the answer must not change once the link is made
        foreach (DB::table('department_process_run_steps as rs')->join('department_process_runs as r', 'r.id', '=', 'rs.run_id')
            ->where('rs.sub_institute_id', $tenant)->where('r.sub_institute_id', $tenant)->whereNull('r.legacy_ref')->whereNotNull('rs.task_id')
            ->orderBy('rs.id')->get(['rs.run_id', 'rs.task_id']) as $held) {
            $this->noteYear($found, $tenant, $year, (int) $held->task_id, 'run ' . $held->run_id);
        }
        foreach ($plan['orphans'] as $orphan) {
            $this->noteYear($found, $tenant, $year, $orphan['task_id'], 'deleted old process ' . $orphan['process_id']);
        }

        return array_values($found);
    }

    /** @param  array<int, array<string, mixed>>  $found */
    private function noteYear(array &$found, int $tenant, string $year, ?int $taskId, string $source): void
    {
        if ($taskId === null || isset($found[$taskId])) {
            return;
        }
        $task = DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->first(['id', 'SYEAR']);
        if ($task !== null && (string) $task->SYEAR !== $year) {
            $found[$taskId] = ['task_id' => $taskId, 'task_syear' => $task->SYEAR, 'organisation_syear' => $year, 'source' => $source];
        }
    }

    // ─── apply: write what a plan says ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Write the plan of one organisation in one transaction. A process whose `legacy_ref` is already there is left exactly as it is (and its children are not written
     * again), so a second run adds nothing; `insertOrIgnore` on the unique `legacy_ref` also makes two runs at the same moment safe.
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, int>
     */
    public function apply(int $tenant, array $plan): array
    {
        return DB::transaction(function () use ($tenant, $plan) {
            $done = ['processes' => 0, 'steps' => 0, 'edges' => 0, 'versions' => 0, 'runs' => 0, 'run_steps' => 0, 'task_links' => 0, 'already_there' => 0];
            $created = [];
            $ignored = [];

            foreach ($plan['processes'] as $p) {
                if ($p['exists'] || DB::table('department_processes')->insertOrIgnore([$p['process']]) === 0) {
                    $done['already_there']++;
                    // "Already there" is only true if it IS there: an INSERT IGNORE that a server skipped for any other reason must not pass for it.
                    if (! $p['exists'] && ! DB::table('department_processes')->where('sub_institute_id', $tenant)->where('legacy_ref', $p['legacy_ref'])->exists()) {
                        $ignored[] = $p['legacy_ref'] . ': the insert was skipped and the process is not there';
                    }

                    continue;
                }
                $created[] = $p;
                $id = (int) DB::table('department_processes')->where('sub_institute_id', $tenant)->where('legacy_ref', $p['legacy_ref'])->value('id');
                $done['processes']++;

                foreach (array_chunk($p['steps'], 50) as $chunk) {
                    DB::table('department_process_steps')->insert(array_map(fn (array $s) => $this->stepRow($id, $tenant, $p['process']['created_by'], $s), $chunk));
                }
                $done['steps'] += count($p['steps']);
                foreach (array_chunk($p['edges'], 100) as $chunk) {
                    DB::table('department_process_edges')->insert(array_map(fn (array $e) => [
                        'process_id' => $id, 'sub_institute_id' => $tenant, 'source_node_key' => $e['source_node_key'], 'target_node_key' => $e['target_node_key'], 'label' => $e['label'],
                        'condition' => null, 'order' => $e['order'], 'created_at' => $p['process']['updated_at'], 'updated_at' => $p['process']['updated_at'],
                    ], $chunk));
                }
                $done['edges'] += count($p['edges']);

                if ($p['version']) {
                    [$json] = Snapshot::encode((object) ['id' => $id, 'name' => $p['process']['name'], 'category' => null, 'description' => $p['process']['description']]);
                    $done['versions'] += DB::table('department_process_versions')->insertOrIgnore([[
                        'process_id' => $id, 'sub_institute_id' => $tenant, 'version_number' => 1, 'snapshot' => $json, 'published_by' => $p['process']['updated_by'],
                        'published_at' => $p['process']['updated_at'], 'created_at' => $p['process']['updated_at'], 'updated_at' => $p['process']['updated_at'],
                    ]]);
                }
                if ($p['run'] !== null) {
                    $this->writeRun($id, $tenant, $p['run'], $done);
                }
                $this->record($tenant, 'process.definition.created', $id, ['legacy_ref' => $p['legacy_ref'], 'from' => 'legacy', 'name' => $p['process']['name']]);
            }

            $done['task_links'] += $this->linkNative($tenant, $plan['s2_links']);

            // The plan says what SHOULD be there; read back what IS, inside the same transaction, so a difference undoes the whole organisation instead of leaving a quiet gap.
            $read = $this->readBack($tenant, $created, $plan['s2_links']);
            $differences = array_merge($ignored, $read['differences']);
            if ($differences !== []) {
                throw new \RuntimeException('Read-back found ' . count($differences) . ' difference(s) between the plan and what was written: ' . implode(' | ', array_slice($differences, 0, 5)));
            }

            return $done + ['read_back_processes' => $read['counts']['processes'], 'read_back_steps' => $read['counts']['steps'], 'read_back_edges' => $read['counts']['edges'],
                'read_back_versions' => $read['counts']['versions'], 'read_back_runs' => $read['counts']['runs'], 'read_back_run_steps' => $read['counts']['run_steps'],
                'read_back_task_links' => $read['counts']['task_links'], 'read_back_differences' => 0];
        });
    }

    /**
     * Read what `apply()` wrote for these processes back from the database and compare it, field by field, with the plan. Counts alone would not do: on a non-strict server a value
     * can be cut or a row skipped with a warning, and the plan's own numbers would still add up.
     *
     * @param  list<array<string, mixed>>  $created  the plan entries this call wrote
     * @param  list<array<string, mixed>>  $nativeLinks  the links of native runs the plan wanted
     * @return array{counts: array<string, int>, differences: list<string>}
     */
    private function readBack(int $tenant, array $created, array $nativeLinks): array
    {
        $counts = ['processes' => 0, 'steps' => 0, 'edges' => 0, 'versions' => 0, 'runs' => 0, 'run_steps' => 0, 'task_links' => 0];
        $differences = [];
        $same = fn (mixed $a, mixed $b): bool => (string) $a === (string) $b;
        $linked = fn (int $taskId, int $stepId): bool => Schema::hasTable('task_links')
            && DB::table('task_links')->where('sub_institute_id', $tenant)->where('task_id', $taskId)->where('source_type', self::SOURCE_TYPE)->where('source_id', $stepId)->exists();

        foreach ($created as $p) {
            $ref = (string) $p['legacy_ref'];
            $row = DB::table('department_processes')->where('sub_institute_id', $tenant)->where('legacy_ref', $ref)->first();
            if ($row === null) {
                $differences[] = "{$ref}: the process row is not there";

                continue;
            }
            $counts['processes']++;
            foreach (['name', 'status', 'current_version', 'scope_type', 'module_key', 'submodule_key', 'department_id', 'start_policy', 'is_template', 'created_by'] as $column) {
                if (! $same($row->{$column} ?? null, $p['process'][$column] ?? null)) {
                    $differences[] = "{$ref}: {$column} was written as '" . ($row->{$column} ?? '') . "', the plan said '" . ($p['process'][$column] ?? '') . "'";
                }
            }
            $id = (int) $row->id;

            $steps = DB::table('department_process_steps')->where('process_id', $id)->where('sub_institute_id', $tenant)->get()->keyBy('node_key');
            if ($steps->count() !== count($p['steps'])) {
                $differences[] = "{$ref}: " . $steps->count() . ' steps were written, the plan said ' . count($p['steps']);
            }
            foreach ($p['steps'] as $step) {
                $got = $steps->get($step['node_key']);
                if ($got === null) {
                    $differences[] = "{$ref}: step {$step['node_key']} is not there";

                    continue;
                }
                $counts['steps']++;
                foreach (['step_type', 'title', 'assignee_type', 'assignee_value'] as $column) {
                    if (! $same($got->{$column}, $step[$column])) {
                        $differences[] = "{$ref}: step {$step['node_key']} {$column} was written as '" . $got->{$column} . "', the plan said '" . $step[$column] . "'";
                    }
                }
            }

            $edges = DB::table('department_process_edges')->where('process_id', $id)->where('sub_institute_id', $tenant)->get()
                ->map(fn ($e) => $e->source_node_key . '>' . $e->target_node_key . '|' . ($e->label ?? ''))->sort()->values()->all();
            $planned = array_map(fn (array $e) => $e['source_node_key'] . '>' . $e['target_node_key'] . '|' . ($e['label'] ?? ''), $p['edges']);
            sort($planned);
            if ($edges !== $planned) {
                $differences[] = "{$ref}: the connections written (" . count($edges) . ') are not the connections planned (' . count($planned) . ')';
            } else {
                $counts['edges'] += count($edges);
            }

            $versions = DB::table('department_process_versions')->where('process_id', $id)->where('sub_institute_id', $tenant)->get();
            if ($p['version']) {
                $snapshot = $versions->count() === 1 ? json_decode((string) $versions[0]->snapshot, true) : null;
                if (! is_array($snapshot) || (int) $versions[0]->version_number !== 1 || count((array) ($snapshot['steps'] ?? [])) !== count($p['steps']) || count((array) ($snapshot['edges'] ?? [])) !== count($p['edges'])) {
                    $differences[] = "{$ref}: version 1 is not what the plan said (one readable snapshot with " . count($p['steps']) . ' steps and ' . count($p['edges']) . ' connections)';
                } else {
                    $counts['versions']++;
                }
            } elseif ($versions->isNotEmpty()) {
                $differences[] = "{$ref}: a version was written for a process the plan did not publish";
            }

            $run = DB::table('department_process_runs')->where('process_id', $id)->where('sub_institute_id', $tenant)->first();
            if ($p['run'] === null) {
                if ($run !== null) {
                    $differences[] = "{$ref}: a run was written that the plan did not have";
                }

                continue;
            }
            if ($run === null || ! $same($run->status, $p['run']['row']['status']) || ! $same($run->legacy_ref, $p['run']['row']['legacy_ref'])) {
                $differences[] = "{$ref}: the run is not there, or is not what the plan said";

                continue;
            }
            $counts['runs']++;
            $runSteps = DB::table('department_process_run_steps')->where('run_id', $run->id)->where('sub_institute_id', $tenant)->get()->keyBy('step_node_key');
            if ($runSteps->count() !== count($p['run']['steps'])) {
                $differences[] = "{$ref}: " . $runSteps->count() . ' run steps were written, the plan said ' . count($p['run']['steps']);
            }
            foreach ($p['run']['steps'] as $rs) {
                $got = $runSteps->get($rs['node_key']);
                if ($got === null) {
                    $differences[] = "{$ref}: run step {$rs['node_key']} is not there";

                    continue;
                }
                $counts['run_steps']++;
                foreach (['status', 'task_id', 'assignee_user_id'] as $column) {
                    if (! $same($got->{$column}, $rs[$column])) {
                        $differences[] = "{$ref}: run step {$rs['node_key']} {$column} was written as '" . $got->{$column} . "', the plan said '" . $rs[$column] . "'";
                    }
                }
                if (($got->due_at === null) !== ($rs['due_at'] === null)) {
                    $differences[] = "{$ref}: run step {$rs['node_key']} lost or gained a due time";
                }
                if ($rs['link'] && $rs['task_id'] !== null) {
                    $linked((int) $rs['task_id'], (int) $got->id) ? $counts['task_links']++ : $differences[] = "{$ref}: the task {$rs['task_id']} is not linked to its step";
                }
            }
        }

        foreach ($nativeLinks as $l) {
            $linked((int) $l['task_id'], (int) $l['run_step_id']) ? $counts['task_links']++ : $differences[] = 'native run step ' . $l['run_step_id'] . ': its task ' . $l['task_id'] . ' is not linked';
        }

        return ['counts' => $counts, 'differences' => $differences];
    }

    /** @param  array<string, mixed>  $step */
    private function stepRow(int $processId, int $tenant, ?int $actor, array $step): array
    {
        return [
            'process_id' => $processId, 'sub_institute_id' => $tenant, 'node_key' => $step['node_key'], 'step_type' => $step['step_type'], 'title' => $step['title'],
            'description' => null, 'assignee_type' => $step['assignee_type'], 'assignee_value' => $step['assignee_value'], 'sla_value' => $step['sla_value'], 'sla_unit' => $step['sla_unit'],
            'linked_sop_id' => null, 'linked_policy_id' => null, 'linked_rule_id' => null, 'config' => $step['config'] === null ? null : json_encode($step['config']),
            'position_x' => $step['position_x'], 'position_y' => $step['position_y'], 'is_required' => 1, 'created_by' => $actor, 'updated_by' => $actor, 'created_at' => now(), 'updated_at' => now(),
        ];
    }

    /**
     * @param  array<string, mixed>  $run
     * @param  array<string, int>  $done
     */
    private function writeRun(int $processId, int $tenant, array $run, array &$done): void
    {
        if (DB::table('department_process_runs')->insertOrIgnore([['process_id' => $processId] + $run['row']]) === 0) {
            return;
        }
        $runId = (int) DB::table('department_process_runs')->where('sub_institute_id', $tenant)->where('legacy_ref', $run['row']['legacy_ref'])->value('id');
        $done['runs']++;

        $links = [];
        foreach ($run['steps'] as $s) {
            $stepId = (int) DB::table('department_process_run_steps')->insertGetId([
                'run_id' => $runId, 'sub_institute_id' => $tenant, 'step_node_key' => $s['node_key'], 'step_title_snapshot' => $s['title'], 'step_type_snapshot' => $s['step_type'],
                'assignee_user_id' => $s['assignee_user_id'], 'status' => $s['status'], 'task_id' => $s['task_id'], 'due_at' => $s['due_at'], 'started_at' => $s['started_at'],
                'completed_at' => $s['completed_at'], 'completed_by' => $s['completed_by'], 'outcome' => null, 'notes' => $s['notes'], 'created_at' => $s['started_at'], 'updated_at' => $s['started_at'],
            ]);
            $done['run_steps']++;
            if ($s['link'] && $s['task_id'] !== null) {
                $links[] = ['sub_institute_id' => $tenant, 'task_id' => $s['task_id'], 'source_type' => self::SOURCE_TYPE, 'source_id' => $stepId, 'created_by' => self::LINK_MARKER, 'created_at' => now(), 'updated_at' => now()];
            }
        }

        if ($links !== [] && Schema::hasTable('task_links')) {
            $done['task_links'] += DB::table('task_links')->insertOrIgnore($links);
        }
    }

    /**
     * The link of a native run's task to its step. `insertOrIgnore` on the table's own unique keys: a task that already has a source, or a step that already has a task, is
     * left alone.
     *
     * @param  list<array<string, mixed>>  $links
     */
    private function linkNative(int $tenant, array $links): int
    {
        if ($links === [] || ! Schema::hasTable('task_links')) {
            return 0;
        }

        return DB::table('task_links')->insertOrIgnore(array_map(fn (array $l) => [
            'sub_institute_id' => $tenant, 'task_id' => $l['task_id'], 'source_type' => self::SOURCE_TYPE, 'source_id' => $l['run_step_id'], 'created_by' => self::LINK_MARKER,
            'created_at' => now(), 'updated_at' => now(),
        ], $links));
    }

    // ─── rollback ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Remove exactly what `apply()` made for one organisation: the processes that carry a `legacy_ref` and everything under them (steps, connections, versions, the legacy run,
     * its steps and events), and the links it made (the ones marked `created_by = 0`). Nothing else: not an old table, not a task, not a link somebody else wrote.
     *
     * @return array<string, int>
     */
    public function rollback(int $tenant): array
    {
        return DB::transaction(function () use ($tenant) {
            $processes = DB::table('department_processes')->where('sub_institute_id', $tenant)->where('legacy_ref', 'like', self::REF_PREFIX . '%')->pluck('id')->all();
            $runs = DB::table('department_process_runs')->where('sub_institute_id', $tenant)->where('legacy_ref', 'like', self::REF_PREFIX . '%')->pluck('id')->all();

            // A run somebody started from one of these processes AFTER the migration is theirs, not the migration's (it carries no `legacy_ref`). Removing the process under it
            // would take away the version its page reads and leave its tasks without a process, so the rollback is refused for this organisation, whole: nothing is removed.
            $started = $processes === [] ? 0 : DB::table('department_process_runs')->where('sub_institute_id', $tenant)->whereIn('process_id', $processes)->whereNull('legacy_ref')->count();
            if ($started > 0) {
                throw new \RuntimeException('Rollback refused: ' . $started . ($started === 1 ? ' run was' : ' runs were') . ' started from the migrated processes after the migration, and removing those processes would break them. Nothing was removed.');
            }
            $names = $processes === [] ? [] : DB::table('department_processes')->whereIn('id', $processes)->pluck('name', 'id')->all();

            $removed = ['processes' => 0, 'steps' => 0, 'edges' => 0, 'versions' => 0, 'runs' => 0, 'run_steps' => 0, 'run_events' => 0, 'task_links' => 0];

            if (Schema::hasTable('task_links')) {
                $removed['task_links'] = DB::table('task_links')->where('sub_institute_id', $tenant)->where('source_type', self::SOURCE_TYPE)->where('created_by', self::LINK_MARKER)->delete();
            }
            if ($runs !== []) {
                $removed['run_events'] = DB::table('department_process_run_events')->whereIn('run_id', $runs)->delete();
                $removed['run_steps'] = DB::table('department_process_run_steps')->whereIn('run_id', $runs)->delete();
                $removed['runs'] = DB::table('department_process_runs')->whereIn('id', $runs)->delete();
            }
            if ($processes !== []) {
                $removed['edges'] = DB::table('department_process_edges')->whereIn('process_id', $processes)->delete();
                $removed['steps'] = DB::table('department_process_steps')->whereIn('process_id', $processes)->delete();
                $removed['versions'] = DB::table('department_process_versions')->whereIn('process_id', $processes)->delete();
                $removed['processes'] = DB::table('department_processes')->whereIn('id', $processes)->delete();
                foreach ($processes as $id) {
                    $this->record($tenant, 'process.definition.deleted', (int) $id, ['name' => (string) ($names[$id] ?? ''), 'from' => 'legacy', 'reason' => 'the legacy migration was rolled back']);
                }
            }

            return $removed;
        });
    }

    /** @param  array<string, mixed>  $payload */
    private function record(int $tenant, string $type, int $processId, array $payload): void
    {
        try {
            // The facts travel with the event (a rename later must not change what an old line says); every caller names the process in `name`.
            $payload += ['process_id' => $processId, 'process_name' => (string) ($payload['name'] ?? '')];
            $this->events->record($type, $tenant, 'process', $processId, null, $payload);   // by nobody: the system moved it
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
