<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\RatingScaleArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Domain\MasterSetup\Resolver;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\SubjectFacts;
use App\Domain\MasterSetup\Version;
use App\Http\Controllers\Api\Performance\PerformanceCycleController;
use App\Http\Controllers\Api\Performance\PerformanceOverviewController;
use App\Services\Performance\RatingScale;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsPerformanceRatingWorld;
use Tests\TestCase;

/**
 * "No setting without a reader", proved by flipping, for the area Performance rating scale (the twin of `WiringLedgerCapabilityScaleTest`).
 *
 * The setting names the `Class::method` list that obeys it. This test sets it to two different values (through the area's own cleaning, so both are values a person could really
 * save), SAVES each as the organisation's version, and asks EVERY reader the setting names the same question twice: the answers must differ.
 *   - a setting with no flip case fails `test_every_setting_of_the_area_has_a_flip_case`,
 *   - a reader a setting names that this test does not flip (and one it flips that the setting does not name) fails `test_each_setting_is_flipped_through_exactly_the_readers_it_names`,
 *   - a reader that ignores its setting fails `test_flipping_a_setting_changes_what_its_reader_does`.
 * The readers are the real ones, in the world they run in (in-memory sqlite, real tokens, the real routes): the lookup, the cycle that is made without a scale (`POST /api/performance/cycles`)
 * and the options the cycle form is given (`GET /api/performance/filters`).
 */
class WiringLedgerRatingScaleTest extends TestCase
{
    use BuildsPerformanceRatingWorld;

    private RatingScaleArea $area;

    private PolicyStore $store;

    private RatingScale $scale;

    private int $made = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPerformanceRatingWorld();

        $facts = new class implements SubjectFacts {
            public function many(int $tenant, array $userIds): array
            {
                return [];
            }
        };
        $this->area = new RatingScaleArea();
        $this->store = new PolicyStore();
        $this->scale = new RatingScale(new Resolver($this->store, $facts));
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformanceRatingWorld();
        parent::tearDown();
    }

    // ── saving a version ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Save the cleaned default as the organisation's own version (replacing any earlier flip), then check the lookup sees it.
     *
     * @param  array<string, mixed>  $clean
     */
    private function saved(array $clean): void
    {
        DB::table(PolicyStore::TABLE)->where('sub_institute_id', self::PERF_ORG)->delete();   // the test's own reset; the application never deletes a version
        $this->store->append(self::PERF_ORG, RatingScale::AREA, Scope::ORGANISATION, '', Version::SET, $clean, self::PERF_LONG_AGO, self::PERF_LONG_AGO, null, 1);

        $this->assertSame('organisation', $this->scale->for(self::PERF_ORG)['source'], 'the flipped version is read through the organisation level');
    }

    /**
     * The default a flip starts from, with the one setting under test set to `$value`, cleaned by the area itself so only values a person could really save are ever used.
     *
     * @return array<string, mixed>
     */
    private function cleanWith(string $key, mixed $value): array
    {
        return $this->area->normalise(self::PERF_ORG, [$key => $value]);
    }

    // ── the readers, each asked its own question ──────────────────────────────────────────────────────────────────────────────────

    private function viaLookup(): int
    {
        return $this->scale->defaultPoints(self::PERF_ORG);
    }

    /** The scale of a cycle made through the real route by HR with no scale chosen. */
    private function viaCycleStore(): int
    {
        $response = $this->perf('POST', '/cycles', $this->perfHr, ['name' => 'Flip cycle ' . ++$this->made]);
        $response->assertStatus(201);

        return (int) $response->json('data.rating_scale_max');
    }

    /** The default the cycle form is given, through the real route. */
    private function viaFilters(): int
    {
        $response = $this->perf('GET', '/filters', $this->perfHr);
        $response->assertOk();

        return (int) $response->json('data.default_rating_scale_max');
    }

    // ── the cases ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * setting key => value A, value B (both different from today's 5, so a reader that ignores the setting and says 5 cannot pass) and every reader the setting names with what it is asked
     *
     * @return array<string, array{a: int, b: int, readers: array<string, callable(): mixed>}>
     */
    private function cases(): array
    {
        return ['default_points' => ['a' => 7, 'b' => 9, 'readers' => [
            RatingScale::class . '::defaultPoints' => fn () => $this->viaLookup(),
            PerformanceCycleController::class . '::store' => fn () => $this->viaCycleStore(),
            PerformanceOverviewController::class . '::filters' => fn () => $this->viaFilters(),
        ]]];
    }

    // ── the tests ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_setting_of_the_area_has_a_flip_case(): void
    {
        $declared = array_map(static fn (SettingDef $s) => $s->key, $this->area->settings());
        $cased = array_keys($this->cases());

        sort($declared);
        sort($cased);

        $this->assertSame($declared, $cased, 'a setting added to the area needs a flip case here (and a reader); a flip case for a setting that is gone must go');
        $this->assertSame(['default_points'], $declared);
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
                $this->assertTrue(RatingScaleArea::readerExists($reader), "{$reader} exists");
            }
        }
        $this->assertSame([], $this->area->missingReaders());
    }

    /** @return array<string, array{0: string}> */
    public static function settingKeys(): array
    {
        $out = [];
        foreach ((new RatingScaleArea())->settings() as $setting) {
            $out[$setting->key] = [$setting->key];
        }

        return $out;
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

            $this->assertNotEquals($withA, $withB, "setting {$key} to {$case['a']} or {$case['b']} gives the same answer from {$reader}: nothing reads it");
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

    public function test_the_answers_of_the_flips_are_the_hand_worked_points(): void
    {
        $this->saved($this->cleanWith('default_points', 7));
        $this->assertSame([7, 7, 7], [$this->viaLookup(), $this->viaCycleStore(), $this->viaFilters()]);

        $this->saved($this->cleanWith('default_points', 9));
        $this->assertSame([9, 9, 9], [$this->viaLookup(), $this->viaCycleStore(), $this->viaFilters()]);

        $this->saved($this->cleanWith('default_points', 3));
        $this->assertSame([3, 3, 3], [$this->viaLookup(), $this->viaCycleStore(), $this->viaFilters()], 'the narrowest scale an organisation may choose');

        $this->saved($this->cleanWith('default_points', 10));
        $this->assertSame([10, 10, 10], [$this->viaLookup(), $this->viaCycleStore(), $this->viaFilters()], 'and the widest');
    }

    public function test_nothing_saved_the_readers_say_exactly_what_they_said_before_this_area_existed(): void
    {
        // no version at all: the lookup says the default, a cycle made without a scale is on 5 points and the form starts from 5
        $this->assertSame('default', $this->scale->for(self::PERF_ORG)['source']);
        $this->assertSame([5, 5, 5], [$this->viaLookup(), $this->viaCycleStore(), $this->viaFilters()]);
        $this->assertSame([5], array_unique(array_map('intval', DB::table('s_performance_cycles')->pluck('rating_scale_max')->all())));
    }

    public function test_the_wiring_ledger_command_lists_every_reader_of_the_area_and_names_this_class_as_its_flip_test(): void
    {
        $exit = Artisan::call('master-setup:wiring', ['--csv' => true]);
        $lines = array_values(array_filter(explode("\n", Artisan::output()), static fn (string $line): bool => str_starts_with($line, '"performance.rating_scale"')));

        $pairs = 0;
        foreach ($this->area->settings() as $setting) {
            $pairs += count($setting->readers);
        }

        $this->assertIsInt($exit);
        $this->assertSame(3, $pairs);
        $this->assertCount($pairs, $lines, 'one line for every setting and reader');
        foreach ($lines as $line) {
            $this->assertStringContainsString('","yes","WiringLedgerRatingScaleTest::test_flipping_a_setting_changes_what_its_reader_does with data set "', $line, 'the reader exists and the flip test is named');
        }
    }
}
