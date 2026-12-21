<?php

namespace Tests\Feature\Payroll;

use App\Services\Payroll\LeaveCountingPolicy;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `PayrollController::getTotalDays` and the corrected leave counting behind `tenant_setting.payroll.leave_count_from` (Master Setup, Track 2, 21 Dec 2026).
 *
 * THE RULE THESE TESTS HOLD IN PLACE: with no setting, the numbers are the ones today's code produces, for every kind of leave row. The "today" numbers below were worked out by hand
 * from the code as it stood before this change, FIRST, and are written as literals. The corrected numbers come after, one test per rule:
 *
 *   (a) a withdrawn (soft-deleted) leave is not leave          (b) a pending leave is not paid leave          (c) a rejected / sent-back leave no longer takes away a holiday or weekly off
 *
 * The calendar and the arithmetic are written out in `BuildsPayrollDaysWorld`. In short, August 2026 with no leave rows is 20 punch days + 1 holiday + 5 weekly offs = 26 payable days.
 * What the numbers do NOT cover: the MariaDB-only "second Saturday late" query (stubbed to 0), and the real payslip PDF (the payslip-style tests call `getTotalDays` with exactly the
 * request shape `monthlyPayrollPdf` builds).
 */
class GetTotalDaysLeaveCountingTest extends TestCase
{
    use BuildsPayrollDaysWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPayrollDaysWorld();
    }

    protected function tearDown(): void
    {
        LeaveCountingPolicy::flush();
        parent::tearDown();
    }

    // ─── the baseline: no leave rows ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_august_with_no_leave_is_26_payable_days(): void
    {
        $this->seedAugust();

        $result = $this->august();

        // 20 punches + 1 holiday + 5 Sundays, nothing taken off.
        $this->assertEquals(26, $result['total']);
        $this->assertEquals(['att_+' => 20, 'holidays_+' => 1, 'weekoff_+' => 5, 'tot_leave_+' => 0, 'sandwich_-' => 0, 'lwp_-' => 0, 'sat_late-' => 0], $result['parts']);
    }

    // ─── TODAY'S NUMBERS: no setting, a month with pending, withdrawn, rejected and sent-back leave ───────────────────────────────

    /**
     * Five rows for employee 10 in August 2026, worked out by hand against the code as it was:
     *
     *   approved   11-12 (no punches)                 +2 leave days
     *   pending    13    (no punches)                 +1 leave day   (pending is paid)
     *   pending, WITHDRAWN 25-26 (no punches)         +2 leave days  (a soft-deleted row is read)
     *   rejected   19 (the holiday)                   no leave day, but the holiday count 1 -> 0
     *   sent_back  16 (a Sunday)                      no leave day, but the weekly-off count 5 -> 4
     *
     * 20 punches + holiday 0 + weekly off 4 + leave (2 + 1 + 2 = 5) - sandwich 0 = 29.
     */
    private function mixedAugust(): void
    {
        $this->seedAugust();
        $this->leaveRow('approved', '2026-08-11', '2026-08-12');
        $this->leaveRow('pending', '2026-08-13');
        $this->leaveRow('pending', '2026-08-25', '2026-08-26', [], true);
        $this->leaveRow('rejected', '2026-08-19');
        $this->leaveRow('sent_back', '2026-08-16');
    }

    public function test_with_no_setting_a_month_with_pending_withdrawn_and_rejected_leave_gives_exactly_todays_numbers(): void
    {
        $this->mixedAugust();

        $result = $this->august();

        $this->assertEquals(29, $result['total']);
        $this->assertEquals(['att_+' => 20, 'holidays_+' => 0, 'weekoff_+' => 4, 'tot_leave_+' => 5, 'sandwich_-' => 0, 'lwp_-' => 0, 'sat_late-' => 0], $result['parts']);
    }

    public function test_with_no_setting_each_kind_of_row_does_what_it_always_did(): void
    {
        $this->seedAugust();

        // a withdrawn pending leave and a withdrawn approved one are both still counted: 2 + 1 = 3 leave days
        $this->leaveRow('pending', '2026-08-25', '2026-08-26', [], true);
        $this->leaveRow('approved', '2026-08-11', null, [], true);
        $this->assertEquals(29, $this->august()['total']);
        $this->assertEquals(3, $this->august()['parts']['tot_leave_+']);

        DB::table('hrms_emp_leaves')->delete();

        // a pending leave is paid leave
        $this->leaveRow('pending', '2026-08-11', '2026-08-12');
        $this->assertEquals(28, $this->august()['total']);

        DB::table('hrms_emp_leaves')->delete();

        // a rejected leave on the holiday takes the holiday away (and adds nothing back)
        $this->leaveRow('rejected', '2026-08-19');
        $this->assertEquals(25, $this->august()['total']);
        $this->assertEquals(0, $this->august()['parts']['holidays_+']);

        DB::table('hrms_emp_leaves')->delete();

        // a sent-back leave on a Sunday takes the weekly off away
        $this->leaveRow('sent_back', '2026-08-16');
        $this->assertEquals(25, $this->august()['total']);
        $this->assertEquals(4, $this->august()['parts']['weekoff_+']);
    }

    // ─── THE CORRECTED COUNTING: setting = the month ─────────────────────────────────────────────────────────────────────────────

    public function test_with_the_setting_on_the_month_withdrawn_leave_stops_counting(): void
    {
        $this->seedAugust();
        $this->leaveRow('pending', '2026-08-25', '2026-08-26', [], true);   // today: 2 leave days
        $this->leaveRow('approved', '2026-08-11', null, [], true);          // today: 1 leave day, even though it is approved: it was withdrawn
        $this->assertEquals(29, $this->august()['total']);

        $this->leaveCountFrom('2026-08');

        $result = $this->august();
        $this->assertEquals(0, $result['parts']['tot_leave_+']);
        $this->assertEquals(26, $result['total']);
    }

    public function test_with_the_setting_on_the_month_pending_leave_stops_being_paid(): void
    {
        $this->seedAugust();
        $this->leaveRow('pending', '2026-08-11', '2026-08-12');   // today: 2 leave days
        $this->assertEquals(28, $this->august()['total']);

        $this->leaveCountFrom('2026-08');

        $result = $this->august();
        $this->assertEquals(0, $result['parts']['tot_leave_+']);
        $this->assertEquals(26, $result['total']);
    }

    public function test_with_the_setting_on_the_month_an_approved_leave_is_counted_as_before(): void
    {
        $this->seedAugust();
        $this->leaveRow('approved', '2026-08-11', '2026-08-12');

        $this->assertEquals(28, $this->august()['total']);
        $this->leaveCountFrom('2026-08');
        $this->assertEquals(28, $this->august()['total']);
        $this->assertEquals(2, $this->august()['parts']['tot_leave_+']);
    }

    public function test_with_the_setting_on_the_month_a_rejected_leave_on_the_holiday_stops_cutting_the_holiday(): void
    {
        $this->seedAugust();
        $this->leaveRow('rejected', '2026-08-19');
        $this->assertEquals(25, $this->august()['total']);   // today: holiday 1 -> 0

        $this->leaveCountFrom('2026-08');

        $result = $this->august();
        $this->assertEquals(1, $result['parts']['holidays_+']);
        $this->assertEquals(26, $result['total']);
    }

    public function test_with_the_setting_on_the_month_a_sent_back_leave_on_a_sunday_stops_cutting_the_weekly_off(): void
    {
        $this->seedAugust();
        $this->leaveRow('sent_back', '2026-08-16');
        $this->assertEquals(25, $this->august()['total']);   // today: weekly off 5 -> 4

        $this->leaveCountFrom('2026-08');

        $result = $this->august();
        $this->assertEquals(5, $result['parts']['weekoff_+']);
        $this->assertEquals(26, $result['total']);
    }

    public function test_the_whole_mixed_month_with_the_setting_on_the_month(): void
    {
        $this->mixedAugust();
        $this->assertEquals(29, $this->august()['total']);

        $this->leaveCountFrom('2026-08');

        // 20 punches + holiday 1 + weekly off 5 + leave 2 (only the approved 11-12) - sandwich 0 = 28
        $result = $this->august();
        $this->assertEquals(28, $result['total']);
        $this->assertEquals(['att_+' => 20, 'holidays_+' => 1, 'weekoff_+' => 5, 'tot_leave_+' => 2, 'sandwich_-' => 0, 'lwp_-' => 0, 'sat_late-' => 0], $result['parts']);

        // monthlyPayrollCreate hands getTotalDays Carbon dates rather than strings; the decision is the same
        $this->assertEquals(28, $this->days(Carbon::parse('2026-08-01'), Carbon::parse('2026-08-31'))['total']);
    }

    /**
     * A PENDING leave is inert in a corrected month (the owner's rule, decided 21 Dec 2026): it is not paid leave, and it does not cost the holiday or weekly off it overlaps either.
     * Today (no setting) the same row is net zero (holiday 1 -> 0, leave 0 -> 1), which is what this pins for the unconfigured month.
     */
    public function test_a_pending_leave_on_the_holiday_is_inert_once_the_corrected_counting_applies(): void
    {
        $this->seedAugust();
        $this->leaveRow('pending', '2026-08-19');
        $this->assertEquals(26, $this->august()['total']);   // today: holiday 1 -> 0 and leave 0 -> 1, net zero

        $this->leaveCountFrom('2026-08');

        $result = $this->august();
        $this->assertEquals(1, $result['parts']['holidays_+'], 'the holiday is still paid: a request nobody approved does not cut it');
        $this->assertEquals(0, $result['parts']['tot_leave_+'], 'and the pending day is not paid leave');
        $this->assertEquals(26, $result['total'], 'the same month with no leave request at all');
    }

    public function test_approved_lwp_is_handled_the_same_with_and_without_the_setting(): void
    {
        $this->seedAugust();
        $this->leaveRow('approved_lwp', '2026-08-05');   // a punch day: loss of pay 1
        $this->leaveRow('approved_lwp', '2026-08-19');   // the holiday: holiday 1 -> 0, no loss of pay (no punch that day)

        // 20 punches + holiday 0 + weekly off 5 + leave 0 - lwp 1 = 24
        $today = $this->august();
        $this->assertEquals(24, $today['total']);
        $this->assertEquals(['att_+' => 20, 'holidays_+' => 0, 'weekoff_+' => 5, 'tot_leave_+' => 0, 'sandwich_-' => 0, 'lwp_-' => 1, 'sat_late-' => 0], $today['parts']);

        $this->leaveCountFrom('2026-08');

        $this->assertEquals($today, $this->august());
    }

    // ─── EARLIER MONTHS DO NOT MOVE ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_with_the_setting_on_the_next_month_the_earlier_month_is_unchanged(): void
    {
        $this->mixedAugust();
        $this->leaveCountFrom('2026-09');

        $result = $this->august();

        $this->assertEquals(29, $result['total']);
        $this->assertEquals(['att_+' => 20, 'holidays_+' => 0, 'weekoff_+' => 4, 'tot_leave_+' => 5, 'sandwich_-' => 0, 'lwp_-' => 0, 'sat_late-' => 0], $result['parts']);
        $this->assertEquals(29, $this->days(Carbon::parse('2026-08-01'), Carbon::parse('2026-08-31'))['total']);
    }

    public function test_the_setting_month_itself_and_later_months_use_the_corrected_counting(): void
    {
        // September 2026: Tuesday 1st, Sundays 6, 13, 20, 27, no punches, no holiday. One approved leave on Monday 7th that was withdrawn.
        // Today: weekly off 4 + leave 1 - sandwich 4 (each Sunday has two unpunched neighbours) = 1. Corrected: the withdrawn row is not read, nothing is left, so 0.
        $this->leaveRow('approved', '2026-09-07', null, [], true);

        $this->assertEquals(1, $this->days('2026-09-01', '2026-09-30')['total']);

        $this->leaveCountFrom('2026-09');
        $this->assertEquals(0, $this->days('2026-09-01', '2026-09-30')['total']);

        $this->leaveCountFrom('2026-10');
        $this->assertEquals(1, $this->days('2026-09-01', '2026-09-30')['total']);
    }

    // ─── THE PAYSLIP: loss of pay is recomputed live from getTotalDays (monthlyPayrollPdf, the `leave_without_pay` line) ──────────

    public function test_a_payslip_for_a_month_before_the_start_month_prints_the_same_loss_of_pay_it_always_did(): void
    {
        $this->mixedAugust();
        // July 2026: no punches, a withdrawn approved leave on Monday 6th. Today: weekly off 4 + leave 1 - sandwich 4 = 1 payable day, so loss of pay 31 - 1 = 30.
        $this->leaveRow('approved', '2026-07-06', null, [], true);

        $this->assertEquals(30, $this->payslipLossOfPay('Jul', '2026'));
        $this->assertEquals(2, $this->payslipLossOfPay('Aug', '2026'));   // 31 - 29

        $this->leaveCountFrom('2026-08');

        // July is before the start month: byte for byte the same. August is on it: the corrected 28 payable days, so 3 days of loss of pay.
        $this->assertEquals(30, $this->payslipLossOfPay('Jul', '2026'));
        $this->assertEquals(3, $this->payslipLossOfPay('Aug', '2026'));

        // and with the start month still ahead, August is unchanged too
        $this->leaveCountFrom('2026-09');
        $this->assertEquals(2, $this->payslipLossOfPay('Aug', '2026'));
    }

    // ─── THE HARDENED LEAVE QUERY ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_employee_id_is_a_value_not_sql(): void
    {
        $this->seedAugust();
        $this->leaveRow('approved', '2026-08-11', '2026-08-12');

        // The leave query used to splice `emp_id` into the SQL text: `and hel.user_id = "10" OR "1"="1"` matched every leave of every employee.
        $result = $this->days('2026-08-01', '2026-08-31', self::T, '10" OR "1"="1');

        $this->assertEquals(0, $result['parts']['tot_leave_+']);
        $this->assertEquals(0, $result['total']);
    }

    public function test_an_employee_of_another_organisation_has_no_leave_counted_for_this_one(): void
    {
        $this->leaveRow('approved', '2026-08-11', '2026-08-12', ['sub_institute_id' => self::OTHER, 'user_id' => self::FOREIGN]);

        // asked as organisation 3 (which is what GET /getTotalDays does for an administrator of organisation 3): nothing of employee 20's leave is read
        $asOrgThree = $this->days('2026-08-01', '2026-08-31', self::T, self::FOREIGN);
        $this->assertEquals(0, $asOrgThree['parts']['tot_leave_+']);
        $this->assertEquals(0, $asOrgThree['total']);

        // asked as their own organisation, the same rows count as always
        $asOrgFour = $this->days('2026-08-01', '2026-08-31', self::OTHER, self::FOREIGN);
        $this->assertEquals(2, $asOrgFour['parts']['tot_leave_+']);
    }

    public function test_a_leave_row_stamped_with_another_organisation_or_none_still_counts_for_its_owner(): void
    {
        // F-136: on the live database a leave row can carry another organisation's id than its owner's, and the column is nullable. Payroll has always counted such rows through
        // `user_id`; a predicate on the row's own stamp would have dropped them, which is a change to what somebody is paid. The check is on the EMPLOYEE's organisation instead.
        $this->seedAugust();
        $this->leaveRow('approved', '2026-08-11', '2026-08-12', ['sub_institute_id' => 99]);
        $this->leaveRow('approved', '2026-08-13', null, ['sub_institute_id' => null]);

        $result = $this->august();

        $this->assertEquals(3, $result['parts']['tot_leave_+']);
        $this->assertEquals(29, $result['total']);
    }

    public function test_a_cancelled_leave_is_never_read_and_the_window_is_the_month(): void
    {
        $this->seedAugust();
        $this->leaveRow('cancelled', '2026-08-11', '2026-08-12');
        // a leave in September does not count towards August
        $this->leaveRow('approved', '2026-09-01', '2026-09-02');

        $this->assertEquals(26, $this->august()['total']);
        $this->leaveCountFrom('2026-08');
        $this->assertEquals(26, $this->august()['total']);
    }
}
