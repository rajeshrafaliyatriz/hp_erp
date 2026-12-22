<?php

namespace App\Domain\Process\Library;

use App\Domain\Process\Authority\Actor;
use App\Domain\Process\Authority\ProcessScopeAuthority;
use App\Domain\Process\Authority\ProcessVisibility;
use App\Domain\Process\Graph\GraphValidator;
use App\Domain\Process\Graph\Problem;
use App\Domain\Process\Scope\ModuleKeys;
use App\Support\RoleKey;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Everything the screens READ about a process definition (Docs/platform-services/process-builder/CONTRACT.md section 5): the list, one process with its steps, the problems
 * that stop it being published, and its versions side by side.
 *
 * Every read goes through `ProcessVisibility`, so what the person may not see is "not found" whatever they ask. Lists are built from a handful of queries for the whole page
 * (steps counted, runs counted, departments and people named), never one per row.
 */
class ProcessQuery
{
    private const COLUMNS = [
        'p.id', 'p.name', 'p.code', 'p.description', 'p.category', 'p.status', 'p.current_version', 'p.scope_type', 'p.module_key', 'p.module_label', 'p.submodule_key',
        'p.submodule_label', 'p.department_id', 'p.start_policy', 'p.is_template', 'p.updated_at', 'p.updated_by', 'p.created_by', 'p.created_at', 'p.sub_institute_id',
    ];

    public function __construct(
        private readonly ProcessScopeAuthority $authority,
        private readonly ProcessVisibility $visibility,
        private readonly GroupRepository $groups,
        private readonly GraphValidator $validator,
    ) {
    }

    /** A process the person may see, or `ProcessNotFound`. Another organisation's process, a deleted one and one the person may not see are all the same answer. */
    public function find(Actor $actor, int $id): object
    {
        $q = DB::table('department_processes as p');
        $this->visibility->processes($q, $actor, 'p');

        return $q->where('p.id', $id)->first(['p.*']) ?? throw new ProcessNotFound('That process was not found.');
    }

    /**
     * One page of processes.
     *
     * @param  array<string, mixed>  $filters  scope, module, submodule, department, group, status, q, templates
     * @return array{0: list<array<string, mixed>>, 1: int}  the rows and the total before paging
     */
    public function list(Actor $actor, array $filters, int $page, int $limit): array
    {
        $q = DB::table('department_processes as p');
        $this->visibility->processes($q, $actor, 'p');
        $this->filter($q, $filters);

        $total = (clone $q)->count();
        $rows = $q->orderByDesc('p.updated_at')->orderByDesc('p.id')->forPage($page, $limit)->get(self::COLUMNS);

        return [$this->summaries($actor, $rows), $total];
    }

    /**
     * How many processes the person can see in each place, for the counts beside the places in the hub (one grouped query).
     *
     * @return array{organization: int, modules: array<string, int>, submodules: array<string, int>, departments: array<int, int>}
     */
    public function counts(Actor $actor): array
    {
        $q = DB::table('department_processes as p');
        $this->visibility->processes($q, $actor, 'p');
        $rows = $q->where('p.status', '!=', 'archived')
            ->selectRaw('p.scope_type, p.module_key, p.submodule_key, p.department_id, COUNT(*) as n')
            ->groupBy('p.scope_type', 'p.module_key', 'p.submodule_key', 'p.department_id')->get();

        $out = ['organization' => 0, 'modules' => [], 'submodules' => [], 'departments' => []];
        foreach ($rows as $row) {
            $n = (int) $row->n;
            if ($row->scope_type === 'organization') {
                $out['organization'] += $n;
            } elseif ($row->scope_type === 'module' && $row->module_key !== null) {
                $out['modules'][$row->module_key] = ($out['modules'][$row->module_key] ?? 0) + $n;
                if ($row->submodule_key !== null) {
                    $out['submodules'][$row->submodule_key] = ($out['submodules'][$row->submodule_key] ?? 0) + $n;
                }
            } elseif ($row->scope_type === 'department') {
                $out['departments'][(int) $row->department_id] = ($out['departments'][(int) $row->department_id] ?? 0) + $n;
            }
        }

        return $out;
    }

    /**
     * @param  Collection<int, object>  $rows
     * @return list<array<string, mixed>>
     */
    public function summaries(Actor $actor, Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $ids = $rows->pluck('id')->all();
        $tenant = $actor->tenantId;

        // Start and End are markers, not steps a person does: "5 steps" means five.
        $stepCounts = DB::table('department_process_steps')->whereIn('process_id', $ids)->whereNotIn('step_type', ['start', 'end'])
            ->selectRaw('process_id, COUNT(*) as n')->groupBy('process_id')->pluck('n', 'process_id');
        $running = DB::table('department_process_runs')->whereIn('process_id', $ids)->where('sub_institute_id', $tenant)->where('status', 'running')
            ->selectRaw('process_id, COUNT(*) as n')->groupBy('process_id')->pluck('n', 'process_id');
        // A department that was deleted or merged away has no row here: the process keeps its place and the name is null. NEVER an inner join, or those processes vanish.
        $departments = DB::table('hrms_departments')->where('sub_institute_id', $tenant)->whereIn('id', $rows->pluck('department_id')->filter(fn ($d) => (int) $d > 0)->unique()->all())
            ->pluck('department', 'id');
        $people = PersonNames::for($tenant, $rows->pluck('updated_by')->merge($rows->pluck('created_by')));
        $groups = $this->groups->index($tenant);

        return $rows->map(function (object $p) use ($actor, $stepCounts, $running, $departments, $people, $groups) {
            $isCustom = $p->category !== null && ($groups[$p->category]['is_custom'] ?? false);

            return [
                'id' => (int) $p->id,
                'name' => (string) $p->name,
                'code' => $p->code,
                'description' => $p->description,
                'scope_type' => (string) $p->scope_type,
                'module_key' => $p->module_key,
                'module_label' => $p->module_label,
                'submodule_key' => $p->submodule_key,
                'submodule_label' => $p->submodule_label,
                'department_id' => (int) $p->department_id,
                'department_name' => (int) $p->department_id > 0 ? ($departments[$p->department_id] ?? null) : null,
                'group_key' => $p->category,
                'group_label' => $this->groups->labelFor($actor->tenantId, $p->category, $groups),
                'group_is_custom' => $isCustom,
                'status' => (string) $p->status,
                'current_version' => (int) $p->current_version,
                'is_template' => (int) $p->is_template === 1,
                'start_policy' => (string) $p->start_policy,
                'step_count' => (int) ($stepCounts[$p->id] ?? 0),
                'running_runs' => (int) ($running[$p->id] ?? 0),
                'updated_at' => $p->updated_at,
                'updated_by_name' => $people[(int) ($p->updated_by ?? $p->created_by)] ?? null,
                'can' => $this->can($actor, $p),
            ];
        })->all();
    }

    /**
     * What this person may do to this process, for the buttons: they never decide anything (the routes do), they only keep a screen from offering what would be refused.
     *
     * @return array{edit: bool, delete: bool, start: bool, publish: bool}
     */
    public function can(Actor $actor, object $process): array
    {
        $edit = $this->authority->canProcess($actor, 'edit', $process);

        return [
            'edit' => $edit,
            'delete' => $this->authority->canProcess($actor, 'delete', $process),
            'start' => $this->authority->startRefusal($actor, $process) === null,
            'publish' => $edit && $process->status !== 'archived',
        ];
    }

    /**
     * One process with its steps, connections, the problems that stop it being published, and the `etag` a save must carry.
     *
     * @return array<string, mixed>
     */
    public function detail(Actor $actor, object $process): array
    {
        $summary = $this->summaries($actor, collect([$process]))[0];
        [$steps, $edges] = $this->graph($process);

        $names = PersonNames::for($actor->tenantId, collect($steps)->where('assignee_type', 'specific_user')->pluck('assignee_value'));

        return $summary + [
            'steps' => array_map(fn (array $s, int $i) => $this->presentStep($s, $i, $names), $steps, array_keys($steps)),
            'edges' => array_map(fn (array $e) => $this->presentEdge($e), $edges),
            'validation' => $this->validation($actor->tenantId, $process, $steps, $edges),
            'unpublished_changes' => $this->hasUnpublishedChanges($process, $steps, $edges),
            'etag' => $this->etag($process),
        ];
    }

    /**
     * Are the steps on screen different from the version in force? A process that was never published has something to publish as soon as it has steps; one that has been
     * published has something to publish only after an edit. The screen uses it to make "Publish" the loud button only when it matters (the same comparison the history shows as
     * `draft`).
     *
     * @param  list<array<string, mixed>>  $steps
     * @param  list<array<string, mixed>>  $edges
     */
    private function hasUnpublishedChanges(object $process, array $steps, array $edges): bool
    {
        if ((int) $process->current_version <= 0) {
            return $steps !== [];
        }

        $snapshot = DB::table('department_process_versions')->where('process_id', $process->id)->where('version_number', (int) $process->current_version)->value('snapshot');
        if ($snapshot === null) {
            return true;   // a version that cannot be read is not one the steps on screen can be said to match
        }

        return VersionComparer::compare(Snapshot::decode($snapshot), ['steps' => $steps, 'edges' => $edges])['summary'] !== 'No changes.';
    }

    /**
     * The stored graph as the plain arrays the validator and the presenters take: `config` and `condition` decoded, numbers as numbers.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    public function graph(object $process): array
    {
        $steps = [];
        foreach (DB::table('department_process_steps')->where('process_id', $process->id)->orderBy('id')->get() as $row) {
            $steps[] = $this->stepOf($row);
        }
        $edges = [];
        foreach (DB::table('department_process_edges')->where('process_id', $process->id)->orderBy('order')->orderBy('id')->get() as $row) {
            $edges[] = $this->edgeOf($row);
        }

        return [$steps, $edges];
    }

    /**
     * One stored step (a row of the table, or of a version's snapshot, which holds the same columns) as the plain array everything here takes. A column an old snapshot
     * does not have is "nothing", never an error: a version written before a column existed must still open.
     *
     * @param  object|array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function stepOf(object|array $row): array
    {
        $row = (object) $row;
        $int = fn (mixed $v): ?int => $v === null || $v === '' ? null : (int) $v;

        return GraphShape::step([
            'node_key' => (string) ($row->node_key ?? ''), 'step_type' => (string) ($row->step_type ?? 'task'), 'title' => (string) ($row->title ?? ''), 'description' => $row->description ?? null,
            'assignee_type' => $row->assignee_type ?? null, 'assignee_value' => $row->assignee_value ?? null,
            'sla_value' => $int($row->sla_value ?? null), 'sla_unit' => $row->sla_unit ?? null,
            'linked_sop_id' => $int($row->linked_sop_id ?? null), 'linked_policy_id' => $int($row->linked_policy_id ?? null), 'linked_rule_id' => $int($row->linked_rule_id ?? null),
            'is_required' => (bool) ($row->is_required ?? true), 'config' => Snapshot::json($row->config ?? null), 'position_x' => (float) ($row->position_x ?? 0), 'position_y' => (float) ($row->position_y ?? 0),
        ]);
    }

    /**
     * @param  object|array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function edgeOf(object|array $row): array
    {
        $row = (object) $row;

        return GraphShape::edge((string) ($row->source_node_key ?? ''), (string) ($row->target_node_key ?? ''), $row->label ?? null, (int) ($row->order ?? 0), Snapshot::json($row->condition ?? null));
    }

    /**
     * @param  array<string, mixed>  $e
     * @return array<string, mixed>
     */
    private function presentEdge(array $e): array
    {
        return ['source_node_key' => $e['source_node_key'], 'target_node_key' => $e['target_node_key'], 'label' => $e['label'], 'order' => $e['order'], 'condition' => $e['condition']];
    }

    /**
     * @param  array<string, mixed>  $step
     * @param  array<int, string>  $names
     * @return array<string, mixed>
     */
    public function presentStep(array $step, int $index, array $names): array
    {
        return [
            'node_key' => $step['node_key'], 'step_type' => $step['step_type'], 'title' => $step['title'], 'description' => $step['description'],
            'assignee_type' => $step['assignee_type'], 'assignee_value' => $step['assignee_value'],
            'assignee_label' => Wording::assignee($step['step_type'], $step['assignee_type'], $step['assignee_value'], $names),
            'sla_value' => $step['sla_value'], 'sla_unit' => $step['sla_unit'],
            'linked_sop_id' => $step['linked_sop_id'], 'linked_policy_id' => $step['linked_policy_id'], 'linked_rule_id' => $step['linked_rule_id'],
            'is_required' => $step['is_required'], 'config' => $step['config'], 'position_x' => $step['position_x'], 'position_y' => $step['position_y'],
            'order' => $index,
        ];
    }

    // ─── what stops a process being published ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Every problem with this graph: the validator's (its shape: a start, an end, every step reachable, a decision's answers) and the two that need the database (a person
     * chosen who is not an active member of this organisation, a role that does not exist). Saving accepts a graph with problems; publishing does not.
     *
     * @param  list<array<string, mixed>>  $steps
     * @param  list<array<string, mixed>>  $edges
     * @return list<array{code: string, node_key: ?string, message: string}>
     */
    public function validation(int $tenant, object $process, array $steps, array $edges): array
    {
        $problems = $this->validator->validate($steps, $edges, (string) ($process->scope_type ?? 'department'));

        return array_map(fn (Problem $p) => $p->toArray(), array_merge($problems, $this->peopleProblems($tenant, $steps)));
    }

    /**
     * A named person must be an active member of THIS organisation, and a role must be one it has: otherwise the step could never be done (a person from another
     * organisation, a role no profile carries: PB-13), or would put work in a stranger's queue.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return list<Problem>
     */
    private function peopleProblems(int $tenant, array $steps): array
    {
        $problems = [];

        $wanted = [];
        foreach ($steps as $step) {
            if (($step['assignee_type'] ?? null) === 'specific_user' && ctype_digit((string) $step['assignee_value'])) {
                $wanted[(int) $step['assignee_value']] = true;
            }
        }
        $members = $wanted === [] ? [] : DB::table('tbluser')->where('sub_institute_id', $tenant)->where('status', 1)->whereNull('deleted_at')
            ->whereIn('id', array_keys($wanted))->pluck('id')->map(fn ($id) => (int) $id)->flip()->all();

        $roles = null;
        foreach ($steps as $step) {
            $type = $step['assignee_type'] ?? null;
            if ($type === 'specific_user' && ctype_digit((string) ($step['assignee_value'] ?? '')) && ! isset($members[(int) $step['assignee_value']])) {
                $problems[] = new Problem('assignee_not_member', $step['node_key'], '"' . $step['title'] . '": the person chosen is not an active member of this organisation. Choose somebody else.');
            }
            if ($type === 'role' && ($step['assignee_value'] ?? '') !== '') {
                $roles ??= $this->roleKeys($tenant);
                if (! isset($roles[(string) $step['assignee_value']])) {
                    $problems[] = new Problem('assignee_unknown_role', $step['node_key'], '"' . $step['title'] . '": "' . Wording::roleLabel((string) $step['assignee_value']) . '" is not a role in this organisation, so nobody could take it. Choose another role.');
                }
            }
        }

        return $problems;
    }

    /**
     * The roles a step can be given to, as the picker shows them.
     *
     * @return list<array{key: string, label: string}>
     */
    public function roleOptions(int $tenant): array
    {
        $keys = array_keys($this->roleKeys($tenant));
        sort($keys);

        return array_map(fn (string $key) => ['key' => $key, 'label' => Wording::roleLabel($key)], $keys);
    }

    /** The roles somebody here can hold: the ones the product defines and any a profile of this organisation (or a shared one) carries. @return array<string, true> */
    private function roleKeys(int $tenant): array
    {
        $keys = array_fill_keys(RoleKey::ALL, true);
        foreach (DB::table('tbluserprofilemaster')->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id'))->get(['role_key', 'name']) as $profile) {
            $key = RoleKey::fromProfile($profile);
            if ($key !== null) {
                $keys[$key] = true;
            }
        }

        return $keys;
    }

    // ─── versions ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** How many versions the history answers with: the newest twenty is more than anybody compares, and every one of them carries its whole graph. */
    public const HISTORY_LIMIT = 20;

    /**
     * The published versions (the newest twenty), newest first, each with its steps and connections, what changed since the one before it, and what the draft on screen has
     * changed since the one in force.
     *
     * @return array{current_version: int, versions: list<array<string, mixed>>, draft: array<string, mixed>}
     */
    public function versions(Actor $actor, object $process): array
    {
        // One more than is shown: the oldest version on show is compared with the one before it, so its "what changed" is true and not "everything is new".
        $rows = DB::table('department_process_versions')->where('process_id', $process->id)->where('sub_institute_id', $actor->tenantId)
            ->orderByDesc('version_number')->limit(self::HISTORY_LIMIT + 1)->get(['id', 'version_number', 'snapshot', 'published_by', 'published_at'])->reverse()->values();
        $snapshots = $rows->map(fn (object $row) => Snapshot::decode($row->snapshot));

        $names = PersonNames::for($actor->tenantId, $rows->pluck('published_by')->merge(
            $snapshots->flatMap(fn (array $s) => collect($s['steps'])->where('assignee_type', 'specific_user')->pluck('assignee_value'))
        ));

        $versions = [];
        $previous = null;
        $inForce = null;
        foreach ($rows as $i => $row) {
            $snapshot = $snapshots[$i];
            $changes = VersionComparer::compare($previous, $snapshot);
            $previous = $snapshot;
            if ((int) $row->version_number === (int) $process->current_version) {
                $inForce = $snapshot;
            }
            if ($rows->count() > self::HISTORY_LIMIT && $i === 0) {
                continue;   // the one before the first on show: only there to be compared with
            }

            $steps = array_map(fn (array $s) => $this->stepOf($s), $snapshot['steps']);
            $edges = array_map(fn (array $e) => $this->edgeOf($e), $snapshot['edges']);
            usort($edges, fn (array $a, array $b) => $a['order'] <=> $b['order']);   // stable: the order a version was saved in breaks ties, as the live graph's does
            $by = $names[(int) $row->published_by] ?? null;

            $versions[] = [
                'version' => (int) $row->version_number,
                'published_at' => $row->published_at,
                'published_by' => $row->published_by === null ? null : (int) $row->published_by,
                'published_by_name' => $by,
                // the same two facts under the names the screens of the history use for any record: when it was made and by whom
                'created_at' => $row->published_at,
                'created_by_name' => $by,
                'is_current' => (int) $row->version_number === (int) $process->current_version,
                'step_count' => count(array_filter($snapshot['steps'], fn (array $s) => ! in_array($s['step_type'] ?? '', ['start', 'end'], true))),
                'changes' => $changes,
                // the graph of that version in the shape of `detail()`'s steps and edges, so one reader serves the draft and every version
                'steps' => array_map(fn (array $s, int $n) => $this->presentStep($s, $n, $names), $steps, array_keys($steps)),
                'edges' => array_map(fn (array $e) => $this->presentEdge($e), $edges),
            ];
        }

        [$steps, $edges] = $this->graph($process);
        $draft = ['has_changes' => false, 'changes' => null];
        if ($inForce !== null) {
            $changes = VersionComparer::compare($inForce, ['steps' => $steps, 'edges' => $edges]);
            $draft = ['has_changes' => $changes['summary'] !== 'No changes.', 'changes' => $changes];
        } elseif ($steps !== []) {
            $draft = ['has_changes' => true, 'changes' => VersionComparer::compare(null, ['steps' => $steps, 'edges' => $edges])];
        }

        return ['current_version' => (int) $process->current_version, 'versions' => array_reverse($versions), 'draft' => $draft];
    }

    /**
     * A tag that changes whenever the process is saved, however quickly. The save time alone is not enough (it has one-second resolution, and two people saving within one
     * second would not notice each other), so the newest step and connection ids go in too: every graph save writes new rows, so they only ever grow.
     */
    public function etag(object $process): string
    {
        $steps = (int) DB::table('department_process_steps')->where('process_id', $process->id)->max('id');
        $edges = (int) DB::table('department_process_edges')->where('process_id', $process->id)->max('id');

        return substr(sha1(implode('|', [$process->id, $process->updated_at, $process->current_version, $process->status, $steps, $edges])), 0, 20);
    }

    // ─── filters ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param  array<string, mixed>  $f */
    private function filter(Builder $q, array $f): void
    {
        $status = strtolower(trim((string) ($f['status'] ?? '')));
        if ($status === '') {
            $q->where('p.status', '!=', 'archived');   // archived processes are kept, not listed, unless asked for
        } elseif ($status !== 'all') {
            if (! in_array($status, ['draft', 'active', 'archived'], true)) {
                throw new ProcessInvalid('Status can be draft, active, archived or all.', ['status' => ['Unknown status.']]);
            }
            $q->where('p.status', $status);
        }

        $scope = strtolower(trim((string) ($f['scope'] ?? '')));
        if ($scope !== '') {
            if (! in_array($scope, ['organization', 'module', 'department'], true)) {
                throw new ProcessInvalid('Where it belongs can be the whole organisation, a module or a department.', ['scope' => ['Unknown place.']]);
            }
            $q->where('p.scope_type', $scope);
        }
        if (($module = ModuleKeys::normalise($f['module'] ?? null)) !== null) {
            $q->where('p.module_key', $module);
        }
        if (($sub = strtolower(trim((string) ($f['submodule'] ?? '')))) !== '') {
            $q->where('p.submodule_key', $sub);
        }
        if (isset($f['department']) && (int) $f['department'] > 0) {
            $q->where('p.department_id', (int) $f['department']);
        }
        if (($group = trim((string) ($f['group'] ?? ''))) !== '') {
            $q->where('p.category', $group);
        }
        if (filter_var($f['templates'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $q->where('p.is_template', 1);
        }
        if (($text = trim((string) ($f['q'] ?? ''))) !== '') {
            $like = '%' . mb_substr($text, 0, 100) . '%';
            $q->where(fn ($w) => $w->where('p.name', 'like', $like)->orWhere('p.code', 'like', $like)->orWhere('p.description', 'like', $like));
        }
    }
}
