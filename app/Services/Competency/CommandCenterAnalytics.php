<?php

namespace App\Services\Competency;

use App\Support\Competency\UsableRatings;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * THE DASHBOARD'S ANALYTICS: four small series for the charts beside the calendar, as counts by month.
 *
 * GET /api/competency/command-center/analytics answers with `months_back` and `months_ahead` (the six calendar months ending / starting with the CURRENT month, 'Y-m', oldest first) and four
 * sections, each a list the chart can draw as it stands (zero-padded: every month and every level is always there):
 *
 *   ratings_by_month      [{month, checked, self}]   ratings given in each of the last six months: `self` = the person's own opinion of themselves (CommandCenterService::selfRatingSql, the very
 *                                                    rule the dashboard's evidence split uses), `checked` = everything else
 *   assessments_by_month  [{month, completed}]       assessments completed in each of the last six months (status 'completed', as the dashboard's "Assessment Completion" ring decides)
 *   levels                [{level, count}]           the ratings on record per level 1..5, over ALL time, all five always present
 *   due_by_month          [{month, assessments, credentials, plans, learning}]   what falls due in each of the next six months: the calendar's own counts, summed by month
 *
 * SCOPE IS THE DASHBOARD'S, NOT A COPY OF IT. The role filters, the Center and "my direct reports" are resolved by CommandCenterService::resolveScope() (the call dashboard() makes). Assessments start
 * from baseCount() (the rows the dashboard's own assessment tile counts); the two rating sections are narrowed to scopedPeople() - the ACTIVE employees in the Center / team / role - so a leaver's old
 * rating is not counted, exactly as the dashboard's evidence figure counts only active people; the due series is CommandCenterCalendar::events() itself, summed (no second query for it).
 *
 * A rating marked as test data is never counted (UsableRatings), as everywhere.
 *
 * PRIVACY (a hard rule, pinned by a test): months and counts, nothing else. No person's name or id, no title of anything; those columns are never selected.
 *
 * SAFETY: each section is asked on its own, behind an information_schema existence check (never Schema::hasTable / hasColumn: they throw on the live MariaDB 10.1) and a try/catch(Throwable) that
 * logs a warning and answers null for ONLY that section; the others still answer. One simple grouped SELECT per section, merged in PHP: no CTE, window function or JSON function (live is 10.1).
 */
final class CommandCenterAnalytics
{
    /** How many calendar months each series spans, the current one included. */
    public const MONTHS = 6;

    /** The rating scale: levels 1..5, all of them always in the answer. */
    public const LEVELS = [1, 2, 3, 4, 5];

    public function __construct(
        private readonly CommandCenterService $dashboard,
        private readonly CommandCenterCalendar $calendar,
    ) {
    }

    /**
     * @param  array<string,mixed>  $filters  the dashboard's filters, exactly as CommandCenterController builds them (five role filters, location_id, scope)
     * @return array{months_back:list<string>, months_ahead:list<string>, ratings_by_month:?list<array<string,mixed>>, assessments_by_month:?list<array<string,mixed>>, levels:?list<array<string,mixed>>, due_by_month:?list<array<string,mixed>>}
     */
    public function analytics(int $subInstituteId, ?int $userId, array $filters): array
    {
        $thisMonth = Carbon::now()->startOfMonth();
        $back = [];
        $ahead = [];
        for ($i = self::MONTHS - 1; $i >= 0; $i--) {
            $back[] = $thisMonth->copy()->subMonthsNoOverflow($i)->format('Y-m');
        }
        for ($i = 0; $i < self::MONTHS; $i++) {
            $ahead[] = $thisMonth->copy()->addMonthsNoOverflow($i)->format('Y-m');
        }

        // The scope is asked for by every section that needs it, and kept once it has answered: a failure is each section's own to survive, not a reason to lose the others.
        $scope = null;
        $resolve = function () use (&$scope, $subInstituteId, $userId, $filters): array {
            return $scope ??= $this->dashboard->resolveScope($subInstituteId, $userId, $filters);
        };

        $sections = [
            'ratings_by_month'     => fn () => $this->ratingsByMonth($subInstituteId, $resolve(), $back),
            'assessments_by_month' => fn () => $this->assessmentsByMonth($subInstituteId, $resolve(), $back),
            'levels'               => fn () => $this->levels($subInstituteId, $resolve()),
            'due_by_month'         => fn () => $this->dueByMonth($subInstituteId, $userId, $filters, $ahead),
        ];

        $answer = ['months_back' => $back, 'months_ahead' => $ahead];
        foreach ($sections as $name => $section) {
            try {
                $answer[$name] = $section();
            } catch (Throwable $e) {
                // Only this section is null; the others still answer. The message is logged, never sent.
                Log::warning('Command Center analytics: the "' . $name . '" section failed and is left out: ' . $e->getMessage(), ['sub_institute_id' => $subInstituteId]);
                $answer[$name] = null;
            }
        }

        return $answer;
    }

    // ------------------------------------------------------------------ the sections

    /**
     * Ratings given in each of the last six months, split into the person's own opinion of themselves and the rest.
     *
     * @param  list<string>  $months
     * @return ?list<array{month:string, checked:int, self:int}>  null when the rating table is not on this server
     */
    private function ratingsByMonth(int $sid, array $scope, array $months): ?array
    {
        if (! $this->dashboard->tableExists(UsableRatings::TABLE)) {
            return null;
        }

        [$selfSql, $selfBindings] = $this->dashboard->selfRatingSql($sid);
        $month = "DATE_FORMAT(rated_at, '%Y-%m')";
        [$from, $until] = self::window($months);

        $rows = $this->ratings($sid, $scope)
            ->where('rated_at', '>=', $from)
            ->where('rated_at', '<', $until)
            ->selectRaw($month . " as m, COUNT(*) as total, SUM(CASE WHEN {$selfSql} THEN 1 ELSE 0 END) as self_n", $selfBindings)
            ->groupBy(DB::raw($month))
            ->get();

        $byMonth = [];
        foreach ($rows as $row) {
            $byMonth[(string) $row->m] = ['total' => (int) $row->total, 'self' => (int) $row->self_n];
        }

        $series = [];
        foreach ($months as $m) {
            $total = $byMonth[$m]['total'] ?? 0;
            $self = $byMonth[$m]['self'] ?? 0;
            $series[] = ['month' => $m, 'checked' => $total - $self, 'self' => $self];
        }

        return $series;
    }

    /**
     * Assessments completed in each of the last six months. "Completed" is the dashboard's own word for done (progress(): status = 'completed'); the month is the day it was completed.
     *
     * @param  list<string>  $months
     * @return ?list<array{month:string, completed:int}>  null when the assessments table is not on this server
     */
    private function assessmentsByMonth(int $sid, array $scope, array $months): ?array
    {
        if ($this->dashboard->tableExists('competency_assessment_attempt')) {
            $month = "DATE_FORMAT(a.submitted_at, '%Y-%m')";
            [$from, $until] = self::window($months);
            $query = DB::table('competency_assessment_attempt as a')
                ->where('a.sub_institute_id', $sid)
                ->whereNotNull('a.submitted_at')
                ->where('a.submitted_at', '>=', $from)
                ->where('a.submitted_at', '<', $until);
            if ($scope['user_scope'] !== null) {
                $query->whereIn('a.user_id', $scope['user_scope']);
            }
            if ($scope['roles'] !== null) {
                $roleIds = DB::table('s_user_jobrole')->where('sub_institute_id', $sid)->whereNull('deleted_at')
                    ->whereIn('jobrole', empty($scope['roles']) ? ['\0__none__'] : $scope['roles'])->pluck('id')->all();
                $query->whereIn('a.user_id', function ($users) use ($sid, $roleIds) {
                    $users->from('tbluser')->where('sub_institute_id', $sid)->whereIn('jobtitle_id', $roleIds ?: [0])->select('id');
                });
            }
            $rows = $query->selectRaw($month . ' as m, COUNT(*) as n')->groupBy(DB::raw($month))->get();
            $byMonth = [];
            foreach ($rows as $row) $byMonth[(string) $row->m] = (int) $row->n;
            return array_map(fn (string $m) => ['month' => $m, 'completed' => $byMonth[$m] ?? 0], $months);
        }

        if (! $this->dashboard->tableExists('s_competency_assessments')) {
            return null;
        }

        $month = "DATE_FORMAT(completed_at, '%Y-%m')";
        [$from, $until] = self::window($months);

        $rows = $this->dashboard->baseCount('s_competency_assessments', $sid, $scope['roles'], $scope['user_scope'])
            ->where('status', 'completed')
            ->whereNotNull('completed_at')
            ->where('completed_at', '>=', $from)
            ->where('completed_at', '<', $until)
            ->selectRaw($month . ' as m, COUNT(*) as n')
            ->groupBy(DB::raw($month))
            ->get();

        $byMonth = [];
        foreach ($rows as $row) {
            $byMonth[(string) $row->m] = (int) $row->n;
        }

        $series = [];
        foreach ($months as $m) {
            $series[] = ['month' => $m, 'completed' => $byMonth[$m] ?? 0];
        }

        return $series;
    }

    /**
     * Every usable rating on record for the people in scope, counted per level. Only levels 1..5 are counted, and all five are always there.
     *
     * @return ?list<array{level:int, count:int}>  null when the rating table is not on this server
     */
    private function levels(int $sid, array $scope): ?array
    {
        if (! $this->dashboard->tableExists(UsableRatings::TABLE)) {
            return null;
        }

        $rows = $this->ratings($sid, $scope)
            ->whereIn('rating', self::LEVELS)
            ->selectRaw('rating as lvl, COUNT(*) as n')
            ->groupBy('rating')
            ->get();

        $byLevel = [];
        foreach ($rows as $row) {
            $byLevel[(int) $row->lvl] = (int) $row->n;
        }

        $series = [];
        foreach (self::LEVELS as $level) {
            $series[] = ['level' => $level, 'count' => $byLevel[$level] ?? 0];
        }

        return $series;
    }

    /**
     * What falls due in each of the next six months: the calendar's own events, summed. No new query: CommandCenterCalendar::events() is asked once for the whole span (the 120-day cap is the
     * controller's, on what a caller may ask for; the class itself answers any range) and each event's count is added to its month and kind. Cycle starts and ends are not "due" and are ignored.
     * An event marked overdue still counts in its month. A source of the calendar that fails is left out by the calendar itself (it logs it), so its kind reads 0 here; only a failure of the
     * whole call makes this section null.
     *
     * @param  array<string,mixed>  $filters
     * @param  list<string>  $months
     * @return list<array{month:string, assessments:int, credentials:int, plans:int, learning:int}>
     */
    private function dueByMonth(int $sid, ?int $userId, array $filters, array $months): array
    {
        $kinds = [
            'assessment_due'    => 'assessments',
            'credential_expiry' => 'credentials',
            'plan_due'          => 'plans',
            'learning_due'      => 'learning',
        ];

        $from = Carbon::createFromFormat('!Y-m', $months[0])->startOfMonth()->toDateString();
        $to = Carbon::createFromFormat('!Y-m', $months[count($months) - 1])->endOfMonth()->toDateString();

        $series = [];
        foreach ($months as $m) {
            $series[$m] = ['month' => $m, 'assessments' => 0, 'credentials' => 0, 'plans' => 0, 'learning' => 0];
        }

        foreach ($this->calendar->events($sid, $userId, $filters, $from, $to)['events'] as $event) {
            $m = substr((string) $event['date'], 0, 7);
            $key = $kinds[$event['kind']] ?? null;
            if ($key === null || ! isset($series[$m])) {
                continue;
            }
            $series[$m][$key] += (int) $event['count'];
        }

        return array_values($series);
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The first moment of the first month and the first moment AFTER the last month, as `Y-m-d H:i:s` strings: a rating at 23:59:59 on the last day is in the window, one a second later is not.
     *
     * @param  list<string>  $months  'Y-m', oldest first
     * @return array{0:string, 1:string}
     */
    private static function window(array $months): array
    {
        $first = Carbon::createFromFormat('!Y-m', $months[0])->startOfMonth();
        $after = Carbon::createFromFormat('!Y-m', $months[count($months) - 1])->startOfMonth()->addMonthNoOverflow();

        return [$first->format('Y-m-d H:i:s'), $after->format('Y-m-d H:i:s')];
    }

    /**
     * The ratings the dashboard's evidence figure counts: this organisation's, never test data, about ACTIVE people in the chosen Center / team / role. `user_id` only ever sits in a sub-select
     * here; it is never read.
     */
    private function ratings(int $sid, array $scope): Builder
    {
        return UsableRatings::scope(DB::table('competency_kasba_rating'))
            ->where('sub_institute_id', $sid)
            ->whereIn('user_id', $this->dashboard->scopedPeople($sid, $scope));
    }
}
