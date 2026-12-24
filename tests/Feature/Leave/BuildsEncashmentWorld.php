<?php

namespace Tests\Feature\Leave;

use App\Domain\MasterSetup\Version;
use App\Services\Payroll\PayrollMonthLock;
use App\Support\RoleKey;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The world the encashment tests run in (Master Setup, Track 5B, 22 Dec 2026): `BuildsEnginePatchWorld`'s leave world (organisation 10 = T with the leave engine, organisation 11 = T2), the audit
 * tables, the REAL tables of the requests and of the payroll month locks, hand-built copies of the payroll tables (without their foreign keys) and the leave roles and profiles the real
 * routes ask about.
 *
 *   Today is Tuesday 15 December 2026, 09:00 in Kolkata. The leave year is April to March; the policy of organisation 10 starts on 1 April 2026 and the engine with it, so everybody who joined
 *   before then has the whole of every yearly grant on 15 December and has used nothing: Casual 21, Earned 21 (Sick 7).
 *
 *   leave policy    Casual   yearly 21, days can be cashed in, keep 5, no limit at a time
 *                   Earned   yearly 21, days can be cashed in, keep 5, at most 10 at a time
 *                   Sick     yearly 7,  days cannot be cashed in           (Study Leave, 6, has no rule at all)
 *   people (T)      RAVI 6 Ravi Shah, Sales (5), employee          NEEL 8 Neel Joshi, Operations (6), employee
 *                   HARI 20 Hari Rao, Sales, HR manager (approves, whole organisation)
 *                   DEEP 22 Deep Vyas, Operations, Department head (approves, own department)
 *   people (T2)     ESHA 5 Esha Nair, employee            ADMIN2 30 Zed Admin, administrator (approves, whole organisation)
 *   payroll (T)     BASIC (head 1, a fixed amount): Ravi 30,000 in 2026 and 31,000 in 2027, Neel 31,000 in 2026. No head "Leave encashment" yet.
 *
 * Hand-worked: a day of Ravi's is 30,000 / 31 = 967.74 in December 2026 (31 days), so 5 days = 4,838.71 = 4,839 and 2.5 days = 2,419.35 = 2,419; in January 2027 (31 days, BASIC 31,000) a day is exactly 1,000.
 */
trait BuildsEncashmentWorld
{
    use BuildsEnginePatchWorld;

    protected const DEC = '2026-12-15';

    protected const RAVI = 6;

    protected const NEEL = 8;

    protected const HARI = 20;

    protected const DEEP = 22;

    protected const ADMIN2 = 30;

    protected const STUDY = 6;

    /** The leave policy of organisation 10 as the world saves it. */
    protected ?Version $policyVersion = null;

    protected function buildEncashmentWorld(): void
    {
        $this->buildPatchWorld();
        $this->buildAuditTables();
        $this->atToday(self::DEC);
        RoleKey::flushCache();

        (require base_path('database/migrations/2027_01_22_100400_create_hrms_leave_encashment_table.php'))->up();
        (require base_path('database/migrations/2026_09_05_220000_create_payroll_month_locks_table.php'))->up();

        Schema::create('tbluserprofilemaster', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        Schema::create('hrms_leave_role_permissions', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('role_name')->nullable();
            $t->string('scope')->nullable();
            foreach (['approve_leave', 'view_reports', 'configure_settings', 'bulk_operations', 'escalation_rights', 'user_management', 'status'] as $column) {
                $t->boolean($column)->default(false);
            }
            $t->integer('sort_order')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });

        // payroll, shaped like the real tables (the migrations carry foreign keys to tables this world does not have)
        Schema::create('payroll_types', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->integer('payroll_type')->nullable();
            $t->string('payroll_name', 191)->nullable();
            $t->integer('amount_type')->nullable();
            $t->tinyInteger('status')->nullable();
            $t->integer('sort_order')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('payroll_percentage', 191)->nullable();
            $t->char('day_count', 1)->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('employee_salary_structures', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('employee_id');
            $t->text('employee_salary_data')->nullable();
            $t->integer('year');
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('employee_monthly_salary_data', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->string('month', 20)->nullable();
            $t->integer('year')->nullable();
            $t->decimal('total_day', 6, 2)->nullable();
        });
        $this->payDeductionTable('tinyint');

        // organisations, people, leave types
        foreach ([[1, 'Employee', 'employee', self::T], [2, 'HR Manager', 'hr_manager', self::T], [3, 'Department Head', 'department_head', self::T], [11, 'Employee', 'employee', self::T2], [12, 'Administrator', 'administrator', self::T2]] as [$id, $name, $key, $org]) {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'name' => $name, 'role_key' => $key, 'sub_institute_id' => $org]);
        }
        foreach ([[self::T, 'Employee', 'Self', 0], [self::T, 'HR Manager', 'Organization', 1], [self::T, 'Department Head', 'Department', 1], [self::T2, 'Employee', 'Self', 0], [self::T2, 'Administrator', 'Organization', 1]] as [$org, $role, $scope, $approve]) {
            DB::table('hrms_leave_role_permissions')->insert(['sub_institute_id' => $org, 'role_name' => $role, 'scope' => $scope, 'approve_leave' => $approve, 'status' => 1]);
        }
        foreach ([[5, self::T, 'Sales'], [6, self::T, 'Operations'], [7, self::T2, 'Admin']] as [$id, $org, $name]) {
            DB::table('hrms_departments')->insert(['id' => $id, 'sub_institute_id' => $org, 'department' => $name, 'status' => 1]);
        }
        foreach ([[1, 'Casual Leave', 'LTY001', self::T], [2, 'Earned Leave', 'LTY009', self::T], [3, 'Sick Leave', 'LTY002', self::T], [self::STUDY, 'Study Leave', 'LTY050', self::T], [4, 'Casual Leave', 'LTY001', self::T2], [5, 'Earned Leave', 'LTY009', self::T2]] as [$id, $name, $code, $org]) {
            $this->leaveType($org, $id, $name, $code, $id, 1);
        }
        $this->person(self::T, self::RAVI, 'Ravi', 'Shah', 5, '2023-01-01', ['user_profile_id' => 1, 'employee_no' => 'E006']);
        $this->person(self::T, self::NEEL, 'Neel', 'Joshi', 6, '2023-01-01', ['user_profile_id' => 1, 'employee_no' => 'E008']);
        $this->person(self::T, self::HARI, 'Hari', 'Rao', 5, '2023-01-01', ['user_profile_id' => 2, 'employee_no' => 'E020']);
        $this->person(self::T, self::DEEP, 'Deep', 'Vyas', 6, '2023-01-01', ['user_profile_id' => 3, 'employee_no' => 'E022']);
        $this->person(self::T2, self::ESHA, 'Esha', 'Nair', 7, '2023-01-01', ['user_profile_id' => 11, 'employee_no' => 'X005']);
        $this->person(self::T2, self::ADMIN2, 'Zed', 'Admin', 7, '2023-01-01', ['user_profile_id' => 12, 'employee_no' => 'X030']);

        // the leave policy and the engine (from the first day of the leave year)
        $this->policyVersion = $this->encashmentPolicy();
        $this->engineOn(self::T, '2026-04-01');

        // payroll: BASIC, and each person's salary
        DB::table('payroll_types')->insert(['id' => 1, 'payroll_type' => 1, 'payroll_name' => 'BASIC', 'amount_type' => 1, 'status' => 1, 'sort_order' => 1, 'sub_institute_id' => self::T, 'payroll_percentage' => '0', 'day_count' => '0']);
        $this->salary(self::RAVI, 2026, [1 => 30000]);
        $this->salary(self::RAVI, 2027, [1 => 31000]);
        $this->salary(self::NEEL, 2026, [1 => 31000]);
        $this->salary(self::HARI, 2026, [1 => 62000]);
    }

    protected function tearDownEncashmentWorld(): void
    {
        RoleKey::flushCache();
        $this->tearDownPatchWorld();
    }

    /** @param array<int, array<string, mixed>>|null $types @return Version */
    protected function encashmentPolicy(?array $types = null, string $from = '2026-04-01'): Version
    {
        return $this->savePolicy($types ?? [
            self::CASUAL => $this->rules(['amount' => 21, 'encash' => true, 'encash_keep_days' => 5, 'encash_max_days' => null]),
            self::EARNED => $this->rules(['amount' => 21, 'encash' => true, 'encash_keep_days' => 5, 'encash_max_days' => 10]),
            self::SICK => $this->rules(['amount' => 7]),
        ], $from);
    }

    /** The pay table, with the head-number column declared as it is on the hosts that have it narrow (`tinyint`) or wide (`bigint`). sqlite keeps the declared name, which is what the code reads. */
    protected function payDeductionTable(string $type): void
    {
        Schema::dropIfExists('hrms_emp_payroll_deduction');
        DB::statement('CREATE TABLE hrms_emp_payroll_deduction (id integer primary key autoincrement not null, month varchar(20), year integer, employee_id integer, deduction_type ' . $type . ', deduction_type_id integer, deduction_amount bigint, sub_institute_id integer, created_by integer, updated_by integer, deleted_by integer, created_at datetime, updated_at datetime, deleted_at datetime)');
    }

    /** A person's salary structure of one calendar year: `[pay head id => amount]`. */
    protected function salary(int $person, int $year, array $amounts, int $org = self::T): int
    {
        return (int) DB::table('employee_salary_structures')->insertGetId(['employee_id' => $person, 'employee_salary_data' => json_encode((object) $amounts), 'year' => $year, 'sub_institute_id' => $org]);
    }

    /** The head "Leave encashment" as the code makes it. */
    protected function leaveEncashmentHeads(int $org = self::T): array
    {
        return DB::table('payroll_types')->where('sub_institute_id', $org)->where('payroll_name', 'Leave encashment')->get()->map(fn ($r) => (array) $r)->all();
    }

    protected function lockMonth(string $month, int $year, int $org = self::T): void
    {
        (new PayrollMonthLock())->lock($org, $month, $year, self::HARI);
    }

    /** @return list<array<string, mixed>> the rows of the pay table of an organisation */
    protected function payRows(int $org = self::T): array
    {
        return DB::table('hrms_emp_payroll_deduction')->where('sub_institute_id', $org)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** @return list<array<string, mixed>> the cashed-in days in the ledger (only the facts that matter) */
    protected function cashedInLedger(int $org = self::T): array
    {
        return DB::table('hrms_leave_ledger')->where('sub_institute_id', $org)->where('kind', 'encash')->orderBy('id')->get(['user_id', 'leave_type_id', 'kind', 'effective_on', 'hundredths', 'ref_key', 'policy_version_id', 'created_by'])
            ->map(fn ($r) => (array) $r)->all();
    }

    /** @return array<string, mixed> */
    protected function requestRow(int $id): array
    {
        return (array) DB::table('hrms_leave_encashment')->where('id', $id)->first();
    }

    /** What is written anywhere because of a request: ledger rows, pay rows, heads, structure changes. A refusal must leave all four exactly as they were. */
    protected function moneyState(): array
    {
        return [
            'ledger' => DB::table('hrms_leave_ledger')->where('kind', 'encash')->count(),
            'pay' => DB::table('hrms_emp_payroll_deduction')->get()->map(fn ($r) => (array) $r)->all(),
            'heads' => DB::table('payroll_types')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'structures' => DB::table('employee_salary_structures')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }
}
