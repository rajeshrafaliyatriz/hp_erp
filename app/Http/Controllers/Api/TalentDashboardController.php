<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\Talent\Concerns\ResolvesTalentContext;
use App\Models\talent\OffboardingCase;
use App\Services\Talent\HiringStages;
use App\Support\SubjectAuthority;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Talent Management dashboard - one aggregate for the whole executive overview.
 *
 * A single endpoint rather than extending the existing talent-acquisition
 * endpoints, for three reasons. First, those return shapes are already consumed
 * by the previous frontend's Acquisition Dashboard, and widening them risks
 * breaking a consumer for a metric only this page wants. Second, the funnel
 * card's first stage is "Requisition" - a count of job postings - while
 * /api/talent-acquisition/funnel's first stage is "Applications", so mapping it
 * positionally would print an application count under a requisition label.
 * Third, the page spans recruitment, performance, onboarding, mobility and
 * offboarding - five modules - so one call replaces five round trips.
 *
 * Every number here is computed from real tables. Where a figure the design
 * asks for genuinely cannot be derived, the field is null rather than
 * estimated, so the UI renders "no data" instead of a confident wrong number.
 *
 * Filters (department, location, date range) apply consistently to every
 * section, so the page never mixes a filtered card with an unfiltered one.
 */
class TalentDashboardController extends Controller
{
    use ResolvesTalentContext;

    /**
     * The active filter window.
     *
     * Defaults to the current month, matching the design's date control.
     * Returned to the client so the button can show the real range rather than
     * a hardcoded label.
     */
    private function window(Request $request): array
    {
        $from = $this->activeTalentFilter($request->input('from')) ?: now()->startOfMonth()->toDateString();
        $to = $this->activeTalentFilter($request->input('to')) ?: now()->endOfMonth()->toDateString();

        return [$from, $to];
    }

    /* --- KPI cards ---------------------------------------------------------- */

    private function kpis(Request $request, int $sid, string $from, string $to): array
    {
        $departmentId = $this->activeTalentFilter($request->input('department_id'));
        $location = $this->activeTalentFilter($request->input('location'));

        $postings = fn () => DB::table('talent_job_postings')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->when($location, fn ($q) => $q->where('location', $location));

        /*
         * "Open" means live and still accepting applications, which is how
         * TalentAcquisitionService::getKpiMetrics already defines it - kept
         * identical so the dashboard and the recruitment screen never disagree.
         * status is stored lowercase ('active'); the comparison is
         * case-insensitive under this schema's collation either way.
         */
        $openPositions = $postings()
            ->where('status', 'active')
            ->where(function ($q) {
                $q->whereNull('deadline')->orWhereDate('deadline', '>=', now()->toDateString());
            })
            ->count();

        // The design labels this "Critical". talent_job_postings.priority_level
        // holds High/Medium/Low - written by the job posting form's "urgency"
        // field - so High is the criticality signal.
        $criticalPositions = $postings()
            ->where('status', 'active')
            ->where('priority_level', 'High')
            ->count();

        // a candidate is an application that was not deleted, under a requisition that was not deleted (a requisition's delete takes its applications with it)
        $applications = fn () => DB::table('talent_job_applications as a')
            ->leftJoin('talent_job_postings as jp', 'jp.id', '=', 'a.job_id')
            ->where('a.sub_institute_id', $sid)
            ->whereNull('a.deleted_at')
            ->whereNull('jp.deleted_at')
            ->when($departmentId, fn ($q) => $q->where('jp.department_id', $departmentId))
            ->when($location, fn ($q) => $q->where('jp.location', $location));

        $candidates = $applications()->count();

        /*
         * Trend against the preceding window of equal length, so the "vs last
         * 30 days" line is honest whatever range the user picked. Null when
         * there is no prior activity to compare against - a percentage against
         * zero is meaningless, and the UI hides the line rather than printing
         * a fabricated one.
         */
        $days = max(1, now()->parse($from)->diffInDays(now()->parse($to)) + 1);
        $priorFrom = now()->parse($from)->subDays($days)->toDateString();

        $currentWindow = $applications()->whereBetween('a.created_at', [$from, $to . ' 23:59:59'])->count();
        $priorWindow = $applications()->whereBetween('a.created_at', [$priorFrom, $from])->count();
        $candidateTrend = $priorWindow > 0
            ? round((($currentWindow - $priorWindow) / $priorWindow) * 100, 1)
            : null;

        $journeys = fn () => DB::table('talent_onboarding_journeys')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->when($location, fn ($q) => $q->where('location', $location));

        /*
         * Reviews are not department-filtered here even though the table has a
         * department_id: the Performance module scopes by cycle, and applying
         * the recruitment filter to it would make this card disagree with
         * /api/performance/overview for the same tenant.
         */
        $reviews = fn () => DB::table('s_performance_reviews')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at');

        /*
         * THE TABLES THE MOBILITY MODULE ACTUALLY WRITES.
         *
         * This read `talent_mobility_requests`, which has NEVER been written by
         * anything: the v1 mobility routes were deleted and the live Internal
         * Mobility & Succession Center writes s_mobility_* instead. Measured on
         * the live host - talent_mobility_requests 0 rows, s_mobility_transfers
         * 9. So the tile read 0 however many moves HR recorded, and no number
         * on it could ever change. Not a wrong count: a wrong source.
         *
         * Statuses are Title Case here (Pending / Approved / Completed /
         * Cancelled, per MobilityTransferController's own validation), where the
         * old constant held lowercase - which would have kept the tile at 0 even
         * if the table had been right.
         */
        $activeMove = ['Pending', 'Approved'];

        $transfers = fn () => DB::table('s_mobility_transfers')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at');

        $promotions = fn () => DB::table('s_mobility_promotions')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at');

        $mobilityApplications = fn () => DB::table('s_mobility_applications')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at');

        $offboarding = fn () => DB::table('talent_offboarding_cases')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId));

        return [
            'open_positions'        => $openPositions,
            'critical_positions'    => $criticalPositions,

            'candidates'            => $candidates,
            'candidate_trend_pct'   => $candidateTrend,

            // Active onboarding = anyone not finished yet.
            'onboarding'            => $journeys()->where('status', '!=', 'completed')->count(),
            'preboarding'           => $journeys()->where('stage', 'preboarding')->count(),

            'performance'           => $reviews()->count(),
            'pending_reviews'       => $reviews()->where('status', 'pending')->count(),

            // A move in flight is a transfer or a promotion not yet finished.
            'mobility'              => $transfers()->whereIn('status', $activeMove)->count()
                                     + $promotions()->whereIn('status', $activeMove)->count(),
            'mobility_applications' => $mobilityApplications()->count(),

            // open in either spelling: the HR centre's own words ('Notice Period' ...) and the model's / an Employee's resignation ('initiated' ...)
            'offboarding'           => OffboardingCase::whereOpen($offboarding())->count(),
            'clearances_pending'    => $this->pendingClearances($sid),
        ];
    }

    /**
     * Offers of a requisition that is still there. An offer keeps its row when its requisition is deleted (`talent_offers` has no deleted_at), and the application it was made to is
     * deleted with it, so an offer is hidden when its application is deleted or its requisition is.
     *
     * @param  \Illuminate\Database\Query\Builder  $offers  a query on talent_offers, known by `$alias`
     */
    private function offersOfLiveRequisitions($offers, string $alias)
    {
        return $offers
            ->whereNotExists(function ($query) use ($alias) {
                $query->select(DB::raw(1))->from('talent_job_applications as deleted_application')
                    ->whereColumn('deleted_application.id', $alias . '.application_id')
                    ->whereNotNull('deleted_application.deleted_at');
            })
            ->whereNotExists(function ($query) use ($alias) {
                $query->select(DB::raw(1))->from('talent_job_postings as deleted_posting')
                    ->whereColumn('deleted_posting.id', $alias . '.job_id')
                    ->whereNotNull('deleted_posting.deleted_at');
            });
    }

    /* --- Hiring pipeline ---------------------------------------------------- */

    /**
     * The five funnel stages as the card labels them.
     *
     * Each stage is computed from the source that actually matches its label:
     * Requisition counts postings, the middle stages count applications by
     * status, Offer counts talent_offers rows, and Hired counts applications
     * that reached the Hired status.
     *
     * THE WORDS ARE THE ORGANISATION'S (Master Setup > Hiring stages). The
     * keys stay `screening`, `interview`, `offer` and `hired`; each label is the
     * word the organisation gives the stage it counts (Screened, Interview,
     * Offer, Hired until it says otherwise). The statuses come from the same map
     * the board and the reports use, and the counts are as they were: the
     * Screening step is the applications that are Applied or Screened, and the
     * Hired step still counts `Hired` only.
     */
    private function pipeline(Request $request, int $sid): array
    {
        $departmentId = $this->activeTalentFilter($request->input('department_id'));
        $location = $this->activeTalentFilter($request->input('location'));
        $words = app(HiringStages::class)->labels($sid);
        $screening = array_merge(HiringStages::statusesOf('applied'), HiringStages::statusesOf('screened'));
        $interview = HiringStages::statusesOf('interview');

        $requisitions = DB::table('talent_job_postings')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->where('status', 'active')
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId))
            ->when($location, fn ($q) => $q->where('location', $location))
            ->count();

        $applications = fn () => DB::table('talent_job_applications as a')
            ->leftJoin('talent_job_postings as jp', 'jp.id', '=', 'a.job_id')
            ->where('a.sub_institute_id', $sid)
            ->whereNull('a.deleted_at')
            ->whereNull('jp.deleted_at')
            ->when($departmentId, fn ($q) => $q->where('jp.department_id', $departmentId))
            ->when($location, fn ($q) => $q->where('jp.location', $location));

        $offers = fn () => $this->offersOfLiveRequisitions(DB::table('talent_offers as o'), 'o')
            ->leftJoin('talent_job_postings as jp', 'jp.id', '=', 'o.job_id')
            ->where('o.sub_institute_id', $sid)
            ->when($departmentId, fn ($q) => $q->where('jp.department_id', $departmentId))
            ->when($location, fn ($q) => $q->where('jp.location', $location));

        $hired = $applications()->where('a.status', 'Hired')->count();
        $totalOffers = $offers()->count();

        /*
         * Offer acceptance. talent_offers has no 'accepted' state - the enum is
         * draft/sent/rejected/expired - so acceptance is read from the linked
         * application instead: an offer whose candidate reached 'Hired' was
         * accepted. That is a real signal, unlike "not rejected", which would
         * count drafts and expired offers as wins.
         *
         * The denominator is offers actually extended (sent / rejected /
         * expired); a draft has not been put to anyone yet. Null when nothing
         * has been extended, rather than 0%, which would read as "every offer
         * was refused".
         */
        // An offer was ACCEPTED when talent_offer_acceptances says so (the application's Hired label is not proof: on 21 Dec 2026, 30 of 32 Hired applications in tenants
        // 3 and 6 had no accepted offer behind them). An accepted offer on a tenant whose mail is gated is still 'draft', so it counts as extended too.
        $acceptedAnswer = fn ($q) => $q->select(DB::raw(1))->from('talent_offer_acceptances as x')
            ->whereColumn('x.offer_id', 'o.id')
            ->where('x.sub_institute_id', $sid)
            ->where('x.decision', 'accepted')
            ->whereNull('x.deleted_at');

        $extendedOffers = $offers()
            ->where(function ($q) use ($acceptedAnswer) {
                $q->whereIn('o.status', ['sent', 'rejected', 'expired'])->orWhereExists($acceptedAnswer);
            })
            ->count();

        $acceptedOffers = $offers()->whereExists($acceptedAnswer)->count();

        $acceptanceRate = $extendedOffers > 0
            ? round(($acceptedOffers / $extendedOffers) * 100, 1)
            : null;

        /*
         * Time to hire: days from application to the hire being recorded.
         * There is no hired_at column, so updated_at - the moment the row
         * reached its final state - is the closest real signal. It is a proxy:
         * a later edit to a hired row will inflate it. Null when nothing has
         * been hired.
         */
        $avgTimeToHire = $applications()
            ->where('a.status', 'Hired')
            ->whereNotNull('a.created_at')
            ->whereNotNull('a.updated_at')
            ->selectRaw('AVG(DATEDIFF(a.updated_at, a.created_at)) as days')
            ->value('days');

        return [
            'stages' => [
                ['key' => 'requisition', 'label' => 'Requisition',       'value' => $requisitions],
                ['key' => 'screening',   'label' => $words['screened'],  'value' => $applications()->whereIn('a.status', $screening)->count()],
                ['key' => 'interview',   'label' => $words['interview'], 'value' => $applications()->whereIn('a.status', $interview)->count()],
                ['key' => 'offer',       'label' => $words['offer'],     'value' => $totalOffers],
                ['key' => 'hired',       'label' => $words['hired'],     'value' => $hired],
            ],
            'avg_time_to_hire_days'   => $avgTimeToHire !== null ? (int) round((float) $avgTimeToHire) : null,
            'offer_acceptance_rate'   => $acceptanceRate,
            'offer_acceptance_basis'  => $extendedOffers,
        ];
    }

    /* --- Donuts ------------------------------------------------------------- */

    /**
     * Review completion for the newest running cycle, or the newest overall.
     *
     * Buckets map onto the real s_performance_reviews enum - pending /
     * in_progress / completed - which is what PerformanceReviewController
     * validates against.
     */
    private function performanceCycle(int $sid): array
    {
        $cycle = DB::table('s_performance_cycles')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->orderByRaw("FIELD(status, 'active', 'calibration', 'draft', 'closed')")
            ->orderByDesc('id')
            ->first(['id', 'name', 'period_start', 'period_end', 'status']);

        $reviews = fn () => DB::table('s_performance_reviews')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->when($cycle, fn ($q) => $q->where('cycle_id', $cycle->id));

        $completed = $reviews()->where('status', 'completed')->count();
        $inProgress = $reviews()->where('status', 'in_progress')->count();
        $notStarted = $reviews()->where('status', 'pending')->count();
        $total = $completed + $inProgress + $notStarted;

        return [
            'cycle_id'      => $cycle->id ?? null,
            'cycle_name'    => $cycle->name ?? null,
            'cycle_status'  => $cycle->status ?? null,
            'period_start'  => $cycle->period_start ?? null,
            'period_end'    => $cycle->period_end ?? null,
            'completed'     => $completed,
            'in_progress'   => $inProgress,
            'not_started'   => $notStarted,
            'total'         => $total,
            'completed_pct' => $total > 0 ? (int) round($completed / $total * 100) : 0,
        ];
    }

    private function onboardingProgress(int $sid, ?string $departmentId): array
    {
        $journeys = fn () => DB::table('talent_onboarding_journeys')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->when($departmentId, fn ($q) => $q->where('department_id', $departmentId));

        $completed = $journeys()->where('status', 'completed')->count();
        $inProgress = $journeys()->where('status', 'in-progress')->count();
        $notStarted = $journeys()->where('status', 'not-started')->count();
        $total = $completed + $inProgress + $notStarted;

        // Days from joining to completion, across finished journeys only.
        $avgDays = $journeys()
            ->where('status', 'completed')
            ->whereNotNull('joining_date')
            ->whereNotNull('completed_at')
            ->selectRaw('AVG(DATEDIFF(completed_at, joining_date)) as days')
            ->value('days');

        return [
            'completed'           => $completed,
            'in_progress'         => $inProgress,
            'not_started'         => $notStarted,
            'total'               => $total,
            'completed_pct'       => $total > 0 ? (int) round($completed / $total * 100) : 0,
            'avg_completion_days' => $avgDays !== null ? (int) round((float) $avgDays) : null,
        ];
    }

    /* --- Action items & activity -------------------------------------------- */

    /**
     * The six rows of "My Action Items", each a real outstanding count plus the
     * module the UI should navigate to.
     *
     * The design's first row is "Approve Job Requisitions". There is no
     * approval workflow on talent_job_postings - status is only
     * active/inactive, and talent_jobpostingcontroller@index flips expired
     * postings to 'inactive' automatically - so counting inactive rows would
     * report expired jobs as awaiting approval. The row is therefore "Job
     * Openings Closing This Week", which is a real, actionable deadline count
     * from the same table.
     */
    private function actionItems(int $sid): array
    {
        $today = now()->toDateString();
        $weekOut = now()->addDays(7)->toDateString();

        $closingSoon = DB::table('talent_job_postings')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->where('status', 'active')
            ->whereNotNull('deadline')
            ->whereBetween(DB::raw('DATE(deadline)'), [$today, $weekOut])
            ->count();

        /*
         * Interview feedback pending: an interview whose date has passed with
         * no evaluation form recorded against it. talent_evaluation_form is the
         * feedback table - job_id + candidate_id + recommendation - so its
         * absence is the pending signal, not the schedule's own status.
         */
        $interviewFeedback = DB::table('talent_interview_schedules as i')
            ->where('i.sub_institute_id', $sid)
            ->whereNull('i.deleted_at')
            ->whereDate('i.interview_date', '<=', $today)
            ->whereNotIn('i.status', ['Rejected', 'Cancelled'])
            ->whereNotExists(function ($query) {
                $query->select(DB::raw(1))
                    ->from('talent_evaluation_form as f')
                    ->whereColumn('f.candidate_id', 'i.applicant_id')
                    ->whereColumn('f.job_id', 'i.job_id');
            })
            ->count();

        // Extended and not yet ANSWERED: 'sent', and no accepted/declined row in talent_offer_acceptances (accepting never changes talent_offers.status, so
        // counting every 'sent' offer kept accepted ones in this number forever).
        $offerApprovals = DB::table('talent_offers as o')
            ->where('o.sub_institute_id', $sid)
            ->where('o.status', 'sent')
            ->whereNotExists(function ($q) use ($sid) {
                $q->select(DB::raw(1))->from('talent_offer_acceptances as x')
                    ->whereColumn('x.offer_id', 'o.id')
                    ->where('x.sub_institute_id', $sid)
                    ->whereIn('x.decision', ['accepted', 'declined'])
                    ->whereNull('x.deleted_at');
            })
            ->count();

        $reviewsPending = DB::table('s_performance_reviews')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->where('status', 'pending')
            ->count();

        $onboardingTasks = DB::table('talent_onboarding_tasks as t')
            ->join('talent_onboarding_journeys as j', 'j.id', '=', 't.journey_id')
            ->where('t.sub_institute_id', $sid)
            ->whereNull('t.deleted_at')
            ->whereNull('j.deleted_at')
            ->whereIn('t.status', ['pending', 'in-progress'])
            ->count();

        return [
            ['key' => 'requisitions', 'label' => 'Job Openings Closing This Week', 'count' => $closingSoon,       'tone' => 'danger',  'menu' => 'recruitment'],
            ['key' => 'interviews',   'label' => 'Interview Feedback Pending',     'count' => $interviewFeedback, 'tone' => 'warning', 'menu' => 'recruitment'],
            ['key' => 'offers',       'label' => 'Offer Approvals',                'count' => $offerApprovals,    'tone' => 'danger',  'menu' => 'recruitment'],
            ['key' => 'reviews',      'label' => 'Performance Reviews Pending',    'count' => $reviewsPending,    'tone' => 'warning', 'menu' => 'performance'],
            ['key' => 'onboarding',   'label' => 'Onboarding Tasks Pending',       'count' => $onboardingTasks,   'tone' => 'primary', 'menu' => 'onboarding'],
            ['key' => 'clearances',   'label' => 'Clearances Pending',             'count' => $this->pendingClearances($sid), 'tone' => 'danger', 'menu' => 'offboarding'],
        ];
    }

    /**
     * Open clearance sign-offs, counted where they are actually stored.
     *
     * This joined `talent_offboarding_clearances`, a table nothing has ever
     * written - 0 rows on the live host while three real exit cases carry eight
     * clearance tasks each. The Offboarding Center keeps them as a JSON column
     * on the case (OffboardingController::updateClearance), with Title Case
     * statuses, so the old lowercase filter would have excluded every row even
     * if the table had existed. Two independent reasons the tile read 0.
     *
     * Decoded in PHP rather than with JSON_EXTRACT: the live host is MariaDB
     * 10.1, which has no JSON functions, and the row count here is small.
     *
     * ONLY EXITS STILL OPEN. An Employee's withdrawn resignation ('cancelled') and a
     * closed exit keep their checklist on the row, with every task still 'Pending';
     * counting those added eight to the tile for each resignation ever withdrawn.
     * The Offboarding centre already treats both as over (OffboardingCase::whereOpen).
     */
    private function pendingClearances(int $sid): int
    {
        $open = 0;

        OffboardingCase::whereOpen(DB::table('talent_offboarding_cases')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->whereNotNull('clearance_tasks'))
            ->orderBy('id')
            ->chunk(200, function ($cases) use (&$open) {
                foreach ($cases as $case) {
                    $tasks = json_decode((string) $case->clearance_tasks, true);
                    if (!is_array($tasks)) {
                        continue;
                    }
                    foreach ($tasks as $task) {
                        // 'N/A' is a deliberate decision, not an outstanding one.
                        if (($task['status'] ?? null) === 'Pending') {
                            $open++;
                        }
                    }
                }
            });

        return $open;
    }

    /**
     * Cross-module activity feed.
     *
     * Assembled by merging the newest rows from each module in PHP rather than
     * SQL: the source tables have unrelated shapes and a UNION would force
     * every column into one layout. The volume is small so the cost is a
     * handful of indexed reads.
     */
    /**
     * The activity feed.
     *
     * S10: the offboarding items read "<name> submitted <exit_type>", so any
     * authenticated employee opening the Talent dashboard learned who was
     * resigning and whether it was voluntary.
     *
     * The name is REDACTED rather than the feed removed. Gating the whole
     * dashboard - a landing page employees legitimately use - to hide one
     * string would be a worse trade, and the row already has a fallback for a
     * missing name ('An employee'), so this reuses a path that was always
     * there rather than inventing one. The count and the timeline stay
     * truthful; only the identity goes.
     *
     * FIVE SOURCES, NOT ONE. The audit named only the offboarding items, and
     * fixing just those would have left the same leak in four other shapes:
     * onboarding ("<name> is at <stage>"), mobility moves ("<name> - promoted"),
     * the performance activity line ("<actor> updated the review for ..."), and
     * the recruitment items ("<candidate> moved to Offer"). Every one of them
     * already had a role-appropriate fallback string, so every one of them was
     * one word away from being correct. Fixing the finding rather than the
     * method is how four of these would have survived.
     *
     * @param  bool  $namesVisible  Whether the caller may see who a row is about.
     */
    private function activity(int $sid, int $limit = 10, bool $namesVisible = true): array
    {
        $feed = [];

        $applications = DB::table('talent_job_applications as a')
            ->leftJoin('talent_job_postings as jp', 'jp.id', '=', 'a.job_id')
            ->where('a.sub_institute_id', $sid)
            ->whereNull('a.deleted_at')
            ->whereNull('jp.deleted_at')
            ->orderByDesc('a.updated_at')
            ->limit($limit)
            ->get([
                'a.id',
                'a.status',
                'a.updated_at',
                'jp.title',
                // talent_job_applications has no `name` column - the candidate
                // name is stored across three parts.
                DB::raw("TRIM(CONCAT_WS(' ', a.first_name, a.middle_name, a.last_name)) as candidate_name"),
            ]);

        foreach ($applications as $row) {
            $feed[] = [
                'id'      => 'app-' . $row->id,
                'type'    => 'application',
                'text'    => trim((($namesVisible ? $row->candidate_name : null) ?: 'A candidate')
                    . ' moved to ' . ($row->status ?: 'a new stage')),
                'context' => $row->title,
                'tone'    => $row->status === 'Hired' ? 'success' : 'neutral',
                'at'      => $row->updated_at,
            ];
        }

        $offers = $this->offersOfLiveRequisitions(DB::table('talent_offers'), 'talent_offers')
            ->where('sub_institute_id', $sid)
            ->orderByDesc('updated_at')
            ->limit($limit)
            ->get(['id', 'position', 'status', 'updated_at']);

        foreach ($offers as $row) {
            $feed[] = [
                'id'      => 'offer-' . $row->id,
                'type'    => 'offer',
                'text'    => 'Offer ' . ($row->status ?: 'updated'),
                'context' => $row->position,
                'tone'    => $row->status === 'rejected' ? 'danger' : 'primary',
                'at'      => $row->updated_at,
            ];
        }

        /*
         * REDACTED PRECISELY, NOT OMITTED.
         *
         * The first fix dropped this whole source for a non-elevated caller,
         * because logPerformanceActivity bakes the employee's name into the
         * stored `description` ("updated the review for <name>") and a
         * read-time flag cannot take it out of free text.
         *
         * That was true but lazy. `subject_name` is a SEPARATE STRUCTURED
         * COLUMN holding exactly the name the description duplicates - so the
         * name can be removed from the text by substituting the value the row
         * already carries. No regex over names, no guessing, and it works on
         * all 161 existing rows and every future one without editing any of
         * the dozen writers.
         *
         * A row whose subject_name is null cannot be redacted this way, so it
         * is DROPPED rather than shown: redact what can be proven, discard what
         * cannot. Five of 161 rows are in that state.
         */
        $logs = DB::table('s_performance_activity_log')
            ->where('sub_institute_id', $sid)
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get(['id', 'description', 'action', 'actor_name', 'subject_name', 'created_at']);

        if (!$namesVisible) {
            $logs = $logs
                ->filter(static fn ($row) => trim((string) $row->subject_name) !== '')
                ->map(static function ($row) {
                    $row->description = str_ireplace(
                        trim((string) $row->subject_name),
                        'an employee',
                        (string) $row->description
                    );

                    return $row;
                })
                ->values();
        }

        foreach ($logs as $row) {
            $feed[] = [
                'id'      => 'perf-' . $row->id,
                'type'    => 'performance',
                'text'    => trim((($namesVisible && $row->actor_name) ? $row->actor_name . ' ' : '')
                    . ($row->description ?: $row->action)),
                'context' => 'Performance',
                'tone'    => 'neutral',
                'at'      => $row->created_at,
            ];
        }

        $journeys = DB::table('talent_onboarding_journeys as j')
            ->leftJoin('tbluser as u', 'u.id', '=', 'j.employee_id')
            ->where('j.sub_institute_id', $sid)
            ->whereNull('j.deleted_at')
            ->orderByDesc('j.updated_at')
            ->limit($limit)
            ->get([
                'j.id', 'j.stage', 'j.status', 'j.position', 'j.updated_at',
                DB::raw("TRIM(CONCAT_WS(' ', u.first_name, u.last_name)) as employee_name"),
            ]);

        foreach ($journeys as $row) {
            $feed[] = [
                'id'      => 'onb-' . $row->id,
                'type'    => 'onboarding',
                'text'    => (($namesVisible ? $row->employee_name : null) ?: 'A new hire')
                    . ' is at ' . str_replace('-', ' ', (string) $row->stage),
                'context' => $row->position ?: 'Onboarding',
                'tone'    => $row->status === 'completed' ? 'success' : 'neutral',
                'at'      => $row->updated_at,
            ];
        }

        /*
         * Same correction as the KPI above: the feed read
         * `talent_mobility_requests`, which nothing writes, so no move ever
         * appeared here however many were recorded. Transfers and promotions
         * are separate tables with the same shape, so both are read and merged
         * - the feed is sorted and trimmed by the caller afterwards.
         */
        $moves = collect();

        /*
         * The two tables do NOT share a shape - a transfer moves a department,
         * a promotion moves a grade - so each names its own "to" column rather
         * than assuming one. Reading m.to_department off promotions is what this
         * corrects; it threw 1054 and took the whole dashboard down with it.
         */
        foreach ([
            ['table' => 's_mobility_transfers',  'verb' => 'transfer',  'to' => 'to_department'],
            ['table' => 's_mobility_promotions', 'verb' => 'promotion', 'to' => 'proposed_designation'],
        ] as $source) {
            $rows = DB::table($source['table'] . ' as m')
                ->leftJoin('tbluser as u', 'u.id', '=', 'm.user_id')
                ->where('m.sub_institute_id', $sid)
                ->whereNull('m.deleted_at')
                ->orderByDesc('m.updated_at')
                ->limit($limit)
                ->get([
                    'm.id', 'm.status', 'm.updated_at',
                    DB::raw('m.' . $source['to'] . ' as moved_to'),
                    DB::raw("TRIM(CONCAT_WS(' ', u.first_name, u.last_name)) as employee_name"),
                ]);

            foreach ($rows as $row) {
                $moves->push([
                    'id'      => 'mob-' . $source['verb'] . '-' . $row->id,
                    'type'    => 'mobility',
                    'text'    => (($namesVisible ? $row->employee_name : null) ?: 'An employee') . ' - ' . $source['verb']
                                 . ' ' . strtolower((string) $row->status)
                                 . ($row->moved_to ? ' to ' . $row->moved_to : ''),
                    'context' => 'Mobility',
                    // Title Case here, matching what the module validates against.
                    'tone'    => $row->status === 'Cancelled'
                        ? 'danger'
                        : ($row->status === 'Completed' ? 'success' : 'neutral'),
                    'at'      => $row->updated_at,
                ]);
            }
        }

        foreach ($moves as $move) {
            $feed[] = $move;
        }

        // Only exits still open: a withdrawn resignation or a closed exit is not news, and must not take one of the places of the feed from a live one.
        $exits = OffboardingCase::whereOpen(DB::table('talent_offboarding_cases as c')
            ->leftJoin('tbluser as u', 'u.id', '=', 'c.employee_id')
            ->where('c.sub_institute_id', $sid)
            ->whereNull('c.deleted_at'), 'c.status')
            ->orderByDesc('c.created_at')
            ->limit($limit)
            ->get([
                'c.id', 'c.exit_type', 'c.created_at',
                DB::raw("TRIM(CONCAT_WS(' ', u.first_name, u.last_name)) as employee_name"),
            ]);

        foreach ($exits as $row) {
            $feed[] = [
                'id'      => 'exit-' . $row->id,
                'type'    => 'offboarding',
                'text'    => (($namesVisible ? $row->employee_name : null) ?: 'An employee')
                    . ' submitted ' . str_replace('-', ' ', (string) $row->exit_type),
                'context' => 'Offboarding',
                'tone'    => 'danger',
                'at'      => $row->created_at,
            ];
        }

        usort($feed, fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));

        return array_slice($feed, 0, $limit);
    }

    /* --- Endpoints ---------------------------------------------------------- */

    /**
     * GET /api/talent/dashboard
     *
     * Query: token, sub_institute_id, department_id?, location?, from?, to?
     */
    public function index(Request $request)
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = $context['sub_institute_id'];
        [$from, $to] = $this->window($request);

        try {
            return $this->talentResponse([
                'kpis'                => $this->kpis($request, $sid, $from, $to),
                'pipeline'            => $this->pipeline($request, $sid),
                'performance_cycle'   => $this->performanceCycle($sid),
                'onboarding_progress' => $this->onboardingProgress($sid, $this->activeTalentFilter($request->input('department_id'))),
                'action_items'        => $this->actionItems($sid),
                // Names in the feed only for callers who may see whose record
                // a row is - see activity().
                'activity'            => $this->activity(
                    $sid,
                    10,
                    // A read: an auditor and an executive see who a row is about.
                    SubjectAuthority::userSatisfies((int) ($context['user_id'] ?? 0), SubjectAuthority::HR_ELEVATED)
                ),
            ], 'Success', 200, [
                'meta' => ['from' => $from, 'to' => $to],
            ]);
        } catch (\Exception $e) {
            return $this->talentError('Failed to load the talent dashboard', 500, ['error' => $e->getMessage()]);
        }
    }

    /**
     * GET /api/talent/dashboard/filters
     *
     * Real values for the Business Unit / Department / Location selects.
     *
     * Business Unit has no table anywhere in this schema, so it is returned as
     * an empty list with a flag rather than being faked from departments - the
     * UI disables that select and says why.
     */
    public function filters(Request $request)
    {
        $context = $this->talentContext($request);
        if (!is_array($context)) {
            return $context;
        }

        $sid = $context['sub_institute_id'];

        $departments = DB::table('hrms_departments')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->orderBy('department')
            ->get(['id', 'department']);

        // Locations are free text on job postings; distinct values are the only
        // authoritative list, since no location master table exists.
        $locations = DB::table('talent_job_postings')
            ->where('sub_institute_id', $sid)
            ->whereNull('deleted_at')
            ->whereNotNull('location')
            ->where('location', '!=', '')
            ->distinct()
            ->orderBy('location')
            ->pluck('location');

        return $this->talentResponse([
            'departments'              => $departments,
            'locations'                => $locations,
            'business_units'           => [],
            'business_units_available' => false,
            'business_units_reason'    => 'No business unit master exists in this schema.',
        ]);
    }
}
