<?php

namespace App\Domain\Process\Library;

use App\Domain\Process\Authority\Actor;
use App\Domain\Process\Authority\ProcessScopeAuthority;
use App\Domain\Process\Authority\ProcessVisibility;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Everything the screens READ about runs (Docs/platform-services/process-builder/CONTRACT.md section 5): what a person can start, the runs they may see, one run with every
 * step in it, and the steps waiting for somebody of their role.
 *
 * A RUN ALWAYS SHOWS THE WHOLE PROCESS (decision M5). The steps the run has reached have rows; the ones it has not reached have none and are never stored. They are read from
 * the version the run pinned and shown as "next" (one step after something now in progress) or "upcoming" (further on). The branch of a decision that was NOT taken is not
 * shown as upcoming: it is reachable only from steps that are already finished, so nothing points at it any more.
 */
class RunQuery
{
    private const OPEN = ['pending', 'in_progress'];

    private const MARKERS = ['start', 'end'];

    /** @var array<string, array{steps: array<string, array<string, mixed>>, edges: array<string, list<array<string, mixed>>>, order: list<string>}> */
    private array $snapshots = [];

    public function __construct(
        private readonly ProcessScopeAuthority $authority,
        private readonly ProcessVisibility $visibility,
        private readonly GroupRepository $groups,
    ) {
    }

    // ─── finding ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * A run the person may see, or `ProcessNotFound`: through the rights over its place, because they started it or hold one of its steps, or because it has a step waiting
     * that their role may take (the queue links to the run).
     */
    public function find(Actor $actor, int $id): object
    {
        $run = DB::table('department_process_runs')->where('id', $id)->where('sub_institute_id', $actor->tenantId)->first();
        if ($run === null || (! $this->authority->canViewRun($actor, $run) && ! $this->hasStepForRole($actor, $run))) {
            throw new ProcessNotFound('That run was not found.');
        }

        return $run;
    }

    /**
     * One page of runs. `mine` limits them to the ones the person started or holds a step in; otherwise it is every run the person may see.
     *
     * @param  array<string, mixed>  $filters  process_id, status, module, department, q, mine
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public function list(Actor $actor, array $filters, int $page, int $limit): array
    {
        $q = DB::table('department_process_runs as r');
        if (filter_var($filters['mine'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $this->visibility->mine($q, $actor, 'r');
        } else {
            $this->visibility->runs($q, $actor, 'r');
        }

        $process = (int) ($filters['process_id'] ?? $filters['process'] ?? 0);
        if ($process > 0) {
            $q->where('r.process_id', $process);
        }
        $status = strtolower(trim((string) ($filters['status'] ?? '')));
        if ($status !== '' && $status !== 'all') {
            if (! in_array($status, ['running', 'completed', 'cancelled'], true)) {
                throw new ProcessInvalid('Status can be running, completed, cancelled or all.', ['status' => ['Unknown status.']]);
            }
            $q->where('r.status', $status);
        }
        if (($module = \App\Domain\Process\Scope\ModuleKeys::normalise($filters['module'] ?? null)) !== null) {
            $q->where('r.module_key', $module);
        }
        if (isset($filters['department']) && (int) $filters['department'] > 0) {
            $q->where('r.department_id', (int) $filters['department']);
        }
        if (($text = trim((string) ($filters['q'] ?? ''))) !== '') {
            $like = '%' . mb_substr($text, 0, 100) . '%';
            $q->where(fn ($w) => $w->where('r.name', 'like', $like)->orWhere('r.subject_label', 'like', $like));
        }

        $total = (clone $q)->count();
        $runs = $q->orderByDesc('r.id')->forPage($page, $limit)->get(['r.*']);

        return [$this->presentMany($actor, $runs, false), $total];
    }

    // ─── presenting ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** One run in full: its summary, every step (reached or not) and the pinned definition. @return array<string, mixed> */
    public function show(Actor $actor, object $run): array
    {
        return $this->presentMany($actor, collect([$run]), true)[0];
    }

    /**
     * @param  Collection<int, object>  $runs
     * @return list<array<string, mixed>>
     */
    public function presentMany(Actor $actor, Collection $runs, bool $full): array
    {
        if ($runs->isEmpty()) {
            return [];
        }
        $tenant = $actor->tenantId;
        $ids = $runs->pluck('id')->all();

        $processes = DB::table('department_processes')->whereIn('id', $runs->pluck('process_id')->unique()->all())->where('sub_institute_id', $tenant)->get(['id', 'name', 'department_id'])->keyBy('id');
        $steps = DB::table('department_process_run_steps')->whereIn('run_id', $ids)->orderBy('id')->get()->groupBy('run_id');
        $allSteps = $steps->flatten(1);
        $tasks = $allSteps->pluck('task_id')->filter()->isEmpty() ? collect() : DB::table('task')->where('sub_institute_id', $tenant)->whereIn('id', $allSteps->pluck('task_id')->filter()->unique()->all())->whereNull('deleted_at')->pluck('status', 'id');
        $users = DB::table('tbluser')->where('sub_institute_id', $tenant)->whereIn('id', $allSteps->pluck('assignee_user_id')->filter()->unique()->all())->get(['id', 'status', 'deleted_at'])->keyBy('id');
        // A step the run has not reached (or that nobody holds yet) says who it is FOR from its definition, so those people are named too.
        $meant = [];
        foreach ($runs as $run) {
            foreach ($this->snapshot((int) $run->process_id, (int) $run->process_version)['steps'] as $definition) {
                if (($definition['assignee_type'] ?? null) === 'specific_user' && ctype_digit((string) ($definition['assignee_value'] ?? ''))) {
                    $meant[] = (int) $definition['assignee_value'];
                }
            }
        }
        $names = PersonNames::for($tenant, $runs->pluck('started_by')->merge($allSteps->pluck('assignee_user_id'))->merge($allSteps->pluck('completed_by'))->merge($meant));

        $out = [];
        foreach ($runs as $run) {
            $snapshot = $this->snapshot((int) $run->process_id, (int) $run->process_version);
            $runSteps = $steps->get($run->id, collect());
            $rows = $this->stepRows($actor, $run, $snapshot, $runSteps, $names, $tasks, $users);

            $open = array_values(array_filter($rows, fn (array $r) => $r['state'] === 'now'));
            $counted = array_filter($rows, fn (array $r) => ! in_array($r['step_type'], self::MARKERS, true));

            $data = [
                'id' => (int) $run->id,
                'process_id' => (int) $run->process_id,
                'process_name' => $processes[$run->process_id]->name ?? null,
                'process_version' => (int) $run->process_version,
                'scope_type' => (string) ($run->scope_type ?? 'department'),
                'module_key' => $run->module_key ?? null,
                'department_id' => (int) $run->department_id,
                'subject_type' => $run->subject_type,
                'subject_id' => $run->subject_id === null ? null : (int) $run->subject_id,
                'subject_label' => $run->subject_label ?? null,
                'name' => $run->name,
                'status' => (string) $run->status,
                'progress' => ['done' => count(array_filter($counted, fn (array $r) => in_array($r['state'], ['done', 'skipped'], true))), 'total' => count($counted)],
                'started_by' => $run->started_by === null ? null : (int) $run->started_by,
                'started_by_name' => $names[(int) $run->started_by] ?? null,
                'started_at' => $run->started_at,
                'completed_at' => $run->completed_at,
                'waiting_on' => array_map(fn (array $r) => [
                    'node_key' => $r['node_key'], 'title' => $r['title'], 'assignee_id' => $r['assignee_user_id'], 'assignee_name' => $r['assignee_name'],
                    'assignee_label' => $r['assignee_label'], 'due_at' => $r['due_at'], 'task_id' => $r['task']['id'] ?? null,
                ], $run->status === 'running' ? $open : []),
                'can' => ['cancel' => $run->status === 'running' && $this->authority->managesRun($actor, $run), 'reassign' => $run->status === 'running' && $this->authority->managesRun($actor, $run)],
            ];

            if ($full) {
                $data['steps'] = $rows;
                $data['definition'] = [
                    'steps' => array_map(fn (array $s) => $this->presentDefinitionStep($s), array_values($snapshot['steps'])),
                    'edges' => array_values(array_map(fn (array $e) => ['source_node_key' => $e['source_node_key'], 'target_node_key' => $e['target_node_key'], 'label' => $e['label'] ?? null, 'order' => (int) ($e['order'] ?? 0)], array_merge(...array_values($snapshot['edges'] ?: [[]])))),
                ];
            }
            $out[] = $data;
        }

        return $out;
    }

    /**
     * The steps of a run, in the order the process lists them: every step it has reached (with its state) and every step that lies ahead of a step still open.
     *
     * @param  array{steps: array<string, array<string, mixed>>, edges: array<string, list<array<string, mixed>>>, order: list<string>}  $snapshot
     * @param  Collection<int, object>  $runSteps
     * @param  array<int, string>  $names
     * @return list<array<string, mixed>>
     */
    private function stepRows(Actor $actor, object $run, array $snapshot, Collection $runSteps, array $names, Collection $tasks, Collection $users): array
    {
        $tracked = $runSteps->keyBy('step_node_key');
        $open = $runSteps->filter(fn ($s) => in_array($s->status, self::OPEN, true))->pluck('step_node_key')->all();

        // What lies ahead: one step after something open is "next"; anything further along is "upcoming". Only while the run is running.
        $next = [];
        $ahead = [];
        if ($run->status === 'running') {
            $queue = [];
            foreach ($open as $node) {
                foreach ($snapshot['edges'][$node] ?? [] as $edge) {
                    $next[$edge['target_node_key']] = true;
                    $queue[] = $edge['target_node_key'];
                }
            }
            while ($queue) {
                $node = array_pop($queue);
                if (isset($ahead[$node])) {
                    continue;
                }
                $ahead[$node] = true;
                foreach ($snapshot['edges'][$node] ?? [] as $edge) {
                    $queue[] = $edge['target_node_key'];
                }
            }
        }

        $rows = [];
        $seen = [];
        foreach ($snapshot['order'] as $node) {
            $seen[$node] = true;
            $def = $snapshot['steps'][$node] ?? null;
            if ($tracked->has($node)) {
                $rows[] = $this->trackedRow($actor, $run, $tracked->get($node), $def, $names, $tasks, $users);
            } elseif ($def !== null && isset($ahead[$node])) {
                $rows[] = $this->derivedRow($def, isset($next[$node]) ? 'next' : 'upcoming', $names);
            }
        }
        // A step the run reached that its version no longer lists (a damaged snapshot) is still shown: nothing the run did is hidden.
        foreach ($runSteps as $step) {
            if (! isset($seen[$step->step_node_key])) {
                $rows[] = $this->trackedRow($actor, $run, $step, null, $names, $tasks, $users);
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>|null  $def
     * @param  array<int, string>  $names
     * @return array<string, mixed>
     */
    private function trackedRow(Actor $actor, object $run, object $s, ?array $def, array $names, Collection $tasks, Collection $users): array
    {
        $state = match ($s->status) {
            'completed' => 'done', 'skipped' => 'skipped', 'cancelled' => 'cancelled', default => 'now',
        };
        $type = (string) $s->step_type_snapshot;
        $open = $state === 'now';
        $assignee = $s->assignee_user_id === null ? null : (int) $s->assignee_user_id;

        $taskStatus = $s->task_id !== null ? ($tasks[$s->task_id] ?? null) : null;
        $task = $s->task_id !== null && $taskStatus !== null ? ['id' => (int) $s->task_id, 'status' => (string) $taskStatus] : null;

        return [
            'id' => (int) $s->id,
            'node_key' => (string) $s->step_node_key,
            'title' => (string) $s->step_title_snapshot,
            'step_type' => $type,
            'state' => $state,
            'status' => (string) $s->status,
            'assignee_user_id' => $assignee,
            'assignee_name' => $assignee === null ? null : ($names[$assignee] ?? null),
            'assignee_label' => $this->label($type, $def, $assignee, $names),
            'due_at' => $s->due_at,
            'started_at' => $s->started_at,
            'completed_at' => $s->completed_at,
            'completed_by_name' => $s->completed_by === null ? null : ($names[(int) $s->completed_by] ?? null),
            'outcome' => $s->outcome,
            'notes' => $s->notes,
            'sla_value' => $def['sla_value'] ?? null,
            'sla_unit' => $def['sla_unit'] ?? null,
            'task' => $task,
            'attention' => $open && $run->status === 'running' ? $this->attention($type, $def, $s, $assignee, $task, $users) : null,
            'can' => $this->stepCan($actor, $run, $s, $def, $open),
        ];
    }

    /**
     * @param  array<string, mixed>  $def
     * @param  array<int, string>  $names
     * @return array<string, mixed>
     */
    private function derivedRow(array $def, string $state, array $names): array
    {
        return [
            'id' => null,
            'node_key' => (string) $def['node_key'],
            'title' => (string) $def['title'],
            'step_type' => (string) $def['step_type'],
            'state' => $state,
            'status' => null,
            'assignee_user_id' => null,
            'assignee_name' => null,
            'assignee_label' => Wording::assignee((string) $def['step_type'], $def['assignee_type'] ?? null, $def['assignee_value'] ?? null, $names),
            'due_at' => null,
            'started_at' => null,
            'completed_at' => null,
            'completed_by_name' => null,
            'outcome' => null,
            'notes' => null,
            'sla_value' => $def['sla_value'] ?? null,
            'sla_unit' => $def['sla_unit'] ?? null,
            'task' => null,
            'attention' => null,
            'can' => ['complete' => false, 'override' => false, 'claim' => false, 'skip' => false, 'reassign' => false],
        ];
    }

    /**
     * Who the step is with, in words: the person if there is one; otherwise what the step's definition says ("Anyone with the HR manager role", "Nobody yet").
     *
     * @param  array<string, mixed>|null  $def
     * @param  array<int, string>  $names
     */
    private function label(string $type, ?array $def, ?int $assignee, array $names): ?string
    {
        // A Notify step names the person it told, so the run says who; Start, End, a Wait and a Reference have nobody.
        if (! Wording::isHuman($type) && $type !== 'notification') {
            return null;
        }
        if ($assignee !== null) {
            return $names[$assignee] ?? 'Somebody who is no longer here';
        }

        return Wording::assignee($type, $def['assignee_type'] ?? null, $def['assignee_value'] ?? null, $names);
    }

    /**
     * The two states the process owner needs to see without opening anything: a step nobody can do ("needs a new person": nobody is on it and nobody can take it, or the
     * person left), and a step whose task is missing ("needs attention"). Nothing is silently completed for either.
     *
     * @param  array<string, mixed>|null  $def
     * @param  array{id: int, status: string}|null  $task
     */
    private function attention(string $type, ?array $def, object $s, ?int $assignee, ?array $task, Collection $users): ?string
    {
        if (! Wording::isHuman($type)) {
            return null;
        }
        if ($assignee === null) {
            // A step for a role waits for somebody of that role to take it: that is normal, not a fault.
            return ($def['assignee_type'] ?? null) === 'role' ? null : 'needs_person';
        }

        $user = $users->get($assignee);
        if ($user === null || (int) $user->status !== 1 || $user->deleted_at !== null) {
            return 'needs_person';
        }

        return $task === null ? 'needs_attention' : null;
    }

    /**
     * What this person may do to this step, so a screen offers only what would be accepted. The routes decide again.
     *
     * @param  array<string, mixed>|null  $def
     * @return array{complete: bool, override: bool, claim: bool, skip: bool, reassign: bool}
     */
    private function stepCan(Actor $actor, object $run, object $s, ?array $def, bool $open): array
    {
        $none = ['complete' => false, 'override' => false, 'claim' => false, 'skip' => false, 'reassign' => false];
        if (! $open || $run->status !== 'running') {
            return $none;
        }

        $who = $this->authority->completion($actor, $run, $s);
        $optional = $def !== null && ! (bool) ($def['is_required'] ?? true) && ! in_array($s->step_type_snapshot, ['decision', 'approval'], true);

        return [
            'complete' => $who === 'assignee',
            'override' => $who === 'override',
            'claim' => $s->assignee_user_id === null && Wording::isHuman((string) $s->step_type_snapshot) && $this->authority->claimRefusal($actor, $s, $def) === null,
            'skip' => $who !== null && $optional,
            'reassign' => $this->authority->managesRun($actor, $run),
        ];
    }

    /**
     * @param  array<string, mixed>  $step
     * @return array<string, mixed>
     */
    private function presentDefinitionStep(array $step): array
    {
        return [
            'node_key' => (string) $step['node_key'], 'step_type' => (string) $step['step_type'], 'title' => (string) $step['title'], 'description' => $step['description'] ?? null,
            'assignee_type' => $step['assignee_type'] ?? null, 'assignee_value' => $step['assignee_value'] ?? null,
            'sla_value' => $step['sla_value'] ?? null, 'sla_unit' => $step['sla_unit'] ?? null,
            'linked_sop_id' => $step['linked_sop_id'] ?? null, 'linked_policy_id' => $step['linked_policy_id'] ?? null, 'linked_rule_id' => $step['linked_rule_id'] ?? null,
            'is_required' => (bool) ($step['is_required'] ?? true), 'config' => $step['config'] ?? null,
            'position_x' => $step['position_x'] ?? 0, 'position_y' => $step['position_y'] ?? 0,
        ];
    }

    // ─── the queue and what can be started ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Steps waiting for somebody of this person's role to take them: open, unassigned, in a running run of their organisation, for exactly their role. No task exists for
     * them yet (a task needs a person), so this list is the only place they appear.
     *
     * @return list<array<string, mixed>>
     */
    public function queue(Actor $actor, int $limit = 200): array
    {
        if ($actor->role === null) {
            return [];
        }

        $rows = DB::table('department_process_run_steps as rs')
            ->join('department_process_runs as r', 'r.id', '=', 'rs.run_id')
            ->leftJoin('department_processes as p', 'p.id', '=', 'r.process_id')
            ->where('r.sub_institute_id', $actor->tenantId)->where('r.status', 'running')
            ->whereIn('rs.status', self::OPEN)->whereNull('rs.assignee_user_id')
            ->whereIn('rs.step_type_snapshot', ['task', 'approval', 'decision', 'milestone'])
            ->orderBy('rs.id')->limit($limit * 5)
            ->get(['rs.id', 'rs.run_id', 'rs.step_node_key', 'rs.step_title_snapshot', 'rs.due_at', 'rs.created_at', 'r.name as run_name', 'r.process_id', 'r.process_version', 'p.name as process_name']);

        $out = [];
        foreach ($rows as $row) {
            $def = $this->snapshot((int) $row->process_id, (int) $row->process_version)['steps'][$row->step_node_key] ?? null;
            if (($def['assignee_type'] ?? null) !== 'role' || (string) ($def['assignee_value'] ?? '') !== $actor->role) {
                continue;
            }
            $out[] = [
                'run_id' => (int) $row->run_id, 'run_name' => $row->run_name, 'process_id' => (int) $row->process_id, 'process_name' => $row->process_name,
                'node_key' => (string) $row->step_node_key, 'title' => (string) $row->step_title_snapshot, 'role' => $actor->role, 'role_label' => Wording::roleLabel($actor->role),
                'due_at' => $row->due_at, 'waiting_since' => $row->created_at,
            ];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * Published processes this person may start, for the "Start a process" list. Any member of the organisation sees the ones anyone may start; the ones that only the people
     * who build them may start show for those people.
     *
     * @param  array<string, mixed>  $filters  module, department, q
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public function startable(Actor $actor, array $filters, int $page, int $limit): array
    {
        $q = DB::table('department_processes as p')
            ->where('p.sub_institute_id', $actor->tenantId)->whereNull('p.deleted_at')->where('p.status', 'active')->where('p.current_version', '>', 0);

        if (($module = \App\Domain\Process\Scope\ModuleKeys::normalise($filters['module'] ?? null)) !== null) {
            $q->where('p.module_key', $module);
        }
        if (isset($filters['department']) && (int) $filters['department'] > 0) {
            $q->where('p.department_id', (int) $filters['department']);
        }
        if (($text = trim((string) ($filters['q'] ?? ''))) !== '') {
            $like = '%' . mb_substr($text, 0, 100) . '%';
            $q->where(fn ($w) => $w->where('p.name', 'like', $like)->orWhere('p.description', 'like', $like));
        }

        $candidates = $q->orderBy('p.name')->orderBy('p.id')->limit(1000)->get(['p.*'])
            ->filter(fn (object $p) => $this->authority->startRefusal($actor, $p) === null)->values();

        $total = $candidates->count();
        $page = $candidates->slice(($page - 1) * $limit, $limit)->values();
        if ($page->isEmpty()) {
            return [[], $total];
        }

        $ids = $page->pluck('id')->all();
        $stepCounts = DB::table('department_process_steps')->whereIn('process_id', $ids)->whereNotIn('step_type', self::MARKERS)->selectRaw('process_id, COUNT(*) as n')->groupBy('process_id')->pluck('n', 'process_id');
        $departments = DB::table('hrms_departments')->where('sub_institute_id', $actor->tenantId)->whereIn('id', $page->pluck('department_id')->filter(fn ($d) => (int) $d > 0)->unique()->all())->pluck('department', 'id');
        $groups = $this->groups->index($actor->tenantId);

        return [$page->map(fn (object $p) => [
            'id' => (int) $p->id, 'name' => (string) $p->name, 'description' => $p->description, 'scope_type' => (string) $p->scope_type,
            'module_key' => $p->module_key, 'module_label' => $p->module_label, 'department_id' => (int) $p->department_id,
            'department_name' => (int) $p->department_id > 0 ? ($departments[$p->department_id] ?? null) : null,
            'group_key' => $p->category, 'group_label' => $this->groups->labelFor($actor->tenantId, $p->category, $groups),
            'current_version' => (int) $p->current_version, 'step_count' => (int) ($stepCounts[$p->id] ?? 0),
        ])->all(), $total];
    }

    // ─── the version a run pinned ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The pinned version of a process as the run reads it: steps by key, connections by their source (in the order they were stored), and the steps' own order.
     *
     * @return array{steps: array<string, array<string, mixed>>, edges: array<string, list<array<string, mixed>>>, order: list<string>}
     */
    public function snapshot(int $processId, int $version): array
    {
        $key = $processId . ':' . $version;
        if (! isset($this->snapshots[$key])) {
            $json = DB::table('department_process_versions')->where('process_id', $processId)->where('version_number', $version)->value('snapshot');
            $decoded = Snapshot::decode($json === null ? null : (string) $json);

            $steps = [];
            $order = [];
            foreach ($decoded['steps'] as $step) {
                $steps[(string) $step['node_key']] = $step;
                $order[] = (string) $step['node_key'];
            }
            $edges = [];
            foreach ($decoded['edges'] as $edge) {
                $edges[(string) $edge['source_node_key']][] = $edge;
            }
            $this->snapshots[$key] = ['steps' => $steps, 'edges' => $edges, 'order' => $order];
        }

        return $this->snapshots[$key];
    }

    /** Does the run have an open, unassigned step that this person's role may take? */
    private function hasStepForRole(Actor $actor, object $run): bool
    {
        if ($actor->role === null || $run->status !== 'running') {
            return false;
        }
        $open = DB::table('department_process_run_steps')->where('run_id', $run->id)->whereIn('status', self::OPEN)->whereNull('assignee_user_id')->pluck('step_node_key');
        if ($open->isEmpty()) {
            return false;
        }
        $steps = $this->snapshot((int) $run->process_id, (int) $run->process_version)['steps'];
        foreach ($open as $node) {
            if (($steps[$node]['assignee_type'] ?? null) === 'role' && (string) ($steps[$node]['assignee_value'] ?? '') === $actor->role) {
                return true;
            }
        }

        return false;
    }
}
