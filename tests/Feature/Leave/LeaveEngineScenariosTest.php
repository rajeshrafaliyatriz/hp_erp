<?php

namespace Tests\Feature\Leave;

use App\Domain\MasterSetup\Version;
use App\Http\Controllers\Api\Attendance\AttendanceTrackingApiController;
use App\Services\Leave\LeaveAnalyticsService;
use App\Services\Leave\Policy\LeaveBalance;
use App\Services\Leave\Policy\LeaveRequestEngine;
use Illuminate\Support\Facades\DB;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Master Setup, Track 1c: applying for leave and deciding it, through the REAL controller (`LeaveRequestApiController::store` and `::decision`), with real tokens, on the in-memory database.
 *
 * Organisation 10 (T) is the one whose engine is ON; organisation 11 (T2) never turned it on. Time stands at Thursday 10 June 2027; the leave year is April to March; no weekly-off or holiday rows exist,
 * so every calendar day of a request costs one day. Neel (T, department 6, joined 2024-02-01) has no leave of his own in this world; Ravi (T) decides; Raj (T2) decides for organisation 11.
 *
 * THE POLICY (`scenarioPolicy()`, effective 1 April 2027, the whole organisation):
 *   Casual Leave  yearly 21, expires, extra days are unpaid          Earned Leave  monthly 2, keeps adding up to 24, does not go below zero
 *   Sick Leave    yearly 5, may go 2 days below zero
 * Nobody has an opening balance, so everyone starts from the day before the policy with nothing: Casual 21 from 1 April; Earned 2 on 1 Apr, 1 May, 1 Jun ... (6 on 1 June); Sick 5 from 1 April.
 */
class LeaveEngineScenariosTest extends TestCase
{
    use BuildsEnginePatchWorld;

    private const RAVI = 6;

    private const RAJ = 9;

    private const NEEL = 8;

    private Version $v1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPatchWorld();
        $this->atToday();
        $this->standardWorld();
        $this->person(self::T, self::RAVI, 'Ravi', 'Shah', 5, '2023-01-01');
        $this->person(self::T, self::NEEL, 'Neel', 'Joshi', 6, '2024-02-01');
        $this->person(self::T2, self::RAJ, 'Raj', 'Kapoor', 7, '2023-01-01');
    }

    protected function tearDown(): void
    {
        $this->tearDownPatchWorld();
        parent::tearDown();
    }

    /** @param array<int, array<string, mixed>> $over */
    private function scenarioPolicy(string $from = '2027-04-01', array $over = []): Version
    {
        return $this->savePolicy($over + [
            self::CASUAL => $this->rules(['amount' => 21, 'runs_out' => 'unpaid_extra']),
            self::EARNED => $this->rules(['arrives' => 'monthly', 'amount' => 2, 'unused' => 'keep_adding', 'max_balance' => 24, 'runs_out' => 'block']),
            self::SICK => $this->rules(['amount' => 5, 'runs_out' => 'allow_negative', 'negative_limit' => 2]),
        ], $from);
    }

    private function engine(): Version
    {
        $this->v1 = $this->scenarioPolicy();
        $this->engineOn();
        $this->atToday();

        return $this->v1;
    }

    /** One leave type's row of the engine's answer for a person on a day: [balance, used, pending] in days. @return array{0: float, 1: float, 2: float} */
    private function engineRow(int $user, int $type, string $asOf): array
    {
        $row = collect((new LeaveBalance())->forUser(self::T, $user, $asOf)['leave_types'])->firstWhere('leave_type_id', $type);

        return [$row['balance'], $row['used'], $row['pending']];
    }

    /** @return array<string, string> the leave days of a person on the attendance calendar: date => label */
    private function calendar(int $user, string $from, string $to, int $org = self::T): array
    {
        $method = new ReflectionMethod(AttendanceTrackingApiController::class, 'leaveDates');
        $method->setAccessible(true);

        return array_map(fn ($day) => $day['leave_type'], $method->invoke(app(AttendanceTrackingApiController::class), $user, $org, $from, $to));
    }

    // ═══ PATCH 3 and 4, engine OFF: nothing changed ═══════════════════════════════════════════════════════════════════════════════

    public function test_off_applying_gives_the_answers_and_rows_it_always_gave(): void
    {
        [$code, $body] = $this->apply(self::ESHA, ['leave_type_id' => 4]);

        $this->assertSame(201, $code);
        $this->assertSame([1, 'Leave applied successfully'], [$body['status'], $body['message']]);
        $id = $body['data']['id'];
        $this->assertEquals(
            ['id' => $id, 'user_id' => self::ESHA, 'leave_type_id' => 4, 'department_id' => 7, 'from_date' => '2027-06-14', 'to_date' => '2027-06-16', 'chargeable_days' => 3.0, 'status' => 'pending', 'comment' => 'Trip', 'day_type' => '1', 'approved_by' => null],
            $this->leaveRow($id),
        );
        $this->assertSame([], $this->stamps(self::T2), 'the engine stamps nothing for an organisation that does not have it');

        // the same start date edits the pending row
        [$code, $body] = $this->apply(self::ESHA, ['leave_type_id' => 4, 'to_date' => '2027-06-17']);
        $this->assertSame([200, 'Leave request updated successfully', $id], [$code, $body['message'], $body['data']['id']]);
        $this->assertEquals(4.0, $this->leaveRow($id)['chargeable_days']);

        // a different start date inside it is an overlap
        [$code, $body] = $this->apply(self::ESHA, ['leave_type_id' => 4, 'from_date' => '2027-06-15', 'to_date' => '2027-06-15']);
        $this->assertSame([422, 'You already have pending leave from 2027-06-14 to 2027-06-17.'], [$code, $body['message']]);
        $this->assertSame(1, DB::table('hrms_emp_leaves')->where('user_id', self::ESHA)->count());
    }

    public function test_off_the_old_balance_check_refuses_with_its_old_words_and_lets_an_unconfigured_leave_type_through(): void
    {
        // Esha's department grants 9 Casual days: ten are too many
        [$code, $body] = $this->apply(self::ESHA, ['leave_type_id' => 4, 'to_date' => '2027-06-23']);
        $this->assertSame(422, $code);
        $this->assertSame('That is 10 day(s) of Casual Leave and you have 9 remaining.', $body['message']);
        $this->assertSame(['leave_type_id' => ['Not enough Casual Leave balance.']], $body['errors']);
        $this->assertEquals(['entitled' => 9, 'used' => 0, 'remaining' => 9, 'requested' => 10], $body['balance']);
        $this->assertSame(0, DB::table('hrms_emp_leaves')->where('user_id', self::ESHA)->count());

        // a leave type nobody has set an entitlement for is not refused: the old looseness
        $this->leaveType(self::T2, 6, 'Study Leave', 'LTY050', 6);
        [$code] = $this->apply(self::ESHA, ['leave_type_id' => 6, 'to_date' => '2027-07-14']);
        $this->assertSame(201, $code);
        $this->assertEquals(31.0, DB::table('hrms_emp_leaves')->where('user_id', self::ESHA)->value('chargeable_days'));
    }

    public function test_every_organisation_applies_inside_one_transaction_that_locks_the_applicants_row_first(): void
    {
        $this->engine();

        foreach ([[self::ESHA, ['leave_type_id' => 4]], [self::NEEL, []]] as [$user, $over]) {
            $log = $this->statementsOf(fn () => $this->apply($user, $over));

            $overlap = $this->indexOf($log, fn ($s) => str_contains($s['sql'], 'COALESCE(to_date, from_date)'));
            $lock = $this->indexOf($log, fn ($s) => str_contains($s['sql'], 'from "tbluser"') && $s['level'] >= 1);
            $insert = $this->indexOf($log, fn ($s) => str_starts_with($s['sql'], 'insert into "hrms_emp_leaves"'));

            $this->assertNotNull($lock, 'the applicant\'s row is read inside the transaction (the lock)');
            $this->assertLessThan($overlap, $lock, 'the lock comes before the overlap check');
            $this->assertGreaterThanOrEqual(1, $log[$overlap]['level'], 'the overlap check is inside the transaction');
            $this->assertGreaterThanOrEqual(1, $log[$insert]['level'], 'and so is the insert');
        }
    }

    /** @param list<array{sql: string, level: int}> $log */
    private function indexOf(array $log, callable $match): ?int
    {
        foreach ($log as $i => $statement) {
            if ($match($statement)) {
                return $i;
            }
        }

        return null;
    }

    public function test_off_a_decision_is_what_it_always_was_and_a_request_is_decided_only_once(): void
    {
        [, $body] = $this->apply(self::ESHA, ['leave_type_id' => 4]);
        $id = $body['data']['id'];

        [$code, $body] = $this->decide(self::RAJ, $id, 'approved');
        $this->assertSame([200, 1, 'Leave request updated successfully', 1], [$code, $body['status'], $body['message'], $body['updated_count']]);
        $row = $this->leaveRow($id);
        $this->assertEquals(['approved', 3.0, '2027-06-14', '2027-06-16', 'Raj Kapoor'], [$row['status'], $row['chargeable_days'], $row['from_date'], $row['to_date'], $row['approved_by']]);
        $this->assertSame([], $this->stamps(self::T2));
        $this->assertSame(1, DB::table('hrms_emp_leaves')->where('user_id', self::ESHA)->count(), 'no second row for an organisation without the engine');

        // asked again: the request says so
        [$code, $body] = $this->decide(self::RAJ, $id, 'rejected');
        $this->assertSame(422, $code);
        $this->assertStringStartsWith('This request is already approved and cannot be decided again.', $body['message']);

        // and when two approvers get past that check together, the write itself changes nothing the second time
        $this->assertSame(0, $this->applyDecision([$id], 'rejected', self::RAJ, self::T2));
        $this->assertSame('approved', $this->leaveRow($id)['status']);
        $this->assertSame('Raj Kapoor', $this->leaveRow($id)['approved_by']);
    }

    public function test_off_the_decision_write_locks_the_applicants_row_and_only_writes_a_pending_request(): void
    {
        [, $body] = $this->apply(self::ESHA, ['leave_type_id' => 4]);
        $id = $body['data']['id'];

        $log = $this->statementsOf(fn () => $this->applyDecision([$id], 'approved', self::RAJ, self::T2));

        $lock = $this->indexOf($log, fn ($s) => str_contains($s['sql'], 'from "tbluser"') && str_contains($s['sql'], '"id" = ?') && $s['level'] >= 1 && ! str_contains($s['sql'], 'CONCAT_WS'));
        $update = $this->indexOf($log, fn ($s) => str_starts_with($s['sql'], 'update "hrms_emp_leaves"'));
        $this->assertNotNull($lock);
        $this->assertLessThan($update, $lock, 'the applicant\'s row is locked before the request is written');
        $this->assertStringContainsString('"status" = ?', substr($log[$update]['sql'], (int) strpos($log[$update]['sql'], 'where')), 'the write names the status it expects to find');
    }

    // ═══ PATCH 3: applying, engine ON ═════════════════════════════════════════════════════════════════════════════════════════════

    public function test_on_a_request_over_the_balance_of_a_leave_type_that_does_not_go_below_zero_is_refused_naming_the_balance(): void
    {
        $this->engine();

        // Earned Leave: 2 on 1 April, 1 May and 1 June = 6 on 1 June
        $this->assertSame([6.0, 0.0, 0.0], $this->engineRow(self::NEEL, self::EARNED, '2027-06-01'));

        [$code, $body] = $this->apply(self::NEEL, ['leave_type_id' => self::EARNED, 'to_date' => '2027-06-20']);   // 7 days from 14 June
        $this->assertSame(422, $code);
        $this->assertSame('You have 6 days left. This leave cannot go below zero.', $body['message']);
        $this->assertSame(['leave_type_id' => ['You have 6 days left. This leave cannot go below zero.']], $body['errors']);
        $this->assertEquals(['remaining' => 6.0, 'requested' => 7.0], $body['balance']);
        $this->assertSame(0, DB::table('hrms_emp_leaves')->where('user_id', self::NEEL)->count());

        [$code, $body] = $this->apply(self::NEEL, ['leave_type_id' => self::EARNED, 'to_date' => '2027-06-19']);   // exactly 6
        $this->assertSame(201, $code);

        // what is booked is taken off at once: nothing is left on 21 June
        [$code, $body] = $this->apply(self::NEEL, ['leave_type_id' => self::EARNED, 'from_date' => '2027-06-21', 'to_date' => '2027-06-21']);
        $this->assertSame([422, 'You have 0 days left. This leave cannot go below zero.'], [$code, $body['message']]);
        $this->assertSame(1, DB::table('hrms_emp_leaves')->where('user_id', self::NEEL)->count());
    }

    public function test_on_a_leave_type_may_go_below_zero_up_to_its_limit(): void
    {
        $this->engine();

        [$code, $body] = $this->apply(self::NEEL, ['leave_type_id' => self::SICK, 'to_date' => '2027-06-21']);   // 8 days, 5 + 2 allowed
        $this->assertSame([422, 'You have 5 days left. This leave can go at most 2 days below zero.'], [$code, $body['message']]);

        [$code, $body] = $this->apply(self::NEEL, ['leave_type_id' => self::SICK, 'to_date' => '2027-06-20']);   // 7 days: all five and two more
        $this->assertSame(201, $code);
        $id = $body['data']['id'];

        // approved, it is paid in full and the balance shows the debt
        [$code] = $this->decide(self::RAVI, $id, 'approved');
        $this->assertSame(200, $code);
        $this->assertSame([[ 'leave_id' => $id, 'policy_version_id' => $this->v1->id, 'paid_hundredths' => 700, 'lop_hundredths' => 0]], $this->stamps());
        $this->atToday('2027-06-30');
        $sick = collect((new LeaveAnalyticsService())->balancesForEmployee(self::T, 2027, self::NEEL)['leave_types'])->firstWhere('leave_type', 'Sick Leave');
        $this->assertSame([5.0, 7.0, -2.0], [$sick['total'], $sick['used'], $sick['remaining']]);
    }

    public function test_on_the_rules_of_an_application_are_refused_with_their_sentences_through_the_real_screen(): void
    {
        $this->savePolicy([self::CASUAL => $this->rules(['amount' => 12, 'min_days' => 2, 'max_days' => 5, 'notice_days' => 3, 'half_day' => false, 'backdate_days' => 0])]);
        $this->engineOn();
        $this->atToday();

        [$code, $body] = $this->apply(self::NEEL, ['from_date' => '2027-06-11', 'to_date' => '2027-06-11']);   // tomorrow, one day
        $this->assertSame(422, $code);
        $this->assertSame(['from_date' => ['Each application for this leave must be for at least 2 days.', 'This leave must be applied for at least 3 days ahead.']], $body['errors']);
        $this->assertSame('Each application for this leave must be for at least 2 days. This leave must be applied for at least 3 days ahead.', $body['message']);

        [, $body] = $this->apply(self::NEEL, ['from_date' => '2027-06-14', 'to_date' => '2027-06-20']);   // 7 days
        $this->assertSame(['from_date' => ['Each application for this leave can be for at most 5 days.']], $body['errors']);

        [, $body] = $this->apply(self::NEEL, ['day_type' => 'half', 'slot' => 'first_half', 'from_date' => '2027-06-14', 'to_date' => null]);
        $this->assertSame(['from_date' => ['Each application for this leave must be for at least 2 days.', 'Half days are not allowed for this leave.']], $body['errors']);

        [, $body] = $this->apply(self::NEEL, ['from_date' => '2027-06-08', 'to_date' => '2027-06-09']);
        $this->assertSame(['from_date' => ['This leave cannot be applied for a day that has already passed.']], $body['errors']);

        [$code] = $this->apply(self::NEEL, ['from_date' => '2027-06-14', 'to_date' => '2027-06-16']);
        $this->assertSame(201, $code, 'inside every rule');
        $this->assertSame(1, DB::table('hrms_emp_leaves')->where('user_id', self::NEEL)->count(), 'the refusals wrote nothing');
    }

    public function test_on_the_balance_is_checked_even_when_the_old_entitlement_is_nothing_and_a_leave_type_without_a_rule_is_judged_the_old_way(): void
    {
        $this->savePolicy([self::CASUAL => $this->rules(['amount' => 1])]);   // Casual: one day a year, and no rule for Sick or Earned
        $this->engineOn();
        $this->atToday();
        DB::table('hrms_leave_allocation')->where('sub_institute_id', self::T)->where('department_id', 6)->where('leave_type_id', self::CASUAL)->delete();   // the old allocation: nothing, which used to let everything through
        $this->leave(self::T, self::NEEL, self::CASUAL, '2027-06-01', '2027-06-01', 1.0, 'approved');

        [$code, $body] = $this->apply(self::NEEL, ['from_date' => '2027-06-14', 'to_date' => '2027-06-14']);
        $this->assertSame([422, 'You have 0 days left. This leave cannot go below zero.'], [$code, $body['message']]);

        // Sick Leave has no rule: the old check, with the old words (department 6 is granted 7)
        [$code, $body] = $this->apply(self::NEEL, ['leave_type_id' => self::SICK, 'to_date' => '2027-06-21']);
        $this->assertSame([422, 'That is 8 day(s) of Sick Leave and you have 7 remaining.'], [$code, $body['message']]);
        [$code] = $this->apply(self::NEEL, ['leave_type_id' => self::SICK, 'to_date' => '2027-06-20']);
        $this->assertSame(201, $code);
    }

    // ═══ PATCH 4: deciding, engine ON ═════════════════════════════════════════════════════════════════════════════════════════════

    public function test_scenario_a_apply_three_days_approve_and_the_balance_is_18_then_apply_25_with_18_left(): void
    {
        $v = $this->engine();

        // (A1) Casual 21, apply 3 days (14-16 June) -> approve
        [$code, $body] = $this->apply(self::NEEL);
        $this->assertSame(201, $code);
        $first = $body['data']['id'];
        $this->assertSame('pending', $this->leaveRow($first)['status']);
        [$code, $body] = $this->decide(self::RAVI, $first, 'approved');
        $this->assertSame([200, 1], [$code, $body['updated_count']]);
        $this->assertEquals(['approved', 3.0, '2027-06-14', '2027-06-16'], [$this->leaveRow($first)['status'], $this->leaveRow($first)['chargeable_days'], $this->leaveRow($first)['from_date'], $this->leaveRow($first)['to_date']]);
        $this->assertSame([['leave_id' => $first, 'policy_version_id' => $v->id, 'paid_hundredths' => 300, 'lop_hundredths' => 0]], $this->stamps());

        $this->assertSame([18.0, 3.0, 0.0], $this->engineRow(self::NEEL, self::CASUAL, '2027-06-30'), 'balance 18');
        $this->atToday('2027-06-30');
        $row = collect((new LeaveAnalyticsService())->balancesForEmployee(self::T, 2027, self::NEEL)['leave_types'])->firstWhere('leave_type', 'Casual Leave');
        $this->assertSame([21.0, 3.0, 18.0], [$row['total'], $row['used'], $row['remaining']], 'the screens show the same');
        $this->assertSame(['2027-06-14' => 'Casual Leave', '2027-06-15' => 'Casual Leave', '2027-06-16' => 'Casual Leave'], $this->calendar(self::NEEL, '2027-06-01', '2027-06-30'), 'the overlay shows the leave');

        // (A2) apply 25 days (21 June to 15 July) with 18 left, extra days unpaid -> approve
        $this->atToday();
        [$code, $body] = $this->apply(self::NEEL, ['from_date' => '2027-06-21', 'to_date' => '2027-07-15']);
        $this->assertSame(201, $code, 'extra days are unpaid, not refused');
        $second = $body['data']['id'];
        $this->assertEquals(25.0, $this->leaveRow($second)['chargeable_days']);
        $this->assertSame('pending', $this->leaveRow($second)['status']);

        [$code, $body] = $this->decide(self::RAVI, $second, 'approved');
        $this->assertSame([200, 1], [$code, $body['updated_count']]);

        // one approved row of 18 (21 June to 8 July) and one approved_lwp row of 7 (9 to 15 July)
        $rows = DB::table('hrms_emp_leaves')->where('user_id', self::NEEL)->orderBy('id')->get();
        $this->assertCount(3, $rows);
        $paid = $this->leaveRow($second);
        $unpaid = $this->leaveRow((int) $rows[2]->id);
        $this->assertEquals(['approved', 18.0, '2027-06-21', '2027-07-08'], [$paid['status'], $paid['chargeable_days'], $paid['from_date'], $paid['to_date']]);
        $this->assertEquals(['approved_lwp', 7.0, '2027-07-09', '2027-07-15', 'Trip (unpaid part)'], [$unpaid['status'], $unpaid['chargeable_days'], $unpaid['from_date'], $unpaid['to_date'], $unpaid['comment']]);
        $this->assertSame([self::NEEL, 1, 6, 'Ravi Shah'], [(int) $unpaid['user_id'], (int) $unpaid['leave_type_id'], (int) $unpaid['department_id'], $unpaid['approved_by']], 'a clone: same person, type, department and approver');
        $this->assertSame([
            ['leave_id' => $first, 'policy_version_id' => $v->id, 'paid_hundredths' => 300, 'lop_hundredths' => 0],
            ['leave_id' => $second, 'policy_version_id' => $v->id, 'paid_hundredths' => 1800, 'lop_hundredths' => 0],
            ['leave_id' => (int) $rows[2]->id, 'policy_version_id' => $v->id, 'paid_hundredths' => 0, 'lop_hundredths' => 700],
        ], $this->stamps());

        // the balance: 21 - 3 - 18 = 0, the 7 unpaid days are in the unpaid bucket, and the calendar tells paid from unpaid
        $this->atToday('2027-07-31');
        $balances = collect((new LeaveAnalyticsService())->balancesForEmployee(self::T, 2027, self::NEEL)['leave_types'])->keyBy('leave_type');
        $this->assertSame([21.0, 21.0, 0.0], [$balances['Casual Leave']['total'], $balances['Casual Leave']['used'], $balances['Casual Leave']['remaining']]);
        $this->assertSame(7.0, $balances['Leave Without Pay']['used']);
        $calendar = $this->calendar(self::NEEL, '2027-06-01', '2027-07-31');
        $this->assertCount(28, $calendar);
        $this->assertSame(['Casual Leave', 'Casual Leave', 'Casual Leave (unpaid)', 'Casual Leave (unpaid)'], [$calendar['2027-06-21'], $calendar['2027-07-08'], $calendar['2027-07-09'], $calendar['2027-07-15']]);
        $this->assertArrayNotHasKey('2027-07-16', $calendar);
    }

    public function test_on_a_rejected_request_is_unchanged_and_an_approver_may_make_a_whole_request_unpaid(): void
    {
        $v = $this->engine();
        [, $body] = $this->apply(self::NEEL);
        $rejected = $body['data']['id'];
        [$code] = $this->decide(self::RAVI, $rejected, 'rejected');
        $this->assertSame(200, $code);
        $this->assertSame('rejected', $this->leaveRow($rejected)['status']);
        $this->assertSame([], $this->stamps(), 'a rejection is not a payment: no stamp');
        $this->assertSame(1, DB::table('hrms_emp_leaves')->where('user_id', self::NEEL)->count());
        $this->assertSame([21.0, 0.0, 0.0], $this->engineRow(self::NEEL, self::CASUAL, '2027-06-30'));

        [, $body] = $this->apply(self::NEEL, ['from_date' => '2027-06-21', 'to_date' => '2027-06-23']);
        $unpaid = $body['data']['id'];
        [$code] = $this->decide(self::RAVI, $unpaid, 'approved_lwp');
        $this->assertSame(200, $code);
        $this->assertEquals(['approved_lwp', 3.0, '2027-06-21', '2027-06-23'], [$this->leaveRow($unpaid)['status'], $this->leaveRow($unpaid)['chargeable_days'], $this->leaveRow($unpaid)['from_date'], $this->leaveRow($unpaid)['to_date']]);
        $this->assertSame([['leave_id' => $unpaid, 'policy_version_id' => $v->id, 'paid_hundredths' => 0, 'lop_hundredths' => 300]], $this->stamps());
        $this->assertSame([21.0, 0.0, 0.0], $this->engineRow(self::NEEL, self::CASUAL, '2027-06-30'), 'unpaid leave takes nothing from the balance');
    }

    public function test_on_a_leave_type_that_is_unpaid_is_unpaid_whatever_the_balance(): void
    {
        $this->scenarioPolicy('2027-04-01', [self::SICK => $this->rules(['paid' => false, 'amount' => 0])]);
        $this->engineOn();
        $this->atToday();
        [$code, $body] = $this->apply(self::NEEL, ['leave_type_id' => self::SICK]);
        $this->assertSame(201, $code, 'an unpaid leave type is never blocked');
        $id = $body['data']['id'];

        $this->decide(self::RAVI, $id, 'approved');

        $this->assertSame('approved_lwp', $this->leaveRow($id)['status']);
        $this->assertSame([0, 300], [$this->stamps()[0]['paid_hundredths'], $this->stamps()[0]['lop_hundredths']]);
        $this->assertSame(1, DB::table('hrms_emp_leaves')->where('user_id', self::NEEL)->count());
    }

    public function test_on_an_approval_the_policy_no_longer_allows_is_refused_in_words_and_the_request_stays_pending(): void
    {
        $this->savePolicy([self::CASUAL => $this->rules(['amount' => 5])]);   // block
        $this->engineOn();
        $this->atToday();
        [, $body] = $this->apply(self::NEEL, ['to_date' => '2027-06-16']);   // 3 of 5 days
        $id = $body['data']['id'];
        $this->leave(self::T, self::NEEL, self::CASUAL, '2027-06-01', '2027-06-03', 3.0, 'approved');   // 3 days taken since: 5 - 3 = 2 left, 3 asked

        [$code, $body] = $this->decide(self::RAVI, $id, 'approved');

        $this->assertSame(422, $code);
        $this->assertSame('This request cannot be approved: it is for 3 days but the balance is now 2 days. This leave cannot go below zero. Reject it, or ask for it to be applied for again.', $body['message']);
        $this->assertSame('pending', $this->leaveRow($id)['status']);
        $this->assertSame([], $this->stamps());

        // the write underneath refuses it too (two approvers at once cannot get round the check)
        $this->assertSame(0, $this->applyDecision([$id], 'approved', self::RAVI));
        $this->assertSame('pending', $this->leaveRow($id)['status']);
    }

    public function test_scenario_e_two_simultaneous_decisions_on_one_request_the_second_changes_nothing(): void
    {
        $v = $this->engine();
        [, $body] = $this->apply(self::NEEL, ['from_date' => '2027-06-21', 'to_date' => '2027-07-15']);   // 25 days: the first decision cuts it in two
        $id = $body['data']['id'];
        $this->leave(self::T, self::NEEL, self::CASUAL, '2027-06-14', '2027-06-16', 3.0, 'approved');   // 18 left

        $this->assertSame(1, $this->applyDecision([$id], 'approved', self::RAVI));
        $rows = DB::table('hrms_emp_leaves')->where('user_id', self::NEEL)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $stamps = $this->stamps();

        $this->assertSame(0, $this->applyDecision([$id], 'approved', self::RAVI), 'the same decision again');
        $this->assertSame(0, $this->applyDecision([$id], 'approved_lwp', self::RAVI), 'and a different one');
        $this->assertSame(0, $this->applyDecision([$id], 'rejected', self::RAVI));

        $this->assertEquals($rows, DB::table('hrms_emp_leaves')->where('user_id', self::NEEL)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), 'not one row changed, none was added');
        $this->assertSame($stamps, $this->stamps());
        $this->assertSame(3, count($rows), 'the 3-day leave, the paid part and ONE unpaid part');
        $this->assertSame($v->id, $stamps[0]['policy_version_id']);
    }

    public function test_requests_decided_together_are_paid_one_after_the_other(): void
    {
        $this->savePolicy([self::CASUAL => $this->rules(['amount' => 5, 'runs_out' => 'unpaid_extra'])]);
        $this->engineOn();
        $this->atToday();
        [, $one] = $this->apply(self::NEEL, ['from_date' => '2027-06-14', 'to_date' => '2027-06-16']);   // 3 days
        [, $two] = $this->apply(self::NEEL, ['from_date' => '2027-06-21', 'to_date' => '2027-06-24']);   // 4 days
        $a = $one['data']['id'];
        $b = $two['data']['id'];

        $this->assertSame(2, $this->applyDecision([$a, $b], 'approved', self::RAVI));

        // the first takes 3 of the 5; the second finds 2 left: two days paid (21 and 22 June), two unpaid (23 and 24 June)
        $this->assertEquals(['approved', 3.0], [$this->leaveRow($a)['status'], $this->leaveRow($a)['chargeable_days']]);
        $this->assertEquals(['approved', 2.0, '2027-06-21', '2027-06-22'], [$this->leaveRow($b)['status'], $this->leaveRow($b)['chargeable_days'], $this->leaveRow($b)['from_date'], $this->leaveRow($b)['to_date']]);
        $unpaid = DB::table('hrms_emp_leaves')->where('user_id', self::NEEL)->where('status', 'approved_lwp')->first();
        $this->assertEquals([2.0, '2027-06-23', '2027-06-24'], [$unpaid->chargeable_days, $unpaid->from_date, $unpaid->to_date]);
        $this->assertSame([300, 200, 0], array_slice(array_column($this->stamps(), 'paid_hundredths'), 0, 3));
        $this->assertSame([0, 0, 200], array_slice(array_column($this->stamps(), 'lop_hundredths'), 0, 3));
    }

    // ═══ scenario F and G ═════════════════════════════════════════════════════════════════════════════════════════════════════════

    public function test_scenario_f_a_policy_changed_from_21_to_24_next_month_leaves_what_is_done_exactly_as_it_was(): void
    {
        $v1 = $this->engine();
        [, $body] = $this->apply(self::NEEL);
        $id = $body['data']['id'];
        $this->decide(self::RAVI, $id, 'approved');

        $rowBefore = DB::table('hrms_emp_leaves')->where('id', $id)->first();
        $stampsBefore = $this->stamps();
        $past = [$this->engineRow(self::NEEL, self::CASUAL, '2027-04-30'), $this->engineRow(self::NEEL, self::CASUAL, '2027-06-30')];
        $this->assertSame([[21.0, 0.0, 0.0], [18.0, 3.0, 0.0]], $past);

        $v2 = $this->scenarioPolicy('2027-07-01', [self::CASUAL => $this->rules(['amount' => 24, 'runs_out' => 'unpaid_extra'])]);

        $this->assertSame($past, [$this->engineRow(self::NEEL, self::CASUAL, '2027-04-30'), $this->engineRow(self::NEEL, self::CASUAL, '2027-06-30')], 'the balance of past months is what it was');
        $this->assertSame([18.0, 3.0, 0.0], $this->engineRow(self::NEEL, self::CASUAL, '2027-07-31'), 'the yearly grant of 1 April is not made again');
        $this->assertEquals($rowBefore, DB::table('hrms_emp_leaves')->where('id', $id)->first(), 'the approved request is identical');
        $this->assertSame($stampsBefore, $this->stamps());
        $this->assertSame($v1->id, $this->stamps()[0]['policy_version_id'], 'it was decided under the first policy and says so');
        $this->assertSame([24.0, 0.0, 0.0], $this->engineRow(self::NEEL, self::CASUAL, '2028-04-01'), 'the next leave year is granted 24');
        $this->assertSame($v2->id, (new LeaveRequestEngine())->ruleFor(self::T, self::NEEL, self::CASUAL, '2027-07-15')['version_id'], 'a request for July is judged by the new policy');
        $this->assertSame($v1->id, (new LeaveRequestEngine())->ruleFor(self::T, self::NEEL, self::CASUAL, '2027-06-30')['version_id']);
    }

    public function test_scenario_g_one_organisation_on_and_another_not_the_other_keeps_the_old_numbers_and_the_old_year(): void
    {
        $this->savePolicy([self::CASUAL => $this->rules(['amount' => 21, 'runs_out' => 'unpaid_extra'])], '2027-01-01', 'organisation', '', self::T, 1);   // a calendar leave year
        $this->engineOn(self::T, '2027-01-01');
        $this->atToday();

        // organisation 10 has the engine and a January leave year: Casual 21 from 1 January
        $this->assertSame([21.0, 0.0, 0.0], $this->engineRow(self::NEEL, self::CASUAL, '2027-06-10'));
        $this->assertSame(['2027-01-01', '2027-12-31'], (new LeaveAnalyticsService())->leaveYearBounds(2027, self::T));

        // organisation 11 has the old allocation (department 7: Casual 9, Earned 18) and an April leave year
        $esha = collect((new LeaveAnalyticsService())->balancesForEmployee(self::T2, 2027, self::ESHA)['leave_types'])->keyBy('leave_type');
        $this->assertSame([9.0, 0.0, 9.0], [$esha['Casual Leave']['total'], $esha['Casual Leave']['used'], $esha['Casual Leave']['remaining']]);
        $this->assertSame([18.0, 0.0, 18.0], [$esha['Earned Leave']['total'], $esha['Earned Leave']['used'], $esha['Earned Leave']['remaining']]);
        $this->assertSame(['2027-04-01', '2028-03-31'], (new LeaveAnalyticsService())->leaveYearBounds(2027, self::T2));

        // and each is applied for by its own rules: ten days is too many for Esha, three are fine; Neel is judged by the policy
        [$code, $body] = $this->apply(self::ESHA, ['leave_type_id' => 4, 'to_date' => '2027-06-23']);
        $this->assertSame([422, 'That is 10 day(s) of Casual Leave and you have 9 remaining.'], [$code, $body['message']]);
        [$code] = $this->apply(self::ESHA, ['leave_type_id' => 4]);
        $this->assertSame(201, $code);
        [$code] = $this->apply(self::NEEL, ['to_date' => '2027-06-23']);
        $this->assertSame(201, $code, 'ten days against 21');
        $this->assertSame([], $this->stamps(self::T2));

        // approving Esha's request changes nothing but its status; approving Neel's stamps it
        $esha = DB::table('hrms_emp_leaves')->where('user_id', self::ESHA)->value('id');
        $neel = DB::table('hrms_emp_leaves')->where('user_id', self::NEEL)->value('id');
        $this->decide(self::RAJ, $esha, 'approved');
        $this->decide(self::RAVI, $neel, 'approved');
        $this->assertSame([], $this->stamps(self::T2));
        $this->assertSame([1000, 0], [(int) DB::table('g2g_ms_leave_stamp')->where('leave_id', $neel)->value('paid_hundredths'), (int) DB::table('g2g_ms_leave_stamp')->where('leave_id', $neel)->value('lop_hundredths')], 'ten days, all paid');
    }
}
