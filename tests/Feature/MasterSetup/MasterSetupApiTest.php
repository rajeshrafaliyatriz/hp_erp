<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\TenantClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Master Setup API through the REAL routes, real tokens and the real rights matrix, on the in-memory sqlite database.
 * What it pins: who may read and who may change; that one organisation never sees or reaches another's; that a policy is superseded and never edited; that nothing starts in the past;
 * that an unfinished area is invisible; that every save is audited in words. (sqlite proves the logic; MariaDB locking is `MasterSetupMariaDbTest`.)
 */
class MasterSetupApiTest extends TestCase
{
    use BuildsMasterSetupWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMasterSetupWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownMasterSetupWorld();
        parent::tearDown();
    }

    private function today(int $org = self::T): string
    {
        return TenantClock::today($org);
    }

    private function plus(int $days, int $org = self::T): string
    {
        return CarbonImmutable::parse($this->today($org))->addDays($days)->toDateString();
    }

    /** @return array<string, mixed> */
    private function org(array $payload, array $extra = []): array
    {
        return ['scope_type' => 'organisation', 'scope_id' => '', 'state' => 'set', 'payload' => $payload] + $extra;
    }

    // ── who gets in ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_no_token_is_refused(): void
    {
        $this->json('GET', '/api/platform/master-setup/areas')->assertStatus(401);
        $this->json('POST', '/api/platform/master-setup/areas/test.policy/versions', $this->org(['amount' => 5]))->assertStatus(401);
    }

    public function test_a_person_with_no_right_at_all_is_refused(): void
    {
        $nobody = $this->person('employee', []);
        $this->ms('GET', '/areas', $nobody)->assertStatus(403);
        $this->ms('GET', '/areas/test.policy', $nobody)->assertStatus(403);
    }

    public function test_an_administrator_with_no_organisation_is_refused_everywhere(): void
    {
        $lost = $this->person('administrator', [], self::T, ['sub_institute_id' => null]);
        $this->grantMs($lost, ['view', 'edit'], self::T);

        // The platform's own scope middleware refuses first (422 "no organisation scope"); my actor refuses (401) if a request ever got past it. Either way: nothing is read or written.
        foreach ([$this->ms('GET', '/areas', $lost), $this->ms('POST', '/areas/test.policy/versions', $lost, $this->org(['amount' => 5]))] as $response) {
            $this->assertContains($response->getStatusCode(), [401, 403, 422], 'refused: ' . $response->getContent());
        }
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_a_database_error_never_shows_the_caller_any_sql(): void
    {
        $admin = $this->msAdmin();
        DB::statement('DROP TABLE hrms_departments');   // the people search joins it: a real QueryException

        $response = $this->ms('GET', '/people?q=a', $admin);
        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringNotContainsString('SQLSTATE', (string) $response->getContent());
        $this->assertStringNotContainsString('hrms_departments', (string) $response->getContent());
    }

    public function test_a_view_only_person_can_read_but_not_write(): void
    {
        $viewer = $this->person('hr_manager', ['hrms' => ['view']]);

        $this->ms('GET', '/areas', $viewer)->assertOk()->assertJsonPath('data.areas.0.key', 'test.policy')->assertJsonPath('data.areas.0.can_edit', false);
        $this->ms('POST', '/areas/test.policy/versions', $viewer, $this->org(['amount' => 5]))->assertStatus(403);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_a_right_on_another_module_does_not_open_this_modules_area(): void
    {
        $talent = $this->person('hr_manager', ['talent' => ['view', 'edit']]);

        // The route gate is only a door: with no ?module= it admits a holder of the verb on ANY module row. The area asks again.
        $this->ms('GET', '/areas', $talent)->assertOk()->assertJsonCount(0, 'data.areas');
        $this->ms('GET', '/areas/test.policy', $talent)->assertStatus(403);
        $this->ms('POST', '/areas/test.policy/versions', $talent, $this->org(['amount' => 5]))->assertStatus(403);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_the_module_row_alone_is_enough_for_that_modules_area(): void
    {
        $hrManager = $this->person('hr_manager', ['hrms' => ['view', 'edit']]);

        $this->ms('POST', '/areas/test.policy/versions', $hrManager, $this->org(['amount' => 5]))->assertStatus(201);
    }

    // ── whole or absent ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_unfinished_area_is_invisible_to_everyone_including_administrators(): void
    {
        $admin = $this->msAdmin();

        $this->ms('GET', '/areas', $admin)->assertOk()->assertJsonCount(1, 'data.areas')->assertJsonPath('data.areas.0.key', 'test.policy');
        $this->ms('GET', '/areas/test.unfinished', $admin)->assertStatus(404);
        $this->ms('POST', '/areas/test.unfinished/versions', $admin, $this->org(['x' => 1]))->assertStatus(404);
        $this->ms('GET', '/areas/does.not.exist', $admin)->assertStatus(404);
    }

    // ── saving: superseded, never edited ─────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_change_is_a_new_version_and_the_old_one_is_kept(): void
    {
        $admin = $this->msAdmin();

        $first = $this->ms('POST', '/areas/test.policy/versions', $admin, $this->org(['amount' => 10], ['note' => 'first']));
        $first->assertStatus(201)->assertJsonPath('data.version.version', 1)->assertJsonPath('data.applies_to', 'everyone')
            ->assertJsonPath('data.sentences.0.sentence', 'Everyone gets 10 days.');

        $this->ms('POST', '/areas/test.policy/versions', $admin, $this->org(['amount' => 12]))->assertStatus(201)->assertJsonPath('data.version.version', 2);

        $history = $this->ms('GET', '/areas/test.policy/history?scope_type=organisation', $admin)->assertOk();
        $this->assertSame([2, 1], array_column($history->json('data'), 'version'));
        $this->assertSame(10.0, (float) $history->json('data.1.payload.amount'), 'version 1 still says 10');
        $this->assertSame('Asha Rao', $history->json('data.0.by'));

        $this->assertSame(2, DB::table(PolicyStore::TABLE)->count(), 'two rows, none updated, none deleted');
        $list = $this->ms('GET', '/areas', $admin)->assertOk();
        $list->assertJsonPath('data.areas.0.status', 'customised')->assertJsonPath('data.areas.0.headline', 'Everyone gets 12 days.');
    }

    public function test_a_change_cannot_start_in_the_past(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/test.policy/versions', $admin, $this->org(['amount' => 10], ['effective_from' => $this->plus(-1)]))
            ->assertStatus(422)->assertJsonPath('errors.effective_from', 'Choose today or a later date.');
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_a_future_version_is_scheduled_and_not_yet_in_force(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/test.policy/versions', $admin, $this->org(['amount' => 10]))->assertStatus(201);
        $this->ms('POST', '/areas/test.policy/versions', $admin, $this->org(['amount' => 15], ['effective_from' => $this->plus(10)]))->assertStatus(201);

        $row = $this->ms('GET', '/areas', $admin)->assertOk()->json('data.areas.0');
        $this->assertSame('Everyone gets 10 days.', $row['headline'], 'today the first version still applies');
        $this->assertSame($this->plus(10), $row['changed']['from']);

        $show = $this->ms('GET', '/areas/test.policy', $admin)->assertOk()->json('data');
        $this->assertSame(15.0, (float) $show['levels'][0]['scheduled']['payload']['amount']);
    }

    public function test_a_bad_payload_gets_a_message_next_to_the_setting_and_writes_nothing(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/test.policy/versions', $admin, $this->org(['amount' => 0]))
            ->assertStatus(422)->assertJsonPath('errors.amount', 'Enter 1 to 100 days.');
        $this->ms('POST', '/areas/test.policy/versions', $admin, $this->org(['amount' => 5, 'sneaky' => 'x']))->assertStatus(422);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    // ── one organisation never reaches another ───────────────────────────────────────────────────────────────────────────────────

    public function test_one_organisation_never_sees_or_reaches_anothers_policy_people_or_departments(): void
    {
        $one = $this->msAdmin(self::T);
        $two = $this->msAdmin(self::T2);
        $salesTwo = $this->department(self::T2, 'Sales');
        $personTwo = $this->employee(self::T2);

        $this->ms('POST', '/areas/test.policy/versions', $two, $this->org(['amount' => 50]))->assertStatus(201);

        // Organisation One sees nothing of Two's policy ...
        $this->ms('GET', '/areas', $one)->assertOk()->assertJsonPath('data.areas.0.status', 'not_set_up');
        $this->ms('GET', '/areas/test.policy', $one)->assertOk()->assertJsonCount(0, 'data.levels');
        $this->ms('GET', '/areas/test.policy/history?scope_type=organisation', $one)->assertOk()->assertJsonCount(0, 'data');

        // ... cannot give a policy to Two's department or person (answered "not found", never "forbidden": ids cannot be probed) ...
        $this->ms('POST', '/areas/test.policy/versions', $one, ['scope_type' => 'department', 'scope_id' => (string) $salesTwo, 'state' => 'set', 'payload' => ['amount' => 5]])->assertStatus(404);
        $this->ms('POST', '/areas/test.policy/versions', $one, ['scope_type' => 'employee', 'scope_id' => (string) $personTwo, 'state' => 'set', 'payload' => ['amount' => 5]])->assertStatus(404);

        // ... cannot ask which policy applies to Two's person, or preview against them ...
        $this->ms('GET', "/areas/test.policy/resolve?user_id={$personTwo}", $one)->assertStatus(404);
        $this->ms('POST', '/areas/test.policy/preview', $one, ['payload' => ['amount' => 5], 'user_id' => $personTwo])->assertStatus(404);

        // ... and the people search only ever returns its own.
        $mine = $this->employee(self::T, ['first_name' => 'Meera', 'last_name' => 'Patel']);
        $this->employee(self::T2, ['first_name' => 'Meera', 'last_name' => 'Other']);
        $response = $this->ms('GET', '/people?q=Meera', $one);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $found = $response->json('data');
        $this->assertSame([$mine], array_column($found, 'id'));

        $this->assertSame(0, DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::T)->count(), 'nothing was written for Organisation One');
    }

    // ── levels and the "why" ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_department_and_personal_levels_win_in_order_and_an_ended_exception_falls_back(): void
    {
        $admin = $this->msAdmin();
        $sales = $this->department(self::T, 'Sales');
        $priya = $this->employee(self::T, ['first_name' => 'Priya', 'last_name' => 'Shah', 'department_id' => $sales]);
        $this->ms('POST', '/areas/test.policy/versions', $admin, $this->org(['amount' => 10]))->assertStatus(201);

        $this->ms('GET', "/areas/test.policy/resolve?user_id={$priya}", $admin)->assertOk()->assertJsonPath('data.source', 'organisation');

        $this->ms('POST', '/areas/test.policy/versions', $admin, ['scope_type' => 'department', 'scope_id' => (string) $sales, 'state' => 'set', 'payload' => ['amount' => 20]])
            ->assertStatus(201)->assertJsonPath('data.applies_to', 'the Sales department');
        $this->ms('GET', "/areas/test.policy/resolve?user_id={$priya}", $admin)->assertOk()->assertJsonPath('data.source', 'department')->assertJsonPath('data.applies_to', 'the Sales department');

        $this->ms('POST', '/areas/test.policy/versions', $admin, ['scope_type' => 'employee', 'scope_id' => (string) $priya, 'state' => 'set', 'payload' => ['amount' => 30]])
            ->assertStatus(201)->assertJsonPath('data.applies_to', 'Priya Shah');
        $this->ms('GET', "/areas/test.policy/resolve?user_id={$priya}", $admin)->assertOk()->assertJsonPath('data.source', 'employee');

        $this->ms('POST', '/areas/test.policy/versions', $admin, ['scope_type' => 'employee', 'scope_id' => (string) $priya, 'state' => 'inherit'])->assertStatus(201);
        $this->ms('GET', "/areas/test.policy/resolve?user_id={$priya}", $admin)->assertOk()->assertJsonPath('data.source', 'department')
            ->assertJsonPath('data.considered.0.outcome', 'inherit');
    }

    public function test_the_whole_organisation_may_be_addressed_with_an_empty_id_null_or_zero_and_nothing_else(): void
    {
        $admin = $this->msAdmin();

        foreach (['', null, 0, '0'] as $i => $id) {
            $this->ms('POST', '/areas/test.policy/versions', $admin, ['scope_type' => 'organisation', 'scope_id' => $id, 'state' => 'set', 'payload' => ['amount' => 10 + $i]])
                ->assertStatus(201)->assertJsonPath('data.applies_to', 'everyone')->assertJsonPath('data.version.scope_id', '');
        }
        $this->ms('GET', '/areas/test.policy/history?scope_type=organisation&scope_id=0', $admin)->assertOk()->assertJsonCount(4, 'data');

        // anything else is not the organisation
        $this->ms('POST', '/areas/test.policy/versions', $admin, ['scope_type' => 'organisation', 'scope_id' => '7', 'state' => 'set', 'payload' => ['amount' => 5]])->assertStatus(422);
    }

    public function test_the_whole_organisation_cannot_inherit(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/test.policy/versions', $admin, ['scope_type' => 'organisation', 'scope_id' => '', 'state' => 'inherit'])->assertStatus(422);
        $this->ms('POST', '/areas/test.policy/versions', $admin, ['scope_type' => 'galaxy', 'scope_id' => '', 'state' => 'set', 'payload' => ['amount' => 5]])->assertStatus(422);
    }

    public function test_impact_counts_only_the_people_a_save_would_reach(): void
    {
        $admin = $this->msAdmin();   // an administrator is a person of the organisation too
        $sales = $this->department(self::T, 'Sales');
        $a = $this->employee(self::T, ['department_id' => $sales]);
        $this->employee(self::T, ['department_id' => $sales]);
        $this->employee(self::T);
        $this->ms('POST', '/areas/test.policy/versions', $admin, $this->org(['amount' => 10]))->assertStatus(201);

        $everyone = $this->ms('GET', '/areas/test.policy/impact?scope_type=organisation', $admin)->assertOk()->json('data');
        $this->assertSame(4, $everyone['people'], 'the administrator and three employees');

        $this->ms('POST', '/areas/test.policy/versions', $admin, ['scope_type' => 'department', 'scope_id' => (string) $sales, 'state' => 'set', 'payload' => ['amount' => 20]])->assertStatus(201);
        $this->ms('POST', '/areas/test.policy/versions', $admin, ['scope_type' => 'employee', 'scope_id' => (string) $a, 'state' => 'set', 'payload' => ['amount' => 30]])->assertStatus(201);

        $this->assertSame(2, $this->ms('GET', '/areas/test.policy/impact?scope_type=organisation', $admin)->json('data.people'), 'Sales is now under its own policy');
        $this->assertSame(1, $this->ms('GET', "/areas/test.policy/impact?scope_type=department&scope_id={$sales}", $admin)->json('data.people'), 'one of the two has a personal exception');
        $this->assertSame(1, $this->ms('GET', "/areas/test.policy/impact?scope_type=employee&scope_id={$a}", $admin)->json('data.people'));
    }

    public function test_the_preview_changes_nothing_and_answers_in_words(): void
    {
        $admin = $this->msAdmin();
        $person = $this->employee(self::T);

        $r = $this->ms('POST', '/areas/test.policy/preview', $admin, ['payload' => ['amount' => 7], 'user_id' => $person])->assertOk();
        $r->assertJsonPath('data.sentences.0.sentence', 'Everyone gets 7 days.')->assertJsonPath('data.person.user_id', $person);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->ms('POST', '/areas/test.policy/preview', $admin, ['payload' => ['amount' => 999]])->assertStatus(422);
    }

    // ── turning an area on and off ───────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_area_cannot_be_turned_on_until_its_preview_says_it_is_ready_and_the_reason_is_in_words(): void
    {
        $admin = $this->msAdmin();

        $this->ms('GET', '/areas/test.policy/live-preview', $admin)->assertOk()->assertJsonPath('data.ready', false)->assertJsonPath('data.blockers.0', 'Save a policy first.');
        $this->ms('POST', '/areas/test.policy/turn-on', $admin, [])->assertStatus(422)->assertJsonPath('errors.blockers', 'Save a policy first.');
        $this->assertSame(0, DB::table('tenant_setting')->where('setting_key', 'ms.test.on')->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.engine_turned_on')->count());
    }

    public function test_turning_on_changes_the_live_state_and_is_audited_and_turning_off_returns_to_before(): void
    {
        $admin = $this->msAdmin();
        $this->employee(self::T);
        $this->ms('POST', '/areas/test.policy/versions', $admin, $this->org(['amount' => 10]))->assertStatus(201);
        $this->ms('GET', '/areas/test.policy', $admin)->assertOk()->assertJsonPath('data.live.live', false);

        $this->ms('POST', '/areas/test.policy/turn-on', $admin, [])->assertOk()->assertJsonPath('data.live.live', true)->assertJsonPath('data.live.from', $this->today());
        $this->ms('GET', '/areas', $admin)->assertOk()->assertJsonPath('data.areas.0.live.live', true);

        $event = DB::table('g2g_event')->where('type', 'master_setup.engine_turned_on')->first();
        $this->assertNotNull($event);
        $this->assertSame(self::T, (int) $event->sub_institute_id);

        $this->ms('POST', '/areas/test.policy/turn-off', $admin, [])->assertOk()->assertJsonPath('data.live.live', false);
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'master_setup.engine_turned_off')->count());
    }

    public function test_the_preview_offers_the_ways_to_start_and_turning_on_says_which_one_was_used(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/test.policy/versions', $admin, $this->org(['amount' => 10]))->assertStatus(201);

        $preview = $this->ms('GET', '/areas/test.policy/live-preview', $admin)->assertOk()->json('data');
        $this->assertSame(['legacy', 'policy'], array_column($preview['modes'], 'id'));
        $this->assertSame('legacy', $preview['default_mode']);

        // asked for the new rules: the area is handed that and the answer says so
        $this->ms('POST', '/areas/test.policy/turn-on', $admin, ['opening' => 'policy'])->assertOk()->assertJsonPath('data.opening_mode', 'policy');
        $this->assertSame('policy', DB::table('tenant_setting')->where('sub_institute_id', self::T)->where('setting_key', 'ms.test.mode')->value('setting_value'));

        // turning off does not talk about how people start
        $this->ms('POST', '/areas/test.policy/turn-off', $admin, [])->assertOk()->assertJsonMissingPath('data.opening_mode');
    }

    public function test_an_unknown_way_to_start_is_the_default_and_never_an_error(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/test.policy/versions', $admin, $this->org(['amount' => 10]))->assertStatus(201);

        foreach (['banana', '', 'POLICY', ['policy'], 7, null] as $asked) {
            $this->ms('POST', '/areas/test.policy/turn-off', $admin, [])->assertOk();
            $this->ms('POST', '/areas/test.policy/turn-on', $admin, ['opening' => $asked])->assertOk()->assertJsonPath('data.opening_mode', 'legacy');
            $this->assertSame('legacy', DB::table('tenant_setting')->where('sub_institute_id', self::T)->where('setting_key', 'ms.test.mode')->value('setting_value'), json_encode($asked));
        }

        // and nothing asked at all is the default too
        $this->ms('POST', '/areas/test.policy/turn-off', $admin, [])->assertOk();
        $this->ms('POST', '/areas/test.policy/turn-on', $admin, [])->assertOk()->assertJsonPath('data.opening_mode', 'legacy');
    }

    public function test_it_cannot_be_turned_on_from_a_past_date_and_a_scheduled_start_is_not_live_yet(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/test.policy/versions', $admin, $this->org(['amount' => 10]))->assertStatus(201);

        $this->ms('POST', '/areas/test.policy/turn-on', $admin, ['from' => $this->plus(-1)])->assertStatus(422)->assertJsonPath('errors.from', 'Choose today or a later date.');
        $this->ms('POST', '/areas/test.policy/turn-on', $admin, ['from' => $this->plus(7)])->assertOk()->assertJsonPath('data.live.live', false)->assertJsonPath('data.live.from', $this->plus(7));
    }

    public function test_a_view_only_person_can_see_what_turning_on_would_do_but_cannot_do_it(): void
    {
        $viewer = $this->person('hr_manager', ['hrms' => ['view']]);

        $this->ms('GET', '/areas/test.policy/live-preview', $viewer)->assertOk();
        $this->ms('POST', '/areas/test.policy/turn-on', $viewer, [])->assertStatus(403);
        $this->ms('POST', '/areas/test.policy/turn-off', $viewer, [])->assertStatus(403);
    }

    public function test_turning_on_in_one_organisation_never_turns_it_on_in_another(): void
    {
        $one = $this->msAdmin(self::T);
        $two = $this->msAdmin(self::T2);
        $this->ms('POST', '/areas/test.policy/versions', $one, $this->org(['amount' => 10]))->assertStatus(201);
        $this->ms('POST', '/areas/test.policy/versions', $two, $this->org(['amount' => 10]))->assertStatus(201);

        $this->ms('POST', '/areas/test.policy/turn-on', $one, [])->assertOk();

        $this->ms('GET', '/areas/test.policy', $two)->assertOk()->assertJsonPath('data.live.live', false);
        $this->assertSame(1, DB::table('tenant_setting')->where('setting_key', 'ms.test.on')->where('setting_value', '!=', '')->count());
    }

    // ── audit ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_save_is_written_to_the_audit_log_with_the_policy_in_words(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/test.policy/versions', $admin, $this->org(['amount' => 10]))->assertStatus(201);
        $this->ms('POST', '/areas/test.policy/versions', $admin, $this->org(['amount' => 12]))->assertStatus(201);

        $events = DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame(self::T, (int) $events[0]->sub_institute_id);
        $this->assertSame($admin['id'], (int) $events[1]->actor_id);

        $changes = DB::table('g2g_audit_change')->where('event_id', $events[1]->id)->get();
        $joined = json_encode($changes);
        $this->assertStringContainsString('Everyone gets 10 days.', $joined, 'what it said');
        $this->assertStringContainsString('Everyone gets 12 days.', $joined, 'what it says now');
    }

    public function test_a_save_that_fails_leaves_no_audit_row(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/test.policy/versions', $admin, $this->org(['amount' => 10], ['effective_from' => $this->plus(-3)]))->assertStatus(422);

        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count());
    }
}
