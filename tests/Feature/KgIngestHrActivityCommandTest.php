<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * kg:ingest-hr-activity against hrms_emp_leaves (--source=leave) and
 * employee_monthly_salary_data (--source=payroll).
 *
 * Both are old, heavily-FK'd legacy tables (to school_setup, tbluser, hrms_departments).
 * As in KgIngestJobrolePostingsCommandTest, these are built with Schema::create using
 * exactly the live-confirmed columns this command reads (verified via `SHOW COLUMNS FROM
 * hrms_emp_leaves` / `SHOW COLUMNS FROM employee_monthly_salary_data` against the real dev
 * host) and no FK constraints, plus a minimal tbluser stand-in for the employee_id lookup
 * — not the full legacy FK chain, which is irrelevant to this command's mapping logic.
 */
class KgIngestHrActivityCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('hrms_emp_leaves', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('leave_type_id')->nullable();
            $table->string('day_type', 191)->nullable();
            $table->date('from_date')->nullable();
            $table->date('to_date')->nullable();
            $table->decimal('chargeable_days', 6, 2)->nullable();
            $table->string('status', 50)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('employee_monthly_salary_data', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->unsignedBigInteger('employee_id')->nullable();
            $table->string('month', 20)->nullable();
            $table->string('year', 4)->nullable();
            $table->decimal('total_payment', 10, 2)->nullable();
            $table->decimal('total_deduction', 10, 2)->nullable();
            $table->decimal('salary_amount', 10, 2)->nullable();
            $table->decimal('total_day', 10, 2)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('tbluser', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('employee_no', 191)->nullable();
        });
    }

    // ---- --source=leave ----------------------------------------------------------

    public function test_leave_dry_run_maps_a_pending_leave_with_a_resolved_user(): void
    {
        Http::fake();
        Http::preventStrayRequests();

        DB::table('tbluser')->insert(['id' => 61, 'employee_no' => 'EMP-061']);
        $rowId = DB::table('hrms_emp_leaves')->insertGetId([
            'sub_institute_id' => 41,
            'department_id' => 5,
            'user_id' => 61,
            'leave_type_id' => 2,
            'day_type' => 'full',
            'from_date' => '2026-12-01',
            'to_date' => '2026-12-03',
            'chargeable_days' => 3.00,
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $exitCode = Artisan::call('kg:ingest-hr-activity', ['--source' => 'leave', '--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        Http::assertNothingSent();
        $this->assertStringContainsString('"activity_id": "' . $rowId . '"', $output);
        $this->assertStringContainsString('"event": "leave_pending"', $output);
        $this->assertStringContainsString('"entity_type": "Person"', $output);
        $this->assertStringContainsString('"entity_id": "61"', $output);
        $this->assertStringContainsString('"dedup_key": "hrms_emp_leaves:' . $rowId . '"', $output);
        $this->assertStringNotContainsString('entity_name', $output);
        $this->assertStringContainsString('processed=1 succeeded=0 failed=0', $output);
    }

    public function test_leave_with_a_null_status_maps_to_leave_unknown_instead_of_crashing(): void
    {
        Http::fake();
        Http::preventStrayRequests();

        DB::table('hrms_emp_leaves')->insert([
            'sub_institute_id' => 41, 'user_id' => 29, 'status' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('kg:ingest-hr-activity --source=leave --dry-run')
            ->expectsOutputToContain('"event": "leave_unknown"')
            ->assertSuccessful();
    }

    public function test_leave_tenant_filter_only_processes_rows_for_that_sub_institute(): void
    {
        Http::fake();
        Http::preventStrayRequests();

        DB::table('hrms_emp_leaves')->insert([
            ['sub_institute_id' => 1, 'user_id' => 1, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()],
            ['sub_institute_id' => 2, 'user_id' => 2, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->artisan('kg:ingest-hr-activity --source=leave --dry-run --tenant=2')
            ->expectsOutputToContain('processed=1 succeeded=0 failed=0')
            ->assertSuccessful();
    }

    public function test_leave_a_real_run_posts_to_eb_and_a_per_row_failure_does_not_abort_the_batch(): void
    {
        config(['cross_product.jwt_secret' => 'a-shared-secret', 'cross_product.eb_base_url' => 'https://eb.example.test']);
        Http::preventStrayRequests();

        DB::table('hrms_emp_leaves')->insert([
            ['sub_institute_id' => 1, 'user_id' => 1, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()],
            ['sub_institute_id' => 1, 'user_id' => 2, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $calls = 0;
        Http::fake(function () use (&$calls) {
            $calls++;

            return $calls === 1
                ? Http::response(['status' => 'processed'], 200)
                : Http::response(['error' => 'empty_payload'], 422);
        });

        $this->artisan('kg:ingest-hr-activity --source=leave')
            ->expectsOutputToContain('processed=2 succeeded=1 failed=1')
            ->assertSuccessful();

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->url() === 'https://eb.example.test/api/v1/graph/1/ingest/activity');
    }

    // ---- --source=payroll ----------------------------------------------------------

    public function test_payroll_dry_run_maps_a_row_with_a_resolved_employee(): void
    {
        Http::fake();
        Http::preventStrayRequests();

        DB::table('tbluser')->insert(['id' => 5, 'employee_no' => 'EMP-005']);
        $rowId = DB::table('employee_monthly_salary_data')->insertGetId([
            'sub_institute_id' => 1,
            'employee_id' => 5,
            'month' => 'Aug',
            'year' => '2025',
            'total_payment' => 50000.00,
            'total_deduction' => 2000.00,
            'salary_amount' => 48000.00,
            'total_day' => 30,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $exitCode = Artisan::call('kg:ingest-hr-activity', ['--source' => 'payroll', '--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('"activity_id": "' . $rowId . '"', $output);
        $this->assertStringContainsString('"event": "payroll_run"', $output);
        $this->assertStringContainsString('"entity_id": "5"', $output);
        $this->assertStringContainsString('"employee_no": "EMP-005"', $output);
        $this->assertStringContainsString('"occurred_at": "2025-08-01T00:00:00+00:00"', $output);
        $this->assertStringContainsString('"employee_resolved": true', $output);
        $this->assertStringContainsString('"dedup_key": "employee_monthly_salary_data:' . $rowId . '"', $output);
    }

    public function test_payroll_an_unresolved_employee_id_still_sends_the_activity_with_a_bare_id(): void
    {
        Http::fake();
        Http::preventStrayRequests();

        // sub_institute_id 7's own real-world trap: employee_id does not resolve against
        // tbluser at all (no row inserted for id 999) — the row must still be sent.
        $rowId = DB::table('employee_monthly_salary_data')->insertGetId([
            'sub_institute_id' => 7,
            'employee_id' => 999,
            'month' => 'Jul',
            'year' => '2026',
            'total_payment' => 40000.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $exitCode = Artisan::call('kg:ingest-hr-activity', ['--source' => 'payroll', '--dry-run' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('"activity_id": "' . $rowId . '"', $output);
        $this->assertStringContainsString('"entity_id": "999"', $output);
        $this->assertStringContainsString('"employee_resolved": false', $output);
        $this->assertStringNotContainsString('employee_no', $output);
        $this->assertStringContainsString('processed=1 succeeded=0 failed=0', $output);
    }

    public function test_payroll_requires_a_valid_source_option(): void
    {
        $this->artisan('kg:ingest-hr-activity --source=bogus --dry-run')->assertFailed();
        $this->artisan('kg:ingest-hr-activity --dry-run')->assertFailed();
    }

    public function test_payroll_a_real_run_posts_to_eb_for_both_resolved_and_unresolved_employees(): void
    {
        config(['cross_product.jwt_secret' => 'a-shared-secret', 'cross_product.eb_base_url' => 'https://eb.example.test']);
        Http::preventStrayRequests();
        Http::fake(['eb.example.test/*' => Http::response(['status' => 'processed'], 200)]);

        DB::table('tbluser')->insert(['id' => 5, 'employee_no' => 'EMP-005']);
        DB::table('employee_monthly_salary_data')->insert([
            ['sub_institute_id' => 7, 'employee_id' => 5, 'month' => 'Aug', 'year' => '2025', 'total_payment' => 1000, 'created_at' => now(), 'updated_at' => now()],
            ['sub_institute_id' => 7, 'employee_id' => 999, 'month' => 'Aug', 'year' => '2025', 'total_payment' => 1000, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->artisan('kg:ingest-hr-activity --source=payroll')
            ->expectsOutputToContain('processed=2 succeeded=2 failed=0')
            ->assertSuccessful();

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request->url() === 'https://eb.example.test/api/v1/graph/7/ingest/activity');
    }
}
