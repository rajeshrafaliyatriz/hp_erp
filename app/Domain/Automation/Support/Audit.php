<?php

namespace App\Domain\Automation\Support;

use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes what happened to a workflow into the organisation's event store, so the existing audit and Event Bus screens can show it.
 *
 * A failure to record is logged and swallowed: an audit line must never be the reason a workflow, or the button that changed it, fails. (The runs and versions
 * tables are the engine's own, complete history; these events are the copy the rest of the product can read.)
 *
 * The idempotency key is the event store's own UNIQUE(sub_institute_id, idempotency_key): the same fact recorded twice is absorbed by the database. Types:
 * automation.created, .published, .activated, .paused, .resumed, .archived, .run_started, .run_finished, .run_failed, .notice (the in-app notices a `notify`
 * step sends: one event per step, which is what makes the notice idempotent).
 */
final class Audit
{
    /**
     * @param  array<string, mixed>  $payload
     * @return int|null the event id, or null when it could not be recorded
     */
    public static function record(string $type, int $tenant, ?int $automationId, ?int $actor, array $payload = [], ?string $idempotencyKey = null, string $entityType = 'automation', ?int $entityId = null): ?int
    {
        try {
            return app(EventRecorder::class)->record(
                type: $type,
                subInstituteId: $tenant,
                entityType: $entityType,
                entityId: $entityId ?? $automationId,
                actorId: $actor,
                payload: $payload,
                idempotencyKey: $idempotencyKey,
            );
        } catch (Throwable $e) {
            // A repeat of the same fact is the normal, harmless way to land here (the UNIQUE key said no); anything else is worth a log line.
            if (! str_contains($e->getMessage(), 'idem') && ! str_contains(strtolower($e->getMessage()), 'unique')) {
                Log::warning('automation.audit_failed', ['type' => $type, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            }

            return null;
        }
    }
}
