<?php

namespace App\Support;

use App\Services\Attendance\ShiftSchema;
use Illuminate\Support\Facades\DB;

/**
 * "WOULD THIS LEAVE THE ORGANISATION WITH NO ADMINISTRATOR?" in one place (S2 / E, 30 Dec 2026).
 *
 * Before this nothing guarded it: the Directory's "Suspend access", the employee deactivation and (new) the two doors of an exit could each take the last administrator of an organisation
 * out of work, and the only way back was a database edit. An administrator is found by ROLE KEY (`RoleKey::fromProfile`), never by the display name of the profile and never by the old
 * `is_admin` flag, which several tenants do not set (D-010, the same rule `RequireProfile` obeys).
 *
 * "Another administrator" means somebody who can actually sign in as one TODAY: an active account, not deleted, last working day not yet past (`CurrentEmployee::constrain`), and not a group
 * delegate (an impersonation account that is switched off on purpose).
 */
final class LastAdministrator
{
    /** Is this person an administrator of their organisation? @param object|array<string, mixed> $user a `tbluser` row with `user_profile_id` */
    public static function isAdministrator(object|array $user): bool
    {
        return RoleKey::forUser((object) $user) === 'administrator';
    }

    /** How many OTHER people could still sign in as an administrator of the organisation on `$today` (the organisation's own day). */
    public static function othersLeft(int $tenant, int $exceptUserId, string $today): int
    {
        $profiles = DB::table('tbluserprofilemaster')->where('sub_institute_id', $tenant)->get(['id', 'role_key', 'name'])
            ->filter(fn ($profile) => RoleKey::fromProfile($profile) === 'administrator')
            ->pluck('id')->all();

        if ($profiles === []) {
            return 0;
        }

        $query = DB::table('tbluser')->where('sub_institute_id', $tenant)->where('id', '!=', $exceptUserId)->whereIn('user_profile_id', $profiles);
        CurrentEmployee::constrain($query, $today);

        if (ShiftSchema::hasColumn('tbluser', 'group_home_user_id')) {
            $query->where(fn ($q) => $q->whereNull('group_home_user_id')->orWhere('group_home_user_id', 0));
        }

        return (int) $query->count();
    }

    /** True when this person is an administrator and nobody else could sign in as one: closing their access would lock the organisation out. @param object|array<string, mixed> $user */
    public static function wouldBeLast(int $tenant, object|array $user, string $today): bool
    {
        return self::isAdministrator($user) && self::othersLeft($tenant, (int) ((array) $user)['id'], $today) === 0;
    }
}
