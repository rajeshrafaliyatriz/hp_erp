<?php

namespace App\Domain\Audit;

/**
 * THE WAY A MODULE JOINS THE AUDIT LOG.
 *
 *   Audit::event('role.assigned')
 *       ->tenant($tenantId)->actor($callerId)               // from the RESOLVED identity, never from the request
 *       ->subject('employee', $employeeId)->subjectUser($employeeId)
 *       ->change(['role_id' => $oldRoleId], ['role_id' => $newRoleId])
 *       ->idempotency('role.assigned:' . $assignmentRowId)
 *       ->write();                                          // INSIDE the transaction that makes the change
 *
 * Put the call inside the business transaction and do NOT wrap it in a try/catch: if the action rolls back, so does its audit row. A failed or refused action is
 * written AFTER the rollback with ->failed('why') or ->denied('why'). See docs/platform-services/audit-log/CONTRACT.md section 3.
 */
final class Audit
{
    public static function event(string $type): AuditEntry
    {
        return new AuditEntry($type);
    }
}
