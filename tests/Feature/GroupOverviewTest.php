<?php

namespace Tests\Feature;

use App\Services\Dashboard\HrDashboardService;
use App\Services\Dashboard\WorkforceMetricsService;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsGroupWorld;
use Tests\TestCase;

/**
 * The group overview: one row per institute, honest totals, aggregates only.
 *
 * The two dashboard services are FAKED here so every number is known in advance and the arithmetic can be checked: a ratio total is SUM/SUM (not the average of
 * the percentages), a rate is not summed at all, "could not be measured" is null (never 0) and is left out of the total, and each institute is asked with ITS
 * OWN id and ITS OWN syear. That the real services produce what the real dashboards show is checked separately against a real database (the dev run in
 * Docs/multi-institute-hierarchy/_evidence/), because it is the real services that make "group total == sum of the branches" true.
 */
class GroupOverviewTest extends TestCase
{
    use BuildsGroupWorld;

    /** @var list<array{0:int,1:string}> every (institute, syear) the fake summary was asked for */
    public array $asked = [];

    /** @var list<int> institutes whose workforce metrics the fake should refuse to compute */
    public array $failFor = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGroupWorld();

        // Branch B works in 2027, the others in 2026: each institute must be asked about ITS year.
        DB::table('academic_year')->where('sub_institute_id', self::BRANCH_B)->update(['syear' => '2027']);

        $test = $this;

        // employees, present, active, approvals, overdue, blocked, compliance, completion(current,total), coverage(current,total)
        $data = [
            self::PARENT => [2, 0, 2, 1, 0, 0, 50, [1, 4], [0, 0]],
            self::BRANCH_A => [10, 8, 10, 3, 4, 1, 90, [5, 10], [4, 10]],
            self::BRANCH_B => [20, 10, 20, 0, 2, 0, 70, [0, 0], [10, 20]],
            self::BRANCH_OLD => [6, 0, 6, 2, 1, 1, 80, [2, 4], [3, 6]],
        ];

        $this->app->instance(WorkforceMetricsService::class, new class($data) extends WorkforceMetricsService {
            public function __construct(private array $data)
            {
            }

            public function attendanceToday(int $sid, ?int $scopeUserId = null, ?int $departmentId = null, ?int $locationId = null): array
            {
                [, $present, $active] = $this->data[$sid];

                // the parent and the old branch recorded no attendance today: null, never 0%
                return $present === 0
                    ? ['value' => null, 'present' => 0, 'active' => $active, 'empty_reason' => 'No attendance has been recorded for today.']
                    : ['value' => round($present / $active * 100, 1), 'present' => $present, 'active' => $active, 'empty_reason' => null];
            }
        });

        $this->app->instance(HrDashboardService::class, new class($data, $test) extends HrDashboardService {
            public function __construct(private array $data, private GroupOverviewTest $test)
            {
            }

            public function summary(int $sid, string $syear, array $filters, ?int $scopeUserId = null): array
            {
                $this->test->asked[] = [$sid, $syear];

                if (in_array($sid, $this->test->failFor, true)) {
                    throw new \RuntimeException('a table this institute does not have');
                }

                [$employees, , , $approvals, $overdue, $blocked, $compliance] = $this->data[$sid];
                $tile = fn (string $key, $value) => ['key' => $key, 'label' => $key, 'value' => $value, 'unit' => null, 'empty_reason' => $value === null ? 'n/a' : null];

                return ['kpis' => [
                    $tile('total_employees', $employees), $tile('pending_approvals', $approvals), $tile('overdue_tasks', $overdue),
                    $tile('blocked_tasks', $blocked), $tile('compliance_rate', $compliance),
                ]];
            }

            /** The dashboard's six module cards. Every figure is a pure function of the institute id, so the test can compute the expected totals itself. */
            public function moduleSummary(int $sid, ?string $syear): array
            {
                $k = $sid - 7000;

                return [
                    ['key' => 'organization', 'figures' => [['label' => 'Departments', 'value' => $k], ['label' => 'Job Roles', 'value' => 10 * $k]]],
                    ['key' => 'competency', 'figures' => [['label' => 'Frameworks', 'value' => 1], ['label' => 'Assessments', 'value' => 2 * $k], ['label' => 'Competencies', 'value' => 3 * $k]]],
                    // an institute with an odd number has no talent module data: null, which is not 0
                    ['key' => 'talent', 'figures' => [['label' => 'Open Positions', 'value' => $k % 2 ? null : $k], ['label' => 'Candidates', 'value' => 4 * $k], ['label' => 'Onboarding', 'value' => $k]]],
                    ['key' => 'lms', 'figures' => [['label' => 'Courses', 'value' => 5], ['label' => 'In Progress', 'value' => $k], ['label' => 'Completed', 'value' => 2 * $k]]],
                    ['key' => 'hrit', 'figures' => [['label' => 'Leave Requests', 'value' => $k + 1]]],
                    ['key' => 'tasks', 'figures' => [['label' => 'Total Tasks', 'value' => 7 * $k], ['label' => 'Completed', 'value' => 2 * $k]]],
                ];
            }

            public function learningProgress(int $sid): array
            {
                [, , , , , , , [$cc, $ct], [$vc, $vt]] = $this->data[$sid];
                $ring = fn (string $key, int $c, int $t) => ['key' => $key, 'percent' => $t > 0 ? (int) round($c / $t * 100) : null, 'current' => $c, 'total' => $t, 'empty_reason' => $t > 0 ? null : 'Nothing to measure against yet.'];

                return [$ring('completion', $cc, $ct), $ring('coverage', $vc, $vt)];
            }
        });
    }

    private function overview(string $token): array
    {
        return $this->getJson('/api/group/overview', $this->bearer($token))->assertOk()->json('data');
    }

    private function metric(array $data, int $entityId, string $key): array
    {
        return collect($data['entities'])->firstWhere('id', $entityId)['metrics'][$key];
    }

    public function test_every_institute_of_the_group_is_a_row_and_nobody_else_is(): void
    {
        $data = $this->overview($this->homeToken(self::GROUP_ADMIN));

        $this->assertSame([self::PARENT, self::BRANCH_A, self::BRANCH_B, self::BRANCH_OLD], array_column($data['entities'], 'id'));
        $this->assertTrue($data['entities'][0]['is_parent']);
        $this->assertSame(self::PARENT, $data['parent_sub_institute_id']);
    }

    public function test_ISOLATION_each_institute_is_asked_with_its_own_id_and_its_own_syear_and_the_outsider_never_is(): void
    {
        $this->overview($this->homeToken(self::GROUP_ADMIN));

        $this->assertEqualsCanonicalizing(
            [[self::PARENT, '2026'], [self::BRANCH_A, '2026'], [self::BRANCH_B, '2027'], [self::BRANCH_OLD, '2026']],
            $this->asked,
            'one call per institute; Branch B in ITS year 2027; the outsider (7099) is never asked about'
        );
    }

    public function test_counts_add_up_and_a_ratio_is_sum_over_sum_not_an_average_of_percentages(): void
    {
        $data = $this->overview($this->homeToken(self::GROUP_ADMIN));
        $totals = $data['totals'];

        $this->assertSame(2 + 10 + 20 + 6, $totals['total_employees']['value']);
        $this->assertSame(1 + 3 + 0 + 2, $totals['pending_approvals']['value']);
        $this->assertSame(0 + 4 + 2 + 1, $totals['overdue_tasks']['value']);
        $this->assertSame(0 + 1 + 0 + 1, $totals['blocked_tasks']['value']);

        // attendance: only Branch A (8/10) and Branch B (10/20) recorded anything. Group = 18/30 = 60.0 — NOT the average of 80 and 50 (65), and the two
        // institutes with nothing recorded are left out rather than dragging it to zero.
        $this->assertSame(60.0, (float) $totals['attendance_today']['value']);
        $this->assertSame(18, $totals['attendance_today']['numerator']);
        $this->assertSame(30, $totals['attendance_today']['denominator']);
        $this->assertStringContainsString('2 institute(s) have nothing recorded', $totals['attendance_today']['note']);

        // course completion: (1+5+2) / (4+10+4) = 8/18 = 44.4; Branch B has nothing to measure against and is left out
        $this->assertSame(44.4, (float) $totals['course_completion']['value']);
    }

    public function test_the_other_modules_come_from_the_dashboards_own_module_cards_and_add_up(): void
    {
        $data = $this->overview($this->homeToken(self::GROUP_ADMIN));
        $totals = $data['totals'];
        $ks = [1, 2, 3, 4];   // 7001..7004

        $this->assertSame(array_sum($ks), $totals['departments']['value']);
        $this->assertSame(10 * array_sum($ks), $totals['job_roles']['value']);
        $this->assertSame(4, $totals['competency_frameworks']['value']);
        $this->assertSame(3 * array_sum($ks), $totals['competencies']['value']);
        $this->assertSame(4 * array_sum($ks), $totals['candidates']['value']);
        $this->assertSame(array_sum(array_map(fn ($k) => $k + 1, $ks)), $totals['pending_leave_requests']['value']);
        $this->assertSame(7 * array_sum($ks), $totals['total_tasks']['value']);
        $this->assertSame(2 * array_sum($ks), $totals['completed_tasks']['value']);

        // open positions: the two odd institutes (7001, 7003) have no figure -> null, left out, and the note says so; 2 + 4 = 6
        $this->assertSame(6, $totals['open_positions']['value']);
        $this->assertStringContainsString('2 institute(s) could not be measured', $totals['open_positions']['note']);
        $this->assertNull($this->metric($data, self::PARENT, 'open_positions')['value'], 'no figure is null, never 0');

        // grouped for the page, and the module of each metric is stated
        $this->assertSame('talent', $totals['candidates']['module']);
        $this->assertSame('organization', $totals['departments']['module']);
        $this->assertSame('workforce', $totals['total_employees']['module']);
        $this->assertSame('tasks', $totals['overdue_tasks']['module']);
    }

    public function test_a_rate_is_not_added_up_and_a_missing_measurement_is_null_never_zero(): void
    {
        $data = $this->overview($this->homeToken(self::GROUP_ADMIN));

        $this->assertNull($data['totals']['compliance_rate']['value'], 'a compliance rate cannot be summed');
        $this->assertSame(90, $this->metric($data, self::BRANCH_A, 'compliance_rate')['value'], 'but each institute\'s own value stands');

        $parentAttendance = $this->metric($data, self::PARENT, 'attendance_today');
        $this->assertNull($parentAttendance['value']);
        $this->assertNull($parentAttendance['numerator'], 'nothing recorded: it must not enter the group percentage');
        $this->assertNotEmpty($parentAttendance['empty_reason']);
        $this->assertNull($this->metric($data, self::BRANCH_B, 'course_completion')['value'], '0 of 0 is not 0%');
    }

    public function test_one_institute_that_cannot_be_measured_degrades_its_own_cells_and_nothing_else(): void
    {
        $this->failFor = [self::BRANCH_A];

        $data = $this->overview($this->homeToken(self::GROUP_ADMIN));

        $broken = $this->metric($data, self::BRANCH_A, 'total_employees');
        $this->assertNull($broken['value']);
        $this->assertSame('Could not be measured for this institute.', $broken['empty_reason']);
        $this->assertSame(2 + 20 + 6, $data['totals']['total_employees']['value'], 'the others still add up; the broken one is left out');
        $this->assertStringContainsString('1 institute(s) could not be measured', $data['totals']['total_employees']['note']);
        $this->assertSame(20, $this->metric($data, self::BRANCH_B, 'total_employees')['value'], 'a healthy institute is untouched');
    }

    public function test_only_a_group_admin_may_ask_and_it_works_from_inside_a_branch_too(): void
    {
        $this->getJson('/api/group/overview', $this->bearer($this->homeToken(self::PARENT_ADMIN)))->assertStatus(404);
        $this->getJson('/api/group/overview', $this->bearer($this->homeToken(self::BRANCH_A_ADMIN)))->assertStatus(404);
        $this->getJson('/api/group/overview', $this->bearer($this->homeToken(self::OUTSIDER_ADMIN)))->assertStatus(404);
        $this->getJson('/api/group/overview')->assertStatus(401);

        $inA = $this->postSwitch($this->homeToken(self::GROUP_ADMIN), self::BRANCH_A)->assertOk()->json('sessionData.token');
        $fromInside = $this->overview($inA);
        $this->assertSame([self::PARENT, self::BRANCH_A, self::BRANCH_B, self::BRANCH_OLD], array_column($fromInside['entities'], 'id'), 'the same group view, the group admin asking from inside a branch');
    }

    public function test_the_response_carries_aggregates_only_no_people(): void
    {
        $json = (string) $this->getJson('/api/group/overview', $this->bearer($this->homeToken(self::GROUP_ADMIN)))->assertOk()->getContent();

        foreach (['email', 'first_name', 'last_name', 'password', 'employee_no', 'mobile'] as $personField) {
            $this->assertStringNotContainsString('"' . $personField . '"', $json, "{$personField} must never appear in the group overview");
        }
    }
}
