<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\MasterSetup\Areas\LossReasonsArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Services\Crm\LossReasons;
use Illuminate\Support\Facades\DB;
use Tests\Support\MasterSetup\TestPolicyArea;
use Tests\TestCase;

/**
 * "Loss reasons" through the REAL Master Setup routes, real tokens and the real rights matrix (in-memory sqlite): who sees it (the module is CRM), how it is saved and read back, the codes
 * the server makes and keeps, the example the server offers, the audit in words, the preview, and that what the screen saves is what the reader finds. `test.policy` stands in for the Leave
 * policy, whose module is HRMS.
 *
 * Nothing here sends anything: saving a list is writing a row of the policy table. How the pipeline reads the list is in WiringLedgerLossReasonsTest and LossReasonsPipelineTest.
 */
class LossReasonsApiTest extends TestCase
{
    use BuildsMasterSetupWorld;

    private const KEY = 'crm.loss_reasons';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMasterSetupWorld();
        config(['master_setup.areas' => [LossReasonsArea::class, TestPolicyArea::class]]);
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

    /** @return array<string, mixed> three reasons typed in, the server makes the codes */
    private function typed(array $over = []): array
    {
        return array_replace(['reasons' => [['label' => 'Price too high'], ['label' => 'No budget'], ['label' => 'Went with a rival']], 'required' => false], $over);
    }

    // ── who sees it ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_with_only_the_crm_row_sees_this_area_and_not_an_hrms_one(): void
    {
        $crm = $this->person('executive', ['crm' => ['view', 'edit']]);

        $list = $this->ms('GET', '/areas', $crm)->assertOk();
        $this->assertSame([self::KEY], array_column($list->json('data.areas'), 'key'));
        $list->assertJsonPath('data.areas.0.module', 'crm')->assertJsonPath('data.areas.0.title', 'Loss reasons')->assertJsonPath('data.areas.0.can_edit', true)
            ->assertJsonPath('data.areas.0.status', 'not_set_up');

        $this->ms('GET', '/areas/test.policy', $crm)->assertStatus(403);
        $this->ms('GET', '/areas/' . self::KEY, $crm)->assertOk();

        $admin = $this->msAdmin();
        $this->assertSame(['test.policy'], array_column($this->ms('GET', '/areas?module=hrms', $admin)->json('data.areas'), 'key'), 'filtered to another module it is not there');
        $this->assertSame([self::KEY], array_column($this->ms('GET', '/areas?module=crm', $admin)->json('data.areas'), 'key'));
    }

    public function test_a_viewer_can_read_but_not_save_and_a_stranger_is_refused(): void
    {
        $viewer = $this->person('executive', ['crm' => ['view']]);
        $this->ms('GET', '/areas/' . self::KEY, $viewer)->assertOk()->assertJsonPath('data.can_edit', false);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $viewer, $this->org($this->typed()))->assertStatus(403);

        $nobody = $this->person('employee', []);
        $this->ms('GET', '/areas/' . self::KEY, $nobody)->assertStatus(403);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_no_token_is_refused(): void
    {
        $this->json('GET', '/api/platform/master-setup/areas/' . self::KEY)->assertStatus(401);
        $this->json('POST', '/api/platform/master-setup/areas/' . self::KEY . '/versions', $this->org($this->typed()))->assertStatus(401);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    // ── reading the area ─────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_area_describes_itself_to_the_screen_with_the_standard_reasons_and_one_example_from_the_server(): void
    {
        $show = $this->ms('GET', '/areas/' . self::KEY, $this->msAdmin())->assertOk();

        $show->assertJsonPath('data.key', self::KEY)->assertJsonPath('data.module', 'crm')->assertJsonPath('data.title', 'Loss reasons')
            ->assertJsonPath('data.purpose', 'Why a deal can be lost, and whether a reason must be given.')
            ->assertJsonPath('data.scopes', ['organisation'])
            ->assertJsonPath('data.live', null)
            ->assertJsonPath('data.has_organisation_policy', false)
            ->assertJsonPath('data.pickers.category_field', false);

        $this->assertSame(['reasons', 'required'], array_column($show->json('data.settings'), 'key'));
        $this->assertSame(['label_list', 'flag'], array_column($show->json('data.settings'), 'type'));
        $reasons = $show->json('data.settings.0');
        $this->assertSame(['characters', 1, 60], [$reasons['unit'], $reasons['min'], $reasons['max']], 'each reason is 1 to 60 characters');
        $this->assertSame(LossReasons::standard(), $reasons['default'], 'nothing saved: the installation\'s seven');
        $this->assertFalse($show->json('data.settings.1.default'));

        $presets = $show->json('data.presets');
        $this->assertCount(1, $presets);
        $this->assertSame(['standard', 'Standard reasons'], [$presets[0]['key'], $presets[0]['label']]);
        $this->assertSame(['reasons' => LossReasons::standard(), 'required' => false], $presets[0]['rules']);
    }

    public function test_the_example_can_be_saved_exactly_as_the_server_offers_it(): void
    {
        $admin = $this->msAdmin();
        $rules = $this->ms('GET', '/areas/' . self::KEY, $admin)->json('data.presets.0.rules');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($rules))->assertStatus(201)->assertJsonPath('data.version.payload', $rules);
    }

    // ── saving ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_save_is_stored_with_the_codes_the_server_made_read_back_and_listed_with_its_headline(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->typed(['required' => true])))
            ->assertStatus(201)
            ->assertJsonPath('data.applies_to', 'everyone')
            ->assertJsonPath('data.version.payload.required', true)
            ->assertJsonPath('data.version.payload.reasons.0', ['code' => 'price_too_high', 'label' => 'Price too high'])
            ->assertJsonPath('data.version.payload.reasons.1', ['code' => 'no_budget', 'label' => 'No budget'])
            ->assertJsonPath('data.version.payload.reasons.2', ['code' => 'went_with_a_rival', 'label' => 'Went with a rival'])
            ->assertJsonPath('data.sentences.0.sentence', 'A lost deal gets one of 3 reasons.')
            ->assertJsonPath('data.sentences.1.sentence', 'A reason is required before a deal can be marked Lost.');

        $this->assertSame(
            '{"reasons":[{"code":"price_too_high","label":"Price too high"},{"code":"no_budget","label":"No budget"},{"code":"went_with_a_rival","label":"Went with a rival"}],"required":true}',
            DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->value('payload'),
            'every key, the codes next to the words, nothing else',
        );

        $this->ms('GET', '/areas', $admin)->assertOk()
            ->assertJsonPath('data.areas.0.key', self::KEY)->assertJsonPath('data.areas.0.status', 'customised')->assertJsonPath('data.areas.0.live', null)
            ->assertJsonPath('data.areas.0.headline', 'A lost deal gets one of 3 reasons.')->assertJsonPath('data.areas.0.more', 1);

        $show = $this->ms('GET', '/areas/' . self::KEY, $admin)->assertOk();
        $this->assertTrue($show->json('data.has_organisation_policy'));
        $this->assertSame('price_too_high', $show->json('data.levels.0.in_force.payload.reasons.0.code'), 'the screen gets the codes back to send them again');
    }

    public function test_a_reworded_reason_keeps_its_code_through_a_second_save_and_a_removed_one_is_gone(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->typed()))->assertStatus(201);

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['reasons' => [
            ['code' => 'price_too_high', 'label' => 'Too expensive for us'],
            ['code' => 'went_with_a_rival', 'label' => 'Went with a rival'],
            ['label' => 'Regulation blocked it'],
        ], 'required' => false]))->assertStatus(201)
            ->assertJsonPath('data.version.payload.reasons.0', ['code' => 'price_too_high', 'label' => 'Too expensive for us'])
            ->assertJsonPath('data.version.payload.reasons.2', ['code' => 'regulation_blocked_it', 'label' => 'Regulation blocked it'])
            ->assertJsonPath('data.sentences.0.sentence', 'A lost deal gets one of 3 reasons.');

        $reader = app(LossReasons::class);
        $this->assertSame(['price_too_high', 'went_with_a_rival', 'regulation_blocked_it'], array_column($reader->reasons(self::T), 'code'));
        $this->assertNull($reader->labelOf(self::T, 'no_budget'), '"No budget" was taken out');
        $this->assertSame(2, DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->count(), 'a change is a new version');
    }

    public function test_a_code_a_client_makes_up_is_refused_next_to_its_row_and_nothing_is_written(): void
    {
        $admin = $this->msAdmin();

        $refused = $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['reasons' => [['label' => 'Fine'], ['code' => 'made_up', 'label' => 'Made up']], 'required' => false]))->assertStatus(422);
        $this->assertSame(['reasons.1.label' => 'This reason is no longer available. Remove it and add it again.'], $refused->json('errors'));
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_an_empty_list_with_the_switch_on_is_the_standard_seven_with_the_switch_on(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['reasons' => [], 'required' => true]))->assertStatus(201)
            ->assertJsonPath('data.sentences.0.sentence', 'A lost deal gets one of 7 reasons.')
            ->assertJsonPath('data.sentences.1.sentence', 'A reason is required before a deal can be marked Lost.');
        $this->assertSame('{"reasons":[],"required":true}', DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->value('payload'));

        $reader = app(LossReasons::class);
        $this->assertSame(LossReasons::standard(), $reader->reasons(self::T));
        $this->assertTrue($reader->required(self::T));
    }

    public function test_a_wrong_value_gets_a_sentence_next_to_its_own_row_and_nothing_is_written(): void
    {
        $admin = $this->msAdmin();

        $refused = $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['reasons' => [['label' => ''], ['label' => 'Same'], ['label' => 'SAME'], ['label' => 'a<b'], ['label' => str_repeat('x', 61)], ['label' => '???']], 'required' => 'perhaps']))->assertStatus(422);
        $errors = $refused->json('errors');
        $this->assertSame('Write the reason, or remove this row.', $errors['reasons.0.label']);
        $this->assertSame('Two reasons cannot have the same words.', $errors['reasons.2.label']);
        $this->assertSame('Do not use < or > in a reason.', $errors['reasons.3.label']);
        $this->assertSame('Use at most 60 characters.', $errors['reasons.4.label']);
        $this->assertSame('Use at least one letter or number in this reason.', $errors['reasons.5.label']);
        $this->assertSame('Choose yes or no.', $errors['required']);
        $this->assertArrayNotHasKey('reasons.1.label', $errors, 'the first of two equal reasons is not the wrong one');
        $this->assertCount(6, $errors);

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->typed() + ['sneaky' => 'x']))->assertStatus(422)
            ->assertJsonPath('errors.sneaky', 'This is not a setting of the loss reasons.');

        $rows = array_map(fn (int $n) => ['label' => 'Reason number ' . $n], range(1, 21));
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['reasons' => $rows, 'required' => false]))->assertStatus(422)
            ->assertJsonPath('errors.reasons', 'A deal can be lost for at most 20 reasons.');

        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count(), 'a refused save leaves no audit row');
    }

    public function test_every_save_is_audited_in_the_words_a_person_reads(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->typed()))->assertStatus(201);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['reasons' => [['code' => 'no_budget', 'label' => 'No budget']], 'required' => true]))->assertStatus(201);

        $events = DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->orderBy('id')->get();
        $this->assertCount(2, $events);
        $this->assertSame($admin['id'], (int) $events[1]->actor_id);

        $joined = json_encode(DB::table('g2g_audit_change')->where('event_id', $events[1]->id)->get());
        $this->assertStringContainsString('A lost deal gets one of 3 reasons.', $joined, 'what it said');
        $this->assertStringContainsString('A lost deal gets one reason.', $joined, 'what it says now');
        $this->assertStringContainsString('A reason is required before a deal can be marked Lost.', $joined);
    }

    public function test_a_level_this_area_does_not_give_is_refused(): void
    {
        $admin = $this->msAdmin();
        $sales = $this->department(self::T, 'Sales');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, ['scope_type' => 'department', 'scope_id' => (string) $sales, 'state' => 'set', 'payload' => $this->typed()])->assertStatus(422);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    public function test_what_the_screen_saves_is_what_the_reader_finds_and_another_organisation_is_not_touched(): void
    {
        $admin = $this->msAdmin();

        $this->assertSame(LossReasons::defaults(), app(LossReasons::class)->for(self::T), 'nothing saved: the installation\'s own');

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org($this->typed(['required' => true])))->assertStatus(201);

        $reader = app(LossReasons::class);
        $this->assertSame(
            ['reasons' => [['code' => 'price_too_high', 'label' => 'Price too high'], ['code' => 'no_budget', 'label' => 'No budget'], ['code' => 'went_with_a_rival', 'label' => 'Went with a rival']], 'required' => true, 'source' => 'organisation'],
            $reader->for(self::T),
        );
        $this->assertSame(LossReasons::defaults(), $reader->for(self::T2), 'another organisation has nothing saved');
        $this->assertTrue($reader->has(self::T, 'price_too_high'));
        $this->assertFalse($reader->has(self::T2, 'price_too_high'));
    }

    public function test_another_organisations_admin_sees_nothing_of_this_ones_list(): void
    {
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $this->msAdmin(), $this->org($this->typed()))->assertStatus(201);

        $other = $this->msAdmin(self::T2);
        $show = $this->ms('GET', '/areas/' . self::KEY, $other)->assertOk();
        $this->assertFalse($show->json('data.has_organisation_policy'));
        $this->assertSame([], $show->json('data.levels'));
        $this->assertStringNotContainsString('Went with a rival', $show->getContent());
        $refused = $this->ms('POST', '/areas/' . self::KEY . '/versions', $other, $this->org(['reasons' => [['code' => 'went_with_a_rival', 'label' => 'Stolen']], 'required' => false]))->assertStatus(422);
        $this->assertSame(['reasons.0.label' => 'This reason is no longer available. Remove it and add it again.'], $refused->json('errors'), 'a code is the organisation\'s own');
    }

    // ── preview ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_gives_the_list_with_the_codes_the_server_would_make_and_writes_nothing(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => $this->typed(['required' => true]), 'as_of' => '2026-12-23'])->assertOk()
            ->assertJsonPath('data.payload.reasons.0', ['code' => 'price_too_high', 'label' => 'Price too high'])
            ->assertJsonPath('data.sentences.0.sentence', 'A lost deal gets one of 3 reasons.')
            ->assertJsonPath('data.sentences.1.sentence', 'A reason is required before a deal can be marked Lost.')
            ->assertJsonPath('data.person.as_of', '2026-12-23')
            ->assertJsonPath('data.person.typical', true)
            ->assertJsonPath('data.person.person', null)
            ->assertJsonPath('data.person.required', true)
            ->assertJsonPath('data.person.reasons', [
                ['code' => 'price_too_high', 'label' => 'Price too high'],
                ['code' => 'no_budget', 'label' => 'No budget'],
                ['code' => 'went_with_a_rival', 'label' => 'Went with a rival'],
            ]);

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['reasons' => [], 'required' => false], 'as_of' => '2026-12-25'])->assertOk()
            ->assertJsonPath('data.person.reasons.0', ['code' => 'price', 'label' => 'Price too high'])
            ->assertJsonPath('data.sentences.0.sentence', 'A lost deal gets one of 7 reasons.');

        $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['reasons' => [['label' => '']]]])->assertStatus(422)->assertJsonStructure(['errors' => ['reasons.0.label']]);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'master_setup.policy_saved')->count());
    }
}
