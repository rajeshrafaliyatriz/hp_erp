<?php

namespace App\Domain\Process\Authority;

use App\Domain\Process\Scope\ModuleKeys;
use App\Support\MenuRight;
use Illuminate\Support\Facades\DB;

/**
 * Who may do what to which process or run (Docs/platform-services/process-builder/CONTRACT.md section 6).
 *
 * TWO DOORS. The routes' gate (`gate()`, a `platformright` middleware) is the first: one right per verb, and a person passes it with ANY ONE of three rows:
 *
 *   the Process builder's own row   `/platform-services/add-process`: the dedicated right an administrator gives a role in Roles and Permissions. It covers every place.
 *   a module's Platform Services row   `/platform-services/workflow?module=<key>`: what a module's own tab has always been given. It covers THAT module's processes.
 *   the Department Management row   what the Department tab has always been given. It covers department processes.
 *
 * The gate cannot tell WHICH process the right is for (the middleware reads only a `module` parameter, and only the seven module keys), so it lets a holder of ANY of the
 * three through. This class is the second door, and it is where the answer is exact: a CRM tab's holder passes the gate and still cannot touch an HR process. Every list
 * and every lookup applies it (`ProcessVisibility`), so what a person may not see is "not found", and only what they can see can be "forbidden".
 *
 * ADMINISTRATORS are never blocked by a missing row (they hold every right by role). Roles are compared through RoleKey, never a raw `role_key`.
 *
 * VIEW-ONLY NEVER WRITES. Every write asks for its own verb on the row that covers the process: Add to make one, Edit to change, publish, restore, start-for-others or cancel,
 * Delete to remove or archive.
 *
 * WHAT A PERSON MAY DO TO A RUN is separate from the rights: the step's assignee completes it; an administrator, the head of the run's department, or an Edit holder may
 * complete it FOR somebody (an override, with a reason); the starter and those same three may cancel the run or hand a step to someone else.
 */
class ProcessScopeAuthority
{
    public const ADD_PROCESS_LINK = '/platform-services/add-process';

    public const DEPARTMENT_LINK = '/module/organizational-management/organization-setup/department-management';

    public const VERBS = ['view', 'add', 'edit', 'delete'];

    /** @var array<string, mixed> */
    private array $memo = [];

    /** The `platformright` middleware string of a route, for one verb. See the class docblock for what each alternative stands for. */
    public static function gate(string $verb): string
    {
        return 'platformright:' . self::ADD_PROCESS_LINK . '|' . self::moduleRowLink('{module}') . '|' . self::DEPARTMENT_LINK . ',' . $verb;
    }

    public static function moduleRowLink(string $platformKey): string
    {
        return '/platform-services/workflow?module=' . $platformKey;
    }

    // ─── rights over a place ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return array{view: bool, add: bool, edit: bool, delete: bool} */
    public function verbs(Actor $actor, string $scopeType, ?string $moduleKey = null): array
    {
        $out = [];
        foreach (self::VERBS as $verb) {
            $out[$verb] = $this->can($actor, $verb, $scopeType, $moduleKey);
        }

        return $out;
    }

    /**
     * May this person use `$verb` on processes of this place? A place is `organization`, `module` (with its key) or `department`.
     *
     * An organisation-wide process is everyone's business to READ (any person who passed the gate), but only the Process builder's own row (or an administrator) may
     * make, change or remove one: it would otherwise be a way for one module's holder to rewrite the whole organisation's procedures.
     */
    public function can(Actor $actor, string $verb, string $scopeType, ?string $moduleKey = null): bool
    {
        if ($actor->isAdministrator() || $this->right($actor, self::ADD_PROCESS_LINK, $verb)) {
            return true;
        }

        return match ($scopeType) {
            'module' => ($key = ModuleKeys::platformKeyFor($moduleKey)) !== null && $this->right($actor, self::moduleRowLink($key), $verb),
            'department' => $this->right($actor, self::DEPARTMENT_LINK, $verb),
            'organization' => $verb === 'view' && $this->anyView($actor),
            default => false,
        };
    }

    public function canProcess(Actor $actor, string $verb, object $process): bool
    {
        return $this->can($actor, $verb, (string) ($process->scope_type ?? 'department'), $process->module_key ?? null);
    }

    /** True for a person who sees every process of the organisation: an administrator, or a holder of the Process builder's own View. */
    public function seesEverything(Actor $actor): bool
    {
        return $actor->isAdministrator() || $this->right($actor, self::ADD_PROCESS_LINK, 'view');
    }

    /** True when the person holds View on any of the three kinds of row (what the gate itself lets through). */
    public function anyView(Actor $actor): bool
    {
        return $this->memoize($actor, 'any-view', function () use ($actor) {
            if ($this->seesEverything($actor) || $this->right($actor, self::DEPARTMENT_LINK, 'view')) {
                return true;
            }
            foreach (ModuleKeys::platformKeys() as $key) {
                if ($this->right($actor, self::moduleRowLink($key), 'view')) {
                    return true;
                }
            }

            return false;
        });
    }

    /** True when the person may read department processes (and so sees every department's). */
    public function seesDepartments(Actor $actor): bool
    {
        return $this->seesEverything($actor) || $this->right($actor, self::DEPARTMENT_LINK, 'view');
    }

    /**
     * The module slugs whose processes this person may read through a module row (the slug is what a process stores; a module such as `crm/support` rides its
     * first segment's row, so `crm` stands for both).
     *
     * @return list<string>
     */
    public function viewableModuleSlugs(Actor $actor): array
    {
        return $this->memoize($actor, 'module-slugs', function () use ($actor) {
            $slugs = [];
            foreach (ModuleKeys::PLATFORM_KEY_BY_MODULE_SLUG as $slug => $key) {
                if ($this->right($actor, self::moduleRowLink($key), 'view')) {
                    $slugs[] = $slug;
                }
            }

            return $slugs;
        });
    }

    // ─── departments ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The departments (of the person's own organisation, not deleted) they head.
     *
     * @return list<int>
     */
    public function headedDepartments(Actor $actor): array
    {
        return $this->memoize($actor, 'headed', fn () => DB::table('hrms_departments')
            ->where('sub_institute_id', $actor->tenantId)->where('head_user_id', $actor->userId)->whereNull('deleted_at')
            ->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    /** Is this person the head of that department? */
    public function isDepartmentHead(Actor $actor, int $departmentId): bool
    {
        return $departmentId > 0 && in_array($departmentId, $this->headedDepartments($actor), true);
    }

    // ─── starting ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Why this person cannot start a run of this process, in a sentence, or null when they can. `start_policy = everyone` (what every process made before the Process builder
     * has) lets any member of the organisation start it; `builders` (the default for new ones) lets only the people who build processes: an administrator, the head of the
     * process's department, or a holder of Add or Edit for its place.
     */
    public function startRefusal(Actor $actor, object $process): ?string
    {
        if (($notYet = $this->notStartable($process)) !== null) {
            return $notYet;
        }
        if (($process->start_policy ?? 'everyone') !== 'builders') {
            return null;
        }
        if ($actor->isAdministrator()
            || ($process->scope_type === 'department' && $this->isDepartmentHead($actor, (int) $process->department_id))
            || $this->canProcess($actor, 'add', $process)
            || $this->canProcess($actor, 'edit', $process)) {
            return null;
        }

        return 'Only the people who build processes can start this one.';
    }

    /** Why NOBODY can start this process just now (it is archived, or has no published version), or null. This is a state of the process, not a right of the person. */
    public function notStartable(object $process): ?string
    {
        if ($process->status === 'archived') {
            return 'This process is archived, so it cannot be started.';
        }
        if ($process->status !== 'active' || (int) $process->current_version <= 0) {
            return 'Publish the process before starting a run.';
        }

        return null;
    }

    // ─── a run ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * May this person see the run? Through the rights over its place, or because they started it or hold one of its steps, or because they head the department it is
     * in (the head may act in a step's place and cancel the run, so they must be able to open it whether or not their role holds a menu right).
     *
     * It does NOT look at the run's organisation: a caller must already have found the run in its own organisation (both doors, the Process builder's API and the old Department
     * routes, do), because an administrator's rights are the same in every organisation and would otherwise pass for another organisation's run.
     */
    public function canViewRun(Actor $actor, object $run): bool
    {
        if ($this->can($actor, 'view', (string) ($run->scope_type ?? 'department'), $run->module_key ?? null) || (int) $run->started_by === $actor->userId) {
            return true;
        }
        if (($run->scope_type ?? 'department') === 'department' && $this->isDepartmentHead($actor, (int) $run->department_id)) {
            return true;
        }

        return DB::table('department_process_run_steps')->where('run_id', $run->id)->where('assignee_user_id', $actor->userId)->exists();
    }

    /**
     * Who is completing a step: 'assignee' (it is theirs), 'override' (it is somebody else's and this person may do it for them, with a reason), or null (not theirs to do).
     */
    public function completion(Actor $actor, object $run, object $runStep): ?string
    {
        if ($runStep->assignee_user_id !== null && (int) $runStep->assignee_user_id === $actor->userId) {
            return 'assignee';
        }

        return $this->overrides($actor, $run) ? 'override' : null;
    }

    /** An administrator, the head of the run's department, or a holder of Edit for its place: the people who may act in a step's place. */
    public function overrides(Actor $actor, object $run): bool
    {
        return $actor->isAdministrator()
            || (($run->scope_type ?? 'department') === 'department' && $this->isDepartmentHead($actor, (int) $run->department_id))
            || $this->can($actor, 'edit', (string) ($run->scope_type ?? 'department'), $run->module_key ?? null);
    }

    /** Cancel the run, or hand one of its steps to somebody else: the person who started it, and the people who may override. */
    public function managesRun(Actor $actor, object $run): bool
    {
        return (int) $run->started_by === $actor->userId || $this->overrides($actor, $run);
    }

    /**
     * Why this person cannot take this step, or null when they can. A step that names a role may be taken by a holder of that role; one that names none, by any member.
     * (The step must be open and unassigned: the caller checks that against the run, and the engine again.)
     *
     * @param  array<string, mixed>|null  $definition  the step as the run's pinned version has it
     */
    public function claimRefusal(Actor $actor, object $runStep, ?array $definition): ?string
    {
        if ($runStep->assignee_user_id !== null) {
            return 'This step already has somebody.';
        }
        if (($definition['assignee_type'] ?? null) === 'role') {
            $required = (string) ($definition['assignee_value'] ?? '');
            if ($required !== '' && $actor->role !== $required) {
                return 'Your role does not match who this step is for.';
            }
        }

        return null;
    }

    // ─── plumbing ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** One `menuright` decision for this person's profile on the row at `$link`, remembered for the request. */
    public function right(Actor $actor, string $link, string $verb): bool
    {
        return $this->memoize($actor, 'right:' . $link . '|' . $verb, function () use ($actor, $link, $verb) {
            if ($actor->profileId === null) {
                return false;
            }
            $menuId = MenuRight::idForAccessLink($link);

            return $menuId !== null && MenuRight::can($actor->profileId, (int) $menuId, $actor->tenantId, $verb);
        });
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $compute
     * @return T
     */
    private function memoize(Actor $actor, string $key, \Closure $compute): mixed
    {
        $key = $actor->tenantId . ':' . $actor->userId . ':' . $key;
        if (! array_key_exists($key, $this->memo)) {
            $this->memo[$key] = $compute();
        }

        return $this->memo[$key];
    }
}
