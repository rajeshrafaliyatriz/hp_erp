<?php

namespace App\Services\Lms;

use App\Services\Events\AuditLogProjector;
use App\Services\Events\EventRecorder;
use Illuminate\Http\Request;

/**
 * One place for the LMS to leave an audit row.
 *
 * Same sink as the Governance screen's Audit Logs tab (EventRecorder -> g2g_event, projected into g2g_audit_log by
 * AuditLogProjector::catchUp() right here, so the row appears even while the scheduled reactors are not running).
 *
 * Used by the security fixes of 9 Dec 2026 (owner decision D7: a hand-set status is an audited override) so that
 * "who set this learner's mandatory course to Completed, and why" can be answered. It never throws: a failed audit
 * write must not undo a change that already happened, and the failure is reported to the log.
 *
 * $type is `lms.<entity>.<action>`, for example `lms.assignment.status_override`.
 */
class LmsAudit
{
    public static function record(Request $request, int $tenantId, ?int $actorId, string $entityType, $entityId, string $action, array $changes = [], ?string $reason = null): void
    {
        try {
            if ($tenantId <= 0) {
                return;
            }

            app(EventRecorder::class)->record(
                type: 'lms.' . $entityType . '.' . $action,
                subInstituteId: $tenantId,
                entityType: $entityType,
                entityId: is_numeric($entityId) ? (int) $entityId : null,
                actorId: $actorId,
                payload: [
                    'action'    => $action,
                    'entity_id' => (string) $entityId,
                    'reason'    => $reason,
                    'changes'   => $changes ?: null,
                ],
                metadata: [
                    'ip'         => $request->ip(),
                    'user_agent' => substr((string) $request->userAgent(), 0, 255),
                ],
            );

            app(AuditLogProjector::class)->catchUp();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
