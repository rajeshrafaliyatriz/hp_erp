<?php

namespace Tests\Feature;

use App\Domain\Crm\Sales\OpportunityLinkBackfill;
use App\Domain\MasterSetup\PolicyStore;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\Support\BuildsLossReasonsWorld;
use Tests\Support\BuildsPipelineWorld;
use Tests\TestCase;

/**
 * Master Setup > Loss reasons, seen from the pipeline: the opportunity routes read the ORGANISATION's own list and switch (the real routes, a real token, the real rights, the real tables on
 * the in-memory sqlite database), and everything the pipeline did before stays as it was: a lost deal still needs some reason, a code only belongs to a lost deal, reopening clears the code,
 * a code that is no longer listed still reads as itself, and the four writers that never checked a reason (the CSV import, the sync with Outreach, `convertToCrm`, the workflow action) are
 * not made to.
 *
 * The organisations: T (the one under test, whose caller is `$this->caller`) and T2 (another one, with a caller of its own).
 */
class LossReasonsPipelineTest extends TestCase
{
    use BuildsFactsWorld;
    use BuildsLeadsWorld;
    use BuildsLossReasonsWorld;
    use BuildsPipelineWorld;

    /** @var array{id: int, h: array<string, string>} */
    private array $caller;

    /** @var array{id: int, h: array<string, string>} */
    private array $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLossReasonsWorld();
        $this->caller = $this->opportunitiesUser();
        $this->other = $this->opportunitiesUser(self::T2, ['view', 'add', 'edit', 'delete']);
    }

    /**
     * The list the organisation of the caller saves in most of these tests, as a person types it: its own words, two standard codes kept and one reason with no code, which the server
     * makes (`went_cold`).
     *
     * @return list<array{code?: string, label: string}>
     */
    private static function own(): array
    {
        return [['code' => 'price', 'label' => 'Too expensive'], ['label' => 'Went cold'], ['code' => 'other', 'label' => 'Something else']];
    }

    /** @return list<array{code: string, label: string}> the same list as the server keeps and the pipeline answers it */
    private static function ownClean(): array
    {
        return [['code' => 'price', 'label' => 'Too expensive'], ['code' => 'went_cold', 'label' => 'Went cold'], ['code' => 'other', 'label' => 'Something else']];
    }

    private function pipeline(?array $caller = null): array
    {
        return $this->getJson('/api/crm/opportunities/pipeline', ($caller ?? $this->caller)['h'])->assertOk()->json('data.lossReasons');
    }

    /** @param array<string, mixed> $body */
    private function moveToLost(int $id, array $body, ?array $caller = null): \Illuminate\Testing\TestResponse
    {
        return $this->putJson("/api/crm/opportunities/{$id}/stage", ['salesStage' => 'Closed Lost'] + $body, ($caller ?? $this->caller)['h']);
    }

    private function openDeal(int $tenant = self::T, ?array $caller = null): int
    {
        return $this->makeOpportunity($tenant, ['sales_stage' => 'Prospecting', 'assigned_to' => ($caller ?? $this->caller)['id']]);
    }

    // ── the list ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_nothing_saved_the_pipeline_answers_the_standard_seven_exactly_as_before(): void
    {
        $this->assertSame(
            [['code' => 'price', 'label' => 'Price too high'], ['code' => 'no_budget', 'label' => 'No budget'], ['code' => 'no_decision', 'label' => 'No decision made'], ['code' => 'competitor', 'label' => 'Chose a competitor'], ['code' => 'timing', 'label' => 'Timing was wrong'], ['code' => 'no_response', 'label' => 'Stopped responding'], ['code' => 'other', 'label' => 'Other']],
            $this->pipeline(),
        );
        $this->assertStringContainsString('"lossReasons":[{"code":"price","label":"Price too high"}', $this->getJson('/api/crm/opportunities/pipeline', $this->caller['h'])->getContent());
    }

    public function test_the_pipeline_answers_the_organisations_own_list_in_its_own_order_and_another_organisation_still_gets_the_standard_seven(): void
    {
        $this->saveReasons(['reasons' => self::own(), 'required' => false]);

        $this->assertSame(self::ownClean(), $this->pipeline());
        $this->assertSame(['price', 'no_budget', 'no_decision', 'competitor', 'timing', 'no_response', 'other'], array_column($this->pipeline($this->other), 'code'), 'another organisation: nothing saved');
        $this->assertSame(['Too expensive', 'Went cold', 'Something else'], array_column($this->pipeline(), 'label'));
        $this->assertTrue(array_is_list($this->pipeline()));
    }

    public function test_an_organisation_that_saved_only_the_switch_keeps_the_standard_seven(): void
    {
        $this->saveReasons(['reasons' => [], 'required' => true]);

        $this->assertSame('price', $this->pipeline()[0]['code']);
        $this->assertCount(7, $this->pipeline());
    }

    public function test_a_list_saved_for_another_organisation_changes_nothing_here(): void
    {
        $this->saveReasons(['reasons' => self::own(), 'required' => true], self::T2);

        $this->assertCount(7, $this->pipeline(), 'T is untouched');
        $this->assertSame(self::ownClean(), $this->pipeline($this->other));
    }

    // ── what a stage move accepts ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_code_in_the_organisations_list_is_accepted_and_its_words_fill_the_written_reason(): void
    {
        $this->saveReasons(['reasons' => self::own(), 'required' => false]);
        $id = $this->openDeal();

        $res = $this->moveToLost($id, ['lossReasonCode' => 'went_cold'])->assertOk();

        $this->assertSame(['code' => 'went_cold', 'label' => 'Went cold'], $res->json('data.loss_reason'));
        $row = DB::table('crm_opportunities')->find($id);
        $this->assertSame(['went_cold', 'Went cold'], [$row->loss_reason_code, $row->close_reason], 'the older screens and the GTM deal see the organisation\'s words');
    }

    public function test_a_standard_reason_the_organisation_took_out_is_refused_and_so_is_one_nobody_has(): void
    {
        $this->saveReasons(['reasons' => self::own(), 'required' => false]);
        $id = $this->openDeal();

        $this->moveToLost($id, ['lossReasonCode' => 'no_budget'])->assertStatus(422);
        $this->moveToLost($id, ['lossReasonCode' => 'made_up'])->assertStatus(422);
        $this->assertSame('Prospecting', DB::table('crm_opportunities')->find($id)->sales_stage);
        $this->assertNull(DB::table('crm_opportunities')->find($id)->loss_reason_code);

        // while the other organisation still accepts it
        $theirs = $this->openDeal(self::T2, $this->other);
        $this->moveToLost($theirs, ['lossReasonCode' => 'no_budget'], $this->other)->assertOk()->assertJsonPath('data.loss_reason.label', 'No budget');
    }

    public function test_the_listed_codes_are_exactly_the_codes_the_stage_move_accepts(): void
    {
        $this->saveReasons(['reasons' => self::own(), 'required' => false]);

        foreach (array_column($this->pipeline(), 'code') as $code) {
            $this->moveToLost($this->openDeal(), ['lossReasonCode' => $code])->assertOk()->assertJsonPath('data.loss_reason.code', $code);
        }
        $this->moveToLost($this->openDeal(), ['lossReasonCode' => 'timing'])->assertStatus(422);
    }

    public function test_creating_and_editing_a_deal_use_the_same_list(): void
    {
        $this->saveReasons(['reasons' => self::own(), 'required' => false]);

        $created = $this->postJson('/api/crm/opportunities', ['name' => 'Born lost', 'assignedTo' => $this->caller['id'], 'salesStage' => 'Closed Lost', 'lossReasonCode' => 'went_cold'], $this->caller['h'])->assertStatus(201);
        $this->assertSame('Went cold', $created->json('data.loss_reason.label'));
        $this->postJson('/api/crm/opportunities', ['name' => 'Born lost', 'assignedTo' => $this->caller['id'], 'salesStage' => 'Closed Lost', 'lossReasonCode' => 'no_budget'], $this->caller['h'])->assertStatus(422);

        $id = $this->openDeal();
        $this->putJson("/api/crm/opportunities/{$id}", ['salesStage' => 'Closed Lost', 'lossReasonCode' => 'price'], $this->caller['h'])->assertOk()->assertJsonPath('data.loss_reason.label', 'Too expensive');
        $this->putJson("/api/crm/opportunities/{$this->openDeal()}", ['salesStage' => 'Closed Lost', 'lossReasonCode' => 'timing'], $this->caller['h'])->assertStatus(422);
    }

    // ── a deal keeps its code ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_deal_lost_for_a_code_reads_with_the_words_the_organisation_has_today(): void
    {
        $this->saveReasons(['reasons' => [['code' => 'price', 'label' => 'Price too high']], 'required' => false]);
        $id = $this->openDeal();
        $this->moveToLost($id, ['lossReasonCode' => 'price'])->assertOk();

        $this->addReasonsVersion(['reasons' => [['code' => 'price', 'label' => 'Cost more than they wanted']], 'required' => false]);

        $this->assertSame(['code' => 'price', 'label' => 'Cost more than they wanted'], $this->getJson("/api/crm/opportunities/{$id}", $this->caller['h'])->assertOk()->json('data.loss_reason'), 'reworded: the code did not move');
        $this->assertSame('price', DB::table('crm_opportunities')->find($id)->loss_reason_code);
    }

    public function test_a_code_taken_out_of_the_list_still_reads_as_itself_and_is_never_hidden(): void
    {
        $this->saveReasons(['reasons' => self::own(), 'required' => false]);
        $id = $this->makeOpportunity(self::T, ['sales_stage' => 'Closed Lost', 'loss_reason_code' => 'no_budget', 'close_reason' => 'No money', 'assigned_to' => $this->caller['id']]);

        $show = $this->getJson("/api/crm/opportunities/{$id}", $this->caller['h'])->assertOk();
        $this->assertSame(['code' => 'no_budget', 'label' => 'no_budget'], $show->json('data.loss_reason'));
        $this->assertSame('No money', $show->json('data.closeReason'), 'the written reason is untouched');

        $list = $this->getJson('/api/crm/opportunities?per_page=100', $this->caller['h'])->assertOk()->json('data.items');
        $this->assertSame(['code' => 'no_budget', 'label' => 'no_budget'], collect($list)->firstWhere('id', (string) $id)['loss_reason']);
    }

    public function test_a_page_of_deals_asks_the_organisations_list_once(): void
    {
        $this->saveReasons(['reasons' => self::own(), 'required' => false]);
        foreach (range(1, 8) as $n) {
            $this->makeOpportunity(self::T, ['name' => "Lost {$n}", 'sales_stage' => 'Closed Lost', 'loss_reason_code' => $n % 2 === 0 ? 'price' : 'went_cold', 'close_reason' => 'x', 'assigned_to' => $this->caller['id']]);
        }
        DB::flushQueryLog();
        DB::enableQueryLog();

        $res = $this->getJson('/api/crm/opportunities?per_page=100', $this->caller['h'])->assertOk();

        $reads = collect(DB::getQueryLog())->filter(fn (array $q) => str_contains($q['query'], PolicyStore::TABLE))->count();
        DB::disableQueryLog();
        $this->assertSame(1, $reads, 'eight rows, one question to the policy');
        $this->assertCount(8, array_filter($res->json('data.items'), fn (array $i) => $i['loss_reason'] !== null));
        $this->assertEqualsCanonicalizing(['Too expensive', 'Went cold'], array_values(array_unique(array_column(array_column($res->json('data.items'), 'loss_reason'), 'label'))), 'every row has the organisation\'s words');
    }

    // ── the switch ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_with_the_switch_on_a_move_into_lost_needs_a_reason_from_the_list_and_the_refusal_is_the_one_it_always_was(): void
    {
        $this->saveReasons(['reasons' => self::own(), 'required' => true]);
        $id = $this->openDeal();

        $this->moveToLost($id, ['closeReason' => 'Gone quiet'])->assertStatus(422)
            ->assertJsonPath('code', 'loss_reason_required')
            ->assertJsonPath('message', 'Choose why this opportunity was lost.')
            ->assertJsonPath('errors.lossReasonCode.0', 'Required for Closed Lost.');
        $this->assertSame('Prospecting', DB::table('crm_opportunities')->find($id)->sales_stage);

        $this->moveToLost($id, ['lossReasonCode' => 'price'])->assertOk();
    }

    public function test_with_the_switch_off_a_written_reason_is_enough_and_a_lost_deal_still_needs_some_reason(): void
    {
        $this->saveReasons(['reasons' => self::own(), 'required' => false]);

        $this->moveToLost($this->openDeal(), ['closeReason' => 'Gone quiet'])->assertOk()->assertJsonPath('data.loss_reason', null);
        $this->moveToLost($this->openDeal(), [])->assertStatus(422)
            ->assertJsonPath('code', 'reason_required')
            ->assertJsonPath('message', 'Say why this opportunity was lost - it is the only way the pipeline learns from it.');
    }

    public function test_the_switch_is_the_organisations_and_a_saved_off_beats_the_installation(): void
    {
        config(['crm_sales.loss_reason_required' => true]);
        $this->moveToLost($this->openDeal(), ['closeReason' => 'Gone quiet'])->assertStatus(422)->assertJsonPath('code', 'loss_reason_required');   // nothing saved: the installation's switch

        $this->saveReasons(['reasons' => [], 'required' => false]);
        $this->moveToLost($this->openDeal(), ['closeReason' => 'Gone quiet'])->assertOk();   // the organisation saved "no"

        $this->moveToLost($this->openDeal(self::T2, $this->other), ['closeReason' => 'Gone quiet'], $this->other)->assertStatus(422)->assertJsonPath('code', 'loss_reason_required');
    }

    public function test_a_switch_that_is_on_does_not_stop_a_deal_that_is_already_lost_from_being_edited(): void
    {
        $this->saveReasons(['reasons' => self::own(), 'required' => true]);
        $id = $this->makeOpportunity(self::T, ['sales_stage' => 'Closed Lost', 'close_reason' => 'Old words', 'assigned_to' => $this->caller['id']]);

        $this->putJson("/api/crm/opportunities/{$id}", ['name' => 'Renamed after loss'], $this->caller['h'])->assertOk();
    }

    // ── the rules that do not change ─────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_code_belongs_to_a_lost_deal_and_reopening_clears_it(): void
    {
        $this->saveReasons(['reasons' => self::own(), 'required' => false]);
        $open = $this->openDeal();

        $this->putJson("/api/crm/opportunities/{$open}", ['lossReasonCode' => 'price'], $this->caller['h'])->assertStatus(422)->assertJsonPath('code', 'loss_reason_not_lost');

        $lost = $this->openDeal();
        $this->moveToLost($lost, ['lossReasonCode' => 'went_cold'])->assertOk();
        $this->putJson("/api/crm/opportunities/{$lost}/stage", ['salesStage' => 'Qualification'], $this->caller['h'])->assertOk()->assertJsonPath('data.loss_reason', null);
        $this->assertNull(DB::table('crm_opportunities')->find($lost)->loss_reason_code);
    }

    public function test_the_four_writers_that_never_checked_a_reason_are_not_made_to_the_csv_import_is_one_of_them(): void
    {
        $this->saveReasons(['reasons' => self::own(), 'required' => true]);

        $res = $this->postJson('/api/crm/opportunities/import', ['rows' => [['name' => 'Imported as lost', 'assignedTo' => $this->caller['id'], 'salesStage' => 'Closed Lost']]], $this->caller['h'])->assertOk();

        $this->assertSame(1, $res->json('data.created'));
        $this->assertTrue($res->json('data.results.0.ok'), 'imported with no reason even with the switch on');
        $row = DB::table('crm_opportunities')->where('name', 'Imported as lost')->first();
        $this->assertNotNull($row);
        $this->assertSame('Closed Lost', $row->sales_stage);
        $this->assertNull($row->loss_reason_code);
        $this->assertNull($row->close_reason);
    }

    // ── the backfill ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_backfill_finds_a_written_reason_in_the_organisations_own_list_only(): void
    {
        $this->saveReasons(['reasons' => self::own(), 'required' => false]);
        $mine = $this->makeOpportunity(self::T, ['sales_stage' => 'Closed Lost', 'close_reason' => 'Went cold', 'assigned_to' => $this->caller['id']]);
        $standardWords = $this->makeOpportunity(self::T, ['sales_stage' => 'Closed Lost', 'close_reason' => 'No budget', 'assigned_to' => $this->caller['id']]);
        $theirs = $this->makeOpportunity(self::T2, ['sales_stage' => 'Closed Lost', 'close_reason' => 'No budget', 'assigned_to' => $this->other['id']]);

        $backfill = new OpportunityLinkBackfill();
        $result = $backfill->run(self::T, true);
        $backfill->run(self::T2, true);

        $this->assertSame(1, $result['reason_to_set']);
        $this->assertSame(1, $result['reason_unmatched'], '"No budget" is not one of this organisation\'s reasons: it stays words');
        $this->assertSame('went_cold', DB::table('crm_opportunities')->find($mine)->loss_reason_code);
        $this->assertNull(DB::table('crm_opportunities')->find($standardWords)->loss_reason_code);
        $this->assertSame('no_budget', DB::table('crm_opportunities')->find($theirs)->loss_reason_code, 'the other organisation has the standard seven');
    }
}
