<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\Api\Onboarding\OnboardingWorkstreamController;
use App\Models\auth\tbluserModel;
use App\Services\Talent\OnboardingJourneyFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * THE PAYROLL STEP OF THE ONBOARDING JOURNEY (talent UI rework, 25 Dec 2026, track T4): the deduction flags in HRIT's own words, and the salary structure fact.
 *
 * Payroll tests `pf_deduction == 'Y'` and `pt_deduction == 'N'` (PayrollController); Onboarding wrote 1 and 0 into the same columns, so a person with a PF flag set here was never seen by
 * payroll as "deducts PF" (live, 25 Dec: the three columns held null 378, '' 200, 1 9, 'N' 5, 'Y' 0). Pinned:
 *   - saving writes 'Y' and 'N', and only the fields that were sent;
 *   - reading answers 'Y', 'N' or null whatever the column holds (1, 0, true, false, yes, no, y, n in any case; a blank or anything else is null), and never changes a row;
 *   - a journey with no employee yet refuses a save (422) and writes nothing; another organisation's journey is a 404 for a read and a write, and its people are never read or written;
 *   - `salary_structure` says whether payroll holds a structure for the person (any year, deleted rows and other organisations' rows do not count);
 *   - the opt-in command rewrites 1 / 0 / yes / no as Y / N, only with --apply, only what it can read, and a second run changes nothing.
 *
 * Real controller, real Sanctum token, in-memory tables (Finish7World).
 */
class OnboardingPayrollFlagsTest extends TestCase
{
    use Finish7World;

    private const FOREIGN_EMPLOYEE = 800;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFinish7World();

        // The payroll columns of the real tbluser, and the tables the five panels read (the real ones are MySQL-only DDL).
        Schema::table('tbluser', function ($t) {
            foreach (['bank_name', 'branch_name', 'account_no', 'ifsc_code', 'pan_no', 'aadhar_no', 'pf_no', 'esic_no', 'uan_no', 'pf_deduction', 'tds_deduction', 'pt_deduction'] as $column) {
                $t->string($column)->nullable();
            }
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('employee_salary_structures', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('employee_id');
            $t->unsignedInteger('year');
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_onboarding_assets', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('journey_id')->nullable();
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->string('asset_type')->nullable();
            $t->string('make_model')->nullable();
            $t->string('serial_no')->nullable();
            $t->date('issued_on')->nullable();
            $t->date('returned_on')->nullable();
            $t->string('status')->nullable();
            $t->text('condition_note')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_employee_benefits', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('employee_id');
            $t->string('benefit_type')->nullable();
            $t->string('provider')->nullable();
            $t->string('policy_no')->nullable();
            $t->decimal('coverage_amount', 12, 2)->nullable();
            $t->date('effective_from')->nullable();
            $t->string('nominee_name')->nullable();
            $t->string('nominee_relation')->nullable();
            $t->string('status')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('talent_policy_acknowledgements', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->unsignedBigInteger('employee_id');
            $t->string('policy_key')->nullable();
            $t->string('policy_title')->nullable();
            $t->string('policy_version')->nullable();
            $t->timestamp('acknowledged_at')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        Schema::create('lms_course_enroll', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('course_name')->nullable();
            $t->string('status')->nullable();
        });
    }

    protected function tearDown(): void
    {
        $this->tearDownFinish7World();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** A request as HR of ORG (who the Finish7 world signs in as). @param array<string, mixed> $body */
    private function asHr(string $method = 'GET', array $body = []): Request
    {
        $token = tbluserModel::findOrFail(self::HR)->createToken('test')->plainTextToken;
        $request = Request::create('/api/onboarding', $method, $body);
        $request->headers->set('Authorization', 'Bearer ' . $token);
        $request->headers->set('Accept', 'application/json');

        return $request;
    }

    private function journeyOf(?int $employee, int $tenant = self::ORG): int
    {
        return (int) app(OnboardingJourneyFactory::class)->create($tenant, self::HR, [
            'candidate_name' => 'Meera Joshi', 'employee_id' => $employee, 'joining_date' => '2027-01-05', 'seed_stages' => false,
        ])->id;
    }

    /** @return array<string, mixed> the `payroll` block the five panels read */
    private function payroll(int $journey): array
    {
        $response = app(OnboardingWorkstreamController::class)->show($this->asHr(), $journey);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return $response->getData(true)['data']['payroll'];
    }

    private function flags(int $employee = self::EMPLOYEE): object
    {
        return DB::table('tbluser')->where('id', $employee)->first(['pf_deduction', 'tds_deduction', 'pt_deduction', 'bank_name']);
    }

    // ── writing ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_saving_writes_Y_and_N_in_hrits_own_words_and_payrolls_own_test_sees_them(): void
    {
        $journey = $this->journeyOf(self::EMPLOYEE);

        $response = app(OnboardingWorkstreamController::class)->savePayroll(
            $this->asHr('PUT', ['pf_deduction' => true, 'tds_deduction' => false, 'pt_deduction' => true]),
            $journey
        );

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $row = $this->flags();
        $this->assertSame('Y', $row->pf_deduction);
        $this->assertSame('N', $row->tds_deduction);
        $this->assertSame('Y', $row->pt_deduction);
        // The tests PayrollController makes (L603-606 and L3046-3049).
        $this->assertTrue($row->pf_deduction == 'Y' && $row->pt_deduction == 'Y');
        $this->assertTrue($row->tds_deduction == 'N');

        // The answer of the save is the same shape a read gives, so the screen re-seeds from it.
        $fields = $response->getData(true)['data']['fields'];
        $this->assertSame(['Y', 'N', 'Y'], [$fields['pf_deduction'], $fields['tds_deduction'], $fields['pt_deduction']]);
    }

    public function test_the_string_encodings_a_form_may_send_are_still_one_yes_or_no(): void
    {
        $journey = $this->journeyOf(self::EMPLOYEE);

        app(OnboardingWorkstreamController::class)->savePayroll($this->asHr('PUT', ['pf_deduction' => '1', 'pt_deduction' => '0', 'tds_deduction' => 1]), $journey);

        $row = $this->flags();
        $this->assertSame(['Y', 'N', 'Y'], [$row->pf_deduction, $row->pt_deduction, $row->tds_deduction]);
    }

    public function test_a_field_that_was_not_sent_is_left_alone(): void
    {
        $journey = $this->journeyOf(self::EMPLOYEE);
        DB::table('tbluser')->where('id', self::EMPLOYEE)->update(['pf_deduction' => 'Y', 'bank_name' => 'HDFC']);

        app(OnboardingWorkstreamController::class)->savePayroll($this->asHr('PUT', ['branch_name' => 'Adajan']), $journey);
        $this->assertSame(['Y', 'HDFC'], [$this->flags()->pf_deduction, $this->flags()->bank_name], 'saving a branch touches neither the flag nor the bank');

        app(OnboardingWorkstreamController::class)->savePayroll($this->asHr('PUT', ['tds_deduction' => true]), $journey);
        $this->assertSame(['Y', 'Y', 'HDFC'], [$this->flags()->pf_deduction, $this->flags()->tds_deduction, $this->flags()->bank_name], 'saving one flag touches no other');
    }

    public function test_a_save_without_an_employee_is_refused_and_writes_nothing(): void
    {
        $journey = $this->journeyOf(null);
        DB::table('tbluser')->where('id', self::EMPLOYEE)->update(['pf_deduction' => 'N']);

        $response = app(OnboardingWorkstreamController::class)->savePayroll($this->asHr('PUT', ['pf_deduction' => true]), $journey);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('no employee yet', $response->getData(true)['message']);
        $this->assertSame('N', $this->flags()->pf_deduction, 'nobody was written');
    }

    public function test_an_answer_that_is_not_a_boolean_is_refused(): void
    {
        $journey = $this->journeyOf(self::EMPLOYEE);

        $response = app(OnboardingWorkstreamController::class)->savePayroll($this->asHr('PUT', ['pf_deduction' => 'maybe']), $journey);

        $this->assertSame(422, $response->getStatusCode());
        $this->assertNull($this->flags()->pf_deduction);
    }

    // ── reading ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_encoding_a_column_may_hold_reads_as_Y_N_or_null(): void
    {
        $journey = $this->journeyOf(self::EMPLOYEE);
        $expected = [
            '1' => 'Y', 'Y' => 'Y', 'y' => 'Y', 'yes' => 'Y', 'Yes' => 'Y', 'TRUE' => 'Y', 'true' => 'Y', ' Y ' => 'Y',
            '0' => 'N', 'N' => 'N', 'n' => 'N', 'no' => 'N', 'No' => 'N', 'FALSE' => 'N', 'false' => 'N',
            '' => null, '  ' => null, 'maybe' => null, '2' => null, 'Y/N' => null,
        ];

        foreach ($expected as $stored => $read) {
            DB::table('tbluser')->where('id', self::EMPLOYEE)->update(['pf_deduction' => (string) $stored]);
            $this->assertSame($read, $this->payroll($journey)['fields']['pf_deduction'], 'the column holds ' . var_export((string) $stored, true));
        }

        DB::table('tbluser')->where('id', self::EMPLOYEE)->update(['pf_deduction' => null]);
        $this->assertNull($this->payroll($journey)['fields']['pf_deduction'], 'null stays null');
    }

    public function test_the_nine_live_rows_that_hold_a_1_read_as_eligible_without_a_row_being_changed(): void
    {
        $journey = $this->journeyOf(self::EMPLOYEE);
        DB::table('tbluser')->where('id', self::EMPLOYEE)->update(['pf_deduction' => '1', 'tds_deduction' => '1', 'pt_deduction' => '1']);

        $fields = $this->payroll($journey)['fields'];

        $this->assertSame(['Y', 'Y', 'Y'], [$fields['pf_deduction'], $fields['tds_deduction'], $fields['pt_deduction']]);
        $row = $this->flags();
        $this->assertSame(['1', '1', '1'], [$row->pf_deduction, $row->tds_deduction, $row->pt_deduction], 'reading never writes: no automatic data change');
    }

    public function test_flagOf_reads_real_booleans_and_numbers_too(): void
    {
        $this->assertSame('Y', OnboardingWorkstreamController::flagOf(true));
        $this->assertSame('N', OnboardingWorkstreamController::flagOf(false));
        $this->assertSame('Y', OnboardingWorkstreamController::flagOf(1));
        $this->assertSame('N', OnboardingWorkstreamController::flagOf(0));
        $this->assertNull(OnboardingWorkstreamController::flagOf(null));
        $this->assertNull(OnboardingWorkstreamController::flagOf(7));
    }

    // ── who may read and write ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_another_organisations_journey_is_a_404_for_a_read_and_for_a_save(): void
    {
        $theirs = $this->journeyOf(self::EMPLOYEE, self::OTHER_ORG);

        $read = app(OnboardingWorkstreamController::class)->show($this->asHr(), $theirs);
        $write = app(OnboardingWorkstreamController::class)->savePayroll($this->asHr('PUT', ['pf_deduction' => true]), $theirs);

        $this->assertSame(404, $read->getStatusCode());
        $this->assertSame(404, $write->getStatusCode());
        $this->assertNull($this->flags()->pf_deduction, 'nothing was written');
    }

    public function test_the_other_three_writers_of_the_workstreams_also_answer_404_for_a_journey_that_is_not_the_callers(): void
    {
        $theirs = $this->journeyOf(self::EMPLOYEE, self::OTHER_ORG);
        $controller = app(OnboardingWorkstreamController::class);

        // A JsonResponse is an object: the guard `!is_object($journey)` let these three carry on with a 404 as if it were a journey (an asset was even recorded against it).
        $this->assertSame(404, $controller->storeAsset($this->asHr('POST', ['asset_type' => 'laptop']), $theirs)->getStatusCode());
        $this->assertSame(404, $controller->storeBenefit($this->asHr('POST', ['benefit_type' => 'health']), $theirs)->getStatusCode());
        $this->assertSame(404, $controller->acknowledgePolicy($this->asHr('POST', ['policy_key' => 'handbook']), $theirs)->getStatusCode());
        $this->assertSame(404, $controller->savePayroll($this->asHr('PUT', ['bank_name' => 'HDFC']), 999999)->getStatusCode(), 'a journey that does not exist is the same answer');
        $this->assertSame(0, DB::table('talent_onboarding_assets')->count(), 'nothing was recorded');
    }

    public function test_an_employee_of_another_organisation_is_never_read_or_written_even_when_a_journey_points_at_one(): void
    {
        $this->finish7User(self::FOREIGN_EMPLOYEE, 'Zoya', ['sub_institute_id' => self::OTHER_ORG]);
        DB::table('tbluser')->where('id', self::FOREIGN_EMPLOYEE)->update(['pf_deduction' => 'N', 'bank_name' => 'Their bank']);
        $journey = $this->journeyOf(self::EMPLOYEE);
        DB::table('talent_onboarding_journeys')->where('id', $journey)->update(['employee_id' => self::FOREIGN_EMPLOYEE]);

        $this->assertSame([], $this->payroll($journey)['fields'], 'their row is not read');

        app(OnboardingWorkstreamController::class)->savePayroll($this->asHr('PUT', ['pf_deduction' => true, 'bank_name' => 'Ours']), $journey);

        $row = DB::table('tbluser')->where('id', self::FOREIGN_EMPLOYEE)->first(['pf_deduction', 'bank_name']);
        $this->assertSame(['N', 'Their bank'], [$row->pf_deduction, $row->bank_name], 'their row is not written');
    }

    // ── the salary structure fact ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_salary_structure_says_not_set_until_payroll_holds_one(): void
    {
        $journey = $this->journeyOf(self::EMPLOYEE);

        $this->assertSame(['exists' => false, 'latest_year' => null], $this->payroll($journey)['salary_structure']);
    }

    public function test_salary_structure_names_the_latest_year_and_ignores_deleted_rows_and_other_organisations(): void
    {
        $journey = $this->journeyOf(self::EMPLOYEE);
        DB::table('employee_salary_structures')->insert([
            ['sub_institute_id' => self::ORG, 'employee_id' => self::EMPLOYEE, 'year' => 2025, 'deleted_at' => null],
            ['sub_institute_id' => self::ORG, 'employee_id' => self::EMPLOYEE, 'year' => 2026, 'deleted_at' => null],
            ['sub_institute_id' => self::ORG, 'employee_id' => self::EMPLOYEE, 'year' => 2027, 'deleted_at' => self::NOW],
            ['sub_institute_id' => self::OTHER_ORG, 'employee_id' => self::EMPLOYEE, 'year' => 2030, 'deleted_at' => null],
            ['sub_institute_id' => self::ORG, 'employee_id' => self::REPORTING, 'year' => 2029, 'deleted_at' => null],
        ]);

        $this->assertSame(['exists' => true, 'latest_year' => 2026], $this->payroll($journey)['salary_structure']);
    }

    public function test_a_host_without_the_salary_structure_table_answers_not_set_and_does_not_fail(): void
    {
        $journey = $this->journeyOf(self::EMPLOYEE);
        Schema::drop('employee_salary_structures');

        $this->assertSame(['exists' => false, 'latest_year' => null], $this->payroll($journey)['salary_structure']);
    }

    public function test_a_journey_with_no_employee_has_no_salary_structure_to_speak_of(): void
    {
        $journey = $this->journeyOf(null);

        $payroll = $this->payroll($journey);

        $this->assertNull($payroll['employee_id']);
        $this->assertSame([], $payroll['fields']);
        $this->assertNull($payroll['salary_structure']);
        $this->assertFalse($payroll['complete']);
    }

    public function test_the_save_answers_with_the_salary_structure_too(): void
    {
        $journey = $this->journeyOf(self::EMPLOYEE);
        DB::table('employee_salary_structures')->insert(['sub_institute_id' => self::ORG, 'employee_id' => self::EMPLOYEE, 'year' => 2026, 'deleted_at' => null]);

        $response = app(OnboardingWorkstreamController::class)->savePayroll($this->asHr('PUT', ['bank_name' => 'HDFC']), $journey);

        $this->assertSame(['exists' => true, 'latest_year' => 2026], $response->getData(true)['data']['salary_structure']);
    }

    // ── the opt-in command ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @param array<string, ?string> $flags */
    private function person(int $id, array $flags, int $tenant = self::ORG): void
    {
        DB::table('tbluser')->where('id', $id)->exists()
            ? DB::table('tbluser')->where('id', $id)->update($flags + ['sub_institute_id' => $tenant])
            : $this->finish7User($id, 'P' . $id, $flags + ['sub_institute_id' => $tenant]);
    }

    public function test_the_command_is_a_dry_run_unless_told_to_apply(): void
    {
        $this->person(710, ['pf_deduction' => '1', 'tds_deduction' => 'Y', 'pt_deduction' => 'yes']);
        $this->person(711, ['pf_deduction' => '0', 'tds_deduction' => '', 'pt_deduction' => 'maybe']);

        $this->assertSame(0, Artisan::call('onboarding:normalise-payroll-flags'));

        $output = Artisan::output();
        $this->assertStringContainsString('Dry run', $output);
        $this->assertStringContainsString('pf_deduction', $output);
        $this->assertSame(['1', 'Y', 'yes'], array_values((array) DB::table('tbluser')->where('id', 710)->first(['pf_deduction', 'tds_deduction', 'pt_deduction'])), 'nothing was written');
    }

    public function test_apply_rewrites_only_what_it_can_read_and_a_second_run_changes_nothing(): void
    {
        $this->person(710, ['pf_deduction' => '1', 'tds_deduction' => 'Y', 'pt_deduction' => 'yes']);
        $this->person(711, ['pf_deduction' => '0', 'tds_deduction' => '', 'pt_deduction' => 'maybe']);
        $this->person(712, ['pf_deduction' => null, 'tds_deduction' => 'TRUE', 'pt_deduction' => 'n']);

        $this->assertSame(0, Artisan::call('onboarding:normalise-payroll-flags', ['--apply' => true]));
        $this->assertStringContainsString('Applied', Artisan::output());

        $read = fn (int $id) => array_values((array) DB::table('tbluser')->where('id', $id)->first(['pf_deduction', 'tds_deduction', 'pt_deduction']));
        $this->assertSame(['Y', 'Y', 'Y'], $read(710));
        $this->assertSame(['N', '', 'maybe'], $read(711), 'a blank and a value it cannot read are left alone');
        $this->assertSame([null, 'Y', 'N'], $read(712), 'a null is left alone');

        $before = [$read(710), $read(711), $read(712)];
        Artisan::call('onboarding:normalise-payroll-flags', ['--apply' => true]);
        $this->assertSame($before, [$read(710), $read(711), $read(712)], 'a second run changes nothing');
    }

    public function test_the_tenant_option_limits_what_is_rewritten(): void
    {
        $this->person(710, ['pf_deduction' => '1'], self::ORG);
        $this->person(713, ['pf_deduction' => '1'], self::OTHER_ORG);

        Artisan::call('onboarding:normalise-payroll-flags', ['--apply' => true, '--tenant' => self::ORG]);

        $this->assertSame('Y', DB::table('tbluser')->where('id', 710)->value('pf_deduction'));
        $this->assertSame('1', DB::table('tbluser')->where('id', 713)->value('pf_deduction'), 'the other organisation is not touched');
    }
}
