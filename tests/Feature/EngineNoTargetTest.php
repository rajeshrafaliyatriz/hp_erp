<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Tests\Support\BuildsEngineSwitchWorld;
use Tests\TestCase;

/**
 * FO1a - "a requirement with no target level is never met", behind the switch no_target_is_not_met (GAP2). Run through the REAL gap trait on in-memory tables, with the real
 * settings reader asking the real store.
 *
 *   switch OFF (the default - no row, or the row says off)  the answer is exactly today's: a NULL or 0 target counts as 0, so anyone measured at all "meets" it
 *   switch ON                                              state `no_target` for a NULL or 0 target - measured or not - and `met`, `gap`, `unmeasured` are untouched for rows with a target
 *
 * What the owner reads: tenant 7 has 393 such empty passes (see HANDOFF). The other two behaviours (self-ratings, old ratings) have their own test files.
 */
class EngineNoTargetTest extends TestCase
{
    use BuildsEngineSwitchWorld;

    private const NULL_TARGET = 2;
    private const ZERO_TARGET = 3;
    private const NULL_TARGET_UNRATED = 4;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEngineSwitchWorld();
        Carbon::setTestNow('2026-12-05 12:00:00');

        // 1 Back-End Design needs 3 and the person is at 2.75 (a real gap); 5 Security needs 4 and the person is at 4 (a real pass)
        [$a, $b] = $this->requirement(1, 'Back-End Design', 3, [1, 3]);
        $this->rate(self::PERSON_A, $a, 2);
        $this->rate(self::PERSON_A, $b, 3);
        [$sec] = $this->requirement(5, 'Security', 4);
        $this->rate(self::PERSON_A, $sec, 4);
        // no level set on the requirement, and the person is rated 1 (the "empty pass")
        [$nego] = $this->requirement(self::NULL_TARGET, 'Negotiation', null);
        $this->rate(self::PERSON_A, $nego, 1);
        // a level of 0, rated 2
        [$test] = $this->requirement(self::ZERO_TARGET, 'Testing', 0);
        $this->rate(self::PERSON_A, $test, 2);
        // no level and nobody rated
        $this->requirement(self::NULL_TARGET_UNRATED, 'Cloud', null);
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

    public function test_switch_off_by_default_a_missing_target_still_reads_met_and_the_answer_has_no_new_keys(): void
    {
        $gap = $this->realEngine()->gap(self::TENANT, self::PERSON_A, self::ROLE);

        $this->assertSame([1 => 'gap', 2 => 'met', 3 => 'met', 4 => 'unmeasured', 5 => 'met'], $this->states($gap));
        $this->assertSame(0, $this->byCompetency($gap)[2]['required_proficiency'], 'today a NULL target is cast to 0');
        $this->assertSame(['competencies', 'mandatory_below_required', 'coverage'], array_keys($gap), 'no new key while every switch is off');
        $this->assertSame(['competencies_required' => 5, 'competencies_unmeasured' => 1], $gap['coverage']);
        $this->assertSame(
            ['competency_id', 'competency_name', 'competency_code', 'required_proficiency', 'is_mandatory', 'measured_level', 'state', 'gap', 'coverage'],
            array_keys($gap['competencies'][0]),
            'no new key on a row either'
        );
    }

    public function test_switch_on_a_requirement_with_no_level_is_no_target_never_met_whether_rated_or_not(): void
    {
        $this->setSwitch('no_target_is_not_met', true);

        $gap = $this->realEngine()->gap(self::TENANT, self::PERSON_A, self::ROLE);
        $rows = $this->byCompetency($gap);

        $this->assertSame([1 => 'gap', 2 => 'no_target', 3 => 'no_target', 4 => 'no_target', 5 => 'met'], $this->states($gap));
        $this->assertNull($rows[self::NULL_TARGET]['gap'], 'there is no bar, so no shortfall');
        $this->assertSame(0, $rows[self::NULL_TARGET]['required_proficiency'], 'the existing key keeps its value (0 = no target)');
        $this->assertEqualsWithDelta(1.0, $rows[self::NULL_TARGET]['measured_level'], 0.0001, 'what was measured is still reported');
        $this->assertTrue($rows[self::NULL_TARGET]['no_target']);
        $this->assertFalse($rows[1]['no_target']);

        // rows that HAVE a target keep today's answer, value for value
        $this->assertEqualsWithDelta(0.25, $rows[1]['gap'], 0.0001);
        $this->assertNull($rows[5]['gap']);

        // the counts: the unrated no-level row no longer counts as "unmeasured" - it has no bar to be unmeasured against
        $this->assertSame(5, $gap['coverage']['competencies_required']);
        $this->assertSame(0, $gap['coverage']['competencies_unmeasured']);
        $this->assertSame(3, $gap['coverage']['competencies_no_target']);
        $this->assertSame(0, $gap['coverage']['competencies_unverified']);
        $this->assertSame(0, $gap['coverage']['competencies_stale']);
        $this->assertSame(['no_target_is_not_met' => true, 'self_rating_is_unverified' => false, 'stale_after_days' => 0], $gap['engine']);
    }

    public function test_one_organisations_switch_does_not_touch_another_and_off_in_the_store_is_off(): void
    {
        $this->setSwitch('no_target_is_not_met', true, self::OTHER_TENANT);
        $this->assertSame([1 => 'gap', 2 => 'met', 3 => 'met', 4 => 'unmeasured', 5 => 'met'], $this->states($this->realEngine()->gap(self::TENANT, self::PERSON_A, self::ROLE)));

        $this->setSwitch('no_target_is_not_met', false);
        $gap = $this->realEngine()->gap(self::TENANT, self::PERSON_A, self::ROLE);
        $this->assertSame(['competencies', 'mandatory_below_required', 'coverage'], array_keys($gap), 'a stored "off" is the same as no row at all');
    }
}
