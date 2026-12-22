<?php

namespace App\Services\Events;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Deliver capability-loop events after the state transaction commits. */
class CapabilityEventDispatcher
{
    public function afterRecorded(int $eventId): void
    {
        if ($eventId <= 0) {
            return;
        }

        $run = function () use ($eventId): void {
            try {
                $event = DB::table('g2g_event')->where('id', $eventId)->first();
                if ($event) {
                    app(CapabilityGapResponder::class)->dispatch($event);
                    $payload = json_decode((string) ($event->payload ?? '{}'), true);
                    $payload = is_array($payload) ? $payload : [];
                    $plans = app(\App\Services\Competency\CapabilityPlanService::class);
                    if ((string) $event->type === 'course.completed') {
                        $plans->syncForCourse((int) $event->sub_institute_id, (int) ($payload['user_id'] ?? 0), (int) ($payload['course_id'] ?? 0));
                    } elseif ((string) $event->type === 'task.approved') {
                        $plans->syncForTask((int) $event->sub_institute_id, (int) $event->entity_id);
                    } elseif ((string) $event->type === 'competency.rating_changed') {
                        $plans->syncForRating((int) $event->sub_institute_id, (int) ($payload['user_id'] ?? 0), (int) ($payload['competency_id'] ?? 0));
                        app(\App\Services\Competency\CapabilityScoreService::class)->snapshotForRating(
                            (int) $event->sub_institute_id,
                            (int) ($payload['user_id'] ?? 0),
                            $event->occurred_at ? \Illuminate\Support\Carbon::parse($event->occurred_at) : null
                        );
                    }
                }
            } catch (\Throwable $e) {
                // The event remains pending for scoped catch-up. A side-effect
                // failure must not roll back the evidence that caused it.
                Log::warning('Capability event dispatch deferred', [
                    'event_id' => $eventId,
                    'error' => $e->getMessage(),
                ]);
            }
        };

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($run);
        } else {
            $run();
        }
    }
}
