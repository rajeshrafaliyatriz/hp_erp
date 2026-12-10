<?php

namespace App\Services\Lms;

use App\Services\Competency\EvidenceSchema;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * THE ONE COMPLETION DOOR (S1, owner decisions D2, D3 and D7, 9 Dec 2026; register LMS-003, 004, 035, 036, 045, 054).
 *
 * A learner's state on a course - not started / in progress / awaiting an assessment / completed - is COMPUTED, here, from the lessons they finished, the sessions that count (CourseCompletion)
 * and the course's assessment (CourseAssessmentGate), and it is WRITTEN to the enrolment and to the assignment only by this class, by the quiz-pass path (CourseOutcomeService) or by an
 * administrator's audited override. Nothing else may set `completed`. Before this there were five writers that did not know each other (lesson progress, "Mark as complete", the
 * certificate claim, the enrolment PUT and the assignment status call), and on live 35 of 60 assignments disagreed with the enrolment they belong to.
 *
 * WHAT syncLearner() DOES, in order:
 *
 *   no enrolment, or the course is not this organisation's .......... nothing is written (state `none`).
 *   enrolment already `completed` ...................................... never reopened here (a completed learner keeps the record); the assignment is made to agree.
 *   lessons and counted sessions not all done .......................... enrolled -> in-progress once something was done; the assignment gets the real percentage and
 *                                                                        `Not Started` / `In Progress`. Never `Completed`.
 *   all done, the course HAS a valid assessment (or the learner already holds a certificate)
 *                                                                        the learner is awaiting the assessment exactly as before. Nothing is completed here: the quiz pass
 *                                                                        completes it, through CourseOutcomeService, which also writes the history row and `completed_at`.
 *   all done, NO valid assessment (D3: a lessons-only course) ......... enrolment `completed` and `completed_at` set (`end_date` is the DEADLINE and is not touched, LMS-054),
 *                                                                        assignment `Completed` / 100, ONE history row, ONE `course.lessons_completed` event. NO certificate,
 *                                                                        NO competency evidence, NO rating proposal: those belong to a passed assessment. The "awaiting
 *                                                                        assessment" marker and the administrator's "Needs an assessment" alert still work exactly as before.
 *
 * IDEMPOTENT, and safe from any caller: the enrolment is completed by a conditional UPDATE (`status IN (enrolled, in-progress)`), and only the call that really changed the row writes the
 * history row and the event, so two learners' clicks, a replayed request or a session being marked twice record one completion.
 *
 * Every query carries the organisation of the caller's resolved identity (never a request field); a course or enrolment of another organisation changes nothing.
 */
final class CourseLifecycle
{
    public const EVENT_LESSONS_COMPLETED = 'course.lessons_completed';

    public const SOURCE_LESSONS_ONLY = 'lessons_only';

    public const SOURCE_ASSESSMENT = 'assessment';

    public const SOURCE_OVERRIDE = 'override';

    public const HISTORY_TABLE = 'lms_course_completion_history';

    public const STATE_NONE = 'none';

    public const STATE_NOT_STARTED = 'not_started';

    public const STATE_IN_PROGRESS = 'in_progress';

    public const STATE_AWAITING = 'awaiting_assessment';

    public const STATE_COMPLETED = 'completed';

    /** A learner who finished a course and already holds its certificate (issued under an older rule): nothing to write. */
    public const STATE_CERTIFIED = 'certified';

    public function __construct(
        private readonly CourseCompletion $completion,
        private readonly CourseAssessmentGate $gate,
        private readonly EventRecorder $events,
    ) {
    }

    /**
     * Recompute one learner's state on one course and write what follows from it.
     *
     * @param  ?int  $actorId  who caused the recomputation, for the event (null = the system)
     * @return array{state:string, completed:bool, completed_now:bool, awaiting_assessment:bool, assessment_valid:bool, source:?string, enrolment_id:?int, awaiting_since:?string, percent:int, figures:array<string,int>}
     */
    public function syncLearner(int $tenant, int $userId, int $courseId, ?int $actorId = null): array
    {
        $out = $this->blank();

        $course = DB::table('sub_std_map')->where('id', $courseId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->first(['id']);
        if (! $course) {
            return $out;
        }

        $enrolment = $this->enrolmentOf($tenant, $userId, $courseId);
        if (! $enrolment) {
            return $out;
        }

        $figures = $this->completion->figures($userId, $courseId, $tenant);
        $complete = $this->completion->isComplete($figures);
        $percent = $figures['total'] > 0 ? (int) round(min($figures['done'], $figures['total']) / $figures['total'] * 100) : 0;

        $out['enrolment_id'] = (int) $enrolment->id;
        $out['figures'] = $figures;
        $out['percent'] = $percent;

        // a completed learner is never reopened here; their assignment is made to agree with the enrolment
        if ($enrolment->status === 'completed') {
            $this->mirrorAssignment($tenant, $userId, $courseId, ['status' => 'Completed']);

            return ['state' => self::STATE_COMPLETED, 'completed' => true] + $this->assessmentFlags($tenant, $userId, $courseId, $complete) + $out;
        }

        if (! $complete) {
            $started = $figures['done'] > 0 || $enrolment->status === 'in-progress' || $this->openedALesson($userId, $courseId);
            if ($started && $enrolment->status === 'enrolled') {
                DB::table('lms_course_enroll')->where('id', $enrolment->id)->where('status', 'enrolled')->update(['status' => 'in-progress', 'updated_at' => now()]);
            }
            $this->mirrorAssignment($tenant, $userId, $courseId, ['progress' => $percent, 'status' => $started ? 'In Progress' : 'Not Started']);

            return ['state' => $started ? self::STATE_IN_PROGRESS : self::STATE_NOT_STARTED] + $out;
        }

        // every lesson and every counted session is done from here on
        $certified = $this->gate->holdsCertificate($tenant, $userId, $courseId);
        $assessment = $this->gate->assess($tenant, $courseId);
        $out['assessment_valid'] = (bool) $assessment['valid'];

        // S2 (course versions): a learner a NEWER VERSION of the course re-opened has now done everything again and has passed the assessment. For these two states (a certificate is held, or
        // a valid assessment waits) nothing below would write the completion, so CourseVersions settles it. It only ever touches an enrolment it re-opened.
        if (($certified || $assessment['valid']) && app(CourseVersions::class)->settleReopened($tenant, $userId, $courseId, $actorId)) {
            return ['state' => self::STATE_COMPLETED, 'completed' => true, 'completed_now' => true, 'source' => self::SOURCE_ASSESSMENT] + $out;
        }

        if ($certified) {
            // issued under the old rule (courses 89 and 207 on live): there is nothing for this door to add or to undo
            return ['state' => self::STATE_CERTIFIED] + $out;
        }

        if ($assessment['valid']) {
            // the quiz decides: waiting for it is "In Progress" on the assignment, never "Completed"
            if ($enrolment->status === 'enrolled') {
                DB::table('lms_course_enroll')->where('id', $enrolment->id)->where('status', 'enrolled')->update(['status' => 'in-progress', 'updated_at' => now()]);
            }
            $this->mirrorAssignment($tenant, $userId, $courseId, ['progress' => $percent, 'status' => 'In Progress']);

            return ['state' => self::STATE_AWAITING, 'awaiting_since' => $this->gate->awaitingSince($tenant, $userId, $courseId)] + $out;
        }

        // ---- D3: a lessons-only course completes at 100% of its lessons (and counted sessions). No certificate, no evidence, no rating.
        $marker = $this->gate->syncLearner($tenant, $userId, $courseId, $figures);   // the "awaiting assessment" marker and the administrator's alert, as before
        $out['awaiting_assessment'] = true;
        $out['awaiting_since'] = $marker['since'] ?? null;

        $completedNow = $this->completeLessonsOnly($tenant, $userId, $courseId, $enrolment);
        $out['completed_now'] = $completedNow;
        $out['source'] = self::SOURCE_LESSONS_ONLY;

        if ($completedNow) {
            $this->announceLessonsCompleted($tenant, $userId, $courseId, (int) $enrolment->id, $figures, $actorId);
        }

        return ['state' => self::STATE_COMPLETED, 'completed' => true] + $out;
    }

    /**
     * syncLearner() for a caller that must never fail because of it (a learner saving progress, an administrator marking attendance): a failure is logged and answered as `none`, plus
     * `error` => true. The change that triggered the sync has already happened and is not undone.
     */
    public function syncLearnerQuietly(int $tenant, int $userId, int $courseId, ?int $actorId = null): array
    {
        try {
            return $this->syncLearner($tenant, $userId, $courseId, $actorId);
        } catch (\Throwable $e) {
            Log::warning('course lifecycle not synced', ['course_id' => $courseId, 'user_id' => $userId, 'error' => $e->getMessage()]);
            report($e);

            return $this->blank() + ['error' => true];
        }
    }

    /**
     * An administrator or HR set an enrolment to `completed` by hand (audited elsewhere, with a reason). The enrolment row is the caller's; this adds what the override owes the record:
     * `completed_at` (when it was empty) and ONE history row, source `override`. Nothing when the enrolment was already completed before this call.
     */
    public function recordOverride(int $tenant, int $userId, int $courseId, ?string $fromStatus = null, ?int $enrolmentId = null): void
    {
        if ($fromStatus === 'completed') {
            return;
        }

        $now = now();
        $this->stampCompletedAt($tenant, $userId, $courseId, $enrolmentId, $now);
        $this->appendHistory($tenant, $userId, $courseId, self::SOURCE_OVERRIDE, null, $now);
    }

    /**
     * Stamp `completed_at` on the learner's enrolment, once: a row that has one keeps it (the first completion is the fact). Does nothing on a database without the column.
     */
    public function stampCompletedAt(int $tenant, int $userId, int $courseId, ?int $enrolmentId, $when): void
    {
        if (! EvidenceSchema::hasColumn('lms_course_enroll', 'completed_at')) {
            return;
        }

        DB::table('lms_course_enroll')
            ->when($enrolmentId, fn ($q) => $q->where('id', $enrolmentId), fn ($q) => $q->where('user_id', $userId)->where('course_id', $courseId))
            ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id'))
            ->whereNull('deleted_at')
            ->whereNull('completed_at')
            ->update(['completed_at' => $when]);
    }

    /**
     * Append one row to the completion ledger. Returns whether a row was written (false: no ledger table yet, or the same fact is already there).
     *
     * A `lessons_only` and an `override` row are written once per transition by their callers; an `assessment` row is deduplicated here on (person, course, certificate), because the
     * outcome path can run twice for the same attempt.
     */
    public function appendHistory(int $tenant, int $userId, int $courseId, string $source, ?int $certificateId, $completedAt, ?int $courseVersion = null): bool
    {
        if (! EvidenceSchema::hasTable(self::HISTORY_TABLE)) {
            return false;
        }

        // S2: a completion that does not name its version happened on the course's CURRENT version (null while course versions are not installed). Naming it before the duplicate check below
        // keeps "the same completion twice is one row" true, and a completion on a newer version is a new row.
        $fresh = $courseVersion === null;
        $courseVersion ??= app(CourseVersions::class)->installedVersionOf($tenant, $courseId);

        if ($source === self::SOURCE_ASSESSMENT) {
            $duplicate = DB::table(self::HISTORY_TABLE)
                ->where('sub_institute_id', $tenant)->where('user_id', $userId)->where('course_id', $courseId)->where('source', $source)
                ->when($certificateId === null, fn ($q) => $q->whereNull('certificate_id'), fn ($q) => $q->where('certificate_id', $certificateId))
                ->when($courseVersion === null, fn ($q) => $q->whereNull('course_version'), fn ($q) => $q->where('course_version', $courseVersion))
                ->exists();
            if ($duplicate) {
                return false;
            }
        }

        DB::table(self::HISTORY_TABLE)->insert([
            'sub_institute_id' => $tenant,
            'user_id' => $userId,
            'course_id' => $courseId,
            'course_version' => $courseVersion,
            'completed_at' => $completedAt,
            'source' => $source,
            'certificate_id' => $certificateId,
            'created_at' => now(),
        ]);

        // S2: a fresh completion also stamps the enrolment's `completed_version` and the certificate with the version it was earned on
        if ($fresh) {
            app(CourseVersions::class)->stampCompletion($tenant, $userId, $courseId, $certificateId);
        }

        return true;
    }

    // ------------------------------------------------------------------ private

    /** @return array{state:string, completed:bool, completed_now:bool, awaiting_assessment:bool, assessment_valid:bool, source:?string, enrolment_id:?int, awaiting_since:?string, percent:int, figures:array<string,int>} */
    private function blank(): array
    {
        return [
            'state' => self::STATE_NONE, 'completed' => false, 'completed_now' => false, 'awaiting_assessment' => false, 'assessment_valid' => false, 'source' => null,
            'enrolment_id' => null, 'awaiting_since' => null, 'percent' => 0,
            'figures' => ['total' => 0, 'done' => 0, 'content_total' => 0, 'content_done' => 0, 'session_total' => 0, 'session_done' => 0],
        ];
    }

    /** The learner's newest live enrolment on the course in this organisation (a request still waiting for approval, or a withdrawn one, is not a course to learn). */
    private function enrolmentOf(int $tenant, int $userId, int $courseId): ?object
    {
        return DB::table('lms_course_enroll')
            ->where('user_id', $userId)
            ->where('course_id', $courseId)
            ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id'))
            ->whereIn('status', ['enrolled', 'in-progress', 'completed'])
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->first();
    }

    /** Has the learner opened (not necessarily finished) a live lesson of this course? Opening a lesson has always meant "in progress". */
    private function openedALesson(int $userId, int $courseId): bool
    {
        return DB::table('lms_content_progress as p')
            ->join('content_master as c', 'c.id', '=', 'p.content_id')
            ->where('p.user_id', $userId)->where('p.course_id', $courseId)->where('c.subject_id', $courseId)->whereNull('c.deleted_at')
            ->whereIn('p.status', ['in-progress', 'completed'])->whereNull('p.deleted_at')
            ->exists();
    }

    /** The learner's assignment(s) for the course, in this organisation. Only the sync (or an audited override) writes these. */
    private function mirrorAssignment(int $tenant, int $userId, int $courseId, array $values): void
    {
        DB::table('lms_assignments')
            ->where('user_id', $userId)
            ->where('course_id', $courseId)
            ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id'))
            ->whereNull('deleted_at')
            // only a row that actually differs is written, so a sync that finds nothing to do leaves `updated_at` (and everything else) exactly as it was
            ->where(function ($q) use ($values) {
                foreach ($values as $column => $value) {
                    $q->orWhereNull($column)->orWhere($column, '!=', $value);
                }
            })
            ->update($values + ['updated_at' => now()]);
    }

    /**
     * Flags for a learner whose enrolment was already completed: is this the "no certificate until there is an assessment" case the player explains?
     *
     * @return array{awaiting_assessment:bool, assessment_valid:bool, awaiting_since:?string}
     */
    private function assessmentFlags(int $tenant, int $userId, int $courseId, bool $complete): array
    {
        $valid = (bool) $this->gate->assess($tenant, $courseId)['valid'];
        $awaiting = $complete && ! $valid && ! $this->gate->holdsCertificate($tenant, $userId, $courseId);

        return ['awaiting_assessment' => $awaiting, 'assessment_valid' => $valid, 'awaiting_since' => $awaiting ? $this->gate->awaitingSince($tenant, $userId, $courseId) : null];
    }

    /** Complete the enrolment of a lessons-only course. True only for the call that actually changed the row. */
    private function completeLessonsOnly(int $tenant, int $userId, int $courseId, object $enrolment): bool
    {
        $now = now();
        $changed = false;

        DB::transaction(function () use ($tenant, $userId, $courseId, $enrolment, $now, &$changed) {
            $set = ['status' => 'completed', 'updated_at' => $now];
            if (EvidenceSchema::hasColumn('lms_course_enroll', 'completed_at')) {
                $set['completed_at'] = $now;
            }

            // the conditional UPDATE is the lock: of two callers racing, one changes the row and writes the history
            $changed = DB::table('lms_course_enroll')->where('id', $enrolment->id)->whereIn('status', ['enrolled', 'in-progress'])->update($set) === 1;
            if (! $changed) {
                return;
            }

            $this->mirrorAssignment($tenant, $userId, $courseId, ['status' => 'Completed', 'progress' => 100]);
            $this->appendHistory($tenant, $userId, $courseId, self::SOURCE_LESSONS_ONLY, null, $now);
        });

        return $changed;
    }

    /**
     * ONE `course.lessons_completed` per enrolment, after the commit (the completion is the fact; a store that is down never undoes it). A repeat meets the store's unique idempotency key.
     * The catalogue gives it no certificate, evidence or rating reactor: only the audit trail and the badge.
     */
    private function announceLessonsCompleted(int $tenant, int $userId, int $courseId, int $enrolmentId, array $figures, ?int $actorId): void
    {
        try {
            $this->events->record(
                self::EVENT_LESSONS_COMPLETED,
                $tenant,
                'enrolment',
                $enrolmentId,
                $actorId,
                [
                    'enrollment_id' => $enrolmentId,
                    'user_id' => $userId,
                    'course_id' => $courseId,
                    'total_content' => $figures['content_total'],
                    'completed_content' => $figures['content_done'],
                    'total_sessions' => $figures['session_total'],
                    'attended_sessions' => $figures['session_done'],
                    'source' => self::SOURCE_LESSONS_ONLY,
                ],
                null,
                self::EVENT_LESSONS_COMPLETED . ':' . $enrolmentId
            );
        } catch (\Throwable $e) {
            $m = strtolower($e->getMessage());
            if (! str_contains($m, 'unique') && ! str_contains($m, 'duplicate')) {
                Log::warning('course.lessons_completed not recorded', ['enrolment_id' => $enrolmentId, 'error' => $e->getMessage()]);
            }
        }
    }
}
