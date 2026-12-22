<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Tests\Support\BuildsEngineSwitchWorld;
use Tests\TestCase;

/**
 * "Who is below the bar on this competency" - the course audience (ResolvesCompetencyGap::employeesBelowRequired) - follows the same states as the gap report, so a course
 * is never offered on the strength of a reading the gap report itself would not call a gap (FO1a-c, 5 Dec 2026).
 *
 *   every switch off        the three lists it always returned: below, unmeasured (and no new key)   - the byte-for-byte proof is EngineOffIsUnchangedTest
 *   a switch on             `below` holds only people whose reading is a real gap; a self-rated or old reading moves to a new `unreliable` list (with its state); a requirement with
 *                           a level of 0 is no bar and lists nobody
 *
 * (Needs the people tables and MariaDB's SUBSTRING_INDEX, which BuildsEngineSwitchWorld provides on the in-memory database.)
 */
class EngineAudienceTest extends TestCase
{
    use BuildsEngineSwitchWorld;

    private const SELF_RATED = 101;     // rated herself 2 against a bar of 3
    private const ASSESSED = 102;       // an assessor rated him 2 against 3, long ago
    private const UNRATED = 103;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEngineSwitchWorld();
        $this->buildPeopleTables();
        Carbon::setTestNow('2026-12-05 12:00:00');

        $this->role(self::ROLE, 'Engineer');
        foreach ([self::SELF_RATED, self::ASSESSED, self::UNRATED] as $id) {
            $this->person($id, self::ROLE);
        }

        [$c1] = $this->requirement(1, 'Back-End Design', 3);
        $this->requirement(2, 'Bar of zero', 0);
        $this->rate(self::SELF_RATED, $c1, 2, 'self', self::SELF_RATED, '2026-12-01 10:00:00');
        $this->rate(self::ASSESSED, $c1, 2, 'manual', 999, '2026-01-01 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ids(array $list, int $competency = 1): array
    {
        $ids = array_map(fn ($e) => $e['user_id'], array_filter($list, fn ($e) => $e['competency_id'] === $competency));
        sort($ids);

        return array_values($ids);
    }

    public function test_every_switch_off_lists_both_people_who_are_below_and_the_unrated_ones_and_has_no_new_key(): void
    {
        $out = $this->realEngine()->below(self::TENANT, [1, 2]);

        $this->assertSame(['below', 'unmeasured'], array_keys($out));
        $this->assertSame([self::SELF_RATED, self::ASSESSED], $this->ids($out['below']));
        $this->assertSame([self::UNRATED], $this->ids($out['unmeasured']));
        $this->assertSame([self::SELF_RATED, self::ASSESSED, self::UNRATED], $this->ids($out['unmeasured'], 2), 'today a requirement of 0 lists everybody nobody rated on it as unmeasured');
    }

    public function test_a_self_rated_shortfall_stays_in_the_below_list_and_a_self_rated_pass_leaves_it_when_the_switch_is_on(): void
    {
        $this->setSwitch('self_rating_is_unverified', true);
        // a second requirement she rated herself ABOVE the bar on: that one is unverified, not met and not below
        [$c3] = $this->requirement(3, 'Self pass', 3);
        $this->rate(self::SELF_RATED, $c3, 4, 'self', self::SELF_RATED, '2026-12-01 10:00:00');

        $out = $this->realEngine()->below(self::TENANT, [1, 2, 3]);

        $this->assertSame([self::SELF_RATED, self::ASSESSED], $this->ids($out['below']), 'DEC23: a self-rating can raise a flag - her self-rated shortfall is still below the bar, so a course can be offered');
        $this->assertSame([self::SELF_RATED], $this->ids($out['unreliable'], 3), 'her self-rated pass is listed as not yet confirmed');
        $this->assertSame([], $this->ids($out['unreliable']), 'and nobody is "unreliable" on the requirement where the shortfalls are');
        $this->assertSame('unverified', array_values(array_filter($out['unreliable'], fn ($e) => $e['competency_id'] === 3))[0]['state']);
        $this->assertSame([self::UNRATED], $this->ids($out['unmeasured']));
    }

    public function test_old_readings_leave_the_below_list_and_a_requirement_of_zero_lists_nobody_when_the_switches_are_on(): void
    {
        $this->setSwitch('stale_after_days', 180);
        $this->setSwitch('no_target_is_not_met', true);

        $out = $this->realEngine()->below(self::TENANT, [1, 2]);

        $this->assertSame([self::SELF_RATED], $this->ids($out['below']), 'rated 4 days ago by herself: fresh, and self-ratings still count while that switch is off');
        $this->assertSame([self::ASSESSED], $this->ids($out['unreliable']));
        $this->assertSame('stale', $out['unreliable'][0]['state']);
        $this->assertSame([self::UNRATED], $this->ids($out['unmeasured']));
        $this->assertSame([], $this->ids($out['unmeasured'], 2), 'a requirement with no bar has nobody to be unmeasured against');
        $this->assertSame([], $this->ids($out['below'], 2));
    }
}
