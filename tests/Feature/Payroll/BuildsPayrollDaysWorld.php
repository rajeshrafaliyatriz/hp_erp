<?php

namespace Tests\Feature\Payroll;

use App\Http\Controllers\Payroll\PayrollController;
use App\Services\Payroll\LeaveCountingPolicy;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The smallest world `PayrollController::getTotalDays` can run in on the in-memory sqlite database: the seven tables it reads, MariaDB's FIND_IN_SET, and a controller whose
 * "second-Saturday late" query (MariaDB date functions) is stubbed to 0.
 *
 * THE CALENDAR THE TESTS DO THEIR ARITHMETIC ON (all of it is written out so a reader can check the numbers by hand):
 *
 *   August 2026: Saturday 1st. Sundays 2, 9, 16, 23, 30 (five weekly offs). Wednesday 19 is a holiday for department 5.
 *   Employee 10 (organisation 3, department 5) has a punch on every day EXCEPT the five Sundays, the holiday (19) and the five "leave-only" days 11, 12, 13, 25, 26.
 *   That is 31 - 5 - 1 - 5 = 20 punch days. Every Sunday and the holiday has a punched neighbour, so the sandwich rule deducts nothing.
 *   With no leave rows at all: 20 punches + 1 holiday + 5 weekly offs = 26 payable days.
 *
 *   July 2026: Wednesday 1st. Sundays 5, 12, 19, 26. No holiday. No punches.
 */
trait BuildsPayrollDaysWorld
{
    protected const T = 3;       // the organisation payroll runs for
    protected const OTHER = 4;   // another organisation
    protected const EMP = 10;    // employee of organisation 3, department 5
    protected const FOREIGN = 20; // employee of organisation 4
    protected const DEPT = 5;

    /** Days of August 2026 on which employee 10 has no punch (five Sundays, the holiday, five leave-only days). */
    protected const AUG_NO_PUNCH = [2, 9, 16, 23, 30, 19, 11, 12, 13, 25, 26];

    protected function buildPayrollDaysWorld(): void
    {
        LeaveCountingPolicy::flush();

        Schema::create('tbluser', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->integer('status')->default(1);
        });
        Schema::create('hrms_holidays', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('holiday_name')->nullable();
            $t->date('from_date')->nullable();
            $t->date('to_date')->nullable();
            $t->string('department')->nullable();
            // as on the real table: the working-days service reads day_type and skips deleted rows
            $t->string('day_type')->default('full');
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('hrms_attendances', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->date('day')->nullable();
        });
        Schema::create('hrms_emp_leaves', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('leave_type_id')->nullable();
            $t->string('day_type', 191)->nullable();
            $t->string('slot', 191)->nullable();
            $t->date('from_date')->nullable();
            $t->date('to_date')->nullable();
            $t->decimal('chargeable_days', 6, 2)->nullable();
            $t->string('comment', 255)->nullable();
            $t->string('hod_comment', 50)->nullable();
            $t->date('hod_comment_date')->nullable();
            $t->string('hr_remarks', 100)->nullable();
            $t->date('hr_remark_date')->nullable();
            $t->string('approved_by', 191)->nullable();
            $t->string('status', 30)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('general_data', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('fieldname')->nullable();
            $t->string('fieldvalue')->nullable();
        });
        Schema::create('tenant_setting', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key', 100);
            $t->text('setting_value')->nullable();
            $t->timestamps();
            $t->unique(['sub_institute_id', 'setting_key']);
        });

        // MariaDB's FIND_IN_SET (position or 0; NULL in, NULL out). getTotalDays asks it of the holiday's department list.
        DB::connection()->getPdo()->sqliteCreateFunction('FIND_IN_SET', function ($needle, $haystack) {
            if ($needle === null || $haystack === null) {
                return null;
            }
            $position = array_search((string) $needle, explode(',', (string) $haystack), true);

            return $position === false ? 0 : $position + 1;
        }, 2);

        DB::table('tbluser')->insert([
            ['id' => self::EMP, 'sub_institute_id' => self::T, 'department_id' => self::DEPT, 'first_name' => 'Ramesh', 'last_name' => 'Test'],
            ['id' => self::FOREIGN, 'sub_institute_id' => self::OTHER, 'department_id' => self::DEPT, 'first_name' => 'Other', 'last_name' => 'Org'],
        ]);
    }

    /** August 2026 as described above, for employee 10 of organisation 3. */
    protected function seedAugust(): void
    {
        DB::table('hrms_holidays')->insert([
            'sub_institute_id' => self::T, 'holiday_name' => 'Fest', 'from_date' => '2026-08-19', 'to_date' => '2026-08-19', 'department' => (string) self::DEPT,
        ]);

        for ($day = 1; $day <= 31; $day++) {
            if (in_array($day, self::AUG_NO_PUNCH, true)) {
                continue;
            }
            DB::table('hrms_attendances')->insert([
                'sub_institute_id' => self::T, 'user_id' => self::EMP, 'day' => sprintf('2026-08-%02d', $day),
            ]);
        }
    }

    /**
     * One leave row. $over may change any column; `deleted` = true soft-deletes it (a withdrawn request).
     *
     * @param array<string, mixed> $over
     */
    protected function leaveRow(string $status, string $from, ?string $to = null, array $over = [], bool $deleted = false): int
    {
        return (int) DB::table('hrms_emp_leaves')->insertGetId($over + [
            'sub_institute_id' => self::T,
            'user_id' => self::EMP,
            'department_id' => self::DEPT,
            'leave_type_id' => 1,
            'day_type' => '1',
            'from_date' => $from,
            'to_date' => $to ?? $from,
            'status' => $status,
            'deleted_at' => $deleted ? '2026-08-01 10:00:00' : null,
        ]);
    }

    /** Switch the corrected counting on for an organisation from a payroll month, the way the activation command stores it. */
    protected function leaveCountFrom(?string $month, int $tenant = self::T): void
    {
        DB::table('tenant_setting')->updateOrInsert(
            ['sub_institute_id' => $tenant, 'setting_key' => LeaveCountingPolicy::KEY],
            ['setting_value' => $month]
        );
        LeaveCountingPolicy::flush();
    }

    /**
     * The controller, with only the second-Saturday-late query (DAYOFWEEK, WEEK, TIME: MariaDB functions) answered 0. Nothing else is replaced: the leave arithmetic under test is the
     * real `getTotalDays`.
     */
    protected function payroll(): PayrollController
    {
        return new class extends PayrollController {
            public function getSaturdayLateCount($from_date, $to_date, $user_id, array $weeklyOffDates = [])
            {
                return 0;
            }
        };
    }

    /**
     * `getTotalDays` for one employee and one month, called the way monthlyPayrollCreate and the payslip PDF call it.
     *
     * @param string|Carbon $from first day of the payroll month
     * @return array{total: float|int, parts: array<string, int|float>}
     */
    protected function days(string|Carbon $from, string|Carbon $to, int $tenant = self::T, int|string $emp = self::EMP, int $department = self::DEPT): array
    {
        $request = new Request([
            'type' => 'API', 'sub_institute_id' => $tenant, 'syear' => 2026,
            'from_date' => $from, 'to_date' => $to, 'department_id' => $department, 'emp_id' => $emp,
        ]);

        $result = $this->payroll()->getTotalDays($request, $tenant);

        return ['total' => $result['totalDays'], 'parts' => json_decode($result['json'], true)];
    }

    /** August 2026 for employee 10 of organisation 3. */
    protected function august(): array
    {
        return $this->days('2026-08-01', '2026-08-31');
    }

    /**
     * The loss of pay a payslip shows for a month: the month's days minus the days payroll counted as payable. Since S2 the payslip PDF reads the days SAVED with it instead of recounting
     * (a saved payslip must not move), so this is what the payslip shows when it was saved from this counting, i.e. what the Monthly Payroll screen offered at save time.
     */
    protected function payslipLossOfPay(string $month, string $year): float
    {
        $start = Carbon::createFromFormat('M Y', $month . ' ' . $year)->startOfMonth()->format('Y-m-d');
        $end = Carbon::createFromFormat('M Y', $month . ' ' . $year)->endOfMonth()->format('Y-m-d');

        $counted = $this->days($start, $end);

        return Carbon::createFromFormat('M Y', $month . ' ' . $year)->daysInMonth - $counted['total'];
    }
}
