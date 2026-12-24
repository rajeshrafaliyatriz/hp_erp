<?php

namespace Tests\Feature;

use App\Domain\Ask\AskRecords;
use App\Domain\Crm\Sales\QuoteBuilder;
use App\Domain\Gtm\Workflows\StepSkipped;
use App\Domain\Gtm\Workflows\WorkflowActions;
use App\Domain\Gtm\Workflows\WorkflowCatalog;
use App\Domain\Gtm\Workflows\WorkflowContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsDealOutcomesWorld;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\Support\BuildsPipelineWorld;
use Tests\TestCase;

/**
 * The workflow engine, Ask and the quote builder read the organisation's own won and lost stages (Master Setup > Won and lost stages) the way the pipeline does, each in its own way of comparing:
 * the workflow check and the workflow action ask a reason for the lost stage EXACTLY as it is spelled, the workflow's "still open" field and the quote builder compare without regard to case, Ask
 * compares by a part of the word. Nothing saved, every one behaves as it did; with a saved pair the organisation's words decide and the old words mean nothing; another organisation is not touched.
 *
 * Organisation 1 saves "Deal Won" and "Dropped"; organisation 2 saves nothing. Nothing here sends anything (a workflow action only moves a stage).
 */
class DealOutcomesWorkflowSitesTest extends TestCase
{
    use BuildsDealOutcomesWorld;
    use BuildsFactsWorld;
    use BuildsLeadsWorld;
    use BuildsPipelineWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDealOutcomesWorld();
    }

    private function chooseOwn(): void
    {
        $this->saveOutcomes(['won_stage' => 'Deal Won', 'lost_stage' => 'Dropped']);
    }

    private function deal(string $stage, int $tenant = self::T): int
    {
        return $this->makeOpportunity($tenant, ['sales_stage' => $stage, 'assigned_to' => 1]);
    }

    // ── row 11: the check a workflow gets when it is saved ──────────────────────────────────────────────────────────────────────

    /** @return list<string> what is wrong with a workflow that moves a deal to the stage, with no reason */
    private function problems(string $stage, int $tenant = self::T, string $reason = ''): array
    {
        return WorkflowCatalog::validate($tenant, 'crm.opportunity.stage_changed', [], [['type' => 'set_opportunity_stage', 'params' => ['stage' => $stage, 'reason' => $reason]]]);
    }

    public function test_nothing_saved_a_workflow_that_moves_a_deal_to_closed_lost_needs_a_reason_and_dropped_does_not(): void
    {
        $this->assertSame(['Action 1: Closed Lost needs a reason.'], $this->problems('Closed Lost'));
        $this->assertSame([], $this->problems('Closed Lost', reason: 'The customer chose another supplier'));
        $this->assertSame([], $this->problems('Dropped'));
        $this->assertSame([], $this->problems('Deal Won'));
    }

    public function test_a_saved_lost_stage_is_the_one_a_workflow_needs_a_reason_for_exactly_as_it_is_spelled(): void
    {
        $this->chooseOwn();

        $this->assertSame(['Action 1: Dropped needs a reason.'], $this->problems('Dropped'));
        $this->assertSame([], $this->problems('Dropped', reason: 'Gone quiet'));
        $this->assertSame([], $this->problems('Closed Lost'), 'the old word is just a stage for this organisation');
        $this->assertSame(['Action 1: Closed Lost needs a reason.'], $this->problems('Closed Lost', self::T2), 'another organisation');
    }

    // ── row 10: the action that moves a deal ────────────────────────────────────────────────────────────────────────────────────

    /** @return array<string, mixed> what the action reports */
    private function setStage(int $opportunity, string $stage, string $reason = '', int $tenant = self::T): array
    {
        $ctx = ['values' => [], 'ids' => ['opportunity' => $opportunity]];

        return (new WorkflowActions())->run('set_opportunity_stage', ['stage' => $stage, 'reason' => $reason], $ctx, (object) ['sub_institute_id' => $tenant, 'id' => 1], (object) ['id' => 1, 'created_by' => null]);
    }

    public function test_nothing_saved_the_action_needs_a_reason_for_closed_lost_only_and_leaves_a_closed_deal_alone(): void
    {
        $a = $this->deal('Prospecting');
        try {
            $this->setStage($a, 'Closed Lost');
            $this->fail('a reason was needed');
        } catch (\RuntimeException $e) {
            $this->assertSame('Closed Lost needs a reason and none was given.', $e->getMessage());
        }

        $this->assertSame('Dropped', $this->setStage($a, 'Dropped')['to'], 'no reason for a stage that is not the lost one');
        $this->assertSame('Closed Won', $this->setStage($this->deal('Prospecting'), 'Closed Won')['to']);

        $this->expectException(StepSkipped::class);
        $this->setStage($this->deal('Closed Won'), 'Qualification');
    }

    public function test_a_saved_pair_changes_which_stage_needs_a_reason_and_which_deals_are_closed(): void
    {
        $this->chooseOwn();
        $a = $this->deal('Prospecting');

        try {
            $this->setStage($a, 'Dropped');
            $this->fail('a reason was needed');
        } catch (\RuntimeException $e) {
            $this->assertSame('Dropped needs a reason and none was given.', $e->getMessage());
        }
        $this->assertSame('Dropped', $this->setStage($a, 'Dropped', 'Gone quiet')['to']);
        $this->assertSame('Gone quiet', DB::table('crm_opportunities')->where('id', $a)->value('close_reason'));
        $this->assertSame('Closed Lost', $this->setStage($this->deal('Prospecting'), 'Closed Lost')['to'], 'no reason: it is just a stage for this organisation');

        // a deal in the old won stage is open for this organisation: the action moves it; one in the organisation's own won stage is closed: the action leaves it alone
        $this->assertSame('Qualification', $this->setStage($this->deal('Closed Won'), 'Qualification')['to']);
        $this->expectException(StepSkipped::class);
        $this->setStage($this->deal('Deal Won'), 'Qualification');
    }

    public function test_another_organisation_keeps_closed_lost_for_the_action(): void
    {
        $this->chooseOwn();

        $this->expectExceptionMessage('Closed Lost needs a reason and none was given.');
        $this->setStage($this->deal('Prospecting', self::T2), 'Closed Lost', tenant: self::T2);
    }

    // ── row 9: the workflow field "still open" ──────────────────────────────────────────────────────────────────────────────────

    /** Everything the context reads about a deal beyond the stage, cut down to the columns it asks for. */
    private function contextWorld(): void
    {
        foreach (['crm_opportunity_comments' => ['opportunity_id', 'sub_institute_id'], 'crm_email_links' => ['linked_id', 'sub_institute_id']] as $table => $columns) {
            Schema::create($table, function ($t) use ($columns) {
                $t->bigIncrements('id');
                foreach ($columns as $column) {
                    $t->unsignedBigInteger($column)->nullable();
                }
                $t->string('linked_type')->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }
        Schema::create('task_management_calendar_events', function ($t) {
            $t->bigIncrements('id');
            $t->string('linked_type')->nullable();
            $t->unsignedBigInteger('linked_id')->nullable();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('status')->nullable();
            $t->timestamp('deleted_at')->nullable();
            $t->timestamp('updated_at')->nullable();
        });
        Schema::create('crm_quotes', function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->unsignedBigInteger('opportunity_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });
    }

    private function isOpenField(string $stage, int $tenant = self::T): bool
    {
        $id = $this->deal($stage, $tenant);
        $loaded = WorkflowContext::load($tenant, 'crm.opportunity.stage_changed', 'crm_opportunities', $id, []);

        return $loaded['values']['opportunity.is_open'];
    }

    public function test_nothing_saved_the_still_open_field_is_false_for_the_old_two_stages_without_regard_to_case(): void
    {
        $this->contextWorld();

        $this->assertFalse($this->isOpenField('Closed Won'));
        $this->assertFalse($this->isOpenField('closed LOST'));
        $this->assertTrue($this->isOpenField('Deal Won'));
        $this->assertTrue($this->isOpenField('Prospecting'));
    }

    public function test_a_saved_pair_is_what_the_still_open_field_means(): void
    {
        $this->contextWorld();
        $this->chooseOwn();

        $this->assertFalse($this->isOpenField('Deal Won'));
        $this->assertFalse($this->isOpenField('dropped'));
        $this->assertTrue($this->isOpenField('Closed Won'));
        $this->assertTrue($this->isOpenField('Closed Lost'));
        $this->assertFalse($this->isOpenField('Closed Won', self::T2), 'another organisation');
    }

    // ── the quote builder ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_draft_quote_is_not_prepared_for_a_deal_in_the_organisations_won_stage_and_the_reason_names_it(): void
    {
        $won = DB::table('crm_opportunities')->find($this->deal('Closed Won'));
        $this->assertSame(['ok' => false, 'reason' => 'the Opportunity is already Closed Won'], QuoteBuilder::fromOpportunity($won, self::T, 1, null));

        $this->chooseOwn();
        $own = DB::table('crm_opportunities')->find($this->deal('Deal Won'));
        $this->assertSame(['ok' => false, 'reason' => 'the Opportunity is already Deal Won'], QuoteBuilder::fromOpportunity($own, self::T, 1, null));
    }

    // ── row 15: Ask ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<string> the stages Ask calls open for the organisation ('-' for none), out of one deal of each stage */
    private function askOpen(int $tenant = self::T): array
    {
        $ids = [];
        foreach ([null, 'Prospecting', 'Closed Won', 'Closed Lost', 'Deal Won', 'Dropped', 'Signed'] as $stage) {
            $ids[] = $this->deal($stage ?? '', $tenant);
        }
        DB::table('crm_opportunities')->whereIn('id', $ids)->where('sales_stage', '')->update(['sales_stage' => null]);

        $query = DB::table('crm_opportunities')->whereIn('id', $ids);
        (new \ReflectionMethod(AskRecords::class, 'onlyOpen'))->invoke(null, $query, $tenant);

        return $query->orderBy('id')->pluck('sales_stage')->map(fn ($stage) => $stage ?? '-')->all();
    }

    public function test_nothing_saved_ask_calls_a_deal_open_unless_its_stage_has_closed_won_or_lost_in_it(): void
    {
        $this->assertSame(['-', 'Prospecting', 'Dropped', 'Signed'], $this->askOpen(), '"Deal Won" has "won" in it: not open, as it always was');
    }

    public function test_a_saved_pair_is_judged_by_a_part_of_the_word_the_same_way(): void
    {
        $this->saveOutcomes(['won_stage' => 'Signed', 'lost_stage' => 'Dropped']);

        $this->assertSame(['-', 'Prospecting', 'Closed Won', 'Closed Lost', 'Deal Won'], $this->askOpen(), 'a stage with the organisation\'s won or lost stage in it is not open; "Closed Won" is just a stage now');
        $this->assertSame(['-', 'Prospecting', 'Dropped', 'Signed'], $this->askOpen(self::T2), 'another organisation keeps the old three words');
    }
}
