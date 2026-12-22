<?php

namespace App\Domain\Automation\Policy;

use App\Domain\Automation\Support\Status;
use App\Support\MenuRight;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;

/**
 * Who may OWN a workflow of a scope: the one rule, asked twice.
 *
 * It is asked when a workflow is created or changed ("may this person make this?") and again every time the workflow is about to run ("may its owner STILL
 * have made it?"), because people change: an owner who has left, lost the department, or lost the module right must stop their workflow from running, not keep
 * acting with access they no longer have. Asking the same class both times means a gate and a guard cannot disagree.
 *
 * ── THE RULE (CONTRACT.md section 8) ───────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   personal     the owner themself: an administrator, or a person whose role holds the "My workflows" right
 *   team         the manager the team belongs to, with a people-manager role; or an administrator
 *   department  that department's head, an HR role, or an administrator
 *   role         an administrator, or the holder of the Platform Services right of every module the workflow uses
 *   tenant       the same as role
 *
 * Administrators are never blocked by a missing module row (they hold every right by role). Roles are compared through RoleKey and never through a raw
 * `role_key`: 30 of 42 profiles on live have a NULL role_key and only RoleKey recognises them by legacy name.
 */
final class ScopeAuthority
{
    /** Roles that manage other people, and may own a team workflow. */
    public const MANAGER_ROLES = ['reporting_manager', 'department_head', 'hr_manager', 'hr_executive', 'administrator'];

    /** Roles that may own a department workflow beyond the department's own head. */
    public const HR_ROLES = ['hr_manager', 'hr_executive', 'administrator'];

    public const PERSONAL_RIGHT_LINK = '/platform-services/my-workflows';

    /** The Platform Services row of a module (the seven decentralised modules). */
    public static function moduleLink(string $module): string
    {
        return '/platform-services/workflow?module=' . $module;
    }

    /**
     * @param  list<string>  $modules  the modules the workflow uses (its trigger's and its steps'), `platform` and blanks already removed
     * @return string|null one plain sentence when the person may NOT own such a workflow, else null
     */
    public function refusal(int $tenant, int $userId, string $scopeType, int $scopeRef, array $modules, string $action = 'view'): ?string
    {
        $user = DB::table('tbluser')->where('id', $userId)->where('sub_institute_id', $tenant)->first(['id', 'status', 'deleted_at', 'user_profile_id']);
        if ($user === null || (int) $user->status !== 1 || $user->deleted_at !== null) {
            return 'The owner no longer has access to this organisation.';
        }

        $role = RoleKey::forUserId($userId);
        $administrator = $role === 'administrator';
        $profileId = (int) $user->user_profile_id;

        $scopeProblem = match ($scopeType) {
            Status::SCOPE_PERSONAL => $this->personal($tenant, $userId, $scopeRef, $administrator, $profileId, $action),
            Status::SCOPE_TEAM => $this->team($userId, $scopeRef, $role),
            Status::SCOPE_DEPARTMENT => $this->department($tenant, $userId, $scopeRef, $role),
            Status::SCOPE_ROLE => $this->roleScope($tenant, $scopeRef, $administrator, $profileId, $modules, $action),
            Status::SCOPE_TENANT => $administrator || $this->modulesAllowed($profileId, $tenant, $modules, $action) ? null : 'Only an administrator, or someone holding the right for every module this workflow uses, may own an organisation-wide workflow.',
            default => 'That kind of workflow is not available.',
        };
        if ($scopeProblem !== null) {
            return $scopeProblem;
        }

        // A personal workflow only ever tells its owner or gives its owner a task (the core steps). It may not reach into another module's rules.
        if ($scopeType === Status::SCOPE_PERSONAL && $modules !== [] && ! $administrator) {
            return 'A personal workflow can only remind you or give you tasks. It cannot use steps of ' . implode(' or ', $modules) . '.';
        }

        // Team and department workflows that use a module need the right for it; role and tenant workflows were checked above.
        $needsModuleRight = in_array($scopeType, [Status::SCOPE_TEAM, Status::SCOPE_DEPARTMENT], true);
        if ($needsModuleRight && ! $administrator && $modules !== [] && ! $this->modulesAllowed($profileId, $tenant, $modules, $action)) {
            return 'The owner does not hold the right to use workflows of ' . implode(' and ', $modules) . '.';
        }

        return null;
    }

    private function personal(int $tenant, int $userId, int $scopeRef, bool $administrator, int $profileId, string $action): ?string
    {
        if ($scopeRef !== $userId) {
            return 'A personal workflow belongs to one person: its owner.';
        }
        if ($administrator) {
            return null;
        }

        return $this->hasRight($profileId, self::PERSONAL_RIGHT_LINK, $tenant, $action)
            ? null
            : 'Your role has not been given personal workflows. Ask an administrator to turn them on for your role.';
    }

    private function team(int $userId, int $scopeRef, ?string $role): ?string
    {
        if ($scopeRef !== $userId && $role !== 'administrator') {
            return 'A team workflow belongs to the manager of that team.';
        }

        return in_array($role, self::MANAGER_ROLES, true) ? null : 'Only a manager, an HR role or an administrator may own a team workflow.';
    }

    private function department(int $tenant, int $userId, int $departmentId, ?string $role): ?string
    {
        $department = DB::table('hrms_departments')->where('id', $departmentId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->first(['id', 'head_user_id']);
        if ($department === null) {
            return 'That department no longer exists.';
        }
        if ((int) $department->head_user_id === $userId || in_array($role, self::HR_ROLES, true)) {
            return null;
        }

        return 'Only the head of this department, an HR role or an administrator may own a department workflow.';
    }

    /** @param  list<string>  $modules */
    private function roleScope(int $tenant, int $profileRef, bool $administrator, int $profileId, array $modules, string $action): ?string
    {
        $exists = DB::table('tbluserprofilemaster')->where('id', $profileRef)->where(function ($q) use ($tenant) {
            $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id');
        })->whereNull('deleted_at')->exists();
        if (! $exists) {
            return 'That role no longer exists.';
        }

        return $administrator || $this->modulesAllowed($profileId, $tenant, $modules, $action)
            ? null
            : 'Only an administrator, or someone holding the right for every module this workflow uses, may own a role workflow.';
    }

    /**
     * A non-administrator needs the right on EVERY module the workflow touches; with no module there is no row to hold, so the answer is "no".
     *
     * @param  list<string>  $modules
     */
    private function modulesAllowed(int $profileId, int $tenant, array $modules, string $action): bool
    {
        if ($modules === []) {
            return false;
        }
        foreach ($modules as $module) {
            if (! $this->hasRight($profileId, self::moduleLink($module), $tenant, $action)) {
                return false;
            }
        }

        return true;
    }

    private function hasRight(int $profileId, string $link, int $tenant, string $action): bool
    {
        $menuId = MenuRight::idForAccessLink($link);

        return $menuId !== null && MenuRight::can($profileId, (int) $menuId, $tenant, $action);
    }
}
