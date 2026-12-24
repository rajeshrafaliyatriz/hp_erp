<?php

namespace Tests\Unit\MasterSetup;

use App\Services\Leave\Policy\LeaveEncashment;
use App\Services\Payroll\LeaveEncashmentPayroll;
use App\Services\Payroll\PayrollMonthLock;
use App\Traits\Helpers;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use ReflectionClassConstant;
use Tests\Feature\Leave\BuildsEncashmentWorld;
use Tests\TestCase;

/**
 * THE PAY LINE of a cashed-in leave (`LeaveEncashmentPayroll`), on its own: the payroll month, BASIC, the head, the salary, the pay row. The API tests (`LeaveEncashmentApiTest`) prove the same
 * things end to end; here every edge is pinned. The world is `BuildsEncashmentWorld` (today is 15 December 2026; Ravi's BASIC is 30,000 in 2026 and 31,000 in 2027).
 */
class LeaveEncashmentPayrollTest extends TestCase
{
    use BuildsEncashmentWorld;

    private LeaveEncashmentPayroll $payroll;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEncashmentWorld();
        $this->payroll = new LeaveEncashmentPayroll();
    }

    protected function tearDown(): void
    {
        $this->tearDownEncashmentWorld();
        parent::tearDown();
    }

    private function refusalOf(callable $do): string
    {
        try {
            $do();
        } catch (DomainException $refusal) {
            return $refusal->getMessage();
        }
        $this->fail('a refusal was expected');
    }

    /** A request of the table, as approval leaves it. */
    private function approvedRow(int $user, string $month, int $year, int $amount, string $status = 'approved', int $org = self::T): void
    {
        DB::table('hrms_leave_encashment')->insert([
            'sub_institute_id' => $org, 'user_id' => $user, 'leave_type_id' => self::EARNED, 'hundredths' => 100, 'status' => $status, 'payroll_month' => $month, 'payroll_year' => $year, 'amount' => $amount,
        ]);
    }

    // ═══ the spelling and the arithmetic ═══════════════════════════════════════════════════════════════════════════════════════

    public function test_the_months_are_spelled_exactly_as_payroll_spells_them(): void
    {
        $helpers = new class
        {
            use Helpers;
        };
        $mine = (new ReflectionClassConstant(LeaveEncashmentPayroll::class, 'MONTHS'))->getValue();
        $names = (new ReflectionClassConstant(LeaveEncashmentPayroll::class, 'MONTH_NAMES'))->getValue();

        $payrolls = $helpers::getMonths();
        sort($payrolls);
        $own = $mine;
        sort($own);
        $this->assertSame($payrolls, $own);
        foreach ($mine as $index => $short) {
            $this->assertSame($short, $helpers::canonicalMonth($names[$index]), $names[$index] . ' is filed as ' . $short);
        }
        $this->assertSame('Dec', $helpers::canonicalMonth('December'));
    }

    public function test_a_day_is_basic_over_the_days_of_the_month_worked_by_hand(): void
    {
        // December 2026: 31 days. 30,000 x 5 days / 31 = 4,838.709...  -> 4,839.   (30,000 x 500 + 31 x 50) / (31 x 100) = 15,001,550 / 3,100 = 4,839.19 -> whole part 4,839.
        $this->assertSame(4839, LeaveEncashment::amount(30000, 31, 500));
        $this->assertSame((int) floor(30000 * 5 / 31 + 0.5), LeaveEncashment::amount(30000, 31, 500));
        // 2.5 days = 2,419.35 -> 2,419;   1 day = 967.74 -> 968;   January 2027 at 31,000: 1,000 a day.
        $this->assertSame([2419, 968, 1000, 5000], [LeaveEncashment::amount(30000, 31, 250), LeaveEncashment::amount(30000, 31, 100), LeaveEncashment::amount(31000, 31, 100), LeaveEncashment::amount(31000, 31, 500)]);
    }

    // ═══ the payroll month ═════════════════════════════════════════════════════════════════════════════════════════════════════

    public function test_the_month_is_the_calendar_month_of_the_day_and_the_calendar_year(): void
    {
        $dec = $this->payroll->monthFor(self::T, '2026-12-15');
        $this->assertSame(['month' => 'Dec', 'number' => 12, 'year' => 2026, 'name' => 'December 2026', 'days' => 31, 'moved' => false, 'locked' => false, 'refusal' => null], $dec);

        // January 2027 is January of 2027, not of the financial year 2026 that payroll's own screen sends
        $jan = $this->payroll->monthFor(self::T, '2027-01-20');
        $this->assertSame(['Jan', 2027, 31], [$jan['month'], $jan['year'], $jan['days']]);

        $this->assertSame(28, $this->payroll->monthFor(self::T, '2027-02-10')['days']);
        $this->assertSame(29, $this->payroll->monthFor(self::T, '2028-02-10')['days'], 'a leap year');
        $this->assertSame(30, $this->payroll->monthFor(self::T, '2027-04-30')['days']);
    }

    public function test_a_locked_month_moves_to_the_next_one_across_the_new_year(): void
    {
        $this->lockMonth('Dec', 2026);

        $moved = $this->payroll->monthFor(self::T, '2026-12-15');
        $this->assertSame(['Jan', 2027, 'January 2027', true, false], [$moved['month'], $moved['year'], $moved['name'], $moved['moved'], $moved['locked']]);

        $this->lockMonth('Mar', 2027);
        $this->assertSame(['Apr', 2027, 30], array_values(array_intersect_key($this->payroll->monthFor(self::T, '2027-03-31'), array_flip(['month', 'year', 'days']))));
    }

    public function test_when_both_months_are_locked_the_sentence_names_them(): void
    {
        $this->lockMonth('Dec', 2026);
        $this->lockMonth('Jan', 2027);

        $both = $this->payroll->monthFor(self::T, '2026-12-15');

        $this->assertTrue($both['locked']);
        $this->assertSame('Payroll for December 2026 and January 2027 is locked. Ask payroll to reopen a month.', $both['refusal']);
        $this->assertSame('Payroll for December 2026 and January 2027 is locked. Ask payroll to reopen a month.', $this->refusalOf(fn () => $this->payroll->plan(self::T, self::RAVI, '2026-12-15')));
    }

    public function test_a_reopened_month_and_another_organisations_lock_do_not_count(): void
    {
        $this->lockMonth('Dec', 2026, self::T2);
        $this->assertFalse($this->payroll->monthFor(self::T, '2026-12-15')['moved'], 'the other organisation closed its own December');

        $this->lockMonth('Dec', 2026);
        Carbon::setTestNow(Carbon::now()->addMinute());
        (new PayrollMonthLock())->reopen(self::T, 'Dec', 2026, self::HARI, 'A correction');
        $this->assertFalse($this->payroll->monthFor(self::T, '2026-12-15')['moved'], 'reopened after it was locked');
    }

    public function test_the_lock_is_asked_the_way_payroll_asks_it_when_it_saves_a_month(): void
    {
        // payroll saves January 2027 only after asking about (January, 2027): the calendar year. A lock filed under the financial-year start (January, 2026) is January 2026.
        $this->lockMonth('Jan', 2026);

        $this->assertFalse($this->payroll->monthFor(self::T, '2027-01-20')['moved']);

        $this->lockMonth('Jan', 2027);
        $this->assertSame('Feb', $this->payroll->monthFor(self::T, '2027-01-20')['month']);
    }

    // ═══ BASIC ═════════════════════════════════════════════════════════════════════════════════════════════════════════════════

    public function test_basic_is_read_from_the_salary_of_the_calendar_year(): void
    {
        $basic = $this->payroll->basicFor(self::T, self::RAVI, 2026);
        $this->assertSame([30000, 1, 'Ravi Shah'], [$basic['amount'], $basic['head_id'], $basic['name']]);
        $this->assertSame(31000, $this->payroll->basicFor(self::T, self::RAVI, 2027)['amount']);

        $this->assertSame(['basic' => 30000, 'month_days' => 31, 'per_day' => 967.741935], $this->payroll->estimate(self::T, self::RAVI, $this->payroll->monthFor(self::T, '2026-12-15')));
        $this->assertNull($this->payroll->estimate(self::T, self::DEEP, $this->payroll->monthFor(self::T, '2026-12-15')), 'no salary: no estimate, and no refusal either');
    }

    public function test_basic_is_found_the_way_payroll_finds_it(): void
    {
        // a name in other letters or with spaces is still BASIC; the amount may be stored as text and is rounded to whole units
        DB::table('payroll_types')->where('id', 1)->update(['payroll_name' => ' basic ']);
        DB::table('employee_salary_structures')->where('employee_id', self::RAVI)->where('year', 2026)->update(['employee_salary_data' => '{"1":"30000.6"}']);
        $this->assertSame(30001, $this->payroll->basicFor(self::T, self::RAVI, 2026)['amount']);

        // payroll takes every head with status 1 and never looks at deleted_at, so a deleted BASIC that is still on counts here too
        DB::table('payroll_types')->where('id', 1)->update(['deleted_at' => '2026-01-01 00:00:00']);
        $this->assertSame(30001, $this->payroll->basicFor(self::T, self::RAVI, 2026)['amount']);
    }

    public function test_a_second_head_named_basic_that_is_not_in_the_salary_changes_nothing(): void
    {
        DB::table('payroll_types')->insert(['id' => 2, 'payroll_type' => 1, 'payroll_name' => 'BASIC', 'amount_type' => 2, 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => self::T, 'day_count' => '0']);

        $this->assertSame(30000, $this->payroll->basicFor(self::T, self::RAVI, 2026)['amount'], 'only the BASIC that is in this salary counts');
    }

    public function test_another_organisations_pay_heads_and_salaries_are_never_read(): void
    {
        DB::table('payroll_types')->where('id', 1)->update(['sub_institute_id' => self::T2]);
        $this->assertStringStartsWith('Your payroll has no pay head named BASIC', $this->refusalOf(fn () => $this->payroll->basicFor(self::T, self::RAVI, 2026)));

        DB::table('payroll_types')->where('id', 1)->update(['sub_institute_id' => self::T]);
        DB::table('employee_salary_structures')->where('employee_id', self::RAVI)->where('year', 2026)->delete();
        $this->salary(self::RAVI, 2026, [1 => 999999], self::T2);   // the same person number in the other organisation
        $this->assertSame('Ravi Shah has no salary set up for 2026, so the value of a day cannot be worked out. Ask payroll to set it up.', $this->refusalOf(fn () => $this->payroll->basicFor(self::T, self::RAVI, 2026)));

        $this->assertStringStartsWith('This person has no salary set up for 2026', $this->refusalOf(fn () => $this->payroll->basicFor(self::T, self::ESHA, 2026)), 'a person of another organisation has no name here');
    }

    // ═══ the head, the salary and the pay row ══════════════════════════════════════════════════════════════════════════════════

    public function test_posting_makes_the_head_puts_it_in_the_salary_and_files_the_line(): void
    {
        $this->approvedRow(self::RAVI, 'Dec', 2026, 4839);
        $plan = $this->payroll->plan(self::T, self::RAVI, '2026-12-15');
        $this->assertNull($plan['head_id']);
        $this->assertSame([30000, 1, 'Ravi Shah'], [$plan['basic'], $plan['basic_head_id'], $plan['person']]);

        $result = $this->payroll->post(self::T, self::RAVI, self::HARI, $plan);

        $this->assertSame([true, true, 4839], [$result['created_head'], $result['added_to_salary'], $result['amount']]);
        $this->assertSame('{"1":30000,"' . $result['head_id'] . '":0}', DB::table('employee_salary_structures')->where('employee_id', self::RAVI)->where('year', 2026)->value('employee_salary_data'));
        $this->assertSame([[self::T, self::RAVI, 'Dec', 2026, $result['head_id'], 4839]], array_map(
            fn ($r) => [(int) $r['sub_institute_id'], (int) $r['employee_id'], $r['month'], (int) $r['year'], (int) $r['deduction_type'], (int) $r['deduction_amount']],
            $this->payRows()
        ));

        // again: nothing is made twice
        $again = $this->payroll->post(self::T, self::RAVI, self::HARI, $this->payroll->plan(self::T, self::RAVI, '2026-12-15'));
        $this->assertSame([false, false, 4839, $result['head_id']], [$again['created_head'], $again['added_to_salary'], $again['amount'], $again['head_id']]);
        $this->assertCount(1, $this->leaveEncashmentHeads());
        $this->assertCount(1, $this->payRows());
    }

    public function test_the_pay_row_is_the_sum_of_that_persons_approved_requests_of_that_month_only(): void
    {
        $this->approvedRow(self::RAVI, 'Dec', 2026, 100);
        $this->approvedRow(self::RAVI, 'Dec', 2026, 250);
        $this->approvedRow(self::RAVI, 'Jan', 2027, 999, 'approved');       // another month
        $this->approvedRow(self::RAVI, 'Dec', 2025, 888, 'approved');       // another year
        $this->approvedRow(self::RAVI, 'Dec', 2026, 77, 'pending');         // not approved
        $this->approvedRow(self::RAVI, 'Dec', 2026, 66, 'rejected');
        $this->approvedRow(self::RAVI, 'Dec', 2026, 55, 'cancelled');
        $this->approvedRow(self::NEEL, 'Dec', 2026, 5000);                  // another person
        $this->approvedRow(self::ESHA, 'Dec', 2026, 6000, 'approved', self::T2);   // another organisation

        $first = $this->payroll->post(self::T, self::RAVI, self::HARI, $this->payroll->plan(self::T, self::RAVI, '2026-12-15'));
        $this->assertSame(350, $first['amount']);

        // a request is changed in the table, the row follows: it is recomputed, never added to
        DB::table('hrms_leave_encashment')->where('amount', 250)->update(['amount' => 260]);
        DB::table('hrms_emp_payroll_deduction')->update(['deduction_amount' => 12345]);
        $second = $this->payroll->post(self::T, self::RAVI, self::HARI, $this->payroll->plan(self::T, self::RAVI, '2026-12-15'));
        $this->assertSame(360, $second['amount']);
        $this->assertSame([360], array_map(fn ($r) => (int) $r['deduction_amount'], $this->payRows()));
    }

    public function test_a_head_of_another_organisation_or_a_head_that_is_switched_off_is_not_this_organisations_head(): void
    {
        DB::table('payroll_types')->insert(['id' => 9, 'payroll_type' => 1, 'payroll_name' => 'Leave encashment', 'amount_type' => 1, 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => self::T2, 'day_count' => '1']);
        $this->assertNull($this->payroll->plan(self::T, self::RAVI, '2026-12-15')['head_id'], 'organisation 11 has a head; organisation 10 has none');

        $made = $this->payroll->post(self::T, self::RAVI, self::HARI, $this->payroll->plan(self::T, self::RAVI, '2026-12-15'));
        $this->assertNotSame(9, $made['head_id']);
        $this->assertSame(1, DB::table('payroll_types')->where('sub_institute_id', self::T2)->count(), 'the other organisation keeps just its own');

        DB::table('payroll_types')->where('id', $made['head_id'])->update(['status' => 0]);
        $this->assertStringStartsWith('A pay head named "Leave encashment" already exists but is not set up', $this->refusalOf(fn () => $this->payroll->plan(self::T, self::RAVI, '2026-12-15')));
    }

    public function test_a_head_that_was_deleted_in_payroll_is_not_used_and_a_new_one_is_made(): void
    {
        DB::table('payroll_types')->insert(['id' => 7, 'payroll_type' => 1, 'payroll_name' => 'Leave encashment', 'amount_type' => 1, 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => self::T, 'day_count' => '1', 'deleted_at' => '2026-06-01 00:00:00']);

        $made = $this->payroll->post(self::T, self::RAVI, self::HARI, $this->payroll->plan(self::T, self::RAVI, '2026-12-15'));

        $this->assertTrue($made['created_head']);
        $this->assertNotSame(7, $made['head_id']);
    }

    public function test_the_head_number_must_fit_the_column_that_holds_it_on_this_host(): void
    {
        $head = fn (int $id) => DB::table('payroll_types')->insert(['id' => $id, 'payroll_type' => 1, 'payroll_name' => 'Leave encashment', 'amount_type' => 1, 'status' => 1, 'sort_order' => 2, 'sub_institute_id' => self::T, 'day_count' => '1']);
        $sentence = 'Payroll on this system cannot yet keep a line for the pay head "Leave encashment", because the payroll table is too narrow for the number of that head. Ask your system administrator to widen it.';
        $plan = fn () => $this->payroll->plan(self::T, self::RAVI, '2026-12-15');

        // a TINYINT holds up to 127
        $this->payDeductionTable('tinyint(4)');
        $head(127);
        $this->assertSame(127, $plan()['head_id']);
        DB::table('payroll_types')->where('id', 127)->delete();
        $head(128);
        $this->assertSame($sentence, $this->refusalOf($plan));

        // an unsigned TINYINT up to 255, a SMALLINT up to 32,767, an INT far beyond, a BIGINT (and sqlite's integer) without end
        foreach ([['tinyint unsigned', 255, 256], ['smallint(6)', 32767, 32768], ['int(11)', 2147483647, 2147483648]] as [$type, $largest, $tooBig]) {
            $this->payDeductionTable($type);
            DB::table('payroll_types')->where('payroll_name', 'Leave encashment')->delete();
            $head($largest);
            $this->assertSame($largest, $plan()['head_id'], $type . ' holds ' . $largest);
            DB::table('payroll_types')->where('id', $largest)->delete();
            $head($tooBig);
            $this->assertSame($sentence, $this->refusalOf($plan), $type . ' does not hold ' . $tooBig);
        }

        $this->payDeductionTable('bigint');
        $this->assertSame(2147483648, $plan()['head_id']);
    }

    public function test_a_payslip_already_saved_is_known(): void
    {
        $this->assertFalse($this->payroll->payslipSaved(self::T, self::RAVI, 'Dec', 2026));

        DB::table('employee_monthly_salary_data')->insert(['sub_institute_id' => self::T, 'employee_id' => self::RAVI, 'month' => 'Dec', 'year' => 2026, 'total_day' => 31]);

        $this->assertTrue($this->payroll->payslipSaved(self::T, self::RAVI, 'Dec', 2026));
        $this->assertFalse($this->payroll->payslipSaved(self::T, self::RAVI, 'Jan', 2027));
        $this->assertFalse($this->payroll->payslipSaved(self::T, self::NEEL, 'Dec', 2026));
        $this->assertFalse($this->payroll->payslipSaved(self::T2, self::RAVI, 'Dec', 2026));
    }
}
