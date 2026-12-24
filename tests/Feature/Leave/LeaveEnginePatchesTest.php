<?php

namespace Tests\Feature\Leave;

use App\Http\Controllers\Api\Attendance\AttendanceDashboardApiController;
use App\Http\Controllers\Api\HRITDashboard\AttendanceApiController as HritAttendanceApiController;
use App\Http\Controllers\Api\Attendance\AttendanceTrackingApiController;
use App\Http\Controllers\Api\Leave\Concerns\ResolvesLeaveContext;
use App\Http\Controllers\Api\Leave\LeaveAllocationApiController;
use App\Http\Controllers\Api\Leave\LeaveOptionsController;
use App\Http\Controllers\Api\Leave\LeaveReportApiController;
use App\Http\Controllers\Api\Leave\LeaveTypeApiController;
use App\Http\Controllers\Api\MyHrController;
use App\Http\Controllers\hrms\HrmsLeaveController;
use App\Http\Controllers\leave\leave_summary_report\LeaveSummaryReportController;
use App\Services\Dashboard\MeDashboardService;
use App\Services\Leave\LeaveAnalyticsService;
use App\Services\Leave\Policy\LeaveBalance;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Master Setup, Track 1c: the real leave screens obey a policy for an organisation whose leave engine is ON and are exactly what they were for every other organisation.
 *
 * ORGANISATION 10 (T) has the engine and the standard world of `BuildsLeaveEngineWorld`; ORGANISATION 11 (T2) never has. Time stands at Thursday 10 June 2027; where a balance is read, time is moved to 30 June.
 * The standard policy (`standardPolicy()`): Casual Leave yearly 12, expires; Earned Leave monthly 2, keeps adding to 30, unpaid when it runs out; Sick Leave has NO rule (it keeps the old numbers).
 *
 * What the old screens show on 30 June (hand-worked from the world, and pinned for the old code by `LeaveBalanceTest`):
 *   Asha   Casual 12 total, 2 used, 10 left     Earned 20 total, 4 used (3 + 1 pending), 16 left     Sick 7     Leave Without Pay 1 used
 * What the engine shows Asha on 30 June (no opening: she starts from the day before the first rule): Casual 12, 2 used, 10 left; Earned 2 on 1 Apr, 1 May and 1 Jun = 6 total, 4 used, 2 left.
 */
class LeaveEnginePatchesTest extends TestCase
{
    use BuildsEnginePatchWorld;

    private const RAVI = 6;

    private const NEEL = 8;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPatchWorld();
        $this->atToday();
        $this->standardWorld();
        $this->person(self::T, self::RAVI, 'Ravi', 'Shah', 5, '2023-01-01');
        $this->person(self::T, self::NEEL, 'Neel', 'Joshi', 6, '2024-02-01');
        foreach ([[5, self::T, 'Sales'], [6, self::T, 'Operations'], [7, self::T2, 'Admin']] as [$id, $org, $name]) {
            DB::table('hrms_departments')->insert(['id' => $id, 'sub_institute_id' => $org, 'department' => $name, 'status' => 1]);
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownPatchWorld();
        parent::tearDown();
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function context(int $user, array $input = []): array
    {
        $probe = new class
        {
            use ResolvesLeaveContext {
                leaveContext as public;
            }
        };

        return $probe->leaveContext(Request::create('/api/leave/x', 'GET', $input + ['token' => $this->tokenOf($user)]));
    }

    /** @return array<string, array{total: float, used: float, remaining: float}> leave type name => the three numbers, as `balancesForEmployee` gives them */
    private function balancesOf(int $user, int $org = self::T): array
    {
        $out = [];
        foreach ((new LeaveAnalyticsService())->balancesForEmployee($org, 2027, $user)['leave_types'] as $row) {
            $out[$row['leave_type']] = [$row['total'], $row['used'], $row['remaining']];
        }

        return $out;
    }

    private function engineWithStandardPolicy(string $today = '2027-06-30'): void
    {
        $this->standardPolicy();
        $this->engineOn();
        $this->atToday($today);
    }

    // ═══ PATCH 1: the leave year ═══════════════════════════════════════════════════════════════════════════════════════════════════

    public function test_p1_off_the_leave_year_is_april_to_march_for_every_screen(): void
    {
        $analytics = new LeaveAnalyticsService();
        $this->assertSame(['2027-04-01', '2028-03-31'], $analytics->leaveYearBounds(2027));
        $this->assertSame(['2027-04-01', '2028-03-31'], $analytics->leaveYearBounds(2027, self::T));
        $this->assertSame(['2027-04-01', '2028-03-31'], $analytics->leaveYearBounds(2027, self::T2));

        $context = $this->context(self::ASHA, ['syear' => 2027]);
        $this->assertSame([2027, '2027-04-01', '2028-03-31', self::T], [$context['year'], $context['from'], $context['to'], $context['sub_institute_id']]);

        // the year a screen asks for when it names none: the old rule, read from the server's own clock
        $unnamed = $this->context(self::ASHA);
        $expected = (int) date('n') >= 4 ? (int) date('Y') : (int) date('Y') - 1;
        $this->assertSame([$expected, $expected . '-04-01', ($expected + 1) . '-03-31'], [$unnamed['year'], $unnamed['from'], $unnamed['to']]);

        $myHr = new ReflectionMethod(MyHrController::class, 'leaveYear');
        $myHr->setAccessible(true);
        $this->assertSame(2027, $myHr->invoke(app(MyHrController::class), Request::create('/x', 'GET'), self::T), 'June 2027: the leave year began in April 2027');
        $this->assertSame(2025, $myHr->invoke(app(MyHrController::class), Request::create('/x', 'GET', ['syear' => '2025-26']), self::T));
    }

    public function test_p1_on_the_leave_year_starts_in_the_month_the_policy_says_and_another_organisation_is_not_touched(): void
    {
        // a leave year that starts in January
        $this->savePolicy($this->standardRules(), '2027-01-01', 'organisation', '', self::T, 1);
        $this->engineOn(self::T, '2027-01-01');

        $analytics = new LeaveAnalyticsService();
        $this->assertSame(['2027-01-01', '2027-12-31'], $analytics->leaveYearBounds(2027, self::T));
        $this->assertSame(['2027-04-01', '2028-03-31'], $analytics->leaveYearBounds(2027, self::T2), 'organisation 11 is still April to March');
        $this->assertSame(['2027-04-01', '2028-03-31'], $analytics->leaveYearBounds(2027), 'no organisation named: April to March');

        $named = $this->context(self::ASHA, ['syear' => 2027]);
        $this->assertSame([2027, '2027-01-01', '2027-12-31'], [$named['year'], $named['from'], $named['to']]);
        $other = $this->context(self::ESHA, ['syear' => 2027]);
        $this->assertSame(['2027-04-01', '2028-03-31'], [$other['from'], $other['to']]);

        // and a leave year that starts in October: on 10 June 2027 the year that contains today began on 1 October 2026
        $this->savePolicy($this->standardRules(), '2027-02-01', 'organisation', '', self::T, 10);
        $unnamed = $this->context(self::ASHA);
        $this->assertSame([2026, '2026-10-01', '2027-09-30'], [$unnamed['year'], $unnamed['from'], $unnamed['to']]);

        $myHr = new ReflectionMethod(MyHrController::class, 'leaveYear');
        $myHr->setAccessible(true);
        $this->assertSame(2026, $myHr->invoke(app(MyHrController::class), Request::create('/x', 'GET'), self::T));
        $this->assertSame(2027, $myHr->invoke(app(MyHrController::class), Request::create('/x', 'GET'), self::T2), 'another organisation: the old rule');
        $this->assertSame(2025, $myHr->invoke(app(MyHrController::class), Request::create('/x', 'GET', ['syear' => '2025']), self::T), 'a year named by the screen is the year named');

        // every list of leave is cut at the engine's year: Asha's Casual leave of 3 May 2027 belongs to the leave year 2026 (1 Oct 2026 to 30 Sep 2027), not to 2027
        $this->assertSame([1, 0], [(new LeaveAnalyticsService())->requestsQuery(self::T, 2026)->where('hel.from_date', '2027-05-03')->count(), (new LeaveAnalyticsService())->requestsQuery(self::T, 2027)->where('hel.from_date', '2027-05-03')->count()]);
    }

    // ═══ PATCH 2: the balance seam ═════════════════════════════════════════════════════════════════════════════════════════════════

    public function test_p2_off_the_balances_are_the_old_ones_to_the_last_digit(): void
    {
        $this->atToday('2027-06-30');

        $this->assertSame([
            'Casual Leave' => [12.0, 2.0, 10.0],
            'Earned Leave' => [20.0, 4.0, 16.0],
            'Leave Without Pay' => [0.0, 1.0, 0.0],
            'Sick Leave' => [7.0, 0.0, 7.0],
        ], $this->balancesOf(self::ASHA));

        $all = (new LeaveAnalyticsService())->balancesForEmployee(self::T, 2027, self::ASHA);
        $this->assertSame(['total' => 39.0, 'used' => 7.0, 'remaining' => 32.0], $all['overall']);

        $analytics = new LeaveAnalyticsService();
        $this->assertSame(['Casual Leave' => [self::ASHA => 12.0], 'Earned Leave' => [self::ASHA => 20.0], 'Sick Leave' => [self::ASHA => 7.0]], $analytics->entitlementByType(self::T, 2027, null, self::ASHA));
        $this->assertEquals(['Casual Leave' => [self::ASHA => 2.0], 'Earned Leave' => [self::ASHA => 4.0], 'Leave Without Pay' => [self::ASHA => 1.0]], $analytics->consumedByType(self::T, 2027, null, self::ASHA));

        // an organisation that has not turned the engine on is untouched by one that has: organisation 11 (Esha, department 7: Casual 9, Earned 18)
        $this->engineWithStandardPolicy();
        $this->assertSame(['Casual Leave' => [9.0, 0.0, 9.0], 'Earned Leave' => [18.0, 0.0, 18.0]], $this->balancesOf(self::ESHA, self::T2));
    }

    public function test_p2_on_the_engines_numbers_replace_the_old_ones_for_the_leave_types_the_policy_covers_and_only_those(): void
    {
        $this->engineWithStandardPolicy('2027-06-30');

        $this->assertSame([
            'Casual Leave' => [12.0, 2.0, 10.0],
            'Earned Leave' => [6.0, 4.0, 2.0],
            'Leave Without Pay' => [0.0, 1.0, 0.0],
            'Sick Leave' => [7.0, 0.0, 7.0],
        ], $this->balancesOf(self::ASHA), 'Earned: 2 on 1 April, 1 May and 1 June is 6, less 3 taken and 1 pending is 2. Sick Leave has no rule: the old 7. The unpaid row is the old one.');
        $this->assertSame(['total' => 25.0, 'used' => 7.0, 'remaining' => 18.0], (new LeaveAnalyticsService())->balancesForEmployee(self::T, 2027, self::ASHA)['overall']);

        $bala = $this->balancesOf(self::BALA);
        $this->assertSame([12.0, 0.0, 12.0], $bala['Casual Leave']);
        $this->assertSame([6.0, 5.0, 1.0], $bala['Earned Leave'], '5 days taken in May, the rejected request does not count');
        $this->assertSame([7.0, 0.0, 7.0], $bala['Sick Leave']);

        // Chitra joined on 20 May, after the policy began: she is paid from her joining day (Casual 12 for the year; Earned 2 on 20 May and 2 on 1 June)
        $chitra = $this->balancesOf(self::CHITRA);
        $this->assertSame([12.0, 2.0, 10.0], $chitra['Casual Leave']);
        $this->assertSame([4.0, 0.0, 4.0], $chitra['Earned Leave'], 'her deleted request is not counted');

        $analytics = new LeaveAnalyticsService();
        $this->assertSame(['Casual Leave' => [self::ASHA => 12.0], 'Earned Leave' => [self::ASHA => 6.0], 'Sick Leave' => [self::ASHA => 7.0]], $analytics->entitlementByType(self::T, 2027, null, self::ASHA));
        $this->assertEquals(['Casual Leave' => [self::ASHA => 2.0], 'Earned Leave' => [self::ASHA => 4.0], 'Leave Without Pay' => [self::ASHA => 1.0]], $analytics->consumedByType(self::T, 2027, null, self::ASHA));
        $everyone = $analytics->entitlementByType(self::T, 2027);
        $this->assertSame([self::ASHA, self::BALA, self::CHITRA, self::RAVI, self::NEEL], array_keys($everyone['Casual Leave']), 'the active people of the organisation');
    }

    public function test_p2_an_engine_that_starts_later_is_not_on_yet(): void
    {
        $this->standardPolicy();
        $this->engineOn(self::T, '2027-07-01');
        $this->atToday('2027-06-30');

        $this->assertSame([20.0, 4.0, 16.0], $this->balancesOf(self::ASHA)['Earned Leave'], 'the day before it is on, the old numbers');

        $this->atToday('2027-07-01');
        $this->assertNotSame([20.0, 4.0, 16.0], $this->balancesOf(self::ASHA)['Earned Leave'], 'from the day it is on, the engine\'s');
    }

    public function test_p2_an_employee_row_is_honoured_for_every_leave_type_only_by_an_organisation_that_has_had_the_engine(): void
    {
        // Asha has her own rows for Sick (7 from the department), Casual (12) and Earned (department 20)
        foreach ([[self::SICK, 3.0], [self::CASUAL, 4.0], [self::EARNED, 2.0]] as [$type, $value]) {
            DB::table('hrms_leave_allocation')->insert(['employee_id' => self::ASHA, 'department_id' => 5, 'leave_type_id' => $type, 'year' => 2027, 'value' => $value, 'sub_institute_id' => self::T]);
        }

        // never had the engine: the old rule exactly. Sick: ignored. Casual: ignored (not on probation). Earned: ADDED to the department's 20.
        $never = $this->balancesOf(self::ASHA);
        $this->assertSame([7.0, 12.0, 22.0], [$never['Sick Leave'][0], $never['Casual Leave'][0], $never['Earned Leave'][0]]);

        // had it, and it is off again: the rows the turn-off wrote are shown. Sick and Casual: the row IS the total. Earned: still added to the department's.
        $this->engineOn();
        $this->engineOff();
        $had = $this->balancesOf(self::ASHA);
        $this->assertSame([3.0, 4.0, 22.0], [$had['Sick Leave'][0], $had['Casual Leave'][0], $had['Earned Leave'][0]]);
        $this->assertSame([4.0, 2.0, 2.0], $had['Casual Leave'], 'total 4, used 2, left 2');

        // a person with no row of their own keeps the department's grant
        $this->assertSame(12.0, $this->balancesOf(self::BALA)['Casual Leave'][0]);
    }

    public function test_p2_the_five_token_screens_show_that_one_number(): void
    {
        $this->engineWithStandardPolicy('2027-06-30');

        // GET /api/leave/balances
        $options = new LeaveOptionsController(new LeaveAnalyticsService());
        $balances = $options->balances(Request::create('/api/leave/balances', 'GET', ['token' => $this->tokenOf(self::ASHA), 'syear' => 2027]))->getData(true)['data'];
        $earned = collect($balances['leave_types'])->firstWhere('leave_type', 'Earned Leave');
        $this->assertEquals([6.0, 4.0, 2.0], [$earned['total'], $earned['used'], $earned['remaining']]);
        $this->assertEquals(['total' => 25.0, 'used' => 7.0, 'remaining' => 18.0], $balances['overall']);

        // GET /api/leave/reports/balance
        $report = new class(new LeaveAnalyticsService()) extends LeaveReportApiController {
            protected function leaveScopeUserIds(array $context): ?array
            {
                return null;
            }
        };
        $rows = $report->balance(Request::create('/api/leave/reports/balance', 'GET', ['token' => $this->tokenOf(self::ASHA), 'syear' => 2027, 'employee_id' => self::ASHA]))->getData(true)['data']['rows'];
        $this->assertCount(1, $rows);
        $this->assertEquals(['total' => 6.0, 'used' => 4.0, 'remaining' => 2.0], $rows[0]['balances']['Earned Leave']);
        $this->assertEquals(['total' => 12.0, 'used' => 2.0, 'remaining' => 10.0], $rows[0]['balances']['Casual Leave']);
        $this->assertEquals(['total' => 7.0, 'used' => 0.0, 'remaining' => 7.0], $rows[0]['balances']['Sick Leave']);

        // The other three callers (the request page, the dashboard card and My HR) read the number only through `balancesForEmployee`, and none of them reads the old allocation table:
        // what they show is what the two calls above show.
        foreach (['Api/Leave/LeaveRequestApiController', 'Api/Leave/LeaveDashboardController', 'Api/MyHrController'] as $file) {
            $source = file_get_contents(base_path("app/Http/Controllers/{$file}.php"));
            $this->assertStringContainsString('->balancesForEmployee(', $source, $file);
            $this->assertDoesNotMatchRegularExpression('/table\(\s*[\'"]hrms_leave_allocation/', $source, $file . ' must not read the old allocation itself');
        }
    }

    // ═══ PATCH 5: the writers of the old allocation ════════════════════════════════════════════════════════════════════════════════

    private function allocationController(): LeaveAllocationApiController
    {
        return new class(new LeaveAnalyticsService()) extends LeaveAllocationApiController {
            protected function denyUnlessLeaveCan(array $context, string $permission, string $message)
            {
                return null;
            }
        };
    }

    private function typeController(): LeaveTypeApiController
    {
        return new class extends LeaveTypeApiController {
            protected function denyUnlessLeaveCan(array $context, string $permission, string $message)
            {
                return null;
            }
        };
    }

    private function allocationOf(int $org, int $department, int $type): ?float
    {
        $value = DB::table('hrms_leave_allocation')->where('sub_institute_id', $org)->where('year', 2027)->where('department_id', $department)->where('leave_type_id', $type)->whereNull('employee_id')->whereNull('deleted_at')->value('value');

        return $value === null ? null : (float) $value;
    }

    public function test_p5_off_the_allocation_grid_and_the_leave_type_screen_write_as_they_always_did(): void
    {
        $this->buildAuditTables();
        $request = fn (array $input) => Request::create('/x', 'PUT', $input + ['token' => $this->tokenOf(self::RAVI), 'syear' => 2027]);

        $saved = $this->allocationController()->save($request(['allocations' => [['department_id' => 5, 'leave_type_id' => self::CASUAL, 'value' => 14]]]));
        $this->assertSame(200, $saved->getStatusCode());
        $this->assertSame(1, $saved->getData(true)['saved']);
        $this->assertSame(14.0, $this->allocationOf(self::T, 5, self::CASUAL));

        $grid = $this->allocationController()->index($request([]))->getData(true);
        $this->assertSame(['on' => false, 'from' => null], $grid['engine']);

        // a new leave type with a quota and the carry-forward flag: the quota goes to every active department of the organisation
        $created = $this->typeController()->store($request(['leave_type' => 'Study Leave', 'sort_order' => 6, 'carry_forward' => 1, 'annual_quota' => 4]));
        $this->assertSame(201, $created->getStatusCode());
        $id = $created->getData(true)['data']['id'];
        $this->assertSame(1, (int) DB::table('hrms_leave_types')->where('id', $id)->value('carry_forward'));
        $this->assertSame([4.0, 4.0], [$this->allocationOf(self::T, 5, $id), $this->allocationOf(self::T, 6, $id)]);
        $this->assertSame(['on' => false, 'from' => null], $this->typeController()->index($request([]))->getData(true)['engine']);

        // the legacy screens' own writer
        $legacy = new HrmsLeaveController();
        $stored = $legacy->store(Request::create('/api/designation_leave', 'POST', ['type' => 'API', 'token' => $this->tokenOf(self::RAVI), 'formType' => 'department', 'department_id' => 6, 'leave_type_ids' => [$id], 'year' => 2030, 'days' => 3]));
        $this->assertSame(200, $stored->getStatusCode());
        $this->assertSame('Added Successfully', $stored->getData(true)['message']);
        $this->assertSame(1, DB::table('hrms_leave_allocation')->where('sub_institute_id', self::T)->where('year', 2030)->where('department_id', 6)->where('leave_type_id', $id)->count());
        $row = DB::table('hrms_leave_allocation')->where('sub_institute_id', self::T)->where('year', 2027)->where('department_id', 5)->where('leave_type_id', self::SICK)->first();
        $updated = $legacy->update(Request::create('/x', 'PUT', ['type' => 'API', 'sub_institute_id' => self::T, 'formType' => 'employee', 'department_id' => 5, 'employee_id' => self::ASHA, 'leave_type_ids' => [self::SICK], 'year' => 2027, 'days' => 9]), (int) $row->id);
        $this->assertSame(200, $updated->getStatusCode());
        $this->assertSame(9.0, (float) DB::table('hrms_leave_allocation')->where('id', $row->id)->value('value'));
        $deleted = $legacy->destroy(Request::create('/x', 'DELETE', ['type' => 'API', 'sub_institute_id' => self::T]), (int) $row->id);
        $this->assertSame(200, $deleted->getStatusCode());
        $this->assertSame(0, DB::table('hrms_leave_allocation')->where('id', $row->id)->count());
    }

    public function test_p5_on_every_writer_of_the_old_allocation_refuses_with_one_sentence_and_writes_nothing(): void
    {
        $this->buildAuditTables();
        $this->engineWithStandardPolicy('2027-06-10');
        $sentence = 'Leave days are set in Master Setup > Leave policy while it is on.';
        $request = fn (array $input, string $verb = 'PUT') => Request::create('/x', $verb, $input + ['token' => $this->tokenOf(self::RAVI), 'syear' => 2027]);
        $before = DB::table('hrms_leave_allocation')->orderBy('id')->get()->all();
        $typesBefore = DB::table('hrms_leave_types')->orderBy('id')->get()->all();

        // the grid
        $grid = $this->allocationController()->save($request(['allocations' => [['department_id' => 5, 'leave_type_id' => self::CASUAL, 'value' => 14]]]));
        $this->assertSame([409, ['status' => 0, 'message' => $sentence]], [$grid->getStatusCode(), $grid->getData(true)]);

        // the leave type screen: a quota, and the carry-forward flag, are refused; everything else about a leave type is not
        $quota = $this->typeController()->store($request(['leave_type' => 'Casual Leave', 'annual_quota' => 30]), self::CASUAL);
        $this->assertSame([409, $sentence], [$quota->getStatusCode(), $quota->getData(true)['message']]);
        $carry = $this->typeController()->store($request(['leave_type' => 'Casual Leave', 'carry_forward' => 1]), self::CASUAL);
        $this->assertSame([409, $sentence], [$carry->getStatusCode(), $carry->getData(true)['message']]);
        $newCarry = $this->typeController()->store($request(['leave_type' => 'Study Leave', 'carry_forward' => 1]), null);
        $this->assertSame(409, $newCarry->getStatusCode());
        $renamed = $this->typeController()->store($request(['leave_type' => 'Casual Leave X', 'carry_forward' => 0, 'sort_order' => 1]), self::CASUAL);
        $this->assertSame(200, $renamed->getStatusCode(), 'a name, an order and an on/off are still the leave type screen\'s');
        $this->assertSame('Casual Leave X', DB::table('hrms_leave_types')->where('id', self::CASUAL)->value('leave_type'));
        $this->assertSame(0, (int) DB::table('hrms_leave_types')->where('id', self::CASUAL)->value('carry_forward'));

        // the second lock on the same door
        $sync = new ReflectionMethod(LeaveTypeApiController::class, 'syncAllocation');
        $sync->setAccessible(true);
        $sync->invoke($this->typeController(), ['sub_institute_id' => self::T, 'user_id' => self::RAVI, 'year' => 2027], self::CASUAL, 30.0, null);

        // the legacy screens' writers
        $legacy = new HrmsLeaveController();
        $row = DB::table('hrms_leave_allocation')->where('sub_institute_id', self::T)->where('department_id', 5)->where('leave_type_id', self::SICK)->first();
        $stored = $legacy->store(Request::create('/api/designation_leave', 'POST', ['type' => 'API', 'token' => $this->tokenOf(self::RAVI), 'formType' => 'department', 'department_id' => 6, 'leave_type_ids' => [self::SICK], 'year' => 2030, 'days' => 3]));
        $updated = $legacy->update(Request::create('/x', 'PUT', ['type' => 'API', 'sub_institute_id' => self::T, 'formType' => 'employee', 'department_id' => 5, 'employee_id' => self::ASHA, 'leave_type_ids' => [self::SICK], 'year' => 2027, 'days' => 9]), (int) $row->id);
        $naming = $legacy->update(Request::create('/x', 'PUT', ['type' => 'API', 'sub_institute_id' => self::T2, 'formType' => 'employee', 'department_id' => 5, 'employee_id' => self::ASHA, 'leave_type_ids' => [self::SICK], 'year' => 2027, 'days' => 9]), (int) $row->id);
        $deleted = $legacy->destroy(Request::create('/x', 'DELETE', ['type' => 'API', 'sub_institute_id' => self::T]), (int) $row->id);
        foreach ([$stored, $updated, $naming, $deleted] as $answer) {
            $this->assertSame([409, 0, $sentence], [$answer->getStatusCode(), $answer->getData(true)['status'], $answer->getData(true)['message']]);
        }

        $this->assertEquals($before, DB::table('hrms_leave_allocation')->orderBy('id')->get()->all(), 'not one allocation row changed');
        $names = array_map(fn ($r) => [$r->id, $r->leave_type], DB::table('hrms_leave_types')->orderBy('id')->get()->all());
        $this->assertSame(count($typesBefore), count($names), 'no leave type was added');

        // the screens learn it from an additive key
        $this->assertSame(['on' => true, 'from' => '2027-04-01'], $this->allocationController()->index($request([], 'GET'))->getData(true)['engine']);
        $this->assertSame(['on' => true, 'from' => '2027-04-01'], $this->typeController()->index($request([], 'GET'))->getData(true)['engine']);

        // organisation 11 is not on: the same writer works for it
        $other = $this->allocationController()->save(Request::create('/x', 'PUT', ['token' => $this->tokenOf(self::ESHA), 'syear' => 2027, 'allocations' => [['department_id' => 7, 'leave_type_id' => 4, 'value' => 11]]]));
        $this->assertSame(200, $other->getStatusCode());
        $this->assertSame(11.0, $this->allocationOf(self::T2, 7, 4));
    }

    // ═══ PATCH 6: the attendance overlays ══════════════════════════════════════════════════════════════════════════════════════════

    public function test_p6_the_calendar_shows_unpaid_leave_as_leave_only_for_an_engine_organisation(): void
    {
        $this->leave(self::T, self::NEEL, self::CASUAL, '2027-06-14', '2027-06-15', 2.0, 'approved');
        $this->leave(self::T, self::NEEL, self::CASUAL, '2027-06-16', '2027-06-17', 2.0, 'approved_lwp');
        $this->leave(self::T2, self::ESHA, 4, '2027-06-14', '2027-06-15', 2.0, 'approved');
        $this->leave(self::T2, self::ESHA, 4, '2027-06-16', '2027-06-17', 2.0, 'approved_lwp');
        $leaveDates = new ReflectionMethod(AttendanceTrackingApiController::class, 'leaveDates');
        $leaveDates->setAccessible(true);
        $controller = app(AttendanceTrackingApiController::class);
        $labels = fn (array $days) => array_map(fn ($d) => $d['leave_type'], $days);

        // off: approved leave only, as ever
        $this->assertSame(['2027-06-14' => 'Casual Leave', '2027-06-15' => 'Casual Leave'], $labels($leaveDates->invoke($controller, self::NEEL, self::T, '2027-06-01', '2027-06-30')));

        // on: the unpaid days are leave days too, and say so
        $this->engineWithStandardPolicy('2027-06-10');
        $this->assertSame(
            ['2027-06-14' => 'Casual Leave', '2027-06-15' => 'Casual Leave', '2027-06-16' => 'Casual Leave (unpaid)', '2027-06-17' => 'Casual Leave (unpaid)'],
            $labels($leaveDates->invoke($controller, self::NEEL, self::T, '2027-06-01', '2027-06-30')),
        );
        $this->assertSame(['2027-06-14', '2027-06-15'], array_keys($leaveDates->invoke($controller, self::ESHA, self::T2, '2027-06-01', '2027-06-30')), 'organisation 11 is not on: its unpaid days are still not leave days');
    }

    public function test_p6_the_attendance_dashboard_counts_unpaid_leave_as_leave_taken_only_for_an_engine_organisation(): void
    {
        // five active people in organisation 10 (Asha, Bala, Chitra, Ravi, Neel): 150 days of the old 30-a-head allowance. Approved days in the year: Asha 2 + 3, Bala 5, Chitra 2 + 1 (the deleted request is counted by this old query), 13 in all;
        // Asha's one unpaid day makes 14.
        $kpi = function (): string {
            $controller = app(AttendanceDashboardApiController::class);

            return $controller->kpi(Request::create('/api/attendance/kpi', 'GET', ['token' => $this->tokenOf(self::RAVI)]))->getData(true)['leave_utilization'];
        };

        $this->assertSame('8.7%', $kpi(), '13 / 150');

        $this->engineWithStandardPolicy('2027-06-10');
        $this->assertSame('9.3%', $kpi(), '14 / 150');
    }

    public function test_b15a_the_two_attendance_dashboards_read_the_leave_year_that_contains_today_for_each_organisation(): void
    {
        // Master Setup B15a (the owner said yes, 24 Dec 2026). Today is 15 Feb 2028. The old code took April of THIS calendar year to March of the next (1 Apr 2028 to 31 Mar 2029): a year that
        // has not begun, so the figure fell to nothing every January to March. The leave year that contains today is 1 Apr 2027 to 31 Mar 2028, which holds the 13 approved days (13 / 150).
        $this->atToday('2028-02-15');
        $kpi = fn (): string => app(AttendanceDashboardApiController::class)->kpi(Request::create('/api/attendance/kpi', 'GET', ['token' => $this->tokenOf(self::RAVI)]))->getData(true)['leave_utilization'];
        $hrit = fn (): string => app(HritAttendanceApiController::class)->KPI(Request::create('/api/KPI-HRITDashboard', 'GET', ['token' => $this->tokenOf(self::RAVI)]))->getData(true)['leave_utilization'];

        $this->assertSame('8.7%', $kpi(), 'a default organisation in February: the year that began in April');
        $this->assertSame('7.2%', $hrit(), 'the HR dashboard reads the same year (it counts six people, not five: 13 / 180)');

        // an organisation whose leave year starts in January (engine on): the year that contains 15 Feb 2028 is calendar 2028, and the approved days of 2027 are not in it
        $this->savePolicy($this->standardRules(), '2027-01-01', 'organisation', '', self::T, 1);
        $this->engineOn(self::T, '2027-01-01');
        $this->atToday('2028-02-15');
        $this->assertSame('0%', $kpi(), 'its own year: 1 Jan 2028 to 31 Dec 2028');
        $this->assertSame('0%', $hrit());

        // and from April to December nothing changes for an organisation that saved nothing (organisation 11 here has no engine): the same year the old code read
        $this->assertSame(['start' => '2027-04-01', 'end' => '2028-03-31'], \App\Services\Leave\Policy\LeaveCycle::currentYearFor(self::T2));
        $this->atToday('2027-06-10');
        $this->assertSame(['start' => '2027-04-01', 'end' => '2028-03-31'], \App\Services\Leave\Policy\LeaveCycle::currentYearFor(self::T2));
    }

    public function test_p6_the_monthly_attendance_report_shows_unpaid_leave_as_leave_only_for_an_engine_organisation(): void
    {
        \Illuminate\Support\Facades\Schema::table('tbluser', function ($t) {
            $t->string('employee_id')->nullable();
            foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
                $t->string($day . '_in_date')->nullable();
                $t->string($day)->nullable();
            }
        });
        \Illuminate\Support\Facades\Schema::table('hrms_attendances', function ($t) {
            $t->string('punchin_time')->nullable();
            $t->string('punchout_time')->nullable();
        });
        // The month is June 2027. The reports now say "upcoming" for a day that has not happened (they used to call it "absent"), so the clock is set after the month: the
        // test is about how unpaid leave reads in a month that is over. Reset in tearDown by Laravel's TestCase via setTestNow().
        \Illuminate\Support\Carbon::setTestNow('2027-07-05 10:00:00');
        $this->beforeApplicationDestroyed(fn () => \Illuminate\Support\Carbon::setTestNow());

        // A real person has a working week (the stage-0 data has no NULL flags). The attendance reports read a person with no week as "not set" - one rule for every
        // screen - so the fixture gives NEEL Monday to Friday, which is what this test about unpaid leave always assumed.
        \Illuminate\Support\Facades\DB::table('tbluser')->where('id', self::NEEL)->update([
            'monday' => '1', 'tuesday' => '1', 'wednesday' => '1', 'thursday' => '1', 'friday' => '1', 'saturday' => '0', 'sunday' => '0',
        ]);
        $this->leave(self::T, self::NEEL, self::CASUAL, '2027-06-14', '2027-06-14', 1.0, 'approved');
        $this->leave(self::T, self::NEEL, self::CASUAL, '2027-06-16', '2027-06-16', 1.0, 'approved_lwp');
        $report = function (): array {
            $controller = app(\App\Http\Controllers\Api\HRITDashboard\AttendanceApiController::class);
            $answer = $controller->employeeMonthlyReport(Request::create('/api/employee-attendance-monthly-report', 'GET', ['token' => $this->tokenOf(self::NEEL), 'sub_institute_id' => self::T, 'user_id' => self::NEEL, 'month' => '2027-06']))->getData(true);

            return [collect($answer['data']['daily_report'])->keyBy('date'), $answer['data']['summary']];
        };

        // off: the unpaid day looks like an absence, as it always did
        [$days, $summary] = $report();
        $this->assertSame(['leave', 'Casual Leave'], [$days['2027-06-14']['status'], $days['2027-06-14']['leave']['leave_type']]);
        $this->assertSame(['absent', null], [$days['2027-06-16']['status'], $days['2027-06-16']['leave']]);
        $this->assertEquals(1, $summary['leave_days']);

        // on: it is a leave day and says it is unpaid
        $this->engineWithStandardPolicy('2027-06-10');
        [$days, $summary] = $report();
        $this->assertSame(['leave', 'Casual Leave (unpaid)'], [$days['2027-06-16']['status'], $days['2027-06-16']['leave']['leave_type']]);
        $this->assertSame('Casual Leave', $days['2027-06-14']['leave']['leave_type']);
        $this->assertEquals(2, $summary['leave_days']);
    }

    public function test_p6_the_department_attendance_report_counts_unpaid_leave_as_leave_only_for_an_engine_organisation(): void
    {
        \Illuminate\Support\Facades\Schema::create('tbluserprofilemaster', function ($t) {
            $t->bigIncrements('id');
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
        });
        \Illuminate\Support\Facades\Schema::table('tbluser', function ($t) {
            foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
                $t->string($day . '_in_date')->nullable();
            }
        });
        \Illuminate\Support\Facades\Schema::table('hrms_attendances', function ($t) {
            $t->string('punchin_time')->nullable();
            $t->string('punchout_time')->nullable();
        });
        DB::table('tbluserprofilemaster')->insert(['id' => 1, 'name' => 'Employee', 'role_key' => 'employee']);
        DB::table('tbluser')->where('id', self::NEEL)->update(['user_profile_id' => 1]);
        DB::table('hrms_attendances')->insert(['sub_institute_id' => self::T, 'user_id' => self::NEEL, 'day' => '2027-06-02', 'status' => 1, 'punchin_time' => '2027-06-02 09:00:00', 'punchout_time' => '2027-06-02 17:00:00']);
        $this->leave(self::T, self::NEEL, self::CASUAL, '2027-06-14', '2027-06-14', 1.0, 'approved');
        $this->leave(self::T, self::NEEL, self::CASUAL, '2027-06-16', '2027-06-16', 1.0, 'approved_lwp');
        $report = function (): int {
            $request = Request::create('/hrms/department-attendance-report', 'POST', ['type' => 'API', 'token' => $this->tokenOf(self::RAVI), 'sub_institute_id' => self::T, 'department_id' => [6], 'emp_id' => 0, 'from_date' => '2027-06-01', 'to_date' => '2027-06-30']);
            $rows = collect(app(\App\Http\Controllers\hrms\HrmsController::class)->departmentAttendanceReportCreate($request)->getData(true)['empData'])->keyBy('user_id');

            // the days without a punch (30 - 4 Sundays - 1 punched = 25) plus the leave requests of the month
            return (int) $rows[self::NEEL]['total_ab_day'];
        };

        $this->assertSame(26, $report(), 'off: one approved request (25 days without a punch, plus 1)');

        $this->engineWithStandardPolicy('2027-06-10');
        $this->assertSame(27, $report(), 'on: the unpaid request counts as leave too');
    }

    // ═══ PATCH 7: other readers of the balance ═════════════════════════════════════════════════════════════════════════════════════

    public function test_p7_the_me_dashboard_shows_the_policys_entitlement_for_an_engine_organisation(): void
    {
        $service = app(MeDashboardService::class);

        // on: what the Leave screens show as the total (Casual 12 + Earned 6 so far + Sick 7 = 25), for the leave year that contains today
        $this->engineWithStandardPolicy('2027-06-30');
        $on = $service->leave(self::T, self::ASHA, 5);
        $this->assertSame([25.0, 'policy', 2027], [$on['allocated_days'], $on['allocated_by'], $on['year']]);
        $this->assertSame('This is what your organisation\'s leave policy has given you so far this leave year.', $on['allocation_note']);
        $this->assertSame(self::ASHA, DB::table('hrms_emp_leaves')->where('id', $on['requests'][0]['id'])->value('user_id'), 'the requests listed are the person\'s own');
        $this->assertSame(1, $on['pending'], 'one pending request (25 June)');

        // off, another organisation: the allocation of the person's department for the latest year that has one, exactly as before
        $year = (int) date('Y');
        DB::table('hrms_leave_allocation')->where('sub_institute_id', self::T2)->delete();
        $this->departmentGrant(self::T2, 7, 4, 9, $year);
        $this->departmentGrant(self::T2, 7, 5, 18, $year);
        $off = $service->leave(self::T2, self::ESHA, 7);
        $this->assertSame([27.0, 'department', $year], [$off['allocated_days'], $off['allocated_by'], $off['year']]);
        $this->assertSame('Your entitlement is allocated to your department rather than to you individually, so this is the departmental figure.', $off['allocation_note']);
    }

    public function test_p7_the_old_summary_report_shows_the_engines_entitlement_for_the_leave_types_the_policy_covers(): void
    {
        foreach (['openingleave', 'CL_opening_leave'] as $column) {
            \Illuminate\Support\Facades\Schema::table('tbluser', fn ($t) => $t->string($column)->nullable());
        }
        \Illuminate\Support\Facades\Schema::table('tbluser', fn ($t) => $t->date('probation_period_from')->nullable());
        $report = function () {
            $controller = app(LeaveSummaryReportController::class);
            $answer = $controller->leaveSummaryReportShow(Request::create('/leave-summary-report', 'POST', ['type' => 'API', 'token' => $this->tokenOf(self::RAVI), 'department_id' => 0, 'emp_id' => 0, 'years' => 2027]))->getData(true);

            return [$answer['op_data'], $answer['new_data']];
        };

        // off: the old report. Earned Leave: the department's 20; Casual: 12; Sick: 7
        [$entitlement, $used] = $report();
        $this->assertSame(['20.00', '12.00', '7.00'], [$entitlement['Earned Leave'][self::ASHA], $entitlement['Casual Leave'][self::ASHA], $entitlement['Sick Leave'][self::ASHA]]);

        // on (30 June): Earned Leave and Casual Leave are the engine's (6 so far; 12), Sick Leave is still the old 7
        $this->engineWithStandardPolicy('2027-06-30');
        [$entitlement, $used] = $report();
        $this->assertSame(['6.00', '12.00', '7.00'], [$entitlement['Earned Leave'][self::ASHA], $entitlement['Casual Leave'][self::ASHA], $entitlement['Sick Leave'][self::ASHA]]);
        $this->assertEquals([4.0, 2.0], [$used['Earned Leave'][self::ASHA], $used['Casual Leave'][self::ASHA]]);
        $this->assertSame('1.00', number_format((float) $used['Leave Without Pay'][self::ASHA], 2), 'the unpaid bucket is the old one');
    }

    // ═══ the engine seam asks LeaveBalance once per request ════════════════════════════════════════════════════════════════════════

    public function test_the_seam_gives_the_same_answer_as_the_balance_facade_it_is_made_of(): void
    {
        $this->engineWithStandardPolicy('2027-06-30');
        $facade = (new LeaveBalance())->forUser(self::T, self::ASHA, '2027-06-30');
        $earned = collect($facade['leave_types'])->firstWhere('leave_type_id', self::EARNED);

        $this->assertSame(2.0, $earned['balance']);
        $this->assertSame($earned['balance'], $this->balancesOf(self::ASHA)['Earned Leave'][2]);
    }
}
