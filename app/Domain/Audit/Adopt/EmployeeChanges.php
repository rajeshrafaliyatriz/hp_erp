<?php

namespace App\Domain\Audit\Adopt;

use App\Domain\Audit\Audit;
use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\ChangeSet;
use Illuminate\Support\Facades\DB;

/**
 * THE EMPLOYEE DIRECTORY'S SAVE, DESCRIBED FOR THE AUDIT LOG.
 *
 * Two calls in the controller's own transaction: snapshot() reads the row exactly as it is before the write (so the "before" is a fact, never a guess), record() compares it
 * with what the save wrote and writes one event for the ordinary fields and, when the role changed, a second one for that (it fails closed). Only fields the catalogue declares
 * are ever looked at, so a password hash or a token on the same row can never reach the log.
 */
final class EmployeeChanges
{
    /** @return array<string,mixed> the declared fields (and the role) of the row before the save */
    public static function snapshot(int $employeeId, int $tenantId): array
    {
        $row = DB::table('tbluser')->where('id', $employeeId)->where('sub_institute_id', $tenantId)->first();

        return $row ? array_intersect_key((array) $row, array_flip(self::declared())) : [];
    }

    /**
     * @param array<string,mixed> $before the snapshot
     * @param array<string,mixed> $written what the save wrote
     */
    public static function record(int $tenantId, int $actorId, int $employeeId, array $before, array $written): void
    {
        if ($before === []) {
            return;
        }

        if (array_key_exists('user_profile_id', $written) && (int) $written['user_profile_id'] !== (int) ($before['user_profile_id'] ?? 0)) {
            Audit::event('employee.role_changed')->tenant($tenantId)->actor($actorId)->subject('employee', $employeeId)->subjectUser($employeeId)
                ->change(['user_profile_id' => $before['user_profile_id'] ?? null], ['user_profile_id' => $written['user_profile_id']])->write();
        }

        $fields = array_flip(array_diff(array_keys((array) AuditCatalogue::definition('employee.updated')['fields']), ['user_profile_id']));
        $old = array_intersect_key($before, $fields, $written);
        $new = array_intersect_key($written, $fields, $old);

        if (ChangeSet::build($old, $new, (array) AuditCatalogue::definition('employee.updated')['fields']) !== []) {
            Audit::event('employee.updated')->tenant($tenantId)->actor($actorId)->subject('employee', $employeeId)->subjectUser($employeeId)->change($old, $new)->write();
        }
    }

    /** @return list<string> */
    private static function declared(): array
    {
        return array_merge(array_keys((array) AuditCatalogue::definition('employee.updated')['fields']), ['user_profile_id']);
    }
}
