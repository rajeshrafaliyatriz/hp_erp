<?php

namespace Tests\Feature\Payroll;

use App\Http\Controllers\Payroll\PayrollController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `PayrollController::deleteMonthlyPayrolls` and the month lock (S2 / F, 30 Dec 2026).
 *
 * Saving a month asks `PayrollMonthLock` and refuses a locked month (F-129); the delete path did not, so the payslips of a locked month could be removed by anybody the route
 * lets in. "A locked month never changes" has to hold for the delete too. The lock is read the way the save reads it: the canonical month spelling, and for January to
 * March the payroll year is the calendar year + 1.
 */
final class DeleteMonthlyPayrollsLockTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('payroll_month_locks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('month', 20);
            $t->integer('year');
            $t->timestamp('locked_at')->nullable();
            $t->unsignedBigInteger('locked_by')->nullable();
            $t->timestamp('reopened_at')->nullable();
            $t->unsignedBigInteger('reopened_by')->nullable();
            $t->string('reopen_reason')->nullable();
            $t->timestamps();
        });
        Schema::create('employee_monthly_salary_data', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('employee_id');
            $t->string('month', 20);
            $t->integer('year');
            $t->decimal('total_day', 10, 2)->nullable();
        });
        Schema::create('document_library', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('owner_id')->nullable();
            $t->string('document_type')->nullable();
            $t->string('title')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('tbluser', function (Blueprint $t) {
            $t->id();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
        });

        session(['sub_institute_id' => 3]);
        DB::table('employee_monthly_salary_data')->insert(['id' => 5, 'sub_institute_id' => 3, 'employee_id' => 11, 'month' => 'Aug', 'year' => 2026, 'total_day' => 31]);
    }

    private function deleteMonth(string $month, int $year = 2026): array
    {
        return (new PayrollController())->deleteMonthlyPayrolls(new Request(['year' => $year, 'deleteId' => ['5###11']]), $month);
    }

    public function test_a_locked_month_cannot_be_deleted_and_nothing_is_removed(): void
    {
        DB::table('payroll_month_locks')->insert(['sub_institute_id' => 3, 'month' => 'Aug', 'year' => 2026, 'locked_at' => '2026-09-01 10:00:00']);

        $answer = $this->deleteMonth('Aug');

        $this->assertSame('0', $answer['status']);
        $this->assertStringContainsString('Aug 2026 is locked', $answer['message']);
        $this->assertSame(1, DB::table('employee_monthly_salary_data')->where('id', 5)->count(), 'the saved payroll row is still there');
    }

    public function test_a_lowercase_month_is_read_as_the_same_month_the_lock_was_filed_under(): void
    {
        DB::table('payroll_month_locks')->insert(['sub_institute_id' => 3, 'month' => 'Aug', 'year' => 2026, 'locked_at' => '2026-09-01 10:00:00']);

        $this->assertSame('0', $this->deleteMonth('august')['status']);
        $this->assertSame(1, DB::table('employee_monthly_salary_data')->count());
    }

    public function test_a_month_that_is_not_locked_is_deleted_as_before(): void
    {
        $answer = $this->deleteMonth('Aug');

        $this->assertSame('1', $answer['status']);
        $this->assertSame(0, DB::table('employee_monthly_salary_data')->count());
    }

    public function test_a_month_that_was_reopened_after_its_lock_can_be_deleted(): void
    {
        DB::table('payroll_month_locks')->insert(['sub_institute_id' => 3, 'month' => 'Aug', 'year' => 2026, 'locked_at' => '2026-09-01 10:00:00', 'reopened_at' => '2026-09-05 10:00:00', 'reopen_reason' => 'wrong pay head']);

        $this->assertSame('1', $this->deleteMonth('Aug')['status']);
    }

    public function test_another_organisations_lock_does_not_block_this_organisation(): void
    {
        DB::table('payroll_month_locks')->insert(['sub_institute_id' => 4, 'month' => 'Aug', 'year' => 2026, 'locked_at' => '2026-09-01 10:00:00']);

        $this->assertSame('1', $this->deleteMonth('Aug')['status']);
    }

    public function test_january_to_march_use_the_next_calendar_year_as_the_payroll_year(): void
    {
        DB::table('payroll_month_locks')->insert(['sub_institute_id' => 3, 'month' => 'Feb', 'year' => 2027, 'locked_at' => '2027-03-01 10:00:00']);
        DB::table('employee_monthly_salary_data')->insert(['id' => 6, 'sub_institute_id' => 3, 'employee_id' => 11, 'month' => 'Feb', 'year' => 2027, 'total_day' => 28]);

        $answer = (new PayrollController())->deleteMonthlyPayrolls(new Request(['year' => 2026, 'deleteId' => ['6###11']]), 'Feb');

        $this->assertSame('0', $answer['status'], 'February of payroll year 2026 is filed under 2027, where the lock is');
        $this->assertStringContainsString('Feb 2027 is locked', $answer['message']);
    }
}
