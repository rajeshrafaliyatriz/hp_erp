<?php

namespace App\Support\Competency;

use Illuminate\Support\Facades\DB;

/**
 * THE DEPARTMENT AND JOB ROLE A CREDENTIAL INHERITS FROM ITS HOLDER - in one place (PL4a, 7 Dec 2026).
 *
 * `CertificationController::employeePlacement` computed this for the HR form, which sends neither: without it every credential created through the UI is invisible to the register's
 * Department filter and can never satisfy a department-scoped requirement. A credential a person submits themselves needs exactly the same fill, so the rule moved here and both
 * controllers call it - two copies would be two answers to "which department is this person in".
 *
 * Role resolution: `jobtitle_id` first, then the first number of `allocated_standards` (what tenant 6 actually fills in). The user lookup is tenant-scoped: a credential's holder
 * must belong to the caller's organisation. The role's department is preferred over the user's own column (s_user_jobrole is where a role's department is maintained).
 */
final class CredentialPlacement
{
    /** @return array{department_id:?int, jobrole:?string, jobrole_id:?int} */
    public static function for(int $userId, int $sid): array
    {
        $blank = ['department_id' => null, 'jobrole' => null, 'jobrole_id' => null];

        if ($userId <= 0) {
            return $blank;
        }

        $user = DB::table('tbluser')
            ->where('id', $userId)
            ->where('sub_institute_id', $sid)
            ->first(['id', 'jobtitle_id', 'allocated_standards', 'department_id']);

        if (! $user) {
            return $blank;
        }

        $roleId = ($user->jobtitle_id ?? 0) ?: self::firstNumeric($user->allocated_standards ?? null);

        $role = $roleId
            ? DB::table('s_user_jobrole')
                ->where('id', $roleId)
                ->where('sub_institute_id', $sid)
                ->whereNull('deleted_at')
                ->first(['id', 'jobrole', 'department_id'])
            : null;

        return [
            'department_id' => (int) ($role->department_id ?? $user->department_id ?? 0) ?: null,
            'jobrole'       => $role->jobrole ?? null,
            'jobrole_id'    => $role ? (int) $role->id : null,
        ];
    }

    /** The first numeric part of a comma-separated list ("900,901" -> 900), or null. */
    public static function firstNumeric($value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        foreach (array_map('trim', explode(',', (string) $value)) as $part) {
            if (is_numeric($part)) {
                return (int) $part;
            }
        }

        return null;
    }
}
