<?php

namespace App\Services\Talent;

use App\Domain\Audit\AuditQuery;
use App\Domain\Audit\AuditViewer;
use App\Domain\EmployeeRecord\RecordSchema;
use App\Support\Competency\ProficiencyDescriptions;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * THE CANDIDATE PACK: one read model of a candidate, built once from the single source rows, for two audiences (Talent interviewer programme, wave 1, 26 Dec 2026).
 *
 *   HR           the recruiter, HR and the administrator: the whole picture (contact details, expected salary, the AI's view of the CV, the offer, who decided what, the scorecard count).
 *   INTERVIEWER  a person who will interview the candidate: the safe subset only (see INTERVIEWER_ALLOW). Never salary, e-mail, mobile, offer, notes, tags, recruiter, consent, other
 *                candidates, other interviewers' scorecards, a percent, a score, the pass mark, a composite, a rank, the answers, the answer key, the AI match or its recommendation.
 *
 * Plan: docs/talent-management/_evidence/2026-12-26-interviewer/PLAN-approved-2026-12-26.md (Pillar 1 and Appendix A, which is the JSON). The report screen (HR) and the interviewer's brief
 * (slice S2, `InterviewBrief`) both read THIS class, so what an HR person sees of a test and what an interviewer sees of it cannot disagree. Nobody writes a second query for it.
 *
 * ── THE RULES THIS KEEPS ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 *   1. The caller authorises; the pack scopes by tenant. `for()` answers NULL for an application that is not in this organisation (or is deleted), and the caller answers 404, the same
 *      body for "missing" and "somebody else's".
 *   2. THE INTERVIEWER ALLOW-LIST IS ONE CONSTANT (INTERVIEWER_ALLOW) and the interviewer's pack is built by COPYING THE NAMED KEYS ONLY. A key added to the pack later is invisible to an
 *      interviewer until a person adds it to that constant. Nothing else in this class decides what an interviewer sees.
 *   3. The interviewer sees a BAND (strong / meets / borderline / below / pending), the gaps against the role's required levels, and probes, never the marks behind them.
 *   4. Unmeasured is NULL, never 0, and never a fail: a paper still waiting for a person to mark an answer is band "pending".
 *   5. A host that has not run a migration answers with what it has: a missing table or column leaves that part empty (`rounds` has at most the sittings that exist, `verdict` is NULL
 *      when the five verdict columns are absent), never a database error. Every optional table and column is asked through RecordSchema.
 *   6. Deterministic and AI-free: the probes are built from the organisation's own authored level descriptions, else from the labels of the paper's items the candidate lost marks on.
 *
 * ── THE BAND ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Per round, the percent against that sitting's pass bar (the bar the sitting was judged on): `strong` = the bar + 15 points or more, `meets` = at or over the bar, `borderline` = up to 10
 * points under it, `below` = further under, `pending` = not graded yet or an answer still waits for a person's mark. In wave 1 the bar is the template's pass mark in marks turned into a
 * percent of the sitting's own maximum (what `finaliseAndShortlist` judges on); once a sitting carries its own frozen `pass_percent` (slice S3) that is the bar.
 *
 * ── THE ROUNDS ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * A round is a test of the candidate. Today there is one sitting per application, so `rounds` holds one element or none; the loop groups sittings by their `round_no` and `attempt_no` when
 * those columns exist (slice S3), so several rounds, and a retake, fit without a change here.
 */
class CandidatePack
{
    /** The audience of an HR reader (recruiter, HR, administrator). */
    public const HR = 'hr';

    /** The audience of a person who will interview the candidate. */
    public const INTERVIEWER = 'interviewer';

    /** The shape version carried in every pack. Readers ignore keys they do not know. */
    public const VERSION = 1;

    /** How far under the bar a round still reads "borderline", and how far over it reads "strong", in percentage points. */
    public const BORDERLINE_POINTS = 10;

    public const STRONG_POINTS = 15;

    /** The bands a round can have. */
    public const BANDS = ['strong', 'meets', 'borderline', 'below', 'pending'];

    /** The most strengths, gaps and probe topics an interviewer is given. */
    public const SUMMARY_LIMIT = 3;

    /** The longest history an HR pack carries. */
    public const HISTORY_LIMIT = 20;

    /**
     * WHAT AN INTERVIEWER MAY SEE: the one list. `true` copies that key's value (a scalar or a plain list of scalars); an array is the rule for the nested object (or for each row of a list).
     * A key that is not named here is never copied, whatever the pack holds. To let interviewers see something new, add it HERE and say so in the plan: nowhere else.
     */
    public const INTERVIEWER_ALLOW = [
        'pack_version' => true,
        'audience' => true,
        'generated_at' => true,
        'application' => [
            'id' => true,
            'name' => true,
            'job_title' => true,
            'department' => true,
            'applied_on' => true,
            'stage' => true,
            'profile' => [
                'experience' => true,
                'education' => true,
                'skills' => true,
                'certifications' => true,
                'current_location' => true,
                'employment_type' => true,
            ],
        ],
        'resume' => [
            'has_file' => true,
        ],
        'screening' => [
            'summary' => [
                'strengths' => true,
                'gaps' => true,
            ],
        ],
        'assessment' => [
            'rounds_total' => true,
            'complete' => true,
            'rounds' => [
                'round_no' => true,
                'name' => true,
                'kind' => true,
                'state' => true,
                'band' => true,
                'competencies' => [
                    'competency_id' => true,
                    'name' => true,
                    'required_level' => true,
                    'level' => true,
                    'gap' => true,
                    'mandatory' => true,
                ],
                'probes' => [
                    'competency' => true,
                    'topics' => true,
                ],
            ],
        ],
        'verdict' => [
            'value' => true,
            'label' => true,
            'reason' => true,
        ],
        'interviews' => [
            'interview_no' => true,
            'date' => true,
            'time' => true,
            'status' => true,
            'is_mine' => true,
        ],
    ];

    public function __construct(private readonly ?HiringStages $stages = null)
    {
    }

    /**
     * The pack of one application, for one audience, inside one organisation.
     *
     * @param  string  $audience  CandidatePack::HR or CandidatePack::INTERVIEWER; anything else throws (there is no default: the caller says who is reading)
     * @param  int|null  $viewerUserId  the reader's person number (`tbluser.id`), only to mark which interviews are theirs (`is_mine`); null marks none
     * @return array<string, mixed>|null NULL when the application is not in this organisation or is deleted (the caller answers 404)
     *
     * @throws InvalidArgumentException for an audience that is not one of the two
     */
    public function for(int $applicationId, int $tenantId, string $audience, ?int $viewerUserId = null): ?array
    {
        if (! in_array($audience, [self::HR, self::INTERVIEWER], true)) {
            throw new InvalidArgumentException('"' . $audience . '" is not a candidate pack audience. Use CandidatePack::HR or CandidatePack::INTERVIEWER.');
        }

        $application = $this->applicationRow($applicationId, $tenantId);

        if ($application === null) {
            return null;
        }

        $hr = $audience === self::HR;
        $posting = $this->postingRow($application, $tenantId);
        $rounds = $this->roundsOf($applicationId, $tenantId, $hr);
        $status = (string) ($application->status ?? '');

        $assessment = $this->assessmentBlock($rounds, $posting, $tenantId);

        // THE COMPOSITE (slice S7a, wave 4): HR only. It is not even built for an interviewer, and INTERVIEWER_ALLOW does not name it, so it could not reach one anyway.
        if ($hr) {
            $assessment['composite'] = CandidateComposite::of($rounds, CandidateComposite::planOf(! empty($posting->jobrole_id) ? (int) $posting->jobrole_id : null, $tenantId));
        }

        $pack = [
            'pack_version' => self::VERSION,
            'audience' => $audience,
            'generated_at' => now()->toIso8601String(),
            'application' => $this->applicationBlock($application, $posting, $tenantId, $hr),
            'resume' => $this->resumeBlock($application, $hr),
            'screening' => $this->screeningBlock($applicationId, $tenantId, $hr),
            'assessment' => $assessment,
            'verdict' => $this->verdictBlock($application, $rounds, $status, $assessment['complete'], $tenantId, $hr, $this->plannedRounds($posting, $tenantId)),
            'interviews' => $this->interviewsBlock($application, $tenantId, $viewerUserId, $hr),
        ];

        if ($hr) {
            $pack['scorecards'] = $this->scorecardsBlock($applicationId, $tenantId);
            $pack['offer'] = $this->offerBlock($applicationId, $tenantId);
            $pack['history'] = $this->historyBlock($applicationId, $tenantId, $viewerUserId);
        }

        return $hr ? $pack : $this->project($pack, self::INTERVIEWER_ALLOW);
    }

    /**
     * THE CURRENT ROUND of an application in full (the HR shape of one element of `assessment.rounds`), or null when it has no sitting: the last test sat, or the test `$roundNo` names. `TalentAssessmentController::result()` answers from
     * this, so the summary fields of that screen (score, percent, pass or fail, fit, competencies) and the report cannot disagree. The underscore keys (`_attempt_id`, `_test_id`,
     * `_engine_user`, `_blueprint_id`) are for the caller's own queries and never leave the pack in `for()`.
     *
     * @return array<string, mixed>|null
     */
    public function currentRound(int $applicationId, int $tenantId, ?int $roundNo = null): ?array
    {
        $rounds = $this->roundsOf($applicationId, $tenantId, true, true);

        if ($roundNo !== null) {
            foreach ($rounds as $round) {
                if ((int) $round['round_no'] === $roundNo) {
                    return $round;
                }
            }

            return null;
        }

        return $rounds === [] ? null : $rounds[array_key_last($rounds)];
    }

    // ── what an interviewer may see: the copy by named keys ───────────────────────────────────────────────────────────────────────────────────

    /**
     * Copy the named keys of `$data` that `$allow` lists, and nothing else. A list of rows is copied row by row with the same rule; a value under a `true` rule is copied only when it is a
     * scalar, NULL or a plain list of scalars (an object smuggled under a leaf key is dropped, not copied).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $allow
     * @return array<string, mixed>
     */
    private function project(array $data, array $allow): array
    {
        $out = [];

        foreach ($allow as $key => $rule) {
            if (! array_key_exists($key, $data)) {
                continue;
            }

            $value = $data[$key];

            if ($rule === true) {
                if ($this->isLeaf($value)) {
                    $out[$key] = $value;
                }

                continue;
            }

            if ($value === null) {
                $out[$key] = null;

                continue;
            }

            if (! is_array($value)) {
                continue;
            }

            if (array_is_list($value)) {
                $rows = [];
                foreach ($value as $row) {
                    if (is_array($row)) {
                        $rows[] = $this->project($row, $rule);
                    }
                }
                $out[$key] = $rows;

                continue;
            }

            $out[$key] = $this->project($value, $rule);
        }

        return $out;
    }

    /** A scalar, NULL, or a plain list of scalars: the only things a `true` rule copies. */
    private function isLeaf(mixed $value): bool
    {
        if ($value === null || is_scalar($value)) {
            return true;
        }

        if (! is_array($value) || ! array_is_list($value)) {
            return false;
        }

        foreach ($value as $item) {
            if ($item !== null && ! is_scalar($item)) {
                return false;
            }
        }

        return true;
    }

    // ── the application and the job ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function applicationRow(int $applicationId, int $tenantId): ?object
    {
        if (! RecordSchema::hasTable('talent_job_applications')) {
            return null;
        }

        $query = DB::table('talent_job_applications')->where('id', $applicationId)->where('sub_institute_id', $tenantId);

        if (RecordSchema::hasColumn('talent_job_applications', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->first();
    }

    private function postingRow(object $application, int $tenantId): ?object
    {
        if (empty($application->job_id) || ! RecordSchema::hasTable('talent_job_postings')) {
            return null;
        }

        // A posting that was closed or removed afterwards still names the job the candidate applied for.
        return DB::table('talent_job_postings')->where('id', $application->job_id)->where('sub_institute_id', $tenantId)->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function applicationBlock(object $application, ?object $posting, int $tenantId, bool $hr): array
    {
        $status = (string) ($application->status ?? '');
        $stageKey = HiringStages::stageOf($status);
        $stage = ($this->stages ?? app(HiringStages::class))->labelOf($tenantId, $stageKey);

        $name = trim((string) preg_replace('/\s+/', ' ', trim((string) ($application->first_name ?? '')) . ' ' . trim((string) ($application->middle_name ?? '')) . ' ' . trim((string) ($application->last_name ?? ''))));

        $block = [
            'id' => (int) $application->id,
            'name' => $name !== '' ? $name : 'Unnamed',
            'job_title' => $this->text($posting->title ?? null),
            'department' => $this->departmentOf($posting, $tenantId),
            'applied_on' => $this->day($application->applied_date ?? null) ?? $this->day($application->created_at ?? null),
            'stage' => $stage,
            'profile' => [
                'experience' => $this->text($application->experience ?? null),
                'education' => $this->text($application->education ?? null),
                'skills' => $this->listOf($application->skills ?? null),
                'certifications' => $this->listOf($application->certifications ?? null),
                'current_location' => $this->text($application->current_location ?? null),
                'employment_type' => $this->text($application->employment_type ?? null),
            ],
        ];

        if (! $hr) {
            return $block;
        }

        $recruiterId = ! empty($application->recruiter_id) ? (int) $application->recruiter_id : null;
        $recruiterName = $recruiterId !== null ? ($this->userNames([$recruiterId], $tenantId)[$recruiterId] ?? null) : null;
        $consent = app(CandidateConsent::class)->forApplications($tenantId, [(int) $application->id])[(int) $application->id] ?? null;
        $salary = $application->expected_salary ?? null;

        return $block + [
            // the stored status (the board's nine words) and the fixed stage key beside the organisation's word for it
            'status' => $status !== '' ? $status : null,
            'stage_key' => $stageKey,
            'email' => $this->text($application->email ?? null),
            'mobile' => $this->text($application->mobile ?? null),
            'expected_salary' => is_numeric($salary) ? (float) $salary : null,
            'job_id' => ! empty($application->job_id) ? (int) $application->job_id : null,
            'jobrole_id' => ! empty($posting->jobrole_id) ? (int) $posting->jobrole_id : null,
            'recruiter' => $recruiterId !== null ? ['id' => $recruiterId, 'name' => $recruiterName] : null,
            'candidate_id' => ! empty($application->candidate_id) ? (int) $application->candidate_id : null,
            'consent' => $consent === null ? null : ['status' => $consent['status']],
        ];
    }

    private function departmentOf(?object $posting, int $tenantId): ?string
    {
        if ($posting === null || empty($posting->department_id) || ! RecordSchema::hasTable('hrms_departments')) {
            return null;
        }

        $query = DB::table('hrms_departments')->where('id', $posting->department_id)->where('sub_institute_id', $tenantId);

        if (RecordSchema::hasColumn('hrms_departments', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $this->text($query->value('department'));
    }

    /**
     * @return array<string, mixed>
     */
    private function resumeBlock(object $application, bool $hr): array
    {
        $path = trim((string) ($application->resume_path ?? ''));
        $block = ['has_file' => $path !== ''];

        // The stored address of the file is HR's: an interviewer opens the resume only through the signed-link endpoint of the brief.
        return $hr ? $block + ['url' => $path !== '' ? $path : null] : $block;
    }

    // ── the CV screening ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function screeningBlock(int $applicationId, int $tenantId, bool $hr): array
    {
        $result = $this->latestRow('talent_screening_results', 'candidate_id', $applicationId, $tenantId);

        $block = [
            'summary' => [
                'strengths' => $result ? $this->shortList($result->strengths ?? null) : [],
                'gaps' => $result ? $this->shortList($result->skill_gaps ?? null) : [],
            ],
        ];

        if (! $hr) {
            return $block;
        }

        $review = $this->latestRow('talent_resume_screenings', 'application_id', $applicationId, $tenantId);
        $reviewer = $review && ! empty($review->reviewed_by) ? ($this->userNames([(int) $review->reviewed_by], $tenantId)[(int) $review->reviewed_by] ?? null) : null;

        return $block + [
            'ai' => $result === null ? null : [
                'competency_match' => $this->whole($result->competency_match ?? null),
                'cultural_fit' => $this->text($result->cultural_fit ?? null),
                'predicted_success' => $this->text($result->predicted_success ?? null),
                'overall_fit_score' => $this->whole($result->overall_fit_score ?? null),
                'ranking_score' => $this->whole($result->ranking_score ?? null),
                'recommendation' => $this->text($result->recommendation ?? null),
            ],
            'review' => $review === null ? null : [
                'ai_score' => is_numeric($review->ai_score ?? null) ? (float) $review->ai_score : null,
                'keywords_matched' => $this->text($review->keywords_matched ?? null),
                'comments' => $this->text($review->comments ?? null),
                'reviewed_by' => $reviewer,
                'reviewed_at' => $review->reviewed_at ?? null,
            ],
        ];
    }

    /** The newest live row of a table keyed on one column inside the organisation, or null (also when the table is not on this host). */
    private function latestRow(string $table, string $keyColumn, int $key, int $tenantId): ?object
    {
        if (! RecordSchema::hasTable($table) || ! RecordSchema::hasColumn($table, $keyColumn) || ! RecordSchema::hasColumn($table, 'sub_institute_id')) {
            return null;
        }

        $query = DB::table($table)->where($keyColumn, $key)->where('sub_institute_id', $tenantId);

        if (RecordSchema::hasColumn($table, 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        return $query->orderByDesc('id')->first();
    }

    // ── the rounds (tests) ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Every round of the application, oldest first, each from its CURRENT sitting.
     *
     * @return list<array<string, mixed>>
     */
    private function roundsOf(int $applicationId, int $tenantId, bool $hr, bool $keepInternal = false): array
    {
        if (! RecordSchema::hasTable('talent_candidate_assessments')) {
            return [];
        }

        $query = DB::table('talent_candidate_assessments')->where('application_id', $applicationId)->where('sub_institute_id', $tenantId);

        if (RecordSchema::hasColumn('talent_candidate_assessments', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        $sittings = $query->orderBy('id')->get();

        if ($sittings->isEmpty()) {
            return [];
        }

        // one read for each of the things every sitting needs
        $blueprints = $this->keyedRows('talent_assessment_blueprints', $sittings->pluck('blueprint_id')->all(), $tenantId);
        $papers = $this->keyedRows('competency_assessment_test', $sittings->pluck('test_id')->all(), $tenantId);
        $attempts = $this->keyedRows('competency_assessment_attempt', $sittings->pluck('attempt_id')->all(), $tenantId);
        $scores = $this->competencyRows($sittings->pluck('id')->all(), $tenantId);

        $groups = [];
        foreach ($sittings as $sitting) {
            $groups[max(1, (int) ($sitting->round_no ?? 1))][] = $sitting;
        }
        ksort($groups);

        $rounds = [];
        foreach ($groups as $roundNo => $list) {
            usort($list, static fn (object $a, object $b): int => [(int) ($a->attempt_no ?? 1), (int) $a->id] <=> [(int) ($b->attempt_no ?? 1), (int) $b->id]);

            // the current attempt is the newest one that was not superseded by a retake
            $current = null;
            foreach (array_reverse($list) as $candidate) {
                if (empty($candidate->superseded_at ?? null)) {
                    $current = $candidate;
                    break;
                }
            }
            $current ??= end($list);
            $earlier = array_values(array_filter($list, static fn (object $s): bool => (int) $s->id !== (int) $current->id));

            $round = $this->roundOf($current, $earlier, (int) $roundNo, $blueprints, $papers, $attempts, $scores, $tenantId, $hr);

            if (! $keepInternal) {
                $round = array_filter($round, static fn (string $key): bool => ! str_starts_with($key, '_'), ARRAY_FILTER_USE_KEY);
            }

            $rounds[] = $round;
        }

        return $rounds;
    }

    /**
     * One round from its current sitting.
     *
     * @param  list<object>  $earlier  the sittings this one replaced (a retake), oldest first
     * @param  array<int, object>  $blueprints
     * @param  array<int, object>  $papers
     * @param  array<int, object>  $attempts
     * @param  array<int, list<array<string, mixed>>>  $scores  the per-competency rows, by sitting
     * @return array<string, mixed>
     */
    private function roundOf(object $sitting, array $earlier, int $roundNo, array $blueprints, array $papers, array $attempts, array $scores, int $tenantId, bool $hr): array
    {
        $blueprint = $blueprints[(int) ($sitting->blueprint_id ?? 0)] ?? null;
        $paper = $papers[(int) ($sitting->test_id ?? 0)] ?? null;
        // a paper that was removed afterwards no longer names the round (the screen has always read it that way)
        $paper = ($paper !== null && empty($paper->deleted_at)) ? $paper : null;
        $attempt = $attempts[(int) ($sitting->attempt_id ?? 0)] ?? null;
        $state = in_array($sitting->status ?? null, ['invited', 'started', 'submitted', 'graded'], true) ? (string) $sitting->status : 'invited';

        // WHICH PERSON KEY THE ANSWERS ARE STORED UNDER: the attempt's own, which is what the marking and the roll-up read; before an attempt exists the key the sitting's answers WILL be stored under
        // (CandidateAssessmentService::engineKey: the sitting's own id when it has a test number, otherwise the candidate's number, as ever).
        $engineUser = $attempt !== null && isset($attempt->user_id) ? (int) $attempt->user_id : CandidateAssessmentService::engineKey($sitting);

        $score = is_numeric($sitting->score ?? null) ? (float) $sitting->score : null;
        $max = is_numeric($sitting->max_score ?? null) ? (float) $sitting->max_score : null;
        $stored = is_numeric($sitting->percent ?? null) ? (float) $sitting->percent : null;
        // the percent the decision was taken on is the marks over the marks (unrounded); the stored two-decimal percent is what a screen shows
        $exact = ($score !== null && $max !== null && $max > 0) ? $score / $max * 100 : $stored;
        $qualified = ($sitting->qualified ?? null) === null ? null : (bool) $sitting->qualified;
        $bar = $this->passPercent($sitting, $blueprint, $max);

        $competencies = $scores[(int) $sitting->id] ?? [];
        $kind = $this->kindOf($sitting, $blueprint, $competencies);

        $band = $this->bandOf($state, $qualified, $exact, $bar);

        $rows = [];
        foreach ($competencies as $competency) {
            $required = $competency['required_level'];
            $level = $competency['level'];
            $rows[] = [
                'competency_id' => $competency['competency_id'],
                'name' => $competency['name'],
                'required_level' => $required,
                'level' => $level,
                // the levels short of the requirement (0 = met), or null when either side is not known: a competency not measured yet has no gap
                'gap' => ($level === null || $required === null) ? null : max(0, $required - $level),
                'mandatory' => $competency['mandatory'],
            ] + ($hr ? ['score_percent' => $competency['score_percent'], 'measured_items' => $competency['measured_items']] : []);
        }

        $round = [
            'round_no' => $roundNo,
            'name' => $this->text($blueprint->title ?? null) ?? $this->text($paper->title ?? null) ?? ('Test ' . $roundNo),
            'kind' => $kind,
            'state' => $state,
            'band' => $band,
            'competencies' => $rows,
            'probes' => $this->probesOf($sitting, $rows, $engineUser, $tenantId),
        ];

        if (! $hr) {
            return $round;
        }

        $responses = $this->responseFigures($sitting, $engineUser, $tenantId);
        $limitMinutes = $paper->time_limit_minutes ?? $blueprint->time_limit_minutes ?? null;
        $taken = $this->secondsBetween($attempt->started_at ?? null, $attempt->submitted_at ?? ($sitting->submitted_at ?? null));
        $overtime = ($taken !== null && is_numeric($limitMinutes) && (int) $limitMinutes > 0) ? max(0, $taken - (int) $limitMinutes * 60) : null;
        $expired = in_array($state, ['invited', 'started'], true) && ($sitting->token_used_at ?? null) === null && ! empty($sitting->token_expires_at) && strtotime((string) $sitting->token_expires_at) < now()->getTimestamp();

        // THE SERVER'S CLOCK AND THE INTEGRITY HINTS (wave 4, slice S7b), for HR only. The start above is the REAL one (the attempt's: Start was pressed, or the first answer was saved). A sitting that carries a
        // deadline measures its overtime against it, so a time HR extended does not read as overtime; one that does not keeps the old rule. `timed_out` = handed in after the deadline plus the grace (a test
        // the sweeper closed is always that); `time_extended` = the deadline is later than the real start plus the limit. A HINT, never a verdict: nothing here decides, holds back or lowers anything.
        $deadline = AssessmentClock::at($sitting->deadline_at ?? null);
        $handedInAt = AssessmentClock::at($attempt->submitted_at ?? ($sitting->submitted_at ?? null));
        $timedOut = $handedInAt !== null && AssessmentClock::isPastGrace($deadline, $handedInAt);
        $extended = AssessmentClock::isExtended($deadline, AssessmentClock::at($attempt->started_at ?? null), AssessmentClock::limitMinutes($sitting, $paper));
        $integrity = AssessmentIntegrity::figures($sitting);
        if ($deadline !== null && $handedInAt !== null) {
            $overtime = max(0, $handedInAt->getTimestamp() - $deadline->getTimestamp());
        }

        $flags = [];
        if ($responses['awaiting'] > 0) {
            $flags[] = 'awaiting_marks';
        }
        if ($bar === null) {
            $flags[] = 'no_pass_mark';
        }
        if ($expired) {
            $flags[] = 'link_expired';
        }
        if ($timedOut) {
            $flags[] = 'timed_out';
        }
        if ($extended) {
            $flags[] = 'time_extended';
        }
        if ($integrity['left_page'] > 0) {
            $flags[] = 'left_page';
        }
        if ($integrity['pasted'] > 0) {
            $flags[] = 'pasted';
        }

        return $round + [
            'sitting_id' => (int) $sitting->id,
            'attempt_no' => max(1, (int) ($sitting->attempt_no ?? 1)),
            'attempts' => array_map(fn (object $old): array => [
                'sitting_id' => (int) $old->id,
                'attempt_no' => max(1, (int) ($old->attempt_no ?? 1)),
                'state' => in_array($old->status ?? null, ['invited', 'started', 'submitted', 'graded'], true) ? (string) $old->status : 'invited',
                'percent' => is_numeric($old->percent ?? null) ? (float) $old->percent : null,
                'qualified' => ($old->qualified ?? null) === null ? null : (bool) $old->qualified,
                'submitted_at' => $old->submitted_at ?? null,
            ], $earlier),
            'score' => $score,
            'max_score' => $max,
            'percent' => $stored ?? ($exact === null ? null : round($exact, 2)),
            'pass_percent' => $bar === null ? null : round($bar, 2),
            'margin' => ($exact === null || $bar === null) ? null : round($exact - $bar, 2),
            'qualified' => $qualified,
            'qualification_marks' => is_numeric($blueprint->qualification_marks ?? null) ? (int) $blueprint->qualification_marks : null,
            'weight' => is_numeric($sitting->weight ?? null) ? (float) $sitting->weight : (is_numeric($blueprint->weight ?? null) ? (float) $blueprint->weight : 1.0),
            'fit_percent' => is_numeric($sitting->fit_percent ?? null) ? (float) $sitting->fit_percent : null,
            'strategy' => $this->text($sitting->strategy ?? null),
            'title' => $this->text($paper->title ?? null),
            'invited_at' => $sitting->invited_at ?? null,
            'submitted_at' => $sitting->submitted_at ?? null,
            'graded_at' => $sitting->graded_at ?? null,
            'expires_at' => $sitting->token_expires_at ?? null,
            'link_used' => ($sitting->token_used_at ?? null) !== null,
            'time_taken_s' => $taken,
            'overtime_s' => $overtime,
            // the limit that was ENFORCED for this sitting (frozen on it; null = untimed), so HR's screen can say "Time taken 14 min of 20" and not only "Over by 2 min"
            'time_limit_minutes' => AssessmentClock::limitMinutes($sitting, $paper),
            'marked_by' => $responses['marked_by'],
            'awaiting' => $responses['awaiting'],
            'flags' => $flags,
            // how many times the candidate's page lost focus and how many times something was pasted (hints for a person to read: zeros when nothing was recorded or the host has not the columns)
            'integrity' => $integrity,
            '_attempt_id' => ! empty($sitting->attempt_id) ? (int) $sitting->attempt_id : null,
            '_test_id' => ! empty($sitting->test_id) ? (int) $sitting->test_id : null,
            '_engine_user' => $engineUser,
            '_blueprint_id' => ! empty($sitting->blueprint_id) ? (int) $sitting->blueprint_id : null,
        ];
    }

    /**
     * The bar a sitting was judged on, as a percent: the sitting's own frozen `pass_percent` (slice S3) when it has one, else the template's pass mark in marks over the sitting's own maximum
     * (what `finaliseAndShortlist` compares), else NULL (no template, so nothing was decided).
     */
    private function passPercent(object $sitting, ?object $blueprint, ?float $max): ?float
    {
        if (is_numeric($sitting->pass_percent ?? null)) {
            return (float) $sitting->pass_percent;
        }

        // a sitting with a test number whose own bar is missing falls back on its template's; a sitting made before test numbers was judged on the template's MARKS, whatever percent the template says today
        if (! empty($sitting->round_no ?? null) && is_numeric($blueprint->pass_percent ?? null)) {
            return (float) $blueprint->pass_percent;
        }

        if (! is_numeric($blueprint->qualification_marks ?? null)) {
            return null;
        }

        $denominator = ($max !== null && $max > 0) ? $max : (is_numeric($blueprint->total_marks ?? null) ? (float) $blueprint->total_marks : null);

        return ($denominator !== null && $denominator > 0) ? (float) $blueprint->qualification_marks / $denominator * 100 : null;
    }

    /**
     * strong / meets / borderline / below / pending. Pending is "nothing was decided": not graded, an answer still waiting for a person (the sitting holds at "submitted" with no pass or
     * fail), or no bar to compare with.
     */
    private function bandOf(string $state, ?bool $qualified, ?float $percent, ?float $bar): string
    {
        if ($state !== 'graded' || $qualified === null || $percent === null || $bar === null) {
            return 'pending';
        }

        // rounded so that 14.999999 over the bar (floating point) reads as the 15 it is
        $margin = round($percent - $bar, 4);

        return match (true) {
            $margin >= self::STRONG_POINTS => 'strong',
            $margin >= 0 => 'meets',
            $margin >= -self::BORDERLINE_POINTS => 'borderline',
            default => 'below',
        };
    }

    /**
     * `competency` or `simple`. A template that says so (the column slice S3 adds) decides; until then a paper is of the competency kind when its sitting says so or carries per-competency rows.
     *
     * @param  list<array<string, mixed>>  $competencies
     */
    private function kindOf(object $sitting, ?object $blueprint, array $competencies): string
    {
        $declared = strtolower(trim((string) ($blueprint->kind ?? '')));

        if (in_array($declared, ['simple', 'competency'], true)) {
            return $declared;
        }

        return (($sitting->strategy ?? null) === 'competency' || $competencies !== []) ? 'competency' : 'simple';
    }

    /**
     * Rows of a table by id inside the organisation, keyed by id (deleted ones included: a sitting still points at the template and the paper it was given).
     *
     * @param  list<mixed>  $ids
     * @return array<int, object>
     */
    private function keyedRows(string $table, array $ids, int $tenantId): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', array_filter($ids, static fn ($id): bool => $id !== null && $id !== '')))));

        if ($ids === [] || ! RecordSchema::hasTable($table)) {
            return [];
        }

        $out = [];
        foreach (DB::table($table)->whereIn('id', $ids)->where('sub_institute_id', $tenantId)->get() as $row) {
            $out[(int) $row->id] = $row;
        }

        return $out;
    }

    /**
     * The per-competency rows of the sittings (`talent_candidate_competency_scores`), as the roll-up kept them; empty on a host that has not that table.
     *
     * @param  list<mixed>  $sittingIds
     * @return array<int, list<array<string, mixed>>>
     */
    private function competencyRows(array $sittingIds, int $tenantId): array
    {
        if ($sittingIds === [] || ! CandidateCompetencyRollup::available()) {
            return [];
        }

        $rows = DB::table(CandidateCompetencyRollup::TABLE)
            ->whereIn('candidate_assessment_id', array_map('intval', $sittingIds))->where('sub_institute_id', $tenantId)
            ->orderByDesc('is_mandatory')->orderByDesc('required_level')->orderBy('competency_name')->orderBy('id')
            ->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->candidate_assessment_id][] = [
                'competency_id' => (int) $row->competency_id,
                'name' => (string) $row->competency_name,
                'required_level' => $row->required_level === null ? null : (int) $row->required_level,
                'level' => $row->level === null ? null : (int) $row->level,
                'mandatory' => (bool) $row->is_mandatory,
                'score_percent' => $row->score_percent === null ? null : (float) $row->score_percent,
                'measured_items' => (int) $row->measured_items,
            ];
        }

        return $out;
    }

    // ── the probes ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * What an interviewer can ask about, per competency the candidate is BELOW the required level in, built the same way every time and without a model:
     *   1. up to three of the organisation's own authored level descriptions (`ProficiencyDescriptions::forCompetencies`), from the required level downwards to the first level the
     *      candidate has not shown;
     *   2. else the labels of the paper's items on that competency that the candidate lost marks on, the most marks lost first.
     * A round that carries no competency has no probes; a competency not measured yet has none either (nothing is known to be below).
     *
     * @param  list<array<string, mixed>>  $competencies  the round's competency rows
     * @return list<array{competency: string, topics: list<string>}>
     */
    private function probesOf(object $sitting, array $competencies, ?int $engineUser, int $tenantId): array
    {
        $below = [];
        foreach ($competencies as $competency) {
            if ($competency['level'] !== null && $competency['required_level'] !== null && $competency['level'] < $competency['required_level']) {
                $below[] = $competency;
            }
        }

        if ($below === []) {
            return [];
        }

        $ids = array_map(static fn (array $c): int => (int) $c['competency_id'], $below);
        $authored = (RecordSchema::hasTable('competency_proficiency_levels') && RecordSchema::hasTable('competency'))
            ? ProficiencyDescriptions::forCompetencies($ids, $tenantId)
            : [];

        $labels = null;
        $probes = [];

        foreach ($below as $competency) {
            $id = (int) $competency['competency_id'];
            $topics = [];

            // the levels from the requirement down to the first one the candidate has not shown
            for ($level = (int) $competency['required_level']; $level > (int) $competency['level'] && count($topics) < self::SUMMARY_LIMIT; $level--) {
                $text = $this->clip($authored[$id][$level] ?? null, 240);
                if ($text !== null) {
                    $topics[] = $text;
                }
            }

            if ($topics === []) {
                $labels ??= $this->lostMarkLabels($sitting, $engineUser, $tenantId);
                $topics = array_slice($labels[$id] ?? [], 0, self::SUMMARY_LIMIT);
            }

            if ($topics !== []) {
                $probes[] = ['competency' => (string) $competency['name'], 'topics' => array_values($topics)];
            }
        }

        return $probes;
    }

    /**
     * Per competency, the labels of the paper's items the candidate lost marks on, the most lost first. An answer still waiting for a mark is left out (nothing is known to be lost); a question
     * left unanswered counts as all its marks lost, exactly as it does in the total.
     *
     * @return array<int, list<string>> competency id => labels
     */
    private function lostMarkLabels(object $sitting, ?int $engineUser, int $tenantId): array
    {
        if ($engineUser === null || empty($sitting->test_id) || ! RecordSchema::hasTable('competency_assessment_question') || ! RecordSchema::hasTable('competency_assessment_response')) {
            return [];
        }

        $rows = DB::table('competency_assessment_question as q')
            ->leftJoin('competency_assessment_response as r', function ($join) use ($engineUser, $tenantId) {
                $join->on('r.question_id', '=', 'q.id')
                    ->where('r.user_id', '=', $engineUser)
                    ->where('r.subject_type', '=', 'candidate')
                    ->where('r.sub_institute_id', '=', $tenantId);
            })
            ->where('q.test_id', $sitting->test_id)->where('q.sub_institute_id', $tenantId)
            ->get(['q.kasba_item_id', 'q.cited_item_label', 'q.cited_competency_id', 'q.max_score', 'r.score', 'r.answered_at']);

        $itemRows = [];
        if (RecordSchema::hasTable('competency_kasba_item')) {
            $itemIds = $rows->pluck('kasba_item_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
            foreach ($itemIds === [] ? [] : DB::table('competency_kasba_item')->where('sub_institute_id', $tenantId)->whereIn('id', $itemIds)->get(['id', 'competency_id', 'item_label']) as $item) {
                $itemRows[(int) $item->id] = $item;
            }
        }

        $lost = [];
        foreach ($rows as $row) {
            $item = $itemRows[(int) ($row->kasba_item_id ?? 0)] ?? null;
            $competencyId = (int) ($row->cited_competency_id ?: ($item->competency_id ?? 0));
            $label = $this->text($row->cited_item_label ?? null) ?? $this->text($item->item_label ?? null);

            if ($competencyId <= 0 || $label === null) {
                continue;
            }

            if ($row->score !== null) {
                $missed = (float) $row->max_score - (float) $row->score;
            } elseif ($row->answered_at === null) {
                $missed = (float) $row->max_score;
            } else {
                continue;
            }

            if ($missed > 0) {
                $lost[$competencyId][$label] = ($lost[$competencyId][$label] ?? 0.0) + $missed;
            }
        }

        $out = [];
        foreach ($lost as $competencyId => $byLabel) {
            $labels = array_keys($byLabel);
            usort($labels, static fn (string $a, string $b): int => [$byLabel[$b], $a] <=> [$byLabel[$a], $b]);
            $out[$competencyId] = array_values(array_map(fn (string $label): string => $this->clip($label, 160) ?? $label, $labels));
        }

        return $out;
    }

    /**
     * HR's figures from the answers of a sitting: how many were marked by the machine rules (`auto`), by the model (`ai`) and by a person (`manual`), and how many were answered but still
     * wait for a mark. Counts only; no answer text leaves this method.
     *
     * @return array{marked_by: array{auto: int, ai: int, manual: int}, awaiting: int}
     */
    private function responseFigures(object $sitting, ?int $engineUser, int $tenantId): array
    {
        $figures = ['marked_by' => ['auto' => 0, 'ai' => 0, 'manual' => 0], 'awaiting' => 0];

        if ($engineUser === null || empty($sitting->test_id) || ! RecordSchema::hasTable('competency_assessment_response')) {
            return $figures;
        }

        $rows = DB::table('competency_assessment_response')
            ->where('sub_institute_id', $tenantId)->where('test_id', $sitting->test_id)
            ->where('user_id', $engineUser)->where('subject_type', 'candidate')
            ->get(['score', 'scored_by', 'answered_at']);

        foreach ($rows as $row) {
            if ($row->score === null) {
                if ($row->answered_at !== null) {
                    $figures['awaiting']++;
                }

                continue;
            }

            $by = in_array($row->scored_by, ['auto', 'ai', 'manual'], true) ? $row->scored_by : 'manual';
            $figures['marked_by'][$by]++;
        }

        return $figures;
    }

    // ── the assessment block ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  list<array<string, mixed>>  $rounds
     * @return array<string, mixed>
     */
    private function assessmentBlock(array $rounds, ?object $posting, int $tenantId): array
    {
        $plan = $this->plannedRounds($posting, $tenantId);
        $total = max(count($rounds), count($plan));

        // PASSED = at or over the bar (strong, meets): the band is the one place that reads "passed" for both audiences
        $passed = [];
        foreach ($rounds as $round) {
            if (in_array($round['band'], ['strong', 'meets'], true)) {
                $passed[(int) $round['round_no']] = true;
            }
        }

        // every test of the plan has a current passed sitting (a role with no plan: every test the candidate sat); a test that was never sent, or not passed, keeps this false
        $required = $plan !== [] ? $plan : array_map(static fn (array $round): int => (int) $round['round_no'], $rounds);

        return [
            'rounds_total' => $total,
            'complete' => $required !== [] && array_diff($required, array_keys($passed)) === [],
            'rounds' => $rounds,
        ];
    }

    /**
     * The test numbers of the role's plan (the active templates of the posting's job role), in order: [] when the role has none, [1] or [1, 2, ...] otherwise. A host without the round columns has no
     * numbers on its templates: they are counted off in the order they were made.
     *
     * @return list<int>
     */
    private function plannedRounds(?object $posting, int $tenantId): array
    {
        if ($posting === null || empty($posting->jobrole_id) || ! RecordSchema::hasTable('talent_assessment_blueprints')) {
            return [];
        }

        $query = DB::table('talent_assessment_blueprints')->where('sub_institute_id', $tenantId)->where('jobrole_id', $posting->jobrole_id)->where('is_active', 1);

        if (RecordSchema::hasColumn('talent_assessment_blueprints', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        if (! RecordSchema::hasColumn('talent_assessment_blueprints', 'round_no')) {
            return $query->count() > 0 ? range(1, (int) $query->count()) : [];
        }

        $numbers = $query->orderBy('round_no')->pluck('round_no')->map(static fn ($no): int => max(1, (int) $no))->unique()->values()->all();

        return array_values($numbers);
    }

    // ── the verdict ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The shortlist decision, or NULL on a host without the five columns (the migration has not run: there is no decision to show and none can be made).
     *
     * @param  list<array<string, mixed>>  $rounds
     * @return array<string, mixed>|null
     */
    private function verdictBlock(object $application, array $rounds, string $status, bool $complete, int $tenantId, bool $hr, array $planned = []): ?array
    {
        if (! ShortlistVerdict::available()) {
            return null;
        }

        $value = $application->shortlist_verdict ?? null;
        $value = in_array($value, ShortlistVerdict::DECISIONS, true) ? (string) $value : null;

        $block = [
            'value' => $value,
            'label' => ShortlistVerdict::label($value),
            'reason' => $value === null ? null : $this->text($application->shortlist_reason ?? null),
        ];

        if (! $hr) {
            return $block;
        }

        $decider = ! empty($application->shortlist_by) ? (int) $application->shortlist_by : null;
        [$needs, $why] = $this->needsDecision($value, $rounds, $status, $complete, $planned);

        return $block + [
            'source' => $value === null ? null : $this->text($application->shortlist_source ?? null),
            'by' => ($value !== null && $decider !== null) ? ($this->userNames([$decider], $tenantId)[$decider] ?? null) : null,
            'at' => $value === null ? null : ($application->shortlist_at ?? null),
            'needs_decision' => $needs,
            'why' => $why,
        ];
    }

    /**
     * Is a person's decision wanted? Only while there is none, and only when a current sitting did not qualify, or every test of the plan was sat and passed and the application is still in
     * Assessment (the automatic move did not happen). A pass with a test still to come wants nobody yet. Derived, never stored.
     *
     * @param  list<array<string, mixed>>  $rounds
     * @return array{0: bool, 1: list<string>}
     */
    public function needsDecision(?string $value, array $rounds, string $status, bool $complete, array $planned = []): array
    {
        if ($value !== null) {
            return [false, []];
        }

        $why = [];
        $passedEvery = $rounds !== [];
        $sat = [];

        foreach ($rounds as $round) {
            $sat[(int) $round['round_no']] = true;

            if (($round['qualified'] ?? null) === false) {
                $why[] = $round['name'] . ' is below the pass mark.';
            }

            if (($round['qualified'] ?? null) !== true) {
                $passedEvery = false;
            }
        }

        // ON A HOST WITH THE AUTOMATIC CHAIN a passed test whose next test was never sent is waiting for a person: the rule did not send it (a pass close to the bar, an answer marked by the model,
        // the switch off, or a test that could not be sent). A host without it has no rule that could have, so a pass with a test still to come wants nobody there.
        if ($why === [] && RoundSchema::blueprints()) {
            foreach ($rounds as $round) {
                if (($round['qualified'] ?? null) !== true) {
                    continue;
                }

                foreach ($planned as $number) {
                    if ($number > (int) $round['round_no'] && ! isset($sat[$number])) {
                        $why[] = $round['name'] . ' is passed and the next test has not been sent.';
                        break 2;
                    }
                }
            }
        }

        if ($why === [] && $complete && $passedEvery && strcasecmp(trim($status), 'Assessment') === 0) {
            $why[] = count($rounds) === 1 ? 'Passed the test and is still in Assessment.' : 'Passed every test and is still in Assessment.';
        }

        return [$why !== [], $why];
    }

    // ── the interviews ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * The interviews of the application, oldest first. `interview_no` is the schedule's own counter ("Interview N"); `is_mine` is true when the reader is on the panel (null reader: never).
     *
     * @return list<array<string, mixed>>
     */
    private function interviewsBlock(object $application, int $tenantId, ?int $viewerUserId, bool $hr): array
    {
        if (! RecordSchema::hasTable('talent_interview_schedules')) {
            return [];
        }

        $query = DB::table('talent_interview_schedules')
            // the application's id is kept as text on some hosts and as a number on others: compared as text
            ->where('applicant_id', (string) $application->id)->where('sub_institute_id', $tenantId);

        if (RecordSchema::hasColumn('talent_interview_schedules', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        $schedules = $query->orderBy('id')->get()
            ->sortBy(fn (object $row): array => [$this->day($row->interview_date ?? null) ?? '9999-99-99', (int) $row->id])
            ->values();

        if ($schedules->isEmpty()) {
            return [];
        }

        $counts = $hr ? $this->feedbackCounts($schedules->all(), (int) $application->id, $tenantId) : [];
        $names = [];
        if ($hr) {
            $everyone = [];
            foreach ($schedules as $row) {
                $everyone = array_merge($everyone, self::interviewerIds($row->interviewer_id ?? null));
            }
            $names = $this->userNames(array_values(array_unique($everyone)), $tenantId);
        }

        $out = [];
        foreach ($schedules as $position => $row) {
            $ids = self::interviewerIds($row->interviewer_id ?? null);
            $number = (int) ($row->round_no ?? 0);
            $time = trim((string) ($row->time ?? ''));
            $status = trim((string) ($row->status ?? ''));

            $entry = [
                'interview_no' => $number > 0 ? $number : $position + 1,
                'date' => $this->day($row->interview_date ?? null),
                'time' => $time !== '' ? substr($time, 0, 5) : null,
                'status' => $status !== '' ? $status : 'Scheduled',
                'is_mine' => $viewerUserId !== null && in_array($viewerUserId, $ids, true),
            ];

            if ($hr) {
                $entry['interviewers'] = array_values(array_map(
                    static fn (int $id): array => ['id' => $id, 'name' => $names[$id] ?? null],
                    $ids,
                ));
                $entry['feedback_count'] = $counts[(int) $row->id] ?? 0;
            }

            $out[] = $entry;
        }

        return $out;
    }

    /**
     * The person numbers on an interview's panel: InterviewRoster::parse(), the ONE parser of the `interviewer_id` column (it reads a JSON list of numbers or digit strings, the older comma text, a
     * single number and `{id}` records; whole numbers only, so 12 never matches 112). The pack used to keep a private copy of it.
     *
     * @return list<int>
     */
    private static function interviewerIds(mixed $raw): array
    {
        return InterviewRoster::parse($raw);
    }

    /**
     * How many scorecards each interview has, as feedback attaches today: a scorecard has no interview of its own (only the job, the candidate and the panel), and `storeFeedback` settles
     * the LATEST interview of that job, candidate and panel. So the count goes to the latest schedule of each panel and the earlier ones of the same panel show 0.
     *
     * @param  list<object>  $schedules
     * @return array<int, int> schedule id => scorecards
     */
    private function feedbackCounts(array $schedules, int $applicationId, int $tenantId): array
    {
        // A host that has the scorecard migrations counts the scorecards that are IN, per interview they were written for (InterviewScorecardStats, slice S4): a draft is not a scorecard and a
        // scorecard belongs to its own interview. An older host keeps the count below (a panel's rows handed to its latest interview).
        $submitted = InterviewScorecardStats::submittedByInterview($applicationId, $tenantId);

        if ($submitted !== null) {
            $own = [];
            foreach ($schedules as $schedule) {
                $own[(int) $schedule->id] = $submitted[(int) $schedule->id] ?? 0;
            }

            return $own;
        }

        if (! RecordSchema::hasTable('talent_evaluation_form') || ! RecordSchema::hasColumn('talent_evaluation_form', 'panel_id')) {
            return [];
        }

        $query = DB::table('talent_evaluation_form')->where('candidate_id', $applicationId)->where('sub_institute_id', $tenantId);

        if (RecordSchema::hasColumn('talent_evaluation_form', 'deleted_at')) {
            $query->whereNull('deleted_at');
        }

        $byPanel = [];
        foreach ($query->get(['panel_id']) as $row) {
            if ($row->panel_id !== null) {
                $byPanel[(int) $row->panel_id] = ($byPanel[(int) $row->panel_id] ?? 0) + 1;
            }
        }

        $latest = [];
        foreach ($schedules as $schedule) {
            if (! empty($schedule->panel_id)) {
                $latest[(int) $schedule->panel_id] = max($latest[(int) $schedule->panel_id] ?? 0, (int) $schedule->id);
            }
        }

        $out = [];
        foreach ($latest as $panelId => $scheduleId) {
            $out[$scheduleId] = $byPanel[$panelId] ?? 0;
        }

        return $out;
    }

    // ── HR only ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * How many scorecards the interviewers have filed for this candidate. The table has no author or round yet, so a count is all there is.
     *
     * @return array{available: bool, count: int}
     */
    private function scorecardsBlock(int $applicationId, int $tenantId): array
    {
        // The scorecards that are IN (an author, submitted), and the old feedback rows from before a scorecard had an author, by the one definition (InterviewScorecardStats, slice S4). A host that has
        // not run the scorecard migrations keeps what this block always counted: every feedback row, `old` 0.
        return InterviewScorecardStats::block($applicationId, $tenantId);
    }

    /**
     * A pointer to the candidate's offer (the newest), never its terms: the id and the status.
     *
     * @return array{id: int, status: string}|null
     */
    private function offerBlock(int $applicationId, int $tenantId): ?array
    {
        $offer = $this->latestRow('talent_offers', 'application_id', $applicationId, $tenantId);

        return $offer === null ? null : ['id' => (int) $offer->id, 'status' => (string) ($offer->status ?? '')];
    }

    /**
     * THE LAST LINES THE AUDIT LEDGER HAS FOR THIS APPLICATION, newest first, at most HISTORY_LIMIT, through the audit's own read layer (AuditQuery with the reader's AuditViewer): this class
     * keeps no log of its own and asks the layer who may read a record's history. That layer lets only the administrator and the auditor read the history of a record that is not a person
     * (`AuditViewer::canViewHistoryOf`), so for any other reader (HR, a recruiter) the answer is an empty list, never a widened one. A failure to read it never fails the report.
     *
     * @return list<array{at: string, action: ?string, who: ?string, summary: ?string, outcome: string}>
     */
    private function historyBlock(int $applicationId, int $tenantId, ?int $viewerUserId): array
    {
        if ($viewerUserId === null || $viewerUserId <= 0 || ! RecordSchema::hasTable('g2g_event')) {
            return [];
        }

        try {
            $viewer = new AuditViewer($viewerUserId, $tenantId, RoleKey::forUserId($viewerUserId));

            if (! $viewer->canViewHistoryOf('job_application', $applicationId)) {
                return [];
            }

            $page = (new AuditQuery($viewer))->page(['subject_type' => 'job_application', 'subject_id' => $applicationId, 'limit' => self::HISTORY_LIMIT], 'history');
        } catch (\Throwable) {
            return [];
        }

        $lines = [];
        foreach (array_slice((array) ($page['entries'] ?? []), 0, self::HISTORY_LIMIT) as $entry) {
            $lines[] = [
                'at' => (string) ($entry['occurred_at'] ?? ''),
                'action' => $this->text($entry['action']['label'] ?? null),
                'who' => $this->text($entry['actor']['name'] ?? null),
                'summary' => $this->text($entry['summary'] ?? null),
                'outcome' => (string) ($entry['outcome'] ?? 'success'),
            ];
        }

        return $lines;
    }

    // ── small readers ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Display names of people of the organisation: person number => "First Last". A person who was disabled since keeps their name (a decision stays attributed).
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function userNames(array $ids, int $tenantId): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        if ($ids === [] || ! RecordSchema::hasTable('tbluser')) {
            return [];
        }

        $out = [];
        foreach (DB::table('tbluser')->where('sub_institute_id', $tenantId)->whereIn('id', $ids)->get(['id', 'first_name', 'last_name']) as $user) {
            $name = trim(trim((string) $user->first_name) . ' ' . trim((string) $user->last_name));
            if ($name !== '') {
                $out[(int) $user->id] = $name;
            }
        }

        return $out;
    }

    private function text(mixed $value): ?string
    {
        if ($value === null || ! is_scalar($value)) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    private function whole(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /** A text cut to `$limit` characters with an ellipsis, or null for blank. */
    private function clip(mixed $value, int $limit): ?string
    {
        $text = $this->text($value);

        if ($text === null) {
            return null;
        }

        $text = (string) preg_replace('/\s+/u', ' ', $text);

        return mb_strlen($text) > $limit ? rtrim(mb_substr($text, 0, $limit - 1)) . '…' : $text;
    }

    /** The calendar day (Y-m-d) of a date or datetime value, or null. */
    private function day(mixed $value): ?string
    {
        $text = $this->text($value);

        return ($text !== null && preg_match('/^\d{4}-\d{2}-\d{2}/', $text) === 1) ? substr($text, 0, 10) : null;
    }

    /** Whole seconds from one datetime to another, or null when either is missing or the order is wrong. */
    private function secondsBetween(mixed $from, mixed $to): ?int
    {
        if ($this->text($from) === null || $this->text($to) === null) {
            return null;
        }

        $a = strtotime((string) $from);
        $b = strtotime((string) $to);

        return ($a === false || $b === false || $b < $a) ? null : $b - $a;
    }

    /**
     * A text column that holds a list (skills, certifications) as a list of short strings: a JSON array, or text split at commas, semicolons, bars and line breaks (how the application form
     * and the screens read it).
     *
     * @return list<string>
     */
    private function listOf(mixed $value): array
    {
        $text = $this->text($value);

        if ($text === null) {
            return [];
        }

        $decoded = str_starts_with($text, '[') ? json_decode($text, true) : null;
        $parts = is_array($decoded) ? $decoded : preg_split('/[,;|\r\n]+/', $text);

        $out = [];
        foreach ((array) $parts as $part) {
            $item = is_scalar($part) ? $this->clip($part, 80) : null;
            if ($item !== null) {
                $out[$item] = true;
            }
        }

        return array_slice(array_keys($out), 0, 40);
    }

    /**
     * The first few entries of a JSON list of short texts (the screening's strengths and gaps), each cut short.
     *
     * @return list<string>
     */
    private function shortList(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;

        if (! is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded as $entry) {
            if (is_array($entry)) {
                $entry = $entry['name'] ?? $entry['skill'] ?? $entry['label'] ?? null;
            }
            $text = is_scalar($entry) ? $this->clip($entry, 160) : null;
            if ($text !== null) {
                $out[] = $text;
            }
            if (count($out) >= self::SUMMARY_LIMIT) {
                break;
            }
        }

        return $out;
    }
}
