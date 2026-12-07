<?php

namespace App\Services\Lms;

use App\Services\Competency\EvidenceSchema;
use App\Services\Documents\Federation\LmsCertificateIndexer;
use App\Services\Events\EventRecorder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * THE ONE DOOR TO A COURSE CERTIFICATE (Track EV-A, 7 Dec 2026; docs: tracks/2026-12-05/AB-evidence/EVIDENCE-ARCHITECTURE.md hazards H1, H2 and section 3.1).
 *
 * Before this there were two doors that did not know each other: the learner's "Claim certificate" wrote a `CERT-...` certificate and told nobody, and the event reactor
 * (CertificateIssuer) would have written a second, differently numbered `G2G-...` one for the same enrolment. Both now call this class, so there is ONE certificate per enrolment and
 * its issue is announced exactly once, whichever door came first.
 *
 * WHAT THIS CLASS DECIDES: only whether a certificate may be CREATED and creating it. It does NOT decide whether the learner has earned one - lessons, sessions, a valid assessment and a
 * pass are CourseOutcomeService's checks, made before it calls this. It refuses only for two reasons of its own: the course is not in the organisation, or the course says it issues no
 * certificate (lms_course_settings.issue_certificate = 0; a course with no settings row issues, as every course always has).
 *
 * IDEMPOTENT, THREE WAYS
 *   1. A certificate that already exists for this person and course (any door, any number format, not deleted) is RETURNED, never duplicated. A certificate issued under the old
 *      rule (courses 89 and 207 on live) therefore stays valid and untouched.
 *   2. `origin_key` = 'enrol:<enrolment id>' on the original certificate, with a UNIQUE key (migration draft 091600): the database refuses a second original for one enrolment.
 *   3. A race that loses on a unique key re-reads and returns the winner.
 *
 * THE ANNOUNCEMENT. `certification.issued` is recorded here, once, with the store's own idempotency key (`certification.issued:<tenant>:<certificate id>`), for the certificate that was
 * CREATED - never for one that already existed. It feeds the evidence projector and a notice to the holder.
 *
 * The number is `CERT-<year>-<course, 5 digits>-<person, 5 digits>` and the verification code is random (the claim door's format, kept so every certificate in the register looks alike).
 */
final class CourseCertificateIssuer
{
    public function __construct(private readonly EventRecorder $events)
    {
    }

    /**
     * A certificate this person already holds for this course, whichever door issued it.
     */
    public function find(int $tenant, int $userId, int $courseId): ?object
    {
        return DB::table('lms_certificates')
            ->where('user_id', $userId)
            ->where('course_id', $courseId)
            ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id'))
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->first() ?: null;
    }

    /**
     * @return array{status:string, certificate:?object, reason:?string}  status: issued | existing | refused
     */
    public function issue(int $tenant, int $userId, int $courseId, ?int $enrollmentId, ?int $actorId): array
    {
        $course = DB::table('sub_std_map')->where('id', $courseId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->first();
        if (! $course) {
            return ['status' => 'refused', 'certificate' => null, 'reason' => 'course_not_found'];
        }

        $existing = $this->find($tenant, $userId, $courseId);
        if ($existing) {
            return ['status' => 'existing', 'certificate' => $existing, 'reason' => null];
        }

        $setting = DB::table('lms_course_settings')->where('course_id', $courseId)->value('issue_certificate');
        if ($setting !== null && (int) $setting === 0) {
            return ['status' => 'refused', 'certificate' => null, 'reason' => 'certificates_off'];
        }

        $now = now();
        $row = [
            'user_id' => $userId,
            'course_id' => $courseId,
            'enrollment_id' => $enrollmentId,
            'skill_id' => $this->skillOf($course),
            'certificate_number' => 'CERT-' . $now->format('Y') . '-' . str_pad((string) $courseId, 5, '0', STR_PAD_LEFT) . '-' . str_pad((string) $userId, 5, '0', STR_PAD_LEFT),
            // Random and non-guessable, so the public verify page cannot be enumerated from the sequential certificate_number.
            'verification_code' => $this->verificationCode(),
            'course_title' => $course->display_name,
            // Presentation fields default to the course, and can be edited per certificate afterwards.
            'name' => $course->display_name,
            'description' => "Awarded on successful completion of {$course->display_name}.",
            'tags' => json_encode(array_values(array_filter([$course->subject_category ?? null, $course->subject_type ?? null]))),
            'issued_at' => $now,
            // Validity is a property of the course. Null means the certificate never expires, which is the default.
            'expires_at' => ($course->certificate_validity_months ?? null) ? $now->copy()->addMonths((int) $course->certificate_validity_months) : null,
            'status' => 'active',
            'sub_institute_id' => $tenant,
            'created_by' => $actorId,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        if ($enrollmentId !== null && EvidenceSchema::hasColumn('lms_certificates', 'origin_key')) {
            $row['origin_key'] = 'enrol:' . $enrollmentId;
        }

        try {
            $id = (int) DB::table('lms_certificates')->insertGetId($row);
        } catch (UniqueConstraintViolationException) {
            // another request issued it between our look and our insert: that one is THE certificate
            $winner = $this->find($tenant, $userId, $courseId);

            return $winner
                ? ['status' => 'existing', 'certificate' => $winner, 'reason' => null]
                : ['status' => 'refused', 'certificate' => null, 'reason' => 'duplicate_number'];
        }

        $certificate = DB::table('lms_certificates')->find($id);

        try {
            $this->events->record(
                'certification.issued',
                $tenant,
                'certificate',
                $id,
                $actorId,
                [
                    'user_id' => $userId,
                    'course_id' => $courseId,
                    'certificate_number' => $row['certificate_number'],
                    'certificate_name' => $course->display_name,
                ],
                null,
                'certification.issued:' . $tenant . ':' . $id
            );
        } catch (\Throwable $e) {
            // the certificate is the fact; an event store that is down must not undo it
            Log::warning('certification.issued not recorded', ['certificate_id' => $id, 'error' => $e->getMessage()]);
        }

        try {
            app(LmsCertificateIndexer::class)->indexById($id);
        } catch (\Throwable $e) {
            report($e);
        }

        return ['status' => 'issued', 'certificate' => $certificate, 'reason' => null];
    }

    /**
     * The skill a course teaches, or null. sub_std_map.subject_id is polymorphic - it points at a task, jobrole or skill row depending on subject_category. Only the skill-flavoured
     * categories resolve against s_users_skills; 'Task', 'jobrole', 'course' and 'sub' address entirely different tables and must not be followed here.
     */
    private function skillOf(object $course): ?int
    {
        $category = strtolower(trim((string) ($course->subject_category ?? '')));
        if ($category === '' || in_array($category, ['task', 'jobrole', 'course', 'sub'], true) || ! ($course->subject_id ?? null)) {
            return null;
        }

        try {
            return DB::table('s_users_skills')->where('id', $course->subject_id)->whereNull('deleted_at')->exists() ? (int) $course->subject_id : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function verificationCode(): string
    {
        do {
            $code = strtoupper(bin2hex(random_bytes(8)));
        } while (DB::table('lms_certificates')->where('verification_code', $code)->exists());

        return $code;
    }
}
