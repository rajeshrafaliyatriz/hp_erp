<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Tests\Support\BuildsEngineSwitchWorld;
use Tests\TestCase;

/**
 * FO1c - "a rating older than N days is stale", behind the setting stale_after_days (GAP5, decision DEC18; the owner's number is 180, 0 = never = today). Through the REAL gap trait,
 * with the clock frozen at 2026-12-05 so every age below is exact.
 *
 * Age is counted in whole CALENDAR days from the date of the NEWEST rating behind the level: exactly N days old is still fresh, N + 1 is stale. A stale reading is not
 * trusted either way - it is neither met nor a gap, it is re-checked (GAP5: "a re-check instead of a course"). Self-only readings stay `unverified` first (switch b), and still report
 * stale = true.
 */
class EngineStaleTest extends TestCase
{
    use BuildsEngineSwitchWorld;

    private const A = self::PERSON_A;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEngineSwitchWorld();
        Carbon::setTestNow('2026-12-05 12:00:00');     // 180 calendar days earlier is 2026-06-08

        // every requirement needs 3
        [$i] = $this->requirement(1, 'Exactly 180 days old', 3);
        $this->rate(self::A, $i, 4, 'manual', 999, '2026-06-08 00:00:01');
        [$i] = $this->requirement(2, 'Exactly 181 days old', 3);
        $this->rate(self::A, $i, 4, 'manual', 999, '2026-06-07 23:59:59');
        [$i] = $this->requirement(3, 'Old and below target', 3);
        $this->rate(self::A, $i, 2, 'manual', 999, '2026-01-01 10:00:00');
        [$old, $new] = $this->requirement(4, 'One old item, one new', 3, [1, 1]);
        $this->rate(self::A, $old, 4, 'manual', 999, '2026-01-01 10:00:00');
        $this->rate(self::A, $new, 4, 'manual', 999, '2026-12-01 10:00:00');
        $this->requirement(5, 'Nothing rated', 3);
        [$i] = $this->requirement(6, 'Old, self-rated', 3);
        $this->rate(self::A, $i, 4, 'self', self::A, '2026-01-01 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function states(array $gap): array
    {
        $states = array_map(fn ($row) => $row['state'], $this->byCompetency($gap));
        ksort($states);

        return $states;
    }

    public function test_never_stale_while_the_setting_is_zero_or_absent(): void
    {
        $absent = $this->realEngine()->gap(self::TENANT, self::A, self::ROLE);
        $this->assertSame([1 => 'met', 2 => 'met', 3 => 'gap', 4 => 'met', 5 => 'unmeasured', 6 => 'met'], $this->states($absent));
        $this->assertSame(['competencies', 'mandatory_below_required', 'coverage'], array_keys($absent));

        $this->setSwitch('stale_after_days', 0);
        $zero = $this->realEngine()->gap(self::TENANT, self::A, self::ROLE);
        $this->assertSame(json_encode($absent), json_encode($zero), 'a stored 0 is the same as no row');
    }

    public function test_after_180_days_the_boundary_is_exact_and_a_stale_reading_is_neither_met_nor_a_gap(): void
    {
        $this->setSwitch('stale_after_days', 180);

        $gap = $this->realEngine()->gap(self::TENANT, self::A, self::ROLE);
        $rows = $this->byCompetency($gap);

        $this->assertSame(
            [1 => 'met', 2 => 'stale', 3 => 'stale', 4 => 'met', 5 => 'unmeasured', 6 => 'stale'],
            $this->states($gap),
            '180 days old is fresh, 181 is stale; the NEWEST item decides; an old shortfall is re-checked instead of acted on; unrated is unmeasured, not stale'
        );
        $this->assertFalse($rows[1]['stale']);
        $this->assertTrue($rows[2]['stale']);
        $this->assertSame('2026-06-07 23:59:59', substr((string) $rows[2]['newest_rated_at'], 0, 19));
        $this->assertNull($rows[3]['gap'], 'a stale shortfall is not reported as a gap');
        $this->assertEqualsWithDelta(2.0, $rows[3]['measured_level'], 0.0001, 'but what was measured is still shown');
        $this->assertSame('2026-12-01 10:00:00', substr((string) $rows[4]['newest_rated_at'], 0, 19));
        $this->assertFalse($rows[5]['stale']);
        $this->assertNull($rows[5]['newest_rated_at']);

        $this->assertSame(3, $gap['coverage']['competencies_stale']);
        $this->assertSame(['no_target_is_not_met' => false, 'self_rating_is_unverified' => false, 'stale_after_days' => 180], $gap['engine']);
    }

    public function test_a_shorter_window_catches_more_and_a_self_rating_that_is_also_old_stays_unverified_first(): void
    {
        $this->setSwitch('stale_after_days', 90);
        $this->assertSame(
            [1 => 'stale', 2 => 'stale', 3 => 'stale', 4 => 'met', 5 => 'unmeasured', 6 => 'stale'],
            $this->states($this->realEngine()->gap(self::TENANT, self::A, self::ROLE))
        );

        $this->setSwitch('self_rating_is_unverified', true);
        $rows = $this->byCompetency($this->realEngine()->gap(self::TENANT, self::A, self::ROLE));
        $this->assertSame('unverified', $rows[6]['state'], 'a self-rating needs somebody else to rate it, not to be repeated');
        $this->assertTrue($rows[6]['stale'], 'and the fact that it is old is still reported');
        $this->assertSame('stale', $rows[1]['state']);
    }
}
