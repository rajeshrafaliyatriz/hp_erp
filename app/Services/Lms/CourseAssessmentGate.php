<?php

namespace App\Services\Lms;

use App\Services\Competency\EvidenceSchema;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * "DOES THIS COURSE HAVE A VALID ASSESSMENT?" - AND WHAT A LEARNER WHO FINISHED IT IS WAITING FOR (Track EV-A, 7 Dec 2026; docs: tracks/2026-12-05/AB-evidence/EVIDENCE-ARCHITECTURE.md
 * sections 2.5 "valid assessment", 3.2 and 4; lead decision 4: a paper with no pass mark is NOT a valid assessment).
 *
 * Before this, a course with no quiz certified on lesson completion alone (LmsLearningController::quizGate answered "passed" when no paper existed). A certificate said only that somebody
 * had opened every file. This class is the single answer to "may this course certify anyone, and against what?":
 *
 *   A VALID ASSESSMENT is a question paper that (1) is not deleted, (2) belongs to the SAME organisation as the course - 67 papers on dev and live sit on another organisation's course,
 *   (3) is visible (show_hide = 1), (4) holds at least one live question and (5) has an explicit pass mark in lms_course_settings.passing_score (1 to 100; NULL or 0 is no pass mark).
 *
 * The paper it judges is the one the learner is served: the newest not-deleted paper of THIS organisation for the course (the same query QuizScoringService::paperForCourse answers).
 *
 * WHAT THE LEARNER SEES. A learner who has finished every lesson and session of a course with no valid assessment is "awaiting assessment": progress kept, no certificate, no evidence, no
 * level. That is recorded in lms_course_enroll.awaiting_assessment_since (migration draft 091700) - a MARKER, never the truth: the truth is recomputed here from the lessons, the paper and
 * the attempts. A learner who already holds a certificate for the course (issued under the old rule - courses 89 and 207 on live) is left alone and is never marked.
 *
 * WHAT THIS CLASS DOES NOT DO: it raises no alert and sends no notice (the alert table, the Capability Gap Inbox tab and the "assessment ready" notice are the next track's); it never
 * writes anything but that one marker; and it never throws on a database that has not been migrated (the marker is simply not written).
 */
final class CourseAssessmentGate
{
    public const NO_COURSE = 'no_course';
    public const NO_PAPER = 'no_paper';
    public const NO_QUESTIONS = 'no_questions';
    public const HIDDEN = 'hidden';
    public const NO_PASS_MARK = 'no_pass_mark';
    public const OTHER_ORGANISATION = 'other_organisation';

    /** The sentence a learner reads while waiting (the date is added when it is known). */
    public const AWAITING = 'The assessment for this course is not ready yet; we will tell you when it is. Your progress is saved.';

    /**
     * The paper this course's learners are served: newest not-deleted paper of THIS organisation.
     */
    public function paperFor(int $tenant, int $courseId): ?object
    {
        return DB::table('question_paper')
            ->where('subject_id', $courseId)
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Is the course's assessment valid, and if not, why not?
     *
     * @return array{valid:bool, reason:?string, paper_id:?int, pass_mark:?int, questions:int}
     */
    public function assess(int $tenant, int $courseId): array
    {
        $no = fn (string $reason, ?int $paperId = null, ?int $passMark = null, int $questions = 0) => ['valid' => false, 'reason' => $reason, 'paper_id' => $paperId, 'pass_mark' => $passMark, 'questions' => $questions];

        $course = DB::table('sub_std_map')->where('id', $courseId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->first(['id']);
        if (! $course) {
            return $no(self::NO_COURSE);
        }

        $paper = $this->paperFor($tenant, $courseId);
        if (! $paper) {
            $elsewhere = DB::table('question_paper')->where('subject_id', $courseId)->where('sub_institute_id', '!=', $tenant)->whereNull('deleted_at')->exists();

            return $no($elsewhere ? self::OTHER_ORGANISATION : self::NO_PAPER);
        }

        $passMark = DB::table('lms_course_settings')->where('course_id', $courseId)->value('passing_score');
        $passMark = $passMark !== null && (int) $passMark > 0 ? (int) $passMark : null;

        if ((int) $paper->show_hide !== 1) {
            return $no(self::HIDDEN, (int) $paper->id, $passMark);
        }

        $ids = collect(explode(',', (string) $paper->question_ids))->map(fn ($id) => (int) trim($id))->filter()->unique()->values()->all();
        // the organisation is on the questions too: a paper can list only its own organisation's questions (0 papers list another's on dev or live, measured 7 Dec)
        $live = $ids === [] ? 0 : DB::table('lms_question_master')->whereIn('id', $ids)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->count();
        if ($live < 1) {
            return $no(self::NO_QUESTIONS, (int) $paper->id, $passMark);
        }

        if ($passMark === null) {
            return $no(self::NO_PASS_MARK, (int) $paper->id, null, $live);
        }

        return ['valid' => true, 'reason' => null, 'paper_id' => (int) $paper->id, 'pass_mark' => $passMark, 'questions' => $live];
    }

    /**
     * Has this learner passed this paper? A pass counts only when it is final (no answer still awaiting marking).
     *
     * @return array{passed:bool, has_attempt:bool, reason:?string, best_percent:?float, attempt_id:?int}
     */
    public function attemptState(int $tenant, int $userId, int $paperId): array
    {
        $attempts = DB::table('lms_quiz_attempt')
            ->where('user_id', $userId)
            ->where('paper_id', $paperId)
            ->where('sub_institute_id', $tenant)
            ->where('status', 'submitted')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get(['id', 'percent', 'passed', 'awaiting_review']);

        $best = $attempts->max('percent');
        $best = $best !== null ? (float) $best : null;
        $final = $attempts->first(fn ($a) => (bool) $a->passed && (int) $a->awaiting_review === 0);

        if ($final) {
            return ['passed' => true, 'has_attempt' => true, 'reason' => null, 'best_percent' => $best, 'attempt_id' => (int) $final->id];
        }

        if ($attempts->isEmpty()) {
            $reason = 'Take the course quiz before claiming the certificate.';
        } elseif ($attempts->contains(fn ($a) => (bool) $a->passed)) {
            $reason = 'Some of your answers are still awaiting marking. The certificate will be available once they are marked.';
        } else {
            $reason = 'You have not passed the course quiz yet.';
        }

        return ['passed' => false, 'has_attempt' => $attempts->isNotEmpty(), 'reason' => $reason, 'best_percent' => $best, 'attempt_id' => null];
    }

    /** The sentence for a learner who has finished and is waiting; $since is the day they finished, when known. */
    public function awaitingSentence(?string $since = null): string
    {
        $when = $since ? date('j M', (int) strtotime($since)) : null;

        return ($when ? "You have finished the lessons on {$when}. " : 'You have finished the lessons. ') . self::AWAITING;
    }

    /** Does this learner already hold a certificate for the course (issued under the old rule or the new)? */
    public function holdsCertificate(int $tenant, int $userId, int $courseId): bool
    {
        return DB::table('lms_certificates')
            ->where('user_id', $userId)
            ->where('course_id', $courseId)
            ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id'))
            ->whereNull('deleted_at')
            ->exists();
    }

    /** The day this learner was marked awaiting, or null. */
    public function awaitingSince(int $tenant, int $userId, int $courseId): ?string
    {
        if (! EvidenceSchema::hasColumn('lms_course_enroll', 'awaiting_assessment_since')) {
            return null;
        }

        $since = DB::table('lms_course_enroll')
            ->where('user_id', $userId)
            ->where('course_id', $courseId)
            ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id'))
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->value('awaiting_assessment_since');

        return $since ? (string) $since : null;
    }

    /**
     * Record that this learner has finished a course that has no valid assessment (and only that). Sets the marker once, to the day they finished; leaves it when the assessment is valid
     * (the next track needs the list of people to tell). Never touches progress, status, certificates, evidence or levels.
     *
     * @param  array{total:int, done:int}|null  $figures  the learner's completion, when the caller already holds it
     * @return array{state:string, since:?string, reason:?string}  state: certified | in_progress | ready | awaiting
     */
    public function syncLearner(int $tenant, int $userId, int $courseId, ?array $figures = null): array
    {
        if ($this->holdsCertificate($tenant, $userId, $courseId)) {
            return ['state' => 'certified', 'since' => null, 'reason' => null];
        }

        $figures ??= (new CourseCompletion())->figures($userId, $courseId, $tenant);
        if (! (new CourseCompletion())->isComplete($figures)) {
            return ['state' => 'in_progress', 'since' => null, 'reason' => null];
        }

        $assessment = $this->assess($tenant, $courseId);
        if ($assessment['valid']) {
            return ['state' => 'ready', 'since' => $this->awaitingSince($tenant, $userId, $courseId), 'reason' => null];
        }

        $marked = $this->markAwaiting($tenant, $userId, $courseId);
        $since = $marked['since'];

        // Track EV-B: the moment a learner is first counted as waiting, the course's alert counts them (and is raised, if nobody has looked at this course yet). A real transition,
        // so it is the one place a learner's finishing reaches the alert; never allowed to cost the learner anything.
        if ($marked['newly']) {
            $this->syncQuietly($tenant, $courseId);
        }

        return ['state' => 'awaiting', 'since' => $since, 'reason' => $assessment['reason']];
    }

    /**
     * Mark one learner as waiting on a course that has no valid assessment, ONCE, with the day they finished. Never touches progress, status, certificates, evidence or levels, and writes
     * nothing on a database that has not been migrated.
     *
     * @return array{since:?string, newly:bool}
     */
    public function markAwaiting(int $tenant, int $userId, int $courseId): array
    {
        $since = $this->awaitingSince($tenant, $userId, $courseId);
        if ($since !== null || ! EvidenceSchema::hasColumn('lms_course_enroll', 'awaiting_assessment_since')) {
            return ['since' => $since, 'newly' => false];
        }

        $finished = DB::table('lms_content_progress')->where('user_id', $userId)->where('course_id', $courseId)->where('status', 'completed')->whereNull('deleted_at')->max('completed_at');
        $since = $finished ? (string) $finished : now()->toDateTimeString();

        $latest = DB::table('lms_course_enroll')
            ->where('user_id', $userId)->where('course_id', $courseId)
            ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id'))
            ->whereNull('deleted_at')->orderByDesc('id')->value('id');

        $written = $latest ? DB::table('lms_course_enroll')->where('id', $latest)->whereNull('awaiting_assessment_since')->update(['awaiting_assessment_since' => $since]) : 0;

        return ['since' => $since, 'newly' => $written > 0];
    }

    /**
     * Look at one course and make its alert say the truth (Track EV-B; CourseAlerts has the rules): raise, bump, reopen, resolve or close it, notify once on a real transition, and tell
     * the waiting learners once when an assessment became valid. Called when a course is created, changed, activated or removed, when an assessment or one of its questions changes, when a
     * learner finishes the lessons, and by the daily sweep.
     *
     * @param  array{notify?:string, mark_learners?:bool, dry_run?:bool}  $options
     * @return array{outcome:string, alert_id:?int, reason:?string, waiting:int, would_mark:int, lessons:int, missing_notice:bool, ready_notified:int, ready_pending:int}
     */
    public function sync(int $tenant, int $courseId, ?int $actorId = null, array $options = []): array
    {
        return (new CourseAlerts($this, app(EventRecorder::class)))->sync($tenant, $courseId, $actorId, $options);
    }

    /**
     * sync() for a caller that must never fail because of it (a controller saving a course, a learner saving progress): a failure is logged and answered as `error`.
     *
     * @param  array{notify?:string, mark_learners?:bool, dry_run?:bool}  $options
     * @return array{outcome:string}
     */
    public function syncQuietly(int $tenant, int $courseId, ?int $actorId = null, array $options = []): array
    {
        try {
            return $this->sync($tenant, $courseId, $actorId, $options);
        } catch (\Throwable $e) {
            Log::warning('course assessment alert not synced', ['course_id' => $courseId, 'error' => $e->getMessage()]);

            return ['outcome' => 'error'];
        }
    }

    /** The learner passed: they are no longer waiting. */
    public function clearAwaiting(int $tenant, int $userId, int $courseId): void
    {
        if (! EvidenceSchema::hasColumn('lms_course_enroll', 'awaiting_assessment_since')) {
            return;
        }

        DB::table('lms_course_enroll')
            ->where('user_id', $userId)
            ->where('course_id', $courseId)
            ->where(fn ($q) => $q->where('sub_institute_id', $tenant)->orWhereNull('sub_institute_id'))
            ->whereNotNull('awaiting_assessment_since')
            ->update(['awaiting_assessment_since' => null]);
    }

    /** How many lessons the course has (a shell course with none is never alerted or marked). */
    public function lessonCount(int $courseId): int
    {
        return DB::table('content_master')->where('subject_id', $courseId)->whereNull('deleted_at')->count();
    }
}
