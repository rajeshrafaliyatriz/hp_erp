<?php

namespace App\Http\Controllers\Api\Performance;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Competency\Concerns\ResolvesCompetencyGap;
use App\Http\Controllers\Api\Performance\Concerns\ResolvesPerformanceContext;
use App\Http\Controllers\Concerns\ResolvesEmployeeJobRole;
use App\Models\Performance\PerformanceReview;
use App\Services\Competency\GraphRagRetriever;
use App\Services\DeepSeekService;
use App\Services\Performance\CycleLock;
use App\Services\Performance\RatingScale;
use App\Support\SubjectAuthority;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Employee reviews - the screen's main table, the Review Board kanban and the
 * Employee Overview sidebar, plus the stage ladder and bulk actions.
 *
 * NOTE on `user_id`: on /api/performance/* it is the CONTEXT ACTOR. The employee
 * under review is set at launch time from the participant list and is never
 * writable here; filtering by employee uses `user_id_filter`.
 */
class PerformanceReviewController extends Controller
{
    use ResolvesPerformanceContext;
    // Phase 7.4 - the SAME required-vs-measured comparison and job-role
    // resolver CompetencyGapController/SkillMatchingController/
    // DevelopmentPlanController already use, reused here for explain()
    // rather than reimplemented.
    use ResolvesCompetencyGap;
    use ResolvesEmployeeJobRole;

    private const SORTABLE = [
        'employee', 'department', 'manager', 'stage', 'overall_rating',
        'status', 'due_date', 'created_at', 'updated_at',
    ];

    private const AUDIT_LABELS = [
        'stage'                  => 'Stage',
        'status'                 => 'Status',
        'self_rating'            => 'Self Rating',
        'manager_rating'         => 'Manager Rating',
        'calibrated_rating'      => 'Calibrated Rating',
        'overall_rating'         => 'Overall Rating',
        'potential_rating'       => 'Potential Rating',
        'self_comments'          => 'Self Comments',
        'manager_comments'       => 'Manager Comments',
        'due_date'               => 'Due Date',
        'manager_id'             => 'Manager',
        'is_draft'               => 'Draft',
    ];

    /** The stage at which the person a review is about writes their own part of it: the first of PerformanceReview::STAGES. */
    private const SELF_REVIEW_STAGE = 'self_review';

    /** The most characters the person's own comments on their review may have. */
    private const SELF_COMMENTS_LIMIT = 5000;

    /**
     * GET /api/performance/reviews
     *
     * The Employee List table: server search, department / manager / status /
     * stage filters, the More-Filters dimensions, sortable columns and paging.
     */
    public function index(Request $request)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $filters = $this->performanceFilters($request);
        ['page' => $page, 'per_page' => $perPage] = $this->performancePaging($request);
        [$sortBy, $sortDir] = $this->performanceSort($request, self::SORTABLE, 'due_date', 'asc');

        $query = $this->baseQuery($tenant, $filters, $context);

        /*
         * S10 - an employee sees their OWN reviews here, not the organisation's.
         *
         * Scoped rather than refused. An employee has a real interest in their
         * own review history and none in a colleague's, so a 403 would remove a
         * legitimate view to close an illegitimate one. An elevated caller is
         * not narrowed at all, so the query HR runs is unchanged.
         *
         * This also composes with `user_id_filter`: an employee who sends a
         * colleague's id gets `user_id = <colleague> AND user_id = <self>` and
         * therefore zero rows - silently, because that filter is what the
         * frontend's own "mine" tab sends from localStorage and a stale value
         * there must not lock anybody out.
         *
         * A reporting manager or a department head reads their TEAM's reviews and
         * the reviews that name them as the manager (23 Dec 2026, the owner's
         * "team nu"); until that day the list gave them only their own.
         */
        $this->scopePerformanceToReach($query, $context, 'r.user_id', 'r.manager_id');

        $total = (clone $query)->count('r.id');

        // Sorting on the joined display columns, not the raw ids.
        $orderColumn = match ($sortBy) {
            'employee'       => DB::raw('emp.first_name'),
            'department'     => DB::raw('dept.department'),
            'manager'        => DB::raw('mgr.first_name'),
            'overall_rating' => $this->ratingOrderColumn($context),
            default          => 'r.' . $sortBy,
        };

        $rows = $query
            ->orderBy($orderColumn, $sortDir)
            ->orderBy('r.id', 'desc')
            ->forPage($page, $perPage)
            ->get();

        // The points of every cycle on this page in ONE query, not one per row (the Employee's self-review screen reads `rating_scale` and `can_self_review` on each row).
        $scales = $this->ratingScalesOf($rows->pluck('cycle_id'));

        return $this->performanceResponse(
            $rows->map(fn ($row) => $this->presentRowFor($row, $context) + $this->selfReviewFieldsOf($row, $context, $scales))->all(),
            'Success',
            200,
            [
                'pagination' => [
                    'page'      => $page,
                    'per_page'  => $perPage,
                    'total'     => $total,
                    'last_page' => (int) max(1, ceil($total / $perPage)),
                ],
            ]
        );
    }

    /**
     * GET /api/performance/reviews/board
     *
     * The Review Board kanban: the same filtered set, grouped by stage. Each
     * column is capped (default 50) so a 600-employee cycle cannot dump every
     * row into the browser; `column_total` reports the true size.
     */
    public function board(Request $request)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $filters = $this->performanceFilters($request);
        $limit = min(200, max(10, (int) ($request->input('column_limit') ?: 50)));

        // Same scope as index(), applied to both of the board's queries so
        // the column counts cannot disagree with the cards under them.
        $scoped = function ($query) use ($context) {
            $this->scopePerformanceToReach($query, $context, 'r.user_id', 'r.manager_id');

            return $query;
        };

        $totals = $scoped($this->baseQuery($tenant, $filters, $context))
            ->select('r.stage', DB::raw('COUNT(*) as total'))
            ->groupBy('r.stage')
            ->pluck('total', 'stage');

        $columns = [];

        foreach (PerformanceReview::STAGES as $stage) {
            $rows = $scoped($this->baseQuery($tenant, array_merge($filters, ['stage' => $stage]), $context))
                ->orderBy('r.due_date')
                ->orderByDesc('r.id')
                ->limit($limit)
                ->get();

            $columns[] = [
                'stage'        => $stage,
                'stage_label'  => $this->stageLabel($stage),
                'column_total' => (int) ($totals[$stage] ?? 0),
                'truncated'    => (int) ($totals[$stage] ?? 0) > $rows->count(),
                'cards'        => $rows->map(fn ($row) => $this->presentRowFor($row, $context))->all(),
            ];
        }

        return $this->performanceResponse($columns);
    }

    /**
     * GET /api/performance/reviews/{id}
     *
     * The Employee Overview sidebar: employee bundle, the 5-step stepper, draft
     * ratings, the details grid and goal/decision counts for its inner tabs.
     */
    public function show(Request $request, $id)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];

        $row = $this->baseQuery($tenant, [])->where('r.id', $id)->first();

        if (!$row) {
            return $this->performanceError('Review not found', 404);
        }

        /*
         * The same row rule as update(), read-only.
         *
         * This HAS to allow the subject through, or the field-level write rule
         * is unusable: an employee cannot self-rate a review they are not
         * allowed to open. So the test is "is anything on this review yours to
         * change" - which is true for the subject, the row's manager and any
         * elevated caller, and false for a colleague.
         *
         * Asked of reviewFieldsOfCaller(), NOT of reviewWritableFields(): the first does not look at the stage. The person a review is about stops writing it
         * when it leaves the self-review stage, but it is still their review: they open it at every stage and read it (with the manager's side held back until
         * it is completed, see presentRowFor()).
         */
        // Reading is for everybody who reads the organisation (administrator, HR, executive, auditor) whatever they may write: an executive and an auditor have no field of a review to write (24 Dec 2026)
        if ($this->reviewFieldsOfCaller($context, $row) === [] && !$this->performanceElevated($context, SubjectAuthority::HR_ELEVATED)) {
            // a reporting manager or a department head is refused for one reason only: the person is not in their team (and they are not the manager named on the review)
            return $this->performanceElevated($context, SubjectAuthority::PEOPLE_MANAGERS)
                ? $this->performanceOutsideTeam()
                : $this->performanceError('You may only view your own review.', 403);
        }

        // The two things the Employee's self-review screen reads on a row (the points of the cycle, and whether the caller may write their self-review now).
        $base = $this->presentRowFor($row, $context) + $this->selfReviewFieldsOf($row, $context, $this->ratingScalesOf([$row->cycle_id]));

        // The stepper: everything before the current stage is complete.
        $currentIndex = array_search($row->stage, PerformanceReview::STAGES, true);
        $currentIndex = $currentIndex === false ? 0 : $currentIndex;

        $stageDueDates = [
            'self_review'    => $row->cycle_self_review_due,
            'manager_review' => $row->cycle_manager_review_due,
            'calibration'    => $row->cycle_calibration_due,
            'final_review'   => $row->cycle_final_review_due,
            'completed'      => $row->cycle_period_end,
        ];

        $steps = [];
        foreach (PerformanceReview::STAGES as $index => $stage) {
            $steps[] = [
                'step'      => $index + 1,
                'key'       => $stage,
                'label'     => $this->stageLabel($stage),
                'status'    => $index < $currentIndex ? 'completed' : ($index === $currentIndex ? 'current' : 'upcoming'),
                'due_date'  => $stageDueDates[$stage] ?? null,
                'due_label' => $this->dateLabel($stageDueDates[$stage] ?? null),
            ];
        }

        // The manager NAMED on a review of somebody outside their reach is given that review, its notes, attachments and activity, and nothing else about the person (BE-T rule 4, found by the
        // cold review of 24 Dec 2026): no other review of theirs and no count of their goals, pay revisions or bonuses.
        $onlyNamed = $this->performanceReachesReviewOnlyByName($context, (int) $row->user_id, (int) ($row->manager_id ?? 0));

        // Counts for the sidebar's Goals / Reviews / Compensation / Docs tabs.
        $goalCount = $onlyNamed ? 0 : DB::table('s_performance_goals')
            ->where('sub_institute_id', $tenant)->whereNull('deleted_at')
            ->where('review_id', $row->id)->count();

        // The person the review is about counts the pay revisions and bonuses they may read (the decided ones); whoever else opens the review counts them all.
        $compQuery = DB::table('s_performance_compensation_revisions')
            ->where('sub_institute_id', $tenant)->whereNull('deleted_at')
            ->where('user_id', $row->user_id);
        $this->leaveOutOwnUndecidedRows($compQuery, $context, 'user_id', 'status', self::DECIDED_STATUSES['compensation']);
        $compCount = $onlyNamed ? 0 : $compQuery->count();

        $bonusQuery = DB::table('s_performance_bonus_awards')
            ->where('sub_institute_id', $tenant)->whereNull('deleted_at')
            ->where('user_id', $row->user_id);
        $this->leaveOutOwnUndecidedRows($bonusQuery, $context, 'user_id', 'status', self::DECIDED_STATUSES['bonus']);
        $bonusCount = $onlyNamed ? 0 : $bonusQuery->count();

        $docCount = DB::table('s_performance_attachments')
            ->where('sub_institute_id', $tenant)->whereNull('deleted_at')
            ->where('review_id', $row->id)->count();

        // Only the notes the caller may read are counted: a count that included the others would say how many were written for managers and HR.
        $notesOfType = function (string $type) use ($tenant, $row, $context) {
            $query = DB::table('s_performance_notes')
                ->where('sub_institute_id', $tenant)->whereNull('deleted_at')
                ->where('review_id', $row->id)->where('note_type', $type);
            $this->restrictNotesToWhatCallerMayRead($query, $context, $row);

            return $query->count();
        };
        $commentCount = $notesOfType('comment');
        $noteCount = $notesOfType('note');

        // Every review this employee has ever had - the sidebar's Reviews tab.
        $history = DB::table('s_performance_reviews as r')
            ->leftJoin('s_performance_cycles as c', 'c.id', '=', 'r.cycle_id')
            ->where('r.sub_institute_id', $tenant)
            ->whereNull('r.deleted_at')
            ->where('r.user_id', $row->user_id)
            ->when($onlyNamed, fn ($q) => $q->where('r.id', $row->id))
            ->orderByDesc('c.period_start')
            ->orderByDesc('r.id')
            ->get([
                'r.id', 'r.stage', 'r.status', 'r.overall_rating', 'r.overall_rating_label',
                'r.due_date', 'c.name as cycle_name', 'c.period_start',
            ])
            ->map(function ($item) use ($context, $row) {
                $listed = [
                    'id'                   => (int) $item->id,
                    'cycle'                => $item->cycle_name,
                    'stage'                => $item->stage,
                    'stage_label'          => $this->stageLabel($item->stage),
                    'status'               => $item->status,
                    'status_label'         => $this->statusLabel($item->status),
                    'overall_rating'       => $item->overall_rating !== null ? (float) $item->overall_rating : null,
                    'overall_rating_label' => $item->overall_rating_label,
                    'due_label'            => $this->dateLabel($item->due_date),
                    'is_current'           => (int) $item->id === (int) $row->id,
                ];

                // The same rule as the row above, review by review: every item is a review of the person the sidebar is about.
                return $this->reviewIsHeldBack($context, (int) $row->user_id, $item->stage) ? $this->withoutHeldBackReviewFields($listed) : $listed;
            })
            ->all();

        return $this->performanceResponse(array_merge($base, [
            'steps'  => $steps,
            'counts' => [
                'goals'         => $goalCount,
                'compensation'  => $compCount,
                'bonus'         => $bonusCount,
                'documents'     => $docCount,
                'comments'      => $commentCount,
                'notes'         => $noteCount,
                'reviews'       => count($history),
            ],
            'review_history' => $history,
        ]));
    }

    /**
     * GET /api/performance/reviews/{id}/narrative
     *
     * Grounded in the review's own ratings/comments (presentRow(), via
     * show()) plus this review's goals - both single, consistent systems
     * (s_performance_reviews, s_performance_goals), unlike the competency
     * features' legacy/modern split. Same access control as show(): this
     * method grants nothing show() does not already grant.
     */
    public function narrative(Request $request, $id, DeepSeekService $ai)
    {
        $reviewResponse = $this->show($request, $id);
        $reviewPayload = json_decode((string) $reviewResponse->getContent(), true) ?: [];

        if (($reviewPayload['status'] ?? $reviewPayload['success'] ?? null) === false
            || ($reviewPayload['data'] ?? null) === null) {
            return $reviewResponse;
        }

        $review = $reviewPayload['data'];
        $context = $this->performanceContext($request);
        $tenant = $context['sub_institute_id'];

        // The manager NAMED on a review of somebody outside their reach gets the review, not the person's goals (the goals list does not give them either): the narrative is about the review.
        $onlyNamed = $this->performanceReachesReviewOnlyByName($context, (int) ($review['employee']['id'] ?? 0), (int) ($review['manager_id'] ?? 0));

        $goals = $onlyNamed ? [] : DB::table('s_performance_goals')
            ->where('sub_institute_id', $tenant)->where('review_id', $id)->whereNull('deleted_at')
            ->get(['title', 'category', 'progress', 'status', 'target_value', 'achieved_value', 'unit', 'self_rating', 'manager_rating'])
            ->all();

        // The manager's rating of a goal goes with the rest of the manager's view of a review that is not completed, for the person it is about (the goals list does the same).
        if ($this->reviewIsHeldBack($context, (int) ($review['employee']['id'] ?? 0), $review['stage'] ?? null)) {
            foreach ($goals as $goal) {
                $goal->manager_rating = null;
            }
        }

        if (!$ai->isConfigured()) {
            return $this->performanceResponse(['review' => $review, 'goals' => $goals, 'narrative' => null]);
        }

        try {
            $narrative = trim($ai->chat([
                ['role' => 'system', 'content' => $this->reviewNarrativeSystemPrompt()],
                ['role' => 'user', 'content' => $this->reviewNarrativeUserPrompt($review, $goals)],
            ]));
        } catch (Throwable $e) {
            return $this->performanceResponse(['review' => $review, 'goals' => $goals, 'narrative' => null]);
        }

        return $this->performanceResponse(['review' => $review, 'goals' => $goals, 'narrative' => $narrative]);
    }

    private function reviewNarrativeSystemPrompt(): string
    {
        return 'You are summarising one employee\'s performance review for the people who will discuss it. '
            . 'Use only the ratings, comments and goals given - never invent a figure, quote, or goal not '
            . 'present in the input. Note where self-rating and manager-rating disagree, since that is the '
            . 'conversation worth having. Say plainly when a rating or comment is absent rather than guessing '
            . 'at it. Keep the answer to 3-5 sentences of plain language.';
    }

    /** @param array<string,mixed> $review @param array<int,object> $goals */
    private function reviewNarrativeUserPrompt(array $review, array $goals): string
    {
        $lines = [sprintf(
            'Review for %s, cycle %s, stage %s.',
            $review['employee']['name'] ?? 'this employee',
            $review['cycle'] ?? 'unknown',
            $review['stage_label'] ?? $review['stage'] ?? 'unknown'
        )];

        $ratingLine = sprintf(
            'Self-rating: %s. Manager rating: %s. Calibrated rating: %s. Overall: %s.',
            $review['self_rating'] ?? 'not given',
            $review['manager_rating'] ?? 'not given',
            $review['calibrated_rating'] ?? 'not given',
            $review['overall_rating_label'] ?? ($review['overall_rating'] ?? 'not given')
        );
        $lines[] = $ratingLine;

        if (!empty($review['self_comments'])) {
            $lines[] = 'Self comments: ' . $review['self_comments'];
        }
        if (!empty($review['manager_comments'])) {
            $lines[] = 'Manager comments: ' . $review['manager_comments'];
        }

        if ($goals !== []) {
            $lines[] = '';
            $lines[] = 'Goals:';
            foreach ($goals as $g) {
                $lines[] = sprintf(
                    '- %s (%s): %d%% progress, status %s%s',
                    $g->title,
                    $g->category ?: 'uncategorised',
                    (int) $g->progress,
                    $g->status,
                    $g->target_value ? sprintf(', %s of %s %s achieved', $g->achieved_value ?: '0', $g->target_value, $g->unit ?: '') : ''
                );
            }
        } else {
            $lines[] = '';
            $lines[] = 'No goals are recorded against this review.';
        }

        return implode("\n", $lines);
    }

    /**
     * GET /api/performance/reviews/{id}/explain
     *
     * Graph-grounded companion to narrative() above - Phase 7.4. narrative()
     * is grounded ONLY in this review's own ratings/comments/goals
     * (deliberately a single, consistent system, per its own docblock). This
     * endpoint ADDS the competency-gap evidence behind the review: which of
     * the employee's job-role requirements are not yet met, via
     * competencyGapFor() (the SAME shared trait CompetencyGapController/
     * SkillMatchingController/DevelopmentPlanController already use), plus
     * GraphRagRetriever (Phase 7.4) for the KASBA-item/rated-item context
     * behind those same requirements.
     *
     * THE REVIEW'S RATINGS ARE UNCHANGED AND NEVER RECOMPUTED. The graph/gap
     * context only explains WHY, same discipline as every sibling
     * explain()/narrative(). Same access control as show()/narrative(): this
     * method grants nothing they do not already grant.
     *
     * jobrole_id/jobrole ON THE REVIEW ROW WINS, so the role explained is the
     * one that was ACTUALLY under review, not a role the employee has since
     * moved into; only when neither is stored does this fall back to their
     * CURRENT role (ResolvesEmployeeJobRole), same fallback order
     * DevelopmentPlanController::explain() uses for the same reason.
     *
     * No job role resolved -> 200 with explanation null (nothing to compare
     * against, not an error). No AI configured -> 503. A graph outage
     * degrades to gap-only grounding. The AI call itself failing -> 502.
     * Never a fabricated rating or requirement.
     */
    public function explain(Request $request, $id, DeepSeekService $ai, GraphRagRetriever $graph)
    {
        $reviewResponse = $this->show($request, $id);
        $reviewPayload = json_decode((string) $reviewResponse->getContent(), true) ?: [];

        if (($reviewPayload['status'] ?? $reviewPayload['success'] ?? null) === false
            || ($reviewPayload['data'] ?? null) === null) {
            return $reviewResponse;
        }

        $review = $reviewPayload['data'];
        $context = $this->performanceContext($request);
        $tenant = $context['sub_institute_id'];

        // The competency gap is the PERSON's record, not the review's: the manager NAMED on a review of somebody outside their reach does not get it (BE-T rule 4, cold review 24 Dec 2026).
        if ($this->performanceReachesReviewOnlyByName($context, (int) ($review['employee']['id'] ?? 0), (int) ($review['manager_id'] ?? 0))) {
            return $this->performanceOutsideTeam();
        }

        // Re-fetched in SQL rather than trusted from show()'s own HTTP
        // envelope (presentRow() does not carry jobrole_id) - the same
        // "never trust a value that crossed an HTTP boundary" discipline
        // CompetencyGapController::narrative() applies before any Cypher runs.
        $row = DB::table('s_performance_reviews')
            ->where('id', $id)->where('sub_institute_id', $tenant)->whereNull('deleted_at')
            ->first(['user_id', 'jobrole_id', 'jobrole']);

        if (!$row) {
            return $reviewResponse; // show() already found it; defensive only.
        }

        $jobroleId = $row->jobrole_id ?? $this->resolveJobroleIdByName($tenant, $row->jobrole);

        if (!$jobroleId) {
            $employee = DB::table('tbluser')->where('id', $row->user_id)
                ->where('sub_institute_id', $tenant)
                ->first(['id', 'jobtitle_id', 'allocated_standards']);
            $jobroleId = $employee ? $this->resolveJobRoleId($employee) : null;
        }

        if (!$jobroleId) {
            return $this->performanceResponse([
                'review' => $review, 'jobrole_id' => null, 'gap' => null, 'explanation' => null,
            ], 'No job role resolved for this review, so there is no competency evidence to explain.');
        }

        // THE DETERMINISTIC NUMBER - unchanged, reused from the one place this
        // comparison lives.
        $gap = $this->competencyGapFor((int) $tenant, (int) $row->user_id, (int) $jobroleId);

        if ($gap['competencies'] === []) {
            return $this->performanceResponse([
                'review' => $review, 'jobrole_id' => (int) $jobroleId, 'gap' => $gap, 'explanation' => null,
            ], 'This job role has no competency requirements defined yet.');
        }

        if (!$ai->isConfigured()) {
            return $this->performanceError('No AI model is configured.', 503);
        }

        // Tenant ownership, re-checked in SQL before any Cypher runs - the
        // graph has no sub_institute_id property to filter on (see
        // GraphRagRetriever's own docblock). $row was already tenant-scoped
        // above; the ids it carries are re-verified rather than trusted.
        $userOwned = DB::table('tbluser')->where('id', $row->user_id)->where('sub_institute_id', $tenant)->exists();
        $jobroleOwned = DB::table('s_user_jobrole')->where('id', $jobroleId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->exists();

        $graphContext = null;
        if ($userOwned && $jobroleOwned) {
            try {
                $graphContext = $graph->contextFor((int) $tenant, (int) $row->user_id, (int) $jobroleId);
            } catch (Throwable $e) {
                // A graph outage degrades to gap-only grounding, same as
                // GraphRagRetriever's own "never fabricate" rule - it does not
                // fail the whole endpoint.
                $graphContext = null;
            }
        }

        try {
            $explanation = trim($ai->chat([
                ['role' => 'system', 'content' => $this->reviewExplanationSystemPrompt()],
                ['role' => 'user', 'content' => $this->reviewExplanationUserPrompt($review, $gap, $graphContext)],
            ]));
        } catch (Throwable $e) {
            return $this->performanceError('The explanation could not be generated.', 502);
        }

        return $this->performanceResponse([
            'review' => $review,
            'jobrole_id' => (int) $jobroleId,
            'gap' => $gap,
            'explanation' => $explanation,
        ]);
    }

    private function reviewExplanationSystemPrompt(): string
    {
        return 'You are explaining, to the people who will discuss this performance review, the competency '
            . 'evidence behind it - which of the employee\'s job-role requirements are not yet met. Use only '
            . 'the ratings and gap facts given in the message - never invent a competency name, rating, or '
            . 'requirement not present in the input. Lead with mandatory requirements that are not met, since '
            . 'those are the most consequential finding. A "Graph context" section, if present, is for '
            . 'explaining WHY - e.g. which KASBA items sit under a short competency - never for a new rating or '
            . 'a different verdict than the review\'s own ratings or the gap data above it. If every '
            . 'requirement is met or unmeasured, say so plainly rather than inventing a shortfall. Keep the '
            . 'answer to 3-5 sentences of plain language.';
    }

    /**
     * @param array<string,mixed> $review
     * @param array{competencies:array,mandatory_below_required:array,coverage:array} $gap
     * @param array{required_competencies:array,person_ratings:array}|null $graphContext
     */
    private function reviewExplanationUserPrompt(array $review, array $gap, ?array $graphContext): string
    {
        $lines = [sprintf(
            'Review for %s, cycle %s, overall rating %s.',
            $review['employee']['name'] ?? 'this employee',
            $review['cycle'] ?? 'unknown',
            $review['overall_rating_label'] ?? ($review['overall_rating'] ?? 'not given')
        )];

        $lines[] = '';
        $lines[] = 'Competency requirements:';
        foreach ($gap['competencies'] as $c) {
            $lines[] = sprintf(
                '- %s (%s): required %d, %s%s',
                $c['competency_name'],
                $c['competency_code'] ?: 'no code',
                $c['required_proficiency'],
                $c['state'],
                $c['measured_level'] !== null ? sprintf(', measured %.1f', $c['measured_level']) : ''
            );
        }

        if ($gap['mandatory_below_required'] !== []) {
            $lines[] = '';
            $lines[] = 'Mandatory requirements not met:';
            foreach ($gap['mandatory_below_required'] as $m) {
                $lines[] = sprintf(
                    '- %s / %s: rated %d, required %d',
                    $m['competency_name'],
                    $m['kasba_type'],
                    $m['rating'],
                    $m['required']
                );
            }
        }

        if ($graphContext !== null && $graphContext['required_competencies'] !== []) {
            $lines[] = '';
            $lines[] = 'Graph context (for grounding and explanation only, not for new numbers):';
            foreach ($graphContext['required_competencies'] as $rc) {
                $lines[] = sprintf(
                    '- %s has %d KASBA item(s) behind it',
                    $rc['name'] ?: ('competency #' . $rc['competency_id']),
                    count($rc['kasba_items'])
                );
            }
            if ($graphContext['person_ratings'] !== []) {
                $lines[] = sprintf('This person has %d rated KASBA item(s) on record in the graph.', count($graphContext['person_ratings']));
            }
        }

        return implode("\n", $lines);
    }

    /**
     * WHICH FIELDS THIS CALLER HAS ON THIS REVIEW, BY WHO THEY ARE TO IT - AT ANY STAGE. What they may write NOW is reviewWritableFields(), which also looks at the stage.
     *
     * S1: this route carried no middleware while `bulk`, `advance` and
     * `destroy` on the same table were all gated - so any authenticated
     * employee could set any colleague's manager_rating, overall_rating,
     * potential_rating and status. That rating feeds 9-box, calibration,
     * compensation and bonus, and a tampered rating does not announce itself.
     *
     * ── WHY THIS IS NOT A ROLE GATE ON THE ROUTE ────────────────────────────
     *
     * Because an employee self-rates. `profile:admin,hr` here would close the
     * hole and simultaneously lock every employee out of their own review,
     * which is the one thing on this screen that is unambiguously theirs. The
     * fix has to be per-field, so it has to live here.
     *
     * ── THREE PATHS, CHECKED IN THIS ORDER ─────────────────────────────────
     *
     * 1. THE SUBJECT - `r.user_id`. Writes their own self-rating and comments.
     * 2. THE ROW'S OWN MANAGER - `r.manager_id`, set at launch from
     *    tbluser.employee_id (PerformanceCycleController:277-280). Checked
     *    BEFORE the role tier and that ordering is the point: a real line
     *    manager very often carries the `employee` profile, so the role list
     *    alone would refuse the person whose job this is. Measured: manager_id
     *    is set on 17 of 235 reviews on the app database and 15 of 121 on
     *    live, so this path is real but thin, and it degrades to the tier
     *    below when the column is null.
     * 3. PEOPLE_MANAGERS - HR and administrators, and the two line-management
     *    roles (reporting manager, department head) FOR THEIR TEAM ONLY (the
     *    owner's decision of 23 Dec 2026, App\Support\Performance\PerformanceTeam):
     *    a line manager has this path on the review of a person they reach, and
     *    on nobody else's. Writes the manager and calibration fields.
     *
     * `due_date` and `manager_id` are for the people who KEEP the record only
     * (SubjectAuthority::RECORD_OWNERS: administrator, HR manager, HR executive;
     * not executive or auditor, who read and change nothing), deliberately
     * narrower than the rest. Reassigning a review's manager is already an HR act via
     * `bulk` action=assign_manager, which is gated; letting a reporting manager
     * do it through here would open a wider door than the same field already
     * has, and what it opens is "hand myself somebody else's review".
     *
     * HR may write `self_rating`: they key paper forms, and every write is
     * attributed field-by-field into s_performance_activity_log. The row's
     * manager may not - typing an employee's own words for them is
     * falsification, and unlike HR it has no operational reason.
     *
     * @return array<int, string>  The field names this caller has by who they are to the review; empty means nothing on it is theirs.
     */
    private function reviewFieldsOfCaller(array $context, $review): array
    {
        $callerId = (int) ($context['user_id'] ?? 0);

        $isSubject    = $callerId > 0 && (int) $review->user_id === $callerId;
        $isRowManager = $callerId > 0 && (int) ($review->manager_id ?? 0) === $callerId;
        // a reporting manager or a department head is a people manager of the review of a person in their TEAM only (HR and administrators reach everybody)
        $isManager    = $this->performanceElevated($context, SubjectAuthority::PEOPLE_MANAGERS) && $this->performanceReaches($context, (int) $review->user_id);
        $isHr         = $this->performanceElevated($context, SubjectAuthority::HR_ELEVATED);
        // the people who KEEP the record (administrator, HR manager, HR executive); an executive and an auditor read the organisation and change nothing (SubjectAuthority::RECORD_OWNERS)
        $isOwner      = $this->performanceElevated($context, SubjectAuthority::RECORD_OWNERS);

        $fields = [];

        // A person's own words are written by the person, and by those who key paper forms for them (the people who keep the record): not by an executive or an auditor (the owner's decision of
        // 24 Dec 2026, cold review CR-3: they could write anybody's self-rating and self-comments). Reading is not decided here: see show().
        if ($isSubject || $isOwner) {
            $fields = array_merge($fields, ['self_rating', 'self_comments']);
        }

        // A person's OWN review is rated by somebody else (cold review, 23 Dec 2026): a reporting manager or a department head who is the SUBJECT of a review writes their own words on
        // it like any employee, and not the manager's rating and comments, the overall and potential ratings or the status: they would be rating themselves. HR keeps the keys (they key
        // paper forms, and every write is logged field by field).
        $ratesItThemselves = $isSubject && !$isHr;

        if (($isRowManager || $isManager) && !$ratesItThemselves) {
            $fields = array_merge($fields, [
                'manager_rating', 'manager_comments', 'overall_rating', 'potential_rating', 'status',
            ]);
        }

        // Submitting your own draft, or a manager/HR moving it on.
        if ($isSubject || $isRowManager || $isManager) {
            $fields[] = 'is_draft';
        }

        // Only the people who KEEP the record (administrator, HR manager, HR executive) move a review's due date or name its manager: the same act as `bulk assign_manager`, which is
        // `profile:admin,hr`. Since 23 Dec 2026 the manager named on a review reaches that review whoever its person is, so naming one is a GRANT OF ACCESS: an auditor or an executive, who
        // exist to read and change nothing (SubjectAuthority::RECORD_OWNERS), must not do it (cold review of 24 Dec 2026, CR-3).
        if ($isOwner) {
            $fields = array_merge($fields, ['due_date', 'manager_id']);
        }

        return array_values(array_unique($fields));
    }

    /**
     * WHICH FIELDS THIS CALLER MAY WRITE ON THIS REVIEW, NOW.
     *
     * The self-review window (SELF-REVIEW-AND-AUDIT-CONTRACT C1, 23 Dec 2026). reviewFieldsOfCaller() says which fields the caller has by who they are to the review; this also looks at the
     * stage. The person a review is about writes their own rating, comments and draft flag only while the review is at the self-review stage: from the manager's review on, and when it is
     * completed, the review is their manager's and nothing on it is theirs, so the list is empty and update() answers with its own sentence. The people who keep the record (administrator, HR manager,
     * HR executive) keep every key at every stage (they key paper forms; an executive and an auditor have no key on somebody else's review since 24 Dec 2026), and the manager named on the review
     * and the people managers who are not the subject are not touched by the window.
     *
     * @return array<int, string>  The writable field names; empty means refuse.
     */
    private function reviewWritableFields(array $context, $review): array
    {
        return $this->selfReviewIsClosedFor($context, $review) ? [] : $this->reviewFieldsOfCaller($context, $review);
    }

    /** Has the self-review stage of this review passed for this caller? Only for the person it is about, when they do not keep the keys of HR: nobody else has a self-review to close. */
    private function selfReviewIsClosedFor(array $context, $review): bool
    {
        return $this->performanceIsOwnRecordOfNonHr($context, $review->user_id)
            && ($review->stage ?? null) !== self::SELF_REVIEW_STAGE;
    }

    /**
     * PUT /api/performance/reviews/{id}
     *
     * Rating / comment edits. `overall_rating` and its label stay in sync so the
     * table can render "4 - Exceeds" without recomputing it client-side.
     */
    public function update(Request $request, $id)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $review = PerformanceReview::where('sub_institute_id', $tenant)->find($id);

        if (!$review) {
            return $this->performanceError('Review not found', 404);
        }

        // a rating is from 0 up to the scale of the cycle this review belongs to (3 to 10 points, 5 unless the cycle chose another)
        $scale = $this->ratingScaleOf($review->cycle_id !== null ? (int) $review->cycle_id : null);

        $validated = $request->validate([
            'self_rating'      => $this->ratingRule($scale),
            'manager_rating'   => $this->ratingRule($scale),
            'overall_rating'   => $this->ratingRule($scale),
            'potential_rating' => $this->ratingRule($scale),
            'self_comments'    => 'nullable|string|max:' . self::SELF_COMMENTS_LIMIT,
            'manager_comments' => 'nullable|string',
            'due_date'         => 'nullable|date',
            'manager_id'       => 'nullable|integer',
            'status'           => 'nullable|in:pending,in_progress,completed',
            'is_draft'         => 'nullable|boolean',
        ], $this->ratingMessages(['self_rating', 'manager_rating', 'overall_rating', 'potential_rating'], $scale) + [
            'self_comments.max' => 'Your comments can have at most ' . number_format(self::SELF_COMMENTS_LIMIT) . ' characters.',
        ]);

        // Deliberately NOT writable here: user_id (the employee under review).
        // It is set once at launch; accepting it would let the context actor's id
        // silently reassign the review to whoever pressed the button.
        unset($validated['user_id']);

        /*
         * WHO MAY WRITE WHAT. See reviewWritableFields().
         *
         * This block must sit ABOVE the label derivations below, or an employee
         * sending `overall_rating` still gets `overall_rating_label` written
         * from a value that is about to be discarded.
         */
        $writable = $this->reviewWritableFields($context, $review);

        if ($writable === []) {
            // The person the review is about, once it has left the self-review stage: their part of it is over and the review is their manager's now. Said in its own words, and
            // `ignored` names what they sent, so the screen can show what was not saved.
            if ($this->selfReviewIsClosedFor($context, $review)) {
                return $this->performanceError('Your self-review is closed: your manager has your review now.', 403, [
                    'ignored' => array_keys($validated),
                ]);
            }

            // A reporting manager or a department head is refused for one reason only: the person is not in their team (and they are not the manager named on the review).
            if ($this->performanceElevated($context, SubjectAuthority::PEOPLE_MANAGERS)) {
                return $this->performanceOutsideTeam();
            }

            // Not the subject, not the row's manager, not elevated. Nothing on
            // this review is theirs to change.
            return $this->performanceError('You may not change this review.', 403);
        }

        $ignored   = array_values(array_diff(array_keys($validated), $writable));
        $validated = array_intersect_key($validated, array_flip($writable));

        if ($validated === []) {
            /*
             * Every field sent was one this caller may not write.
             *
             * A field the server owns is DROPPED rather than refused - the
             * idiom three lines above, and the same reasoning ResolvesApiIdentity
             * gives for ignoring a request tenant: a form post carrying one
             * read-only field the UI rendered must not 422 wholesale.
             *
             * But dropping everything and answering "Review updated" would be a
             * false success, which is the exact failure class this whole pass is
             * about. So: drop when something writable remains, refuse when
             * nothing does, and name what was ignored either way.
             */
            return $this->performanceError('You may not change these fields on this review.', 403, [
                'ignored' => $ignored,
            ]);
        }

        // A review of a CLOSED cycle is not changed (25 Dec 2026). Asked after the answers about who may write what, so a caller who may not write is told that first; the way back is the cycle's reopen.
        if ($closed = CycleLock::refusal($tenant, $review->cycle_id)) {
            return $this->performanceError($closed, 422);
        }

        $before = $review->getOriginal();

        if (array_key_exists('overall_rating', $validated)) {
            $validated['overall_rating_label'] = $this->ratingLabel(
                $validated['overall_rating'] !== null ? (float) $validated['overall_rating'] : null,
                $scale
            );
        }

        if (array_key_exists('potential_rating', $validated)) {
            $validated['potential_rating_label'] = $this->ratingLabel(
                $validated['potential_rating'] !== null ? (float) $validated['potential_rating'] : null,
                $scale
            );
        }

        $changes = $this->diffPerformanceChanges($before, $validated, self::AUDIT_LABELS);

        $review->fill($validated);
        $review->updated_by = $context['user_id'];
        $review->save();

        if (!empty($changes)) {
            $this->logPerformanceActivity(
                $tenant,
                $context['user_id'],
                'updated_review',
                'updated the review for ' . $this->employeeName($tenant, (int) $review->user_id),
                'review',
                $review->id,
                $this->employeeName($tenant, (int) $review->user_id),
                $changes,
                $review->id,
                $review->cycle_id
            );
        }

        $row = $this->baseQuery($tenant, [])->where('r.id', $review->id)->first();

        // `ignored` names any field the caller sent and may not write, so a
        // silent drop cannot read as a successful save of that field.
        return $this->performanceResponse(
            $this->presentRowFor($row, $context),
            'Review updated',
            200,
            $ignored ? ['ignored' => $ignored] : []
        );
    }

    /**
     * POST /api/performance/reviews/{id}/advance
     *
     * Moves a review along the stage ladder. `stage` jumps to a specific stage;
     * omit it to step to the next one. Entering a stage stamps the matching
     * submission timestamp and promotes the working rating to overall_rating.
     */
    public function advance(Request $request, $id)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $review = PerformanceReview::where('sub_institute_id', $tenant)->find($id);

        if (!$review) {
            return $this->performanceError('Review not found', 404);
        }

        // A person's OWN review is moved along by somebody else (cold review, 23 Dec 2026; the same rule as reviewWritableFields()): the route lets every reporting manager and department
        // head advance a review, and advancing writes the manager's rating and completes the review, which is how a manager would rate and finish their own. HR keeps the keys.
        if ((int) $review->user_id === (int) ($context['user_id'] ?? 0) && !$this->performanceElevated($context, SubjectAuthority::HR_ELEVATED)) {
            return $this->performanceError('You may not move your own review along.', 403);
        }

        // A reporting manager moves on the reviews of their TEAM and the ones that name them as the manager, and no other (23 Dec 2026; HR and administrators reach everybody).
        if (!$this->performanceReachesReview($context, $review)) {
            return $this->performanceOutsideTeam();
        }

        // A review of a CLOSED cycle is not moved on (25 Dec 2026); the way back is the cycle's reopen.
        if ($closed = CycleLock::refusal($tenant, $review->cycle_id)) {
            return $this->performanceError($closed, 422);
        }

        // a rating is from 0 up to the scale of the cycle this review belongs to (3 to 10 points, 5 unless the cycle chose another)
        $scale = $this->ratingScaleOf($review->cycle_id !== null ? (int) $review->cycle_id : null);

        $request->validate([
            'stage'  => 'nullable|in:self_review,manager_review,calibration,final_review,completed',
            'rating' => $this->ratingRule($scale),
        ], $this->ratingMessages(['rating'], $scale));

        $fromStage = $review->stage;
        $currentIndex = array_search($fromStage, PerformanceReview::STAGES, true);
        $currentIndex = $currentIndex === false ? 0 : $currentIndex;

        $target = $request->input('stage');

        if (!$target) {
            if ($currentIndex >= count(PerformanceReview::STAGES) - 1) {
                return $this->performanceError('This review is already at the final stage', 422);
            }
            $target = PerformanceReview::STAGES[$currentIndex + 1];
        }

        if ($target === $fromStage) {
            return $this->performanceError('The review is already at this stage', 422);
        }

        // The one step that puts a SELF-REVIEW in front of the manager is also an event (24 Dec 2026), recorded in the same transaction as the move: it is the typed audit line of that step
        // (the coverage floor then stays silent for the request) and it is what tells the manager. Every other move is the floor's `performance.review_advanced`, as before.
        $reachesManager = $fromStage === self::SELF_REVIEW_STAGE && $target === 'manager_review';

        DB::transaction(function () use ($context, $review, $target, $request, $scale, $tenant, $reachesManager) {
            $before = $reachesManager ? $this->selfReviewTrail($tenant, (int) $review->id) : [];

            $this->moveReviewTo($context, $review, $target, $request->input('rating'), $scale);

            if ($reachesManager) {
                $this->recordSelfReviewMoved('performance.self_review_passed_on', $context, $review, $before);
            }
        });

        $row = $this->baseQuery($tenant, [])->where('r.id', $review->id)->first();

        return $this->performanceResponse($this->presentRowFor($row, $context), 'Review moved to ' . $this->stageLabel($target));
    }

    /**
     * ONE STEP OF THE STAGE LADDER: stamps the stage the review LEAVES, takes the working rating, sets the new stage and status, saves, and writes the line in the activity feed.
     *
     * Shared by advance() (HR and managers moving a review on) and sendToManager() (the person a review is about handing their self-review over, 23 Dec 2026), so the two cannot drift
     * apart. `$rating` is what advance() was given and is null when nobody typed one (sendToManager never passes one). `$said` replaces the feed's default sentence ("moved stage from X to Y
     * for NAME").
     *
     * @param  mixed  $rating
     */
    private function moveReviewTo(array $context, PerformanceReview $review, string $target, $rating, int $scale, ?string $said = null): void
    {
        $tenant = $context['sub_institute_id'];
        $fromStage = $review->stage;
        $now = now();

        // Stamp the stage the review is LEAVING, so the timeline reflects reality.
        if ($fromStage === 'self_review' && !$review->self_submitted_at) {
            $review->self_submitted_at = $now;
            // The rating of this stage is the PERSON'S OWN. Only HR writes it for them (they key paper forms); a manager moving the review on with a number does not type the
            // employee's words for them (cold review, 23 Dec 2026). The product's own screens never send a rating here.
            if ($rating !== null && $this->performanceElevated($context, SubjectAuthority::HR_ELEVATED)) {
                $review->self_rating = $rating;
            }
        }

        if ($fromStage === 'manager_review' && !$review->manager_submitted_at) {
            $review->manager_submitted_at = $now;
            if ($rating !== null) {
                $review->manager_rating = $rating;
            }
        }

        if ($fromStage === 'calibration') {
            if ($rating !== null) {
                $review->calibrated_rating = $rating;
            }
            $review->calibrated_by = $context['user_id'];
            $review->calibrated_at = $now;
        }

        // The rating shown in the table: calibrated wins, else manager, else self.
        $effective = $review->calibrated_rating ?? $review->manager_rating ?? $review->self_rating;

        if ($rating !== null && in_array($target, ['final_review', 'completed'], true)) {
            $effective = $rating;
        }

        if ($effective !== null) {
            $review->overall_rating = $effective;
            $review->overall_rating_label = $this->ratingLabel((float) $effective, $scale);
        }

        $review->stage = $target;

        if ($target === 'completed') {
            $review->status = 'completed';
            $review->is_draft = false;
            $review->finalized_at = $now;
        } else {
            $review->status = 'in_progress';
        }

        $review->updated_by = $context['user_id'];
        $review->save();

        $employeeName = $this->employeeName($tenant, (int) $review->user_id);

        $this->logPerformanceActivity(
            $tenant,
            $context['user_id'],
            'advanced_stage',
            $said ?? ('moved stage from ' . $this->stageLabel($fromStage) . ' to ' . $this->stageLabel($target)
                . ' for ' . $employeeName),
            'review',
            $review->id,
            $employeeName,
            [[
                'field' => 'stage',
                'label' => 'Stage',
                'old'   => $this->stageLabel($fromStage),
                'new'   => $this->stageLabel($target),
            ]],
            $review->id,
            $review->cycle_id
        );
    }

    /**
     * POST /api/performance/reviews/{id}/send-to-manager
     *
     * "Send to my manager" (23 Dec 2026, the owner's "yes"): the person a review is about hands their saved self-review over, which moves the review from the self-review stage to the
     * manager's. Until now only HR or a manager could do that (`advance`, gated `profile:admin,hr,manager`), so a self-review waited for somebody else to press a button.
     *
     * No profile gate on the route, on purpose: THIS method is the gate. Only the person the review is about may send it (HR and managers keep `advance`), the request is never read (no
     * rating, no stage, no person: the step is the one `advance()` takes from the self-review stage, through the same moveReviewTo()), and what was saved is what is sent. It is idempotent:
     * a second press, or a review that is already further on, answers 200 with `already_sent` and writes nothing. A review with nothing saved on it (no rating and no comments) is refused.
     * The whole decision is made under a row lock, so two presses at once move it once.
     */
    public function sendToManager(Request $request, $id)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];

        return DB::transaction(function () use ($context, $tenant, $id) {
            $review = PerformanceReview::where('sub_institute_id', $tenant)->lockForUpdate()->find($id);

            if (!$review) {
                return $this->performanceError('Review not found', 404);
            }

            if ((int) $review->user_id !== (int) ($context['user_id'] ?? 0)) {
                return $this->performanceError('Only the person a review is about can send it to their manager.', 403);
            }

            // A review of a CLOSED cycle is not sent on (25 Dec 2026), whoever the person is and whatever the stage: the same sentence as every other write into the cycle, nothing is written.
            if ($closed = CycleLock::refusal($tenant, $review->cycle_id)) {
                return $this->performanceError($closed, 422);
            }

            $present = function (string $message, array $extra = []) use ($context, $tenant, $review) {
                $row = $this->baseQuery($tenant, [])->where('r.id', $review->id)->first();

                return $this->performanceResponse(
                    $this->presentRowFor($row, $context) + $this->selfReviewFieldsOf($row, $context, $this->ratingScalesOf([$row->cycle_id])),
                    $message,
                    200,
                    $extra
                );
            };

            // Already sent (a second press, or a review that has moved on since): nothing to do, nothing is written, and the person is told so instead of getting an error.
            if ($review->stage !== self::SELF_REVIEW_STAGE) {
                return $present('Your self-review had already been sent to your manager.', ['already_sent' => true]);
            }

            if ($review->self_rating === null && trim((string) $review->self_comments) === '') {
                return $this->performanceError('Write your rating or your comments first, then send them to your manager.', 422);
            }

            $scale = $this->ratingScaleOf($review->cycle_id !== null ? (int) $review->cycle_id : null);

            // The person's click is ONE event (24 Dec 2026), recorded here in the same transaction as the move: it is the typed audit line (the coverage floor stays silent for the
            // request) and it is what tells the manager. A second press never gets this far (the `already_sent` answer above), so it records nothing.
            $before = $this->selfReviewTrail($tenant, (int) $review->id);
            $this->moveReviewTo($context, $review, 'manager_review', null, $scale, 'sent their self-review to their manager');
            $this->recordSelfReviewMoved('performance.self_review_sent', $context, $review, $before);

            return $present('Your self-review has been sent to your manager.');
        });
    }

    /**
     * The columns the audit line of a self-review reaching the manager can track (Audit/Catalogue/Performance.php), as they are stored. Each type compares only the fields its own
     * catalogue entry declares: `self_review_sent` leaves the overall rating out (held back from the person), `self_review_passed_on` keeps it (the line it replaces tracked it).
     *
     * @return array<string, mixed>
     */
    private function selfReviewTrail(int $tenant, int $reviewId): array
    {
        $row = DB::table('s_performance_reviews')->where('id', $reviewId)->where('sub_institute_id', $tenant)->first(['stage', 'status', 'self_submitted_at', 'overall_rating']);

        return $row ? (array) $row : [];
    }

    /**
     * Record that a self-review reached the manager's stage, as the typed audit event of the click (`performance.self_review_sent` when the person pressed it, `..._passed_on` when
     * somebody else moved it on). It is written with Audit::event, which records through EventRecorder, so it is the SAME row the coverage floor would have written for this route
     * (same type, same subject, the same three tracked fields before and after) and the floor stays silent. Called INSIDE the transaction of the move, and not wrapped in a
     * try/catch: if the move rolls back, so does its line. On a host with no event store the write fails open and the move goes ahead.
     *
     * @param  array<string, mixed>  $before  what selfReviewTrail() read before the move
     */
    private function recordSelfReviewMoved(string $type, array $context, PerformanceReview $review, array $before): void
    {
        $tenant = (int) $context['sub_institute_id'];

        \App\Domain\Audit\Audit::event($type)
            ->tenant($tenant)
            ->actor((int) $context['user_id'])
            ->subject('performance_review', (int) $review->id, \App\Domain\Audit\LabelRegistry::reference('user', (int) $review->user_id, $tenant))
            ->change($before, $this->selfReviewTrail($tenant, (int) $review->id))
            ->write();
    }

    /**
     * POST /api/performance/reviews/{id}/reminder
     *
     * The sidebar's "Send Reminder". Records the reminder on the review and in
     * the activity feed; there is no mail transport wired to this module yet, so
     * the endpoint deliberately does not claim an email was delivered.
     */
    public function sendReminder(Request $request, $id)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $review = PerformanceReview::where('sub_institute_id', $tenant)->find($id);

        if (!$review) {
            return $this->performanceError('Review not found', 404);
        }

        // The route admits every reporting manager and department head; the review must be one of their team's or one that names them as its manager (23 Dec 2026).
        if (!$this->performanceReachesReview($context, $review)) {
            return $this->performanceOutsideTeam();
        }

        // A reminder is recorded on the review, so a review of a CLOSED cycle takes none (25 Dec 2026).
        if ($closed = CycleLock::refusal($tenant, $review->cycle_id)) {
            return $this->performanceError($closed, 422);
        }

        $review->last_reminder_at = now();
        $review->updated_by = $context['user_id'];
        $review->save();

        $employeeName = $this->employeeName($tenant, (int) $review->user_id);

        $this->logPerformanceActivity(
            $tenant,
            $context['user_id'],
            'sent_reminder',
            $this->stageLabel($review->stage) . ' reminder logged for ' . $employeeName,
            'review',
            $review->id,
            $employeeName,
            null,
            $review->id,
            $review->cycle_id
        );

        return $this->performanceResponse([
            'id'                  => (int) $review->id,
            'last_reminder_at'    => optional($review->last_reminder_at)->toDateTimeString(),
            'last_reminder_label' => $this->dateTimeLabel($review->last_reminder_at),
        ], 'Reminder recorded for ' . $employeeName);
    }

    /**
     * POST /api/performance/reviews/bulk
     *
     * The "Start Action" / "More" dropdowns over the table's selection.
     * action = advance | remind | assign_manager | set_due_date | complete
     */
    public function bulk(Request $request)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];

        $validated = $request->validate([
            'ids'        => 'required|array|min:1',
            'ids.*'      => 'integer',
            'action'     => 'required|in:advance,remind,assign_manager,set_due_date,complete',
            'stage'      => 'nullable|in:self_review,manager_review,calibration,final_review,completed',
            'manager_id' => 'nullable|integer',
            'due_date'   => 'nullable|date',
        ]);

        $reviews = PerformanceReview::where('sub_institute_id', $tenant)
            ->whereIn('id', $validated['ids'])
            ->get();

        if ($reviews->isEmpty()) {
            return $this->performanceError('No matching reviews found', 404);
        }

        // ALL OR NOTHING (25 Dec 2026): one review of a CLOSED cycle in the selection refuses the whole request, so no review of any other cycle in it is changed either. The cycles of every
        // selected review are asked in one query (only this organisation's reviews were loaded above).
        if ($closed = CycleLock::refusalAny($tenant, $reviews->pluck('cycle_id'))) {
            return $this->performanceError($closed, 422);
        }

        $action = $validated['action'];

        if ($action === 'assign_manager' && empty($validated['manager_id'])) {
            return $this->performanceError('manager_id is required for assign_manager', 422);
        }

        if ($action === 'set_due_date' && empty($validated['due_date'])) {
            return $this->performanceError('due_date is required for set_due_date', 422);
        }

        $now = now();
        $skipped = [];

        // each review is worded on the scale of its own cycle (one query for all of them)
        $scales = $this->ratingScalesOf($reviews->pluck('cycle_id'));

        $labels = [
            'advance'        => 'advanced the stage of',
            'complete'       => 'completed',
            'remind'         => 'logged reminders for',
            'assign_manager' => 'reassigned the manager on',
            'set_due_date'   => 'changed the due date on',
        ];

        /*
         * A bulk action is one action, so it commits once.
         *
         * Without this, a failure part way through advanced some of the selected
         * reviews and left the rest behind - and because the single activity log
         * entry is written only after the loop, the trail would say nothing had
         * happened at all. The screen reports "N updated" from a counter, so
         * nobody would see which N.
         */
        $affected = DB::transaction(function () use ($reviews, $action, $validated, $now, &$skipped, $context, $tenant, $labels, $scales, $request) {
            $affected = 0;
            $recorded = 0;

            foreach ($reviews as $review) {
                // The one step that puts a SELF-REVIEW in front of the manager is also an event (24 Dec 2026), here as in advance(): the trail before the move is read before the stage is written.
                $reachesManager = false;
                $before = [];

                switch ($action) {
                    case 'advance':
                        $index = array_search($review->stage, PerformanceReview::STAGES, true);
                        $index = $index === false ? 0 : $index;

                        $target = $validated['stage'] ?? (PerformanceReview::STAGES[$index + 1] ?? null);

                        if (!$target || $target === $review->stage) {
                            $skipped[] = (int) $review->id;
                            continue 2;
                        }

                        $reachesManager = $review->stage === self::SELF_REVIEW_STAGE && $target === 'manager_review';
                        $before = $reachesManager ? $this->selfReviewTrail((int) $tenant, (int) $review->id) : [];

                        $review->stage = $target;
                        $review->status = $target === 'completed' ? 'completed' : 'in_progress';

                        if ($target === 'completed') {
                            $review->is_draft = false;
                            $review->finalized_at = $now;

                            $effective = $review->calibrated_rating ?? $review->manager_rating ?? $review->self_rating;
                            if ($effective !== null) {
                                $review->overall_rating = $effective;
                                $review->overall_rating_label = $this->ratingLabel((float) $effective, $scales[(int) $review->cycle_id] ?? RatingScale::DEFAULT_POINTS);
                            }
                        }
                        break;

                    case 'complete':
                        if ($review->stage === 'completed') {
                            $skipped[] = (int) $review->id;
                            continue 2;
                        }
                        $review->stage = 'completed';
                        $review->status = 'completed';
                        $review->is_draft = false;
                        $review->finalized_at = $now;

                        $effective = $review->calibrated_rating ?? $review->manager_rating ?? $review->self_rating;
                        if ($effective !== null) {
                            $review->overall_rating = $effective;
                            $review->overall_rating_label = $this->ratingLabel((float) $effective, $scales[(int) $review->cycle_id] ?? RatingScale::DEFAULT_POINTS);
                        }
                        break;

                    case 'remind':
                        $review->last_reminder_at = $now;
                        break;

                    case 'assign_manager':
                        $review->manager_id = (int) $validated['manager_id'];
                        break;

                    case 'set_due_date':
                        $review->due_date = $validated['due_date'];
                        break;
                }

                $review->updated_by = $context['user_id'];
                $review->save();
                $affected++;

                // Recorded in the same transaction as the move, by the person who pressed the button, exactly as advance() does (the manager is told by the dispatcher that reads it).
                if ($reachesManager) {
                    $this->recordSelfReviewMoved('performance.self_review_passed_on', $context, $review, $before);
                    $recorded++;
                }
            }

            // THE LINE THE FLOOR WOULD HAVE WRITTEN. Every event written through Audit::event marks the request as recorded, and the coverage floor then stays silent for the WHOLE request,
            // so the one line that says who ran a bulk action and when (`performance.reviews_bulk`) would be lost with it. When this request recorded a typed event, the same line is written
            // here, in the same transaction, with the type and the three facts the floor writes itself (ChangeFloor::declaredEvent): the log keeps both. A bulk request that recorded none is
            // left to the floor, as before.
            if ($recorded > 0) {
                \App\Domain\Audit\Audit::event('performance.reviews_bulk')
                    ->tenant((int) $tenant)
                    ->actor((int) $context['user_id'])
                    ->module('performance')
                    ->subject('performance_review', null)
                    ->with([
                        'area' => \App\Domain\Audit\AuditCatalogue::moduleName('performance'),
                        'path' => ltrim((string) ($request->route()?->uri() ?? 'api/performance/reviews/bulk'), '/'),
                        'method' => $request->getMethod(),
                    ])
                    ->write();
            }

            $this->logPerformanceActivity(
                $tenant,
                $context['user_id'],
                'bulk_' . $action,
                $labels[$action] . ' ' . $affected . ' review(s)',
                'review',
                null,
                $affected . ' review(s)',
                null,
                null,
                $reviews->first()->cycle_id
            );

            return $affected;
        });

        return $this->performanceResponse([
            'affected' => $affected,
            'skipped'  => $skipped,
        ], $affected . ' review(s) updated');
    }

    /**
     * DELETE /api/performance/reviews/{id}
     * Removes a participant from a cycle (soft delete).
     */
    public function destroy(Request $request, $id)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $review = PerformanceReview::where('sub_institute_id', $tenant)->find($id);

        if (!$review) {
            return $this->performanceError('Review not found', 404);
        }

        // A participant is not removed from a CLOSED cycle (25 Dec 2026): the reviews of a closed cycle are what was closed.
        if ($closed = CycleLock::refusal($tenant, $review->cycle_id)) {
            return $this->performanceError($closed, 422);
        }

        $employeeName = $this->employeeName($tenant, (int) $review->user_id);
        $cycleId = $review->cycle_id;

        $review->deleted_by = $context['user_id'];
        $review->save();
        $review->delete();

        $this->logPerformanceActivity(
            $tenant,
            $context['user_id'],
            'deleted_review',
            'removed ' . $employeeName . ' from the review cycle',
            'review',
            (int) $id,
            $employeeName,
            null,
            null,
            $cycleId
        );

        return $this->performanceResponse(['id' => (int) $id], 'Review removed');
    }

    /* ------------------------------------------------------------------ *
     * Shared query + presentation
     * ------------------------------------------------------------------ */

    /**
     * One join set for the table, the board and the sidebar so all three render
     * identical employee / department / manager / cycle values.
     */
    private function baseQuery(int $tenant, array $filters, ?array $context = null)
    {
        $query = DB::table('s_performance_reviews as r')
            ->leftJoin('tbluser as emp', 'emp.id', '=', 'r.user_id')
            ->leftJoin('tbluser as mgr', 'mgr.id', '=', 'r.manager_id')
            ->leftJoin('hrms_departments as dept', 'dept.id', '=', 'r.department_id')
            ->leftJoin('s_performance_cycles as c', 'c.id', '=', 'r.cycle_id')
            // Joined rather than resolved per row: presentRow() runs once per
            // table row, and a lookup there would be an N+1 on every page load.
            ->leftJoin('tbluser as upd', 'upd.id', '=', 'r.updated_by')
            ->where('r.sub_institute_id', $tenant)
            ->whereNull('r.deleted_at')
            ->select([
                'r.*',
                'emp.first_name as emp_first_name',
                'emp.last_name as emp_last_name',
                'emp.user_name as emp_user_name',
                'emp.employee_no as emp_employee_no',
                'emp.joined_date as emp_joined_date',
                'emp.city as emp_city',
                'emp.image as emp_image',
                'mgr.first_name as mgr_first_name',
                'mgr.last_name as mgr_last_name',
                'mgr.user_name as mgr_user_name',
                'dept.department as department_name',
                'upd.first_name as upd_first_name',
                'upd.last_name as upd_last_name',
                'upd.user_name as upd_user_name',
                'c.name as cycle_name',
                'c.code as cycle_code',
                'c.cycle_type as cycle_type',
                'c.status as cycle_status',
                'c.period_start as cycle_period_start',
                'c.period_end as cycle_period_end',
                'c.self_review_due as cycle_self_review_due',
                'c.manager_review_due as cycle_manager_review_due',
                'c.calibration_due as cycle_calibration_due',
                'c.final_review_due as cycle_final_review_due',
            ]);

        if (!empty($filters['cycle_id'])) {
            $query->where('r.cycle_id', $filters['cycle_id']);
        }

        if (!empty($filters['department_id'])) {
            $query->where('r.department_id', $filters['department_id']);
        }

        if (!empty($filters['manager_id'])) {
            $query->where('r.manager_id', $filters['manager_id']);
        }

        if (!empty($filters['status'])) {
            $query->where('r.status', $filters['status']);
        }

        if (!empty($filters['stage'])) {
            $query->where('r.stage', $filters['stage']);
        }

        if (!empty($filters['user_id_filter'])) {
            $query->where('r.user_id', $filters['user_id_filter']);
        }

        if (!empty($filters['jobrole'])) {
            $query->where('r.jobrole', $filters['jobrole']);
        }

        if (!empty($filters['rating_min'])) {
            $query->where('r.overall_rating', '>=', $filters['rating_min']);
        }

        if (!empty($filters['rating_max'])) {
            $query->where('r.overall_rating', '<=', $filters['rating_max']);
        }

        // A rating filter must not answer differently depending on a rating the caller may not read: the reviews of their own that hold their ratings back never match one, so
        // "is it above 4.2?" has the same answer whatever the hidden value is.
        if (!empty($filters['rating_min']) || !empty($filters['rating_max'])) {
            $heldBack = $context !== null ? $this->heldBackReviewSql($context, 'r') : null;

            if ($heldBack !== null) {
                $query->whereRaw('NOT ' . $heldBack);
            }
        }

        if (!empty($filters['overdue_only'])) {
            $query->whereNotNull('r.due_date')
                ->where('r.due_date', '<', now()->toDateString())
                ->where('r.stage', '!=', 'completed');
        }

        if (!empty($filters['search'])) {
            $search = '%' . $filters['search'] . '%';
            $query->where(function ($q) use ($search) {
                $q->where('emp.first_name', 'like', $search)
                    ->orWhere('emp.last_name', 'like', $search)
                    ->orWhere('emp.user_name', 'like', $search)
                    ->orWhere('emp.employee_no', 'like', $search)
                    ->orWhere('r.jobrole', 'like', $search)
                    ->orWhere('dept.department', 'like', $search);
            });
        }

        return $query;
    }

    /** The exact shape the table row, kanban card and sidebar all consume. */
    /**
     * presentRow() for one caller.
     *
     * A person reading THEIR OWN review before it is completed must not receive the manager's rating and comments, the calibrated rating, the potential rating or the overall rating:
     * those are still being decided about them (calibration is an HR-only conversation) and the screen only shows them once the review is finished. They are sent as null, not left to
     * the screen to hide. Only the SUBJECT's own row is held back, and from everybody but the people who read the whole organisation (HR, executives, auditors): a reporting manager or a
     * department head is held back from their OWN review like any other employee; a manager (or any person who is not the subject, even on an Employee profile) reading a report's row keeps
     * what they write; and nothing is held back once the review is completed. ResolvesPerformanceContext::reviewIsHeldBack() is the one rule every other reader of review fields shares.
     */
    private function presentRowFor($row, array $context): array
    {
        $presented = $this->presentRow($row);

        return $this->reviewIsHeldBack($context, (int) $row->user_id, $row->stage) ? $this->withoutHeldBackReviewFields($presented) : $presented;
    }

    /**
     * The two things the Employee's self-review screen reads on a row of the list and of the sidebar (SELF-REVIEW-AND-AUDIT-CONTRACT C2, 23 Dec 2026): `rating_scale`, the points of the review's
     * cycle (3 to 10, the default 5), and `can_self_review`, whether the caller is the person the review is about AND it is at the self-review stage. Neither says anything a caller may not read:
     * the points belong to the cycle, and the flag is about the caller alone. The board and the answers of update and advance do not carry them.
     *
     * @param  array<int, int>  $scales  cycle id => points, from ratingScalesOf() (one query for every row on the page)
     * @return array{rating_scale: int, can_self_review: bool}
     */
    private function selfReviewFieldsOf($row, array $context, array $scales): array
    {
        $callerId = (int) ($context['user_id'] ?? 0);

        return [
            'rating_scale'    => $scales[(int) $row->cycle_id] ?? RatingScale::DEFAULT_POINTS,
            'can_self_review' => $callerId > 0 && (int) $row->user_id === $callerId && $row->stage === self::SELF_REVIEW_STAGE,
        ];
    }

    /**
     * What the list is sorted by when it is sorted by overall rating. For a caller who is held back from the rating of their own unfinished reviews, those rows sort as if they had no
     * rating, so the order of the list says nothing about a value they may not read.
     */
    private function ratingOrderColumn(array $context)
    {
        $heldBack = $this->heldBackReviewSql($context, 'r');

        return $heldBack === null ? 'r.overall_rating' : DB::raw('CASE WHEN ' . $heldBack . ' THEN NULL ELSE r.overall_rating END');
    }

    private function presentRow($row): array
    {
        $employeeName = trim(($row->emp_first_name ?? '') . ' ' . ($row->emp_last_name ?? ''));
        $employeeName = $employeeName !== '' ? $employeeName : ($row->emp_user_name ?? 'Unknown');

        $managerName = trim(($row->mgr_first_name ?? '') . ' ' . ($row->mgr_last_name ?? ''));
        $managerName = $managerName !== '' ? $managerName : ($row->mgr_user_name ?? null);

        $updatedByName = trim(($row->upd_first_name ?? '') . ' ' . ($row->upd_last_name ?? ''));
        $updatedByName = $updatedByName !== '' ? $updatedByName : ($row->upd_user_name ?? null);

        $isOverdue = $row->due_date
            && $row->stage !== 'completed'
            && \Carbon\Carbon::parse($row->due_date)->lt(now()->startOfDay());

        return [
            'id'       => (int) $row->id,
            'employee' => [
                'id'          => (int) $row->user_id,
                'name'        => $employeeName,
                'employee_no' => $row->emp_employee_no,
                'initials'    => $this->initialsOf($employeeName),
                'image'       => $row->emp_image,
                'joined_date' => $row->emp_joined_date,
                'joined_label'=> $this->dateLabel($row->emp_joined_date),
                'location'    => $row->emp_city,
            ],
            'department_id'          => $row->department_id ? (int) $row->department_id : null,
            'department'             => $row->department_name,
            'jobrole'                => $row->jobrole,
            'manager_id'             => $row->manager_id ? (int) $row->manager_id : null,
            'manager'                => $managerName,
            'manager_initials'       => $managerName ? $this->initialsOf($managerName) : null,
            'cycle_id'               => (int) $row->cycle_id,
            'cycle'                  => $row->cycle_name,
            'cycle_type'             => $row->cycle_type,
            'cycle_type_label'       => $row->cycle_type ? ucwords(str_replace('_', ' ', $row->cycle_type)) : null,
            'stage'                  => $row->stage,
            'stage_label'            => $this->stageLabel($row->stage),
            'status'                 => $row->status,
            'status_label'           => $this->statusLabel($row->status),
            'self_rating'            => $row->self_rating !== null ? (float) $row->self_rating : null,
            'manager_rating'         => $row->manager_rating !== null ? (float) $row->manager_rating : null,
            'calibrated_rating'      => $row->calibrated_rating !== null ? (float) $row->calibrated_rating : null,
            'overall_rating'         => $row->overall_rating !== null ? (float) $row->overall_rating : null,
            'overall_rating_label'   => $row->overall_rating_label,
            'potential_rating'       => $row->potential_rating !== null ? (float) $row->potential_rating : null,
            'potential_rating_label' => $row->potential_rating_label,
            'is_draft'               => (bool) $row->is_draft,
            'self_comments'          => $row->self_comments,
            'manager_comments'       => $row->manager_comments,
            'due_date'               => $row->due_date,
            'due_label'              => $this->dateLabel($row->due_date),
            'is_overdue'             => (bool) $isOverdue,
            'self_submitted_label'   => $this->dateTimeLabel($row->self_submitted_at),
            'manager_submitted_label'=> $this->dateTimeLabel($row->manager_submitted_at),
            'calibrated_label'       => $this->dateTimeLabel($row->calibrated_at),
            'finalized_label'        => $this->dateTimeLabel($row->finalized_at),
            'last_reminder_label'    => $this->dateTimeLabel($row->last_reminder_at),
            'updated_at'             => $row->updated_at,
            'updated_label'          => $this->dateTimeLabel($row->updated_at),
            'updated_by_id'          => $row->updated_by ? (int) $row->updated_by : null,
            'updated_by'             => $updatedByName,
            'updated_by_initials'    => $updatedByName ? $this->initialsOf($updatedByName) : null,
        ];
    }

    /** Display name used in activity descriptions. */
    private function employeeName(int $tenant, int $userId): string
    {
        return $this->resolveActorName($userId) ?? 'employee #' . $userId;
    }
}
