<?php

namespace App\Services\Lms;

use App\Services\Competency\EvidenceRecorder;
use App\Services\Competency\EvidenceRules;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * WHAT A PASSED ASSESSMENT DOES, AND THE ONE CHECK BEFORE A CERTIFICATE (Track EV-A, 7 Dec 2026; docs: tracks/2026-12-05/AB-evidence/EVIDENCE-ARCHITECTURE.md section 3.1).
 *
 * The sequence for a course WITH a valid assessment (CourseAssessmentGate):
 *
 *   learner passes -> onAttemptSubmitted():
 *     1. a level is DECIDED per mapped competency by EvidenceRules and carried out by QuizScoringService + RatingWriter (never above Advanced, never lowering, never over a person's own
 *        rating; by default only a pending proposal for HR - the organisation's evidence_mode says more);
 *     2. one EVIDENCE row per mapped competency for the attempt, saying what the rule allowed and why;
 *     3. if every lesson and every session the learner is on is done: ONE certificate through CourseCertificateIssuer (honouring lms_course_settings.issue_certificate), one evidence row
 *        per mapped competency for the certificate (no level - a certificate alone never moves one), the enrolment completed, the assignment marked, the awaiting marker cleared;
 *     4. after the commit: `course.completed`, `assessment.completed` and (from the issuer) `certification.issued`, each with an idempotency key.
 *
 * S1 (9 Dec 2026): step 3 also stamps `lms_course_enroll.completed_at` (the day finished, apart from the `end_date` deadline) and appends one `assessment` row to the append-only
 * lms_course_completion_history. A course WITHOUT a valid assessment is completed by CourseLifecycle instead (D3: no certificate, no evidence, no rating).
 *
 * Steps 1 and 2 happen at the pass even when a session is still outstanding - the rating moved at the pass before this class existed, and that does not change; the certificate waits for
 * the sessions as it always has, and the learner's Claim button (certify()) issues it when they are attended.
 *
 * A course WITHOUT a valid assessment issues nothing, records nothing and rates nothing (Scenario B): certify() answers "blocked: assessment_missing", marks the learner awaiting (progress
 * kept) and tells them in a sentence. A learner who already holds a certificate from before (courses 89 and 207 on live) is returned that certificate untouched.
 *
 * EVERYTHING HERE IS IDEMPOTENT. A second call for the same attempt finds the proposal, the evidence rows, the certificate and (through the store's idempotency keys) the events already
 * there and adds nothing. onAttemptSubmitted() never throws: the learner's saved attempt is the fact, and a failure here is logged and can be re-run (the Claim button does).
 * Every query carries the organisation of the identity that called, never one read from a request.
 */
final class CourseOutcomeService
{
    public function __construct(
        private readonly CourseAssessmentGate $gate,
        private readonly CourseCompletion $completion,
        private readonly CourseCertificateIssuer $issuer,
        private readonly EvidenceRecorder $evidence,
        private readonly QuizScoringService $quiz,
        private readonly EventRecorder $events,
    ) {
    }

    /**
     * A quiz attempt was submitted: act on it if it passed.
     *
     * @return array{proposed:int, applied:int, pending:int, evidence:int, certificate:?object, certificate_status:?string, certificate_reason:?string, completed:bool, awaiting_assessment:bool, certificate_available:bool, reason:?string}
     */
    public function onAttemptSubmitted(object $attempt, int $tenant, ?int $actorId = null): array
    {
        $out = [
            'proposed' => 0, 'applied' => 0, 'pending' => 0, 'evidence' => 0, 'certificate' => null, 'certificate_status' => null, 'certificate_reason' => null,
            'completed' => false, 'awaiting_assessment' => false, 'certificate_available' => false, 'reason' => null,
        ];

        // A fail ends here: the attempt row is the history; no evidence, certificate or level.
        if (($attempt->status ?? null) !== QuizScoringService::STATUS_SUBMITTED || ! $attempt->passed || (int) ($attempt->sub_institute_id ?? 0) !== $tenant) {
            return $out;
        }
        if ((int) $attempt->awaiting_review > 0) {
            $out['reason'] = 'awaiting_review';

            return $out;
        }

        $userId = (int) $attempt->user_id;
        $courseId = (int) $attempt->course_id;

        try {
            $assessment = $this->gate->assess($tenant, $courseId);
            if (! $assessment['valid'] || $assessment['paper_id'] !== (int) $attempt->paper_id) {
                // an attempt on a paper that is no longer (or never was) the course's valid assessment certifies nothing
                $out['awaiting_assessment'] = true;
                $out['reason'] = 'assessment_not_valid';
                app(CourseLifecycle::class)->syncLearnerQuietly($tenant, $userId, $courseId, $actorId);

                return $out;
            }

            $after = [];

            DB::transaction(function () use ($attempt, $tenant, $actorId, $userId, $courseId, &$out, &$after) {
                $ratings = $this->quiz->proposeRatings($attempt, $tenant, $actorId);
                $out['proposed'] = $ratings['proposed'];
                $out['applied'] = $ratings['applied'];
                $out['pending'] = (int) DB::table('competency_assessment_rating_proposal')
                    ->where('sub_institute_id', $tenant)
                    ->where('attempt_id', (int) $attempt->id)
                    ->where('source', 'lms_quiz')
                    ->where('status', 'pending')
                    ->count();

                foreach ($ratings['decisions'] as $competencyId => $entry) {
                    $note = trim($entry['decision']['note'] . ' ' . $entry['held']);
                    $result = $this->evidence->record([
                        'tenant' => $tenant,
                        'user_id' => $userId,
                        'competency_id' => (int) $competencyId,
                        'source_type' => 'lms_assessment',
                        'source_id' => (int) $attempt->id,
                        'course_id' => $courseId,
                        'outcome' => 'assessment_passed',
                        'direction' => 'positive',
                        'verification' => 'system',
                        'level_allowed' => $entry['decision']['level'],
                        'rule_key' => $entry['decision']['rule_key'],
                        'applied_note' => EvidenceRules::fit($note),
                        'recorded_by' => $userId,
                        'occurred_at' => $attempt->submitted_at ?? null,
                    ]);
                    $out['evidence'] += $result['status'] === 'skipped' ? 0 : 1;
                }

                $competencyNames = $this->competencyNames($tenant, array_keys($ratings['decisions']));
                $after[] = ['assessment.completed', 'assessment_attempt', (int) $attempt->id, [
                    'user_id' => $userId,
                    'attempt_id' => (int) $attempt->id,
                    'course_id' => $courseId,
                    'competency_name' => $competencyNames !== '' ? $competencyNames : (string) DB::table('sub_std_map')->where('id', $courseId)->value('display_name'),
                    'percent' => (float) $attempt->percent,
                ], 'assessment.completed:' . $tenant . ':' . $attempt->id];

                $this->finish($tenant, $userId, $courseId, $actorId, $attempt, array_keys($ratings['decisions']), $out, $after);
            });

            foreach ($after as [$type, $entityType, $entityId, $payload, $key]) {
                $this->announce($type, $tenant, $entityType, $entityId, $userId, $payload, $key);
            }
        } catch (\Throwable $e) {
            Log::warning('course outcome failed', ['attempt_id' => $attempt->id ?? null, 'error' => $e->getMessage()]);
            report($e);
            $out['reason'] = 'error';
        }

        return $out;
    }

    /**
     * The learner presses "Claim certificate" (or the event door arrives late): every check, in the order the claim route always made them, then the same settling as a pass.
     *
     * @return array{status:string, certificate:?object, code:?string, reason:?string, data:?array}  status: issued | existing | blocked; data = what the refusal names (the completion figures, or the learner's quiz state)
     */
    public function certify(int $tenant, int $userId, int $courseId, ?int $actorId, string $door = 'claim'): array
    {
        $blocked = fn (string $code, string $reason, ?array $data = null) => ['status' => 'blocked', 'certificate' => null, 'code' => $code, 'reason' => $reason, 'data' => $data];

        // a certificate that already exists - from either door, under either rule - is simply returned
        $existing = $this->issuer->find($tenant, $userId, $courseId);
        if ($existing) {
            return ['status' => 'existing', 'certificate' => $existing, 'code' => null, 'reason' => null, 'data' => null];
        }

        if (! DB::table('sub_std_map')->where('id', $courseId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->exists()) {
            return $blocked('course_not_found', 'Course not found');
        }

        $figures = $this->completion->figures($userId, $courseId, $tenant);

        // A certificate is only earned once every lesson is complete, and every session the learner signed up for has been attended. Courses with no content cannot be certified.
        if (! $this->completion->isComplete($figures)) {
            return $blocked($figures['total'] === 0 ? 'nothing_to_complete' : 'content_outstanding', $this->outstandingSentence($figures), $figures);
        }

        $assessment = $this->gate->assess($tenant, $courseId);
        if (! $assessment['valid']) {
            // Scenario B: finished, and the course has nothing to be assessed on. Awaiting; progress kept; nothing issued. S1 (D3): the one completion door marks the learner awaiting AND completes
            // the lessons-only enrolment (no certificate, no evidence, no rating), so the claim button and the lesson that was just finished leave the same state behind.
            $state = app(CourseLifecycle::class)->syncLearnerQuietly($tenant, $userId, $courseId, $actorId);

            return $blocked('assessment_missing', $this->gate->awaitingSentence($state['awaiting_since'] ?? null), $figures) + ['assessment_reason' => $assessment['reason']];
        }

        $passed = $this->gate->attemptState($tenant, $userId, (int) $assessment['paper_id']);
        if (! $passed['passed']) {
            return $blocked('quiz_not_passed', (string) $passed['reason'], $passed);
        }

        $attempt = DB::table('lms_quiz_attempt')->find($passed['attempt_id']);
        $out = $this->onAttemptSubmitted($attempt, $tenant, $actorId);

        if ($out['certificate_status'] === 'refused') {
            return $blocked((string) $out['certificate_reason'], $out['certificate_reason'] === 'certificates_off' ? 'This course does not issue a certificate.' : 'The certificate could not be issued.');
        }
        if ($out['certificate'] === null) {
            return $blocked('not_issued', 'The certificate could not be issued yet. Try again in a moment.');
        }

        return ['status' => $out['certificate_status'] === 'issued' ? 'issued' : 'existing', 'certificate' => $out['certificate'], 'code' => null, 'reason' => null, 'data' => null];
    }

    /** Name the actual obstacle ("finish every lesson" sent a learner who had finished every lesson back to look for one that was not there, when what they were missing was a session). */
    public function outstandingSentence(array $figures): string
    {
        $lessons = $figures['content_total'] - $figures['content_done'];
        $sessions = $figures['session_total'] - $figures['session_done'];

        if ($figures['total'] === 0) {
            return 'This course has nothing to complete yet, so it cannot be certified.';
        }
        if ($lessons > 0 && $sessions > 0) {
            return "You still have {$lessons} lesson(s) and {$sessions} session(s) outstanding.";
        }
        if ($sessions > 0) {
            return "You are registered for {$sessions} session(s) on this course that have not been marked attended.";
        }

        return 'Finish every lesson in this course before claiming the certificate.';
    }

    /**
     * Settle the course for a learner who has passed: the certificate, its evidence, the enrolment, the marker and the announcements. Runs inside the caller's transaction; the events it
     * wants announced are appended to $after and recorded by the caller once the transaction has committed.
     *
     * @param  list<int>  $competencyIds
     */
    private function finish(int $tenant, int $userId, int $courseId, ?int $actorId, object $attempt, array $competencyIds, array &$out, array &$after): void
    {
        $figures = $this->completion->figures($userId, $courseId, $tenant);

        if (! $this->completion->isComplete($figures)) {
            // the pass is recorded; the certificate waits for what is still outstanding, as it always has
            $out['reason'] = $figures['content_done'] >= $figures['content_total'] ? 'sessions_outstanding' : 'content_outstanding';

            return;
        }

        $enrolment = DB::table('lms_course_enroll')
            ->where('user_id', $userId)
            ->where('course_id', $courseId)
            ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id'))
            ->whereIn('status', ['enrolled', 'in-progress', 'completed'])
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->first();

        $issued = $this->issuer->issue($tenant, $userId, $courseId, $enrolment ? (int) $enrolment->id : null, $actorId);
        $out['certificate_status'] = $issued['status'];
        $out['certificate'] = $issued['certificate'];
        $out['certificate_reason'] = $issued['reason'];

        if ($issued['certificate'] !== null) {
            foreach ($competencyIds as $competencyId) {
                $this->evidence->record([
                    'tenant' => $tenant,
                    'user_id' => $userId,
                    'competency_id' => (int) $competencyId,
                    'source_type' => 'lms_certificate',
                    'source_id' => (int) $issued['certificate']->id,
                    'course_id' => $courseId,
                    'outcome' => 'certificate_issued',
                    'direction' => 'positive',
                    'verification' => 'system',
                    'level_allowed' => null,
                    'rule_key' => 'certificate_alone',
                    'applied_note' => 'A certificate alone never moves a level.',
                    'recorded_by' => $actorId,
                ]);
            }
            $out['certificate_available'] = true;
        }

        // Finishing the course completes the enrolment, so the dashboard and the catalogue agree with the player.
        if ($enrolment) {
            DB::table('lms_course_enroll')->where('id', $enrolment->id)->update([
                'status' => 'completed',
                'end_date' => $enrolment->end_date ?: now()->toDateString(),
                'updated_at' => now(),
            ]);

            // S1 (LMS-054): the day the learner finished, kept apart from the deadline. A learner who already finished the lessons of this course while it had no assessment (D3) keeps
            // that first day; a repeat of this method never moves it. Then the ledger row: one per certificate (a repeat for the same attempt adds nothing).
            $lifecycle = app(CourseLifecycle::class);
            $lifecycle->stampCompletedAt($tenant, $userId, $courseId, (int) $enrolment->id, now());
            $lifecycle->appendHistory($tenant, $userId, $courseId, CourseLifecycle::SOURCE_ASSESSMENT, $issued['certificate'] !== null ? (int) $issued['certificate']->id : null, now());
        }
        DB::table('lms_assignments')->where('user_id', $userId)->where('course_id', $courseId)->whereNull('deleted_at')->update(['status' => 'Completed', 'updated_at' => now()]);
        $this->gate->clearAwaiting($tenant, $userId, $courseId);

        $out['completed'] = true;

        if ($enrolment) {
            $after[] = ['course.completed', 'enrolment', (int) $enrolment->id, [
                'enrollment_id' => (int) $enrolment->id,
                'user_id' => $userId,
                'course_id' => $courseId,
                'total_content' => $figures['content_total'],
                'completed_content' => $figures['content_done'],
                'total_sessions' => $figures['session_total'],
                'attended_sessions' => $figures['session_done'],
                'quiz_passed' => true,
                'quiz_percent' => (float) $attempt->percent,
            ], 'course.completed:' . $enrolment->id];
        }
    }

    /** One event, after the commit. The store's unique idempotency key makes a repeat a no-op; a store that is down never undoes the learner's result. */
    private function announce(string $type, int $tenant, string $entityType, int $entityId, int $actorId, array $payload, string $key): void
    {
        try {
            $this->events->record($type, $tenant, $entityType, $entityId, $actorId, $payload, null, $key);
        } catch (\Throwable $e) {
            // a duplicate key is the normal answer to "already announced"; anything else is logged
            if (! str_contains(strtolower($e->getMessage()), 'unique') && ! str_contains(strtolower($e->getMessage()), 'duplicate')) {
                Log::warning('course outcome event not recorded', ['type' => $type, 'error' => $e->getMessage()]);
            }
        }
    }

    /** @param list<int|string> $ids */
    private function competencyNames(int $tenant, array $ids): string
    {
        if ($ids === []) {
            return '';
        }

        return DB::table('competency')->where('sub_institute_id', $tenant)->whereIn('id', $ids)->orderBy('name')->pluck('name')->implode(', ');
    }
}
