<?php

namespace App\Services\Talent;

use App\Domain\EmployeeRecord\RecordSchema;
use App\Http\Controllers\talent\talent_jobapplicationcontroller;
use App\Models\talent\talent_jobapplication;
use App\Services\Competency\AssessmentScoringService;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The candidate's side of assessment: invite, sit, mark, shortlist.
 *
 * ── WHY THIS IS A SERVICE AND NOT CONTROLLER CODE ───────────────────────────
 *
 * Three callers reach this decision from different directions: HR dragging a
 * card to Assessment, the candidate pressing Submit on a link with no login,
 * and HR re-marking by hand afterwards. Each one must end with the SAME rule
 * deciding the same way. The audit found the cost of not doing this - four
 * writers of employee rows had drifted apart, which is why EmployeeFactory
 * exists. This is the same shape, applied before the drift happens.
 *
 * ── THE RULE, IN ONE PLACE ──────────────────────────────────────────────────
 *
 * TWO WORLDS, ONE METHOD (Talent interviewer programme, wave 2, 26 Dec 2026). RoundSchema says which one a host is in; a sitting says which rule it was made under.
 *
 *   A SITTING WITH A TEST NUMBER (`round_no`, made after 2027_02_04_100000): the rule is the sitting's own FROZEN pass mark in percent, written at the invitation. The candidate's marks are
 *   compared with it UNROUNDED (score / max * 100 >= pass_percent; the stored two-decimal percent is for showing). A template edited afterwards never moves it. A pass is followed by
 *   afterDecision(): a CLEAR pass (5 points over the bar, no AI-marked answer, the test's "move on automatically" switch on) invites the next test, or after the last test records the
 *   shortlist decision "Move to interview" BY RULE; everything else waits for a person. A fail changes nothing. NOBODY IS EVER REJECTED BY THIS CLASS.
 *
 *   A SITTING WITHOUT ONE (every sitting made before that file, and every sitting on a host that has not run it): exactly what it always was. HR sets `total_marks` and
 *   `qualification_marks` on the blueprint, DeepSeek gives each question a `max_score` that sums to the total, and the awarded marks are compared against `qualification_marks` - MARKS, not
 *   percent. At or above the mark the application moves to 'Interview Scheduled'; below it, it stays in 'Assessment' and waits for a person. A failing score never rejects anybody automatically.
 *
 * ── WHAT THIS DELIBERATELY DOES NOT DO ──────────────────────────────────────
 *
 * It never writes a competency rating. A candidate is not an employee, their
 * user id is not a tbluser id, and `competency_kasba_rating` has no foreign
 * key - so an id collision would silently overwrite a real employee's
 * proficiency. AssessmentScoringService::approve() and feedReviewCycles()
 * refuse a non-employee subject; this service is the reason those gates exist.
 *
 * ── THE ENGINE KEY ──────────────────────────────────────────────────────────
 *
 * The engine's attempt and response rows (competency_assessment_attempt / _response, subject `candidate`) belong to a person key. A sitting with a test number uses its OWN id (engineKey()):
 * the paper is shared by every candidate of the test, and a retake is another sitting, so neither can ever meet another's answers. An older sitting keeps the candidate's number.
 */
class CandidateAssessmentService
{
    /** How long a candidate has to sit the test before the link stops working (a test of a plan says its own `valid_days`). */
    public const TTL_DAYS = 7;

    /** How far over the bar a pass must be before the rule moves a candidate on by itself, in percentage points. A pass inside it waits for a person. */
    public const AUTO_MARGIN_POINTS = 5.0;

    public const STATUS_INVITED = 'invited';
    public const STATUS_STARTED = 'started';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_GRADED = 'graded';

    /** What mint() refuses with when the test was already sat and the caller did not ask for a retake. */
    public const ALREADY_SAT = 'This candidate has already sat this test. Choose Retake to let them sit it again.';

    public function __construct(
        private AssessmentScoringService $scoring,
        private EventRecorder $events,
    ) {
    }

    // ── who the answers belong to ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * THE PERSON KEY the engine rows of this sitting are stored under: the sitting's own id when it has a test number, otherwise (an older sitting) the candidate's number, else the
     * application's, exactly as it has always been. The ONE place that decides it: the candidate's page, the marking, the roll-up, the pack and HR's screen all come here (or read the key off the
     * attempt this produced).
     */
    public static function engineKey(object $sitting): int
    {
        if (! empty($sitting->round_no ?? null)) {
            return (int) $sitting->id;
        }

        return (int) ($sitting->candidate_id ?: $sitting->application_id);
    }

    // ── the sittings of an application ──────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The CURRENT sitting of an application at one test: the newest attempt that was not replaced by a retake. A sitting made before test numbers existed counts as test 1. Null when none.
     * On a host without the migration this is the application's one sitting (the old rule).
     */
    public function currentSitting(int $applicationId, int $tenantId, int $roundNo = 1): ?object
    {
        foreach ($this->currentSittings($applicationId, $tenantId) as $sitting) {
            if (max(1, (int) ($sitting->round_no ?? 1)) === $roundNo) {
                return $sitting;
            }
        }

        return null;
    }

    /**
     * Every CURRENT sitting of an application, one per test, in test order: not deleted and not replaced by a retake. This is what the candidate's tracking page, the results list and the
     * pack read, so a retake never shows two rows for one test.
     *
     * @return list<object>
     */
    public function currentSittings(int $applicationId, int $tenantId): array
    {
        $query = DB::table(RoundSchema::SITTINGS)
            ->where('application_id', $applicationId)->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at');

        $rounds = RoundSchema::sittings();

        if ($rounds) {
            $query->whereNull('superseded_at');
        }

        $byRound = [];
        foreach ($query->orderBy('id')->get() as $sitting) {
            $round = $rounds ? max(1, (int) ($sitting->round_no ?? 1)) : 1;
            $held = $byRound[$round] ?? null;

            // the newest attempt of a test wins (a legacy row, attempt 1, loses to a retake)
            if ($held === null || [(int) ($sitting->attempt_no ?? 1), (int) $sitting->id] > [(int) ($held->attempt_no ?? 1), (int) $held->id]) {
                $byRound[$round] = $sitting;
            }
        }

        ksort($byRound);

        return array_values($byRound);
    }

    // ── invite ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Mint an invitation for one application. Returns the RAW token - the only moment it exists readable.
     *
     * ON A HOST WITHOUT ROUNDS (or with no template to say which test this is) a re-invitation overwrites the hash, so a previous link stops working immediately, and it STARTS THE SITTING OVER:
     * nothing of the old one stays on the row (the old rule, kept as it was).
     *
     * ON A HOST WITH ROUNDS the template says which test this is and a sitting is one attempt at it:
     *   - none yet                              a new sitting, attempt 1, with the rule FROZEN on it (pass mark in percent, weight, time limit) and its own order of the questions;
     *   - invited or started (a RESEND)         a new link on the SAME row: progress, paper, order and deadline are kept, the old link stops working;
     *   - submitted or graded, `retake`         the old row is marked superseded (its link is dead, its answers and result stay as the record) and a new row with the next attempt number is made;
     *   - submitted or graded, no `retake`      refused (a DomainException saying so): a re-invitation never erases a result.
     * A test never touches another test's sitting.
     *
     * @param  array{retake?: bool, question_order?: list<int>|null}  $round  only read on a host with rounds
     * @return array{token:string, expires_at:\Illuminate\Support\Carbon, id:int, mode?:string, round_no?:int, attempt_no?:int}
     *
     * @throws \DomainException a finished test, no retake asked for (ALREADY_SAT)
     */
    public function mint(int $applicationId, int $testId, ?int $blueprintId, int $tenantId, ?int $actorId, ?int $candidateId, ?string $strategy = null, array $round = []): array
    {
        $blueprint = $this->roundBlueprint($blueprintId, $tenantId);

        if ($blueprint !== null) {
            return $this->mintRound($blueprint, $applicationId, $testId, $tenantId, $actorId, $candidateId, $strategy, $round);
        }

        $token = Str::random(64);
        $expiresAt = now()->addDays(self::TTL_DAYS);

        $shared = [
            'token_hash'       => hash('sha256', $token),
            'token_expires_at' => $expiresAt,
            // Cleared on re-invite: the new link must be usable even if the old
            // one had been opened. Without this a re-invite mints a token that
            // resolve() immediately rejects as used.
            'token_used_at'    => null,
            'blueprint_id'     => $blueprintId,
            'test_id'          => $testId,
            'status'           => self::STATUS_INVITED,
            'invited_at'       => now(),
            'updated_by'       => $actorId,
            'updated_at'       => now(),
        ];

        // How THIS paper was written ('competency' | 'catalogue'), decided at invite time and kept on the sitting rather than the template: the role's competency map can change between
        // two invitations. A host that has not run 2027_02_03_110000 has no column for it, and is left alone.
        $keepsStrategy = RecordSchema::hasColumn('talent_candidate_assessments', 'strategy');
        if ($keepsStrategy) {
            $shared['strategy'] = $strategy;
        }

        $query = DB::table('talent_candidate_assessments')
            ->where('application_id', $applicationId)
            ->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at');

        if (RoundSchema::sittings()) {
            $query->whereNull('superseded_at');
        }

        $existing = $query->first(['id']);

        if ($existing) {
            /*
             * A RE-INVITATION STARTS A NEW SITTING, so nothing of the old one may stay on the row.
             *
             * Only the link, the paper and the status were reset. The row kept the old attempt_id, so when the candidate opened the new paper openAttempt() handed back the OLD attempt
             * (an attempt on the old paper): their answers to the new questions were saved, and then the sitting was marked against the old paper's questions and the old answers. It also
             * kept the old score, percent, pass / fail and fit, so a candidate invited again read as "Qualified" before they had opened the new link. All of that is cleared with the link,
             * and the old per-competency rows go with it. The old attempt and its answers stay in the competency tables as the record of what was sat.
             */
            $reset = [
                'attempt_id'   => null,
                'score'        => null,
                'max_score'    => null,
                'percent'      => null,
                'qualified'    => null,
                'submitted_at' => null,
                'graded_at'    => null,
            ];
            if (RecordSchema::hasColumn('talent_candidate_assessments', 'fit_percent')) {
                $reset['fit_percent'] = null;
            }

            DB::transaction(function () use ($existing, $shared, $reset, $tenantId) {
                DB::table('talent_candidate_assessments')->where('id', $existing->id)->update($shared + $reset);

                if (CandidateCompetencyRollup::available()) {
                    DB::table(CandidateCompetencyRollup::TABLE)
                        ->where('candidate_assessment_id', $existing->id)->where('sub_institute_id', $tenantId)->delete();
                }
            });
            $id = (int) $existing->id;
        } else {
            $id = (int) DB::table('talent_candidate_assessments')->insertGetId($shared + [
                'sub_institute_id' => $tenantId,
                'application_id'   => $applicationId,
                'candidate_id'     => $candidateId,
                'created_by'       => $actorId,
                'created_at'       => now(),
            ]);
        }

        return ['token' => $token, 'expires_at' => $expiresAt, 'id' => $id];
    }

    /**
     * The template a test number comes from, or null: this host has no rounds, no template was named, or the template is not this organisation's (then the old rule applies).
     */
    private function roundBlueprint(?int $blueprintId, int $tenantId): ?object
    {
        if ($blueprintId === null || ! RoundSchema::available()) {
            return null;
        }

        return DB::table(RoundSchema::BLUEPRINTS)->where('id', $blueprintId)->where('sub_institute_id', $tenantId)->first() ?: null;
    }

    /** @return array{token:string, expires_at:\Illuminate\Support\Carbon, id:int, mode:string, round_no:int, attempt_no:int} */
    private function mintRound(object $blueprint, int $applicationId, int $testId, int $tenantId, ?int $actorId, ?int $candidateId, ?string $strategy, array $round): array
    {
        $roundNo = max(1, (int) ($blueprint->round_no ?? 1));
        $days = (int) ($blueprint->valid_days ?? 0) > 0 ? (int) $blueprint->valid_days : self::TTL_DAYS;
        $token = Str::random(64);
        $expiresAt = now()->addDays($days);
        $current = $this->currentSitting($applicationId, $tenantId, $roundNo);

        // A RESEND: a new link on the same row. Progress, paper, order and deadline stay; the old link stops working.
        if ($current !== null && in_array($current->status, [self::STATUS_INVITED, self::STATUS_STARTED], true)) {
            DB::table(RoundSchema::SITTINGS)->where('id', $current->id)->update([
                'token_hash'       => hash('sha256', $token),
                'token_expires_at' => $expiresAt,
                'token_used_at'    => null,
                'updated_by'       => $actorId,
                'updated_at'       => now(),
            ]);

            return ['token' => $token, 'expires_at' => $expiresAt, 'id' => (int) $current->id, 'mode' => 'resend', 'round_no' => $roundNo, 'attempt_no' => max(1, (int) ($current->attempt_no ?? 1))];
        }

        if ($current !== null && empty($round['retake'])) {
            throw new \DomainException(self::ALREADY_SAT);
        }

        // the next attempt number counts every row of this test, replaced and removed ones too: the key (organisation, application, test, attempt) holds them all
        $last = (int) DB::table(RoundSchema::SITTINGS)
            ->where('application_id', $applicationId)->where('sub_institute_id', $tenantId)
            ->where(fn ($q) => $q->where('round_no', $roundNo)->when($roundNo === 1, fn ($legacy) => $legacy->orWhereNull('round_no')))
            ->max('attempt_no');
        $attemptNo = $last + 1;

        $row = [
            'sub_institute_id'   => $tenantId,
            'application_id'     => $applicationId,
            'candidate_id'       => $candidateId,
            'blueprint_id'       => (int) $blueprint->id,
            'test_id'            => $testId,
            'token_hash'         => hash('sha256', $token),
            'token_expires_at'   => $expiresAt,
            'token_used_at'      => null,
            'status'             => self::STATUS_INVITED,
            'invited_at'         => now(),
            // THE RULE, FROZEN: what the candidate is held to is what the template said today, whatever it says tomorrow
            'round_no'           => $roundNo,
            'attempt_no'         => $attemptNo,
            'pass_percent'       => self::frozenPassPercent($blueprint),
            'weight'             => is_numeric($blueprint->weight ?? null) ? (float) $blueprint->weight : 1.0,
            'time_limit_minutes' => is_numeric($blueprint->time_limit_minutes ?? null) ? (int) $blueprint->time_limit_minutes : null,
            // the paper is the same for everybody, the order of its questions is this sitting's own
            'question_order'     => empty($round['question_order']) ? null : json_encode(array_values(array_map('intval', $round['question_order']))),
            'created_by'         => $actorId,
            'created_at'         => now(),
            'updated_by'         => $actorId,
            'updated_at'         => now(),
        ];

        if (RecordSchema::hasColumn('talent_candidate_assessments', 'strategy')) {
            $row['strategy'] = $strategy;
        }

        $id = DB::transaction(function () use ($current, $row) {
            if ($current !== null) {
                DB::table(RoundSchema::SITTINGS)->where('id', $current->id)->update(['superseded_at' => now(), 'updated_at' => now()]);
            }

            return (int) DB::table(RoundSchema::SITTINGS)->insertGetId($row);
        });

        return ['token' => $token, 'expires_at' => $expiresAt, 'id' => $id, 'mode' => $current !== null ? 'retake' : 'new', 'round_no' => $roundNo, 'attempt_no' => $attemptNo];
    }

    /**
     * THE PASS MARK IN PERCENT a template holds a candidate to: its own `pass_percent` when it has one, else the old pass mark in marks over the total marks (a template made before percents
     * existed), else null (nothing can be decided). Two decimals: the column the sitting freezes it into.
     */
    public static function frozenPassPercent(object $blueprint): ?float
    {
        if (is_numeric($blueprint->pass_percent ?? null)) {
            return round((float) $blueprint->pass_percent, 2);
        }

        $total = (float) ($blueprint->total_marks ?? 0);

        return ($total > 0 && is_numeric($blueprint->qualification_marks ?? null)) ? round((float) $blueprint->qualification_marks / $total * 100, 2) : null;
    }

    /**
     * The assessment a raw token opens, or null.
     *
     * Every failure returns null with the same shape - unknown, expired, used -
     * so a caller cannot tell them apart by probing. The reason is for a person
     * to read on the page, never for a machine to branch on. A sitting that a
     * retake replaced is "used": its link is as dead as a submitted one.
     *
     * @return array{row:?object, reason:?string}
     */
    public function resolve(string $token): array
    {
        if (strlen($token) !== 64) {
            return ['row' => null, 'reason' => 'not_found'];
        }

        $row = DB::table('talent_candidate_assessments')
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('deleted_at')
            ->first();

        if (!$row) {
            return ['row' => null, 'reason' => 'not_found'];
        }

        if ($row->token_used_at !== null || ! empty($row->superseded_at ?? null)) {
            return ['row' => null, 'reason' => 'used'];
        }

        if ($row->token_expires_at !== null && now()->greaterThan($row->token_expires_at)) {
            return ['row' => null, 'reason' => 'expired'];
        }

        return ['row' => $row, 'reason' => null];
    }

    // ── mark and decide ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Mark the sitting, record the result, and shortlist if it qualifies.
     *
     * ONE TRANSACTION covers the result, the pipeline move and the event, so a
     * candidate can never be shown as qualified while their application sits in
     * the wrong column - or moved with no record of why.
     *
     * The AI call is made BEFORE the transaction opens. It takes seconds and can
     * fail; holding a write transaction across it would keep row locks on the
     * application table for the length of a network round trip.
     *
     * A sitting with a test number is judged on its frozen percent and then handed to afterDecision() (AFTER the transaction: a mail or an invitation must never roll a result back);
     * an older sitting is judged on the template's marks and moved to Interview Scheduled inside the transaction, as it always was.
     *
     * @return array{ok:bool, score:float, max:float, percent:?float, qualified:bool,
     *               awaiting:int, moved:bool, message:string, auto?:array<string, mixed>}
     */
    public function finaliseAndShortlist(object $assessment, int $tenantId, ?int $actorId): array
    {
        $attemptId = (int) $assessment->attempt_id;

        // Outside the transaction, deliberately - see the docblock.
        $marking = $this->scoring->scoreShortAnswers($attemptId, $tenantId);
        $result  = $this->scoring->finalise($attemptId, $tenantId);

        $isRound = ! empty($assessment->round_no ?? null);

        $blueprint = $assessment->blueprint_id
            ? DB::table('talent_assessment_blueprints')
                ->where('id', $assessment->blueprint_id)
                ->where('sub_institute_id', $tenantId)
                ->first(array_merge(['total_marks', 'qualification_marks'], $isRound && RoundSchema::blueprints() ? ['pass_percent', 'auto_advance', 'jobrole_id', 'round_no', 'title'] : []))
            : null;

        $score = (float) $result['total'];
        $max   = (float) $result['max'];
        $awaiting = (int) $result['awaiting'];

        // THE BAR OF A SITTING WITH A TEST NUMBER: the percent frozen on it, else (a row that somehow has none) the template's percent, else the template's marks as a percent.
        $bar = null;
        if ($isRound) {
            $bar = is_numeric($assessment->pass_percent ?? null) ? (float) $assessment->pass_percent : ($blueprint !== null ? self::frozenPassPercent($blueprint) : null);
        }

        /*
         * A paper still awaiting human marking is NOT judged.
         *
         * If the AI failed on the written answers, `total` counts only the
         * auto-scored MCQs - so a strong candidate would look like a weak one
         * and be held back by a rule that never saw half their paper. Holding
         * at 'submitted' asks a person to finish the marking instead, which is
         * the honest failure and the one HR can act on.
         */
        if ($awaiting > 0 || ($blueprint === null && $bar === null)) {
            DB::table('talent_candidate_assessments')->where('id', $assessment->id)->update([
                'status'       => self::STATUS_SUBMITTED,
                'score'        => $score,
                'max_score'    => $max,
                'percent'      => $result['percent'],
                'qualified'    => null,
                'submitted_at' => $assessment->submitted_at ?? now(),
                'updated_by'   => $actorId,
                'updated_at'   => now(),
            ]);

            // what is marked so far, per competency (an answer still waiting leaves its item unmeasured, never 0)
            $this->rollUpQuietly($assessment, $tenantId);

            return [
                'ok' => true, 'score' => $score, 'max' => $max, 'percent' => $result['percent'],
                'qualified' => false, 'awaiting' => $awaiting, 'moved' => false,
                'message' => ($blueprint === null && $bar === null)
                    ? 'Scored, but this assessment has no blueprint, so no pass mark applies. A recruiter decides.'
                    : $awaiting . ' answer(s) still need a person to mark before the result can decide anything.',
            ];
        }

        $margin = null;
        if ($bar !== null) {
            // UNROUNDED, and without a division in the comparison: 12 of 20 against 60 percent is a pass, not 59.99999999999999
            $qualified = $max > 0 && ($score * 100.0) >= ($bar * $max) - 1e-9;
            $margin = $max > 0 ? round($score / $max * 100 - $bar, 4) : null;
            $threshold = round($bar * $max / 100, 2);
        } else {
            $threshold = (float) $blueprint->qualification_marks;
            $qualified = $score >= $threshold;
        }

        // would the rule move this candidate on by itself? (decided here, with the facts of this marking, and written into the event)
        $auto = $isRound && $qualified ? $this->autoFacts($assessment, $tenantId, $blueprint, $margin) : null;

        $moved = DB::transaction(function () use ($assessment, $tenantId, $actorId, $score, $max, $result, $qualified, $threshold, $isRound, $bar, $margin, $auto) {
            DB::table('talent_candidate_assessments')->where('id', $assessment->id)->update([
                'status'       => self::STATUS_GRADED,
                'score'        => $score,
                'max_score'    => $max,
                'percent'      => $result['percent'],
                'qualified'    => $qualified ? 1 : 0,
                'submitted_at' => $assessment->submitted_at ?? now(),
                'graded_at'    => now(),
                'updated_by'   => $actorId,
                'updated_at'   => now(),
            ]);

            $moved = false;

            // A sitting with a test number never moves the application here: that is the rule's decision after ALL the tests (afterDecision), through the shortlist decision.
            if ($qualified && ! $isRound) {
                /*
                 * Scoped to the tenant AND to the column we expect to be in.
                 *
                 * The tenant scope is F-67: a bare where('id') let a token from
                 * one organisation rewrite another's application. The status
                 * scope is so a late or replayed result cannot drag somebody
                 * back out of Offered or Hired into Interview.
                 */
                $moved = DB::table('talent_job_applications')
                    ->where('id', $assessment->application_id)
                    ->where('sub_institute_id', $tenantId)
                    ->where('status', self::STAGE_ASSESSMENT)
                    ->update([
                        'status'     => self::STAGE_INTERVIEW,
                        'updated_by' => $actorId,
                        'updated_at' => now(),
                    ]) > 0;
            }

            $this->events->record(
                type: 'candidate.assessment.graded',
                subInstituteId: $tenantId,
                entityType: 'talent_job_application',
                entityId: (int) $assessment->application_id,
                actorId: $actorId,
                payload: [
                    'assessment_id'       => (int) $assessment->id,
                    'test_id'             => (int) $assessment->test_id,
                    'score'               => $score,
                    'max_score'           => $max,
                    'percent'             => $result['percent'],
                    'qualification_marks' => $threshold,
                    'qualified'           => $qualified,
                    'moved_to_interview'  => $moved,
                    // the test, the attempt and the rule it was judged on (null for a sitting made before test numbers)
                    'round_no'            => $isRound ? (int) $assessment->round_no : null,
                    'attempt_no'          => $isRound ? max(1, (int) ($assessment->attempt_no ?? 1)) : null,
                    'pass_percent'        => $bar,
                    'margin'              => $margin,
                    'auto'                => $auto !== null && $auto['eligible'],
                ],
            );

            return $moved;
        });

        if (!empty($marking['reason'])) {
            Log::info('Candidate assessment marked with an AI warning', [
                'assessment' => $assessment->id, 'reason' => $marking['reason'],
            ]);
        }

        // the decision above is final for this marking; the per-competency result is kept beside it
        $this->rollUpQuietly($assessment, $tenantId);

        $outcome = ($isRound && $qualified) ? $this->afterDecision($assessment, $tenantId, $actorId, $auto ?? ['eligible' => false, 'why' => 'unknown']) : null;

        if ($isRound) {
            $barWords = rtrim(rtrim(number_format((float) $bar, 2), '0'), '.');

            return [
                'ok' => true, 'score' => $score, 'max' => $max, 'percent' => $result['percent'],
                'qualified' => $qualified, 'awaiting' => 0, 'moved' => ($outcome['action'] ?? null) === 'advanced',
                'message' => $qualified
                    ? 'Passed. The pass mark was ' . $barWords . ' percent. ' . ($outcome['say'] ?? '')
                    : 'Below the pass mark of ' . $barWords . ' percent. The application stays where it is for a recruiter to decide.',
                'auto' => $outcome ?? ['action' => 'none', 'why' => 'not_passed'],
            ];
        }

        return [
            'ok' => true, 'score' => $score, 'max' => $max, 'percent' => $result['percent'],
            'qualified' => $qualified, 'awaiting' => 0, 'moved' => $moved,
            'message' => $qualified
                ? ($moved
                    ? 'Qualified. The application has moved to Interview Scheduled.'
                    : 'Qualified. The application was not in Assessment, so its stage was left alone.')
                : 'Below the pass mark of ' . rtrim(rtrim(number_format($threshold, 2), '0'), '.')
                  . '. The application stays in Assessment for a recruiter to decide.',
        ];
    }

    /**
     * Would the rule move this candidate on by itself? Only when the test's "move on automatically" switch is on, no answer was marked by the model (a clear pass needs marks a machine can stand
     * behind: MCQs by the key, or a person's own), and the pass is at least AUTO_MARGIN_POINTS over the bar. Anything else is a pass that waits for a person.
     *
     * @return array{eligible: bool, why: ?string}
     */
    private function autoFacts(object $assessment, int $tenantId, ?object $blueprint, ?float $margin): array
    {
        if ($blueprint !== null && property_exists($blueprint, 'auto_advance') && ! (bool) $blueprint->auto_advance) {
            return ['eligible' => false, 'why' => 'switch_off'];
        }

        $engineUser = self::engineKeyOfAttempt($assessment, $tenantId);
        $aiMarked = $engineUser !== null && DB::table('competency_assessment_response')
            ->where('sub_institute_id', $tenantId)->where('test_id', $assessment->test_id)
            ->where('user_id', $engineUser)->where('subject_type', 'candidate')
            ->where('scored_by', 'ai')->exists();

        if ($aiMarked) {
            return ['eligible' => false, 'why' => 'ai_marked'];
        }

        if ($margin === null || $margin < self::AUTO_MARGIN_POINTS) {
            return ['eligible' => false, 'why' => 'close_to_the_bar'];
        }

        return ['eligible' => true, 'why' => null];
    }

    /** The person key the answers of this sitting's attempt are stored under: the attempt's own, else the sitting's engine key. */
    private static function engineKeyOfAttempt(object $assessment, int $tenantId): ?int
    {
        if (! empty($assessment->attempt_id)) {
            $user = DB::table('competency_assessment_attempt')->where('id', $assessment->attempt_id)->where('sub_institute_id', $tenantId)->value('user_id');

            if ($user !== null) {
                return (int) $user;
            }
        }

        return self::engineKey($assessment);
    }

    /**
     * WHAT FOLLOWS A PASS (a sitting with a test number only; a fail never gets here and changes nothing). Runs AFTER the decision was committed, and nothing in it can undo or fail it: every
     * error is caught and logged, and the candidate's submit goes through whatever happens here (a mail that could not be sent, a production FRONTEND_URL that is not set, a paper that is not
     * written yet). What it cannot do for itself it leaves to the person: the candidate then waits in "Needs a decision".
     *
     *   not a CLEAR pass (switch off, an AI-marked answer, inside 5 points of the bar)  nothing: a person decides;
     *   another test follows in the plan                                               the next test is sent (CandidateInvitations::invite, origin "rule");
     *   it was the last test, every test of the plan passed, the application in Assessment   the shortlist decision "Move to interview" is recorded BY RULE and the application moves on.
     * NOBODY IS REJECTED HERE. NOTHING IS SENT TWICE: a test that already has a sitting is left alone.
     *
     * @param  array{eligible: bool, why: ?string}  $auto
     * @return array{action: string, why: ?string, say?: string, next_round?: int}  action is none | queued | invited_next | advanced
     */
    public function afterDecision(object $assessment, int $tenantId, ?int $actorId, array $auto): array
    {
        if (empty($auto['eligible'])) {
            return ['action' => 'queued', 'why' => $auto['why'] ?? null, 'say' => 'A recruiter decides what happens next.'];
        }

        try {
            // ONLY A CANDIDATE WHO IS STILL WAITING IN ASSESSMENT IS MOVED ON BY A RESULT: one a person has since rejected, moved or hired is never sent another test, and never has their stage touched
            $application = DB::table('talent_job_applications')->where('id', $assessment->application_id)->where('sub_institute_id', $tenantId)->whereNull('deleted_at')->first(['id', 'status']);

            if ($application === null || HiringStages::stageOf((string) $application->status) !== 'assessment') {
                return ['action' => 'none', 'why' => 'not_in_assessment'];
            }

            $blueprint = DB::table(RoundSchema::BLUEPRINTS)->where('id', $assessment->blueprint_id)->where('sub_institute_id', $tenantId)->first(['jobrole_id', 'round_no']);

            if ($blueprint === null || empty($blueprint->jobrole_id)) {
                return ['action' => 'queued', 'why' => 'no_template', 'say' => 'A recruiter decides what happens next.'];
            }

            $roundNo = max(1, (int) $blueprint->round_no);
            $plan = $this->plan((int) $blueprint->jobrole_id, $tenantId);
            $next = null;
            foreach ($plan as $test) {
                if ((int) $test->round_no > $roundNo) {
                    $next = $test;
                    break;
                }
            }

            if ($next !== null) {
                if ($this->currentSitting((int) $assessment->application_id, $tenantId, (int) $next->round_no) !== null) {
                    return ['action' => 'none', 'why' => 'next_test_already_sent', 'next_round' => (int) $next->round_no];
                }

                $sent = app(CandidateInvitations::class)->invite((int) $assessment->application_id, $tenantId, $actorId, (int) $next->id, false, CandidateInvitations::ORIGIN_RULE);

                if (! $sent['ok']) {
                    Log::info('The next test was not sent by the rule; the candidate waits for a person', ['assessment' => $assessment->id, 'code' => $sent['code'], 'message' => $sent['message']]);

                    return ['action' => 'queued', 'why' => $sent['code'], 'say' => 'The next test could not be sent, so a recruiter decides.', 'next_round' => (int) $next->round_no];
                }

                return ['action' => 'invited_next', 'why' => null, 'say' => 'The next test was sent.', 'next_round' => (int) $next->round_no];
            }

            // the last test: every test of the plan has a current, passed sitting, and the application is still waiting in Assessment
            $current = [];
            foreach ($this->currentSittings((int) $assessment->application_id, $tenantId) as $sitting) {
                $current[max(1, (int) ($sitting->round_no ?? 1))] = $sitting;
            }
            foreach ($plan as $test) {
                $held = $current[(int) $test->round_no] ?? null;

                if ($held === null || $held->qualified === null || (int) $held->qualified !== 1) {
                    return ['action' => 'queued', 'why' => 'an_earlier_test_is_not_passed', 'say' => 'A recruiter decides what happens next.'];
                }
            }

            if (ShortlistVerdict::available()) {
                $decided = app(ShortlistVerdict::class)->decide((int) $assessment->application_id, $tenantId, ShortlistVerdict::ADVANCE, 'All tests passed', 0, ShortlistVerdict::SOURCE_RULE);

                return $decided['ok']
                    ? ['action' => 'advanced', 'why' => null, 'say' => 'Every test is passed, so the application moves to Interview Scheduled.']
                    : ['action' => 'queued', 'why' => $decided['code'], 'say' => 'A recruiter decides what happens next.'];
            }

            // a host that has not run the shortlist migration moves the application the way it always did: forward only, with its stage event
            $model = talent_jobapplication::query()->where('id', $assessment->application_id)->where('sub_institute_id', $tenantId)->first();
            $moved = $model !== null && $model->advanceTo(self::STAGE_INTERVIEW);

            return $moved
                ? ['action' => 'advanced', 'why' => null, 'say' => 'Every test is passed, so the application moves to Interview Scheduled.']
                : ['action' => 'none', 'why' => 'not_moved'];
        } catch (\Throwable $e) {
            Log::warning('What follows a passed test failed; the decision stands and a person decides', ['assessment' => $assessment->id ?? null, 'error' => $e->getMessage()]);

            return ['action' => 'queued', 'why' => 'error', 'say' => 'A recruiter decides what happens next.'];
        }
    }

    /**
     * A job role's plan: its active tests in test order.
     *
     * @return list<object>
     */
    public function plan(int $jobroleId, int $tenantId): array
    {
        $query = DB::table(RoundSchema::BLUEPRINTS)->where('sub_institute_id', $tenantId)->where('jobrole_id', $jobroleId)->where('is_active', 1)->whereNull('deleted_at');

        return RoundSchema::blueprints()
            ? $query->orderBy('round_no')->orderBy('id')->get()->all()
            : $query->orderBy('id')->get()->map(function (object $row): object {
                $row->round_no = 1;

                return $row;
            })->all();
    }

    /**
     * Decide a sitting again after a person marked one of its answers.
     *
     * The attempt is the key a mark arrives with (AssessmentReviewController::scoreAnswer). Only a SUBMITTED sitting is decided: a person can open a response before the candidate has
     * pressed Submit, and grading a half-finished paper would close it. The same rule as at submit decides (finaliseAndShortlist), and the per-competency result is rebuilt with it;
     * both are idempotent, so marking the same answer twice leaves one result. A sitting that a retake replaced is never decided again: its result is the record of that attempt.
     *
     * @return array<string, mixed>|null the decision, or null when the attempt belongs to no submitted hiring sitting of this organisation
     */
    public function redecideForAttempt(int $attemptId, int $tenantId, ?int $actorId): ?array
    {
        $query = DB::table('talent_candidate_assessments')
            ->where('attempt_id', $attemptId)->where('sub_institute_id', $tenantId)
            ->whereNull('deleted_at');

        if (RoundSchema::sittings()) {
            $query->whereNull('superseded_at');
        }

        $assessment = $query->first();

        if (! $assessment || ! in_array($assessment->status, [self::STATUS_SUBMITTED, self::STATUS_GRADED], true)) {
            return null;
        }

        return $this->finaliseAndShortlist($assessment, $tenantId, $actorId);
    }

    /**
     * The per-competency result of the paper, kept beside the decision.
     *
     * Advisory: a failure here is logged and NEVER blocks or changes the hiring decision that has already been taken. A paper written from the skills catalogue carries no competency,
     * so there is nothing to compare and nothing is written.
     */
    private function rollUpQuietly(object $assessment, int $tenantId): void
    {
        if (($assessment->strategy ?? null) === 'catalogue') {
            return;
        }

        try {
            app(CandidateCompetencyRollup::class)->persist($assessment, $tenantId);
        } catch (\Throwable $e) {
            Log::warning('Candidate competency roll-up failed; the hiring decision is unaffected', [
                'assessment' => $assessment->id ?? null, 'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The two pipeline stages this service reads and writes.
     *
     * Held as values, not as an index into talent_jobapplicationcontroller::STATUSES
     * - an index silently points at a different stage the moment someone inserts
     * one. stagesAreValid() proves they still exist in that list instead.
     */
    public const STAGE_ASSESSMENT = 'Assessment';
    public const STAGE_INTERVIEW  = 'Interview Scheduled';

    /** Guard for a test: both stages must still be part of the pipeline vocabulary. */
    public static function stagesAreValid(): bool
    {
        $known = talent_jobapplicationcontroller::STATUSES;

        return in_array(self::STAGE_ASSESSMENT, $known, true)
            && in_array(self::STAGE_INTERVIEW, $known, true);
    }
}
