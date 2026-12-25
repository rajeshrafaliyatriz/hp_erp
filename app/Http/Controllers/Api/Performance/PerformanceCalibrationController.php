<?php

namespace App\Http\Controllers\Api\Performance;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Performance\Concerns\ResolvesPerformanceContext;
use App\Models\Performance\PerformanceCalibrationSession;
use App\Models\Performance\PerformanceReview;
use App\Services\Performance\CycleLock;
use App\Services\Performance\RatingScale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The Calibration tab: sessions, the per-session rating grid (proposed vs
 * calibrated) and the distribution guardrail.
 *
 * The calibrated rating itself is written onto s_performance_reviews so the main
 * table, the stepper and the KPIs all read one value.
 */
class PerformanceCalibrationController extends Controller
{
    use ResolvesPerformanceContext;

    private const SORTABLE = ['name', 'scheduled_at', 'status', 'participant_count', 'created_at'];

    private const AUDIT_LABELS = [
        'name'                => 'Session Name',
        'department_id'       => 'Department',
        'facilitator_id'      => 'Facilitator',
        'scheduled_at'        => 'Scheduled At',
        'status'              => 'Status',
        'distribution_target' => 'Distribution Target',
        'notes'               => 'Notes',
    ];

    /** GET /api/performance/calibration-sessions */
    public function index(Request $request)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $filters = $this->performanceFilters($request);
        ['page' => $page, 'per_page' => $perPage] = $this->performancePaging($request);
        [$sortBy, $sortDir] = $this->performanceSort($request, self::SORTABLE, 'scheduled_at', 'asc');

        $query = $this->baseQuery($tenant, $filters);
        $total = (clone $query)->count('s.id');

        $rows = $query
            ->orderBy('s.' . $sortBy, $sortDir)
            ->orderByDesc('s.id')
            ->forPage($page, $perPage)
            ->get();

        // Live participant / average-rating figures per session, in one query.
        $sessionIds = $rows->pluck('id')->all();

        $stats = empty($sessionIds) ? collect() : DB::table('s_performance_reviews')
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->whereIn('calibration_session_id', $sessionIds)
            ->select(
                'calibration_session_id',
                DB::raw('COUNT(*) as participants'),
                DB::raw('AVG(overall_rating) as avg_rating'),
                DB::raw('SUM(calibrated_rating IS NOT NULL) as calibrated')
            )
            ->groupBy('calibration_session_id')
            ->get()
            ->keyBy('calibration_session_id');

        return $this->performanceResponse(
            $rows->map(fn ($row) => $this->present($row, $stats[$row->id] ?? null))->all(),
            'Success',
            200,
            [
                'pagination' => [
                    'page'      => $page,
                    'per_page'  => $perPage,
                    'total'     => $total,
                    'last_page' => (int) max(1, ceil($total / $perPage)),
                ],
                'summary' => [
                    'total'       => $total,
                    'scheduled'   => (clone $query)->where('s.status', 'scheduled')->count('s.id'),
                    'in_progress' => (clone $query)->where('s.status', 'in_progress')->count('s.id'),
                    'completed'   => (clone $query)->where('s.status', 'completed')->count('s.id'),
                    'locked'      => (clone $query)->where('s.status', 'locked')->count('s.id'),
                ],
            ]
        );
    }

    /** POST /api/performance/calibration-sessions */
    public function store(Request $request)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];

        $validated = $request->validate([
            'name'                => 'required|string|max:191',
            'cycle_id'            => 'required|integer',
            'department_id'       => 'nullable|integer',
            'facilitator_id'      => 'nullable|integer',
            'scheduled_at'        => 'nullable|date',
            'status'              => 'nullable|in:scheduled,in_progress,completed,locked',
            'distribution_target' => 'nullable|array',
            'notes'               => 'nullable|string',
            // When true, every review in the cycle (optionally the department) is
            // attached to the new session so the grid opens populated.
            'attach_reviews'      => 'nullable|boolean',
        ]);

        $this->refuseSharesThatDoNotAddUp($validated['distribution_target'] ?? null);

        $cycleExists = DB::table('s_performance_cycles')
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->where('id', $validated['cycle_id'])
            ->exists();

        if (!$cycleExists) {
            return $this->performanceError('Cycle not found', 422);
        }

        // A calibration session is not made in a CLOSED cycle (25 Dec 2026): it would claim the cycle's reviews.
        if ($closed = CycleLock::refusal($tenant, (int) $validated['cycle_id'])) {
            return $this->performanceError($closed, 422);
        }

        $attach = (bool) ($validated['attach_reviews'] ?? true);
        unset($validated['attach_reviews']);

        /*
         * Creating the session and claiming its reviews is one act. Half of it
         * is a session whose participant_count disagrees with the number of
         * reviews actually pointing at it - and the grid reads the reviews while
         * the list reads the count, so the two screens would contradict each
         * other with nothing to say which was right.
         */
        $session = DB::transaction(function () use ($validated, $tenant, $context, $attach) {
            $session = PerformanceCalibrationSession::create(array_merge($validated, [
                'sub_institute_id' => $tenant,
                'status'           => $validated['status'] ?? 'scheduled',
                'created_by'       => $context['user_id'],
                'updated_by'       => $context['user_id'],
            ]));

            $attached = 0;

            if ($attach) {
                $attached = DB::table('s_performance_reviews')
                    ->where('sub_institute_id', $tenant)
                    ->whereNull('deleted_at')
                    ->where('cycle_id', $session->cycle_id)
                    ->when($session->department_id, fn ($q) => $q->where('department_id', $session->department_id))
                    ->whereNull('calibration_session_id')
                    ->update([
                        'calibration_session_id' => $session->id,
                        'updated_at'             => now(),
                    ]);
            }

            $session->participant_count = $attached;
            $session->save();

            $this->logPerformanceActivity(
                $tenant,
                $context['user_id'],
                'created_calibration_session',
                'created calibration session ' . $session->name . ' with ' . $attached . ' participant(s)',
                'calibration',
                $session->id,
                $session->name,
                null,
                null,
                (int) $session->cycle_id
            );

            return $session;
        });

        return $this->performanceResponse($this->presentModel($session), 'Calibration session created', 201);
    }

    /** PUT /api/performance/calibration-sessions/{id} */
    public function update(Request $request, $id)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $session = PerformanceCalibrationSession::where('sub_institute_id', $tenant)->find($id);

        if (!$session) {
            return $this->performanceError('Calibration session not found', 404);
        }

        // A session of a CLOSED cycle is not changed (25 Dec 2026), even with `force`; the way back is the cycle's reopen.
        if ($closed = CycleLock::refusal($tenant, $session->cycle_id)) {
            return $this->performanceError($closed, 422);
        }

        if ($session->status === 'locked' && !$request->boolean('force')) {
            return $this->performanceError('A locked session cannot be edited', 422);
        }

        $validated = $request->validate([
            'name'                => 'sometimes|required|string|max:191',
            'department_id'       => 'nullable|integer',
            'facilitator_id'      => 'nullable|integer',
            'scheduled_at'        => 'nullable|date',
            'status'              => 'nullable|in:scheduled,in_progress,completed,locked',
            'distribution_target' => 'nullable|array',
            'notes'               => 'nullable|string',
        ]);

        $this->refuseSharesThatDoNotAddUp($validated['distribution_target'] ?? null);

        // The audit diff compares text, and the target is an array on both sides (the model casts it): handed over as arrays the diff answered "Array to string conversion" and a save that
        // carried a target was a 500 (found 24 Dec 2026, while the shares were being checked). Both sides are compared, and recorded, as the JSON the column holds.
        $changes = $this->diffPerformanceChanges($this->withTargetAsText($session->getOriginal()), $this->withTargetAsText($validated), self::AUDIT_LABELS);

        $session->fill($validated);
        $session->updated_by = $context['user_id'];
        $session->save();

        if (!empty($changes)) {
            $this->logPerformanceActivity(
                $tenant,
                $context['user_id'],
                'updated_calibration_session',
                'updated calibration session ' . $session->name,
                'calibration',
                $session->id,
                $session->name,
                $changes,
                null,
                (int) $session->cycle_id
            );
        }

        return $this->performanceResponse($this->presentModel($session), 'Calibration session updated');
    }

    /**
     * GET /api/performance/calibration-sessions/{id}/grid
     *
     * The calibration grid: every attached review with its proposed rating
     * (manager/self) next to its calibrated rating, plus the live distribution
     * against the session's target.
     */
    public function grid(Request $request, $id)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $session = PerformanceCalibrationSession::where('sub_institute_id', $tenant)->find($id);

        if (!$session) {
            return $this->performanceError('Calibration session not found', 404);
        }

        $rows = DB::table('s_performance_reviews as r')
            ->leftJoin('tbluser as emp', 'emp.id', '=', 'r.user_id')
            ->leftJoin('tbluser as mgr', 'mgr.id', '=', 'r.manager_id')
            ->leftJoin('hrms_departments as dept', 'dept.id', '=', 'r.department_id')
            ->where('r.sub_institute_id', $tenant)
            ->whereNull('r.deleted_at')
            ->where('r.calibration_session_id', $session->id)
            ->orderByDesc('r.overall_rating')
            ->orderBy('emp.first_name')
            ->get([
                'r.id', 'r.user_id', 'r.cycle_id', 'r.jobrole', 'r.stage', 'r.status',
                'r.self_rating', 'r.manager_rating', 'r.calibrated_rating',
                'r.overall_rating', 'r.overall_rating_label', 'r.potential_rating',
                'emp.first_name', 'emp.last_name', 'emp.user_name', 'emp.employee_no',
                'mgr.first_name as mgr_first_name', 'mgr.last_name as mgr_last_name',
                'dept.department as department_name',
            ]);

        // every rating is worded on the scale of the cycle its review belongs to (one query for all of them)
        $scales = $this->ratingScalesOf($rows->pluck('cycle_id'));
        $pointsOf = [];

        $participants = $rows->map(function ($row) use ($scales, &$pointsOf) {
            $points = $scales[(int) $row->cycle_id] ?? RatingScale::DEFAULT_POINTS;
            $pointsOf[(int) $row->id] = $points;

            $name = trim(($row->first_name ?? '') . ' ' . ($row->last_name ?? ''));
            $name = $name !== '' ? $name : ($row->user_name ?? 'Unknown');

            $managerName = trim(($row->mgr_first_name ?? '') . ' ' . ($row->mgr_last_name ?? ''));

            $proposed = $row->manager_rating ?? $row->self_rating;

            return [
                'review_id'            => (int) $row->id,
                'user_id'              => (int) $row->user_id,
                'employee_name'        => $name,
                'employee_initials'    => $this->initialsOf($name),
                'employee_no'          => $row->employee_no,
                'department'           => $row->department_name,
                'jobrole'              => $row->jobrole,
                'manager'              => $managerName !== '' ? $managerName : null,
                'stage'                => $row->stage,
                'stage_label'          => $this->stageLabel($row->stage),
                'self_rating'          => $row->self_rating !== null ? (float) $row->self_rating : null,
                'manager_rating'       => $row->manager_rating !== null ? (float) $row->manager_rating : null,
                'proposed_rating'      => $proposed !== null ? (float) $proposed : null,
                'proposed_label'       => $this->ratingLabel($proposed !== null ? (float) $proposed : null, $points),
                'calibrated_rating'    => $row->calibrated_rating !== null ? (float) $row->calibrated_rating : null,
                'calibrated_label'     => $this->ratingLabel($row->calibrated_rating !== null ? (float) $row->calibrated_rating : null, $points),
                'overall_rating'       => $row->overall_rating !== null ? (float) $row->overall_rating : null,
                'overall_rating_label' => $row->overall_rating_label,
                'potential_rating'     => $row->potential_rating !== null ? (float) $row->potential_rating : null,
                // The delta the grid highlights: how far calibration moved the rating.
                'delta'                => ($row->calibrated_rating !== null && $proposed !== null)
                    ? round((float) $row->calibrated_rating - (float) $proposed, 2)
                    : null,
            ];
        })->all();

        // Live distribution vs the session's target, per rating band.
        $target = $session->distribution_target ?? [];
        $rated = collect($participants)->filter(fn ($p) => $p['overall_rating'] !== null);
        $ratedCount = $rated->count();

        $distribution = [];
        foreach ([5, 4, 3, 2, 1] as $band) {
            // a band is a position on the five words; each rating falls in it on the scale of its own cycle (on the default 5 points: the rating rounded, as always)
            $count = $rated->filter(
                fn ($p) => RatingScale::bandOf($p['overall_rating'], $pointsOf[$p['review_id']] ?? RatingScale::DEFAULT_POINTS) == $band
            )->count();

            $actualPct = $ratedCount > 0 ? round($count / $ratedCount * 100, 1) : 0.0;
            $targetPct = isset($target[(string) $band]) ? (float) $target[(string) $band] : null;

            $distribution[] = [
                'band'       => $band,
                'label'      => $this->ratingLabel((float) $band),
                'count'      => $count,
                'actual_pct' => $actualPct,
                'target_pct' => $targetPct,
                'variance'   => $targetPct !== null ? round($actualPct - $targetPct, 1) : null,
            ];
        }

        return $this->performanceResponse([
            'session'      => $this->presentModel($session),
            'participants' => $participants,
            'distribution' => $distribution,
            'rated_count'  => $ratedCount,
            'total_count'  => count($participants),
        ]);
    }

    /**
     * PUT /api/performance/calibration-sessions/{id}/calibrate
     *
     * Writes calibrated ratings onto the reviews in this session. Accepts one
     * {review_id, rating} pair or a `ratings` array for the whole grid.
     */
    public function calibrate(Request $request, $id)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $session = PerformanceCalibrationSession::where('sub_institute_id', $tenant)->find($id);

        if (!$session) {
            return $this->performanceError('Calibration session not found', 404);
        }

        if ($session->status === 'locked') {
            return $this->performanceError('This session is locked; ratings can no longer be changed', 422);
        }

        $validated = $request->validate([
            'review_id'            => 'nullable|integer',
            'rating'               => 'nullable|numeric|min:0|max:10',
            'potential_rating'     => 'nullable|numeric|min:0|max:10',
            'ratings'              => 'nullable|array',
            'ratings.*.review_id'  => 'required_with:ratings|integer',
            'ratings.*.rating'     => 'required_with:ratings|numeric|min:0|max:10',
        ], [
            // the widest scale; a rating is then held to the scale of its own review's cycle below
            'rating.max'           => 'A rating can be at most ' . RatingScale::MAX_POINTS . '.',
            'potential_rating.max' => 'A rating can be at most ' . RatingScale::MAX_POINTS . '.',
            'ratings.*.rating.max' => 'A rating can be at most ' . RatingScale::MAX_POINTS . '.',
        ]);

        $pairs = $validated['ratings'] ?? null;

        if (!$pairs) {
            if (empty($validated['review_id']) || !isset($validated['rating'])) {
                return $this->performanceError('Provide review_id + rating, or a ratings array', 422);
            }

            $pairs = [[
                'review_id'        => $validated['review_id'],
                'rating'           => $validated['rating'],
                'potential_rating' => $validated['potential_rating'] ?? null,
            ]];
        }

        $reviewIds = array_map(fn ($pair) => (int) $pair['review_id'], $pairs);

        $reviews = PerformanceReview::where('sub_institute_id', $tenant)
            ->where('calibration_session_id', $session->id)
            ->whereIn('id', $reviewIds)
            ->get()
            ->keyBy('id');

        // Ratings are not written into a CLOSED cycle (25 Dec 2026): the session's cycle, and the cycle of every review a rating is for, are all asked in one query, and one closed cycle
        // refuses the whole grid (all or none, as the write below).
        if ($closed = CycleLock::refusalAny($tenant, array_merge([$session->cycle_id], $reviews->pluck('cycle_id')->all()))) {
            return $this->performanceError($closed, 422);
        }

        // A rating is from 0 up to the scale of the cycle its review belongs to. The validation above only keeps it within the widest scale (10 points); here it is held to the
        // cycle's own, and one rating outside it refuses the whole grid (all or none, as the write below), naming every wrong one.
        $scales = $this->ratingScalesOf($reviews->pluck('cycle_id'));
        $isGrid = !empty($validated['ratings']);
        $checks = [];
        foreach ($pairs as $index => $pair) {
            $review = $reviews[(int) $pair['review_id']] ?? null;
            if (!$review) {
                continue;
            }
            $points = $scales[(int) $review->cycle_id] ?? RatingScale::DEFAULT_POINTS;
            $checks[$isGrid ? 'ratings.' . $index . '.rating' : 'rating'] = [$pair['rating'] ?? null, $points];
            if (!$isGrid) {
                $checks['potential_rating'] = [$pair['potential_rating'] ?? null, $points];
            }
        }
        $this->refuseRatingOutsideScale($checks);

        $skipped = [];
        $now = now();

        /*
         * A calibration meeting submits the whole grid at once, so all of the
         * ratings land or none of them do. Partway through leaves some people
         * carrying a calibrated rating and the rest their pre-meeting one, with
         * the session still marked `scheduled` - and since the calibrated value
         * overwrites overall_rating, there is then no way to tell from the row
         * which of the two it is.
         *
         * Rows the caller named that are not in this session stay in `skipped`
         * and are reported back rather than aborting: that is a bad request for
         * those ids, not a failure of the ones that are valid.
         */
        $updated = DB::transaction(function () use ($pairs, $reviews, &$skipped, $now, $context, $tenant, $session, $scales) {
            $updated = 0;

            foreach ($pairs as $pair) {
                $review = $reviews[(int) $pair['review_id']] ?? null;

                if (!$review) {
                    $skipped[] = (int) $pair['review_id'];
                    continue;
                }

                $rating = (float) $pair['rating'];
                $previous = $review->calibrated_rating;

                $review->calibrated_rating = $rating;
                $review->calibrated_by = $context['user_id'];
                $review->calibrated_at = $now;

                // The calibrated value becomes the rating the whole screen displays.
                $points = $scales[(int) $review->cycle_id] ?? RatingScale::DEFAULT_POINTS;
                $review->overall_rating = $rating;
                $review->overall_rating_label = $this->ratingLabel($rating, $points);

                if (isset($pair['potential_rating']) && $pair['potential_rating'] !== null) {
                    $review->potential_rating = (float) $pair['potential_rating'];
                    $review->potential_rating_label = $this->ratingLabel((float) $pair['potential_rating'], $points);
                }

                $review->updated_by = $context['user_id'];
                $review->save();
                $updated++;

                $employeeName = $this->resolveActorName((int) $review->user_id) ?? 'an employee';

                $this->logPerformanceActivity(
                    $tenant,
                    $context['user_id'],
                    'calibrated_rating',
                    'calibrated the rating for ' . $employeeName . ' in ' . $session->name,
                    'calibration',
                    $session->id,
                    $employeeName,
                    [[
                        'field' => 'calibrated_rating',
                        'label' => 'Calibrated Rating',
                        'old'   => $previous,
                        'new'   => $rating,
                    ]],
                    (int) $review->id,
                    (int) $review->cycle_id
                );
            }

            // Same transaction: a session still reading `scheduled` after its
            // ratings landed is how the Calibration screen loses track of which
            // meetings have actually happened.
            if ($session->status === 'scheduled' && $updated > 0) {
                $session->status = 'in_progress';
                $session->updated_by = $context['user_id'];
                $session->save();
            }

            return $updated;
        });

        return $this->performanceResponse([
            'updated' => $updated,
            'skipped' => $skipped,
        ], $updated . ' rating(s) calibrated');
    }

    /**
     * POST /api/performance/calibration-sessions/{id}/lock
     *
     * Freezes the session and, unless told otherwise, advances every calibrated
     * review to Final Review - the step the tab's "Lock Session" action performs.
     */
    public function lock(Request $request, $id)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $session = PerformanceCalibrationSession::where('sub_institute_id', $tenant)->find($id);

        if (!$session) {
            return $this->performanceError('Calibration session not found', 404);
        }

        // A session of a CLOSED cycle is not locked (25 Dec 2026): locking moves its reviews on to the final review.
        if ($closed = CycleLock::refusal($tenant, $session->cycle_id)) {
            return $this->performanceError($closed, 422);
        }

        if ($session->status === 'locked') {
            return $this->performanceError('This session is already locked', 422);
        }

        $uncalibrated = DB::table('s_performance_reviews')
            ->where('sub_institute_id', $tenant)
            ->whereNull('deleted_at')
            ->where('calibration_session_id', $session->id)
            ->whereNull('calibrated_rating')
            ->count();

        if ($uncalibrated > 0 && !$request->boolean('force')) {
            return $this->performanceError(
                $uncalibrated . ' participant(s) have no calibrated rating. Re-send with force=1 to lock anyway.',
                422,
                ['uncalibrated' => $uncalibrated]
            );
        }

        $advance = $request->boolean('advance', true);

        /*
         * Locking is a one-way door, so it must be all or nothing. If the
         * reviews advanced to Final Review but the session did not lock, the
         * next lock attempt finds nothing left in the `calibration` stage and
         * reports advancing 0 - the work looks undone when it is already done.
         * The reverse leaves a locked session whose reviews never moved on, and
         * a locked session cannot be edited to fix it.
         */
        $advanced = DB::transaction(function () use ($advance, $tenant, $context, $session) {
            $advanced = 0;

            if ($advance) {
                $advanced = DB::table('s_performance_reviews')
                    ->where('sub_institute_id', $tenant)
                    ->whereNull('deleted_at')
                    ->where('calibration_session_id', $session->id)
                    ->whereNotNull('calibrated_rating')
                    ->where('stage', 'calibration')
                    ->update([
                        'stage'      => 'final_review',
                        'status'     => 'in_progress',
                        'updated_by' => $context['user_id'],
                        'updated_at' => now(),
                    ]);
            }

            $session->status = 'locked';
            $session->locked_at = now();
            $session->updated_by = $context['user_id'];
            $session->save();

            $this->logPerformanceActivity(
                $tenant,
                $context['user_id'],
                'locked_calibration_session',
                'locked calibration session ' . $session->name
                    . ($advanced ? ' and advanced ' . $advanced . ' review(s) to Final Review' : ''),
                'calibration',
                $session->id,
                $session->name,
                [['field' => 'status', 'label' => 'Status', 'old' => 'in_progress', 'new' => 'locked']],
                null,
                (int) $session->cycle_id
            );

            return $advanced;
        });

        return $this->performanceResponse([
            'session'           => $this->presentModel($session),
            'advanced_reviews'  => $advanced,
        ], 'Calibration session locked');
    }

    /** DELETE /api/performance/calibration-sessions/{id} */
    public function destroy(Request $request, $id)
    {
        $context = $this->performanceContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $tenant = $context['sub_institute_id'];
        $session = PerformanceCalibrationSession::where('sub_institute_id', $tenant)->find($id);

        if (!$session) {
            return $this->performanceError('Calibration session not found', 404);
        }

        // A session of a CLOSED cycle is not removed (25 Dec 2026): removing it would release its reviews.
        if ($closed = CycleLock::refusal($tenant, $session->cycle_id)) {
            return $this->performanceError($closed, 422);
        }

        if ($session->status === 'locked') {
            return $this->performanceError('A locked session cannot be deleted', 422);
        }

        $name = $session->name;
        $cycleId = $session->cycle_id;

        /*
         * Detach then delete, in one transaction.
         *
         * The detach existed already, for the reason in its own comment. What it
         * lacked was atomicity, and the two halves fail in opposite directions:
         * detach-without-delete strips every participant off a session that is
         * still listed, and delete-without-detach leaves reviews pointing at a
         * session that is gone, which the grid cannot show and no screen can
         * clear. The second is unrecoverable through the UI.
         */
        DB::transaction(function () use ($tenant, $context, $session, $name, $cycleId, $id) {
            DB::table('s_performance_reviews')
                ->where('sub_institute_id', $tenant)
                ->where('calibration_session_id', $session->id)
                ->update(['calibration_session_id' => null, 'updated_at' => now()]);

            $session->deleted_by = $context['user_id'];
            $session->save();
            $session->delete();

            $this->logPerformanceActivity(
                $tenant,
                $context['user_id'],
                'deleted_calibration_session',
                'deleted calibration session ' . $name,
                'calibration',
                (int) $id,
                $name,
                null,
                null,
                $cycleId ? (int) $cycleId : null
            );
        });

        return $this->performanceResponse(['id' => (int) $id], 'Calibration session deleted');
    }

    /* ------------------------------------------------------------------ */

    /**
     * The shares of a session's target distribution (T-B25, 24 Dec 2026): a target that is given is one number for each share, each from 0 to 100, and the shares add up to 100. A target
     * that is not given (null, or none sent) is no target and is not checked. The keys are the screen's own (the five rating words, '5' down to '1'): none is invented or renamed here.
     *
     * "Add up to 100" allows a difference of less than 0.01, for shares typed with decimals (33.33 + 33.33 + 33.34). The sum is rounded to 6 decimals before it is compared, so that 99.99
     * and 100.01 are exactly 0.01 away and refused, whatever the floating-point error of adding them.
     *
     * @param  array<array-key, mixed>|null  $target
     *
     * @throws ValidationException  422, `message` is the sentence (the same shape as any refused validation, see refuseRatingOutsideScale())
     */
    private function refuseSharesThatDoNotAddUp(?array $target): void
    {
        if ($target === null) {
            return;
        }

        $sum = 0.0;

        foreach ($target as $share) {
            if (!is_numeric($share) || (float) $share < 0 || (float) $share > 100) {
                throw ValidationException::withMessages(['distribution_target' => ['Each share must be a number between 0 and 100.']]);
            }

            $sum += (float) $share;
        }

        if (round(abs($sum - 100), 6) >= 0.01) {
            // at most two decimals, and no trailing zeros: 99 -> "99", 150.5 -> "150.5", 99.99 -> "99.99"
            $shown = rtrim(rtrim(number_format($sum, 2, '.', ''), '0'), '.');

            throw ValidationException::withMessages(['distribution_target' => ['The shares must add up to 100. They add up to ' . $shown . '.']]);
        }
    }

    /**
     * The values of a session for the audit diff, which compares text: the target (an array, because the model casts it) as the JSON the column holds.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function withTargetAsText(array $values): array
    {
        if (is_array($values['distribution_target'] ?? null)) {
            $values['distribution_target'] = json_encode($values['distribution_target']);
        }

        return $values;
    }

    private function baseQuery(int $tenant, array $filters)
    {
        $query = DB::table('s_performance_calibration_sessions as s')
            ->leftJoin('hrms_departments as dept', 'dept.id', '=', 's.department_id')
            ->leftJoin('tbluser as fac', 'fac.id', '=', 's.facilitator_id')
            ->leftJoin('s_performance_cycles as c', 'c.id', '=', 's.cycle_id')
            ->where('s.sub_institute_id', $tenant)
            ->whereNull('s.deleted_at')
            ->select([
                's.*',
                'dept.department as department_name',
                'fac.first_name as fac_first_name',
                'fac.last_name as fac_last_name',
                'fac.user_name as fac_user_name',
                'c.name as cycle_name',
            ]);

        if (!empty($filters['cycle_id'])) {
            $query->where('s.cycle_id', $filters['cycle_id']);
        }

        if (!empty($filters['department_id'])) {
            $query->where('s.department_id', $filters['department_id']);
        }

        if (!empty($filters['status'])
            && in_array($filters['status'], ['scheduled', 'in_progress', 'completed', 'locked'], true)) {
            $query->where('s.status', $filters['status']);
        }

        if (!empty($filters['search'])) {
            $search = '%' . $filters['search'] . '%';
            $query->where(function ($q) use ($search) {
                $q->where('s.name', 'like', $search)
                    ->orWhere('dept.department', 'like', $search);
            });
        }

        return $query;
    }

    private function present($row, $stats = null): array
    {
        $facilitator = trim(($row->fac_first_name ?? '') . ' ' . ($row->fac_last_name ?? ''));
        $facilitator = $facilitator !== '' ? $facilitator : ($row->fac_user_name ?? null);

        $participants = $stats ? (int) $stats->participants : (int) $row->participant_count;
        $calibrated = $stats ? (int) $stats->calibrated : 0;

        return [
            'id'                    => (int) $row->id,
            'name'                  => $row->name,
            'cycle_id'              => (int) $row->cycle_id,
            'cycle'                 => $row->cycle_name,
            'department_id'         => $row->department_id ? (int) $row->department_id : null,
            'department'            => $row->department_name,
            'facilitator_id'        => $row->facilitator_id ? (int) $row->facilitator_id : null,
            'facilitator'           => $facilitator,
            'facilitator_initials'  => $facilitator ? $this->initialsOf($facilitator) : null,
            'scheduled_at'          => $row->scheduled_at,
            'scheduled_label'       => $this->dateTimeLabel($row->scheduled_at),
            'status'                => $row->status,
            'status_label'          => $this->statusLabel($row->status),
            'participant_count'     => $participants,
            'calibrated_count'      => $calibrated,
            'calibrated_pct'        => $participants > 0 ? (int) round($calibrated / $participants * 100) : 0,
            'average_rating'        => ($stats && $stats->avg_rating !== null) ? round((float) $stats->avg_rating, 2) : null,
            'distribution_target'   => is_string($row->distribution_target)
                ? json_decode($row->distribution_target, true)
                : $row->distribution_target,
            'notes'                 => $row->notes,
            'locked_at'             => $row->locked_at,
            'locked_label'          => $this->dateTimeLabel($row->locked_at),
            'is_locked'             => $row->status === 'locked',
        ];
    }

    private function presentModel(PerformanceCalibrationSession $session): array
    {
        $row = $this->baseQuery((int) $session->sub_institute_id, [])->where('s.id', $session->id)->first();

        $stats = DB::table('s_performance_reviews')
            ->where('sub_institute_id', $session->sub_institute_id)
            ->whereNull('deleted_at')
            ->where('calibration_session_id', $session->id)
            ->select(
                DB::raw('COUNT(*) as participants'),
                DB::raw('AVG(overall_rating) as avg_rating'),
                DB::raw('SUM(calibrated_rating IS NOT NULL) as calibrated')
            )
            ->first();

        return $this->present($row, $stats);
    }
}
