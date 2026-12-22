<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Competency\CapabilityProgressController;
use App\Services\Competency\ProficiencyService;
use App\Services\Competency\RatingWriter;
use App\Services\Dashboard\MeDashboardService;
use Illuminate\Http\Request;
use Tests\Support\BuildsFoEngineEverywhereWorld;
use Tests\TestCase;

/**
 * FO1d, places 1 and 2: the employee's own radar (MeDashboardService::capabilityGap) and the capability-progress read (CapabilityProgressController::index) say what the engine says.
 *
 * Through the REAL service and the REAL controller on in-memory tables (the person and the eight requirements of BuildsFoEngineEverywhereWorld, worked out by hand there).
 * "Off" is pinned as a LITERAL of what each place answered before this step, including the thing that was wrong with it (the radar skips a requirement with no level and treats a
 * level of 0 as met; this screen called a measured row with no level a `gap`, which the Dashboard and the gap report call something else). "On" is the new words.
 */
class FoEngineEverywhereRadarAndProgressTest extends TestCase
{
    use BuildsFoEngineEverywhereWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEverywhereWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownEverywhereWorld();
        parent::tearDown();
    }

    /** The ids the anonymous controller below answers with (it cannot read this class's constants). */
    public function tenantId(): int
    {
        return self::TENANT;
    }

    public function callerId(): int
    {
        return self::PERSON_A;
    }

    /** @return array<string, mixed> */
    private function radar(): array
    {
        return (new MeDashboardService(app(ProficiencyService::class)))->capabilityGap(self::TENANT, self::PERSON_A, self::ROLE);
    }

    /** Name => [required, current] for every axis, in the order the radar draws them. */
    private function axes(array $radar): array
    {
        $out = [];
        foreach ($radar['axes'] as $axis) {
            $out[$axis['competency']] = [$axis['required'], $axis['current']];
        }

        return $out;
    }

    public function test_with_every_switch_off_the_radar_is_what_it_always_was(): void
    {
        $this->allOffExplicitly();

        $radar = $this->radar();

        // the OLD key set, in the old order: nothing new
        $this->assertSame(['axes', 'axes_total', 'axes_measured', 'axes_below_target', 'chart', 'empty_reason', 'action_key'], array_keys($radar));
        $this->assertSame(['competency_id', 'competency', 'required', 'current', 'items_total', 'items_rated', 'mandatory'], array_keys($radar['axes'][0]));

        $this->assertSame([
            'C1 No target' => [null, 4.0],      // the radar skips a requirement with no level
            'C2 Zero target' => [0.0, 3.0],      // ... and counts a level of 0 as a requirement nobody falls below
            'C3 Self pass' => [3.0, 4.0],
            'C4 Self shortfall' => [3.0, 2.0],
            'C5 Old pass' => [3.0, 4.0],
            'C6 Old shortfall' => [3.0, 2.0],
            'C7 Verified pass' => [3.0, 4.0],
            'C8 Unrated' => [3.0, null],
        ], $this->axes($radar));

        $this->assertSame(8, $radar['axes_total']);
        $this->assertSame(6, $radar['axes_measured'], 'a level and a target: C2 to C7');
        $this->assertSame(2, $radar['axes_below_target'], 'C4 and C6 - self and old readings count in full today');
        $this->assertSame('radar', $radar['chart']);
        $this->assertNull($radar['empty_reason']);
    }

    public function test_with_every_switch_off_the_radar_is_the_same_with_no_settings_table_at_all(): void
    {
        // a database that has not been migrated, or any read failure: a switch that cannot be read is off
        $this->tearDownEverywhereWorld();
        \Illuminate\Support\Facades\Schema::drop('s_competency_settings');

        $radar = $this->radar();

        $this->assertSame(['axes', 'axes_total', 'axes_measured', 'axes_below_target', 'chart', 'empty_reason', 'action_key'], array_keys($radar));
        $this->assertSame(6, $radar['axes_measured']);
        $this->assertSame(2, $radar['axes_below_target']);
    }

    public function test_with_the_switches_on_the_radar_uses_the_engines_words(): void
    {
        $this->allOn();

        $radar = $this->radar();

        $this->assertSame(
            ['no_target', 'no_target', 'unverified', 'gap', 'stale', 'stale', 'met', 'unmeasured'],
            array_column($radar['axes'], 'state'),
            'C4 stays a gap although she rated herself (DEC23); C6 is stale, not a gap (DEC24)'
        );
        $this->assertSame([false, false, true, true, false, false, false, false], array_column($radar['axes'], 'self_rated_only'));

        // met or gap only: a reading that cannot be called either is not "on target" and not "below target"
        $this->assertSame(2, $radar['axes_measured']);
        $this->assertSame(1, $radar['axes_below_target']);
        $this->assertSame(1, $radar['axes_unverified']);
        $this->assertSame(2, $radar['axes_stale']);
        $this->assertSame(2, $radar['axes_no_target']);
        $this->assertSame(['no_target_is_not_met' => true, 'self_rating_is_unverified' => true, 'stale_after_days' => 180], $radar['engine']);

        // what can be DRAWN is unchanged: the radar still plots what was rated
        $this->assertSame('radar', $radar['chart']);
        $this->assertSame(4.0, $radar['axes'][2]['current']);
    }

    private function progress(): array
    {
        $test = $this;
        $writer = new class extends RatingWriter {
            public function __construct()
            {
            }

            public function historyFor(int $tenant, int $userId, ?int $competencyId = null, int $limit = 200)
            {
                return [];
            }
        };

        $controller = new class($writer, app(ProficiencyService::class), $test) extends CapabilityProgressController {
            public function __construct($writer, $proficiency, private $test)
            {
                parent::__construct($writer, $proficiency);
            }

            protected function competencyContext(Request $request)
            {
                return ['sub_institute_id' => $this->test->tenantId(), 'user_id' => $this->test->callerId()];
            }
        };

        return $controller->index(Request::create('/competency/capability-progress', 'GET'))->getData(true)['data'];
    }

    public function test_with_every_switch_off_capability_progress_keeps_its_own_three_answers(): void
    {
        $this->allOffExplicitly();

        $rows = $this->progress()['competencies'];

        // the OLD row, key for key and in the same order ...
        $old = ['competency_id', 'competency_name', 'competency_code', 'required_proficiency', 'is_mandatory', 'measured_level', 'coverage', 'state', 'changes', 'last_changed_at', 'started_from'];
        $this->assertSame($old, array_slice(array_keys($rows[0]), 0, count($old)));

        // ... plus the ONE new key Track EV-C added (7 Dec 2026): the task evidence strength line. It is a new key only; nothing above it moved, and it is empty for everybody here (this
        // world has no task evidence), so with every switch off the answers are otherwise exactly what they were.
        $this->assertSame([...$old, 'task_evidence'], array_keys($rows[0]));
        $this->assertSame(array_fill(0, count($rows), null), array_column($rows, 'task_evidence'));

        // This screen's own rule, pinned as it is: a measured row with NO level reads `gap` (C1), a level of 0 reads met (C2), self and old readings read met / gap in full.
        $this->assertSame(
            ['gap', 'met', 'met', 'gap', 'met', 'gap', 'met', 'unmeasured'],
            array_column($rows, 'state')
        );
    }

    public function test_with_the_switches_on_capability_progress_says_what_every_other_screen_says(): void
    {
        $this->allOn();

        $rows = $this->progress()['competencies'];

        $this->assertSame(
            ['no_target', 'no_target', 'unverified', 'gap', 'stale', 'stale', 'met', 'unmeasured'],
            array_column($rows, 'state'),
            'C1 stops being a `gap` here: three answers for one row become one'
        );
        $this->assertSame([true, true, false, false, false, false, false, false], array_column($rows, 'no_target'));
        $this->assertSame([false, false, true, true, false, false, false, false], array_column($rows, 'self_rated_only'));
        $this->assertSame([false, false, false, false, true, true, false, false], array_column($rows, 'stale'));
        $this->assertSame('2025-06-01', substr((string) $rows[4]['newest_rated_at'], 0, 10));
        $this->assertNull($rows[7]['newest_rated_at'], 'nothing is rated on C8');
    }
}
