<?php

namespace App\Services\Events;

use App\Services\Events\Concerns\DrivesFromEventStore;
use App\Services\Lms\CourseOutcomeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * X-11 — REACTOR. The event door to a course certificate. (kind = R)
 *
 * Closes G-FLOW-05's manual-claim gap: the plan carried certificate upload and
 * resolve, so a certificate existed only if somebody remembered to upload one.
 * Completing a course now produces the proof automatically.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * ONE DOOR (Track EV-A, 7 Dec 2026). THIS CLASS NO LONGER MINTS ANYTHING ITSELF.
 *
 * It used to insert its own certificate - `G2G-<tenant>-<enrolment>`, status
 * `issued` - on the strength of "the enrolment says completed", while the learner's
 * Claim button wrote a different one - `CERT-<year>-<course>-<person>`, status
 * `active` - and said nothing. The unique index on `enrollment_id` that this class
 * relied on never existed on either server, so a late `course.completed` after a
 * claim would have created a SECOND certificate for the same enrolment (hazard H2
 * of tracks/2026-12-05/AB-evidence/EVIDENCE-ARCHITECTURE.md).
 *
 * Now both doors call CourseOutcomeService::certify(), which checks that the lessons
 * and sessions are done and that the course has a valid assessment the learner passed,
 * then asks CourseCertificateIssuer - the only code that writes lms_certificates - which
 * returns the certificate that already exists or creates the one original. An event
 * for a course that no longer qualifies, or that does not issue certificates, is
 * LEDGERED `skipped` with the reason; an event for a certificate that exists is
 * LEDGERED `done`. `certification.issued` is announced by the issuer, once, for the
 * certificate it created - not here.
 *
 * Idempotency, in layers: `g2g_event_delivery` (this event, this consumer, once); the
 * issuer's lookup by person and course; `lms_certificates.origin_key` UNIQUE
 * ('enrol:<enrolment id>'); the event store's own idempotency key.
 * ─────────────────────────────────────────────────────────────────────────────
 *
 * A REACTOR THAT NEVER RUNS ON REPLAY. A certificate is a claim about a person that
 * outlives this system; on replay this class throws before reaching the issuer, so a
 * rebuild can never mint one.
 */
class CertificateIssuer
{
    use DrivesFromEventStore;

    public const CONSUMER = 'certificate_issuer';

    public const HANDLES = ['course.completed'];

    public function handles(string $type): bool
    {
        return in_array($type, self::HANDLES, true);
    }

    public function __construct(private EventRecorder $recorder)
    {
    }

    /**
     * @throws \RuntimeException if called while replaying
     */
    public function dispatch(object $event): void
    {
        // FIRST LINE. A certificate is a claim about a person that outlives this
        // system; a rebuild must never mint one.
        ReplayMode::assertNotReplaying(self::CONSUMER);

        if (!$this->handles((string) $event->type)) {
            return;
        }

        $done = DB::table('g2g_event_delivery')
            ->where('event_id', (int) $event->id)
            ->where('consumer', self::CONSUMER)
            ->where('status', 'done')
            ->exists();

        if ($done) {
            return;
        }

        $tenant  = (int) $event->sub_institute_id;
        $payload = $this->payload($event);

        $enrolment = $this->enrolment($event, $payload, $tenant);

        if (!$enrolment) {
            $this->ledger($event, 'skipped', 'no completed enrolment resolved');
            return;
        }

        $result = app(CourseOutcomeService::class)->certify(
            $tenant,
            (int) $enrolment->user_id,
            (int) $enrolment->course_id,
            (int) ($event->actor_id ?: 0) ?: null,
            'event'
        );

        if ($result['status'] === 'blocked') {
            // not certifiable now (a lesson, a session, the assessment, a pass or the course's own setting): nothing is issued, and the event says why it was passed over
            $this->ledger($event, 'skipped', (string) $result['code']);
            return;
        }

        if ($result['status'] === 'existing') {
            // Already issued - by the learner's claim, an earlier delivery of this event, or the old rule. Not new, and NO certification.issued is emitted for it.
            $this->ledger($event, 'done', 'certificate already existed');
            return;
        }

        $this->ledger($event, 'done', null);

        Log::channel('single')->info('certificate.issued', [
            'event_id'       => $event->id,
            'certificate_id' => $result['certificate']->id ?? null,
            'user_id'        => $enrolment->user_id,
            'number'         => $result['certificate']->certificate_number ?? null,
        ]);
    }

    /**
     * The enrolment this event is about, and it must actually BE complete.
     *
     * An event saying "completed" is not evidence that the enrolment says so.
     * Trusting the payload would let a mis-emitted event mint a certificate for
     * work nobody finished.
     */
    private function enrolment(object $event, array $payload, int $tenant): ?object
    {
        $q = DB::table('lms_course_enroll')
            ->where('sub_institute_id', $tenant)
            ->where('status', 'completed')
            ->whereNull('deleted_at');

        $enrolmentId = (int) ($payload['enrollment_id'] ?? 0);
        if ($enrolmentId === 0 && $event->entity_type === 'enrolment') {
            $enrolmentId = (int) $event->entity_id;
        }

        if ($enrolmentId > 0) {
            return $q->where('id', $enrolmentId)->first(['id', 'user_id', 'course_id']);
        }

        $userId   = (int) ($payload['user_id'] ?? 0);
        $courseId = (int) ($payload['course_id'] ?? 0);

        if ($userId > 0 && $courseId > 0) {
            return $q->where('user_id', $userId)->where('course_id', $courseId)
                ->orderByDesc('id')->first(['id', 'user_id', 'course_id']);
        }

        return null;
    }

    private function payload(object $event): array
    {
        if (is_array($event->payload)) {
            return $event->payload;
        }
        $d = json_decode((string) ($event->payload ?? ''), true);

        return is_array($d) ? $d : [];
    }

    private function ledger(object $event, string $status, ?string $error): void
    {
        $where = ['event_id' => (int) $event->id, 'consumer' => self::CONSUMER];
        $values = ['status' => $status, 'last_error' => $error, 'completed_at' => $status === 'done' ? now() : null];

        // updateOrInsert with a raw `attempts + 1` cannot run its INSERT half on the in-memory test database (a bare column in VALUES); an explicit look keeps both halves portable.
        $row = DB::table('g2g_event_delivery')->where($where)->first(['id']);

        if ($row) {
            DB::table('g2g_event_delivery')->where('id', $row->id)->update($values + ['attempts' => DB::raw('attempts + 1')]);

            return;
        }

        DB::table('g2g_event_delivery')->insert($where + $values + ['attempts' => 1]);
    }
}
