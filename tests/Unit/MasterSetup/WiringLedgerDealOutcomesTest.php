<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\Ask\AskRecords;
use App\Domain\Crm\Automation\LeadAutomationInstaller;
use App\Domain\Crm\Sales\ForecastSnapshots;
use App\Domain\Crm\Sales\OpportunityEvents;
use App\Domain\Crm\Sales\OpportunityGtmSyncBridge;
use App\Domain\Crm\Sales\OpportunityRules;
use App\Domain\Crm\Sales\OpportunitySweep;
use App\Domain\Crm\Sales\OpportunityWon;
use App\Domain\Gtm\Workflows\StepSkipped;
use App\Domain\Gtm\Workflows\WorkflowActions;
use App\Domain\Gtm\Workflows\WorkflowCatalog;
use App\Domain\Gtm\Workflows\WorkflowContext;
use App\Domain\MasterSetup\Areas\DealOutcomesArea;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\Reports\SystemReportFolders;
use App\Domain\Reports\SystemReportSeeds;
use App\Http\Controllers\Api\Crm\CrmOpportunityController;
use App\Http\Controllers\Api\Gtm\DealController;
use App\Services\Crm\DealOutcomes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsDealOutcomesWorld;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\Support\BuildsPipelineWorld;
use Tests\TestCase;

/**
 * "No setting without a reader", proved by flipping, for the area Won and lost stages (the twin of `WiringLedgerLossReasonsTest`).
 *
 * Each setting names the `Class::method` list that obeys it. This test takes each setting, sets it to two different stages (through the area's own cleaning, so both are values a person could
 * really save), SAVES each as the organisation's version, and asks EVERY reader the setting names the same question twice: the answers must differ.
 *   - a setting with no flip case fails `test_every_setting_of_the_area_has_a_flip_case`,
 *   - a reader a setting names that this test does not flip (and one it flips that the setting does not name) fails `test_each_setting_is_flipped_through_exactly_the_readers_it_names`,
 *   - a reader that ignores its setting fails `test_flipping_a_setting_changes_what_its_reader_does`.
 * The readers are the real ones, in the world they run in (in-memory sqlite, every table from the real migration files): the lookup, the win that makes the customer, the loss rules, the open / closed
 * test, the forecast record and the weekly check, the bridge to the GTM deals and what converts a GTM deal, the check a workflow is saved with, and the opportunity routes themselves (the board's
 * answer, create, edit and the stage move) with a real token and the real rights; and the workflow field and action, the starter report, Ask and the recommended workflow that waits for a won deal.
 * Nothing here sends anything. The Organisation 360, the deal-health finding, the task mirror and its report, the quote builder and the GTM resync have their own tests (see the class comment of
 * `DealOutcomesArea`).
 *
 * The organisation under test is T. The universe each question is asked in: one deal in "Deal Won", two in "Dropped", three in "Signed" and one in "Prospecting", each worth 100 in INR. Setting the
 * WON stage flips between "Deal Won" and "Signed" (the lost stage stays "Dropped"); setting the LOST stage flips between "Dropped" and "Signed" (the won stage stays "Deal Won").
 */
class WiringLedgerDealOutcomesTest extends TestCase
{
    use BuildsDealOutcomesWorld;
    use BuildsFactsWorld;
    use BuildsLeadsWorld;
    use BuildsPipelineWorld;

    private DealOutcomesArea $area;

    /** @var array{id: int, h: array<string, string>} */
    private array $caller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildDealOutcomesWorld();
        (require base_path('database/migrations/2026_12_27_090100_add_source_signal_to_crm_opportunities.php'))->up();
        (require base_path('database/migrations/2026_12_26_100000_add_primary_and_role_to_crm_contacts.php'))->up();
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
        Schema::create('crm_quotes', function ($table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id')->nullable();
            $table->unsignedBigInteger('opportunity_id')->nullable();
            $table->timestamp('deleted_at')->nullable();
        });
        foreach (['2026_11_28_100000_create_report_folders_table', '2026_11_28_100100_create_reports_table'] as $migration) {
            (require base_path("database/migrations/{$migration}.php"))->up();
        }
        $this->caller = $this->opportunitiesUser();
        $this->area = new DealOutcomesArea();
        $this->freshUniverse();
    }

    // ── a version, and a scene ───────────────────────────────────────────────────────────────────────────────────────────────────

    /** Save the cleaned stages as the organisation's own version (replacing any earlier flip), then check the lookup sees it. @param array<string, mixed> $clean */
    private function saved(array $clean): void
    {
        $this->saveOutcomes($clean);

        $this->assertSame('organisation', app(DealOutcomes::class)->for(self::T)['source'], 'the flipped version is read through the organisation level');
    }

    /** @return array<string, mixed> the two stages with the one setting under test set to `$value` */
    private function cleanWith(string $key, mixed $value): array
    {
        return $key === 'won_stage' ? ['won_stage' => $value, 'lost_stage' => 'Dropped'] : ['won_stage' => 'Deal Won', 'lost_stage' => $value];
    }

    /** Everything the questions touch is put back to the same scene, so a question that writes (a stage move, a win) cannot change the answer to the next. */
    private function freshUniverse(): void
    {
        foreach (['crm_opportunities', 'crm_opportunity_stage_history', 'crm_organizations', 'gtm_deals', 'gtm_accounts', 'g2g_event', 'reports', 'report_folders'] as $table) {
            DB::table($table)->delete();
        }
        foreach (['Deal Won' => 1, 'Dropped' => 2, 'Signed' => 3, 'Prospecting' => 1] as $stage => $count) {
            for ($i = 0; $i < $count; $i++) {
                $this->makeOpportunity(self::T, ['name' => "{$stage} deal {$i}", 'sales_stage' => $stage, 'amount' => 100, 'currency' => 'INR', 'assigned_to' => $this->caller['id']]);
            }
        }
    }

    private function aDeal(string $stage = 'Prospecting'): int
    {
        return $this->makeOpportunity(self::T, ['name' => 'Greenfield ' . uniqid() . ' - Opportunity', 'sales_stage' => $stage, 'assigned_to' => $this->caller['id']]);
    }

    // ── the readers, each asked its own question ─────────────────────────────────────────────────────────────────────────────────

    private function viaWonStage(): string
    {
        return app(DealOutcomes::class)->wonStage(self::T);
    }

    private function viaLostStage(): string
    {
        return app(DealOutcomes::class)->lostStage(self::T);
    }

    private function viaIsWon(): bool
    {
        return app(DealOutcomes::class)->isWon(self::T, 'Deal Won');
    }

    private function viaIsLost(): bool
    {
        return app(DealOutcomes::class)->isLost(self::T, 'Dropped');
    }

    /** @return list<string> */
    private function viaClosedStages(): array
    {
        return app(DealOutcomes::class)->closedStages(self::T);
    }

    private function viaGtmStageOf(string $stage): string
    {
        return app(DealOutcomes::class)->gtmStageOf(self::T, $stage);
    }

    private function viaCrmStageOf(string $gtm): string
    {
        return app(DealOutcomes::class)->crmStageOf(self::T, $gtm);
    }

    private function viaIsWin(): bool
    {
        return OpportunityWon::isWin('Prospecting', 'Deal Won', self::T);
    }

    /** Whether moving a deal into "Deal Won" makes the customer. */
    private function viaAfterChange(): bool
    {
        return OpportunityWon::afterChange(self::T, $this->aDeal(), 'Prospecting', 'Deal Won', $this->caller['id']) !== null;
    }

    private function viaIsClosedLost(): bool
    {
        return OpportunityRules::isClosedLost('Dropped', self::T);
    }

    private function viaIsOpen(string $stage): bool
    {
        return OpportunityEvents::isOpen($stage, self::T);
    }

    /** The open value the forecast records for the organisation, in INR. */
    private function viaForecast(): float
    {
        $row = collect((new ForecastSnapshots())->compute(self::T))->first(fn ($r) => $r['scope'] === 'total' && $r['currency'] === 'INR');

        return (float) ($row['open_value'] ?? 0);
    }

    private function viaSweep(): int
    {
        return OpportunitySweep::run(500, null, self::T)['checked'];
    }

    private function viaMapToGtm(string $stage): string
    {
        return OpportunityGtmSyncBridge::mapSalesStageToGtmStage($stage, self::T);
    }

    private function viaMapToCrm(string $gtm): string
    {
        return OpportunityGtmSyncBridge::mapGtmStageToSalesStage($gtm, self::T);
    }

    /** The stage of the opportunity a GTM deal of that stage is converted into. */
    private function viaConvert(string $gtm): string
    {
        $dealId = $this->makeDeal(self::T, ['stage' => $gtm]);
        $request = Request::create('/api/gtm/deals/' . $dealId . '/convert-to-crm', 'POST');
        $request->headers->set('Authorization', $this->caller['h']['Authorization']);
        $answer = app(DealController::class)->convertToCrm($request, $dealId)->getData(true);

        return (string) DB::table('crm_opportunities')->where('id', $answer['data']['crm_opportunity_id'])->value('sales_stage');
    }

    /** What the board's answer says the stage is, or nothing. */
    private function viaPipeline(string $key): ?string
    {
        return $this->getJson('/api/crm/opportunities/pipeline', $this->caller['h'])->assertOk()->json('data.' . $key);
    }

    /** How many customers a move of a deal into "Deal Won" made. */
    private function viaChangeStageWin(): int
    {
        $before = DB::table('crm_organizations')->count();
        $this->putJson('/api/crm/opportunities/' . $this->aDeal() . '/stage', ['salesStage' => 'Deal Won'], $this->caller['h'])->assertOk();

        return DB::table('crm_organizations')->count() - $before;
    }

    /** What moving a deal into "Dropped" with no reason is answered with. */
    private function viaChangeStageLoss(): int
    {
        return $this->putJson('/api/crm/opportunities/' . $this->aDeal() . '/stage', ['salesStage' => 'Dropped'], $this->caller['h'])->getStatusCode();
    }

    private function viaStore(): int
    {
        return $this->postJson('/api/crm/opportunities', ['name' => 'Born ' . uniqid(), 'assignedTo' => $this->caller['id'], 'salesStage' => 'Dropped'], $this->caller['h'])->getStatusCode();
    }

    private function viaUpdate(): int
    {
        return $this->putJson('/api/crm/opportunities/' . $this->aDeal(), ['salesStage' => 'Dropped'], $this->caller['h'])->getStatusCode();
    }

    /** @return list<string> what is wrong with a workflow that moves a deal into "Dropped" with no reason */
    private function viaValidate(): array
    {
        return WorkflowCatalog::validate(self::T, 'crm.opportunity.stage_changed', [], [['type' => 'set_opportunity_stage', 'params' => ['stage' => 'Dropped']]]);
    }

    /** What the workflow field "still open" says about a deal in the stage. */
    private function viaContext(string $stage): bool
    {
        $loaded = WorkflowContext::load(self::T, 'crm.opportunity.stage_changed', 'crm_opportunities', $this->aDeal($stage), []);

        return (bool) $loaded['values']['opportunity.is_open'];
    }

    /** Whether the workflow action that moves a deal out of the stage moves it or leaves it alone (a closed deal is left alone). */
    private function viaAction(string $stage): string
    {
        $ctx = ['values' => [], 'ids' => ['opportunity' => $this->aDeal($stage)]];

        try {
            (new WorkflowActions())->run('set_opportunity_stage', ['stage' => 'Qualification'], $ctx, (object) ['sub_institute_id' => self::T, 'id' => 1], (object) ['id' => 1, 'created_by' => null]);

            return 'moved';
        } catch (StepSkipped) {
            return 'left alone';
        }
    }

    /** The stages the starter report "Closed Opportunities" is made to filter on. @return list<string> */
    private function viaReport(): array
    {
        SystemReportFolders::ensure(self::T, 'crm');
        SystemReportSeeds::ensure(self::T, 7, 'crm');

        return json_decode((string) DB::table('reports')->where('sub_institute_id', self::T)->where('title', 'Closed Opportunities')->value('definition'), true)['advanced_filter']['conditions'][0]['value'];
    }

    /** How many of the scene's deals Ask calls open (it compares by a part of the word). */
    private function viaAsk(): int
    {
        $query = DB::table('crm_opportunities')->where('sub_institute_id', self::T);
        (new \ReflectionMethod(AskRecords::class, 'onlyOpen'))->invoke(null, $query, self::T);

        return $query->count();
    }

    /** The won stage a recommended workflow added now would wait for. */
    private function viaInstaller(): string
    {
        return LeadAutomationInstaller::withOutcomes(self::T, ['support_user_id' => 5])['won_stage'];
    }

    // ── the cases ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * setting key => value A, value B and every reader the setting names with what it is asked
     *
     * @return array<string, array{a: mixed, b: mixed, readers: array<string, callable(): mixed>}>
     */
    private function cases(): array
    {
        $reader = DealOutcomes::class;
        $events = OpportunityEvents::class;
        $bridge = OpportunityGtmSyncBridge::class;
        $crm = CrmOpportunityController::class;

        return [
            'won_stage' => ['a' => 'Deal Won', 'b' => 'Signed', 'readers' => [
                $reader . '::wonStage' => fn () => $this->viaWonStage(),
                $reader . '::isWon' => fn () => $this->viaIsWon(),
                $reader . '::closedStages' => fn () => $this->viaClosedStages(),
                $reader . '::gtmStageOf' => fn () => $this->viaGtmStageOf('Signed'),
                $reader . '::crmStageOf' => fn () => $this->viaCrmStageOf('won'),
                OpportunityWon::class . '::isWin' => fn () => $this->viaIsWin(),
                OpportunityWon::class . '::afterChange' => fn () => $this->viaAfterChange(),
                $events . '::isOpen' => fn () => $this->viaIsOpen('Deal Won'),
                ForecastSnapshots::class . '::compute' => fn () => $this->viaForecast(),
                OpportunitySweep::class . '::run' => fn () => $this->viaSweep(),
                $bridge . '::mapSalesStageToGtmStage' => fn () => $this->viaMapToGtm('Signed'),
                $bridge . '::mapGtmStageToSalesStage' => fn () => $this->viaMapToCrm('won'),
                DealController::class . '::convertToCrm' => fn () => $this->viaConvert('won'),
                $crm . '::pipeline' => fn () => $this->viaPipeline('won'),
                $crm . '::changeStage' => fn () => $this->viaChangeStageWin(),
                WorkflowContext::class . '::load' => fn () => $this->viaContext('Deal Won'),
                WorkflowActions::class . '::run' => fn () => $this->viaAction('Deal Won'),
                SystemReportSeeds::class . '::ensure' => fn () => $this->viaReport(),
                AskRecords::class . '::onlyOpen' => fn () => $this->viaAsk(),
                LeadAutomationInstaller::class . '::withOutcomes' => fn () => $this->viaInstaller(),
            ]],
            'lost_stage' => ['a' => 'Dropped', 'b' => 'Signed', 'readers' => [
                $reader . '::lostStage' => fn () => $this->viaLostStage(),
                $reader . '::isLost' => fn () => $this->viaIsLost(),
                $reader . '::closedStages' => fn () => $this->viaClosedStages(),
                $reader . '::gtmStageOf' => fn () => $this->viaGtmStageOf('Dropped'),
                $reader . '::crmStageOf' => fn () => $this->viaCrmStageOf('lost'),
                OpportunityRules::class . '::isClosedLost' => fn () => $this->viaIsClosedLost(),
                WorkflowCatalog::class . '::validate' => fn () => $this->viaValidate(),
                $events . '::isOpen' => fn () => $this->viaIsOpen('Dropped'),
                ForecastSnapshots::class . '::compute' => fn () => $this->viaForecast(),
                OpportunitySweep::class . '::run' => fn () => $this->viaSweep(),
                $bridge . '::mapSalesStageToGtmStage' => fn () => $this->viaMapToGtm('Dropped'),
                $bridge . '::mapGtmStageToSalesStage' => fn () => $this->viaMapToCrm('lost'),
                DealController::class . '::convertToCrm' => fn () => $this->viaConvert('lost'),
                $crm . '::pipeline' => fn () => $this->viaPipeline('lost'),
                $crm . '::store' => fn () => $this->viaStore(),
                $crm . '::update' => fn () => $this->viaUpdate(),
                $crm . '::changeStage' => fn () => $this->viaChangeStageLoss(),
                WorkflowContext::class . '::load' => fn () => $this->viaContext('Dropped'),
                WorkflowActions::class . '::run' => fn () => $this->viaAction('Dropped'),
                SystemReportSeeds::class . '::ensure' => fn () => $this->viaReport(),
                AskRecords::class . '::onlyOpen' => fn () => $this->viaAsk(),
            ]],
        ];
    }

    // ── the tests ───────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_setting_of_the_area_has_a_flip_case(): void
    {
        $declared = array_map(static fn (SettingDef $s) => $s->key, $this->area->settings());
        $cased = array_keys($this->cases());

        sort($declared);
        sort($cased);

        $this->assertSame($declared, $cased, 'a setting added to the area needs a flip case here (and a reader); a flip case for a setting that is gone must go');
        $this->assertSame(['lost_stage', 'won_stage'], $declared);
    }

    public function test_each_setting_is_flipped_through_exactly_the_readers_it_names(): void
    {
        $byKey = [];
        foreach ($this->area->settings() as $setting) {
            $byKey[$setting->key] = $setting;
        }

        foreach ($this->cases() as $key => $case) {
            $named = $byKey[$key]->readers;
            $flipped = array_keys($case['readers']);
            sort($named);
            sort($flipped);

            $this->assertSame($named, $flipped, "{$key}: every reader it names is flipped here, and nothing is flipped that it does not name");
        }
    }

    public function test_every_reader_a_setting_names_exists(): void
    {
        foreach ($this->area->settings() as $setting) {
            $this->assertNotSame([], $setting->readers, "{$setting->key} names a reader");
            foreach ($setting->readers as $reader) {
                $this->assertTrue(DealOutcomesArea::readerExists($reader), "{$reader} exists");
            }
        }
        $this->assertSame([], $this->area->missingReaders());
    }

    /**
     * The two settings' keys. Not read from the area, because a data provider runs before the application exists. `test_every_setting_of_the_area_has_a_flip_case` pins these to the
     * area's declared settings.
     *
     * @return array<string, array{0: string}>
     */
    public static function settingKeys(): array
    {
        return ['won_stage' => ['won_stage'], 'lost_stage' => ['lost_stage']];
    }

    #[DataProvider('settingKeys')]
    public function test_flipping_a_setting_changes_what_its_reader_does(string $key): void
    {
        $case = $this->cases()[$key];

        foreach ($case['readers'] as $reader => $observe) {
            $this->freshUniverse();
            $this->saved($this->cleanWith($key, $case['a']));
            $withA = $observe();
            $this->freshUniverse();
            $this->saved($this->cleanWith($key, $case['b']));
            $withB = $observe();

            $this->assertNotEquals($withA, $withB, "setting {$key} to " . json_encode($case['a']) . ' or ' . json_encode($case['b']) . " gives the same answer from {$reader}: nothing reads it");
        }
    }

    public function test_the_same_value_gives_the_same_answer_so_a_difference_is_the_settings(): void
    {
        foreach ($this->cases() as $key => $case) {
            foreach ($case['readers'] as $reader => $observe) {
                $this->freshUniverse();
                $this->saved($this->cleanWith($key, $case['a']));
                $first = $observe();
                $this->freshUniverse();
                $this->saved($this->cleanWith($key, $case['a']));

                $this->assertEquals($first, $observe(), "{$key} through {$reader}: the reader is steady for one value");
            }
        }
    }

    public function test_the_answers_of_the_won_flip_are_the_hand_worked_ones(): void
    {
        // A: won "Deal Won", lost "Dropped": the 3 in Signed and the one in Prospecting are open
        $this->saved($this->cleanWith('won_stage', 'Deal Won'));
        $this->assertSame('Deal Won', $this->viaWonStage());
        $this->assertTrue($this->viaIsWon());
        $this->assertSame(['Deal Won', 'Dropped'], $this->viaClosedStages());
        $this->assertSame('discovery', $this->viaGtmStageOf('Signed'));
        $this->assertSame('Deal Won', $this->viaCrmStageOf('won'));
        $this->assertTrue($this->viaIsWin());
        $this->assertFalse($this->viaIsOpen('Deal Won'));
        $this->assertSame(400.0, $this->viaForecast());
        $this->assertSame(4, $this->viaSweep());
        $this->assertSame('Deal Won', $this->viaConvert('won'));
        $this->assertSame('Deal Won', $this->viaPipeline('won'));
        $this->assertSame(1, $this->viaChangeStageWin());

        $this->freshUniverse();
        // B: won "Signed": the one in Deal Won and the one in Prospecting are open
        $this->saved($this->cleanWith('won_stage', 'Signed'));
        $this->assertSame('Signed', $this->viaWonStage());
        $this->assertFalse($this->viaIsWon());
        $this->assertSame(['Signed', 'Dropped'], $this->viaClosedStages());
        $this->assertSame('won', $this->viaGtmStageOf('Signed'));
        $this->assertSame('Signed', $this->viaCrmStageOf('won'));
        $this->assertFalse($this->viaIsWin());
        $this->assertTrue($this->viaIsOpen('Deal Won'));
        $this->assertSame(200.0, $this->viaForecast());
        $this->assertSame(2, $this->viaSweep());
        $this->assertSame('Signed', $this->viaConvert('won'));
        $this->assertSame(0, $this->viaChangeStageWin(), 'Deal Won is just a stage now');
    }

    public function test_the_answers_of_the_lost_flip_are_the_hand_worked_ones(): void
    {
        $this->saved($this->cleanWith('lost_stage', 'Dropped'));
        $this->assertSame('Dropped', $this->viaLostStage());
        $this->assertTrue($this->viaIsLost());
        $this->assertTrue($this->viaIsClosedLost());
        $this->assertSame('lost', $this->viaGtmStageOf('Dropped'));
        $this->assertSame('Dropped', $this->viaCrmStageOf('lost'));
        $this->assertSame(['Action 1: Dropped needs a reason.'], $this->viaValidate());
        $this->assertSame([422, 422, 422], [$this->viaStore(), $this->viaUpdate(), $this->viaChangeStageLoss()], 'a lost deal needs a reason');
        $this->assertSame('Dropped', $this->viaPipeline('lost'));
        $this->assertSame(400.0, $this->viaForecast());

        $this->freshUniverse();
        $this->saved($this->cleanWith('lost_stage', 'Signed'));
        $this->assertSame('Signed', $this->viaLostStage());
        $this->assertFalse($this->viaIsLost());
        $this->assertFalse($this->viaIsClosedLost());
        $this->assertSame('discovery', $this->viaGtmStageOf('Dropped'));
        $this->assertSame([], $this->viaValidate());
        $this->assertSame([201, 200, 200], [$this->viaStore(), $this->viaUpdate(), $this->viaChangeStageLoss()], 'Dropped is just a stage now');
        $this->assertSame(300.0, $this->viaForecast());
    }

    public function test_nothing_saved_the_readers_say_exactly_what_they_said_before_this_area_existed(): void
    {
        $this->assertSame('default', app(DealOutcomes::class)->for(self::T)['source']);
        $this->assertSame(['Closed Won', 'Closed Lost'], $this->viaClosedStages());
        $this->assertTrue(OpportunityWon::isWin('Prospecting', 'Closed Won', self::T));
        $this->assertTrue(OpportunityRules::isClosedLost('Closed Lost', self::T));
        $this->assertFalse($this->viaIsOpen('Closed Won'));
        $this->assertSame('Closed Won', $this->viaMapToCrm('won'));
        $this->assertSame('Closed Lost', $this->viaMapToCrm('lost'));
        $this->assertSame(['stages', 'lossReasons'], array_keys($this->getJson('/api/crm/opportunities/pipeline', $this->caller['h'])->assertOk()->json('data')), 'the board\'s answer has nothing new');
        $this->assertSame(7, DB::table('crm_opportunities')->where('sub_institute_id', self::T)->where(fn ($q) => $q->whereNull('sales_stage')->orWhereNotIn('sales_stage', ['Closed Won', 'Closed Lost']))->count());
        $this->assertSame(7, $this->viaSweep(), 'every deal of the scene is open: none of them is in Closed Won or Closed Lost');
        $this->assertSame(700.0, $this->viaForecast());
    }

    public function test_saving_a_pair_does_not_touch_another_organisation(): void
    {
        $this->saved($this->cleanWith('won_stage', 'Signed'));

        $this->assertSame(['Closed Won', 'Closed Lost'], app(DealOutcomes::class)->closedStages(self::T2), 'the other organisation has the old two');
        $this->assertTrue(OpportunityWon::isWin('Prospecting', 'Closed Won', self::T2));
        $this->assertFalse(OpportunityEvents::isOpen('Closed Won', self::T2));
        $this->assertSame(['Signed', 'Dropped'], app(DealOutcomes::class)->closedStages(self::T));
    }

    public function test_the_wiring_ledger_command_lists_every_reader_of_the_area_and_names_this_class_as_its_flip_test(): void
    {
        $exit = Artisan::call('master-setup:wiring', ['--csv' => true]);
        $lines = array_values(array_filter(explode("\n", Artisan::output()), static fn (string $line): bool => str_starts_with($line, '"crm.deal_outcomes"')));

        $pairs = 0;
        foreach ($this->area->settings() as $setting) {
            $pairs += count($setting->readers);
        }

        $this->assertIsInt($exit);
        $this->assertCount($pairs, $lines, 'one line for every setting and reader');
        foreach ($lines as $line) {
            $this->assertStringContainsString('","yes","WiringLedgerDealOutcomesTest::test_flipping_a_setting_changes_what_its_reader_does with data set "', $line, 'the reader exists and the flip test is named');
        }
    }
}
