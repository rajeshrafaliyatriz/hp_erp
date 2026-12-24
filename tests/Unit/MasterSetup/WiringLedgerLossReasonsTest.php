<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\Crm\Sales\OpportunityLinkBackfill;
use App\Domain\Crm\Sales\OpportunityRules;
use App\Domain\MasterSetup\Areas\LossReasonsArea;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Http\Controllers\Api\Crm\CrmOpportunityController;
use App\Services\Crm\LossReasons;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsFactsWorld;
use Tests\Support\BuildsLeadsWorld;
use Tests\Support\BuildsLossReasonsWorld;
use Tests\Support\BuildsPipelineWorld;
use Tests\TestCase;

/**
 * "No setting without a reader", proved by flipping, for the area Loss reasons (the twin of `WiringLedgerOutreachLimitsTest`).
 *
 * Each setting names the `Class::method` list that obeys it. This test takes each setting, sets it to two different values (through the area's own cleaning, so both are values a person
 * could really save), SAVES each as the organisation's version, and asks EVERY reader the setting names the same question twice: the answers must differ.
 *   - a setting with no flip case fails `test_every_setting_of_the_area_has_a_flip_case`,
 *   - a reader a setting names that this test does not flip (and one it flips that the setting does not name) fails `test_each_setting_is_flipped_through_exactly_the_readers_it_names`,
 *   - a reader that ignores its setting fails `test_flipping_a_setting_changes_what_its_reader_does`.
 * The readers are the real ones, in the world they run in (in-memory sqlite, every table from the real migration files): the lookup, the three rules of `OpportunityRules`, and the
 * opportunity routes themselves (the pipeline answer, create, edit, the stage move, the list and the detail) with a real token and the real rights; and the backfill's plan. Nothing here
 * sends anything.
 *
 * The organisation under test is T. Its list A is `price` "Too expensive" and `no_budget` "Budget gone"; its list B is `price` "Costs too much" and `other` "Something else".
 */
class WiringLedgerLossReasonsTest extends TestCase
{
    use BuildsFactsWorld;
    use BuildsLeadsWorld;
    use BuildsLossReasonsWorld;
    use BuildsPipelineWorld;

    private LossReasonsArea $area;

    /** @var array{id: int, h: array<string, string>} */
    private array $caller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildLossReasonsWorld();
        $this->caller = $this->opportunitiesUser();
        $this->area = new LossReasonsArea();
    }

    // ── a version, and a scene ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Save the cleaned reasons as the organisation's own version (replacing any earlier flip), then check the lookup sees it.
     *
     * @param  array<string, mixed>  $clean
     */
    private function saved(array $clean): void
    {
        $this->saveReasons($clean);

        $this->assertSame('organisation', app(LossReasons::class)->for(self::T)['source'], 'the flipped version is read through the organisation level');
    }

    /**
     * The reasons a flip starts from, with the one setting under test set to `$value`. The other setting is chosen so both flipped values fit it.
     *
     * @return array<string, mixed>
     */
    private function cleanWith(string $key, mixed $value): array
    {
        $payload = match ($key) {
            'reasons' => ['reasons' => $value, 'required' => false],
            default => ['reasons' => self::listA(), 'required' => $value],
        };

        return $payload;
    }

    /** @return list<array{code: string, label: string}> */
    private static function listA(): array
    {
        return [['code' => 'price', 'label' => 'Too expensive'], ['code' => 'no_budget', 'label' => 'Budget gone']];
    }

    /** @return list<array{code: string, label: string}> */
    private static function listB(): array
    {
        return [['code' => 'price', 'label' => 'Costs too much'], ['code' => 'other', 'label' => 'Something else']];
    }

    /** A deal that is open and one the caller owns. */
    private function openDeal(): int
    {
        return $this->makeOpportunity(self::T, ['sales_stage' => 'Prospecting', 'assigned_to' => $this->caller['id']]);
    }

    /**
     * A deal that is already lost for a stored code (or with only a written reason), with a name of its own so a scene finds it again among the others.
     *
     * @return array{0: string, 1: int} its name and its id
     */
    private function lostDeal(?string $code, string $closeReason = 'Gone quiet'): array
    {
        $name = 'Lost deal ' . uniqid();

        return [$name, $this->makeOpportunity(self::T, ['name' => $name, 'sales_stage' => 'Closed Lost', 'loss_reason_code' => $code, 'close_reason' => $closeReason, 'assigned_to' => $this->caller['id']])];
    }

    // ── the readers, each asked its own question ─────────────────────────────────────────────────────────────────────────────────

    /** @return list<array{code: string, label: string}> */
    private function viaReasons(): array
    {
        return app(LossReasons::class)->reasons(self::T);
    }

    private function viaLabelOf(): ?string
    {
        return app(LossReasons::class)->labelOf(self::T, 'price');
    }

    /** @return array<string, string> */
    private function viaRulesLossReasons(): array
    {
        return OpportunityRules::lossReasons(self::T);
    }

    /** @return list<string> */
    private function viaRulesCodes(): array
    {
        return OpportunityRules::lossReasonCodes(self::T);
    }

    /** @return array{code: string, label: string}|null */
    private function viaRulesLossReason(): ?array
    {
        return OpportunityRules::lossReason('no_budget', self::T);
    }

    /** @return list<array{code: string, label: string}> */
    private function viaPipeline(): array
    {
        return $this->getJson('/api/crm/opportunities/pipeline', $this->caller['h'])->assertOk()->json('data.lossReasons');
    }

    /** What creating a deal that is born lost for `no_budget` is answered with: the status and the reason it shows. @return array{0: int, 1: mixed} */
    private function viaStore(): array
    {
        $res = $this->postJson('/api/crm/opportunities', ['name' => 'Born lost ' . uniqid(), 'assignedTo' => $this->caller['id'], 'salesStage' => 'Closed Lost', 'lossReasonCode' => 'no_budget'], $this->caller['h']);

        return [$res->getStatusCode(), $res->json('data.loss_reason')];
    }

    /** @return array{0: int, 1: mixed} */
    private function viaUpdate(): array
    {
        $id = $this->openDeal();
        $res = $this->putJson("/api/crm/opportunities/{$id}", ['salesStage' => 'Closed Lost', 'lossReasonCode' => 'no_budget'], $this->caller['h']);

        return [$res->getStatusCode(), $res->json('data.loss_reason')];
    }

    /** @return array{0: int, 1: mixed} */
    private function viaChangeStage(): array
    {
        $id = $this->openDeal();
        $res = $this->putJson("/api/crm/opportunities/{$id}/stage", ['salesStage' => 'Closed Lost', 'lossReasonCode' => 'no_budget'], $this->caller['h']);

        return [$res->getStatusCode(), $res->json('data.loss_reason')];
    }

    /** What the list shows for a deal that is lost for `price`. @return array{code: string, label: string}|null */
    private function viaIndex(): ?array
    {
        [$name, $id] = $this->lostDeal('price');
        $items = $this->getJson('/api/crm/opportunities?' . http_build_query(['search' => $name, 'per_page' => 100]), $this->caller['h'])->assertOk()->json('data.items');

        $this->assertCount(1, $items, 'the list found the deal');

        return collect($items)->firstWhere('id', (string) $id)['loss_reason'] ?? null;
    }

    /** @return array{code: string, label: string}|null */
    private function viaShow(): ?array
    {
        [, $id] = $this->lostDeal('price');

        return $this->getJson("/api/crm/opportunities/{$id}", $this->caller['h'])->assertOk()->json('data.loss_reason');
    }

    /** What the backfill would write for a lost deal whose written reason is "Budget gone": the code it finds, or null when no reason in the organisation's list is called that. */
    private function viaBackfill(): ?string
    {
        [, $id] = $this->lostDeal(null, 'Budget gone');
        [, $plan] = (new OpportunityLinkBackfill())->plan(self::T);

        return $plan[$id]['loss_reason_code'] ?? null;
    }

    /** @return bool */
    private function viaRequired(): bool
    {
        return app(LossReasons::class)->required(self::T);
    }

    private function viaRulesRequired(): bool
    {
        return OpportunityRules::lossReasonRequired(self::T);
    }

    /** What creating a deal that is born lost, with only a written reason, is answered with: the status and the code of a refusal. @return array{0: int, 1: mixed} */
    private function viaStoreWritten(): array
    {
        $res = $this->postJson('/api/crm/opportunities', ['name' => 'Born lost ' . uniqid(), 'assignedTo' => $this->caller['id'], 'salesStage' => 'Closed Lost', 'closeReason' => 'Gone quiet'], $this->caller['h']);

        return [$res->getStatusCode(), $res->json('code')];
    }

    /** @return array{0: int, 1: mixed} */
    private function viaUpdateWritten(): array
    {
        $id = $this->openDeal();
        $res = $this->putJson("/api/crm/opportunities/{$id}", ['salesStage' => 'Closed Lost', 'closeReason' => 'Gone quiet'], $this->caller['h']);

        return [$res->getStatusCode(), $res->json('code')];
    }

    /** @return array{0: int, 1: mixed} */
    private function viaChangeStageWritten(): array
    {
        $id = $this->openDeal();
        $res = $this->putJson("/api/crm/opportunities/{$id}/stage", ['salesStage' => 'Closed Lost', 'closeReason' => 'Gone quiet'], $this->caller['h']);

        return [$res->getStatusCode(), $res->json('code')];
    }

    // ── the cases ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * setting key => value A, value B and every reader the setting names with what it is asked
     *
     * @return array<string, array{a: mixed, b: mixed, readers: array<string, callable(): mixed>}>
     */
    private function cases(): array
    {
        $reader = LossReasons::class;
        $rules = OpportunityRules::class;
        $crm = CrmOpportunityController::class;

        return [
            // list A has `no_budget` and the words "Too expensive"; list B has `other` and the words "Costs too much"
            'reasons' => ['a' => self::listA(), 'b' => self::listB(), 'readers' => [
                $reader . '::reasons' => fn () => $this->viaReasons(),
                $reader . '::labelOf' => fn () => $this->viaLabelOf(),
                $rules . '::lossReasons' => fn () => $this->viaRulesLossReasons(),
                $rules . '::lossReasonCodes' => fn () => $this->viaRulesCodes(),
                $rules . '::lossReason' => fn () => $this->viaRulesLossReason(),
                $crm . '::pipeline' => fn () => $this->viaPipeline(),
                $crm . '::store' => fn () => $this->viaStore(),
                $crm . '::update' => fn () => $this->viaUpdate(),
                $crm . '::changeStage' => fn () => $this->viaChangeStage(),
                $crm . '::index' => fn () => $this->viaIndex(),
                $crm . '::show' => fn () => $this->viaShow(),
                OpportunityLinkBackfill::class . '::plan' => fn () => $this->viaBackfill(),
            ]],
            // off: a written reason is enough; on: a move into Closed Lost with no reason from the list is refused
            'required' => ['a' => false, 'b' => true, 'readers' => [
                $reader . '::required' => fn () => $this->viaRequired(),
                $rules . '::lossReasonRequired' => fn () => $this->viaRulesRequired(),
                $crm . '::store' => fn () => $this->viaStoreWritten(),
                $crm . '::update' => fn () => $this->viaUpdateWritten(),
                $crm . '::changeStage' => fn () => $this->viaChangeStageWritten(),
            ]],
        ];
    }

    // ── the tests ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_setting_of_the_area_has_a_flip_case(): void
    {
        $declared = array_map(static fn (SettingDef $s) => $s->key, $this->area->settings());
        $cased = array_keys($this->cases());

        sort($declared);
        sort($cased);

        $this->assertSame($declared, $cased, 'a setting added to the area needs a flip case here (and a reader); a flip case for a setting that is gone must go');
        $this->assertSame(['reasons', 'required'], $declared);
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
                $this->assertTrue(LossReasonsArea::readerExists($reader), "{$reader} exists");
            }
        }
        $this->assertSame([], $this->area->missingReaders());
    }

    /**
     * The two settings' keys. Not read from the area: its `settings()` give each setting the installation's own value as its starting value (the config), and a data provider runs before
     * the application exists. `test_every_setting_of_the_area_has_a_flip_case` pins these to the area's declared settings.
     *
     * @return array<string, array{0: string}>
     */
    public static function settingKeys(): array
    {
        return ['reasons' => ['reasons'], 'required' => ['required']];
    }

    #[DataProvider('settingKeys')]
    public function test_flipping_a_setting_changes_what_its_reader_does(string $key): void
    {
        $case = $this->cases()[$key];

        foreach ($case['readers'] as $reader => $observe) {
            $this->saved($this->cleanWith($key, $case['a']));
            $withA = $observe();
            $this->saved($this->cleanWith($key, $case['b']));
            $withB = $observe();

            $this->assertNotEquals($withA, $withB, "setting {$key} to " . json_encode($case['a']) . ' or ' . json_encode($case['b']) . " gives the same answer from {$reader}: nothing reads it");
        }
    }

    public function test_the_same_value_gives_the_same_answer_so_a_difference_is_the_settings(): void
    {
        foreach ($this->cases() as $key => $case) {
            foreach ($case['readers'] as $reader => $observe) {
                $this->saved($this->cleanWith($key, $case['a']));
                $first = $observe();
                $this->saved($this->cleanWith($key, $case['a']));

                $this->assertEquals($first, $observe(), "{$key} through {$reader}: the reader is steady for one value");
            }
        }
    }

    public function test_the_answers_of_the_list_flip_are_the_hand_worked_ones(): void
    {
        $this->saved($this->cleanWith('reasons', self::listA()));
        $this->assertSame(self::listA(), $this->viaReasons());
        $this->assertSame('Too expensive', $this->viaLabelOf());
        $this->assertSame(['price' => 'Too expensive', 'no_budget' => 'Budget gone'], $this->viaRulesLossReasons());
        $this->assertSame(['price', 'no_budget'], $this->viaRulesCodes());
        $this->assertSame(['code' => 'no_budget', 'label' => 'Budget gone'], $this->viaRulesLossReason());
        $this->assertSame(self::listA(), $this->viaPipeline());
        $this->assertSame([201, ['code' => 'no_budget', 'label' => 'Budget gone']], $this->viaStore());
        $this->assertSame([200, ['code' => 'no_budget', 'label' => 'Budget gone']], $this->viaUpdate());
        $this->assertSame([200, ['code' => 'no_budget', 'label' => 'Budget gone']], $this->viaChangeStage());
        $this->assertSame(['code' => 'price', 'label' => 'Too expensive'], $this->viaIndex());
        $this->assertSame(['code' => 'price', 'label' => 'Too expensive'], $this->viaShow());
        $this->assertSame('no_budget', $this->viaBackfill(), 'the written reason "Budget gone" is found in A');

        $this->saved($this->cleanWith('reasons', self::listB()));
        $this->assertSame(self::listB(), $this->viaReasons());
        $this->assertSame('Costs too much', $this->viaLabelOf());
        $this->assertSame(['price' => 'Costs too much', 'other' => 'Something else'], $this->viaRulesLossReasons());
        $this->assertSame(['price', 'other'], $this->viaRulesCodes());
        $this->assertSame(['code' => 'no_budget', 'label' => 'no_budget'], $this->viaRulesLossReason(), 'a code that is no longer listed reads as itself');
        $this->assertSame(self::listB(), $this->viaPipeline());
        $this->assertSame([422, null], $this->viaStore());
        $this->assertSame([422, null], $this->viaUpdate());
        $this->assertSame([422, null], $this->viaChangeStage());
        $this->assertSame(['code' => 'price', 'label' => 'Costs too much'], $this->viaIndex(), 'a deal keeps its code and reads with the words of today');
        $this->assertSame(['code' => 'price', 'label' => 'Costs too much'], $this->viaShow());
        $this->assertNull($this->viaBackfill(), 'in B nothing is called "Budget gone"');
    }

    public function test_the_answers_of_the_switch_flip_are_the_hand_worked_ones(): void
    {
        $this->saved($this->cleanWith('required', false));
        $this->assertFalse($this->viaRequired());
        $this->assertFalse($this->viaRulesRequired());
        $this->assertSame([201, null], $this->viaStoreWritten(), 'a written reason is enough');
        $this->assertSame([200, null], $this->viaUpdateWritten());
        $this->assertSame([200, null], $this->viaChangeStageWritten());

        $this->saved($this->cleanWith('required', true));
        $this->assertTrue($this->viaRequired());
        $this->assertTrue($this->viaRulesRequired());
        $this->assertSame([422, 'loss_reason_required'], $this->viaStoreWritten(), 'a written reason is not a reason from the list');
        $this->assertSame([422, 'loss_reason_required'], $this->viaUpdateWritten());
        $this->assertSame([422, 'loss_reason_required'], $this->viaChangeStageWritten());
    }

    public function test_nothing_saved_the_readers_say_exactly_what_they_said_before_this_area_existed(): void
    {
        $standard = ['price' => 'Price too high', 'no_budget' => 'No budget', 'no_decision' => 'No decision made', 'competitor' => 'Chose a competitor', 'timing' => 'Timing was wrong', 'no_response' => 'Stopped responding', 'other' => 'Other'];

        $this->assertSame('default', app(LossReasons::class)->for(self::T)['source']);
        $this->assertSame($standard, $this->viaRulesLossReasons());
        $this->assertSame($standard, OpportunityRules::lossReasons(), 'the same as the answer with no organisation at all');
        $this->assertSame(array_keys($standard), $this->viaRulesCodes());
        $this->assertSame(['code' => 'no_budget', 'label' => 'No budget'], $this->viaRulesLossReason());
        $this->assertSame(array_map(fn (string $code, string $label) => ['code' => $code, 'label' => $label], array_keys($standard), $standard), $this->viaPipeline());
        $this->assertFalse($this->viaRulesRequired());
        $this->assertSame([201, null], $this->viaStoreWritten());
        $this->assertSame([201, ['code' => 'no_budget', 'label' => 'No budget']], $this->viaStore());
        $this->assertSame(['code' => 'price', 'label' => 'Price too high'], $this->viaShow());
        $this->assertNull($this->viaBackfill(), '"Budget gone" is not one of the standard seven');

        // the installation's own settings still decide, and as of the moment they are read
        config(['crm_sales.loss_reason_required' => true, 'crm_sales.loss_reasons' => ['price' => 'Too dear', 'timing' => 'Not this year']]);
        $this->assertTrue($this->viaRulesRequired());
        $this->assertSame([422, 'loss_reason_required'], $this->viaStoreWritten());
        $this->assertSame(['price' => 'Too dear', 'timing' => 'Not this year'], $this->viaRulesLossReasons());
        $this->assertSame([['code' => 'price', 'label' => 'Too dear'], ['code' => 'timing', 'label' => 'Not this year']], $this->viaPipeline());
        $this->assertSame([422, null], $this->viaStore(), '`no_budget` is not in the installation\'s list any more');
    }

    public function test_saving_a_list_does_not_touch_another_organisation(): void
    {
        $this->saved($this->cleanWith('reasons', self::listA()));

        $this->assertSame(array_keys(OpportunityRules::lossReasons()), OpportunityRules::lossReasonCodes(self::T2), 'the other organisation has the standard seven');
        $this->assertSame('Price too high', OpportunityRules::lossReason('price', self::T2)['label']);
        $this->assertSame('Too expensive', OpportunityRules::lossReason('price', self::T)['label']);
        $this->assertFalse(OpportunityRules::lossReasonRequired(self::T2));
    }

    public function test_the_wiring_ledger_command_lists_every_reader_of_the_area_and_names_this_class_as_its_flip_test(): void
    {
        $exit = Artisan::call('master-setup:wiring', ['--csv' => true]);
        $lines = array_values(array_filter(explode("\n", Artisan::output()), static fn (string $line): bool => str_starts_with($line, '"crm.loss_reasons"')));

        $pairs = 0;
        foreach ($this->area->settings() as $setting) {
            $pairs += count($setting->readers);
        }

        $this->assertIsInt($exit);
        $this->assertCount($pairs, $lines, 'one line for every setting and reader');
        foreach ($lines as $line) {
            $this->assertStringContainsString('","yes","WiringLedgerLossReasonsTest::test_flipping_a_setting_changes_what_its_reader_does with data set "', $line, 'the reader exists and the flip test is named');
        }
    }
}
