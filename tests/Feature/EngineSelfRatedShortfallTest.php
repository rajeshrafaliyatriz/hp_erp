<?php

namespace Tests\Feature;

use App\Services\Competency\CapabilityCoverage;
use App\Services\Competency\EngineRules;
use Illuminate\Support\Carbon;
use Tests\Support\BuildsEngineSwitchWorld;
use Tests\TestCase;

/**
 * DEC23 and DEC24 - the owner's two answers of 5 Dec 2026 (evening) about how the truthful engine words a reading it cannot fully trust. Through the REAL gap trait.
 *
 *   DEC23  "A self-rating can raise a flag but can never clear a requirement." A reading made only by the person themselves that is BELOW the target stays a gap (a course can be
 *          offered); one at or above the target is "unverified", never "met". (Track F had built it the other way round: a self-rated shortfall was unverified too, which on live
 *          organisation 7 would have turned 180 of its 193 gaps into "unverified" and hidden them.)
 *   DEC24  A reading older than the window is "stale: re-check first", whether it passes or falls short - so an OLD shortfall is stale, not a gap. A reading that is both self-rated and
 *          old and would PASS stays "unverified" (somebody else has to rate it; the person repeating it would not help), as before.
 *
 * With every switch off nothing here changes: that is pinned by EngineOffIsUnchangedTest and re-checked at the end of this file.
 */
class EngineSelfRatedShortfallTest extends TestCase
{
    use BuildsEngineSwitchWorld;

    private const A = self::PERSON_A;

    private const RECENT = '2026-12-01 10:00:00';

    private const OLD = '2025-06-01 10:00:00';   // well over 180 days before the frozen "today"

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEngineSwitchWorld();
        Carbon::setTestNow('2026-12-05 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Every requirement needs level 3; one rating each, so the level IS the rating. */
    private function world(): void
    {
        $cases = [
            1 => ['Self shortfall', 'self', 2, self::RECENT],
            2 => ['Self exactly at the target', 'self', 3, self::RECENT],
            3 => ['Self pass', 'self', 4, self::RECENT],
            4 => ['Assessor shortfall', 'manual', 2, self::RECENT],
            5 => ['Assessor pass', 'manual', 4, self::RECENT],
            6 => ['Old assessor shortfall', 'manual', 2, self::OLD],
            7 => ['Old self shortfall', 'self', 2, self::OLD],
            8 => ['Old self pass', 'self', 4, self::OLD],
            9 => ['Old assessor pass', 'manual', 4, self::OLD],
        ];

        foreach ($cases as $id => [$name, $source, $level, $ratedAt]) {
            [$item] = $this->requirement($id, $name, 3);
            $this->rate(self::A, $item, $level, $source, $source === 'self' ? self::A : 999, $ratedAt);
        }
    }

    private function rows(): array
    {
        return $this->byCompetency($this->realEngine()->gap(self::TENANT, self::A, self::ROLE));
    }

    public function test_a_self_rated_shortfall_stays_a_gap_and_a_self_rated_pass_is_unverified(): void
    {
        $this->world();
        $this->setSwitch('self_rating_is_unverified', true);

        $rows = $this->rows();

        $this->assertSame('gap', $rows[1]['state'], 'DEC23: a self-rating can raise a flag');
        $this->assertEqualsWithDelta(1.0, $rows[1]['gap'], 0.0001, 'and the gap number is kept, so a course can be sized');
        $this->assertTrue($rows[1]['self_rated_only'], 'the fact is still reported on the row');

        $this->assertSame('unverified', $rows[2]['state'], 'exactly at the target is a pass, so it is unverified');
        $this->assertNull($rows[2]['gap']);
        $this->assertSame('unverified', $rows[3]['state'], 'DEC23: a self-rating can never clear a requirement');

        $this->assertSame('gap', $rows[4]['state'], 'a shortfall somebody else measured is a gap, as always');
        $this->assertSame('met', $rows[5]['state']);
    }

    public function test_an_old_reading_is_stale_whether_it_passes_or_falls_short_but_an_old_self_rated_pass_stays_unverified(): void
    {
        $this->world();
        $this->setSwitch('self_rating_is_unverified', true);
        $this->setSwitch('stale_after_days', 180);

        $rows = $this->rows();

        $this->assertSame('stale', $rows[6]['state'], 'DEC24: an old shortfall is stale, re-check first - not a gap');
        $this->assertNull($rows[6]['gap']);
        $this->assertSame('stale', $rows[7]['state'], 'old AND self-rated AND short: the age decides, it is re-checked');
        $this->assertSame('unverified', $rows[8]['state'], 'old and self-rated and passing: somebody else has to rate it');
        $this->assertTrue($rows[8]['stale'], 'it still says it is old');
        $this->assertSame('stale', $rows[9]['state'], 'an old pass somebody else gave is re-checked');

        // the recent ones are untouched by the window
        $this->assertSame('gap', $rows[1]['state']);
        $this->assertSame('unverified', $rows[3]['state']);
        $this->assertSame('gap', $rows[4]['state']);
        $this->assertSame('met', $rows[5]['state']);
    }

    public function test_the_counts_follow_the_same_words(): void
    {
        $this->world();
        $this->setSwitch('self_rating_is_unverified', true);
        $this->setSwitch('stale_after_days', 180);

        $coverage = $this->realEngine()->gap(self::TENANT, self::A, self::ROLE)['coverage'];

        $this->assertSame(3, $coverage['competencies_unverified'], 'rows 2, 3 and 8: the self-rated readings that would pass');
        $this->assertSame(3, $coverage['competencies_stale'], 'rows 6, 7 and 9');
    }

    public function test_the_dashboards_arithmetic_says_the_same_thing(): void
    {
        $on = ['no_target_is_not_met' => false, 'self_rating_is_unverified' => true, 'stale_after_days' => 180];
        $today = '2026-12-05';

        $this->assertSame(CapabilityCoverage::GAP, CapabilityCoverage::classify(2.0, 3, true, self::RECENT, $on, $today));
        $this->assertSame(CapabilityCoverage::UNVERIFIED, CapabilityCoverage::classify(4.0, 3, true, self::RECENT, $on, $today));
        $this->assertSame(CapabilityCoverage::UNVERIFIED, CapabilityCoverage::classify(3.0, 3, true, self::RECENT, $on, $today));
        $this->assertSame(CapabilityCoverage::STALE, CapabilityCoverage::classify(2.0, 3, true, self::OLD, $on, $today));
        $this->assertSame(CapabilityCoverage::STALE, CapabilityCoverage::classify(2.0, 3, false, self::OLD, $on, $today));
        $this->assertSame(CapabilityCoverage::GAP, CapabilityCoverage::classify(2.0, 3, false, self::RECENT, $on, $today));

        // the pure rule agrees, and a caller that does not say what the reading is keeps the original behaviour
        $this->assertSame(EngineRules::GAP, EngineRules::classify(3, 2.0, true, self::RECENT, $on, $today));
        $this->assertSame(EngineRules::UNVERIFIED, EngineRules::unreliable(true, self::RECENT, $on, $today));
    }

    public function test_with_the_switches_off_a_self_rating_is_proof_exactly_as_today(): void
    {
        $this->world();

        $rows = $this->rows();

        $this->assertSame('gap', $rows[1]['state']);
        $this->assertSame('met', $rows[3]['state']);
        $this->assertSame('gap', $rows[6]['state'], 'no window set: an old shortfall is a gap as it always was');
        $this->assertSame('met', $rows[8]['state']);
        $this->assertArrayNotHasKey('self_rated_only', $rows[1], 'no new key while every switch is off');
    }
}
