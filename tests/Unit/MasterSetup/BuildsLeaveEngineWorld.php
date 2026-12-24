<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\LeavePolicyArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Version;
use App\Services\Leave\Policy\LeaveEngineSwitch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The world the leave engine's database tests run in (in-memory sqlite): the REAL migrations of the three Master Setup tables, and hand-built copies, with the columns the code asks for, of
 * the old leave tables (`tbluser`, `hrms_leave_types`, `hrms_emp_leaves`, `hrms_leave_allocation`) and of `tenant_setting` (with its unique index).
 *
 * `standardWorld()` is the one the hand-worked numbers of the tests are written against. Organisation 10 (T), today is 2027-06-10, the leave year is April to March:
 *
 *   leave types     1 Casual Leave (code LTY001)    2 Earned Leave (code LTY009)    3 Sick Leave (code LTY002, never in the policy)
 *   people          1 Asha Rao (department 5, joined 2024-01-15)      2 Bala Iyer (department 5, joined 2025-06-01)
 *                   3 Chitra Das (department 6, joined 2027-05-20, on probation for ever)      4 Dev Mehta (department 5, NOT active)
 *   old allocation  (year 2027, by department)  department 5: Casual 12, Earned 20, Sick 7;  department 6: Casual 10, Earned 15, Sick 7
 *   leave           L1 Asha Casual approved 3-4 May, 2 days            L2 Asha Earned approved 20-22 Apr, 3 days        L3 Asha Earned PENDING 25 Jun, 1 day
 *                   L4 Asha Casual approved_lwp 16 Jun, 1 day          L5 Bala Earned approved 10-14 May, 5 days        L6 Bala Earned rejected 15-16 Jun, 2 days
 *                   L7 Chitra Casual approved 20-21 Jun, 2 days        L8 Chitra Earned approved 18 Jun, 3 days, DELETED
 *   what the old screens show today (allocation less approved and pending days of the year, `balancesForEmployee`):
 *                   Asha Casual 10, Earned 16      Bala Casual 12, Earned 15      Chitra Casual 8, Earned 15
 *   organisation 11 (T2) has its own leave types 4 and 5, person 5 (Esha Nair) and its own old allocation.
 *
 * The leave policy of the standard tests (`standardPolicy()`): Casual Leave arrives once a year, 12 days, unused days expire; Earned Leave arrives monthly, 2 days, unused days keep adding up
 * to 30, days beyond the balance are unpaid.
 */
trait BuildsLeaveEngineWorld
{
    protected const T = 10;

    protected const T2 = 11;

    protected const TODAY = '2027-06-10';

    protected const ASHA = 1;

    protected const BALA = 2;

    protected const CHITRA = 3;

    protected const DEV = 4;

    protected const ESHA = 5;

    protected const CASUAL = 1;

    protected const EARNED = 2;

    protected const SICK = 3;

    protected PolicyStore $store;

    protected function buildLeaveEngineWorld(): void
    {
        Schema::create('tbluser', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('department_id')->nullable();
            $t->string('joined_date')->nullable();
            $t->string('relieving_date')->nullable();
            $t->date('probation_period_to')->nullable();
            $t->softDeletes();
        });
        Schema::create('hrms_leave_types', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('leave_type', 30)->nullable();
            $t->string('leave_type_id', 20)->nullable();
            $t->integer('sort_order')->nullable();
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->softDeletes();
        });
        Schema::create('hrms_emp_leaves', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->unsignedBigInteger('leave_type_id')->nullable();
            $t->string('day_type', 20)->nullable();
            $t->date('from_date')->nullable();
            $t->date('to_date')->nullable();
            $t->decimal('chargeable_days', 6, 2)->nullable();
            $t->string('status', 20)->nullable();
            $t->softDeletes();
        });
        Schema::create('hrms_leave_allocation', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->unsignedBigInteger('leave_type_id')->nullable();
            $t->integer('year')->nullable();
            $t->decimal('value', 6, 2)->default(0);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('created_by')->nullable();
            $t->unsignedBigInteger('updated_by')->nullable();
            $t->unsignedBigInteger('deleted_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('tenant_setting', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key', 96);
            $t->text('setting_value')->nullable();
            $t->timestamps();
            $t->unique(['sub_institute_id', 'setting_key']);
        });

        foreach (['2027_01_22_100000_create_g2g_ms_policy_version_table', '2027_01_22_100200_create_hrms_leave_ledger_table', '2027_01_22_100300_create_g2g_ms_leave_stamp_table'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }

        $this->store = new PolicyStore();
        LeaveEngineSwitch::flush();
    }

    protected function tearDownLeaveEngineWorld(): void
    {
        LeaveEngineSwitch::flush();
    }

    /** Organisation 10 and 11 exactly as the class comment says (without a policy). */
    protected function standardWorld(): void
    {
        foreach ([
            [1, 'Casual Leave', 'LTY001', 1, 1, self::T], [2, 'Earned Leave', 'LTY009', 2, 1, self::T], [3, 'Sick Leave', 'LTY002', 3, 1, self::T],
            [4, 'Casual Leave', 'LTY001', 1, 1, self::T2], [5, 'Earned Leave', 'LTY009', 2, 1, self::T2],
        ] as [$id, $name, $code, $sort, $status, $org]) {
            $this->leaveType($org, $id, $name, $code, $sort, $status);
        }

        $this->person(self::T, self::ASHA, 'Asha', 'Rao', 5, '2024-01-15');
        $this->person(self::T, self::BALA, 'Bala', 'Iyer', 5, '2025-06-01');
        $this->person(self::T, self::CHITRA, 'Chitra', 'Das', 6, '2027-05-20', ['probation_period_to' => '2099-12-31']);
        $this->person(self::T, self::DEV, 'Dev', 'Mehta', 5, '2023-01-01', ['status' => 0]);
        $this->person(self::T2, self::ESHA, 'Esha', 'Nair', 7, '2024-01-01');

        foreach ([5 => [12, 20, 7], 6 => [10, 15, 7]] as $department => [$casual, $earned, $sick]) {
            $this->departmentGrant(self::T, $department, self::CASUAL, $casual);
            $this->departmentGrant(self::T, $department, self::EARNED, $earned);
            $this->departmentGrant(self::T, $department, self::SICK, $sick);
        }
        $this->departmentGrant(self::T2, 7, 4, 9);
        $this->departmentGrant(self::T2, 7, 5, 18);

        $this->leave(self::T, self::ASHA, self::CASUAL, '2027-05-03', '2027-05-04', 2.0);
        $this->leave(self::T, self::ASHA, self::EARNED, '2027-04-20', '2027-04-22', 3.0);
        $this->leave(self::T, self::ASHA, self::EARNED, '2027-06-25', '2027-06-25', 1.0, 'pending');
        $this->leave(self::T, self::ASHA, self::CASUAL, '2027-06-16', '2027-06-16', 1.0, 'approved_lwp');
        $this->leave(self::T, self::BALA, self::EARNED, '2027-05-10', '2027-05-14', 5.0);
        $this->leave(self::T, self::BALA, self::EARNED, '2027-06-15', '2027-06-16', 2.0, 'rejected');
        $this->leave(self::T, self::CHITRA, self::CASUAL, '2027-06-20', '2027-06-21', 2.0);
        $this->leave(self::T, self::CHITRA, self::EARNED, '2027-06-18', '2027-06-18', 3.0, 'approved', '2027-06-01 00:00:00');
    }

    // ── small makers ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    protected function leaveType(int $org, int $id, string $name, string $code, int $sort = 1, int $status = 1): void
    {
        DB::table('hrms_leave_types')->insert(['id' => $id, 'leave_type' => $name, 'leave_type_id' => $code, 'sort_order' => $sort, 'status' => $status, 'sub_institute_id' => $org]);
    }

    /** @param array<string, mixed> $over */
    protected function person(int $org, int $id, string $first, string $last, ?int $department, ?string $joined, array $over = []): int
    {
        DB::table('tbluser')->insert($over + [
            'id' => $id, 'sub_institute_id' => $org, 'first_name' => $first, 'last_name' => $last, 'status' => 1, 'department_id' => $department, 'joined_date' => $joined,
        ]);

        return $id;
    }

    protected function leave(int $org, int $user, int $type, string $from, string $to, ?float $days, string $status = 'approved', ?string $deletedAt = null): int
    {
        return (int) DB::table('hrms_emp_leaves')->insertGetId([
            'sub_institute_id' => $org, 'user_id' => $user, 'leave_type_id' => $type, 'day_type' => '1', 'from_date' => $from, 'to_date' => $to,
            'chargeable_days' => $days, 'status' => $status, 'deleted_at' => $deletedAt,
        ]);
    }

    protected function departmentGrant(int $org, int $department, int $type, float $value, int $year = 2027): void
    {
        DB::table('hrms_leave_allocation')->insert(['employee_id' => null, 'department_id' => $department, 'leave_type_id' => $type, 'year' => $year, 'value' => $value, 'sub_institute_id' => $org]);
    }

    /** The cleaned rules of one leave type: yearly, 12 days, expire, block, unless overridden. @param array<string, mixed> $over @return array<string, mixed> */
    protected function rules(array $over = []): array
    {
        return $over + ['paid' => true, 'arrives' => 'yearly', 'amount' => 12, 'joiner_proration' => 'none', 'unused' => 'expire', 'runs_out' => 'block'];
    }

    /** @return array<string, array<string, mixed>> the rules of the two standard leave types, to change one: `$types[2]['amount'] = 3` */
    protected function standardRules(): array
    {
        return [
            self::CASUAL => $this->rules(),
            self::EARNED => $this->rules(['arrives' => 'monthly', 'amount' => 2, 'unused' => 'keep_adding', 'max_balance' => 30, 'runs_out' => 'unpaid_extra']),
        ];
    }

    /**
     * Save a policy: the document is cleaned by the area itself (the same code that cleans a real save) and stored from `$from`. `$today` of the store is `$from` so a test may start a
     * version in the past of the real clock.
     *
     * @param  array<int|string, array<string, mixed>>  $types
     */
    protected function savePolicy(array $types, string $from = '2027-04-01', string $scope = 'organisation', string $scopeId = '', int $org = self::T, int $startMonth = 4): Version
    {
        $payload = (new LeavePolicyArea())->normalise($org, ['cycle_start_month' => $startMonth, 'leave_types' => $types]);

        return $this->store->append($org, LeavePolicyArea::KEY, $scope, $scopeId, Version::SET, $payload, $from, $from, 'test', 99);
    }

    protected function standardPolicy(): Version
    {
        return $this->savePolicy($this->standardRules());
    }

    protected function ledgerCount(int $org = self::T): int
    {
        return DB::table('hrms_leave_ledger')->where('sub_institute_id', $org)->count();
    }

    protected function setting(int $org, string $key): ?string
    {
        $value = DB::table('tenant_setting')->where('sub_institute_id', $org)->where('setting_key', $key)->value('setting_value');

        return $value === null ? null : (string) $value;
    }
}
