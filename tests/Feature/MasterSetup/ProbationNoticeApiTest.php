<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\MasterSetup\Areas\LeavePolicyArea;
use App\Domain\MasterSetup\Areas\ProbationNoticeArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\TenantClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\MasterSetup\TestPolicyArea;
use Tests\TestCase;

/**
 * "Probation and notice" through the REAL Master Setup routes, real tokens and the real rights matrix (in-memory sqlite): who sees it, how it is saved and read back, the audit in
 * words, the levels, and the preview. The module of this area is Talent; `test.policy` stands in for the Leave policy, whose module is HRMS.
 */
class ProbationNoticeApiTest extends TestCase
{
    use BuildsMasterSetupWorld;

    private const KEY = 'people.probation_notice';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMasterSetupWorld();
        config(['master_setup.areas' => [ProbationNoticeArea::class, TestPolicyArea::class]]);
    }

    protected function tearDown(): void
    {
        $this->tearDownMasterSetupWorld();
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function org(array $payload, array $extra = []): array
    {
        return ['scope_type' => 'organisation', 'scope_id' => '', 'state' => 'set', 'payload' => $payload] + $extra;
    }

    private function plus(int $days): string
    {
        return CarbonImmutable::parse(TenantClock::today(self::T))->addDays($days)->toDateString();
    }

    // ── who sees it ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_leave_policy_belongs_to_hrms_and_this_area_to_talent(): void
    {
        $this->assertSame('hrms', (new LeavePolicyArea())->module());
        $this->assertSame('talent', (new ProbationNoticeArea())->module());
    }

    public function test_a_person_with_only_the_talent_row_sees_this_area_and_not_an_hrms_one(): void
    {
        $talent = $this->person('hr_manager', ['talent' => ['view', 'edit']]);

        $list = $this->ms('GET', '/areas', $talent)->assertOk();
        $this->assertSame([self::KEY], array_column($list->json('data.areas'), 'key'));
        $list->assertJsonPath('data.areas.0.module', 'talent')->assertJsonPath('data.areas.0.title', 'Probation and notice')->assertJsonPath('data.areas.0.can_edit', true);

        $this->ms('GET', '/areas?module=talent', $talent)->assertOk()->assertJsonCount(1, 'data.areas');
        $this->ms('GET', '/areas?module=hrms', $talent)->assertStatus(403);   // the door of the HRMS slice is the HRMS row, which this person does not hold
        $this->ms('GET', '/areas/test.policy', $talent)->assertStatus(403);
        $this->ms('GET', '/areas/' . self::KEY, $talent)->assertOk();
    }

    public function test_a_person_with_only_the_hrms_row_does_not_see_this_area_and_cannot_save_it(): void
    {
        $hr = $this->person('hr_manager', ['hrms' => ['view', 'edit']]);

        $list = $this->ms('GET', '/areas', $hr)->assertOk();
        $this->assertSame(['test.policy'], array_column($list->json('data.areas'), 'key'));
        $this->ms('GET', '/areas/' . self::KEY, $hr)->assertStatus(403);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $hr, $this->org(['probation_months' => 6, 'notice_days' => 30]))->assertStatus(403);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_no_token_is_refused(): void
    {
        $this->json('GET', '/api/platform/master-setup/areas/' . self::KEY)->assertStatus(401);
        $this->json('POST', '/api/platform/master-setup/areas/' . self::KEY . '/versions', $this->org(['probation_months' => 6, 'notice_days' => 30]))->assertStatus(401);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_a_talent_viewer_can_read_but_not_save_and_a_stranger_is_refused(): void
    {
        $viewer = $this->person('hr_executive', ['talent' => ['view']]);
        $this->ms('GET', '/areas/' . self::KEY, $viewer)->assertOk()->assertJsonPath('data.can_edit', false);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $viewer, $this->org(['probation_months' => 6, 'notice_days' => 30]))->assertStatus(403);

        $nobody = $this->person('employee', []);
        $this->ms('GET', '/areas/' . self::KEY, $nobody)->assertStatus(403);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    // ── reading the area ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_area_describes_itself_to_the_screen(): void
    {
        $admin = $this->msAdmin();
        $sales = $this->department(self::T, 'Sales');

        $show = $this->ms('GET', '/areas/' . self::KEY, $admin)->assertOk();
        $show->assertJsonPath('data.key', self::KEY)->assertJsonPath('data.module', 'talent')->assertJsonPath('data.title', 'Probation and notice')
            ->assertJsonPath('data.scopes', ['organisation', 'department', 'grade', 'category', 'employee'])   // the grade level was added on 24 Dec 2026; it used to be organisation, department, category, employee
            ->assertJsonPath('data.live', null)
            ->assertJsonPath('data.levels', [])
            ->assertJsonPath('data.has_organisation_policy', false)
            ->assertJsonPath('data.presets', [])
            ->assertJsonPath('data.pickers.departments.0.id', $sales)
            ->assertJsonPath('data.pickers.category_field', false);
        $this->assertSame(['probation_months', 'notice_days'], array_column($show->json('data.settings'), 'key'));
        $this->assertSame([null, 30], array_column($show->json('data.settings'), 'default'));
    }

    // ── saving ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_save_is_stored_in_words_read_back_and_listed_with_its_headline(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['probation_months' => '6', 'notice_days' => '45']))
            ->assertStatus(201)
            ->assertJsonPath('data.applies_to', 'everyone')
            ->assertJsonPath('data.version.payload', ['probation_months' => 6, 'notice_days' => 45])
            ->assertJsonPath('data.sentences.0.sentence', 'New joiners are on probation for 6 months.')
            ->assertJsonPath('data.sentences.1.sentence', 'Notice period: 45 days.');

        $row = DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->first();
        $this->assertSame('{"probation_months":6,"notice_days":45}', $row->payload, 'whole numbers, in this order, nothing else');

        $list = $this->ms('GET', '/areas', $admin)->assertOk();
        $list->assertJsonPath('data.areas.0.key', self::KEY)->assertJsonPath('data.areas.0.status', 'customised')->assertJsonPath('data.areas.0.live', null)
            ->assertJsonPath('data.areas.0.headline', 'New joiners are on probation for 6 months.')->assertJsonPath('data.areas.0.more', 1);
    }

    public function test_an_empty_probation_box_is_saved_as_no_length_and_said_so(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['probation_months' => '', 'notice_days' => 30]))
            ->assertStatus(201)
            ->assertJsonPath('data.version.payload', ['probation_months' => null, 'notice_days' => 30])
            ->assertJsonPath('data.sentences.0.sentence', 'No probation length is set: HR types the dates.')
            ->assertJsonPath('data.sentences.1.sentence', 'Notice period: 30 days.');
    }

    public function test_a_wrong_value_gets_a_sentence_next_to_its_own_box_and_nothing_is_written(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['probation_months' => 99, 'notice_days' => 400, 'sneaky' => 'x']))
            ->assertStatus(422)
            ->assertJsonPath('errors.probation_months', 'Enter a whole number of months from 1 to 24, or leave it empty if HR types the dates.')
            ->assertJsonPath('errors.notice_days', 'Enter the days of notice, a whole number from 0 to 365.')
            ->assertJsonPath('errors.sneaky', 'This is not a setting of probation and notice.');
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['probation_months' => 6]))->assertStatus(422)->assertJsonPath('errors.notice_days', 'Enter the days of notice, a whole number from 0 to 365.');

        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count(), 'a refused save leaves no audit row');
    }

    public function test_every_save_is_audited_in_the_words_a_person_reads(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['probation_months' => 3, 'notice_days' => 30]))->assertStatus(201);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['probation_months' => 6, 'notice_days' => 45]))->assertStatus(201);

        $events = DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame($admin['id'], (int) $events[1]->actor_id);

        $joined = json_encode(DB::table('g2g_audit_change')->where('event_id', $events[1]->id)->get());
        $this->assertStringContainsString('New joiners are on probation for 3 months.', $joined, 'what it said');
        $this->assertStringContainsString('New joiners are on probation for 6 months.', $joined, 'what it says now');
        $this->assertStringContainsString('Notice period: 45 days.', $joined);
    }

    // ── levels ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_department_a_person_and_the_organisation_each_resolve_in_order_through_the_real_facts(): void
    {
        $admin = $this->msAdmin();
        $sales = $this->department(self::T, 'Sales');
        $priya = $this->employee(self::T, ['first_name' => 'Priya', 'last_name' => 'Shah', 'department_id' => $sales]);
        $ravi = $this->employee(self::T, ['first_name' => 'Ravi', 'last_name' => 'Shah']);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['probation_months' => 6, 'notice_days' => 30]))->assertStatus(201);

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, ['scope_type' => 'department', 'scope_id' => (string) $sales, 'state' => 'set', 'payload' => ['probation_months' => 3, 'notice_days' => 15]])
            ->assertStatus(201)->assertJsonPath('data.applies_to', 'the Sales department');
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, ['scope_type' => 'employee', 'scope_id' => (string) $ravi, 'state' => 'set', 'payload' => ['probation_months' => null, 'notice_days' => 90]])
            ->assertStatus(201)->assertJsonPath('data.applies_to', 'Ravi Shah');

        $this->ms('GET', "/areas/" . self::KEY . "/resolve?user_id={$priya}", $admin)->assertOk()->assertJsonPath('data.source', 'department')
            ->assertJsonPath('data.version.payload.probation_months', 3)->assertJsonPath('data.sentences.1.sentence', 'Notice period: 15 days.');
        $this->ms('GET', "/areas/" . self::KEY . "/resolve?user_id={$ravi}", $admin)->assertOk()->assertJsonPath('data.source', 'employee')
            ->assertJsonPath('data.sentences.0.sentence', 'No probation length is set: HR types the dates.');

        $this->assertSame(1, $this->ms('GET', '/areas/' . self::KEY . '/impact?scope_type=department&scope_id=' . $sales, $admin)->json('data.people'));
    }

    public function test_one_organisation_never_reaches_anothers_department_or_person_or_policy(): void
    {
        $one = $this->msAdmin(self::T);
        $two = $this->msAdmin(self::T2);
        $salesTwo = $this->department(self::T2, 'Sales');
        $personTwo = $this->employee(self::T2);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $two, $this->org(['probation_months' => 24, 'notice_days' => 365]))->assertStatus(201);

        $this->ms('GET', '/areas', $one)->assertOk()->assertJsonPath('data.areas.0.status', 'not_set_up');
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $one, ['scope_type' => 'department', 'scope_id' => (string) $salesTwo, 'state' => 'set', 'payload' => ['probation_months' => 1, 'notice_days' => 1]])->assertStatus(404);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $one, ['scope_type' => 'employee', 'scope_id' => (string) $personTwo, 'state' => 'set', 'payload' => ['probation_months' => 1, 'notice_days' => 1]])->assertStatus(404);
        $this->ms('GET', '/areas/' . self::KEY . "/resolve?user_id={$personTwo}", $one)->assertStatus(404);
        $this->ms('POST', '/areas/' . self::KEY . '/preview', $one, ['payload' => ['probation_months' => 6, 'notice_days' => 30], 'user_id' => $personTwo])->assertStatus(404);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->count());
    }

    public function test_a_level_this_area_does_not_give_is_refused(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, ['scope_type' => 'branch', 'scope_id' => '1', 'state' => 'set', 'payload' => ['probation_months' => 6, 'notice_days' => 30]])->assertStatus(422);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_works_out_the_dates_with_the_functions_the_modules_use_and_writes_nothing(): void
    {
        $admin = $this->msAdmin();
        $ravi = $this->employee(self::T, ['first_name' => 'Ravi', 'last_name' => 'Shah']);

        $typical = $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['probation_months' => '6', 'notice_days' => '30'], 'as_of' => '2026-12-20'])->assertOk();
        $typical->assertJsonPath('data.payload', ['probation_months' => 6, 'notice_days' => 30])
            ->assertJsonPath('data.sentences.0.sentence', 'New joiners are on probation for 6 months.')
            ->assertJsonPath('data.person.typical', true)
            ->assertJsonPath('data.person.person', null)
            ->assertJsonPath('data.person.probation', ['months' => 6, 'joining' => '2027-01-01', 'ends' => '2027-06-30'])
            ->assertJsonPath('data.person.notice', ['days' => 30, 'notice_date' => '2026-12-20', 'last_working_day' => '2027-01-19'])
            ->assertJsonPath('data.person.lines.probation', 'Someone who joins on 1 Jan 2027 is on probation until 30 Jun 2027.')
            ->assertJsonPath('data.person.lines.notice', 'Someone who gives notice on 20 Dec 2026 leaves on 19 Jan 2027.');

        $named = $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['probation_months' => 3, 'notice_days' => 60], 'user_id' => $ravi, 'as_of' => '2027-03-01'])->assertOk();
        $named->assertJsonPath('data.person.typical', false)->assertJsonPath('data.person.person', ['id' => $ravi, 'name' => 'Ravi Shah'])
            ->assertJsonPath('data.person.lines.notice', 'Someone who gives notice on 1 Mar 2027 leaves on 30 Apr 2027.');

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['probation_months' => 0, 'notice_days' => 30]])->assertStatus(422)->assertJsonStructure(['errors' => ['probation_months']]);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count());
    }

    // ── the route of the second reader ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_notice_default_route_exists_in_master_setups_own_route_file_with_the_offboarding_read_gate(): void
    {
        $route = Route::getRoutes()->getByName('offboarding.notice-default');

        $this->assertNotNull($route, 'GET api/offboarding/notice-default is registered');
        $this->assertSame('api/offboarding/notice-default', $route->uri());
        $this->assertSame(['GET', 'HEAD'], $route->methods());
        $this->assertContains('subject:hr_elevated', $route->gatherMiddleware(), 'the gate of the other offboarding reads');
        $this->assertStringEndsWith('Offboarding\NoticeDefaultController@show', $route->getActionName());
    }
}
