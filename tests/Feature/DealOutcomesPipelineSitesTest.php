<?php

namespace Tests\Feature;

use App\Domain\Crm\Leads\LeadConversionOptions;
use App\Domain\Crm\Sales\ForecastSnapshots;
use App\Domain\Crm\Sales\GtmResync;
use App\Domain\Crm\Sales\OpportunityEvents;
use App\Domain\Crm\Sales\OpportunityGtmSyncBridge;
use App\Domain\Crm\Sales\OpportunityLinkBackfill;
use App\Domain\Crm\Sales\OpportunityRules;
use App\Domain\Crm\Sales\OpportunitySweep;
use App\Domain\Crm\Sales\OpportunityWon;
use App\Domain\MasterSetup\PolicyStore;
use App\Http\Controllers\Api\Gtm\DealController;
use App\Services\Crm\DealOutcomes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsDealOutcomesWorld;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\Support\BuildsPipelineWorld;
use Tests\TestCase;

/**
 * Every place of the CRM pipeline that spells "won" and "lost" now takes the organisation's own two stages (Master Setup > Won and lost stages): the win that makes the customer, the loss rules and
 * the reason a lost deal needs, the "is this deal open" test and the forecast and the weekly check built on it, the answer the board reads, the bridge to the GTM deals and what converts a GTM deal.
 * For each one, with NOTHING saved the behaviour is the old behaviour in the old way of comparing (the existing tests of each site stay green unchanged), and with a saved pair the organisation's
 * words decide and the old words mean nothing; another organisation is never touched; and a host without the policy table behaves as if nothing were saved.
 *
 * The organisation under test, 1, saves "Deal Won" as won and "Dropped" as lost; organisation 2 saves nothing. Nothing here sends anything.
 */
class DealOutcomesPipelineSitesTest extends TestCase
{
    use BuildsDealOutcomesWorld;
    use BuildsFactsWorld;
    use BuildsLeadsWorld;
    use BuildsPipelineWorld;

    /** @var array{id: int, h: array<string, string>} */
    private array $caller;

    /** @var array{id: int, h: array<string, string>} */
    private array $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDealOutcomesWorld();
        (require base_path('database/migrations/2026_12_27_090100_add_source_signal_to_crm_opportunities.php'))->up();
        (require base_path('database/migrations/2026_12_26_100000_add_primary_and_role_to_crm_contacts.php'))->up();
        $this->caller = $this->opportunitiesUser();
        $this->other = $this->opportunitiesUser(self::T2);
    }

    private function chooseOwn(): void
    {
        $this->saveOutcomes(['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped']);
    }

    private function move(int $id, string $stage, array $body = [], ?array $as = null): \Illuminate\Testing\TestResponse
    {
        return $this->putJson("/api/crm/opportunities/{$id}/stage", ['salesStage' => $stage] + $body, ($as ?? $this->caller)['h']);
    }

    private function deal(string $stage, int $tenant = self::T, array $over = []): int
    {
        return $this->makeOpportunity($tenant, $over + ['name' => 'Greenfield ' . uniqid() . ' - Opportunity', 'sales_stage' => $stage, 'assigned_to' => ($tenant === self::T ? $this->caller : $this->other)['id']]);
    }

    private function organisations(): int
    {
        return DB::table('crm_organizations')->count();
    }

    // ── row 1: the win that makes the customer ──────────────────────────────────────────────────────────────────────────────────

    public function test_nothing_saved_the_win_is_the_move_into_closed_won_compared_exactly_as_before(): void
    {
        $this->assertTrue(OpportunityWon::isWin('Prospecting', 'Closed Won'));
        $this->assertTrue(OpportunityWon::isWin('Prospecting', 'Closed Won', self::T));
        $this->assertTrue(OpportunityWon::isWin(null, '  Closed Won '), 'outer spaces do not count');
        $this->assertFalse(OpportunityWon::isWin('Prospecting', 'closed won', self::T), 'the win is exact: capitals count');
        $this->assertFalse(OpportunityWon::isWin('Closed Won', 'Closed Won', self::T), 'only the TRANSITION is the win');
        $this->assertFalse(OpportunityWon::isWin('Prospecting', 'Deal Won', self::T), 'a stage that is no organisation\'s won stage is just a stage');
        $this->assertFalse(OpportunityWon::isWin('Prospecting', null, self::T));
    }

    public function test_a_saved_won_stage_is_the_win_and_the_old_word_is_not_and_it_stays_exact(): void
    {
        $this->chooseOwn();

        $this->assertTrue(OpportunityWon::isWin('Prospecting', 'Deal Won', self::T));
        $this->assertTrue(OpportunityWon::isWin(null, ' Deal Won ', self::T));
        $this->assertFalse(OpportunityWon::isWin('Prospecting', 'Closed Won', self::T), 'the old word means nothing to this organisation now');
        $this->assertFalse(OpportunityWon::isWin('Prospecting', 'deal won', self::T), 'still exact: capitals count');
        $this->assertFalse(OpportunityWon::isWin('Deal Won', 'Deal Won', self::T));
        $this->assertTrue(OpportunityWon::isWin('Prospecting', 'Closed Won', self::T2), 'another organisation');
        $this->assertTrue(OpportunityWon::isWin('Prospecting', 'Closed Won'), 'a caller with no organisation to ask for is unchanged');
    }

    public function test_a_deal_moved_into_the_organisations_won_stage_makes_the_customer_and_the_old_stage_no_longer_does(): void
    {
        $this->chooseOwn();
        $oldWord = $this->deal('Prospecting');
        $newWord = $this->deal('Prospecting');

        $this->move($oldWord, 'Closed Won')->assertOk();
        $this->assertSame(0, $this->organisations(), 'Closed Won is no win for an organisation whose won stage is Deal Won');

        $this->move($newWord, 'Deal Won')->assertOk();
        $this->assertSame(1, $this->organisations(), 'the customer is made');
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'crm.opportunity.customer_converted')->count());
        $this->assertNotNull(DB::table('crm_opportunities')->where('id', $newWord)->value('organization_id'));
    }

    public function test_nothing_saved_a_deal_moved_into_closed_won_makes_the_customer_and_deal_won_is_just_a_stage(): void
    {
        $a = $this->deal('Prospecting');
        $b = $this->deal('Prospecting');

        $this->move($b, 'Deal Won')->assertOk();
        $this->assertSame(0, $this->organisations());

        $this->move($a, 'Closed Won')->assertOk();
        $this->assertSame(1, $this->organisations());
    }

    public function test_another_organisation_still_wins_on_closed_won_when_this_one_chose_its_own(): void
    {
        $this->chooseOwn();
        $theirs = $this->deal('Prospecting', self::T2);

        $this->move($theirs, 'Closed Won', [], $this->other)->assertOk();

        $this->assertSame(1, $this->organisations());
        $this->assertSame(self::T2, (int) DB::table('crm_organizations')->value('sub_institute_id'));
    }

    public function test_a_host_without_the_policy_table_still_wins_on_closed_won(): void
    {
        Schema::drop(PolicyStore::TABLE);
        $id = $this->deal('Prospecting');

        $this->move($id, 'Closed Won')->assertOk();

        $this->assertSame(1, $this->organisations(), 'the win never fails because Master Setup is not there');
        $this->assertTrue(OpportunityWon::isWin('Prospecting', 'Closed Won', self::T));
    }

    public function test_a_policy_that_cannot_be_read_does_not_stop_the_win_and_is_the_standard_word(): void
    {
        // a table of that name that is not the policy table: every question to it fails with a real database error, which the reader does not hide
        Schema::drop(PolicyStore::TABLE);
        Schema::create(PolicyStore::TABLE, fn ($table) => $table->id());
        $id = $this->deal('Prospecting');

        $this->assertTrue(OpportunityWon::isWin('Prospecting', 'Closed Won', self::T), 'the unreadable policy is the standard word, with a line in the log');
        $this->assertFalse(OpportunityWon::isWin('Prospecting', 'Deal Won', self::T));

        $this->assertNotNull(OpportunityWon::afterChange(self::T, $id, 'Prospecting', 'Closed Won', $this->caller['id']), 'and the win acts, as it always did');
        $this->assertSame(1, $this->organisations());
    }

    // ── row 2: the loss rules ───────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_nothing_saved_a_lost_stage_is_closed_lost_without_regard_to_case(): void
    {
        $this->assertTrue(OpportunityRules::isClosedLost('Closed Lost'));
        $this->assertTrue(OpportunityRules::isClosedLost(' closed LOST '));
        $this->assertTrue(OpportunityRules::isClosedLost('closed lost', self::T));
        $this->assertFalse(OpportunityRules::isClosedLost('Dropped', self::T));
        $this->assertFalse(OpportunityRules::isClosedLost(null, self::T));
    }

    public function test_a_saved_lost_stage_is_the_loss_and_the_old_word_is_not(): void
    {
        $this->chooseOwn();
        $reader = new DealOutcomes();

        $this->assertTrue(OpportunityRules::isClosedLost('Dropped', self::T));
        $this->assertTrue(OpportunityRules::isClosedLost(' dropped ', self::T, $reader), 'case and outer spaces do not matter, as before');
        $this->assertFalse(OpportunityRules::isClosedLost('Closed Lost', self::T));
        $this->assertTrue(OpportunityRules::isClosedLost('Closed Lost', self::T2));
        $this->assertTrue(OpportunityRules::isClosedLost('Closed Lost'), 'a caller with no organisation to ask for is unchanged');
    }

    public function test_nothing_saved_a_move_into_closed_lost_needs_a_reason_and_dropped_does_not(): void
    {
        $a = $this->deal('Prospecting');
        $b = $this->deal('Prospecting');

        $this->move($a, 'Closed Lost')->assertStatus(422)->assertJsonPath('code', 'reason_required');
        $this->move($b, 'Dropped')->assertOk();
    }

    public function test_a_saved_lost_stage_needs_the_reason_and_closed_lost_does_not(): void
    {
        $this->chooseOwn();
        $a = $this->deal('Prospecting');
        $b = $this->deal('Prospecting');

        $this->move($a, 'Dropped')->assertStatus(422)->assertJsonPath('code', 'reason_required');
        $this->move($a, 'Dropped', ['closeReason' => 'Gone quiet'])->assertOk();
        $this->move($b, 'Closed Lost')->assertOk();
    }

    public function test_a_code_is_for_a_lost_deal_only_and_the_refusal_names_the_organisations_lost_stage(): void
    {
        $open = $this->deal('Prospecting');
        $this->move($open, 'Qualification', ['lossReasonCode' => 'price'])->assertStatus(422)->assertJsonPath('code', 'loss_reason_not_lost')->assertJsonPath('errors.lossReasonCode.0', 'Only for Closed Lost.');

        $this->chooseOwn();
        $this->move($open, 'Qualification', ['lossReasonCode' => 'price'])->assertStatus(422)->assertJsonPath('errors.lossReasonCode.0', 'Only for Dropped.');
        $this->move($open, 'Closed Lost', ['lossReasonCode' => 'price'])->assertStatus(422)->assertJsonPath('code', 'loss_reason_not_lost');
        $this->move($open, 'Dropped', ['lossReasonCode' => 'price'])->assertOk()->assertJsonPath('data.loss_reason.code', 'price');
    }

    public function test_reopening_a_deal_that_was_lost_in_the_organisations_stage_clears_its_code(): void
    {
        $this->chooseOwn();
        $id = $this->deal('Prospecting');
        $this->move($id, 'Dropped', ['lossReasonCode' => 'price'])->assertOk();
        $this->assertSame('price', DB::table('crm_opportunities')->where('id', $id)->value('loss_reason_code'));

        $this->move($id, 'Qualification')->assertOk();

        $this->assertNull(DB::table('crm_opportunities')->where('id', $id)->value('loss_reason_code'), 'a reopened deal is no longer lost');
    }

    public function test_a_deal_created_in_the_lost_stage_needs_a_reason_too_and_the_edit_follows_the_same_rule(): void
    {
        $this->chooseOwn();

        $this->postJson('/api/crm/opportunities', ['name' => 'Born lost', 'assignedTo' => $this->caller['id'], 'salesStage' => 'Dropped'], $this->caller['h'])->assertStatus(422)->assertJsonPath('code', 'reason_required');
        $this->postJson('/api/crm/opportunities', ['name' => 'Born closed lost', 'assignedTo' => $this->caller['id'], 'salesStage' => 'Closed Lost'], $this->caller['h'])->assertCreated();

        $id = $this->deal('Prospecting');
        $this->putJson("/api/crm/opportunities/{$id}", ['salesStage' => 'Dropped'], $this->caller['h'])->assertStatus(422)->assertJsonPath('code', 'reason_required');
        $this->putJson("/api/crm/opportunities/{$id}", ['salesStage' => 'Dropped', 'closeReason' => 'Gone quiet'], $this->caller['h'])->assertOk();
    }

    public function test_the_lead_conversion_check_refuses_an_opportunity_born_in_the_organisations_lost_stage(): void
    {
        $lead = (object) ['id' => 1, 'sub_institute_id' => self::T, 'product_master_id' => null];
        $options = fn (string $stage) => LeadConversionOptions::fromInput(['opportunity' => ['stage' => $stage]]);

        $this->assertNull(LeadConversionOptions::problem($options('Dropped'), $lead, self::T, false, false, null, true), 'nothing saved: Dropped is a stage like any other');
        $this->assertStringContainsString('cannot start as Closed Lost.', LeadConversionOptions::problem($options('Closed Lost'), $lead, self::T, false, false, null, true)['message']);

        $this->chooseOwn();
        $this->assertSame('reason_required', LeadConversionOptions::problem($options('Dropped'), $lead, self::T, false, false, null, true)['code']);
        $this->assertStringContainsString('cannot start as Dropped.', LeadConversionOptions::problem($options('Dropped'), $lead, self::T, false, false, null, true)['message']);
        $this->assertNull(LeadConversionOptions::problem($options('Closed Lost'), $lead, self::T, false, false, null, true));
    }

    public function test_the_backfill_counts_the_organisations_lost_deals(): void
    {
        $this->deal('Dropped', self::T, ['close_reason' => 'Price too high']);
        $this->deal('Closed Lost', self::T, ['close_reason' => 'Price too high']);

        [$before] = (new OpportunityLinkBackfill())->plan(self::T);
        $this->assertSame(1, $before['lost'], 'nothing saved: only Closed Lost is lost');

        $this->chooseOwn();
        [$after, $plan] = (new OpportunityLinkBackfill())->plan(self::T);

        $this->assertSame(1, $after['lost']);
        $this->assertSame(1, $after['reason_to_set'], 'the written reason of the deal in Dropped is matched to its code');
        $this->assertSame(['loss_reason_code' => 'price'], array_values($plan)[0]);
    }

    // ── rows 3, 4, 5: is the deal open ──────────────────────────────────────────────────────────────────────────────────────────

    public function test_open_means_not_in_the_won_and_lost_stages_and_nothing_saved_those_are_the_old_two_compared_as_before(): void
    {
        foreach (['Closed Won', 'closed lost', ' CLOSED WON '] as $closed) {
            $this->assertFalse(OpportunityEvents::isOpen($closed), $closed);
            $this->assertFalse(OpportunityEvents::isOpen($closed, self::T), $closed);
        }
        foreach (['Deal Won', 'Dropped', 'Prospecting', '', null] as $open) {
            $this->assertTrue(OpportunityEvents::isOpen($open, self::T), var_export($open, true));
        }
    }

    public function test_a_saved_pair_is_what_closes_a_deal_and_the_old_words_open_it(): void
    {
        $this->chooseOwn();
        $reader = new DealOutcomes();

        $this->assertFalse(OpportunityEvents::isOpen('Deal Won', self::T));
        $this->assertFalse(OpportunityEvents::isOpen(' dropped ', self::T, $reader), 'case and outer spaces do not matter, as before');
        $this->assertTrue(OpportunityEvents::isOpen('Closed Won', self::T));
        $this->assertTrue(OpportunityEvents::isOpen('Closed Lost', self::T));
        $this->assertFalse(OpportunityEvents::isOpen('Closed Won', self::T2), 'another organisation');
        $this->assertFalse(OpportunityEvents::isOpen('Closed Won'), 'a caller with no organisation to ask for is unchanged');
    }

    /** One deal of each stage worth 100, 200, 400, 800 in INR for the organisation. @return array<string, int> */
    private function pricedDeals(int $tenant): array
    {
        $ids = [];
        foreach (['Prospecting' => 100, 'Closed Won' => 200, 'Deal Won' => 400, 'Dropped' => 800] as $stage => $amount) {
            $ids[$stage] = $this->deal($stage, $tenant, ['amount' => $amount, 'currency' => 'INR']);
        }

        return $ids;
    }

    /** @return array{open_count: int, open_value: float} the organisation's total row for INR */
    private function forecast(int $tenant): array
    {
        $row = collect((new ForecastSnapshots())->compute($tenant))->first(fn ($r) => $r['scope'] === 'total' && $r['currency'] === 'INR');

        return ['open_count' => (int) ($row['open_count'] ?? 0), 'open_value' => (float) ($row['open_value'] ?? 0)];
    }

    public function test_the_forecast_counts_the_deals_that_are_not_in_the_old_two_stages_when_nothing_is_saved(): void
    {
        $this->pricedDeals(self::T);

        $this->assertSame(['open_count' => 3, 'open_value' => 1300.0], $this->forecast(self::T), 'Prospecting, Deal Won and Dropped are open');
    }

    public function test_the_forecast_follows_the_saved_pair_for_that_organisation_alone(): void
    {
        $this->pricedDeals(self::T);
        $this->pricedDeals(self::T2);
        $this->chooseOwn();

        $this->assertSame(['open_count' => 2, 'open_value' => 300.0], $this->forecast(self::T), 'Prospecting and Closed Won are open now');
        $this->assertSame(['open_count' => 3, 'open_value' => 1300.0], $this->forecast(self::T2), 'another organisation is as it was');
    }

    /** The three tables the weekly check reads for "the last thing that happened to a deal" (cut down to the columns it asks for). */
    private function sweepWorld(): void
    {
        Schema::create('crm_opportunity_comments', function ($table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('opportunity_id')->nullable();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('crm_email_links', function ($table) {
            $table->bigIncrements('id');
            $table->string('linked_type')->nullable();
            $table->unsignedBigInteger('linked_id')->nullable();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('task_management_calendar_events', function ($table) {
            $table->bigIncrements('id');
            $table->string('linked_type')->nullable();
            $table->unsignedBigInteger('linked_id')->nullable();
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->string('status')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });
    }

    public function test_the_weekly_check_looks_at_the_deals_that_are_not_in_the_old_two_stages_when_nothing_is_saved(): void
    {
        $this->sweepWorld();
        $this->pricedDeals(self::T);
        $this->pricedDeals(self::T2);

        $this->assertSame(3, OpportunitySweep::run(500, null, self::T)['checked']);
        $this->assertSame(6, OpportunitySweep::run()['checked'], 'every organisation at once: the same three each');
    }

    public function test_the_weekly_check_judges_each_deal_by_the_words_of_its_own_organisation(): void
    {
        $this->sweepWorld();
        $this->pricedDeals(self::T);
        $this->pricedDeals(self::T2);
        $this->chooseOwn();

        $this->assertSame(2, OpportunitySweep::run(500, null, self::T)['checked'], 'Prospecting and Closed Won');
        $this->assertSame(3, OpportunitySweep::run(500, null, self::T2)['checked']);
        $this->assertSame(5, OpportunitySweep::run()['checked'], 'both at once: 2 + 3');
    }

    // ── the board's answer ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_nothing_saved_the_pipeline_answer_is_exactly_what_it_was(): void
    {
        $this->assertSame(['stages', 'lossReasons'], array_keys($this->getJson('/api/crm/opportunities/pipeline', $this->caller['h'])->assertOk()->json('data')));

        $this->saveOutcomes(['won_stage' => 'Closed Won', 'lost_stage' => 'Closed Lost']);
        $this->assertSame(['stages', 'lossReasons'], array_keys($this->getJson('/api/crm/opportunities/pipeline', $this->caller['h'])->assertOk()->json('data')), 'saving today\'s own words changes nothing either');
    }

    public function test_a_saved_pair_is_in_the_pipeline_answer_for_that_organisation_only(): void
    {
        $this->chooseOwn();

        $own = $this->getJson('/api/crm/opportunities/pipeline', $this->caller['h'])->assertOk();
        $this->assertSame(['stages', 'lossReasons', 'won', 'lost'], array_keys($own->json('data')), 'added after what was there');
        $this->assertSame(['Deal Won', 'Dropped'], [$own->json('data.won'), $own->json('data.lost')]);

        $this->assertSame(['stages', 'lossReasons'], array_keys($this->getJson('/api/crm/opportunities/pipeline', $this->other['h'])->assertOk()->json('data')));
    }

    // ── row 13: the bridge to the GTM deals ─────────────────────────────────────────────────────────────────────────────────────

    public function test_a_deal_in_the_organisations_won_or_lost_stage_is_a_won_or_lost_gtm_deal_and_every_other_stage_goes_as_before(): void
    {
        $this->saveOutcomes(['won_stage' => 'Signed', 'lost_stage' => 'Dropped']);

        // `Closed Won` and `Closed Lost` stay in the shared list for everybody: once the organisation chose its own two stages they are ordinary stages, not a win or a loss in the GTM deals either
        $expected = ['Signed' => 'won', 'Dropped' => 'lost', 'Closed Won' => 'discovery', 'Closed Lost' => 'discovery', 'Negotiation/Review' => 'negotiation', 'Prospecting' => 'discovery'];
        foreach ($expected as $stage => $gtm) {
            $opportunity = $this->deal($stage);
            $dealId = OpportunityGtmSyncBridge::syncOpportunityToGtm(self::T, $opportunity);

            $this->assertSame($gtm, DB::table('gtm_deals')->where('id', $dealId)->value('stage'), $stage);
            $this->assertSame(in_array($gtm, ['won', 'lost'], true), DB::table('gtm_deals')->where('id', $dealId)->value('closed_at') !== null, "{$stage}: a won or lost deal is closed");
        }
    }

    public function test_nothing_saved_the_bridge_is_what_it_was_in_both_directions(): void
    {
        $a = OpportunityGtmSyncBridge::syncOpportunityToGtm(self::T, $this->deal('Closed Won'));
        $b = OpportunityGtmSyncBridge::syncOpportunityToGtm(self::T, $this->deal('Signed'));

        $this->assertSame(['won', 'discovery'], [DB::table('gtm_deals')->where('id', $a)->value('stage'), DB::table('gtm_deals')->where('id', $b)->value('stage')]);
        foreach (['won' => 'Closed Won', 'lost' => 'Closed Lost', 'negotiation' => 'Negotiation/Review', 'proposal' => 'Proposal/Price Quote', 'qualification' => 'Qualification', 'discovery' => 'Needs Analysis'] as $gtm => $crm) {
            $this->assertSame($crm, OpportunityGtmSyncBridge::mapGtmStageToSalesStage($gtm), $gtm);
            $this->assertSame($crm, OpportunityGtmSyncBridge::mapGtmStageToSalesStage($gtm, self::T), $gtm . ' for an organisation that chose nothing');
        }
    }

    public function test_a_won_gtm_deal_comes_back_as_the_organisations_won_stage_and_makes_the_customer(): void
    {
        $this->saveOutcomes(['won_stage' => 'Signed', 'lost_stage' => 'Dropped']);
        $won = $this->makeDeal(self::T, ['stage' => 'won', 'closed_at' => now()]);
        $lost = $this->makeDeal(self::T, ['stage' => 'lost', 'closed_at' => now()]);

        $wonOpportunity = OpportunityGtmSyncBridge::syncGtmDealToOpportunity(self::T, $won);
        $lostOpportunity = OpportunityGtmSyncBridge::syncGtmDealToOpportunity(self::T, $lost);

        $this->assertSame(['Signed', 'Dropped'], [DB::table('crm_opportunities')->where('id', $wonOpportunity)->value('sales_stage'), DB::table('crm_opportunities')->where('id', $lostOpportunity)->value('sales_stage')]);
        $this->assertSame(100, (int) DB::table('crm_opportunities')->where('id', $wonOpportunity)->value('probability'));
    }

    public function test_an_existing_opportunity_follows_its_gtm_deal_into_the_organisations_won_stage_and_the_win_acts(): void
    {
        $this->saveOutcomes(['won_stage' => 'Signed', 'lost_stage' => 'Dropped']);
        $opportunity = $this->deal('Negotiation/Review');
        $dealId = OpportunityGtmSyncBridge::syncOpportunityToGtm(self::T, $opportunity);
        DB::table('gtm_deals')->where('id', $dealId)->update(['stage' => 'won']);

        OpportunityGtmSyncBridge::syncGtmDealToOpportunity(self::T, $dealId);

        $this->assertSame('Signed', DB::table('crm_opportunities')->where('id', $opportunity)->value('sales_stage'));
        $this->assertSame(1, $this->organisations(), 'the move into the won stage made the customer');
    }

    public function test_the_gtm_resync_judges_a_deal_by_the_same_words_as_the_sync(): void
    {
        $opportunity = (object) ['id' => 1, 'sub_institute_id' => self::T, 'sales_stage' => 'Dropped', 'name' => 'A', 'amount' => 100, 'currency' => 'INR', 'closing_date' => null, 'close_reason' => 'Gone'];
        $deal = (object) ['name' => 'A', 'amount' => 100, 'currency' => 'INR', 'stage' => 'lost', 'expected_close_date' => null, 'close_reason' => 'Gone', 'closed_at' => '2026-12-01 00:00:00'];

        $this->assertTrue(GtmResync::differs($opportunity, $deal), 'nothing saved: Dropped is a discovery-stage deal, the lost GTM deal is out of step');

        $this->chooseOwn();
        $this->assertFalse(GtmResync::differs($opportunity, $deal), 'Dropped is this organisation\'s lost stage: the deal is in step');
        $this->assertFalse(GtmResync::differs($opportunity, $deal, new DealOutcomes()));
    }

    // ── row 14: a GTM deal converted to CRM ─────────────────────────────────────────────────────────────────────────────────────

    private function convert(int $dealId, ?array $as = null): \Illuminate\Http\JsonResponse
    {
        $request = Request::create('/api/gtm/deals/' . $dealId . '/convert-to-crm', 'POST');
        $request->headers->set('Authorization', ($as ?? $this->caller)['h']['Authorization']);

        return app(DealController::class)->convertToCrm($request, $dealId);
    }

    public function test_converting_a_gtm_deal_makes_an_opportunity_in_the_organisations_own_stage(): void
    {
        $this->chooseOwn();
        $expected = ['won' => 'Deal Won', 'lost' => 'Dropped', 'negotiation' => 'Negotiation/Review', 'proposal' => 'Proposal/Price Quote', 'discovery' => 'Needs Analysis'];

        foreach ($expected as $gtm => $crm) {
            $response = $this->convert($this->makeDeal(self::T, ['stage' => $gtm]));
            $this->assertSame(201, $response->getStatusCode());
            $this->assertSame($crm, DB::table('crm_opportunities')->where('id', $response->getData(true)['data']['crm_opportunity_id'])->value('sales_stage'), $gtm);
        }
    }

    public function test_converting_a_gtm_deal_of_another_organisation_still_says_closed_won(): void
    {
        $this->chooseOwn();
        $response = $this->convert($this->makeDeal(self::T2, ['stage' => 'won']), $this->other);

        $this->assertSame('Closed Won', DB::table('crm_opportunities')->where('id', $response->getData(true)['data']['crm_opportunity_id'])->value('sales_stage'));
    }
}
