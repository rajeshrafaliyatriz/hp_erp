<?php

namespace App\Services\Events;

use App\Services\Competency\EvidenceRecorder;
use App\Services\Competency\EvidenceSchema;
use Illuminate\Support\Facades\DB;

/**
 * PROJECTOR — competency_evidence. (kind = P)
 *
 * Golden thread 2's evidence record. PURE: writes only its own projection,
 * touches nothing outside the database, never invokes a reactor. That is what
 * makes it replayable and what lets its delivery ledger be cleared on rebuild.
 *
 * ── THE EVIDENCE HALF ONLY. THIS IS THE POINT, NOT A LIMITATION. ────────────
 *
 * Q-B3: evidence written immediately on every failure; the manager flagged at a
 * threshold; PROFICIENCY CHANGED ONLY ON EXPLICIT CONFIRMATION. This class does
 * the first of those three and stops.
 *
 * It does not touch proficiency. It does not decide that four rejections mean
 * someone cannot do the job. It records that four rejections happened and leaves
 * the conclusion to a human, because a system that promotes observations into
 * judgements is manufacturing a claim nobody made. The confirmation half is its
 * own item with a UI surface (see the register); inventing a manager-confirmation
 * path nobody specified is precisely what Q-B3 exists to prevent.
 *
 * The same holds after Track EV-A (7 Dec 2026): a replay of this projector never
 * writes a rating. Levels are moved by EvidenceRules + RatingWriter at the moment
 * a fact happens (a passed assessment, a verified task), never by a projection.
 *
 * ── TWO TABLES, ONE PREFIX APART, HOLDING DIFFERENT CONCEPTS ────────────────
 *
 * `competency_evidence`   THIS ONE. System-OBSERVED evidence, projected from the
 *                         event stream. kasba_type, item_id, source_type,
 *                         source_id, outcome, direction, dismissed_*.
 * `s_competency_evidence` NOT THIS ONE. User-UPLOADED artefacts: title, link,
 *                         file_path, evidence_type. 13 real uploads in it.
 *
 * They are not a duplicate pair and neither is a migration of the other. The
 * names differ by a prefix that elsewhere in this schema means "tenant-owned
 * canonical" (Q-C1), which it does NOT mean here. This is the G-DATA-11 shape
 * before it happens: a join between them would succeed and mean nothing.
 * DO NOT MERGE THEM, and do not write here expecting uploads.
 *
 * ── S0 OF THE COMMON EVIDENCE PATH (Track EV-A, 7 Dec 2026) ─────────────────
 *
 * Measured on live before the scheduler was ever switched on: 131 `task.approved`
 * events (129 tasks, two approved twice), every one with the APPROVER as the
 * event's actor and the person who did the work only in `before.task_allocated_to`.
 * The first version of this class stored the actor as the person, wrote no
 * competency and keyed the row on the event id, so the first `events:project`
 * after the clock starts would have credited a manager with 131 tasks he only
 * approved. Three rules replace that:
 *
 *   1. THE PERSON IS THE ASSIGNEE. `before.task_allocated_to` (or, if the event
 *      lacks it, the task row in the same organisation). Never the actor. An event
 *      whose person cannot be found writes nothing: a projection cannot invent one.
 *   2. THE ROW IS KEYED BY THE TASK (source_type `task`, source_id = task id,
 *      one row per linked competency), so a re-approval or a replay updates the
 *      same row. The rejection and reopen rows stay event-keyed (they are a
 *      history of things that happened, each its own fact) but now name the
 *      assignee and a competency, and a reopen or rejection WITHDRAWS the positive
 *      task row (nothing is deleted).
 *   3. AN UNLINKED TASK WRITES NOTHING. A fact with no competency is not
 *      competency evidence. Until tasks are linked to competencies
 *      (`task_competency_link`), the 131 live events project to zero rows - and
 *      are marked delivered, so they do not come round again.
 *
 * An approval by the assignee themselves is recorded but NOT verified: nobody
 * checked the work. Only a different person's approval is `verified`.
 *
 * ── IDEMPOTENCY ─────────────────────────────────────────────────────────────
 *
 * EvidenceRecorder is the writer; its key is (organisation, person, source_type,
 * source_id, competency), the unique key `uq_ce_fact` of the Track EV-A migration,
 * and it looks the row up itself, so it is idempotent on a database where that
 * migration has not run yet. The two kinds of event this class kept from before
 * (`capability.flag_resolved`, and anything else without a competency) are still
 * keyed on `idx_ce_source` = (source_type = THE EVENT TYPE, source_id = THE EVENT
 * ID): the source of a projected row genuinely is the event that produced it.
 */
class CapabilityEvidenceProjector
{
    public const CONSUMER = 'capability_evidence_projector';

    /** The task events: the person is the assignee, the row is keyed by the task. */
    private const TASK_EVENTS = ['task.approved', 'task.rejected', 'task.reopened'];

    /**
     * What each event is evidence OF. `direction` is NOT NULL in the schema, so
     * every handled type must state one - there is no "unspecified" to fall back
     * on, and a default would be inventing a reading of the event.
     */
    private const MEANING = [
        'task.rejected'            => ['outcome' => 'task_rejected',     'direction' => 'negative'],
        'task.reopened'            => ['outcome' => 'task_reopened',     'direction' => 'negative'],
        /*
         * APPROVAL IS EVIDENCE TOO, AND ITS ABSENCE WAS THE ASYMMETRY.
         *
         * Every task outcome this class understood was a failure, so a capability
         * record built from it could only ever accumulate bad news — an employee
         * who completed a hundred tasks correctly and had one sent back would show
         * exactly one piece of evidence, and it would be against them.
         *
         * That is not what evidence is for. Doing a task to an approver's
         * satisfaction demonstrates the capability the task exercises, which is
         * the whole claim the ESO's Evidence section makes. It is recorded on
         * APPROVAL rather than on self-reported completion, so nobody credits
         * themselves by ticking their own box.
         */
        'task.approved'            => ['outcome' => 'task_approved',     'direction' => 'positive'],
        'capability.flag_resolved' => ['outcome' => 'flag_resolved',     'direction' => 'positive'],
        'certification.issued'     => ['outcome' => 'certificate_issued', 'direction' => 'positive'],
    ];

    public function handles(string $type): bool
    {
        return array_key_exists($type, self::MEANING);
    }

    /**
     * $target lets a dry run write into a shadow table, same contract as
     * TaskStatusProjector: threading the table through rather than writing live
     * and moving the row, which would touch the live table transiently.
     */
    public function project(object $event, ?string $target = null): void
    {
        $type = (string) $event->type;
        if (!$this->handles($type)) {
            return;
        }

        $target ??= EvidenceRecorder::TABLE;
        $payload = is_array($event->payload) ? $event->payload : (json_decode((string) $event->payload, true) ?: []);

        if (in_array($type, self::TASK_EVENTS, true)) {
            $this->projectTask($event, $type, $payload, $target);
        } elseif ($type === 'certification.issued') {
            $this->projectCertificate($event, $payload, $target);
        } else {
            $this->projectOther($event, $type, $payload, $target);
        }

        // A shadow run leaves no trace in the delivery ledger either - otherwise
        // the dry run marks events delivered that the live projection never saw.
        if ($target === EvidenceRecorder::TABLE) {
            $this->markDelivered((int) $event->id);
        }
    }

    /**
     * A task event: one row per competency the TASK is linked to, for the person who was
     * ASSIGNED the task. No link, or no findable assignee, writes nothing.
     */
    private function projectTask(object $event, string $type, array $payload, string $target): void
    {
        $tenant = (int) $event->sub_institute_id;
        $taskId = (int) ($event->entity_id ?? 0) ?: (int) ($payload['task_id'] ?? 0);
        $assignee = $this->assigneeOf($tenant, $taskId, $payload);

        if ($tenant <= 0 || $taskId <= 0 || $assignee <= 0) {
            return;
        }

        $links = $this->linksOf($tenant, $taskId);
        if ($links === []) {
            return;
        }

        $actor = $event->actor_id !== null ? (int) $event->actor_id : null;
        $when = substr((string) $event->occurred_at, 0, 19) ?: null;
        $recorder = new EvidenceRecorder();

        foreach (array_keys($links) as $competencyId) {
            if ($type === 'task.approved') {
                // Only a DIFFERENT person's approval means somebody checked the work.
                $checked = $actor !== null && $actor !== $assignee;

                $recorder->record([
                    'tenant'        => $tenant,
                    'user_id'       => $assignee,
                    'competency_id' => (int) $competencyId,
                    'source_type'   => 'task',
                    'source_id'     => $taskId,
                    'task_id'       => $taskId,
                    'outcome'       => self::MEANING[$type]['outcome'],
                    'direction'     => self::MEANING[$type]['direction'],
                    'verification'  => $checked ? 'verified' : 'recorded',
                    'verified_by'   => $checked ? $actor : null,
                    'verified_at'   => $checked ? $when : null,
                    'applied_note'  => $checked ? null : ($actor === null ? 'approver not named on the event' : 'approved by the person themselves'),
                    'recorded_by'   => $actor,
                    'occurred_at'   => $event->occurred_at,
                ], $target);

                continue;
            }

            // rejected / reopened: a negative fact of its own, keyed by the event
            $recorder->record([
                'tenant'        => $tenant,
                'user_id'       => $assignee,
                'competency_id' => (int) $competencyId,
                'source_type'   => $type,
                'source_id'     => (int) $event->id,
                'task_id'       => $taskId,
                'outcome'       => self::MEANING[$type]['outcome'],
                'direction'     => self::MEANING[$type]['direction'],
                'verification'  => 'system',
                'recorded_by'   => $actor,
                'occurred_at'   => $event->occurred_at,
            ], $target);
        }

        if ($type !== 'task.approved') {
            // sent back or reopened: the earlier approval no longer stands
            $recorder->withdraw($tenant, 'task', $taskId, $assignee, 'withdrawn: the task was ' . ($type === 'task.rejected' ? 'sent back' : 'reopened'), $target);
        }
    }

    /**
     * A certificate was issued: one row per competency the COURSE is mapped to, keyed by the
     * certificate (the same key CourseOutcomeService uses when the certificate is issued, so
     * the two writers never make two rows). A course mapped to nothing writes nothing: the
     * certificate itself is already on record in lms_certificates.
     */
    private function projectCertificate(object $event, array $payload, string $target): void
    {
        $after = $payload['after'] ?? $payload;
        $tenant = (int) $event->sub_institute_id;
        $certificateId = (int) ($event->entity_id ?? 0);
        $userId = (int) ($after['user_id'] ?? 0);
        $courseId = (int) ($after['course_id'] ?? 0);

        if ($tenant <= 0 || $certificateId <= 0 || $userId <= 0 || $courseId <= 0 || !EvidenceSchema::hasTable('course_competency_map')) {
            return;
        }

        $recorder = new EvidenceRecorder();
        $competencies = DB::table('course_competency_map')
            ->where('sub_institute_id', $tenant)
            ->where('course_id', $courseId)
            ->pluck('competency_id');

        foreach ($competencies as $competencyId) {
            $recorder->record([
                'tenant'        => $tenant,
                'user_id'       => $userId,
                'competency_id' => (int) $competencyId,
                'source_type'   => 'lms_certificate',
                'source_id'     => $certificateId,
                'course_id'     => $courseId,
                'outcome'       => self::MEANING['certification.issued']['outcome'],
                'direction'     => self::MEANING['certification.issued']['direction'],
                'verification'  => 'system',
                'recorded_by'   => $event->actor_id !== null ? (int) $event->actor_id : null,
                'occurred_at'   => $event->occurred_at,
            ], $target);
        }
    }

    /**
     * Every other handled event (today `capability.flag_resolved`): unchanged from the first
     * version - the row names what the event named, and a missing dimension stays NULL.
     */
    private function projectOther(object $event, string $type, array $payload, string $target): void
    {
        $after   = $payload['after'] ?? $payload;
        $meaning = self::MEANING[$type];

        // HELD, NOT GUESSED. kasba_type, item_id and competency_id are nullable
        // on purpose. When the event does not carry them the row still records
        // that the thing happened, to the right person, in the right tenant -
        // with the dimension left NULL rather than filled with a plausible value.
        // A null here means "the event did not say", which is a fact. A guess
        // would be a claim the event never made.
        $kasba = $after['kasba_type'] ?? $payload['kasba_type'] ?? null;
        $kasba = in_array($kasba, ['skill', 'knowledge', 'ability', 'attitude', 'behaviour'], true)
            ? $kasba
            : null;

        $userId = $after['user_id'] ?? $payload['user_id'] ?? $event->actor_id;

        DB::table($target)->updateOrInsert(
            // (source_type, source_id) = idx_ce_source. Replay overwrites this row
            // instead of appending a duplicate.
            ['source_type' => $type, 'source_id' => (int) $event->id],
            [
                'sub_institute_id' => (int) $event->sub_institute_id,
                'user_id'          => $userId !== null ? (int) $userId : null,
                'kasba_type'       => $kasba,
                'item_id'          => isset($after['item_id']) ? (int) $after['item_id'] : null,
                'competency_id'    => isset($after['competency_id']) ? (int) $after['competency_id'] : null,
                'outcome'          => $meaning['outcome'],
                'direction'        => $meaning['direction'],
                // recorded_by is the ACTOR ON THE EVENT, never the projector and
                // never a request value. If the event does not name an actor this
                // stays NULL - a projection cannot know who did something the
                // stream did not record.
                'recorded_by'      => $event->actor_id !== null ? (int) $event->actor_id : null,
                'note'             => null,
                'created_at'       => $event->occurred_at,
                'updated_at'       => now(),
            ]
        );
    }

    /** The person the task was assigned to: the event's own snapshot first, then the task row of the same organisation. 0 when it cannot be found. */
    private function assigneeOf(int $tenant, int $taskId, array $payload): int
    {
        $fromEvent = (int) (($payload['before']['task_allocated_to'] ?? null) ?: ($payload['after']['task_allocated_to'] ?? 0));
        if ($fromEvent > 0) {
            return $fromEvent;
        }

        try {
            return (int) DB::table('task')->where('id', $taskId)->where('sub_institute_id', $tenant)->value('task_allocated_to');
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * The competencies a task is linked to, in THIS organisation: competency id => link level (or null). Empty when the link table is not there yet.
     *
     * @return array<int, int|null>
     */
    private function linksOf(int $tenant, int $taskId): array
    {
        if (!EvidenceSchema::hasTable('task_competency_link')) {
            return [];
        }

        $links = [];
        foreach (DB::table('task_competency_link')->where('sub_institute_id', $tenant)->where('task_id', $taskId)->whereNull('deleted_at')->get(['competency_id', 'level']) as $row) {
            $links[(int) $row->competency_id] = $row->level !== null ? (int) $row->level : null;
        }

        return $links;
    }

    /** One ledger row per (event, consumer). Written without a raw expression in an INSERT, which the in-memory test database cannot run. */
    private function markDelivered(int $eventId): void
    {
        $where = ['event_id' => $eventId, 'consumer' => self::CONSUMER];
        $row = DB::table('g2g_event_delivery')->where($where)->first(['id']);

        if ($row) {
            DB::table('g2g_event_delivery')->where('id', $row->id)->update(['status' => 'done', 'attempts' => DB::raw('attempts + 1'), 'completed_at' => now()]);

            return;
        }

        DB::table('g2g_event_delivery')->insert($where + ['status' => 'done', 'attempts' => 1, 'completed_at' => now()]);
    }

    public function catchUp(int $limit = 500): int
    {
        $events = DB::table('g2g_event as e')
            ->leftJoin('g2g_event_delivery as d', function ($join) {
                $join->on('d.event_id', '=', 'e.id')->where('d.consumer', '=', self::CONSUMER);
            })
            ->whereNull('d.id')
            ->whereIn('e.type', array_keys(self::MEANING))
            ->orderBy('e.occurred_at')
            ->orderBy('e.id')
            ->limit($limit)
            ->get(['e.*']);

        foreach ($events as $event) {
            $this->project($event);
        }

        return $events->count();
    }
}
