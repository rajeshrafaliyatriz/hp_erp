<?php

namespace App\Domain\Process\Authority;

use App\Domain\Process\Engine\ProcessCaller;
use App\Support\RoleKey;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The OLD Department process routes (`/api/department-processes*`, `/api/department-process-runs*`) answer to the same rights as the Process builder's own API
 * (Docs/platform-services/process-builder/CONTRACT.md section 6, finding PB-35). Until they did, they checked a token and an organisation and nothing else: anybody who was signed in
 * could make, change, publish and delete a department's processes, and cancel or skip the steps of any department's run, by calling the old addresses directly. The new rights were
 * decoration while this door stood open.
 *
 * NOT A SECOND AUTHORITY. `ProcessScopeAuthority` decides; this is the glue between it and routes that were written before it existed: the gate string of the old definition routes,
 * the `Actor` and the `ProcessCaller` built from what the old routes know about a person (`ResolvesApiIdentity` gives a user and an organisation, not the `ai_auth` attributes the new
 * API's middleware sets), and which runs a person may see.
 *
 * THE GATE HAS TWO ROWS, NOT THREE. The new API's gate also lets a module's Platform Services row through, because a module's tab may make that module's processes. These routes reach
 * a DEPARTMENT's processes only (`department_id > 0`), and only the Process builder's own row and the Department Management row cover those, so no module row opens them. That is also
 * why the definition controller needs no second check of its own: for a department, what the gate lets through is exactly what `ProcessScopeAuthority::can` would say.
 */
final class OldDoors
{
    /** @var array<string, array<string, array<string, mixed>>> a pinned version's steps by node key, for the life of the request */
    private array $steps = [];

    public function __construct(private readonly ProcessScopeAuthority $authority)
    {
    }

    /**
     * The `platformright` middleware string of an old definition route, for one verb (`view`, `add`, `edit` or `delete`): a person passes with the Process builder's own row OR the
     * Department Management row, and with that row's right for THIS verb, so a view-only holder never writes.
     */
    public static function gate(string $verb): string
    {
        return 'platformright:' . ProcessScopeAuthority::ADD_PROCESS_LINK . '|' . ProcessScopeAuthority::DEPARTMENT_LINK . ',' . $verb;
    }

    /**
     * Who is calling, from what `ResolvesApiIdentity` found. The organisation is the token owner's own; the profile is the one on the user's row; the role goes through RoleKey and
     * never through a raw `role_key` column (30 of 42 profiles on live have none).
     *
     * @param  array{user: object, user_id: int, sub_institute_id: int}  $identity
     */
    public static function actor(array $identity): Actor
    {
        $profile = (int) ($identity['user']->user_profile_id ?? 0);

        return new Actor((int) $identity['user_id'], (int) $identity['sub_institute_id'], $profile > 0 ? $profile : null, RoleKey::forUserId((int) $identity['user_id']));
    }

    /**
     * Who the person is to this run or process, as the engine needs to know: an administrator, the head of its department, a holder of Edit. They are the people who may act in a
     * step's place, and only with a reason. (The same flags the new API's run controller builds.)
     *
     * @param  object  $place  a run or a process: both carry `department_id` (these routes reach departments only)
     */
    public function caller(Actor $actor, object $place): ProcessCaller
    {
        $scope = (string) ($place->scope_type ?? 'department');

        return new ProcessCaller(
            $actor->userId,
            $actor->tenantId,
            $actor->isAdministrator(),
            $scope === 'department' && $this->authority->isDepartmentHead($actor, (int) $place->department_id),
            $this->authority->can($actor, 'edit', $scope, $place->module_key ?? null),
        );
    }

    // ─── what a person may see ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * May this person open this run? What they cannot see is "not found", the answer another organisation's run gets. They may if `ProcessScopeAuthority` says so (they started it, hold
     * one of its steps, head its department, or hold View on department processes), or if it has a step waiting that their ROLE may take: the Process builder's queue links to such a
     * run, and the old claim route has always let a holder of the role take the step without having been in the run before.
     */
    public function canReach(Actor $actor, object $run): bool
    {
        return $this->authority->canViewRun($actor, $run) || $this->waitsForTheRoleOf($actor, $run);
    }

    /**
     * Narrow a query over `department_process_runs` (alias `$alias`) to the runs this person may see, for the list: the same rule as `canViewRun`, written as SQL so that the page limit
     * counts what they may see rather than what the organisation has. Someone who holds View on department processes sees every department's.
     */
    public function visibleRuns(Builder $query, Actor $actor, string $alias = 'r'): void
    {
        if ($this->authority->can($actor, 'view', 'department')) {
            return;
        }

        // The departments they head, among the ones that have runs (`isDepartmentHead` is one memoised lookup however many are asked).
        $headed = DB::table('department_process_runs')->where('sub_institute_id', $actor->tenantId)->where('department_id', '>', 0)->distinct()->pluck('department_id')
            ->map(fn ($id) => (int) $id)->filter(fn (int $id) => $this->authority->isDepartmentHead($actor, $id))->values()->all();

        $query->where(function ($w) use ($actor, $alias, $headed) {
            $w->where("$alias.started_by", $actor->userId)->orWhereExists(function ($sub) use ($actor, $alias) {
                $sub->selectRaw('1')->from('department_process_run_steps as mine')->whereColumn('mine.run_id', "$alias.id")->where('mine.assignee_user_id', $actor->userId);
            });
            if ($headed !== []) {
                $w->orWhereIn("$alias.department_id", $headed);
            }
        });
    }

    /** Does the run have an open step nobody holds yet that this person's role may take? (The same question the new API asks to let a role-holder open the run.) */
    private function waitsForTheRoleOf(Actor $actor, object $run): bool
    {
        if ($actor->role === null || ($run->status ?? null) !== 'running') {
            return false;
        }
        $waiting = DB::table('department_process_run_steps')->where('run_id', $run->id)->whereIn('status', ['pending', 'in_progress'])->whereNull('assignee_user_id')->pluck('step_node_key');
        foreach ($waiting as $node) {
            $definition = $this->definitionOf($run, (string) $node);
            if (($definition['assignee_type'] ?? null) === 'role' && (string) ($definition['assignee_value'] ?? '') === $actor->role) {
                return true;
            }
        }

        return false;
    }

    // ─── a step ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The run step a person is acting on, when the run is going and the step is waiting (pending or in progress). Null otherwise: a run that is over, a step the run has not reached,
     * a step that is finished. The engine words those refusals ("This run is no longer active.", "Step is not awaiting action") as it always has, so a caller asks the authority
     * about a step only when there is one to ask about.
     */
    public function openStep(object $run, string $node): ?object
    {
        if (($run->status ?? null) !== 'running') {
            return null;
        }
        $step = DB::table('department_process_run_steps')->where('run_id', $run->id)->where('step_node_key', $node)->where('sub_institute_id', $run->sub_institute_id)->first();

        return $step !== null && in_array($step->status, ['pending', 'in_progress'], true) ? $step : null;
    }

    /**
     * A step as the run's PINNED version defines it (never the live draft), or null: what `claimRefusal` needs to know about who the step is for.
     *
     * @return array<string, mixed>|null
     */
    public function definitionOf(object $run, string $node): ?array
    {
        $key = $run->process_id . ':' . $run->process_version;
        if (! isset($this->steps[$key])) {
            $json = DB::table('department_process_versions')->where('process_id', $run->process_id)->where('version_number', $run->process_version)->value('snapshot');
            $snapshot = json_decode((string) $json, true);
            $this->steps[$key] = [];
            foreach (is_array($snapshot) ? (array) ($snapshot['steps'] ?? []) : [] as $step) {
                $step = (array) $step;
                $this->steps[$key][(string) ($step['node_key'] ?? '')] = $step;
            }
        }

        return $this->steps[$key][$node] ?? null;
    }
}
