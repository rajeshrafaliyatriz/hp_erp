<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\Crm\Sales\OpportunityRules;
use App\Domain\Crm\Sales\OpportunityWon;
use App\Domain\MasterSetup\Areas\DealOutcomesArea;
use App\Domain\MasterSetup\PolicyException;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Registry\AreaRegistry;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\Crm\DealOutcomes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The area "Won and lost stages": what it is, how a payload is cleaned and checked (`{won_stage, lost_stage}`, each an active stage of the shared list, the two different, nothing else is
 * accepted), how it is said in plain sentences, and the preview with its three counts. The organisations: 10 (the one under test) and 11 (another one, whose deals are never counted for 10).
 */
class DealOutcomesAreaTest extends TestCase
{
    private const T = 10;

    private const T2 = 11;

    private const LONG_AGO = '2020-01-01';

    private DealOutcomesArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->area = new DealOutcomesArea();
    }

    /** The policy table and the shared stage list (the ten stages the real seed puts in it), with "Old stage" deactivated. */
    private function world(bool $withDeals = false): void
    {
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        (require base_path('database/migrations/2026_11_20_090600_create_crm_picklist_values_table.php'))->up();
        DB::table('crm_picklist_values')->where('module', 'opportunities')->where('field_key', 'sales_stage')->delete();
        foreach (['Prospecting', 'Qualification', 'Proposal/Quotation', 'Closed Won', 'Closed Lost', 'Deal Won', 'Dropped', 'Walked away'] as $i => $stage) {
            DB::table('crm_picklist_values')->insert(['module' => 'opportunities', 'field_key' => 'sales_stage', 'value' => $stage, 'label' => $stage === 'Deal Won' ? 'Won (signed)' : $stage, 'sort_order' => $i + 1, 'is_default' => false, 'status' => true]);
        }
        DB::table('crm_picklist_values')->insert(['module' => 'opportunities', 'field_key' => 'sales_stage', 'value' => 'Old stage', 'label' => 'Old stage', 'sort_order' => 90, 'is_default' => false, 'status' => false]);

        if ($withDeals) {
            Schema::create('crm_opportunities', function ($table) {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('sub_institute_id');
                $table->string('sales_stage', 100)->nullable();
                $table->timestamp('deleted_at')->nullable();
            });
        }
    }

    /** Put a version in the history exactly as the area stores it. @param array<string, mixed> $payload */
    private function history(array $payload, int $tenant = self::T): void
    {
        (new PolicyStore())->append($tenant, DealOutcomes::AREA, Scope::ORGANISATION, '', Version::SET, $payload, self::LONG_AGO, self::LONG_AGO, null, 1);
    }

    /** @param array<int, array{0: ?string, 1: int}> $rows stage and how many deals of it, for the organisation under test unless a tenant is added as the third member */
    private function deals(array $rows): void
    {
        foreach ($rows as $row) {
            for ($i = 0; $i < $row[1]; $i++) {
                DB::table('crm_opportunities')->insert(['sub_institute_id' => $row[2] ?? self::T, 'sales_stage' => $row[0]]);
            }
        }
    }

    /** @return array<string, string> the messages by field, for a payload that must be refused */
    private function refused(array $payload, int $tenant = self::T): array
    {
        try {
            $this->area->normalise($tenant, $payload);
        } catch (PolicyException $e) {
            $this->assertSame('invalid', $e->reason);
            $this->assertSame(422, $e->status);
            $this->assertSame('Some of these settings need attention.', $e->getMessage());

            return $e->fields;
        }
        $this->fail('the payload was accepted: ' . json_encode($payload));
    }

    // ── what the area is ────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_it_is_the_crm_area_for_the_whole_organisation_and_has_no_on_off_and_no_example(): void
    {
        $this->assertSame('crm.deal_outcomes', $this->area->key());
        $this->assertSame(DealOutcomes::AREA, DealOutcomesArea::KEY);
        $this->assertSame('crm', $this->area->module());
        $this->assertSame('Won and lost stages', $this->area->title());
        $this->assertSame('Which stage means a deal was won and which means it was lost.', $this->area->purpose());
        $this->assertSame([Scope::ORGANISATION], $this->area->scopes(), 'the stages are not per department');
        $this->assertNull($this->area->liveState(self::T, '2027-01-01'), 'a saved version applies from its day: nothing is turned on');
        $this->assertNull($this->area->turnOnPreview(self::T, '2027-01-01'));
        $this->assertSame([], $this->area->presets(), 'there are only two stages to choose: no example');
    }

    public function test_it_has_two_settings_each_with_readers_that_exist_so_the_area_is_whole(): void
    {
        $settings = [];
        foreach ($this->area->settings() as $setting) {
            $settings[$setting->key] = $setting;
        }

        $this->assertSame(['won_stage', 'lost_stage'], array_keys($settings));
        $this->assertSame(['Stage that counts as won', 'Stage that counts as lost'], array_map(fn ($s) => $s->label, array_values($settings)));
        $this->assertSame(['choice', 'choice'], array_map(fn ($s) => $s->type, array_values($settings)));
        $this->assertSame(['Closed Won', 'Closed Lost'], array_map(fn ($s) => $s->default, array_values($settings)), 'nothing saved means today\'s two words: that is the starting value');
        foreach ($settings as $key => $setting) {
            $this->assertNotSame([], $setting->readers, "{$key} names a reader");
        }

        $this->assertSame([], $this->area->missingReaders(), 'every reader the settings name exists');
        $this->assertArrayHasKey('crm.deal_outcomes', app(AreaRegistry::class)->visible(), 'the area is in the shipped list and shown');
        $this->assertSame('crm', app(AreaRegistry::class)->find('crm.deal_outcomes')?->module());
    }

    public function test_each_setting_names_the_places_that_obey_it(): void
    {
        $byKey = [];
        foreach ($this->area->settings() as $setting) {
            $byKey[$setting->key] = $setting->readers;
        }

        $this->assertContains(DealOutcomes::class . '::wonStage', $byKey['won_stage']);
        $this->assertContains(OpportunityWon::class . '::isWin', $byKey['won_stage'], 'the win that makes the customer');
        $this->assertContains(OpportunityWon::class . '::afterChange', $byKey['won_stage'], 'which every stage writer calls');
        $this->assertContains(DealOutcomes::class . '::lostStage', $byKey['lost_stage']);
        $this->assertContains(OpportunityRules::class . '::isClosedLost', $byKey['lost_stage'], 'the loss rules');
        $this->assertNotContains(OpportunityRules::class . '::isClosedLost', $byKey['won_stage']);
        $this->assertNotContains(OpportunityWon::class . '::isWin', $byKey['lost_stage']);
        foreach (['\\OpportunityEvents::isOpen', '\\ForecastSnapshots::compute', '\\OpportunitySweep::run', '\\OpportunityGtmSyncBridge::mapSalesStageToGtmStage', '\\OpportunityGtmSyncBridge::mapGtmStageToSalesStage', 'DealController::convertToCrm'] as $shared) {
            foreach (['won_stage', 'lost_stage'] as $key) {
                $this->assertNotEmpty(array_filter($byKey[$key], fn (string $reader) => str_ends_with($reader, $shared)), "{$key} names {$shared}");
            }
        }
    }

    public function test_the_pickers_are_the_active_stages_of_the_shared_list_in_the_boards_order_with_their_words(): void
    {
        $this->world();

        $pickers = $this->area->pickers(self::T);

        $this->assertSame(['months', 'leave_types', 'departments', 'categories', 'category_field', 'stages'], array_keys($pickers), 'the one picker shape every area has, and the stages');
        $this->assertSame([], $pickers['departments']);
        $this->assertFalse($pickers['category_field']);
        $this->assertSame(
            [['value' => 'Prospecting', 'label' => 'Prospecting'], ['value' => 'Qualification', 'label' => 'Qualification'], ['value' => 'Proposal/Quotation', 'label' => 'Proposal/Quotation'],
                ['value' => 'Closed Won', 'label' => 'Closed Won'], ['value' => 'Closed Lost', 'label' => 'Closed Lost'], ['value' => 'Deal Won', 'label' => 'Won (signed)'],
                ['value' => 'Dropped', 'label' => 'Dropped'], ['value' => 'Walked away', 'label' => 'Walked away']],
            $pickers['stages'],
            'the inactive stage is not offered',
        );
    }

    public function test_a_host_without_the_shared_list_offers_no_stages_and_the_screen_still_draws(): void
    {
        $this->assertSame([], $this->area->pickers(self::T)['stages']);
    }

    // ── normalise ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_two_stages_of_the_list_are_stored_with_both_keys_and_nothing_else(): void
    {
        $this->world();

        $this->assertSame(['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped'], $this->area->normalise(self::T, ['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped']));
        $this->assertSame(['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped'], $this->area->normalise(self::T, ['lost_stage' => 'Dropped', 'won_stage' => 'Deal Won']), 'the order of the keys is not the stage\'s');
    }

    public function test_the_words_are_tidied(): void
    {
        $this->world();

        $this->assertSame(['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped'], $this->area->normalise(self::T, ['won_stage' => '  Deal Won ', 'lost_stage' => ' Dropped']));
    }

    public function test_an_empty_or_missing_stage_is_stored_as_todays_word_for_it_which_is_how_an_organisation_goes_back(): void
    {
        $this->world();

        $this->assertSame(['won_stage' => 'Closed Won', 'lost_stage' => 'Closed Lost'], $this->area->normalise(self::T, []));
        $this->assertSame(['won_stage' => 'Closed Won', 'lost_stage' => 'Closed Lost'], $this->area->normalise(self::T, ['won_stage' => '', 'lost_stage' => null]));
        $this->assertSame(['won_stage' => 'Deal Won', 'lost_stage' => 'Closed Lost'], $this->area->normalise(self::T, ['won_stage' => 'Deal Won']));
        $this->assertSame(['won_stage' => 'Closed Won', 'lost_stage' => 'Dropped'], $this->area->normalise(self::T, ['lost_stage' => 'Dropped']));
    }

    public function test_the_standard_words_are_accepted_even_when_the_shared_list_does_not_hold_them_as_active_stages(): void
    {
        $this->world();
        DB::table('crm_picklist_values')->whereIn('value', ['Closed Won', 'Closed Lost'])->update(['status' => false]);

        $this->assertSame(['won_stage' => 'Closed Won', 'lost_stage' => 'Dropped'], $this->area->normalise(self::T, ['won_stage' => 'Closed Won', 'lost_stage' => 'Dropped']), 'so "Use these values" and a save of the other box never strand an organisation');
        $this->assertSame(['won_stage' => 'Closed Won', 'lost_stage' => 'Closed Lost'], $this->area->normalise(self::T, ['won_stage' => 'Closed Won', 'lost_stage' => 'Closed Lost']));
    }

    public function test_a_stage_the_organisation_already_has_is_accepted_again_after_the_list_dropped_it_and_another_is_not(): void
    {
        $this->world();
        $this->history(['won_stage' => 'Old stage', 'lost_stage' => 'Dropped']);

        $this->assertSame(['won_stage' => 'Old stage', 'lost_stage' => 'Walked away'], $this->area->normalise(self::T, ['won_stage' => 'Old stage', 'lost_stage' => 'Walked away']), 'it keeps what it has and changes the other');
        $this->assertSame(['lost_stage' => 'Choose one of the stages in the list.'], $this->refused(['won_stage' => 'Deal Won', 'lost_stage' => 'Old stage']), 'it was the won stage, not the lost one');
        $this->assertSame(['won_stage' => 'Choose one of the stages in the list.'], $this->refused(['won_stage' => 'Old stage'], self::T2), 'another organisation has no such stage');
    }

    public function test_a_word_that_is_not_a_stage_of_the_list_is_refused_next_to_its_own_box(): void
    {
        $this->world();

        $this->assertSame(['won_stage' => 'Choose one of the stages in the list.'], $this->refused(['won_stage' => 'Victory', 'lost_stage' => 'Dropped']));
        $this->assertSame(['lost_stage' => 'Choose one of the stages in the list.'], $this->refused(['won_stage' => 'Deal Won', 'lost_stage' => 'Old stage']), 'an inactive stage is not offered and not accepted');
        $this->assertSame(['won_stage' => 'Choose one of the stages in the list.'], $this->refused(['won_stage' => 'deal won', 'lost_stage' => 'Dropped']), 'the stage is chosen, not typed: capitals count');
    }

    public function test_every_stage_is_refused_when_the_host_has_no_shared_list_except_todays_words(): void
    {
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();

        $this->assertSame(['won_stage' => 'Choose one of the stages in the list.'], $this->refused(['won_stage' => 'Deal Won']));
        $this->assertSame(['won_stage' => 'Closed Won', 'lost_stage' => 'Closed Lost'], $this->area->normalise(self::T, []));
    }

    public function test_the_same_stage_twice_is_refused_on_the_lost_box_and_capitals_do_not_count(): void
    {
        $this->world();

        $message = 'Choose a different stage from the one that counts as won.';
        $this->assertSame(['lost_stage' => $message], $this->refused(['won_stage' => 'Deal Won', 'lost_stage' => 'Deal Won']));
        $this->assertSame(['lost_stage' => $message], $this->refused(['lost_stage' => 'Closed Won']), 'the lost box missing is today\'s lost stage; here it is the won stage');
        $this->assertSame(['lost_stage' => $message], $this->refused(['won_stage' => 'Closed Lost', 'lost_stage' => 'Closed Lost']));
    }

    public function test_swapping_the_two_stages_is_fine(): void
    {
        $this->world();

        $this->assertSame(['won_stage' => 'Closed Lost', 'lost_stage' => 'Closed Won'], $this->area->normalise(self::T, ['won_stage' => 'Closed Lost', 'lost_stage' => 'Closed Won']));
    }

    public function test_a_stage_that_is_not_text_or_is_too_long_is_refused(): void
    {
        $this->world();

        $this->assertSame(['won_stage' => 'Choose one of the stages in the list.'], $this->refused(['won_stage' => ['Deal Won']]));
        $this->assertSame(['lost_stage' => 'Choose one of the stages in the list.'], $this->refused(['lost_stage' => true]));
        $this->assertSame(['won_stage' => 'Use a stage of at most 100 characters.'], $this->refused(['won_stage' => str_repeat('a', 101)]));
        $this->assertSame(['won_stage' => 'Choose one of the stages in the list.'], $this->refused(['won_stage' => "Deal\x07Won"]));
    }

    public function test_a_setting_that_does_not_exist_is_refused_by_name(): void
    {
        $this->world();

        $this->assertSame(['colour' => 'This is not a setting of the won and lost stages.'], $this->refused(['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped', 'colour' => 'red']));
    }

    public function test_every_mistake_is_named_at_once_and_none_hides_another(): void
    {
        $this->world();

        $this->assertSame(
            ['bonus' => 'This is not a setting of the won and lost stages.', 'won_stage' => 'Choose one of the stages in the list.', 'lost_stage' => 'Use a stage of at most 100 characters.'],
            $this->refused(['won_stage' => 'Victory', 'lost_stage' => str_repeat('b', 101), 'bonus' => 1]),
        );
    }

    public function test_none_of_the_messages_uses_a_makers_word(): void
    {
        $this->world();

        $all = $this->refused(['won_stage' => 'Victory', 'lost_stage' => str_repeat('z', 101), 'bonus' => 1])
            + $this->refused(['won_stage' => 'Deal Won', 'lost_stage' => 'Deal Won'])
            + $this->refused(['won_stage' => ['x']]);
        $this->assertNotEmpty($all);
        foreach ($all as $message) {
            $this->assertDoesNotMatchRegularExpression('/engine|ledger|accrual|version|payload|\bLOP\b|scope|schema|\bnull\b|json|\bid\b|tenant|migration|picklist|database|column/i', $message);
        }
    }

    public function test_a_save_that_is_saved_again_is_the_same_save(): void
    {
        $this->world();

        $first = $this->area->normalise(self::T, ['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped']);

        $this->assertSame($first, $this->area->normalise(self::T, $first));
    }

    // ── sentences ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_two_stages_are_said_in_the_words_people_read_on_the_board_and_every_other_stage_is_open(): void
    {
        $this->world();

        $sentences = $this->area->sentences(self::T, ['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped']);

        $this->assertSame(['won', 'lost', 'open'], array_column($sentences, 'key'));
        $this->assertSame(['Won', 'Lost', 'Open'], array_column($sentences, 'label'));
        $this->assertSame(['A deal in Won (signed) counts as won.', 'A deal in Dropped counts as lost.', 'A deal in any other stage counts as open.'], array_column($sentences, 'sentence'));
        $this->assertSame(array_column($sentences, 'sentence'), array_column($sentences, 'short'));
    }

    public function test_nothing_saved_is_said_as_todays_two_words(): void
    {
        $this->world();

        $this->assertSame(['A deal in Closed Won counts as won.', 'A deal in Closed Lost counts as lost.', 'A deal in any other stage counts as open.'], array_column($this->area->sentences(self::T, []), 'sentence'));
    }

    public function test_the_sentences_do_not_depend_on_the_deals_the_organisation_has_so_the_history_and_the_audit_say_the_same_thing_always(): void
    {
        $this->world(withDeals: true);
        $before = $this->area->sentences(self::T, ['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped']);
        $this->deals([['Deal Won', 4], ['Dropped', 2], ['Closed Won', 3]]);

        $this->assertSame($before, $this->area->sentences(self::T, ['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped']));
    }

    public function test_a_payload_that_is_not_a_policy_is_said_as_the_defaults_so_a_screen_can_always_be_drawn(): void
    {
        $this->world();

        $this->assertSame(['A deal in Closed Won counts as won.', 'A deal in Closed Lost counts as lost.', 'A deal in any other stage counts as open.'], array_column($this->area->sentences(self::T, ['won_stage' => 'x', 'lost_stage' => 'x']), 'sentence'));
    }

    // ── the preview ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_preview_counts_the_deals_in_the_stages_on_screen_and_what_would_change_against_the_words_that_apply_today(): void
    {
        $this->world(withDeals: true);
        $this->deals([
            ['Closed Won', 5], ['Closed Lost', 2], ['Deal Won', 3], ['Dropped', 4], ['Prospecting', 6], [null, 2],
            ['Closed Won', 9, self::T2], ['Deal Won', 8, self::T2],
        ]);

        $preview = $this->area->preview(self::T, ['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped'], ['as_of' => '2027-02-03']);

        $this->assertSame('2027-02-03', $preview['as_of']);
        $this->assertTrue($preview['typical']);
        $this->assertNull($preview['person']);
        $this->assertSame(['stage' => 'Deal Won', 'label' => 'Won (signed)', 'deals' => 3], $preview['won']);
        $this->assertSame(['stage' => 'Dropped', 'label' => 'Dropped', 'deals' => 4], $preview['lost']);
        // 3 are in Deal Won and are not won today; 4 are in Dropped and are not lost today; the 5 won and 2 lost of today become open
        $this->assertSame(['to_won' => 3, 'to_lost' => 4, 'to_open' => 7], $preview['changes']);
        $this->assertSame(
            ['3 deals are in Won (signed) now; they will count as won.', '4 deals are in Dropped now; they will count as lost.', '7 deals that count as won or lost today would count as open.'],
            $preview['notes'],
        );
    }

    public function test_saving_todays_words_changes_nothing_and_says_nothing(): void
    {
        $this->world(withDeals: true);
        $this->deals([['Closed Won', 5], ['Closed Lost', 2], ['Prospecting', 6]]);

        $preview = $this->area->preview(self::T, ['won_stage' => 'Closed Won', 'lost_stage' => 'Closed Lost'], []);

        $this->assertSame(['stage' => 'Closed Won', 'label' => 'Closed Won', 'deals' => 5], $preview['won']);
        $this->assertSame(['to_won' => 0, 'to_lost' => 0, 'to_open' => 0], $preview['changes']);
        $this->assertSame([], $preview['notes'], 'a first save of today\'s two words is quiet');
    }

    public function test_the_changes_are_worked_against_the_stages_that_apply_today_not_against_the_old_words(): void
    {
        $this->world(withDeals: true);
        $this->history(['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped']);
        $this->deals([['Closed Won', 5], ['Closed Lost', 2], ['Deal Won', 3], ['Dropped', 4], ['Prospecting', 6]]);

        // going back to today's two words: the 3 in Deal Won and the 4 in Dropped stop counting, the 5 and the 2 start
        $back = $this->area->preview(self::T, ['won_stage' => 'Closed Won', 'lost_stage' => 'Closed Lost'], []);
        $this->assertSame(['to_won' => 5, 'to_lost' => 2, 'to_open' => 7], $back['changes']);

        // the same stages again: nothing changes
        $same = $this->area->preview(self::T, ['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped'], []);
        $this->assertSame(['to_won' => 0, 'to_lost' => 0, 'to_open' => 0], $same['changes']);
    }

    public function test_a_stage_that_changes_sides_is_counted_once_on_the_side_it_goes_to_and_not_as_open(): void
    {
        $this->world(withDeals: true);
        $this->deals([['Closed Won', 5], ['Closed Lost', 2]]);

        // won and lost swap places: the 5 won become lost and the 2 lost become won; none becomes open
        $swap = $this->area->preview(self::T, ['won_stage' => 'Closed Lost', 'lost_stage' => 'Closed Won'], []);

        $this->assertSame(['to_won' => 2, 'to_lost' => 5, 'to_open' => 0], $swap['changes']);
    }

    public function test_only_one_stage_moved_counts_only_the_deals_that_change(): void
    {
        $this->world(withDeals: true);
        $this->deals([['Closed Won', 5], ['Closed Lost', 2], ['Dropped', 4]]);

        $preview = $this->area->preview(self::T, ['won_stage' => 'Closed Won', 'lost_stage' => 'Dropped'], []);

        $this->assertSame(['to_won' => 0, 'to_lost' => 4, 'to_open' => 2], $preview['changes'], 'the 5 won stay won; the 4 in Dropped become lost; the 2 in Closed Lost become open');
        $this->assertSame(['4 deals are in Dropped now; they will count as lost.', '2 deals that count as won or lost today would count as open.'], $preview['notes']);
    }

    public function test_one_deal_is_said_in_the_singular(): void
    {
        $this->world(withDeals: true);
        $this->deals([['Deal Won', 1], ['Closed Won', 1]]);

        $notes = $this->area->preview(self::T, ['won_stage' => 'Deal Won', 'lost_stage' => 'Closed Lost'], [])['notes'];

        $this->assertSame(['1 deal is in Won (signed) now; it will count as won.', '1 deal that counts as won or lost today would count as open.'], $notes);
    }

    public function test_stages_are_counted_without_regard_to_case_and_outer_spaces_and_deleted_deals_are_not_counted(): void
    {
        $this->world(withDeals: true);
        $this->deals([['deal won', 2], [' Deal Won ', 1]]);
        DB::table('crm_opportunities')->insert(['sub_institute_id' => self::T, 'sales_stage' => 'Deal Won', 'deleted_at' => '2027-01-01 00:00:00']);

        $this->assertSame(3, $this->area->preview(self::T, ['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped'], [])['won']['deals']);
    }

    public function test_the_deals_of_another_organisation_are_never_counted(): void
    {
        $this->world(withDeals: true);
        $this->deals([['Deal Won', 7, self::T2], ['Dropped', 7, self::T2]]);

        $preview = $this->area->preview(self::T, ['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped'], []);

        $this->assertSame([0, 0], [$preview['won']['deals'], $preview['lost']['deals']]);
        $this->assertSame(['to_won' => 0, 'to_lost' => 0, 'to_open' => 0], $preview['changes']);
    }

    public function test_a_host_without_the_opportunity_table_counts_no_deals(): void
    {
        $this->world();

        $preview = $this->area->preview(self::T, ['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped'], []);

        $this->assertSame(0, $preview['won']['deals']);
        $this->assertSame([], $preview['notes']);
    }

    public function test_a_named_person_changes_nothing_because_the_stages_are_the_organisations(): void
    {
        $this->world(withDeals: true);
        $this->deals([['Deal Won', 3]]);

        $a = $this->area->preview(self::T, ['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped'], ['user_id' => null, 'as_of' => '2027-01-05']);
        $b = $this->area->preview(self::T, ['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped'], ['user_id' => 77, 'as_of' => '2027-01-05']);

        $this->assertSame($a, $b);
    }

    public function test_a_preview_with_no_day_uses_the_organisations_today(): void
    {
        $this->world();

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $this->area->preview(self::T, [], [])['as_of']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $this->area->preview(self::T, [], ['as_of' => 'tomorrow'])['as_of'], 'a day that is not a day is the organisation\'s today');
    }

    public function test_a_payload_that_is_not_a_policy_is_previewed_as_the_defaults(): void
    {
        $this->world(withDeals: true);
        $this->deals([['Closed Won', 2]]);

        $preview = $this->area->preview(self::T, ['won_stage' => 'x', 'lost_stage' => 'x'], []);

        $this->assertSame('Closed Won', $preview['won']['stage']);
        $this->assertSame(2, $preview['won']['deals']);
    }
}
