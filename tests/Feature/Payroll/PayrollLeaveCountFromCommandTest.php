<?php

namespace Tests\Feature\Payroll;

use App\Services\Organization\TenantSettings;
use App\Services\Payroll\LeaveCountingPolicy;
use Illuminate\Support\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `php artisan payroll:leave-count-from`: the impact report (dry run, the default) and the activation (`--apply`).
 *
 * The clock is frozen at 21 Dec 2026, so "the next calendar month" is 2027-01 and the three payroll months the report measures are 2026-10, 2026-11 and 2026-12.
 *
 * THE WORLD (organisation 3 has employees 10, 11, 12; organisation 4 has employee 20; organisation 5 has nobody):
 *
 *   u10  pending    2026-11-05..06                        -> Nov: 1 pending
 *   u11  pending    2026-12-30..2027-01-02                -> Dec: 1 pending (it overlaps December; January is outside the history)
 *   u10  approved, WITHDRAWN  2026-10-15                  -> Oct: 1 withdrawn
 *   u12  pending, WITHDRAWN   2026-11-20..21              -> Nov: 1 withdrawn
 *   u11  approved   2026-11-10                            -> not affected
 *   u10  cancelled  2026-11-12                            -> not affected (payroll never reads cancelled)
 *   u12  rejected   2026-12-02                            -> not affected
 *   u10  pending    2026-09-10                            -> before the three months: not counted
 *   u20  pending    2026-10-02                            -> organisation 4: Oct: 1 pending
 *   Locks of organisation 3: 'Nov' 2026 locked; 'Dec' 2026 locked and then reopened (so open); organisation 4: none.
 *
 * Organisation 3 therefore reads: pending 2 (Nov, Dec), withdrawn 2 (Oct, Nov), people {10, 11, 12} = 3, one locked month with such leave (Nov).
 */
class PayrollLeaveCountFromCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-21 09:00:00'));
        LeaveCountingPolicy::flush();

        Schema::create('school_setup', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->softDeletes();
        });
        Schema::create('tbluser', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
        });
        Schema::create('hrms_emp_leaves', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->date('from_date')->nullable();
            $t->date('to_date')->nullable();
            $t->string('status', 30)->nullable();
            $t->softDeletes();
        });
        Schema::create('tenant_setting', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('setting_key', 100);
            $t->text('setting_value')->nullable();
            $t->timestamps();
            $t->unique(['sub_institute_id', 'setting_key']);
        });
        Schema::create('payroll_month_locks', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('month', 20);
            $t->integer('year');
            $t->timestamp('locked_at')->nullable();
            $t->timestamp('reopened_at')->nullable();
        });

        DB::table('school_setup')->insert([['id' => 3, 'name' => 'Three'], ['id' => 4, 'name' => 'Four'], ['id' => 5, 'name' => 'Five']]);
        DB::table('tbluser')->insert([
            ['id' => 10, 'sub_institute_id' => 3], ['id' => 11, 'sub_institute_id' => 3], ['id' => 12, 'sub_institute_id' => 3], ['id' => 20, 'sub_institute_id' => 4],
        ]);

        $this->leave(10, 'pending', '2026-11-05', '2026-11-06');
        $this->leave(11, 'pending', '2026-12-30', '2027-01-02');
        $this->leave(10, 'approved', '2026-10-15', '2026-10-15', true);
        $this->leave(12, 'pending', '2026-11-20', '2026-11-21', true);
        $this->leave(11, 'approved', '2026-11-10', '2026-11-10');
        $this->leave(10, 'cancelled', '2026-11-12', '2026-11-12');
        $this->leave(12, 'rejected', '2026-12-02', '2026-12-02');
        $this->leave(10, 'pending', '2026-09-10', '2026-09-10');
        $this->leave(20, 'pending', '2026-10-02', '2026-10-02', false, 4);

        DB::table('payroll_month_locks')->insert([
            ['sub_institute_id' => 3, 'month' => 'Nov', 'year' => 2026, 'locked_at' => '2026-12-01 10:00:00', 'reopened_at' => null],
            ['sub_institute_id' => 3, 'month' => 'Dec', 'year' => 2026, 'locked_at' => '2026-12-05 10:00:00', 'reopened_at' => '2026-12-06 10:00:00'],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        LeaveCountingPolicy::flush();
        parent::tearDown();
    }

    private function leave(int $user, string $status, string $from, string $to, bool $deleted = false, int $tenant = 3): void
    {
        DB::table('hrms_emp_leaves')->insert([
            'sub_institute_id' => $tenant, 'user_id' => $user, 'from_date' => $from, 'to_date' => $to, 'status' => $status, 'deleted_at' => $deleted ? '2026-12-01 00:00:00' : null,
        ]);
    }

    /** @return array{0: int, 1: string} */
    private function runCommand(array $options): array
    {
        $code = Artisan::call('payroll:leave-count-from', $options);

        return [$code, Artisan::output()];
    }

    /** The cells of every table row of the output whose first cell is a number: [first cell => [cells]]. Two tables share the first column; the summary one is the last. @return list<list<string>> */
    private function rows(string $output): array
    {
        $rows = [];
        foreach (explode("\n", $output) as $line) {
            if (! str_starts_with(trim($line), '|')) {
                continue;
            }
            $cells = array_map('trim', explode('|', trim(trim($line), '|')));
            if (ctype_digit($cells[0])) {
                $rows[] = $cells;
            }
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    private function snapshot(): array
    {
        return [
            'leaves' => DB::table('hrms_emp_leaves')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'locks' => DB::table('payroll_month_locks')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
            'users' => DB::table('tbluser')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        ];
    }

    public function test_the_dry_run_reports_the_impact_and_writes_nothing(): void
    {
        $before = $this->snapshot();
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });

        [$code, $output] = $this->runCommand([]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('DRY RUN', $output);
        $this->assertStringContainsString('payroll month 2027-01', $output);
        $this->assertStringContainsString('2026-10, 2026-11, 2026-12', $output);
        $this->assertStringContainsString('Nothing was written', $output);

        // the per-month table, organisation 3: Oct 0 pending 1 withdrawn, Nov 1 pending 1 withdrawn (2 people, locked), Dec 1 pending (open)
        $rows = $this->rows($output);
        $perMonth = array_values(array_filter($rows, fn ($r) => count($r) === 6 && str_starts_with($r[1], '20')));
        $this->assertContains(['3', '2026-10', '0', '1', '1', 'open'], $perMonth);
        $this->assertContains(['3', '2026-11', '1', '1', '2', 'locked'], $perMonth);
        $this->assertContains(['3', '2026-12', '1', '0', '1', 'open'], $perMonth);
        $this->assertContains(['4', '2026-10', '1', '0', '1', 'open'], $perMonth);

        // the summary: organisation, pending, withdrawn, people, locked months with such leave, setting now, result
        $summary = array_values(array_filter($rows, fn ($r) => count($r) === 7));
        $this->assertContains(['3', '2', '2', '3', '1', 'none', 'would set 2027-01'], $summary);
        $this->assertContains(['4', '1', '0', '1', '0', 'none', 'would set 2027-01'], $summary);
        $this->assertContains(['5', '0', '0', '0', '0', 'none', 'would set 2027-01'], $summary);

        // nothing was written anywhere
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, DB::table('tenant_setting')->count());
        foreach ($statements as $sql) {
            $this->assertStringStartsWith('select', strtolower(ltrim($sql)), "a dry run runs only SELECTs: {$sql}");
        }
    }

    public function test_the_dry_run_can_name_organisations_and_a_month(): void
    {
        [$code, $output] = $this->runCommand(['--tenant' => ['3'], '--month' => '2027-02']);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('payroll month 2027-02', $output);
        // history is Nov, Dec, Jan: u10 pending 05-06 Nov (1), u11 pending 12-30..01-02 touches Dec and Jan (2), u12 withdrawn Nov (1)
        $this->assertStringContainsString('2026-11, 2026-12, 2027-01', $output);

        $summary = array_values(array_filter($this->rows($output), fn ($r) => count($r) === 7));
        $this->assertCount(1, $summary);
        $this->assertSame('3', $summary[0][0]);
        $this->assertSame('3', $summary[0][1], 'pending: u10 in Nov, u11 in Dec and again in Jan');
        $this->assertSame('1', $summary[0][2], 'withdrawn: u12 in Nov (the October one is outside the three months)');
        $this->assertSame('would set 2027-02', $summary[0][6]);
    }

    public function test_apply_writes_the_setting_for_the_named_organisation_only_and_touches_nothing_else(): void
    {
        $before = $this->snapshot();
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });

        [$code, $output] = $this->runCommand(['--tenant' => ['3'], '--apply' => true]);

        $this->assertSame(0, $code);
        $this->assertStringContainsString('APPLY', $output);

        $this->assertSame('2027-01', DB::table('tenant_setting')->where(['sub_institute_id' => 3, 'setting_key' => 'payroll.leave_count_from'])->value('setting_value'));
        $this->assertSame(1, DB::table('tenant_setting')->count(), 'only organisation 3 got a row');
        $this->assertNotNull(DB::table('tenant_setting')->where('sub_institute_id', 3)->value('created_at'));

        // the leave, user and lock tables are exactly as they were, and no statement other than a SELECT touched anything but tenant_setting
        $this->assertSame($before, $this->snapshot());
        foreach ($statements as $sql) {
            $sql = strtolower(ltrim($sql));
            if (! str_starts_with($sql, 'select')) {
                $this->assertStringContainsString('tenant_setting', $sql, "the only write is the setting: {$sql}");
                $this->assertDoesNotMatchRegularExpression('/hrms_emp_leaves|payroll_month_locks|employee_monthly_salary_data|tbluser/', $sql);
                $this->assertMatchesRegularExpression('/^(insert|update)\b/', $sql, "never a delete: {$sql}");
            }
        }

        // and the policy now answers for it
        $this->assertTrue(LeaveCountingPolicy::appliesTo(3, '2027-01-01'));
        $this->assertFalse(LeaveCountingPolicy::appliesTo(3, '2026-12-31'));
        $this->assertFalse(LeaveCountingPolicy::appliesTo(4, '2027-06-01'));
    }

    public function test_apply_without_a_tenant_writes_every_organisation_and_a_second_run_changes_nothing(): void
    {
        [$code] = $this->runCommand(['--apply' => true, '--month' => '2027-03']);
        $this->assertSame(0, $code);
        $this->assertEquals([3 => '2027-03', 4 => '2027-03', 5 => '2027-03'], DB::table('tenant_setting')->orderBy('sub_institute_id')->pluck('setting_value', 'sub_institute_id')->all());

        [, $again] = $this->runCommand(['--apply' => true, '--month' => '2027-03']);
        $this->assertStringContainsString('unchanged', $again);
        $this->assertSame(3, DB::table('tenant_setting')->count());

        // moving the start month later is allowed and reported as a change
        [, $moved] = $this->runCommand(['--apply' => true, '--tenant' => ['3'], '--month' => '2027-04']);
        $this->assertStringContainsString('changed 2027-03 -> 2027-04', $moved);
        $this->assertSame('2027-04', DB::table('tenant_setting')->where('sub_institute_id', 3)->value('setting_value'));
        $this->assertSame('2027-03', DB::table('tenant_setting')->where('sub_institute_id', 4)->value('setting_value'));
    }

    public function test_apply_refuses_a_month_before_the_current_one_and_writes_nothing(): void
    {
        [$code, $output] = $this->runCommand(['--apply' => true, '--month' => '2026-11']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Refused', $output);
        $this->assertSame(0, DB::table('tenant_setting')->count());

        // the current month itself is allowed (a payroll month still to be run)
        [$ok] = $this->runCommand(['--apply' => true, '--month' => '2026-12', '--tenant' => ['4']]);
        $this->assertSame(0, $ok);
        $this->assertSame('2026-12', DB::table('tenant_setting')->where('sub_institute_id', 4)->value('setting_value'));

        // a dry run with a past month is only a report
        [$dry] = $this->runCommand(['--month' => '2026-11']);
        $this->assertSame(0, $dry);
    }

    public function test_bad_input_is_refused_not_guessed_at(): void
    {
        foreach ([['--month' => '2027-13'], ['--month' => 'January'], ['--tenant' => ['abc']], ['--tenant' => ['0']], ['--tenant' => ['3', '03x']], ['--tenant' => ['99']]] as $options) {
            [$code, $output] = $this->runCommand($options + ['--apply' => true]);

            $this->assertSame(1, $code, json_encode($options) . ' ' . $output);
        }

        $this->assertSame(0, DB::table('tenant_setting')->count());
    }

    public function test_the_tenant_settings_store_refuses_the_key_which_is_why_the_command_writes_the_row_itself(): void
    {
        (new TenantSettings())->save(3, ['payroll.leave_count_from' => '2027-01']);

        $this->assertSame(0, DB::table('tenant_setting')->count(), 'TenantSettings::save() ignores keys that are not in DEFAULTS');
    }
}
