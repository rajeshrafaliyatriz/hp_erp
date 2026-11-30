<?php

namespace App\Services\Group;

use App\Services\Dashboard\HrDashboardService;
use App\Services\Dashboard\WorkforceMetricsService;
use Illuminate\Support\Facades\DB;

/**
 * THE GROUP OVERVIEW: one row per institute of the group (the parent and each branch), and honest totals.
 *
 * BY COMPOSITION, NOT BY REWRITING QUERIES. Every number here is produced by the SAME service the institute's own dashboard uses, called once per institute
 * with THAT institute's id and THAT institute's own current syear. So a group total can never disagree with the branches: it is their sum, and the oracle
 * test says so (group total == the sum of the direct per-institute calls). Operational modules never run across institutes; this is the only cross-institute
 * read, and it returns aggregates, never rows of people.
 *
 * EVERY METRIC HAS A KIND, because not every number can be added:
 *   count    employees, approvals, tasks          -> the total is the sum (institutes that could not measure it are skipped)
 *   ratio    attendance today, course completion  -> the total is SUM(numerator) / SUM(denominator), never an average of percentages
 *   percent  compliance rate                       -> NOT summable; the total is null and the per-institute values stand
 * A null value is "could not be measured" (with a reason), never 0.
 *
 * ONE ADAPTER PER MODULE. `adapters()` is the registry: a module (CRM pipeline, talent funnel, capability, payroll...) joins the overview by adding one method
 * that returns metrics in the shape below, once its numbers are callable for a given institute id. A failing adapter degrades that institute's cell to
 * "could not be measured"; it never breaks the overview.
 *
 * Metric shape: key, label, unit (null|'%'), kind (count|ratio|percent), value, numerator, denominator, empty_reason.
 */
final class GroupOverviewService
{
    /**
     * Figures taken from HrDashboardService::moduleSummary(), keyed by metric key: [module card key, figure label in that card, label shown here].
     * `moduleSummary` is the dashboard's own "six cards, three figures each", composed from what each module counts, so these numbers are the ones the
     * institute's own Home shows. Employees, attendance and overdue tasks are not repeated (the workforce adapter has them); holidays are not added up because
     * a sum of holidays across institutes means nothing; payroll has no figure at all (the service says: this schema has no payroll run entity).
     *
     * @var array<string, array{0:string,1:string,2:string}>
     */
    private const MODULE_FIGURES = [
        'departments' => ['organization', 'Departments', 'Departments'],
        'job_roles' => ['organization', 'Job Roles', 'Job roles'],
        'competency_frameworks' => ['competency', 'Frameworks', 'Competency frameworks'],
        'competency_assessments' => ['competency', 'Assessments', 'Competency assessments'],
        'competencies' => ['competency', 'Competencies', 'Competencies'],
        'open_positions' => ['talent', 'Open Positions', 'Open positions'],
        'candidates' => ['talent', 'Candidates', 'Candidates'],
        'onboarding' => ['talent', 'Onboarding', 'Onboarding'],
        'courses' => ['lms', 'Courses', 'Courses'],
        'enrolments_in_progress' => ['lms', 'In Progress', 'Enrolments in progress'],
        'enrolments_completed' => ['lms', 'Completed', 'Enrolments completed'],
        'pending_leave_requests' => ['hrit', 'Leave Requests', 'Pending leave requests'],
        'total_tasks' => ['tasks', 'Total Tasks', 'Total tasks'],
        'completed_tasks' => ['tasks', 'Completed', 'Completed tasks'],
    ];

    /** Which module a metric belongs to, for grouping on the page. */
    private const MODULE_OF = [
        'total_employees' => 'workforce', 'attendance_today' => 'workforce', 'compliance_rate' => 'workforce', 'pending_approvals' => 'workforce',
        'overdue_tasks' => 'tasks', 'blocked_tasks' => 'tasks',
        'course_completion' => 'learning', 'learner_coverage' => 'learning',
    ];

    public function __construct(
        private readonly HrDashboardService $hr,
        private readonly WorkforceMetricsService $workforce,
    ) {
    }

    /** @return array{as_of:string, parent_sub_institute_id:int, entities:list<array<string,mixed>>, totals:array<string,array<string,mixed>>} */
    public function build(int $parentId): array
    {
        $institutes = [];

        $parent = DB::table('school_setup')->where('id', $parentId)->whereNull('deleted_at')->first(['id', 'SchoolName', 'ShortCode', 'Logo']);

        if ($parent) {
            $institutes[] = [$parent, true];
        }
        foreach (GroupAccess::children($parentId) as $child) {
            $institutes[] = [$child, false];
        }

        $entities = [];

        foreach ($institutes as [$s, $isParent]) {
            $sid = (int) $s->id;
            $syear = GroupAccess::currentSyear($sid);

            $entities[] = [
                'id' => $sid,
                'name' => $s->SchoolName,
                'short_code' => $s->ShortCode,
                'is_parent' => $isParent,
                'syear' => $syear,
                'term_open' => GroupAccess::termIsOpen($sid),
                'metrics' => $this->metricsFor($sid, $syear),
            ];
        }

        return [
            'as_of' => date('Y-m-d'),
            'parent_sub_institute_id' => $parentId,
            'entities' => $entities,
            'totals' => $this->totals($entities),
        ];
    }

    /** @return array<string, array<string,mixed>> metrics keyed by metric key, in display order */
    private function metricsFor(int $sid, ?string $syear): array
    {
        $metrics = [];

        foreach ($this->adapters() as $name => $adapter) {
            try {
                foreach ($adapter($sid, $syear) as $metric) {
                    $metrics[$metric['key']] = $metric;
                }
            } catch (\Throwable $e) {
                // One institute's missing table or bad row must not take the whole overview down; say it could not be measured, and keep the cause in the log.
                report($e);
                foreach ($this->adapterKeys()[$name] ?? [] as $key => [$label, $unit, $kind]) {
                    $metrics[$key] = $this->metric($key, $label, $unit, $kind, null, null, null, 'Could not be measured for this institute.');
                }
            }
        }

        return $metrics;
    }

    /** @return array<string, callable(int, ?string): list<array<string,mixed>>> */
    private function adapters(): array
    {
        return [
            'workforce' => fn (int $sid, ?string $syear) => $this->workforceMetrics($sid, $syear),
            'learning' => fn (int $sid, ?string $syear) => $this->learningMetrics($sid),
            'modules' => fn (int $sid, ?string $syear) => $this->moduleMetrics($sid, $syear),
        ];
    }

    /** The keys each adapter produces, so a failed adapter can still show an honest "could not be measured" cell. @return array<string, array<string, array{0:string,1:?string,2:string}>> */
    private function adapterKeys(): array
    {
        return [
            'workforce' => [
                'total_employees' => ['Total employees', null, 'count'],
                'attendance_today' => ['Attendance today', '%', 'ratio'],
                'pending_approvals' => ['Pending approvals', null, 'count'],
                'overdue_tasks' => ['Overdue tasks', null, 'count'],
                'blocked_tasks' => ['Blocked tasks', null, 'count'],
                'compliance_rate' => ['Compliance rate', '%', 'percent'],
            ],
            'learning' => [
                'course_completion' => ['Course completion', '%', 'ratio'],
                'learner_coverage' => ['Learner coverage', '%', 'ratio'],
            ],
            'modules' => array_combine(array_keys(self::MODULE_FIGURES), array_map(fn ($f) => [$f[2], null, 'count'], self::MODULE_FIGURES)),
        ];
    }

    /** @return list<array<string,mixed>> */
    private function workforceMetrics(int $sid, ?string $syear): array
    {
        $kpis = collect($this->hr->summary($sid, (string) $syear, [])['kpis'] ?? [])->keyBy('key');
        $attendance = $this->workforce->attendanceToday($sid);
        $tile = fn (string $key) => $kpis->get($key, []);

        $measured = $attendance['value'] !== null;

        return [
            $this->metric('total_employees', 'Total employees', null, 'count', $tile('total_employees')['value'] ?? null, null, null, $tile('total_employees')['empty_reason'] ?? null),
            // numerator/denominator only when something WAS recorded: an institute with no attendance rows must not drag the group's percentage to zero.
            $this->metric('attendance_today', 'Attendance today', '%', 'ratio', $attendance['value'], $measured ? (int) $attendance['present'] : null, $measured ? (int) $attendance['active'] : null, $attendance['empty_reason'] ?? null),
            $this->metric('pending_approvals', 'Pending approvals', null, 'count', $tile('pending_approvals')['value'] ?? null, null, null, $tile('pending_approvals')['empty_reason'] ?? null),
            $this->metric('overdue_tasks', 'Overdue tasks', null, 'count', $tile('overdue_tasks')['value'] ?? null, null, null, $tile('overdue_tasks')['empty_reason'] ?? null),
            $this->metric('blocked_tasks', 'Blocked tasks', null, 'count', $tile('blocked_tasks')['value'] ?? null, null, null, $tile('blocked_tasks')['empty_reason'] ?? null),
            $this->metric('compliance_rate', 'Compliance rate', '%', 'percent', $tile('compliance_rate')['value'] ?? null, null, null, $tile('compliance_rate')['empty_reason'] ?? null),
        ];
    }

    /** @return list<array<string,mixed>> */
    private function learningMetrics(int $sid): array
    {
        $rings = collect($this->hr->learningProgress($sid))->keyBy('key');
        $ring = function (string $key, string $metricKey, string $label) use ($rings) {
            $r = $rings->get($key, []);
            $total = (int) ($r['total'] ?? 0);

            return $this->metric($metricKey, $label, '%', 'ratio', $r['percent'] ?? null, $total > 0 ? (int) ($r['current'] ?? 0) : null, $total > 0 ? $total : null, $r['empty_reason'] ?? null);
        };

        return [
            $ring('completion', 'course_completion', 'Course completion'),
            $ring('coverage', 'learner_coverage', 'Learner coverage'),
        ];
    }

    /** @return list<array<string,mixed>> */
    private function moduleMetrics(int $sid, ?string $syear): array
    {
        $cards = collect($this->hr->moduleSummary($sid, $syear))->keyBy('key');
        $metrics = [];

        foreach (self::MODULE_FIGURES as $key => [$card, $figureLabel, $label]) {
            $figure = collect($cards->get($card)['figures'] ?? [])->firstWhere('label', $figureLabel);
            $value = $figure['value'] ?? null;

            $metrics[] = $this->metric($key, $label, null, 'count', $value === null ? null : (int) $value, null, null, 'This institute has no figure for it.');
        }

        return $metrics;
    }

    /** @return array<string,mixed> */
    private function metric(string $key, string $label, ?string $unit, string $kind, $value, ?int $numerator, ?int $denominator, ?string $emptyReason): array
    {
        return [
            'key' => $key,
            'module' => self::MODULE_OF[$key] ?? (self::MODULE_FIGURES[$key][0] ?? 'workforce'),
            'label' => $label,
            'unit' => $unit,
            'kind' => $kind,
            'value' => $value,
            'numerator' => $numerator,
            'denominator' => $denominator,
            'empty_reason' => $value === null ? $emptyReason : null,
        ];
    }

    /**
     * @param  list<array<string,mixed>>  $entities
     * @return array<string, array<string,mixed>>
     */
    private function totals(array $entities): array
    {
        $totals = [];

        foreach ($entities as $entity) {
            foreach ($entity['metrics'] as $key => $m) {
                $totals[$key]['label'] = $m['label'];
                $totals[$key]['unit'] = $m['unit'];
                $totals[$key]['kind'] = $m['kind'];
                $totals[$key]['rows'][] = $m;
            }
        }

        $out = [];

        foreach ($totals as $key => $t) {
            $rows = $t['rows'];
            $base = ['key' => $key, 'module' => $rows[0]['module'] ?? 'workforce', 'label' => $t['label'], 'unit' => $t['unit'], 'kind' => $t['kind'], 'value' => null, 'numerator' => null, 'denominator' => null, 'note' => null];

            if ($t['kind'] === 'count') {
                $measured = array_values(array_filter($rows, fn ($m) => $m['value'] !== null));
                $base['value'] = $measured === [] ? null : array_sum(array_map(fn ($m) => (int) $m['value'], $measured));
                $base['note'] = count($measured) < count($rows) ? (count($rows) - count($measured)) . ' institute(s) could not be measured and are left out.' : null;
            } elseif ($t['kind'] === 'ratio') {
                $measured = array_values(array_filter($rows, fn ($m) => $m['numerator'] !== null && $m['denominator'] !== null));
                $num = array_sum(array_map(fn ($m) => (int) $m['numerator'], $measured));
                $den = array_sum(array_map(fn ($m) => (int) $m['denominator'], $measured));
                $base['numerator'] = $measured === [] ? null : $num;
                $base['denominator'] = $measured === [] ? null : $den;
                $base['value'] = $den > 0 ? round($num / $den * 100, 1) : null;
                $base['note'] = count($measured) < count($rows) ? (count($rows) - count($measured)) . ' institute(s) have nothing recorded and are left out.' : null;
            } else {
                $base['note'] = 'A rate cannot be added up across institutes; see each institute.';
            }

            $out[$key] = $base;
        }

        return $out;
    }
}
