<?php

namespace App\Domain\Automation\Policy;

use App\Domain\Automation\Support\Status;
use App\Support\MenuRight;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Who may SEE a workflow, as SQL: one rule, used by every read AND by every action.
 *
 * ── WHY ACTIONS USE IT TOO ──────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * If cancelling, running or editing looked a workflow up WITHOUT this rule and refused afterwards, a person who may not see someone's personal workflow would
 * get "forbidden" for it and "not found" for an id that does not exist, which tells them it exists. So every lookup applies this first: what a person cannot see
 * is "not found" whatever they try to do to it, and only what they can see can be "forbidden".
 *
 * ── THE RULE (CONTRACT.md section 8) ───────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * An administrator sees every workflow of the organisation. Anyone else sees: the ones they own; team workflows of the team they manage; department workflows
 * of a department they head (an HR role sees every department's); and organisation-wide or role workflows of a module they hold the view right for. Another
 * organisation's workflows are never visible.
 */
final class Visibility
{
    public const MODULE_LINKS = ['competency', 'crm', 'hrms', 'lms', 'organization', 'talent', 'task'];

    /** @param  string  $alias  the automation table's alias in the query */
    public static function apply(Builder $q, Caller $by, string $alias, bool $notDeleted = true): void
    {
        $q->where("$alias.sub_institute_id", $by->tenantId);
        if ($notDeleted) {
            $q->whereNull("$alias.deleted_at");
        }
        if ($by->isAdministrator()) {
            return;
        }

        $allowedModules = array_values(array_filter(self::MODULE_LINKS, static fn (string $m) => $by->profileId !== null && self::mayView((int) $by->profileId, ScopeAuthority::moduleLink($m), $by->tenantId)));
        $headed = DB::table('hrms_departments')->where('sub_institute_id', $by->tenantId)->where('head_user_id', $by->userId)->whereNull('deleted_at')->pluck('id')->map(static fn ($v) => (int) $v)->all();
        $hr = in_array($by->role, ScopeAuthority::HR_ROLES, true);

        $q->where(function ($w) use ($by, $alias, $allowedModules, $headed, $hr) {
            $w->where("$alias.owner_user_id", $by->userId)
                ->orWhere(fn ($x) => $x->where("$alias.scope_type", Status::SCOPE_TEAM)->where("$alias.scope_ref", $by->userId));
            if ($hr) {
                $w->orWhere("$alias.scope_type", Status::SCOPE_DEPARTMENT);
            } elseif ($headed !== []) {
                $w->orWhere(fn ($x) => $x->where("$alias.scope_type", Status::SCOPE_DEPARTMENT)->whereIn("$alias.scope_ref", $headed));
            }
            if ($allowedModules !== []) {
                $w->orWhere(fn ($x) => $x->whereIn("$alias.scope_type", [Status::SCOPE_ROLE, Status::SCOPE_TENANT])->whereIn("$alias.module", $allowedModules));
            }
        });
    }

    private static function mayView(int $profileId, string $link, int $tenant): bool
    {
        $menuId = MenuRight::idForAccessLink($link);

        return $menuId !== null && MenuRight::can($profileId, (int) $menuId, $tenant, 'view');
    }
}
