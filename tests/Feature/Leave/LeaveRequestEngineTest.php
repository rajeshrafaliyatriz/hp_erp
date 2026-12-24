<?php

namespace Tests\Feature\Leave;

use App\Services\Leave\Policy\LeaveRequestEngine;
use App\Services\Leave\Policy\LeaveStamps;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The class the real apply and approve code asks when the engine is on (Master Setup, Track 1c): the person's rules, the balance WITHOUT a request's own reservation, the verdict on an application,
 * how a request is paid at approval, and the cut of a partly paid request into a paid and an unpaid part.
 *
 * Organisation 10 (T), 2027-06-10, the leave year April to March; no weekly-off or holiday rows unless a test makes them (every day then weighs 1). Hand-worked numbers are in the comments.
 */
class LeaveRequestEngineTest extends TestCase
{
    use BuildsEnginePatchWorld;

    private LeaveRequestEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPatchWorld();
        $this->atToday();
        $this->leaveType(self::T, 1, 'Casual Leave', 'LTY001', 1);
        $this->leaveType(self::T, 2, 'Earned Leave', 'LTY009', 2);
        $this->leaveType(self::T, 3, 'Sick Leave', 'LTY002', 3);
        $this->person(self::T, self::ASHA, 'Asha', 'Rao', 5, '2024-01-15');
        $this->person(self::T, self::BALA, 'Bala', 'Iyer', 5, '2025-06-01');
        $this->person(self::T2, self::ESHA, 'Esha', 'Nair', 7, '2024-01-01');
        $this->engine = new LeaveRequestEngine();
    }

    protected function tearDown(): void
    {
        $this->tearDownPatchWorld();
        parent::tearDown();
    }

    // ── the arithmetic of the cut ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_cut_pays_the_first_days_whole_and_leaves_the_rest_unpaid(): void
    {
        $five = ['2027-07-05' => 100, '2027-07-06' => 100, '2027-07-07' => 100, '2027-07-08' => 100, '2027-07-09' => 100];

        $this->assertSame(['paid_dates' => ['2027-07-05', '2027-07-06', '2027-07-07'], 'lop_dates' => ['2027-07-08', '2027-07-09'], 'paid' => 300], LeaveRequestEngine::cut($five, 300));
        $this->assertSame(['paid_dates' => [], 'lop_dates' => array_keys($five), 'paid' => 0], LeaveRequestEngine::cut($five, 0));
        $this->assertSame(['paid_dates' => array_keys($five), 'lop_dates' => [], 'paid' => 500], LeaveRequestEngine::cut($five, 500));
        $this->assertSame(['paid_dates' => array_keys($five), 'lop_dates' => [], 'paid' => 500], LeaveRequestEngine::cut($five, 9999), 'more paid than days: every day is paid');
        $this->assertSame(['paid_dates' => [], 'lop_dates' => [], 'paid' => 0], LeaveRequestEngine::cut([], 300));
    }

    public function test_a_half_day_is_never_split_it_goes_to_the_paid_side_only_when_the_paid_amount_covers_it(): void
    {
        // Friday 1, half-Saturday 0.5, Monday 1 (Sunday is a weekly off and not in the list)
        $days = ['2027-07-09' => 100, '2027-07-10' => 50, '2027-07-12' => 100];

        // 1.5 paid covers Friday and Saturday exactly
        $this->assertSame(['paid_dates' => ['2027-07-09', '2027-07-10'], 'lop_dates' => ['2027-07-12'], 'paid' => 150], LeaveRequestEngine::cut($days, 150));
        // 1.25 covers Friday only: a quarter of Saturday is not Saturday
        $this->assertSame(['paid_dates' => ['2027-07-09'], 'lop_dates' => ['2027-07-10', '2027-07-12'], 'paid' => 100], LeaveRequestEngine::cut($days, 125));
        // 0.25 covers nothing
        $this->assertSame(['paid_dates' => [], 'lop_dates' => ['2027-07-09', '2027-07-10', '2027-07-12'], 'paid' => 0], LeaveRequestEngine::cut($days, 25));
    }

    public function test_an_unpaid_day_is_never_followed_by_a_paid_one(): void
    {
        // Paid 150 covers day 1 (100) but not day 2 (100): day 3 (50) would fit in what is left, yet it comes after an unpaid day, so it is unpaid too.
        $this->assertSame(
            ['paid_dates' => ['2027-07-05'], 'lop_dates' => ['2027-07-06', '2027-07-07'], 'paid' => 100],
            LeaveRequestEngine::cut(['2027-07-05' => 100, '2027-07-06' => 100, '2027-07-07' => 50], 150),
        );
    }

    public function test_days_are_written_the_way_the_policy_screens_write_them(): void
    {
        $this->assertSame(['0 days', '0.5 days', '1 day', '2.5 days', '3 days', '21 days'], array_map(LeaveRequestEngine::days(...), [0, 50, 100, 250, 300, 2100]));
    }

    // ── the person's rules ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_rules_are_the_ones_of_the_policy_in_force_for_the_person_on_the_day_asked(): void
    {
        $v1 = $this->savePolicy([1 => $this->rules(['amount' => 21, 'runs_out' => 'unpaid_extra']), 2 => $this->rules(['arrives' => 'monthly', 'amount' => 2, 'unused' => 'keep_adding', 'max_balance' => 24])], '2027-04-01');
        $v2 = $this->savePolicy([1 => $this->rules(['amount' => 24, 'runs_out' => 'unpaid_extra'])], '2027-07-01');

        $june = $this->engine->ruleFor(self::T, self::ASHA, 1, '2027-06-14');
        $this->assertSame($v1->id, $june['version_id']);
        $this->assertSame([2100, 'yearly', 'unpaid_extra'], [$june['policy']->amountHundredths, $june['policy']->arrives, $june['policy']->runsOut]);
        $this->assertSame(21.0, $june['rules']['amount']);

        $july = $this->engine->ruleFor(self::T, self::ASHA, 1, '2027-07-01');
        $this->assertSame($v2->id, $july['version_id'], 'the policy changed on 1 July applies from 1 July');
        $this->assertSame(2400, $july['policy']->amountHundredths);

        $this->assertNull($this->engine->ruleFor(self::T, self::ASHA, 2, '2027-07-01'), 'the second policy has no rule for Earned Leave');
        $this->assertNull($this->engine->ruleFor(self::T, self::ASHA, 3, '2027-06-14'), 'Sick Leave has no rule in any policy');
        $this->assertNull($this->engine->ruleFor(self::T, self::ASHA, 1, '2027-03-31'), 'before the policy there is none');
        $this->assertNull($this->engine->ruleFor(self::T2, self::ESHA, 4, '2027-06-14'), 'another organisation has no policy');
    }

    // ── the balance without the request itself ───────────────────────────────────────────────────────────────────────────────────

    public function test_the_balance_without_the_request_gives_its_days_back_and_puts_its_status_back(): void
    {
        $this->engineOn();
        $this->savePolicy([1 => $this->rules(['amount' => 21, 'runs_out' => 'unpaid_extra'])]);
        $pending = $this->leave(self::T, self::ASHA, 1, '2027-06-14', '2027-06-16', 3.0, 'pending');
        $approved = $this->leave(self::T, self::ASHA, 1, '2027-06-01', '2027-06-02', 2.0, 'approved');
        $rejected = $this->leave(self::T, self::ASHA, 1, '2027-06-03', '2027-06-04', 9.0, 'rejected');

        // 21 - 3 (pending) - 2 (approved) as of 14 June
        $this->assertSame(1600, $this->engine->balanceWithout(self::T, self::ASHA, 1, '2027-06-14', null));
        $this->assertSame(1900, $this->engine->balanceWithout(self::T, self::ASHA, 1, '2027-06-14', $pending), 'the request itself is not counted against itself');
        $this->assertSame(1800, $this->engine->balanceWithout(self::T, self::ASHA, 1, '2027-06-14', $approved), 'an approved request is given back the same way');
        $this->assertSame(1600, $this->engine->balanceWithout(self::T, self::ASHA, 1, '2027-06-14', $rejected), 'a rejected request was never counted');

        $this->assertSame(['pending', 'approved', 'rejected'], [DB::table('hrms_emp_leaves')->where('id', $pending)->value('status'), DB::table('hrms_emp_leaves')->where('id', $approved)->value('status'), DB::table('hrms_emp_leaves')->where('id', $rejected)->value('status')], 'every status is exactly as it was');
        $this->assertNull($this->engine->balanceWithout(self::T, self::ASHA, 3, '2027-06-14', null), 'a leave type the policy has no rule for has no engine number');
    }

    // ── the verdict on an application ────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_leave_type_without_a_rule_is_not_judged_by_the_engine(): void
    {
        $this->engineOn();
        $this->savePolicy([1 => $this->rules()]);

        $this->assertNull($this->engine->checkApplication(self::T, self::ASHA, 3, '2027-06-14', '2027-06-14', 100, false));
    }

    public function test_an_application_that_fits_is_allowed_and_one_that_does_not_is_refused_in_words(): void
    {
        $this->engineOn();
        $this->savePolicy([1 => $this->rules(['amount' => 5]), 2 => $this->rules(['amount' => 5, 'runs_out' => 'allow_negative', 'negative_limit' => 2]), 3 => $this->rules(['amount' => 5, 'runs_out' => 'unpaid_extra'])]);

        $this->assertSame(['refusal' => null], $this->engine->checkApplication(self::T, self::ASHA, 1, '2027-06-14', '2027-06-18', 500, false), 'block: 5 days with 5 left');

        $blocked = $this->engine->checkApplication(self::T, self::ASHA, 1, '2027-06-14', '2027-06-19', 600, false)['refusal'];
        $this->assertSame('You have 5 days left. This leave cannot go below zero.', $blocked['message']);
        $this->assertSame(['leave_type_id' => ['You have 5 days left. This leave cannot go below zero.']], $blocked['errors']);
        $this->assertSame(['remaining' => 5.0, 'requested' => 6.0], $blocked['balance']);

        $this->assertSame(['refusal' => null], $this->engine->checkApplication(self::T, self::ASHA, 2, '2027-06-14', '2027-06-20', 700, false), 'allow_negative: 5 + 2 = 7 days is the most');
        $this->assertSame(
            'You have 5 days left. This leave can go at most 2 days below zero.',
            $this->engine->checkApplication(self::T, self::ASHA, 2, '2027-06-14', '2027-06-21', 800, false)['refusal']['message'],
        );

        $this->assertSame(['refusal' => null], $this->engine->checkApplication(self::T, self::ASHA, 3, '2027-06-14', '2027-06-30', 1700, false), 'unpaid_extra: any length is allowed, the unpaid part is cut at approval');
    }

    public function test_the_rules_of_the_application_are_refused_with_their_sentences(): void
    {
        $this->engineOn();
        $this->savePolicy([1 => $this->rules(['amount' => 12, 'min_days' => 2, 'max_days' => 5, 'notice_days' => 3, 'half_day' => false, 'backdate_days' => 0])]);

        // today is Thursday 10 June: one day ahead is too short a notice and too short a leave
        $r = $this->engine->checkApplication(self::T, self::ASHA, 1, '2027-06-11', '2027-06-11', 100, false)['refusal'];
        $this->assertSame(['Each application for this leave must be for at least 2 days.', 'This leave must be applied for at least 3 days ahead.'], $r['errors']['from_date']);
        $this->assertSame('Each application for this leave must be for at least 2 days. This leave must be applied for at least 3 days ahead.', $r['message']);

        $this->assertSame(['Each application for this leave can be for at most 5 days.'], $this->engine->checkApplication(self::T, self::ASHA, 1, '2027-06-14', '2027-06-20', 700, false)['refusal']['errors']['from_date']);
        $this->assertSame(['Half days are not allowed for this leave.'], $this->engine->checkApplication(self::T, self::ASHA, 1, '2027-06-14', '2027-06-14', 200, true)['refusal']['errors']['from_date']);
        $this->assertSame(['This leave cannot be applied for a day that has already passed.'], $this->engine->checkApplication(self::T, self::ASHA, 1, '2027-06-08', '2027-06-09', 200, false)['refusal']['errors']['from_date']);
        $this->assertSame(['refusal' => null], $this->engine->checkApplication(self::T, self::ASHA, 1, '2027-06-13', '2027-06-15', 300, false), 'exactly the notice is enough');
    }

    public function test_re_applying_for_the_same_start_date_does_not_count_the_old_application_against_the_new_one(): void
    {
        $this->engineOn();
        $this->savePolicy([1 => $this->rules(['amount' => 5])]);
        $old = $this->leave(self::T, self::ASHA, 1, '2027-06-14', '2027-06-18', 5.0, 'pending');

        $this->assertNotNull($this->engine->checkApplication(self::T, self::ASHA, 1, '2027-06-14', '2027-06-18', 500, false)['refusal'], 'counted against itself it would be refused');
        $this->assertSame(['refusal' => null], $this->engine->checkApplication(self::T, self::ASHA, 1, '2027-06-14', '2027-06-18', 500, false, $old));
    }

    // ── how a request is paid at approval ────────────────────────────────────────────────────────────────────────────────────────

    public function test_approval_pays_what_the_balance_covers_and_the_rest_is_unpaid(): void
    {
        $this->engineOn();
        $v = $this->savePolicy([1 => $this->rules(['amount' => 21, 'runs_out' => 'unpaid_extra'])]);
        $this->leave(self::T, self::ASHA, 1, '2027-06-14', '2027-06-16', 3.0, 'approved');   // 18 left
        $id = $this->leave(self::T, self::ASHA, 1, '2027-06-21', '2027-07-15', 25.0, 'pending');   // 25 calendar days

        $plan = $this->engine->planApproval(self::T, DB::table('hrms_emp_leaves')->where('id', $id)->first(), 'approved');

        $this->assertSame(['version_id' => $v->id, 'request' => 2500, 'paid' => 1800, 'lop' => 700, 'blocked' => false, 'balance' => 1800, 'status' => 'approved', 'message' => null], $plan);
        $this->assertSame('pending', DB::table('hrms_emp_leaves')->where('id', $id)->value('status'), 'planning writes nothing');
    }

    public function test_an_approver_may_make_the_whole_request_unpaid(): void
    {
        $this->engineOn();
        $v = $this->savePolicy([1 => $this->rules(['amount' => 21])]);
        $id = $this->leave(self::T, self::ASHA, 1, '2027-06-14', '2027-06-16', 3.0, 'pending');

        $plan = $this->engine->planApproval(self::T, DB::table('hrms_emp_leaves')->where('id', $id)->first(), 'approved_lwp');

        $this->assertSame(['version_id' => $v->id, 'request' => 300, 'paid' => 0, 'lop' => 300, 'blocked' => false, 'balance' => 0, 'status' => 'approved_lwp', 'message' => null], $plan);
    }

    public function test_an_unpaid_leave_type_is_wholly_unpaid_and_never_blocked(): void
    {
        $this->engineOn();
        $this->savePolicy([1 => $this->rules(['paid' => false, 'amount' => 0])]);
        $id = $this->leave(self::T, self::ASHA, 1, '2027-06-14', '2027-06-16', 3.0, 'pending');

        $plan = $this->engine->planApproval(self::T, DB::table('hrms_emp_leaves')->where('id', $id)->first(), 'approved');

        $this->assertSame([0, 300, false, 'approved_lwp'], [$plan['paid'], $plan['lop'], $plan['blocked'], $plan['status']]);
    }

    public function test_an_approval_the_policy_no_longer_allows_is_blocked_with_a_sentence(): void
    {
        $this->engineOn();
        $this->savePolicy([1 => $this->rules(['amount' => 5])]);
        $id = $this->leave(self::T, self::ASHA, 1, '2027-06-14', '2027-06-16', 3.0, 'pending');
        $this->leave(self::T, self::ASHA, 1, '2027-06-01', '2027-06-03', 3.0, 'approved');   // days taken since it was applied for: 5 - 3 = 2 left, 3 asked

        $plan = $this->engine->planApproval(self::T, DB::table('hrms_emp_leaves')->where('id', $id)->first(), 'approved');

        $this->assertTrue($plan['blocked']);
        $this->assertSame([0, 0], [$plan['paid'], $plan['lop']]);
        $this->assertSame('This request cannot be approved: it is for 3 days but the balance is now 2 days. This leave cannot go below zero. Reject it, or ask for it to be applied for again.', $plan['message']);
    }

    public function test_a_leave_type_without_a_rule_is_approved_the_old_way(): void
    {
        $this->engineOn();
        $this->savePolicy([1 => $this->rules()]);
        $id = $this->leave(self::T, self::ASHA, 3, '2027-06-14', '2027-06-16', 3.0, 'pending');

        $this->assertNull($this->engine->planApproval(self::T, DB::table('hrms_emp_leaves')->where('id', $id)->first(), 'approved'));
    }

    // ── writing the result ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_settling_a_fully_paid_request_stamps_it_and_changes_nothing_else(): void
    {
        $this->engineOn();
        $v = $this->savePolicy([1 => $this->rules(['amount' => 21])]);
        $id = $this->leave(self::T, self::ASHA, 1, '2027-06-14', '2027-06-16', 3.0, 'approved');
        $before = $this->leaveRow($id);

        $rows = $this->engine->settle(self::T, $id, ['version_id' => $v->id, 'request' => 300, 'paid' => 300, 'lop' => 0, 'status' => 'approved']);

        $this->assertSame([$id], $rows);
        $this->assertSame($before, $this->leaveRow($id));
        $this->assertSame([['leave_id' => $id, 'policy_version_id' => $v->id, 'paid_hundredths' => 300, 'lop_hundredths' => 0]], $this->stamps());
    }

    public function test_settling_a_partly_paid_request_cuts_it_in_two_with_real_dates_and_stamps_both(): void
    {
        $this->engineOn();
        $v = $this->savePolicy([1 => $this->rules(['amount' => 21, 'runs_out' => 'unpaid_extra'])]);
        $id = $this->leave(self::T, self::ASHA, 1, '2027-06-21', '2027-07-15', 25.0, 'approved');
        DB::table('hrms_emp_leaves')->where('id', $id)->update(['department_id' => 5, 'comment' => 'Family wedding', 'approved_by' => 'Ravi Shah', 'created_by' => 1]);

        $rows = $this->engine->settle(self::T, $id, ['version_id' => $v->id, 'request' => 2500, 'paid' => 1800, 'lop' => 700, 'status' => 'approved']);

        // 18 paid days: 21 to 30 June (10) and 1 to 8 July (8). The unpaid part is 9 to 15 July (7 days).
        $this->assertCount(2, $rows);
        $paid = $this->leaveRow($rows[0]);
        $unpaid = $this->leaveRow($rows[1]);
        $this->assertSame(['2027-06-21', '2027-07-08', 18.0, 'approved'], [$paid['from_date'], $paid['to_date'], (float) $paid['chargeable_days'], $paid['status']]);
        $this->assertSame(['2027-07-09', '2027-07-15', 7.0, 'approved_lwp'], [$unpaid['from_date'], $unpaid['to_date'], (float) $unpaid['chargeable_days'], $unpaid['status']]);
        $this->assertSame([self::ASHA, 1, 5, 'Ravi Shah', '1'], [(int) $unpaid['user_id'], (int) $unpaid['leave_type_id'], (int) $unpaid['department_id'], $unpaid['approved_by'], $unpaid['day_type']], 'a clone of the request: same person, leave type, department, approver');
        $this->assertSame('Family wedding', $paid['comment']);
        $this->assertSame('Family wedding (unpaid part)', $unpaid['comment']);
        $this->assertSame(
            [['leave_id' => $id, 'policy_version_id' => $v->id, 'paid_hundredths' => 1800, 'lop_hundredths' => 0], ['leave_id' => $rows[1], 'policy_version_id' => $v->id, 'paid_hundredths' => 0, 'lop_hundredths' => 700]],
            $this->stamps(),
        );
    }

    public function test_the_cut_follows_the_weekly_offs_and_the_half_day_of_the_calendar_and_a_half_day_is_never_split(): void
    {
        // Saturday is a half day and Sunday a weekly off: Friday 9 July 1 + Saturday 0.5 + Sunday 0 + Monday 12 July 1 = 2.5
        DB::table('hrms_weekdays')->insert([['sub_institute_id' => self::T, 'day' => 'Saturday', 'day_type' => 'half'], ['sub_institute_id' => self::T, 'day' => 'Sunday', 'day_type' => 'weekend']]);
        $this->engineOn();
        $v = $this->savePolicy([1 => $this->rules(['amount' => 21, 'runs_out' => 'unpaid_extra'])]);

        // 1.5 paid: Friday and Saturday are paid, the next chargeable day (Monday) starts the unpaid part, Sunday belongs to neither
        $a = $this->leave(self::T, self::ASHA, 1, '2027-07-09', '2027-07-12', 2.5, 'approved');
        $rows = $this->engine->settle(self::T, $a, ['version_id' => $v->id, 'request' => 250, 'paid' => 150, 'lop' => 100, 'status' => 'approved']);
        $this->assertSame(['2027-07-09', '2027-07-10', 1.5], [$this->leaveRow($rows[0])['from_date'], $this->leaveRow($rows[0])['to_date'], (float) $this->leaveRow($rows[0])['chargeable_days']]);
        $this->assertSame(['2027-07-12', '2027-07-12', 1.0, 'approved_lwp'], [$this->leaveRow($rows[1])['from_date'], $this->leaveRow($rows[1])['to_date'], (float) $this->leaveRow($rows[1])['chargeable_days'], $this->leaveRow($rows[1])['status']]);

        // 1.25 paid: Friday is paid, Saturday (0.5) is not covered by the remaining 0.25 so it is unpaid with Monday; chargeable 1.0 + 1.5
        $b = $this->leave(self::T, self::BALA, 1, '2027-07-09', '2027-07-12', 2.5, 'approved');
        $rows = $this->engine->settle(self::T, $b, ['version_id' => $v->id, 'request' => 250, 'paid' => 125, 'lop' => 125, 'status' => 'approved']);
        $this->assertSame(['2027-07-09', '2027-07-09', 1.0], [$this->leaveRow($rows[0])['from_date'], $this->leaveRow($rows[0])['to_date'], (float) $this->leaveRow($rows[0])['chargeable_days']]);
        $this->assertSame(['2027-07-10', '2027-07-12', 1.5], [$this->leaveRow($rows[1])['from_date'], $this->leaveRow($rows[1])['to_date'], (float) $this->leaveRow($rows[1])['chargeable_days']]);
        $this->assertEqualsWithDelta(2.5, (float) $this->leaveRow($rows[0])['chargeable_days'] + (float) $this->leaveRow($rows[1])['chargeable_days'], 0.001, 'paid + unpaid is the whole request');
        $this->assertSame([['leave_id' => $b, 'policy_version_id' => $v->id, 'paid_hundredths' => 100, 'lop_hundredths' => 0]], array_values(array_filter($this->stamps(), fn ($s) => $s['leave_id'] === $b)));
    }

    public function test_a_request_with_nothing_paid_is_one_unpaid_row_and_one_stamp(): void
    {
        $this->engineOn();
        $v = $this->savePolicy([1 => $this->rules()]);
        $id = $this->leave(self::T, self::ASHA, 1, '2027-06-14', '2027-06-16', 3.0, 'approved_lwp');

        $rows = $this->engine->settle(self::T, $id, ['version_id' => $v->id, 'request' => 300, 'paid' => 0, 'lop' => 300, 'status' => 'approved_lwp']);

        $this->assertSame([$id], $rows);
        $this->assertSame(1, DB::table('hrms_emp_leaves')->count());
        $this->assertSame([['leave_id' => $id, 'policy_version_id' => $v->id, 'paid_hundredths' => 0, 'lop_hundredths' => 300]], $this->stamps());
    }

    public function test_when_not_one_whole_day_is_covered_the_whole_request_is_unpaid(): void
    {
        // a half-day request (0.5) with a quarter day paid: the day cannot be split
        $this->engineOn();
        $v = $this->savePolicy([1 => $this->rules(['amount' => 0.25, 'runs_out' => 'unpaid_extra', 'half_day' => true])]);
        $id = $this->leave(self::T, self::ASHA, 1, '2027-06-14', '2027-06-14', 0.5, 'approved');
        DB::table('hrms_emp_leaves')->where('id', $id)->update(['day_type' => '0.5']);

        $rows = $this->engine->settle(self::T, $id, ['version_id' => $v->id, 'request' => 50, 'paid' => 25, 'lop' => 25, 'status' => 'approved']);

        $this->assertSame([$id], $rows);
        $this->assertSame(['approved_lwp', 0.5], [DB::table('hrms_emp_leaves')->where('id', $id)->value('status'), (float) DB::table('hrms_emp_leaves')->where('id', $id)->value('chargeable_days')]);
        $this->assertSame([['leave_id' => $id, 'policy_version_id' => $v->id, 'paid_hundredths' => 0, 'lop_hundredths' => 50]], $this->stamps());
    }

    public function test_settling_twice_stamps_once(): void
    {
        $this->engineOn();
        $v = $this->savePolicy([1 => $this->rules(['amount' => 21])]);
        $id = $this->leave(self::T, self::ASHA, 1, '2027-06-14', '2027-06-16', 3.0, 'approved');
        $plan = ['version_id' => $v->id, 'request' => 300, 'paid' => 300, 'lop' => 0, 'status' => 'approved'];

        $this->engine->settle(self::T, $id, $plan);
        $this->engine->settle(self::T, $id, ['paid' => 0, 'lop' => 300] + $plan);

        $this->assertSame([['leave_id' => $id, 'policy_version_id' => $v->id, 'paid_hundredths' => 300, 'lop_hundredths' => 0]], $this->stamps(), 'the first stamp is the stamp');
    }
}
