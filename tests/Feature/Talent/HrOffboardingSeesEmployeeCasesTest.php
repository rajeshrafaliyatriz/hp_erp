<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\Api\Me\MyTalentController;
use App\Http\Controllers\Api\Offboarding\OffboardingController;
use App\Models\talent\OffboardingCase;
use App\Services\Talent\OffboardingCaseFactory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsMyTalentWorld;
use Tests\TestCase;

/**
 * The HR Offboarding centre and an Employee's own resignation agree on what an exit case is (21 Dec 2026).
 *
 * The table holds two vocabularies: the centre's own words ('Notice Period', exit type 'voluntary') and the model's ('initiated', 'resignation'). An Employee files and withdraws a
 * resignation through My Talent in the model's words, so the centre has to place it in ITS columns and totals, must not let anybody have two open cases, and must not keep treating a
 * withdrawn resignation ('cancelled') as live: before, any status other than 'Closed' counted as open, so a withdrawn person could never be given a new exit.
 */
class HrOffboardingSeesEmployeeCasesTest extends TestCase
{
    use BuildsMyTalentWorld;

    private int $hr;

    private int $asha;

    private int $ravi;

    private int $meera;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMyTalentWorld();

        $this->hr = $this->mtUser(['first_name' => 'Hema', 'last_name' => 'HR']);
        $this->asha = $this->mtUser(['first_name' => 'Asha', 'last_name' => 'Patel', 'department_id' => 11]);
        $this->ravi = $this->mtUser(['first_name' => 'Ravi', 'last_name' => 'Shah', 'department_id' => 11]);
        $this->meera = $this->mtUser(['first_name' => 'Meera', 'last_name' => 'Joshi', 'department_id' => 12]);
    }

    protected function tearDown(): void
    {
        $this->tearDownMyTalentWorld();
        parent::tearDown();
    }

    /** One call of an HR centre endpoint as a person; returns [http status, decoded body]. @param array<string, mixed> $query */
    private function hr(string $method, string $verb = 'GET', array $query = [], mixed ...$arguments): array
    {
        $request = Request::create('/api/offboarding/x', $verb, $query);
        $request->headers->set('Accept', 'application/json');
        $request->headers->set('Authorization', 'Bearer ' . $this->mtToken($this->hr));

        $response = app(OffboardingController::class)->{$method}($request, ...$arguments);

        return [$response->getStatusCode(), json_decode($response->getContent(), true)];
    }

    private function filedResignation(int $employeeId, string $status = 'initiated'): int
    {
        return $this->mtCase($employeeId, ['exit_type' => 'resignation', 'status' => $status]);
    }

    public function test_the_centre_lists_an_employee_filed_resignation_in_its_own_words(): void
    {
        $this->filedResignation($this->asha);

        [$status, $body] = $this->hr('index');
        $rows = $body['data'];

        $this->assertSame(200, $status);
        $this->assertCount(1, $rows);
        $this->assertSame('Resignation Submitted', $rows[0]['status'], 'the first column of the centre\'s board');
        $this->assertSame('voluntary', $rows[0]['exitType']);
    }

    public function test_the_centre_hides_a_withdrawn_resignation_everywhere(): void
    {
        $this->filedResignation($this->asha, 'cancelled');
        $this->mtCase($this->ravi);

        [, $list] = $this->hr('index');
        $rows = $list['data'];
        [, $kpis] = $this->hr('overview');

        $this->assertCount(1, $rows, 'only the live case is listed');
        $this->assertSame('Ravi Shah', $rows[0]['employee']['name']);
        $this->assertSame(1, $kpis['data']['totals']['total_exits'], 'a withdrawn resignation is in nobody\'s totals');
    }

    public function test_the_resignations_total_counts_both_spellings_of_a_voluntary_exit(): void
    {
        $this->filedResignation($this->asha);
        $this->mtCase($this->ravi, ['exit_type' => 'voluntary', 'status' => 'Notice Period']);
        $this->mtCase($this->meera, ['exit_type' => 'involuntary', 'status' => 'notice-period']);

        [, $kpis] = $this->hr('overview');
        $totals = $kpis['data']['totals'];

        $this->assertSame(3, $totals['total_exits']);
        $this->assertSame(2, $totals['resignations'], 'Asha\'s own resignation and Ravi\'s HR-logged one; Meera\'s is involuntary');
        $this->assertSame(2, $totals['notice_period'], '"Notice Period" and "notice-period" are the same stage');
    }

    public function test_a_person_with_a_live_case_is_not_offered_for_a_second_exit_but_a_withdrawn_one_is(): void
    {
        $this->filedResignation($this->asha);
        $this->filedResignation($this->ravi, 'cancelled');

        [, $filters] = $this->hr('filters');
        $offered = array_column($filters['data']['employees'], 'value');

        $this->assertNotContains((string) $this->asha, $offered, 'Asha has an open resignation');
        $this->assertContains((string) $this->ravi, $offered, 'Ravi withdrew his: he can be given a new exit');
        $this->assertContains((string) $this->meera, $offered);
    }

    public function test_hr_cannot_open_a_second_case_for_a_person_who_has_filed_a_resignation_but_can_after_a_withdrawal(): void
    {
        $this->filedResignation($this->asha);
        $this->filedResignation($this->ravi, 'cancelled');
        $body = ['exit_type' => 'involuntary', 'exit_reason' => 'Involuntary/Termination', 'notice_date' => '2026-12-21', 'last_working_day' => '2027-01-21'];

        [$refused] = $this->hr('store', 'POST', $body + ['employee_id' => $this->asha]);
        [$allowed] = $this->hr('store', 'POST', $body + ['employee_id' => $this->ravi]);

        $this->assertSame(400, $refused);
        $this->assertSame(201, $allowed);
        $this->assertSame(2, DB::table('talent_offboarding_cases')->where('employee_id', $this->ravi)->count(), 'the withdrawn row stays as history; the new case is its own row');
    }

    public function test_the_probation_path_reuses_an_open_case_but_opens_a_new_one_after_a_withdrawal(): void
    {
        $open = $this->filedResignation($this->asha);
        $withdrawn = $this->filedResignation($this->ravi, 'cancelled');

        $probation = ['exit_type' => 'involuntary', 'exit_reason' => 'Probation not confirmed', 'notice_date' => '2026-12-21', 'last_working_day' => '2026-12-21'];
        $reused = app(OffboardingCaseFactory::class)->open(self::ORG, $this->asha, null, $probation, 'Probation not confirmed');
        $fresh = app(OffboardingCaseFactory::class)->open(self::ORG, $this->ravi, null, $probation, 'Probation not confirmed');

        $this->assertSame($open, $reused['case_id']);
        $this->assertFalse($reused['created']);
        $this->assertTrue($fresh['created']);
        $this->assertNotSame($withdrawn, $fresh['case_id']);
    }

    public function test_hr_moves_a_filed_resignation_forward_and_then_the_employee_can_no_longer_withdraw_it(): void
    {
        $id = $this->filedResignation($this->asha);

        [$moved] = $this->hr('updateStatus', 'POST', ['status' => 'Notice Period'], $id);
        [, $mine] = $this->mtCall('exit', $this->asha);

        $this->assertSame(200, $moved);
        $this->assertSame('Notice Period', DB::table('talent_offboarding_cases')->where('id', $id)->value('status'));
        $this->assertFalse($mine['data']['can_withdraw'], 'once HR has acknowledged it, only HR can change it');
    }

    public function test_hr_cannot_move_a_withdrawn_resignation_to_another_stage(): void
    {
        $id = $this->filedResignation($this->asha, 'cancelled');

        [$status, $body] = $this->hr('updateStatus', 'POST', ['status' => 'Notice Period'], $id);

        $this->assertSame(422, $status);
        $this->assertStringContainsString('withdrawn', $body['message']);
        $this->assertSame('cancelled', DB::table('talent_offboarding_cases')->where('id', $id)->value('status'));
    }

    public function test_the_words_helpers_agree_with_the_centres_columns(): void
    {
        $this->assertSame('Resignation Submitted', OffboardingCase::hrStatus('initiated'));
        $this->assertSame('Resignation Submitted', OffboardingCase::hrStatus(null), 'an empty status has always read as a submitted resignation');
        $this->assertSame('Awaiting F&F', OffboardingCase::hrStatus('awaiting-fnf'));
        $this->assertSame('Closed', OffboardingCase::hrStatus('Closed'));
        $this->assertSame('voluntary', OffboardingCase::hrExitType('resignation'));
        $this->assertSame('involuntary', OffboardingCase::hrExitType('involuntary'));
        $this->assertEqualsCanonicalizing(['Notice Period', 'notice-period'], OffboardingCase::spellings('Notice Period'));
    }
}
