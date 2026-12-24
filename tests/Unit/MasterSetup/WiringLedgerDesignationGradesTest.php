<?php

namespace Tests\Unit\MasterSetup;

use App\Domain\MasterSetup\Areas\DesignationGradesArea;
use App\Domain\MasterSetup\Registry\SettingDef;
use App\Http\Controllers\Api\Mobility\MobilityOverviewController;
use App\Services\People\DesignationGrades;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsGradesWorld;
use Tests\TestCase;

/**
 * "No setting without a reader", proved by flipping, for the area Designations and grades (the twin of `WiringLedgerLossReasonsTest`).
 *
 * The area has ONE setting, the ladder, and it names the `Class::method` list that obeys it. This test sets the ladder to two different values (through the area's own cleaning, so both
 * are lists a person could really save), SAVES each as the organisation's version, and asks EVERY reader the setting names the same question twice: the answers must differ.
 *   - a setting with no flip case fails `test_every_setting_of_the_area_has_a_flip_case`,
 *   - a reader a setting names that this test does not flip (and one it flips that the setting does not name) fails `test_each_setting_is_flipped_through_exactly_the_readers_it_names`,
 *   - a reader that ignores its setting fails `test_flipping_a_setting_changes_what_its_reader_does`.
 * The readers are the real ones, in the world they run in (in-memory sqlite, every Mobility table from the real migration file, a real token for a real HR manager): the lookup, and the
 * answer of the grade drop-down's endpoint (`MobilityOverviewController::filters`). Nothing here sends anything.
 *
 * The organisation under test is GT (6). Its ladder A is G1 Trainee, G2 Executive; its ladder B is G2 Officer, G1 Junior, G7 (so the order, the words and the grades all differ).
 */
class WiringLedgerDesignationGradesTest extends TestCase
{
    use BuildsGradesWorld;

    private DesignationGradesArea $area;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGradesWorld();
        $this->area = new DesignationGradesArea();
    }

    protected function tearDown(): void
    {
        $this->tearDownGradesWorld();
        parent::tearDown();
    }

    // ── a version, and a scene ───────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Save the cleaned ladder as the organisation's own version (replacing any earlier flip), then check the lookup sees it.
     *
     * @param  array<string, mixed>  $clean
     */
    private function saved(array $clean): void
    {
        $this->saveGrades($clean);

        $this->assertSame('organisation', app(DesignationGrades::class)->for(self::GT)['source'], 'the flipped version is read through the organisation level');
    }

    /** @return array<string, mixed> */
    private function cleanWith(string $key, mixed $value): array
    {
        return [$key => $value];
    }

    /** @return list<array{grade: string, designation: ?string}> */
    private static function ladderA(): array
    {
        return [['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive']];
    }

    /** @return list<array{grade: string, designation: ?string}> */
    private static function ladderB(): array
    {
        return [['grade' => 'G2', 'designation' => 'Officer'], ['grade' => 'G1', 'designation' => 'Junior'], ['grade' => 'G7', 'designation' => null]];
    }

    // ── the readers, each asked its own question ─────────────────────────────────────────────────────────────────────────────────

    /** @return list<array{code: string, grade: string, designation: ?string}> */
    private function viaSteps(): array
    {
        return app(DesignationGrades::class)->steps(self::GT);
    }

    /** What the grade drop-down's endpoint answers for the HR manager: the grades it offers, in order, and the ladder with its designations. @return array{grades: mixed, ladder: mixed} */
    private function viaFilters(): array
    {
        $data = $this->gradesFilters($this->gradesHr);

        return ['grades' => $data['grades'], 'ladder' => $data['grade_ladder'] ?? null];
    }

    // ── the cases ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * setting key => value A, value B and every reader the setting names with what it is asked
     *
     * @return array<string, array{a: mixed, b: mixed, readers: array<string, callable(): mixed>}>
     */
    private function cases(): array
    {
        return [
            'grades' => ['a' => self::ladderA(), 'b' => self::ladderB(), 'readers' => [
                DesignationGrades::class . '::steps' => fn () => $this->viaSteps(),
                MobilityOverviewController::class . '::filters' => fn () => $this->viaFilters(),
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
        $this->assertSame(['grades'], $declared);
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
                $this->assertTrue(DesignationGradesArea::readerExists($reader), "{$reader} exists");
            }
        }
        $this->assertSame([], $this->area->missingReaders());
    }

    /**
     * The setting's key. Not read from the area (a data provider runs before the application exists). `test_every_setting_of_the_area_has_a_flip_case` pins it to the area's declared settings.
     *
     * @return array<string, array{0: string}>
     */
    public static function settingKeys(): array
    {
        return ['grades' => ['grades']];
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

    public function test_the_answers_of_the_flip_are_the_hand_worked_ones(): void
    {
        $this->saved($this->cleanWith('grades', self::ladderA()));
        $this->assertSame([['code' => 'g1', 'grade' => 'G1', 'designation' => 'Trainee'], ['code' => 'g2', 'grade' => 'G2', 'designation' => 'Executive']], $this->viaSteps());
        $this->assertSame(
            ['grades' => [['value' => 'G1', 'label' => 'G1'], ['value' => 'G2', 'label' => 'G2']], 'ladder' => [['grade' => 'G1', 'designation' => 'Trainee'], ['grade' => 'G2', 'designation' => 'Executive']]],
            $this->viaFilters(),
        );

        $this->saved($this->cleanWith('grades', self::ladderB()));
        $this->assertSame([['code' => 'g2', 'grade' => 'G2', 'designation' => 'Officer'], ['code' => 'g1', 'grade' => 'G1', 'designation' => 'Junior'], ['code' => 'g7', 'grade' => 'G7', 'designation' => null]], $this->viaSteps());
        $this->assertSame(
            ['grades' => [['value' => 'G2', 'label' => 'G2'], ['value' => 'G1', 'label' => 'G1'], ['value' => 'G7', 'label' => 'G7']], 'ladder' => [['grade' => 'G2', 'designation' => 'Officer'], ['grade' => 'G1', 'designation' => 'Junior'], ['grade' => 'G7', 'designation' => null]]],
            $this->viaFilters(),
            'the order is the order saved, and a grade with no designation says null',
        );
    }

    public function test_nothing_saved_the_readers_say_exactly_what_they_said_before_this_area_existed(): void
    {
        $this->gradesJob('G5');
        $this->gradesJob('G10');
        $this->gradesJob('G2');
        $this->gradesJob('G5');

        $this->assertSame('default', app(DesignationGrades::class)->for(self::GT)['source']);
        $this->assertSame([], $this->viaSteps());
        $this->assertSame(
            ['grades' => [['value' => 'G10', 'label' => 'G10'], ['value' => 'G2', 'label' => 'G2'], ['value' => 'G5', 'label' => 'G5']], 'ladder' => null],
            $this->viaFilters(),
            'the distinct grades already typed on the jobs, in text order, and no ladder key at all',
        );
        $this->assertArrayNotHasKey('grade_ladder', $this->gradesFilters($this->gradesHr));
    }

    public function test_saving_a_ladder_does_not_touch_another_organisation(): void
    {
        $this->gradesJob('Q1', self::GT2);
        $this->saved($this->cleanWith('grades', self::ladderA()));

        $other = $this->gradesFilters($this->gradesOtherHr);
        $this->assertSame([['value' => 'Q1', 'label' => 'Q1']], $other['grades'], 'the other organisation has its own typed grades');
        $this->assertArrayNotHasKey('grade_ladder', $other);
        $this->assertSame(['G1', 'G2'], array_column($this->gradesFilters($this->gradesHr)['grades'], 'value'));
    }

    public function test_the_wiring_ledger_command_lists_every_reader_of_the_area_and_names_this_class_as_its_flip_test(): void
    {
        $exit = Artisan::call('master-setup:wiring', ['--csv' => true]);
        $lines = array_values(array_filter(explode("\n", Artisan::output()), static fn (string $line): bool => str_starts_with($line, '"org.grades"')));

        $pairs = 0;
        foreach ($this->area->settings() as $setting) {
            $pairs += count($setting->readers);
        }

        $this->assertIsInt($exit);
        $this->assertCount($pairs, $lines, 'one line for every setting and reader');
        $this->assertSame(2, $pairs);
        foreach ($lines as $line) {
            $this->assertStringContainsString('","yes","WiringLedgerDesignationGradesTest::test_flipping_a_setting_changes_what_its_reader_does with data set "', $line, 'the reader exists and the flip test is named');
        }
    }
}
