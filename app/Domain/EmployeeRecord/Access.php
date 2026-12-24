<?php

namespace App\Domain\EmployeeRecord;

use App\Domain\Audit\AuditViewer;
use App\Services\Group\GroupDelegates;
use App\Support\RoleKey;
use App\Support\SubjectAuthority;
use Illuminate\Support\Facades\DB;

/**
 * WHO MAY SEE AND WHO MAY CHANGE A PERSON'S EMPLOYEE RECORD: the one place every Employee record route asks (docs/organization-management/CONTRACT.md, section 3).
 *
 *   Access::for($identity, $personId, Access::READ | Access::WRITE | Access::WRITE_OR_SELF)
 *
 * `$identity` is what ResolvesApiIdentity returned for the token (the caller, the caller's own organisation): nothing here reads the request, so an id or an organisation named in a
 * request can never widen what the token allows. The answer is a Grant, and its order carries the meaning:
 *
 *   1. A person who is not in the caller's organisation (or is deleted, or is a group administrator's technical delegate) is 404 "The person was not found." - the same answer as a
 *      person who does not exist, so a 403 can never confirm that an id exists in another organisation.
 *   2. Same organisation but no right to read the record: 403 "You do not have access to this person's record." Who may read is AuditViewer::canViewHistoryOf, the rule the Audit Log's
 *      history of a person already uses (the person, HR_ELEVATED, or a PEOPLE_MANAGER), so a person cannot learn from one screen what another would not tell them. It is not copied here.
 *   3. Writing: WRITE is for profile admin and hr (the same people the route middleware `profile:admin,hr` lets through = SubjectAuthority::RECORD_OWNERS); WRITE_OR_SELF adds the
 *      person themselves (their own emergency contacts). A reader who may not write gets 403 "You do not have permission to change this person's record."
 *
 * The caller's role is resolved exactly as RequireProfile resolves it, including its one fallback (an account flagged `is_admin`, or named `adminuser`, with no resolvable profile is an
 * administrator), so the route middleware and this check can never disagree about who an administrator is.
 */
final class Access
{
    public const READ = 'read';

    public const WRITE = 'write';

    public const WRITE_OR_SELF = 'write_or_self';

    public const NOT_FOUND_MESSAGE = 'The person was not found.';

    public const NO_ACCESS_MESSAGE = "You do not have access to this person's record.";

    public const NO_WRITE_MESSAGE = "You do not have permission to change this person's record.";

    /** @param array{user: object, user_id: int, sub_institute_id: int} $identity the result of ResolvesApiIdentity::resolveApiIdentity() */
    public static function for(array $identity, int $personId, string $mode = self::READ): Grant
    {
        $callerId = (int) $identity['user_id'];
        $tenantId = (int) $identity['sub_institute_id'];
        $roleKey = self::roleOf($identity['user']);
        $isSelf = $personId > 0 && $callerId === $personId;
        $isOwner = SubjectAuthority::roleSatisfies($roleKey, SubjectAuthority::RECORD_OWNERS);

        $answer = fn (bool $allowed, int $status = 200, ?string $message = null): Grant => new Grant($allowed, $status, $message, $callerId, $tenantId, $personId, $roleKey, $isSelf, $isOwner);

        if ($personId <= 0 || ! self::personInTenant($personId, $tenantId)) {
            return $answer(false, 404, self::NOT_FOUND_MESSAGE);
        }

        if (! (new AuditViewer($callerId, $tenantId, $roleKey))->canViewHistoryOf('employee', $personId)) {
            return $answer(false, 403, self::NO_ACCESS_MESSAGE);
        }

        if ($mode === self::WRITE && ! $isOwner) {
            return $answer(false, 403, self::NO_WRITE_MESSAGE);
        }

        if ($mode === self::WRITE_OR_SELF && ! $isOwner && ! $isSelf) {
            return $answer(false, 403, self::NO_WRITE_MESSAGE);
        }

        return $answer(true);
    }

    /** The caller's role key, as RequireProfile::resolveRoleKey() works it out. */
    private static function roleOf(object $user): ?string
    {
        $roleKey = RoleKey::forUser($user);

        if (! $roleKey && (! empty($user->is_admin) || strtolower((string) ($user->user_name ?? '')) === 'adminuser')) {
            $roleKey = 'administrator';
        }

        return $roleKey;
    }

    /** In the caller's organisation, not deleted, and not a group administrator's technical delegate (never an employee). */
    private static function personInTenant(int $personId, int $tenantId): bool
    {
        return DB::table('tbluser')
            ->where('id', $personId)
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at')
            ->when(GroupDelegates::markerColumnExists(), fn ($query) => $query->whereNull('group_home_user_id'))
            ->exists();
    }
}
