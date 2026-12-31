<?php

namespace Tests\Feature\Talent;

use App\Domain\Audit\AuditCatalogue;
use App\Domain\Audit\AuditContext;
use App\Domain\Audit\AuditFacts;
use App\Domain\Audit\AuditSchema;
use App\Domain\Audit\LabelRegistry;
use App\Services\Attendance\ShiftSchema;
use App\Support\RoleKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsMyTalentWorld;
use Tests\Support\CreatesEventStore;
use Tests\TestCase;

/**
 * THE FIVE ENDPOINTS OF THE TWO DOORS (S2 / E, 30 Dec 2026), through the REAL route table, the real middleware stack and real Sanctum tokens, on the world of My Talent.
 *
 *   GET  api/offboarding/cases/{id}/access, .../handover          subject:hr_elevated   (HR, an executive, an auditor)
 *   POST api/offboarding/cases/{id}/access/{close-work|switch-off-login|restore}   subject:record_owners   (HR only)
 *
 * What is proved here, not in ExitAccessServiceTest: who may call, in which organisation, what the answer looks like (the contract in `Docs/week-2026-12-28/evidence-s2/e-contract.md`), and that
 * a button pressed on the screen leaves the rows the card then reads back.
 */
class ExitAccessEndpointsTest extends TestCase
{
    use BuildsMyTalentWorld;
    use CreatesEventStore;

    private int $hr;

    private int $auditor;

    private int $employee;

    private int $asha;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMyTalentWorld();
        $this->createEventStoreTable();

        foreach (['2027_01_15_090000_extend_g2g_event_for_audit', '2027_01_15_091000_create_g2g_audit_seal', '2027_01_29_110100_add_withdrawal_columns_to_talent_offboarding_cases', '2027_02_09_090000_add_access_doors_to_talent_offboarding_cases', '2027_01_22_100000_create_g2g_ms_policy_version_table'] as $file) {
            (require base_path("database/migrations/{$file}.php"))->up();
        }

        Schema::table('tbluser', function ($t) {
            $t->date('terminated_date')->nullable();
            $t->date('relieving_date')->nullable();
            $t->unsignedBigInteger('group_home_user_id')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('tbluserprofilemaster', function ($t) {
            $t->increments('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('name')->nullable();
            $t->string('role_key')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
        foreach ([[1, 'administrator'], [2, 'hr_manager'], [3, 'employee'], [4, 'auditor']] as [$id, $key]) {
            DB::table('tbluserprofilemaster')->insert(['id' => $id, 'sub_institute_id' => self::ORG, 'name' => ucfirst($key), 'role_key' => $key]);
        }
        // task, approvals and interviews tables are not part of this world: the handover reader must say 0 for a table a host does not have

        AuditSchema::flush();
        AuditCatalogue::flush();
        LabelRegistry::flush();
        AuditFacts::clear();
        AuditContext::beginRequest();
        ShiftSchema::flush();
        RoleKey::flushCache();
        config(['audit.spool_path' => storage_path('framework/testing/audit-spool-' . uniqid())]);

        $this->hr = $this->mtUser(['first_name' => 'Hema', 'last_name' => 'HR', 'user_profile_id' => 2]);
        $this->auditor = $this->mtUser(['first_name' => 'Aman', 'last_name' => 'Auditor', 'user_profile_id' => 4]);
        $this->employee = $this->mtUser(['first_name' => 'Ekta', 'last_name' => 'Employee', 'user_profile_id' => 3]);
        $this->asha = $this->mtUser(['first_name' => 'Asha', 'last_name' => 'Patel', 'user_profile_id' => 3, 'joined_date' => '2024-04-01']);
    }

    protected function tearDown(): void
    {
        $this->tearDownMyTalentWorld();
        ShiftSchema::flush();
        parent::tearDown();
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function as(int $user, string $verb, string $uri): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->mtToken($user), 'Accept' => 'application/json'])->json($verb, $uri);
    }

    private function exit(int $employee, string $lastDay = '2026-12-18', array $over = [], int $tenant = self::ORG): int
    {
        return $this->mtCase($employee, $over + ['last_working_day' => $lastDay], $tenant);
    }

    // ── wiring ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_five_routes_exist_and_carry_the_two_gates_of_the_rest_of_the_exit_case(): void
    {
        $expected = [
            ['GET', 'api/offboarding/cases/{id}/access', ['subject:hr_elevated']],
            ['GET', 'api/offboarding/cases/{id}/handover', ['subject:hr_elevated']],
            ['POST', 'api/offboarding/cases/{id}/access/close-work', ['subject:hr_elevated', 'subject:record_owners']],
            ['POST', 'api/offboarding/cases/{id}/access/switch-off-login', ['subject:hr_elevated', 'subject:record_owners']],
            ['POST', 'api/offboarding/cases/{id}/access/restore', ['subject:hr_elevated', 'subject:record_owners']],
        ];

        foreach ($expected as [$method, $uri, $gates]) {
            $found = null;
            foreach (Route::getRoutes() as $route) {
                if ($route->uri() === $uri && in_array($method, $route->methods(), true)) {
                    $found = $route;
                }
            }
            $this->assertNotNull($found, "{$method} {$uri} is registered");
            $middleware = $found->gatherMiddleware();
            $this->assertContains('api', $middleware, "{$method} {$uri} joins the api group");
            foreach ($gates as $gate) {
                $this->assertContains($gate, $middleware, "{$method} {$uri} is gated by {$gate}");
            }
            $this->assertSame('id', array_keys($found->wheres)[0] ?? null, 'the case id is a number only');
        }
    }

    // ── who may call ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_ordinary_employee_gets_nothing_not_even_a_read(): void
    {
        $case = $this->exit($this->asha);

        foreach ([['GET', "access"], ['GET', 'handover'], ['POST', 'access/close-work'], ['POST', 'access/switch-off-login'], ['POST', 'access/restore']] as [$verb, $tail]) {
            $this->as($this->employee, $verb, "/api/offboarding/cases/{$case}/{$tail}")->assertStatus(403);
        }
        $this->assertNull(DB::table('talent_offboarding_cases')->where('id', $case)->value('access_closed_at'));
        $this->assertNull(DB::table('tbluser')->where('id', $this->asha)->value('terminated_date'));
    }

    public function test_an_auditor_may_read_but_not_press(): void
    {
        $case = $this->exit($this->asha);

        $this->as($this->auditor, 'GET', "/api/offboarding/cases/{$case}/access")->assertOk()->assertJsonPath('data.available', true);
        $this->as($this->auditor, 'GET', "/api/offboarding/cases/{$case}/handover")->assertOk();

        foreach (['close-work', 'switch-off-login', 'restore'] as $button) {
            $this->as($this->auditor, 'POST', "/api/offboarding/cases/{$case}/access/{$button}")->assertStatus(403);
        }
        $this->assertNull(DB::table('tbluser')->where('id', $this->asha)->value('terminated_date'), 'nothing was changed');
    }

    public function test_another_organisations_case_is_a_404_on_all_five(): void
    {
        $theirs = $this->mtUser(['first_name' => 'Their', 'last_name' => 'Person'], self::OTHER_ORG);
        $case = $this->exit($theirs, '2026-12-18', [], self::OTHER_ORG);

        foreach ([['GET', 'access'], ['GET', 'handover'], ['POST', 'access/close-work'], ['POST', 'access/switch-off-login'], ['POST', 'access/restore']] as [$verb, $tail]) {
            $this->as($this->hr, $verb, "/api/offboarding/cases/{$case}/{$tail}")->assertStatus(404)->assertJsonPath('status', 0);
        }
        $this->assertNull(DB::table('tbluser')->where('id', $theirs)->value('terminated_date'));
    }

    public function test_an_unknown_case_is_a_404_and_a_word_is_not_a_case_id(): void
    {
        $this->as($this->hr, 'GET', '/api/offboarding/cases/9999/access')->assertStatus(404)->assertJsonPath('message', 'Exit case not found');
        $this->as($this->hr, 'GET', '/api/offboarding/cases/abc/access')->assertStatus(404);
    }

    // ── the card and the buttons ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_card_has_the_shape_of_the_contract(): void
    {
        $case = $this->exit($this->asha, '2026-12-18');

        $response = $this->as($this->hr, 'GET', "/api/offboarding/cases/{$case}/access");

        $response->assertOk()->assertJsonPath('status', 1);
        $data = $response->json('data');
        $this->assertSame(['case_id', 'available', 'person', 'exit_status', 'withdrawn', 'last_working_day', 'grace_days', 'payroll_note', 'work_access', 'login', 'restored_at', 'can', 'why_not'], array_keys($data));
        $this->assertSame(['state', 'enforced', 'closes_after', 'closed_at', 'closed_by'], array_keys($data['work_access']));
        $this->assertSame(['state', 'enforced', 'switches_off_after', 'closed_at', 'closed_by'], array_keys($data['login']));
        $this->assertSame(['close_work', 'switch_off_login', 'restore'], array_keys($data['can']));
        $this->assertSame('due', $data['work_access']['state']);
        $this->assertTrue($data['can']['close_work']);
    }

    public function test_a_press_changes_the_rows_and_the_card_reads_them_back(): void
    {
        $case = $this->exit($this->asha, '2026-12-18');

        $work = $this->as($this->hr, 'POST', "/api/offboarding/cases/{$case}/access/close-work");
        $work->assertOk()->assertJsonPath('status', 1);
        $this->assertSame('Work access closed for Asha Patel. They can still open their payslips and documents until 17 Jan 2027.', $work->json('message'));
        $this->assertSame('closed', $work->json('data.work_access.state'), 'the answer carries the fresh card');
        $this->assertSame('2026-12-18', DB::table('tbluser')->where('id', $this->asha)->value('terminated_date'));

        $login = $this->as($this->hr, 'POST', "/api/offboarding/cases/{$case}/access/switch-off-login");
        $login->assertOk();
        $this->assertSame('The login of Asha Patel is switched off.', $login->json('message'));
        $this->assertSame(0, (int) DB::table('tbluser')->where('id', $this->asha)->value('status'));

        $card = $this->as($this->hr, 'GET', "/api/offboarding/cases/{$case}/access")->json('data');
        $this->assertSame('closed', $card['work_access']['state']);
        $this->assertSame('off', $card['login']['state']);
        $this->assertSame('Hema HR', $card['login']['closed_by']);

        DB::table('talent_offboarding_cases')->where('id', $case)->update(['status' => 'Withdrawn']);
        $this->as($this->hr, 'POST', "/api/offboarding/cases/{$case}/access/restore")->assertOk()->assertJsonPath('message', 'Access restored for Asha Patel. They can sign in again.');
        $this->assertSame(1, (int) DB::table('tbluser')->where('id', $this->asha)->value('status'));
        $this->assertNull(DB::table('tbluser')->where('id', $this->asha)->value('terminated_date'));
    }

    public function test_a_refusal_is_a_422_with_one_plain_sentence(): void
    {
        $self = $this->exit($this->hr, '2026-12-18');

        $this->as($this->hr, 'POST', "/api/offboarding/cases/{$self}/access/close-work")
            ->assertStatus(422)->assertJson(['status' => 0, 'message' => 'You cannot close your own access.']);

        $early = $this->exit($this->asha, '2026-12-28');
        $this->as($this->hr, 'POST', "/api/offboarding/cases/{$early}/access/switch-off-login")
            ->assertStatus(422)->assertJsonPath('message', 'The last working day (28 Dec 2026) has not passed yet. Change the last working day if access should close sooner.');

        $this->as($this->hr, 'POST', "/api/offboarding/cases/{$early}/access/restore")
            ->assertStatus(422)->assertJsonPath('message', 'This exit has not been withdrawn, so access cannot be restored.');
    }

    // ── the handover list ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_handover_list_has_the_four_rows_of_the_contract_and_says_zero_for_what_a_host_does_not_have(): void
    {
        $case = $this->exit($this->asha);
        $boss = $this->mtUser(['first_name' => 'Bina', 'last_name' => 'Boss', 'user_profile_id' => 3]);
        DB::table('tbluser')->whereIn('id', [$this->employee, $boss])->update(['reporting_manager_id' => $this->asha]);

        $data = $this->as($this->hr, 'GET', "/api/offboarding/cases/{$case}/handover")->assertOk()->json('data');

        $this->assertSame(['id' => $this->asha, 'name' => 'Asha Patel'], $data['person']);
        $this->assertSame(['tasks', 'reports', 'interviews', 'approvals'], array_column($data['rows'], 'key'));
        $byKey = array_column($data['rows'], null, 'key');

        $this->assertSame(0, $byKey['tasks']['count'], 'no task table on this host: a count of 0, not an error');
        $this->assertSame('/api/task-management/workspace/bulk/reassign', $byKey['tasks']['reassign']['path']);
        $this->assertSame(2, $byKey['reports']['count'], 'two current people report to them');
        $this->assertSame('/api/reporting-line/bulk', $byKey['reports']['reassign']['path']);
        $this->assertSame(['Bina Boss', 'Ekta Employee'], collect($byKey['reports']['items'])->pluck('title')->sort()->values()->all());
        $this->assertSame(0, $byKey['interviews']['count']);
        $this->assertFalse($byKey['interviews']['can_reassign'], 'a panel is changed on the interview itself');
        $this->assertSame('Change the interviewer on each interview, in Interviews.', $byKey['interviews']['note']);
        $this->assertSame([], $byKey['tasks']['ids']);
        $this->assertEqualsCanonicalizing([$boss, $this->employee], $byKey['reports']['ids'], 'every id the hand-over button needs');
        $this->assertFalse($byKey['approvals']['can_reassign']);
        $this->assertSame('Nobody can decide these as this person once work access closes. An administrator can still decide them.', $byKey['approvals']['note']);
    }

    public function test_the_handover_list_leaves_out_a_report_who_has_left_too(): void
    {
        $case = $this->exit($this->asha);
        $gone = $this->mtUser(['first_name' => 'Gina', 'last_name' => 'Gone', 'user_profile_id' => 3, 'reporting_manager_id' => $this->asha, 'terminated_date' => '2026-12-01']);
        $stays = $this->mtUser(['first_name' => 'Sam', 'last_name' => 'Stays', 'user_profile_id' => 3, 'reporting_manager_id' => $this->asha]);

        $reports = collect($this->as($this->hr, 'GET', "/api/offboarding/cases/{$case}/handover")->json('data.rows'))->firstWhere('key', 'reports');

        $this->assertSame(1, $reports['count']);
        $this->assertSame($stays, $reports['items'][0]['id']);
        $this->assertNotContains($gone, array_column($reports['items'], 'id'));
    }
}
