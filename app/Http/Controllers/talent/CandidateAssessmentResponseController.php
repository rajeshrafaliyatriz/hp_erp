<?php

namespace App\Http\Controllers\talent;

use App\Http\Controllers\Controller;
use App\Services\Competency\AssessmentScoringService;
use App\Services\Talent\AssessmentClock;
use App\Services\Talent\AssessmentHandIn;
use App\Services\Talent\AssessmentIntegrity;
use App\Services\Talent\CandidateAssessmentService;
use App\Services\Talent\RecruitmentAssessmentGenerator;
use App\Services\Talent\RoundSchema;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * A candidate sitting their own assessment. Public, unauthenticated, one test wide.
 *
 * ── HOW IDENTITY WORKS HERE ─────────────────────────────────────────────────
 *
 * Identical in shape to OfferResponseController, deliberately: a candidate is
 * not a user of this product, and giving them a login means a second identity
 * model, registration, password reset and lockout - all before they can answer
 * one question. The 64-character link IS the authorisation. Its sha256 is the
 * unique key of exactly one assessment row; it opens that row and nothing else.
 *
 * The tenant comes from the assessment row, NEVER from the request.
 *
 * ── WHAT THE CANDIDATE MUST NOT BE ABLE TO SEE ──────────────────────────────
 *
 * `competency_assessment_question` holds `correct_option` and `model_answer` in
 * the same row as the question text. Selecting the row and handing it back would
 * ship the answer key to the person being tested, over an unauthenticated
 * endpoint, in the payload of the page they are sitting.
 *
 * So the projection here is explicit and additive: every field is named, and
 * neither of those two is among them. There is no `select('*')` anywhere in this
 * class, and there must never be one - a later column would join the payload
 * silently.
 *
 * ── WHEN THE TOKEN BURNS ────────────────────────────────────────────────────
 *
 * On FINAL SUBMIT, not on first open. A sitting is resumed - a candidate closes
 * a laptop lid, loses wifi, or opens the link on their phone - and burning on
 * open would lock them out of a test they had not answered.
 *
 * ── THE CLOCK (wave 4, 26 Dec 2026, slice S7b) ──────────────────────────────
 *
 * A timed test is timed by the SERVER, from the moment the candidate presses
 * Start (`start`), or - for a page that does not know about Start - from their
 * first saved answer. That moment writes `deadline_at` on the sitting ONCE
 * (the real start plus the limit); everything else reads it (AssessmentClock).
 * An answer after the deadline plus a 30 second grace is refused (409
 * `time_over`); SUBMIT IS ALWAYS TAKEN, it grades what was saved, and a late one
 * is only flagged for HR. A test that was already running before the server
 * timer existed has no deadline and is never timed or shut: nothing is taken
 * from anybody who started under the old rules.
 *
 * THE QUESTIONS COME WITH START (28 Dec 2026): before Start, `show` of a timed
 * test sends the number of questions and the marks and NO question, so a
 * candidate cannot read the paper in the browser's network tab and only then
 * press Start. After Start (and on any reload) it sends the paper.
 *
 * `signal` counts two integrity hints (the page lost focus, something was
 * pasted). They are for a person to read. They fail, hold back and lower nobody.
 */
class CandidateAssessmentResponseController extends Controller
{
    public function __construct(
        private CandidateAssessmentService $assessments,
        private AssessmentScoringService $scoring,
    ) {
    }

    /**
     * GET /api/candidate-assessment/{token}
     *
     * The paper, plus anything already answered so a resumed sitting is not lost. A TIMED test that has not been started gets `questions: []` and `question_count` (the paper is handed out when the
     * candidate presses Start, see `$held` below).
     */
    public function show(Request $request, string $token)
    {
        $resolved = $this->assessments->resolve($token);

        if (!$resolved['row']) {
            return $this->gone($resolved['reason']);
        }

        if ($this->isClosed($resolved['row'])) {
            return $this->gone('closed');
        }

        $row = $resolved['row'];
        $sid = (int) $row->sub_institute_id;

        $test = DB::table('competency_assessment_test')
            ->where('id', $row->test_id)->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->first(['id', 'title', 'instructions', 'time_limit_minutes']);

        if (!$test) {
            return $this->gone('not_found');
        }

        // NAMED COLUMNS ONLY. correct_option and model_answer are the answer key.
        $questions = DB::table('competency_assessment_question')
            ->where('test_id', $test->id)->where('sub_institute_id', $sid)
            ->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'format', 'question_text', 'options', 'max_score', 'sort_order']);

        // THE PAPER IS THE SAME FOR EVERY CANDIDATE OF THE TEST; THE ORDER IS THIS SITTING'S OWN (a sitting made before test numbers has none and sees the paper's order).
        $questions = $this->inSittingOrder($questions, $row);

        // ONLY THIS SITTING'S ANSWERS: read under the person key the answers were saved under, so the day two candidates sit one paper neither is ever shown the other's.
        // Both columns: a multiple-choice pick lives in `selected_option`, prose and code in `answer_text`.
        $answers = $row->attempt_id
            ? DB::table('competency_assessment_response')
                ->where('sub_institute_id', $sid)
                ->where('test_id', $test->id)
                ->where('user_id', CandidateAssessmentService::engineKey($row))
                ->where('subject_type', 'candidate')
                ->get(['question_id', 'answer_text', 'selected_option'])
                ->keyBy('question_id')
            : collect();

        $application = DB::table('talent_job_applications')
            ->where('id', $row->application_id)->where('sub_institute_id', $sid)
            ->first(['first_name']);

        $organisation = DB::table('institute_detail')
            ->where('sub_institute_id', $sid)->value('organization_name');

        // THE SERVER'S CLOCK for this sitting (wave 4): the real start, the deadline, the seconds left. Read, never written, here.
        $timer = $this->timerOf($row, $test, $sid);

        /*
         * THE PAPER IS HANDED OUT WHEN THE CLOCK STARTS, NOT BEFORE (28 Dec 2026).
         *
         * A timed test that has not been started is shown to the candidate as a Start screen ("20 minutes, the clock starts when you press Start"). If the questions came with that screen they sat
         * in the browser's network tab, and a candidate could read them, look up the answers and only then press Start. So before Start the page gets the NUMBER of questions and the marks (what the
         * Start screen says) and no question; `start` writes the attempt and the deadline, and the next `show` (the page asks for it straight after Start, a reload asks for it) brings the paper and
         * whatever was saved. Only where the server keeps time: a host without the rounds columns has no deadline, the page has no countdown there, and nothing is held back. An untimed test, and a
         * test that was already running (an attempt exists, with or without a deadline), are answered exactly as before.
         */
        $held = RoundSchema::sittings() && $timer['limit'] !== null && ! $timer['started'];

        return response()->json([
            'status' => 1,
            'data' => [
                'organisation'   => $organisation,
                'candidate_name' => $application->first_name ?? null,
                'title'          => $test->title,
                'instructions'   => $test->instructions,
                // the limit that is ENFORCED for this sitting (the one frozen on it; the paper's for a sitting made before test numbers), so what the page says is what the server holds the candidate to
                'time_limit_minutes' => $timer['limit'],
                'expires_at'     => $row->token_expires_at,
                // which test of the plan this is ("Test 2 of 3"); null for a sitting made before tests were numbered. Nothing of the pass mark, the weight or the result is ever sent.
                'round'          => $this->roundOf($row, $sid),
                // THE REAL START (the attempt's own, written when Start was pressed or the first answer was saved), null before it. It used to be `invited_at` for any sitting that was not "invited".
                'started'        => $timer['started'],
                'started_at'     => AssessmentClock::iso($timer['started_at']),
                'deadline_at'    => AssessmentClock::iso($timer['deadline']),
                'seconds_remaining' => AssessmentClock::secondsRemaining($timer['deadline']),
                // the server's now, so a browser with a wrong clock can correct itself
                'server_time'    => AssessmentClock::iso(Carbon::now()),
                'total_marks'    => (float) $questions->sum('max_score'),
                // how many questions the paper has, whether or not they are sent yet: the Start screen says "N questions" and a page that gets no question before Start still knows there are some to ask for
                'question_count' => $questions->count(),
                'questions'      => $held ? [] : $questions->map(fn ($q) => [
                    'id'        => (int) $q->id,
                    'format'    => $q->format,
                    'question'  => $q->question_text,
                    // Stored as a JSON string in a longtext column, never a json type
                    // (MariaDB 10.1 on live has none). Decoded here so the client
                    // does not have to know that.
                    'options'   => $q->options ? json_decode($q->options, true) : null,
                    'max_score' => (float) $q->max_score,
                    // the saved pick of a multiple-choice question comes back too (it used to come back empty: the pick is in `selected_option`)
                    'answer'    => $this->savedAnswer($q->format, $answers->get($q->id)),
                ])->values(),
            ],
        ], 200);
    }

    /**
     * POST /api/candidate-assessment/{token}/answer
     *
     * Saves ONE answer and does not burn the token. This is what makes a long
     * paper survivable: a dropped connection costs the current question, not
     * the sitting.
     */
    public function saveAnswer(Request $request, string $token)
    {
        $resolved = $this->assessments->resolve($token);

        if (!$resolved['row']) {
            return $this->gone($resolved['reason']);
        }

        if ($this->isClosed($resolved['row'])) {
            return $this->gone('closed');
        }

        /*
         * TWO FIELDS, NOT ONE, matching AiAssessmentController::submit().
         *
         * `selected_option` is the MCQ choice and `answer_text` is prose or code.
         * They are separate columns and the existing engine marks MCQs from
         * `selected_option`, so collapsing them into one field here would have
         * produced answers the shared scorer could not read.
         */
        /*
         * The option limit tracks the COLUMN, via the generator's const.
         *
         * It was hardcoded to 50 and stayed there when
         * 2026_09_04_120000_widen_assessment_option_columns widened the column to
         * 255 - so the API rejected exactly the long options the migration had
         * just made storable, and two of four answers were silently refused mid
         * sitting. A literal that has to be remembered is one that will not be.
         */
        $validator = Validator::make($request->all(), [
            'question_id'     => 'required|integer',
            'answer'          => 'nullable|string|max:20000',
            'selected_option' => 'nullable|string|max:' . RecruitmentAssessmentGenerator::MAX_OPTION_CHARS,
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        $row = $resolved['row'];
        $sid = (int) $row->sub_institute_id;

        // THE TIME IS THE SERVER'S: a timed test whose deadline plus the grace has passed takes no more answers (this one is NOT stored). Submit is still taken. A test with no deadline (untimed, or one
        // that was running before the server timer existed) is never refused here.
        if (AssessmentClock::isPastGrace(RoundSchema::sittings() ? AssessmentClock::at($row->deadline_at ?? null) : null)) {
            return $this->timeOver();
        }

        // The question must belong to THIS token's test. Without this check the
        // question_id is caller-controlled and could write a response row against
        // another tenant's test.
        $question = DB::table('competency_assessment_question')
            ->where('id', $request->integer('question_id'))
            ->where('test_id', $row->test_id)
            ->where('sub_institute_id', $sid)
            ->first(['id', 'format', 'options', 'correct_option', 'max_score']);

        if (!$question) {
            return response()->json(['status' => 0, 'message' => 'That question is not part of this assessment.'], 404);
        }

        // A test that was never started is started by its FIRST saved answer (a page that does not know about Start keeps working): the real start and, for a timed test, the deadline are written now,
        // exactly as `start` writes them. A test that has started already only gets its attempt back.
        $attemptId = empty($row->attempt_id) ? $this->startClock($row, $sid)['attempt_id'] : (int) $row->attempt_id;

        DB::table('competency_assessment_response')->updateOrInsert(
            [
                'question_id'  => $question->id,
                'user_id'      => CandidateAssessmentService::engineKey($row),
                'subject_type' => 'candidate',
            ],
            [
                'sub_institute_id' => $sid,
                'test_id'          => $row->test_id,
                'answer_text'      => $request->input('answer'),
                'selected_option'  => $request->input('selected_option'),
                'answered_at'      => now(),
                'updated_at'       => now(),
                'created_at'       => now(),
            ]
        );

        return response()->json(['status' => 1, 'message' => 'Saved.', 'attempt_id' => $attemptId], 200);
    }

    /**
     * POST /api/candidate-assessment/{token}/submit
     *
     * Burns the token, auto-scores the MCQs, hands the written answers to the
     * marker, and lets CandidateAssessmentService decide on shortlisting.
     */
    public function submit(Request $request, string $token)
    {
        $resolved = $this->assessments->resolve($token);

        if (!$resolved['row']) {
            return $this->gone($resolved['reason']);
        }

        if ($this->isClosed($resolved['row'])) {
            return $this->gone('closed');
        }

        $row = $resolved['row'];
        $sid = (int) $row->sub_institute_id;
        $attemptId = $this->openAttempt($row, $sid);

        /*
         * SUBMIT IS ALWAYS TAKEN, whatever the clock says (wave 4): it grades what was saved. A submit after the deadline plus the grace is not refused and nothing is recorded here for it; HR's
         * view reads it off the times (`timed_out`).
         *
         * THE TOKEN BURNS BEFORE MARKING, IN ITS OWN TRANSACTION, then the multiple-choice answers are marked and the decision is taken. The three steps are AssessmentHandIn's, because the sweeper
         * that closes an abandoned timed test hands it in the same way (the marker and the decider are this controller's own, passed in).
         */
        $result = AssessmentHandIn::run($row, $sid, $attemptId, $this->assessments, $this->scoring, null);

        /*
         * The candidate is told it is done, and NOTHING about the outcome.
         *
         * Whether they qualified is a recruiting decision that a person may still
         * override, and telling someone "you passed" before a recruiter has seen
         * it makes a promise the product cannot keep.
         */
        return response()->json([
            'status' => 1,
            'message' => 'Your answers have been submitted. The hiring team will be in touch.',
            'submitted_at' => now()->toDateTimeString(),
            'awaiting_review' => $result['awaiting'] > 0,
        ], 200);
    }

    /**
     * POST /api/candidate-assessment/{token}/start   (wave 4, slice S7b)
     *
     * THE START BUTTON. Opens the attempt if it was not open and, for a timed test, writes the deadline (the real start plus the limit) ONCE; a second call changes nothing and answers the same times,
     * with the seconds left. A test with no limit still gets its attempt opened, and `deadline_at` stays null. A link that is dead, used, replaced by a retake or closed is answered exactly as
     * `show` answers it.
     */
    public function start(Request $request, string $token)
    {
        $resolved = $this->assessments->resolve($token);

        if (!$resolved['row']) {
            return $this->gone($resolved['reason']);
        }

        if ($this->isClosed($resolved['row'])) {
            return $this->gone('closed');
        }

        $row = $resolved['row'];
        $sid = (int) $row->sub_institute_id;

        $test = DB::table('competency_assessment_test')
            ->where('id', $row->test_id)->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->first(['id', 'time_limit_minutes']);

        if (!$test) {
            return $this->gone('not_found');
        }

        $clock = $this->startClock($row, $sid, $test);

        return response()->json([
            'status' => 1,
            'data' => [
                'started'           => true,
                'started_at'        => AssessmentClock::iso($clock['started_at']),
                'deadline_at'       => AssessmentClock::iso($clock['deadline']),
                'seconds_remaining' => AssessmentClock::secondsRemaining($clock['deadline']),
                'server_time'       => AssessmentClock::iso(Carbon::now()),
            ],
        ], 200);
    }

    /**
     * POST /api/candidate-assessment/{token}/signal   body: type (left_page | pasted), [count 1..20]   (wave 4, slice S7b)
     *
     * THE TWO INTEGRITY HINTS. The page tells the server that the candidate left it or pasted into an answer; the server adds to a counter of the sitting (AssessmentIntegrity), only while the sitting is
     * started and not handed in, and never beyond 999. A hint is for a person to read beside the result: it fails, holds back and lowers nobody. For a LIVE link the answer is always HTTP 200
     * `{status: 1}` and never says whether it counted (a host without the columns, a test that has not started, a late signal: the same answer). Another `type` is 422; a dead link is answered as
     * `show` answers it.
     */
    public function signal(Request $request, string $token)
    {
        $resolved = $this->assessments->resolve($token);

        if (!$resolved['row']) {
            return $this->gone($resolved['reason']);
        }

        if ($this->isClosed($resolved['row'])) {
            return $this->gone('closed');
        }

        $validator = Validator::make($request->all(), [
            'type'  => 'required|string|in:' . implode(',', AssessmentIntegrity::types()),
            'count' => 'nullable|integer|min:1|max:' . AssessmentIntegrity::MAX_PER_SIGNAL,
        ]);

        if ($validator->fails()) {
            return response()->json(['status' => 0, 'message' => $validator->errors()->first()], 422);
        }

        AssessmentIntegrity::record($resolved['row'], (string) $request->input('type'), $request->integer('count', 1));

        return response()->json(['status' => 1], 200);
    }

    /**
     * The attempt row this sitting writes against, created on first answer.
     *
     * `subject_type = 'candidate'` is the whole reason the column exists: a
     * candidate id and an employee id are drawn from different sequences and can
     * collide, and without this the two would share an attempt row.
     */
    private function openAttempt(object $row, int $sid): int
    {
        if ($row->attempt_id) {
            return (int) $row->attempt_id;
        }

        $engine = CandidateAssessmentService::engineKey($row);

        $existing = DB::table('competency_assessment_attempt')
            ->where('sub_institute_id', $sid)
            ->where('test_id', $row->test_id)
            ->where('user_id', $engine)
            ->where('subject_type', 'candidate')
            ->value('id');

        $attemptId = (int) ($existing ?: DB::table('competency_assessment_attempt')->insertGetId([
            'sub_institute_id' => $sid,
            'test_id'          => $row->test_id,
            'user_id'          => $engine,
            'subject_type'     => 'candidate',
            'started_at'       => now(),
            'status'           => 'in_progress',
            'created_at'       => now(),
            'updated_at'       => now(),
        ]));

        DB::table('talent_candidate_assessments')->where('id', $row->id)->update([
            'attempt_id' => $attemptId,
            'status'     => $row->status === CandidateAssessmentService::STATUS_INVITED
                ? CandidateAssessmentService::STATUS_STARTED
                : $row->status,
            'updated_at' => now(),
        ]);

        return $attemptId;
    }

    /**
     * THE START OF A SITTING: the attempt is opened (once: a second call hands the same one back) and, for a timed test that had not started, the DEADLINE is written ONCE as the real start plus the
     * limit. Called by `start` (the Start button) and by the first saved answer of a test nobody pressed Start on.
     *
     * Only a sitting that had NO attempt when this request began gets a deadline: a test that was already running (an attempt exists) keeps whatever it has, which for one that started before the
     * server timer existed is nothing, so it is never timed or shut under somebody who began under the old rules. The two writes (the attempt, the deadline) are one transaction, so a crash between them
     * cannot leave a test that has started and has no clock. A host that has not run the rounds migration has no column for a deadline: the attempt is opened and that is all (no server timer there).
     * Two requests at the same moment cannot give two deadlines: the write is `WHERE deadline_at IS NULL`, and the loser reads the winner's.
     *
     * @return array{attempt_id: int, started_at: Carbon, deadline: Carbon|null}
     */
    private function startClock(object $row, int $sid, ?object $paper = null): array
    {
        $firstStart = empty($row->attempt_id);
        $rounds = RoundSchema::sittings();

        return DB::transaction(function () use ($row, $sid, $paper, $firstStart, $rounds): array {
            $attemptId = $this->openAttempt($row, $sid);

            $attempt = DB::table('competency_assessment_attempt')->where('id', $attemptId)->where('sub_institute_id', $sid)->first(['id', 'started_at']);
            $startedAt = AssessmentClock::at($attempt->started_at ?? null);

            if ($startedAt === null) {
                // an attempt row that has no start (never made by this class): the start is now
                $startedAt = Carbon::now();
                DB::table('competency_assessment_attempt')->where('id', $attemptId)->whereNull('started_at')->update(['started_at' => $startedAt, 'updated_at' => now()]);
            }

            $deadline = $rounds ? AssessmentClock::at(DB::table('talent_candidate_assessments')->where('id', $row->id)->value('deadline_at')) : null;

            if ($rounds && $firstStart && $deadline === null) {
                $paper ??= DB::table('competency_assessment_test')->where('id', $row->test_id)->where('sub_institute_id', $sid)->first(['id', 'time_limit_minutes']);
                $deadline = AssessmentClock::deadlineFor($startedAt, AssessmentClock::limitMinutes($row, $paper));

                if ($deadline !== null) {
                    $written = DB::table('talent_candidate_assessments')->where('id', $row->id)->whereNull('deadline_at')->update(['deadline_at' => $deadline, 'updated_at' => now()]);

                    // somebody else's request wrote it first: theirs stands
                    if ($written === 0) {
                        $deadline = AssessmentClock::at(DB::table('talent_candidate_assessments')->where('id', $row->id)->value('deadline_at'));
                    }
                }
            }

            return ['attempt_id' => $attemptId, 'started_at' => $startedAt, 'deadline' => $deadline];
        });
    }

    /**
     * What the server's clock says about a sitting, for the page: the limit that is enforced, whether it has started, the real start (the attempt's own), and the deadline (null before Start, for an
     * untimed test, for one that was running before the server timer existed, and on a host without the rounds columns). Reads only.
     *
     * @return array{limit: int|null, started: bool, started_at: Carbon|null, deadline: Carbon|null}
     */
    private function timerOf(object $row, ?object $paper, int $sid): array
    {
        $startedAt = ! empty($row->attempt_id)
            ? AssessmentClock::at(DB::table('competency_assessment_attempt')->where('id', $row->attempt_id)->where('sub_institute_id', $sid)->value('started_at'))
            : null;

        return [
            'limit' => AssessmentClock::limitMinutes($row, $paper),
            'started' => $startedAt !== null,
            'started_at' => $startedAt,
            'deadline' => RoundSchema::sittings() ? AssessmentClock::at($row->deadline_at ?? null) : null,
        ];
    }

    /** The refusal of an answer after the time: HTTP 409, `reason: time_over`. The answer was not stored; Submit still works. */
    private function timeOver()
    {
        return response()->json([
            'status'  => 0,
            'reason'  => 'time_over',
            'message' => 'The time for this test is over. Press Submit to finish.',
        ], 409);
    }

    /**
     * The questions in THIS sitting's own order. `question_order` is a JSON list of question ids written at the invitation; ids it does not name (a question added to the paper since) follow in the
     * paper's own order, and ids it names that are no longer on the paper are ignored. No order stored (an older sitting, or a host without the column) leaves the paper's order untouched.
     *
     * @param  \Illuminate\Support\Collection<int, object>  $questions
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function inSittingOrder($questions, object $row)
    {
        $raw = $row->question_order ?? null;
        $order = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        if (! is_array($order) || $order === []) {
            return $questions;
        }

        $position = array_flip(array_map('intval', array_values($order)));

        return $questions->sortBy(fn ($q) => $position[(int) $q->id] ?? (PHP_INT_MAX >> 1))->values();
    }

    /** What the candidate saved for one question, as the page shows it: the pick of a multiple-choice question, the text of any other. */
    private function savedAnswer(?string $format, ?object $saved): ?string
    {
        if ($saved === null) {
            return null;
        }

        return $format === 'mcq' ? ($saved->selected_option ?? $saved->answer_text) : $saved->answer_text;
    }

    /**
     * Which test of the plan this sitting is, for the page's header ("Test 2 of 3"), or null for a sitting made before tests were numbered. Only the number, the count and the test's name.
     *
     * @return array{no: int, total: int, name: ?string}|null
     */
    private function roundOf(object $row, int $sid): ?array
    {
        if (empty($row->round_no ?? null)) {
            return null;
        }

        $blueprint = $row->blueprint_id
            ? DB::table('talent_assessment_blueprints')->where('id', $row->blueprint_id)->where('sub_institute_id', $sid)->first(['title', 'jobrole_id'])
            : null;
        $total = $blueprint !== null && ! empty($blueprint->jobrole_id) ? count($this->assessments->plan((int) $blueprint->jobrole_id, $sid)) : 1;
        $title = $blueprint !== null ? trim((string) ($blueprint->title ?? '')) : '';

        return ['no' => (int) $row->round_no, 'total' => max($total, (int) $row->round_no), 'name' => $title !== '' ? $title : null];
    }

    /**
     * Unknown, expired and already-used all return 410 with the same shape, so
     * the response cannot be used to tell a real token from a guessed one.
     */
    private function gone(?string $reason)
    {
        $message = match ($reason) {
            'used'    => 'This assessment link has already been used.',
            'expired' => 'This assessment link has expired. Ask the hiring team for a new one.',
            'closed'  => 'This assessment is no longer open.',
            default   => 'This assessment link is not valid.',
        };

        return response()->json(['status' => 0, 'message' => $message, 'reason' => $reason], 410);
    }

    /**
     * Is there still somebody for this sitting to be about? Deleting a requisition deletes its applications (`talent_job_applications.deleted_at`) and the posting itself (`talent_job_postings.deleted_at`), and a candidate who holds
     * the link must not be able to open the paper or submit answers that are stored against an application nobody can see (24 Dec 2026, CR1-12). Closed when the application behind the link is
     * deleted or no longer there, or when its requisition is deleted. Both are looked up inside the sitting's own organisation, which comes from the row and never from the request.
     * An application with no requisition at all (a candidate added by hand) is not shut out.
     */
    private function isClosed(object $row): bool
    {
        $sid = (int) $row->sub_institute_id;

        $application = DB::table('talent_job_applications')
            ->where('id', $row->application_id)->where('sub_institute_id', $sid)
            ->first(['id', 'job_id', 'deleted_at']);

        if (!$application || $application->deleted_at !== null) {
            return true;
        }

        return $application->job_id !== null
            && DB::table('talent_job_postings')
                ->where('id', $application->job_id)->where('sub_institute_id', $sid)
                ->whereNotNull('deleted_at')
                ->exists();
    }
}
