<?php

namespace App\Services\Group;

use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;

/**
 * WHO MAY ENTER WHICH BRANCH — the single place that answers it.
 *
 * Authority is an explicit row in `group_admins` (user, parent institute), granted by a human with `php artisan group:grant`, exactly as platform ownership is a
 * row in `platform_owners`. It is deliberately NOT inferred from holding the Administrator profile: every tenant has several administrators and "may impersonate
 * every branch" must not be a side effect of that role.
 *
 * A grant counts only while ALL of these hold (every one is checked on every call, never cached across requests):
 *   - the grant is not revoked;
 *   - the holder is an active, undeleted user who still lives IN the parent institute the grant names;
 *   - the parent is a live institute and is top-level (depth is two, enforced here because live is MariaDB 10.1, which ignores CHECK constraints);
 *   - when the caller arrives on a DELEGATE's token, that delegate is still an unrevoked delegate of this very holder and still sits in a branch of this parent.
 *
 * Anything else resolves to null, and the middleware answers 404 — the same answer for "no token", "not a group admin" and "branch is not yours", so a caller
 * learns nothing about which part of the guess to change.
 */
final class GroupAccess
{
    public static function resolve(?object $tokenOwner): ?GroupActor
    {
        if (! $tokenOwner || empty($tokenOwner->id)) {
            return null;
        }

        $isDelegate = ! empty($tokenOwner->group_home_user_id);
        $homeId = $isDelegate ? (int) $tokenOwner->group_home_user_id : (int) $tokenOwner->id;

        $home = tbluserModel::query()->whereKey($homeId)->whereNull('deleted_at')->first();

        if (! $home || (int) $home->status !== 1 || empty($home->sub_institute_id)) {
            return null;
        }

        $grant = DB::table('group_admins')
            ->where('user_id', $homeId)
            ->whereNull('revoked_at')
            ->where('parent_sub_institute_id', (int) $home->sub_institute_id)
            ->first();

        if (! $grant || ! self::isLiveTopLevel((int) $grant->parent_sub_institute_id)) {
            return null;
        }

        $parentId = (int) $grant->parent_sub_institute_id;

        if (! $isDelegate) {
            return new GroupActor($home, $parentId, null);
        }

        $stillDelegate = DB::table('group_delegates')
            ->where('home_user_id', $homeId)
            ->where('delegate_user_id', (int) $tokenOwner->id)
            ->whereNull('revoked_at')
            ->exists();

        if (! $stillDelegate || ! self::childOf($parentId, (int) $tokenOwner->sub_institute_id)) {
            return null;
        }

        return new GroupActor($home, $parentId, $tokenOwner instanceof tbluserModel ? $tokenOwner : tbluserModel::query()->find((int) $tokenOwner->id));
    }

    /** The branch row if `$childId` is a live branch of `$parentId`, else null. */
    public static function childOf(int $parentId, int $childId): ?object
    {
        if ($parentId <= 0 || $childId <= 0 || $parentId === $childId) {
            return null;
        }

        return DB::table('school_setup')
            ->where('id', $childId)
            ->where('parent_sub_institute_id', $parentId)
            ->whereNull('deleted_at')
            ->first() ?: null;
    }

    /** @return list<object> the live branches of a parent, in a stable order. */
    public static function children(int $parentId): array
    {
        return DB::table('school_setup')
            ->where('parent_sub_institute_id', $parentId)
            ->whereNull('deleted_at')
            ->orderBy('SchoolName')
            ->orderBy('id')
            ->get(['id', 'SchoolName', 'ShortCode', 'Logo', 'institute_type', 'syear'])
            ->all();
    }

    /**
     * The syear an institute is working in TODAY: the academic term whose dates contain today, else the institute's own `syear`. Per institute — two
     * branches of one group can be in different years, and the task tables are scoped by syear as well as tenant (WorkforceMetricsService::overdueTasks).
     */
    public static function currentSyear(int $tenantId): ?string
    {
        $today = date('Y-m-d');

        $syear = DB::table('academic_year')
            ->where('sub_institute_id', $tenantId)
            ->where('start_date', '<=', $today)
            ->where('end_date', '>=', $today)
            ->orderByDesc('id')
            ->value('syear');

        return $syear !== null && $syear !== ''
            ? (string) $syear
            : (($fallback = DB::table('school_setup')->where('id', $tenantId)->value('syear')) !== null ? (string) $fallback : null);
    }

    /** Does an academic term cover today? The same window the sign-in uses, so the switcher can grey out a branch that sign-in would refuse. */
    public static function termIsOpen(int $tenantId): bool
    {
        $today = date('Y-m-d');

        return DB::table('academic_year')
            ->where('sub_institute_id', $tenantId)
            ->where('start_date', '<=', $today)
            ->where('end_date', '>=', $today)
            ->exists();
    }

    /**
     * Make `$childId` a branch of `$parentId`. Depth is two: the parent must be top-level, and the child must not already be a parent or be one of its own
     * ancestors. Throws \InvalidArgumentException with a sentence an operator can act on; nothing is written unless every rule passes.
     */
    public static function attach(int $childId, int $parentId): void
    {
        if ($childId === $parentId) {
            throw new \InvalidArgumentException('An institute cannot be a branch of itself.');
        }

        $parent = DB::table('school_setup')->where('id', $parentId)->whereNull('deleted_at')->first();
        $child = DB::table('school_setup')->where('id', $childId)->whereNull('deleted_at')->first();

        if (! $parent || ! $child) {
            throw new \InvalidArgumentException('Both institutes must exist and not be deleted.');
        }
        if (! empty($parent->parent_sub_institute_id)) {
            throw new \InvalidArgumentException("Institute {$parentId} is itself a branch; a group is one parent and its branches, no deeper.");
        }
        if (DB::table('school_setup')->where('parent_sub_institute_id', $childId)->whereNull('deleted_at')->exists()) {
            throw new \InvalidArgumentException("Institute {$childId} already has branches of its own; it cannot become a branch.");
        }
        if (! empty($child->parent_sub_institute_id) && (int) $child->parent_sub_institute_id !== $parentId) {
            throw new \InvalidArgumentException("Institute {$childId} is already a branch of {$child->parent_sub_institute_id}; unlink it first.");
        }

        DB::table('school_setup')->where('id', $childId)->update(['parent_sub_institute_id' => $parentId]);
    }

    /** Detach a branch and revoke every delegate that could enter it. Returns how many delegate tokens were deleted. */
    public static function detach(int $childId): int
    {
        DB::table('school_setup')->where('id', $childId)->update(['parent_sub_institute_id' => null]);

        return GroupDelegates::revokeForChild($childId);
    }

    private static function isLiveTopLevel(int $tenantId): bool
    {
        return DB::table('school_setup')
            ->where('id', $tenantId)
            ->whereNull('deleted_at')
            ->whereNull('parent_sub_institute_id')
            ->exists();
    }
}
