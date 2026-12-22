<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * WHO MAY DO WHAT TO ROLES AND TO THE PEOPLE WHO HOLD THEM: the rules, in one place (Roles and Permissions review, RP-001 to RP-013, 14 Dec 2026).
 *
 * The rules were already written - twice. LmsGovernanceController has them for its own screen (LMS-235 who may grant which role, LMS-236 reserved role names) and
 * EmployeeDirectoryController has them for the employee screen (rank, never upwards, nobody changes their own role). Everything else that writes a profile or a person's
 * `user_profile_id` (the legacy /user/add_user and /user/add_user_profile routes, /api/user-signup/{id}, the Role and Permissions screen itself) had none, and was reachable
 * by any signed-in person. This class holds the same rules so those paths can ask the same question and cannot drift from each other. The two controllers above keep their own
 * private copies for now: moving them is a follow-up with its own regression run, and nothing here changes what they do.
 *
 * THE RULES
 *
 *   1. Roles and the permission matrix are changed by an ADMINISTRATOR only (a role decides privilege, so whoever edits one may hand out administrator rights).
 *   2. People are managed by an administrator or HR. An HR person can hand out only a role strictly BELOW their own (HR executive < HR manager < administrator, everything
 *      else 0); an administrator may hand out any role of the organisation. Nobody changes their own role.
 *   3. A role is protected (cannot be renamed or deleted) when it carries a `role_key`, is flagged `is_system`, or is read as a privileged role by its exact name.
 *   4. A role name that the legacy-name fallback reads as administrator or HR is reserved: a new role called "Administrator" would BE an administrator role.
 *   5. A role must belong to the caller's own organisation to be read, changed or handed out.
 */
final class RolePolicy
{
    /** Rank on the ladder the user screens enforce. Anything not listed is 0. */
    private const RANK = ['hr_executive' => 1, 'hr_manager' => 2, 'administrator' => 3];

    /** Names a role may not carry: the keys of RoleKey::LEGACY_NAMES, plus the two spellings the LMS screen has always reserved. */
    private const EXTRA_RESERVED = ['hr manager', 'hr executive', 'org administrator'];

    /** The Role and Permissions screen's own menu row. Its chain of parents is what an administrator must always be able to see. */
    public const ROLE_PERMISSIONS_LINK = '/module/organizational-management/user-management/role-and-permissions';

    /** A role name in the form two names are compared in: trimmed, inner whitespace collapsed, lower case. */
    public static function nameKey(string $name): string
    {
        return mb_strtolower(trim((string) (preg_replace('/\s+/u', ' ', $name) ?? $name)));
    }

    /** @return string[] */
    public static function reservedNames(): array
    {
        return array_values(array_unique(array_merge(array_keys(RoleKey::LEGACY_NAMES), self::EXTRA_RESERVED)));
    }

    public static function isReservedName(string $name): bool
    {
        return in_array(self::nameKey($name), self::reservedNames(), true);
    }

    /** Rank of a role_key on the ladder (0 for anyone else, and for null). */
    public static function rankOfRoleKey(?string $roleKey): int
    {
        return $roleKey === null ? 0 : (self::RANK[$roleKey] ?? 0);
    }

    /** Rank of a profile row that carries role_key and name (the legacy-name fallback applies). */
    public static function rankOfProfile(?object $profile): int
    {
        return $profile ? self::rankOfRoleKey(RoleKey::fromProfile($profile)) : 0;
    }

    public static function isAdministratorUser(?object $user): bool
    {
        return RoleKey::satisfies(RoleKey::forUser($user), ['admin']);
    }

    /** Administrator or HR: the people who manage other people. */
    public static function mayManagePeople(?object $user): bool
    {
        return RoleKey::satisfies(RoleKey::forUser($user), ['admin', 'hr']);
    }

    /** A role that cannot be renamed or deleted from the screen. */
    public static function isProtected(object $profile): bool
    {
        return trim((string) ($profile->role_key ?? '')) !== ''
            || (int) ($profile->is_system ?? 0) === 1
            || RoleKey::fromProfile($profile) !== null;
    }

    /** A live profile of one organisation, by id, or null. Deleted and other-organisation rows are not found. */
    public static function liveProfile(int $profileId, int $tenant): ?object
    {
        if ($profileId <= 0) {
            return null;
        }

        return DB::table('tbluserprofilemaster')
            ->where('id', $profileId)
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->first(['id', 'name', 'description', 'role_key', 'is_system', 'sub_institute_id', 'status']);
    }

    /**
     * May $caller put $profile on somebody? (Rule 2 and 5.) The profile must be a live one of the caller's organisation; an administrator may hand out any, anyone else only
     * a rank strictly below their own.
     *
     * @return string|null null when allowed, otherwise the plain reason
     */
    public static function refusalToAssign(object $caller, int $profileId): ?string
    {
        $tenant = UserOrganization::idOf($caller);
        $profile = $tenant === null ? null : self::liveProfile($profileId, $tenant);

        if (!$profile) {
            return 'That role does not belong to this organisation.';
        }

        if (self::isAdministratorUser($caller)) {
            return null;
        }

        if (!self::mayManagePeople($caller)) {
            return 'Only an administrator or HR can change a person\'s role.';
        }

        if (self::rankOfProfile($profile) >= self::rankOfRoleKey(RoleKey::forUser($caller))) {
            return 'You can only assign a role below your own.';
        }

        return null;
    }

    /**
     * May $caller edit, reset the password of, or deactivate the account $target? An administrator may touch anyone in the organisation; HR only people whose CURRENT role is
     * strictly below their own (this is what stops HR resetting an administrator's password and signing in as them); anyone may touch their own account's personal fields.
     *
     * @return string|null null when allowed, otherwise the plain reason
     */
    public static function refusalToTouchAccount(object $caller, object $target, bool $personalFieldsOnly = false): ?string
    {
        $tenant = UserOrganization::idOf($caller);

        if ($tenant === null || (int) ($target->sub_institute_id ?? 0) !== $tenant) {
            return 'That person does not belong to this organisation.';
        }

        if ($personalFieldsOnly && (int) $caller->id === (int) $target->id) {
            return null;
        }

        if (self::isAdministratorUser($caller)) {
            return null;
        }

        if (!self::mayManagePeople($caller)) {
            return 'Only an administrator or HR can change another person\'s account.';
        }

        $targetRank = self::rankOfProfile(self::liveOrDeletedProfile((int) ($target->user_profile_id ?? 0)));

        if ($targetRank >= self::rankOfRoleKey(RoleKey::forUser($caller))) {
            return 'You cannot change an account whose role is at or above your own.';
        }

        return null;
    }

    /** By id alone, deleted rows included: a deleted administrator profile still makes its holders administrators wherever RoleKey reads it. */
    private static function liveOrDeletedProfile(int $profileId): ?object
    {
        return $profileId > 0 ? DB::table('tbluserprofilemaster')->where('id', $profileId)->first(['id', 'name', 'role_key']) : null;
    }
}
