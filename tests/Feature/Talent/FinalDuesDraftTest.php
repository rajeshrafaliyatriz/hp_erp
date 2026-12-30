<?php

namespace Tests\Feature\Talent;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\Attendance\ShiftSchema;
use App\Services\Leave\Policy\LeaveEncashment;
use App\Services\Payroll\LeaveEncashmentPayroll;
use App\Services\People\DayOfPay;
use App\Services\People\LeavingPolicy;
use App\Services\Talent\FinalDuesDraft;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Leave\BuildsEncashmentWorld;
use Tests\TestCase;

/**
 * THE DRAFT FINAL DUES OF AN EXIT (S2 / D, 30 Dec 2026), on the world the leave cash-in tests run in (`BuildsEncashmentWorld`: organisation 10, Ravi 6 with 21 days of Casual and of Earned leave,
 * BASIC 30,000 in 2026, the leave engine on, the clock at 15 Dec 2026), and ON THE SAME NUMBERS as the cash-in tests, worked by hand:
 *
 *   last working day 31 Dec 2026, so the pay month is December 2026 (31 days), BASIC 30,000, a day = 30,000 / 31 = 967.74
 *   Casual    21 days, keep 5, no limit at a time               -> 16 days can be cashed in    16 x 30,000 / 31 = 15,483.87  -> 15,484
 *   Earned    21 days, keep 5, at most 10 at a time             -> 10 days                     10 x 30,000 / 31 =  9,677.42  ->  9,677
 *   leave cash-in 25,161
 *   notice    1 Dec to 31 Dec = 30 days served against 30 required = nothing short               -> 0
 *   notice    10 Dec to 31 Dec = 21 days served, 9 short, recovered at basic: 9 x 30,000 / 31 = 8,709.68 -> 8,710 off
 *   a fixed 30: a day = 1,000      Casual 16,000    Earned 10,000     = 26,000
 *   the shift's working days (no recorded week: Sunday is the weekly off, four in December 2026): 27   Casual 17,778    Earned 11,111   = 28,889
 *
 * What is proved: every number above; "Needs HR input" with its sentence for each thing that can be missing and an OPEN total (never a guess); the notice policy as of the resignation day; a
 * person who was let go is never charged; the day of pay is the same for the draft and for the cash-in screen; nothing is written (every statement is a read); HR only, own organisation only.
 */
class FinalDuesDraftTest extends TestCase
{
    use BuildsEncashmentWorld;

    private const LAST = '2026-12-31';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEncashmentWorld();
        foreach (['2026_07_30_120001_create_talent_offboarding_tables', '2026_08_02_100000_add_columns_to_talent_offboarding_cases', '2027_01_29_110100_add_withdrawal_columns_to_talent_offboarding_cases'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }
        ShiftSchema::flush();
    }

    protected function tearDown(): void
    {
        $this->tearDownEncashmentWorld();
        ShiftSchema::flush();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** An exit case the way HR's centre writes one. @param array<string, mixed> $over */
    private function exit(array $over = []): object
    {
        return (object) ($over + ['employee_id' => self::RAVI, 'sub_institute_id' => self::T, 'exit_type' => 'voluntary', 'status' => 'Notice Period', 'notice_date' => '2026-12-01', 'last_working_day' => self::LAST]);
    }

    /** @return array<string, mixed> */
    private function draft(?object $case = null): array
    {
        return (new FinalDuesDraft())->forCase(self::T, $case ?? $this->exit());
    }

    /** @return array<string, mixed> one line of a draft, by key */
    private function line(array $draft, string $key): array
    {
        return collect($draft['lines'])->firstWhere('key', $key);
    }

    private function save(array $payload): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->where('area', LeavingPolicy::AREA)->delete();   // the test's own reset; the application never deletes a version
        (new PolicyStore())->append(self::T, LeavingPolicy::AREA, Scope::ORGANISATION, '', Version::SET, $payload + ['access_grace_days' => 30, 'day_of_pay_basis' => 'calendar_days', 'recover_unserved_notice' => 'not_decided'], '2026-01-01', '2026-01-01', null, self::HARI);
    }

    // ── the numbers, worked by hand ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_resignation_that_served_all_its_notice_is_owed_its_leave_cash_in_and_the_total_is_closed(): void
    {
        $draft = $this->draft();

        $this->assertTrue($draft['draft']);
        $this->assertSame('Draft, to be checked by HR', $draft['label']);
        $this->assertSame('voluntary', $draft['exit_type']);
        $this->assertSame(['id' => self::RAVI, 'name' => $draft['person']['name']], $draft['person']);
        $this->assertSame(['basis' => 'calendar_days', 'label' => 'Every calendar day of the month', 'month' => '2026-12', 'divisor' => 31, 'payroll_divisor' => 31], $draft['day_of_pay']);

        $notice = $this->line($draft, 'notice');
        $this->assertSame('ok', $notice['status']);
        $this->assertSame(0, $notice['amount']);
        $this->assertSame('30 days of notice are required and 30 days were served, so nothing is short.', $notice['working']);

        $leave = $this->line($draft, 'leave_cash_in');
        $this->assertSame('ok', $leave['status']);
        $this->assertSame(15484 + 9677, $leave['amount'], '16 days of Casual and 10 of Earned at 30,000 / 31, each rounded half up to a whole rupee');
        $this->assertSame('25,161.00', $leave['amount_text']);
        $this->assertStringContainsString('16 days x 967.74 = 15,484.00', $leave['working']);
        $this->assertStringContainsString('10 days x 967.74 = 9,677.00', $leave['working']);
        $this->assertStringContainsString('(basic 30,000.00 / 31, rounded to a whole rupee)', $leave['working']);

        $this->assertSame(['open' => false, 'amount' => 25161, 'amount_text' => '25,161.00', 'so_far' => 25161, 'so_far_text' => '25,161.00', 'reason' => 'The lines above added up. What is not included is listed below.'], $draft['total']);
        $this->assertSame(['Salary for the days worked in the last month', 'Bonus', 'Gratuity', 'PF and ESI', 'Tax', 'Advances and loans'], $draft['not_included']);
    }

    public function test_notice_left_unserved_is_charged_at_basic_when_the_organisation_decided_so(): void
    {
        $this->save(['recover_unserved_notice' => 'basic']);

        $draft = $this->draft($this->exit(['notice_date' => '2026-12-10']));

        $notice = $this->line($draft, 'notice');
        $this->assertSame('ok', $notice['status']);
        $this->assertSame(-8710, $notice['amount'], '9 days short x 30,000 / 31 = 8,709.68, rounded half up, taken OFF');
        $this->assertSame('-8,710.00', $notice['amount_text']);
        $this->assertSame('30 days of notice are required and 21 days were served: 9 days short. 9 days x 967.74 (basic 30,000.00 / 31) = 8,710.00, taken off.', $notice['working']);
        $this->assertSame(25161 - 8710, $draft['total']['amount']);
        $this->assertFalse($draft['total']['open']);
    }

    public function test_while_the_organisation_has_not_decided_the_line_needs_hr_and_the_total_stays_open(): void
    {
        $draft = $this->draft($this->exit(['notice_date' => '2026-12-10']));

        $notice = $this->line($draft, 'notice');
        $this->assertSame('needs_input', $notice['status']);
        $this->assertNull($notice['amount']);
        $this->assertNull($notice['working']);
        $this->assertSame(['The person resigned and is 9 days short on notice. Decide in Master Setup > Leaving the company whether that is charged.'], $notice['needs']);

        $this->assertTrue($draft['total']['open']);
        $this->assertNull($draft['total']['amount'], 'never a guess: no total while a line needs input');
        $this->assertNull($draft['total']['amount_text']);
        $this->assertSame(25161, $draft['total']['so_far'], 'what is known is shown as "so far", not as the total');
        $this->assertSame('1 line still needs HR input.', $draft['total']['reason']);
    }

    public function test_not_charging_is_a_decision_and_an_exit_the_organisation_ended_is_never_charged(): void
    {
        $this->save(['recover_unserved_notice' => 'none']);
        $none = $this->line($this->draft($this->exit(['notice_date' => '2026-12-10'])), 'notice');
        $this->assertSame('ok', $none['status']);
        $this->assertSame(0, $none['amount']);
        $this->assertStringContainsString('Your organisation does not charge for it.', $none['working']);

        $this->save(['recover_unserved_notice' => 'basic']);   // the strictest choice, and it still must not touch a person who was let go
        foreach (['involuntary', 'termination', 'absconding', 'retirement'] as $type) {
            $line = $this->line($this->draft($this->exit(['exit_type' => $type, 'notice_date' => '2026-12-10'])), 'notice');
            $this->assertSame(0, $line['amount'], $type);
            $this->assertStringContainsString('The organisation ended this job, so notice is not charged.', $line['working'], $type);
        }
    }

    public function test_the_employees_own_word_for_a_resignation_is_a_voluntary_exit(): void
    {
        $this->save(['recover_unserved_notice' => 'basic']);

        $line = $this->line($this->draft($this->exit(['exit_type' => 'resignation', 'notice_date' => '2026-12-10'])), 'notice');

        $this->assertSame(-8710, $line['amount']);
    }

    public function test_the_notice_policy_is_the_one_in_force_on_the_day_the_person_resigned(): void
    {
        // 30 days from 1 Jan 2026, 45 days from 1 Dec 2026: a person who resigned on 20 Nov owes 30, one who resigned on 2 Dec owes 45
        $store = new PolicyStore();
        $store->append(self::T, 'people.probation_notice', Scope::ORGANISATION, '', Version::SET, ['probation_months' => 6, 'notice_days' => 30], '2026-01-01', '2026-01-01', null, self::HARI);
        $store->append(self::T, 'people.probation_notice', Scope::ORGANISATION, '', Version::SET, ['probation_months' => 6, 'notice_days' => 45], '2026-12-01', '2026-12-01', null, self::HARI);
        $this->save(['recover_unserved_notice' => 'none']);

        $early = $this->line($this->draft($this->exit(['notice_date' => '2026-11-20', 'last_working_day' => '2026-12-20'])), 'notice');
        $late = $this->line($this->draft($this->exit(['notice_date' => '2026-12-02'])), 'notice');

        $this->assertStringStartsWith('30 days of notice are required and 30 days were served', $early['working']);
        $this->assertStringStartsWith('45 days of notice are required and 29 days were served: 16 days short.', $late['working']);
    }

    // ── one day of pay ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_fixed_30_values_a_day_at_one_thirtieth_and_payroll_s_own_divisor_is_shown_beside_it(): void
    {
        $this->save(['day_of_pay_basis' => 'fixed_30']);

        $draft = $this->draft();

        $this->assertSame(['basis' => 'fixed_30', 'label' => 'A fixed 30 days', 'month' => '2026-12', 'divisor' => 30, 'payroll_divisor' => 31], $draft['day_of_pay']);
        $this->assertSame(16000 + 10000, $this->line($draft, 'leave_cash_in')['amount'], 'a day is 1,000, so 16 days and 10 days');
    }

    public function test_the_working_days_of_the_shift_take_the_weekly_offs_out(): void
    {
        $this->save(['day_of_pay_basis' => 'shift_working_days']);

        $draft = $this->draft();

        $this->assertSame(27, $draft['day_of_pay']['divisor'], '31 days less the four Sundays of December 2026 (no week is recorded for Ravi: Sunday, the way payroll reads it)');
        $this->assertSame(31, $draft['day_of_pay']['payroll_divisor']);
        $this->assertSame(17778 + 11111, $this->line($draft, 'leave_cash_in')['amount']);
    }

    public function test_the_cash_in_screen_and_the_draft_value_a_day_the_same_way(): void
    {
        $payroll = new LeaveEncashmentPayroll();
        $month = ['year' => 2026, 'number' => 12, 'days' => 31];

        $default = $payroll->estimate(self::T, self::RAVI, $month);
        $this->assertSame(31, $default['month_days'], 'before the organisation chooses anything the divisor is the days of the month, exactly as before');
        $this->assertSame(round(30000 / 31, 6), $default['per_day']);

        foreach (['fixed_30' => 30, 'shift_working_days' => 27, 'calendar_days' => 31] as $basis => $divisor) {
            $this->save(['day_of_pay_basis' => $basis]);

            $this->assertSame($divisor, $payroll->estimate(self::T, self::RAVI, $month)['month_days'], "{$basis}: the cash-in screen");
            $this->assertSame($divisor, $this->draft()['day_of_pay']['divisor'], "{$basis}: the draft");
            $this->assertSame($divisor, DayOfPay::divisor(self::T, self::RAVI, 2026, 12), "{$basis}: the one rule");
        }
    }

    public function test_the_pay_line_the_cash_in_posts_uses_the_chosen_divisor_too(): void
    {
        $this->save(['day_of_pay_basis' => 'fixed_30']);

        $plan = (new LeaveEncashmentPayroll())->plan(self::T, self::RAVI, '2026-12-15');

        $this->assertSame(30, $plan['days'], 'the amount of an approved request is worked out from the divisor of the setting, so the screen and the pay line agree');
    }

    public function test_the_numbers_of_the_worked_examples_are_what_the_cash_in_rule_gives(): void
    {
        // Docs/week-2026-12-28/final-dues-worked-examples.md and .xlsx: BASIC 30,000, August 2026 (31 days), 16 days of Casual and 10 of Earned, 9 days of notice short
        $cash = fn (int $divisor): array => [LeaveEncashment::amount(30000, $divisor, 1600), LeaveEncashment::amount(30000, $divisor, 1000)];
        $this->assertSame([15484, 9677], $cash(31), 'every calendar day');
        $this->assertSame([16000, 10000], $cash(30), 'a fixed 30');
        $this->assertSame([21818, 13636], $cash(22), 'the five-day week: 22 working days in August 2026');
        $this->assertSame([18462, 11538], $cash(26), 'the six-day week: 26 working days');

        $notice = fn (int $divisor): int => LeaveEncashment::amount(30000, $divisor, 900);
        $this->assertSame([8710, 9000, 12273, 10385], [$notice(31), $notice(30), $notice(22), $notice(26)]);
    }

    // ── what can be missing ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_each_missing_input_is_named_and_the_total_stays_open(): void
    {
        // the leave policy is not turned on
        $this->engineOff();
        $off = $this->line($this->draft(), 'leave_cash_in');
        $this->assertSame('needs_input', $off['status']);
        $this->assertSame(['Leave policy is not turned on for your organisation.'], $off['needs']);
        $this->assertTrue($this->draft()['total']['open']);
        $this->engineOn(self::T, '2026-04-01');

        // no joining date (a legacy import wrote the zero date)
        DB::table('tbluser')->where('id', self::RAVI)->update(['joined_date' => '0000-00-00']);
        $this->assertSame(['The joining date is not filled in.'], $this->line($this->draft(), 'leave_cash_in')['needs']);
        DB::table('tbluser')->where('id', self::RAVI)->update(['joined_date' => '2020-01-01']);

        // no salary for the year of the last working day
        DB::table('employee_salary_structures')->where('employee_id', self::RAVI)->where('year', 2026)->delete();
        $noSalary = $this->line($this->draft(), 'leave_cash_in');
        $this->assertSame('needs_input', $noSalary['status']);
        $this->assertStringContainsString('has no salary set up for 2026, so the value of a day cannot be worked out.', $noSalary['needs'][0]);
        $this->assertNull($this->draft()['total']['amount']);
    }

    public function test_without_a_notice_date_or_a_last_working_day_both_lines_say_so(): void
    {
        $draft = $this->draft($this->exit(['notice_date' => null, 'last_working_day' => null]));

        $this->assertSame(['The notice date (the day the person resigned) is not filled in on this exit.', 'The last working day is not filled in on this exit.'], $this->line($draft, 'notice')['needs']);
        $this->assertSame('needs_input', $this->line($draft, 'leave_cash_in')['status']);
        $this->assertContains('The last working day is not filled in on this exit.', $this->line($draft, 'leave_cash_in')['needs']);
        $this->assertNull($draft['day_of_pay']);
        $this->assertTrue($draft['total']['open']);
    }

    public function test_dates_the_wrong_way_round_are_a_question_not_a_charge(): void
    {
        $this->save(['recover_unserved_notice' => 'basic']);

        $notice = $this->line($this->draft($this->exit(['notice_date' => '2027-01-10', 'last_working_day' => self::LAST])), 'notice');

        $this->assertSame('needs_input', $notice['status'], 'a last working day before the resignation is a typing slip, and a slip must never turn into money');
        $this->assertSame(['The last working day is before the notice date on this exit. Check both dates.'], $notice['needs']);
    }

    public function test_a_zero_date_on_the_exit_is_an_empty_date(): void
    {
        $draft = $this->draft($this->exit(['last_working_day' => '0000-00-00']));

        $this->assertNull($draft['last_working_day']);
        $this->assertSame('needs_input', $this->line($draft, 'notice')['status']);
    }

    public function test_leave_with_nothing_that_can_be_cashed_in_is_a_nought_not_a_missing_input(): void
    {
        $this->encashmentPolicy([
            self::CASUAL => $this->rules(['amount' => 21, 'encash' => false]),
            self::EARNED => $this->rules(['amount' => 21, 'encash' => true, 'encash_keep_days' => 25, 'encash_max_days' => null]),
        ]);

        $leave = $this->line($this->draft(), 'leave_cash_in');

        $this->assertSame('ok', $leave['status']);
        $this->assertSame(0, $leave['amount']);
        $this->assertSame('No leave type of your organisation has days that can be cashed in at the last working day.', $leave['working']);
    }

    public function test_a_leave_cash_in_request_still_waiting_counts_against_the_most_at_one_time(): void
    {
        // Earned: at most 10 at a time; 4 days are already waiting to be decided, so 6 can be added
        DB::table('hrms_leave_encashment')->insert(['sub_institute_id' => self::T, 'user_id' => self::RAVI, 'leave_type_id' => self::EARNED, 'hundredths' => 400, 'status' => 'pending', 'created_at' => '2026-12-15 09:00:00', 'updated_at' => '2026-12-15 09:00:00']);

        $leave = $this->line($this->draft(), 'leave_cash_in');

        $this->assertStringContainsString('6 days x 967.74 = 5,806.00', $leave['working']);
    }

    // ── the attendance information ──────────────────────────────────────────────────────────────────────────────────────────────

    public function test_attendance_of_the_notice_period_is_shown_beside_the_lines_and_never_taken_off(): void
    {
        if (! Schema::hasColumn('hrms_attendances', 'punchin_time')) {
            Schema::table('hrms_attendances', fn ($t) => $t->dateTime('punchin_time')->nullable());   // the real table has it; the leave world's copy only needs the columns leave reads
        }
        $without = $this->draft();
        $this->assertSame([['key' => 'attendance', 'text' => 'No attendance is recorded for the notice period (27 days working). Shown for HR, not taken off.']], $without['info']);

        foreach (['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05'] as $day) {
            DB::table('hrms_attendances')->insert(['user_id' => self::RAVI, 'sub_institute_id' => self::T, 'day' => $day, 'punchin_time' => $day . ' 09:30:00']);
        }
        $with = $this->draft();

        $this->assertSame('No punch-in on 22 of the 27 days working in the notice period. Shown for HR, not taken off.', $with['info'][0]['text']);
        $this->assertSame($without['total'], $with['total'], 'information only: the money does not move');
    }

    // ── it only reads ───────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_draft_writes_nothing(): void
    {
        $this->save(['recover_unserved_notice' => 'basic', 'day_of_pay_basis' => 'shift_working_days']);
        $tables = ['tbluser', 'employee_salary_structures', 'payroll_types', 'hrms_emp_payroll_deduction', 'hrms_leave_encashment', 'hrms_leave_ledger', 'talent_offboarding_cases', 'g2g_event'];
        $before = array_map(fn (string $t) => DB::table($t)->count(), $tables);

        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });
        $this->draft($this->exit(['notice_date' => '2026-12-10']));

        $this->assertNotEmpty($statements);
        foreach ($statements as $sql) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $sql, 'every statement the draft runs is a read: ' . substr($sql, 0, 80));
        }
        $this->assertSame($before, array_map(fn (string $t) => DB::table($t)->count(), $tables));
    }

    // ── the endpoint ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function caseRow(int $employee, array $over = [], int $org = self::T): int
    {
        return (int) DB::table('talent_offboarding_cases')->insertGetId($over + [
            'sub_institute_id' => $org, 'employee_id' => $employee, 'exit_type' => 'voluntary', 'status' => 'Notice Period', 'exit_reason' => 'Relocation',
            'notice_date' => '2026-12-01', 'last_working_day' => self::LAST, 'created_at' => '2026-12-15 09:00:00', 'updated_at' => '2026-12-15 09:00:00',
        ]);
    }

    private function readAs(int $as, string $uri): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->tokenOf($as), 'Accept' => 'application/json'])->json('GET', $uri);
    }

    public function test_hr_reads_the_draft_over_the_real_route_and_it_has_the_shape_of_the_contract(): void
    {
        $case = $this->caseRow(self::RAVI);

        $response = $this->readAs(self::HARI, "/api/offboarding/cases/{$case}/final-dues");

        $response->assertOk()->assertJsonPath('status', 1);
        $data = $response->json('data');
        $this->assertSame(['draft', 'label', 'currency', 'person', 'exit_type', 'notice_date', 'last_working_day', 'day_of_pay', 'lines', 'info', 'not_included', 'total'], array_keys($data));
        $this->assertSame('INR', $data['currency']);
        $this->assertSame(['notice', 'leave_cash_in'], array_column($data['lines'], 'key'));
        $this->assertSame(25161, $data['total']['amount']);
    }

    public function test_an_ordinary_employee_another_organisation_and_a_missing_case_get_nothing(): void
    {
        $case = $this->caseRow(self::RAVI);

        $this->readAs(self::RAVI, "/api/offboarding/cases/{$case}/final-dues")->assertStatus(403);
        $this->readAs(self::ADMIN2, "/api/offboarding/cases/{$case}/final-dues")->assertStatus(404)->assertJsonPath('message', 'Exit case not found');
        $this->readAs(self::HARI, '/api/offboarding/cases/99999/final-dues')->assertStatus(404);
    }

    public function test_a_withdrawn_exit_has_no_final_dues(): void
    {
        foreach (['Withdrawn', 'cancelled'] as $word) {
            $case = $this->caseRow(self::RAVI, ['status' => $word]);

            $this->readAs(self::HARI, "/api/offboarding/cases/{$case}/final-dues")->assertStatus(422)->assertJsonPath('message', 'This exit was withdrawn, so there are no final dues.');
        }
    }

    public function test_the_route_is_get_only_and_in_the_narrow_tier(): void
    {
        $found = [];
        foreach (\Illuminate\Support\Facades\Route::getRoutes() as $route) {
            if ($route->uri() === 'api/offboarding/cases/{id}/final-dues') {
                $found[] = $route;
            }
        }

        $this->assertCount(1, $found);
        $this->assertSame(['GET', 'HEAD'], $found[0]->methods());
        $this->assertContains('subject:record_owners', $found[0]->gatherMiddleware(), 'HR only: an auditor or an executive can read an exit, but a person\'s money is HR\'s');
        $this->assertTrue(Schema::hasTable('talent_offboarding_cases'));
    }
}
