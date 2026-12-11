<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\PlanSettingsController;
use App\Support\Competency\PlanClosingSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsPlanClosingWorld;
use Tests\TestCase;

/**
 * The switch that makes a plan close only when the gap is met, and what the owner is told before turning it on (PL2b).
 *
 * The REAL controller (GET / PUT / preview) on in-memory sqlite, the REAL settings store, the REAL engine. Every save is read back through GET and through the table row, and the audit row
 * is SELECTed.
 *
 *  - OFF EVERYWHERE: a never-saved switch reads as off, for every organisation; a switch that cannot be read (no settings table) is off;
 *  - ON for one organisation only: the other organisation still reads off; saving the same value again changes nothing and logs nothing;
 *  - a bad value is a 422 that writes nothing, an empty body is refused, an unknown key never creates a stray setting;
 *  - the preview measures the organisation's own completed plans against the one engine, sends only SELECT statements, never touches the switch, and says in numbers how many "completed"
 *    plans did not actually close the gap.
 */
class PlanClosingSettingsTest extends TestCase
{
    use BuildsPlanClosingWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPlanClosingWorld();
        Carbon::setTestNow('2026-12-07 12:00:00');
        [$this->item] = $this->requirement(1, 'Negotiation', 3);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private int $item = 0;

    private function controller(int $caller, int $tenant = self::TENANT): PlanSettingsController
    {
        $controller = new class extends PlanSettingsController {
            public int $tenant = 0;

            public int $caller = 0;

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->tenant, 'user_id' => $this->caller];
            }
        };
        $controller->tenant = $tenant;
        $controller->caller = $caller;

        return $controller;
    }

    private function read(int $caller, int $tenant = self::TENANT): array
    {
        return $this->reply($this->controller($caller, $tenant)->show(Request::create('/x', 'GET')));
    }

    private function save(int $caller, array $body, int $tenant = self::TENANT): array
    {
        return $this->reply($this->controller($caller, $tenant)->update(Request::create('/x', 'PUT', $body)));
    }

    private function preview(int $caller, array $query = []): array
    {
        return $this->reply($this->controller($caller)->preview(Request::create('/x', 'GET', $query)));
    }

    private function storedRows(): array
    {
        return DB::table('s_competency_settings')->where('scope', 'plans')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    public function test_the_switch_is_on_by_default_for_the_automatic_loop(): void
    {
        $answer = $this->read(self::ADMIN)['body']['data'];

        $this->assertSame(['close_needs_gap_met' => true], $answer['settings']);
        $this->assertSame(['close_needs_gap_met' => true], $answer['defaults']);
        $this->assertSame('A plan closes only when the gap is met', $answer['labels']['close_needs_gap_met']);
        $this->assertTrue($answer['can_edit'], 'an administrator may change it');
        $this->assertFalse($this->read(self::MANAGER)['body']['data']['can_edit'], 'a reporting manager reads it and may not change it');
        $this->assertTrue(PlanClosingSettings::isOn(self::TENANT));
        $this->assertTrue(PlanClosingSettings::isOn(self::OTHER_TENANT));
        $this->assertSame([], $this->storedRows(), 'reading writes nothing');
    }

    public function test_saving_it_on_reads_back_for_that_organisation_only_with_one_audit_row(): void
    {
        $saved = $this->save(self::ADMIN, ['close_needs_gap_met' => false]);

        $this->assertSame(200, $saved['status'], json_encode($saved['body']));
        $this->assertFalse($saved['body']['data']['settings']['close_needs_gap_met']);
        $this->assertSame(['close_needs_gap_met'], $saved['body']['data']['changed']);

        $rows = $this->storedRows();
        $this->assertCount(1, $rows);
        $this->assertSame(self::TENANT, (int) $rows[0]['sub_institute_id']);
        $this->assertSame('plans', $rows[0]['scope']);
        $this->assertSame('0', $rows[0]['value']);
        $this->assertSame(self::ADMIN, (int) $rows[0]['created_by']);

        $this->assertFalse($this->read(self::MANAGER)['body']['data']['settings']['close_needs_gap_met'], 'read back through GET');
        $this->assertFalse(PlanClosingSettings::isOn(self::TENANT));
        $this->assertTrue(PlanClosingSettings::isOn(self::OTHER_TENANT), 'the other organisation keeps the automatic default');
        $this->assertTrue($this->read(self::OUTSIDER, self::OTHER_TENANT)['body']['data']['settings']['close_needs_gap_met']);

        $audit = DB::table('s_competency_activity_log')->where('action', 'updated_plan_settings')->get();
        $this->assertCount(1, $audit);
        $this->assertSame(self::ADMIN, (int) $audit[0]->user_id);
        $this->assertStringContainsString('Switched off closing a development plan only when the gap is met', $audit[0]->description);

        // the same value again: nothing changes, nothing is logged
        $again = $this->save(self::ADMIN, ['close_needs_gap_met' => false]);
        $this->assertSame([], $again['body']['data']['changed']);
        $this->assertCount(1, $this->storedRows());
        $this->assertCount(1, DB::table('s_competency_activity_log')->where('action', 'updated_plan_settings')->get());

        // and on again
        $off = $this->save(self::ADMIN, ['close_needs_gap_met' => true]);
        $this->assertTrue($off['body']['data']['settings']['close_needs_gap_met']);
        $this->assertTrue(PlanClosingSettings::isOn(self::TENANT));
        $this->assertCount(1, $this->storedRows(), 'the same row is updated, not duplicated');
        $this->assertCount(2, DB::table('s_competency_activity_log')->where('action', 'updated_plan_settings')->get());
    }

    public function test_a_bad_value_an_empty_body_and_an_unknown_key_write_nothing(): void
    {
        $bad = $this->save(self::ADMIN, ['close_needs_gap_met' => 'maybe']);
        $this->assertSame(422, $bad['status']);

        $empty = $this->save(self::ADMIN, []);
        $this->assertSame(422, $empty['status']);
        $this->assertStringContainsString('Nothing to save', $empty['body']['message']);

        $stray = $this->save(self::ADMIN, ['close_needs_gap_met' => true, 'something_else' => 'x', 'gate_on' => true]);
        $this->assertSame(200, $stray['status']);

        $this->assertCount(1, $this->storedRows(), 'only the one allowed key was ever written');
        $this->assertSame(0, DB::table('s_competency_settings')->where('key', 'something_else')->count());
        $this->assertSame(0, DB::table('s_competency_settings')->where('scope', 'approval')->count(), 'another scope\'s key sent here is ignored');
    }

    public function test_a_switch_that_cannot_be_read_keeps_the_safe_automatic_default(): void
    {
        $this->closeOnlyWhenGapMet();
        $this->assertTrue(PlanClosingSettings::isOn(self::TENANT));

        \Illuminate\Support\Facades\Schema::drop('s_competency_settings');

        $this->assertTrue(PlanClosingSettings::isOn(self::TENANT), 'no store: automatic evidence gate remains on');
    }

    public function test_the_preview_says_how_many_completed_plans_did_not_actually_close_the_gap_and_reads_only(): void
    {
        // five completed plans that name a competency: one really met, one a gap, one nobody rated, one an older skill, one with no person
        $this->rate(self::PERSON, $this->item, 4, 'manual', 999);
        $met = $this->planFor(['status' => 'completed', 'progress' => 100, 'title' => 'met']);
        $gapPerson = self::COLLEAGUE;
        $this->rate($gapPerson, $this->item, 2, 'manual', 999);
        $gap = $this->planFor(['status' => 'completed', 'progress' => 100, 'user_id' => $gapPerson, 'title' => 'gap']);
        $unrated = $this->planFor(['status' => 'completed', 'progress' => 100, 'user_id' => self::APPROVER, 'title' => 'unrated']);
        DB::table('s_users_skills')->insert(['id' => 9, 'sub_institute_id' => self::TENANT, 'title' => 'An older skill']);
        $skill = $this->planFor(['status' => 'completed', 'progress' => 100, 'competency_id' => 9, 'title' => 'skill-era']);
        $noPerson = $this->planFor(['status' => 'completed', 'progress' => 100, 'user_id' => null, 'title' => 'no person']);
        // not counted: an active plan, a completed plan with no competency, a completed plan of another organisation, a deleted one
        $this->planFor(['status' => 'active']);
        $this->planFor(['status' => 'completed', 'competency_id' => null]);
        $this->planFor(['status' => 'completed', 'sub_institute_id' => self::OTHER_TENANT]);
        $this->planFor(['status' => 'completed', 'deleted_at' => '2026-12-02 00:00:00']);

        $writes = [];
        DB::listen(function ($q) use (&$writes) {
            if (!preg_match('/^\s*(select|pragma)\b/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });

        $answer = $this->preview(self::MANAGER);

        $this->assertSame([], $writes, 'the preview sends SELECT statements and nothing else');
        $this->assertSame(200, $answer['status'], json_encode($answer['body']));
        $data = $answer['body']['data'];
        $this->assertSame(6, $data['completed_plans'], 'every completed plan of this organisation (not the other one, not the deleted one)');
        $this->assertSame(5, $data['completed_with_competency']);
        $this->assertSame(5, $data['checked']);
        $this->assertSame(['gap' => 1, 'met' => 1, 'unmeasured' => 3], $data['by_state']);
        $this->assertSame(4, $data['would_not_close']);
        $this->assertSame(2, $data['can_not_be_checked'], 'the older skill and the plan with no person; a person nobody has rated can still be rated, so is not counted here');
        $this->assertStringContainsString('does not change any plan that is already completed', $data['sentence']);
        $this->assertStringContainsString('4 would not have closed by themselves', $data['sentence']);

        $this->assertTrue(PlanClosingSettings::isOn(self::TENANT), 'the preview never touches the switch');
        $this->assertSame([], $this->storedRows());

        $this->assertSame(422, $this->preview(self::MANAGER, ['limit' => 0])['status']);
        $limited = $this->preview(self::MANAGER, ['limit' => 2])['body']['data'];
        $this->assertSame(2, $limited['checked']);
        $this->assertSame(5, $limited['completed_with_competency'], 'the total is still the whole organisation');
        $this->assertStringContainsString('Of the 2 checked (of 5)', $limited['sentence']);
    }

    public function test_the_preview_of_an_organisation_with_no_completed_plan_says_so(): void
    {
        $data = $this->preview(self::MANAGER)['body']['data'];

        $this->assertSame(0, $data['completed_with_competency']);
        $this->assertSame([], $data['by_state']);
        $this->assertStringContainsString('No completed plan names a competency', $data['sentence']);
    }
}
