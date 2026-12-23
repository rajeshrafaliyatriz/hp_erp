<?php

namespace Tests\Feature\MasterSetup;

use App\Domain\MasterSetup\Areas\DealOutcomesArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Services\Crm\DealOutcomes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MasterSetup\TestPolicyArea;
use Tests\TestCase;

/**
 * "Won and lost stages" through the REAL Master Setup routes, real tokens and the real rights matrix (in-memory sqlite): who sees it (the module is CRM), what the screen is given to draw its two
 * boxes (the stages of the shared list, from the server), how a save is checked and stored, the preview with the three counts, and that what the screen saves is what the reader finds. `test.policy`
 * stands in for the Leave policy, whose module is HRMS.
 *
 * Nothing here sends anything: saving two stages is writing a row of the policy table. How the pipeline reads them is in WiringLedgerDealOutcomesTest and the sites tests.
 */
class DealOutcomesApiTest extends TestCase
{
    use BuildsMasterSetupWorld;

    private const KEY = 'crm.deal_outcomes';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMasterSetupWorld();
        config(['master_setup.areas' => [DealOutcomesArea::class, TestPolicyArea::class]]);
        (require base_path('database/migrations/2026_11_20_090600_create_crm_picklist_values_table.php'))->up();
        DB::table('crm_picklist_values')->where('module', 'opportunities')->where('field_key', 'sales_stage')->delete();
        foreach (['Prospecting', 'Closed Won', 'Closed Lost', 'Deal Won', 'Dropped'] as $i => $stage) {
            DB::table('crm_picklist_values')->insert(['module' => 'opportunities', 'field_key' => 'sales_stage', 'value' => $stage, 'label' => $stage, 'sort_order' => $i + 1, 'is_default' => false, 'status' => true]);
        }
        DB::table('crm_picklist_values')->insert(['module' => 'opportunities', 'field_key' => 'sales_stage', 'value' => 'Old stage', 'label' => 'Old stage', 'sort_order' => 90, 'is_default' => false, 'status' => false]);
        Schema::create('crm_opportunities', function ($table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id');
            $table->string('sales_stage', 100)->nullable();
            $table->timestamp('deleted_at')->nullable();
        });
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

    private function deals(array $stages, int $tenant = self::T): void
    {
        foreach ($stages as $stage => $count) {
            for ($i = 0; $i < $count; $i++) {
                DB::table('crm_opportunities')->insert(['sub_institute_id' => $tenant, 'sales_stage' => $stage]);
            }
        }
    }

    // ── who sees it ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_person_with_only_the_crm_row_sees_this_area_and_not_an_hrms_one(): void
    {
        $crm = $this->person('executive', ['crm' => ['view', 'edit']]);

        $list = $this->ms('GET', '/areas', $crm)->assertOk();
        $this->assertSame([self::KEY], array_column($list->json('data.areas'), 'key'));
        $list->assertJsonPath('data.areas.0.module', 'crm')->assertJsonPath('data.areas.0.title', 'Won and lost stages')->assertJsonPath('data.areas.0.can_edit', true)
            ->assertJsonPath('data.areas.0.status', 'not_set_up');

        $this->ms('GET', '/areas/test.policy', $crm)->assertStatus(403);
        $this->ms('GET', '/areas/' . self::KEY, $crm)->assertOk();
    }

    public function test_a_viewer_can_read_but_not_save_and_a_stranger_is_refused(): void
    {
        $viewer = $this->person('executive', ['crm' => ['view']]);
        $this->ms('GET', '/areas/' . self::KEY, $viewer)->assertOk()->assertJsonPath('data.can_edit', false);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $viewer, $this->org(['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped']))->assertStatus(403);

        $nobody = $this->person('employee', []);
        $this->ms('GET', '/areas/' . self::KEY, $nobody)->assertStatus(403);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    // ── reading the area ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_area_gives_the_screen_the_stages_of_the_shared_list_to_draw_its_two_boxes_and_the_old_words_as_the_starting_values(): void
    {
        $show = $this->ms('GET', '/areas/' . self::KEY, $this->msAdmin())->assertOk();

        $show->assertJsonPath('data.key', self::KEY)->assertJsonPath('data.module', 'crm')->assertJsonPath('data.title', 'Won and lost stages')
            ->assertJsonPath('data.purpose', 'Which stage means a deal was won and which means it was lost.')
            ->assertJsonPath('data.scopes', ['organisation'])->assertJsonPath('data.live', null)->assertJsonPath('data.has_organisation_policy', false)->assertJsonPath('data.presets', []);

        $this->assertSame(['won_stage', 'lost_stage'], array_column($show->json('data.settings'), 'key'));
        $this->assertSame(['Closed Won', 'Closed Lost'], array_column($show->json('data.settings'), 'default'));
        $this->assertSame(['Prospecting', 'Closed Won', 'Closed Lost', 'Deal Won', 'Dropped'], array_column($show->json('data.pickers.stages'), 'value'), 'the active stages, in the board order');
        $this->assertSame(['value', 'label'], array_keys($show->json('data.pickers.stages.0')));
    }

    // ── saving ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_save_is_stored_read_back_said_in_plain_words_and_found_by_the_reader(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped']))
            ->assertStatus(201)->assertJsonPath('data.applies_to', 'everyone')
            ->assertJsonPath('data.version.payload', ['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped'])
            ->assertJsonPath('data.sentences.0.sentence', 'A deal in Deal Won counts as won.')
            ->assertJsonPath('data.sentences.1.sentence', 'A deal in Dropped counts as lost.');

        $this->assertSame('{"won_stage":"Deal Won","lost_stage":"Dropped"}', DB::table(PolicyStore::TABLE)->where('area_key', self::KEY)->value('payload'), 'both keys, nothing else');
        $this->assertSame(['Deal Won', 'Dropped'], app(DealOutcomes::class)->closedStages(self::T), 'what the screen saved is what the reader finds');
        $this->assertSame(['Closed Won', 'Closed Lost'], app(DealOutcomes::class)->closedStages(self::T2), 'another organisation');

        $list = $this->ms('GET', '/areas', $admin)->assertOk()->json('data.areas.0');
        $this->assertSame('customised', $list['status']);
        $this->assertSame('A deal in Deal Won counts as won.', $list['headline']);
        $this->assertTrue($this->ms('GET', '/areas/' . self::KEY, $admin)->json('data.has_organisation_policy'));
    }

    public function test_saving_nothing_is_saving_the_old_two_words_which_is_how_an_organisation_goes_back(): void
    {
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped']))->assertStatus(201);
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org([]))->assertStatus(201)->assertJsonPath('data.version.payload', ['won_stage' => 'Closed Won', 'lost_stage' => 'Closed Lost']);

        $this->assertSame(['Closed Won', 'Closed Lost'], app(DealOutcomes::class)->closedStages(self::T));
        $this->assertFalse(app(DealOutcomes::class)->isCustom(self::T));
    }

    public function test_a_stage_that_is_not_in_the_list_the_same_stage_twice_and_an_extra_setting_are_refused_next_to_their_own_box_and_nothing_is_stored(): void
    {
        $admin = $this->msAdmin();

        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['won_stage' => 'Victory', 'lost_stage' => 'Old stage', 'colour' => 'red']))->assertStatus(422)
            ->assertJsonPath('errors.won_stage', 'Choose one of the stages in the list.')
            ->assertJsonPath('errors.lost_stage', 'Choose one of the stages in the list.')
            ->assertJsonPath('errors.colour', 'This is not a setting of the won and lost stages.');
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['won_stage' => 'Deal Won', 'lost_stage' => 'Deal Won']))->assertStatus(422)
            ->assertJsonPath('errors.lost_stage', 'Choose a different stage from the one that counts as won.');

        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count());
    }

    // ── the preview ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_says_how_many_deals_would_change_before_anything_is_saved(): void
    {
        $this->deals(['Closed Won' => 5, 'Closed Lost' => 2, 'Deal Won' => 3, 'Dropped' => 4, 'Prospecting' => 6]);
        $this->deals(['Deal Won' => 9], self::T2);
        $admin = $this->msAdmin();

        $preview = $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped'], 'as_of' => '2027-02-03'])->assertOk();

        $this->assertSame(['A deal in Deal Won counts as won.', 'A deal in Dropped counts as lost.', 'A deal in any other stage counts as open.'], array_column($preview->json('data.sentences'), 'sentence'));
        $person = $preview->json('data.person');
        $this->assertSame('2027-02-03', $person['as_of']);
        $this->assertTrue($person['typical']);
        $this->assertNull($person['person']);
        $this->assertSame(['stage' => 'Deal Won', 'label' => 'Deal Won', 'deals' => 3], $person['won']);
        $this->assertSame(['stage' => 'Dropped', 'label' => 'Dropped', 'deals' => 4], $person['lost']);
        $this->assertSame(['to_won' => 3, 'to_lost' => 4, 'to_open' => 7], $person['changes']);
        $this->assertSame(['3 deals are in Deal Won now; they will count as won.', '4 deals are in Dropped now; they will count as lost.', '7 deals that count as won or lost today would count as open.'], $person['notes']);
        $this->assertSame(0, DB::table(PolicyStore::TABLE)->count(), 'a preview writes nothing');
    }

    public function test_a_preview_of_a_bad_choice_is_the_same_refusal_as_a_save(): void
    {
        $this->ms('POST', '/areas/' . self::KEY . '/preview', $this->msAdmin(), ['payload' => ['won_stage' => 'Victory']])->assertStatus(422)->assertJsonPath('errors.won_stage', 'Choose one of the stages in the list.');
    }

    public function test_after_a_save_the_preview_is_worked_against_what_applies_now(): void
    {
        $this->deals(['Closed Won' => 5, 'Deal Won' => 3, 'Dropped' => 4]);
        $admin = $this->msAdmin();
        $this->ms('POST', '/areas/' . self::KEY . '/versions', $admin, $this->org(['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped']))->assertStatus(201);

        $same = $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => ['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped']])->assertOk()->json('data.person');
        $this->assertSame(['to_won' => 0, 'to_lost' => 0, 'to_open' => 0], $same['changes']);
        $this->assertSame([], $same['notes']);

        $back = $this->ms('POST', '/areas/' . self::KEY . '/preview', $admin, ['payload' => []])->assertOk()->json('data.person');
        $this->assertSame(['to_won' => 5, 'to_lost' => 0, 'to_open' => 7], $back['changes'], '5 in Closed Won start to count as won; the 3 and the 4 stop counting');
    }
}
