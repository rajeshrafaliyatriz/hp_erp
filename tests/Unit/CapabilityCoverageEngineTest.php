<?php

namespace Tests\Unit;

use App\Services\Competency\CapabilityCoverage;
use Tests\TestCase;

/**
 * The Dashboard's arithmetic learns the FO1b / FO1c states ADDITIVELY (5 Dec 2026), on plain arrays.
 *
 *   no switches handed in (or every one off)   the answer is exactly what CapabilityCoverage always gave - same keys, same numbers (tests/Unit/CapabilityCoverageTest.php pins the rest)
 *   a switch on                                `unverified` and `stale` are their own requirement states; a person with one is NOT "meeting all", is not counted as having a gap
 *                                              on it, and is not "measured" by it - met and gap are reserved for a verified, recent reading
 *
 * CapabilityCoverage already treated "no target" as its own state before any switch existed; that stays true with the switches off.
 */
class CapabilityCoverageEngineTest extends TestCase
{
    private const TODAY = '2026-12-05';

    private function req(int $cid, string $name, ?int $required): array
    {
        return ['competency_id' => $cid, 'name' => $name, 'required' => $required, 'mandatory' => true];
    }

    /** 101 meets A, rated B by herself (no level on B), is short on C with an old rating; 102 rated herself short on A; 103 rated herself at the bar; 104 has no role. */
    private function world(): array
    {
        $people = [
            ['id' => 101, 'center_id' => null, 'role_id' => 100],
            ['id' => 102, 'center_id' => null, 'role_id' => 100],
            ['id' => 103, 'center_id' => null, 'role_id' => 200],
            ['id' => 104, 'center_id' => null, 'role_id' => null],
        ];
        $requirements = [
            100 => [$this->req(1, 'A', 3), $this->req(2, 'B', null), $this->req(3, 'C', 3)],
            200 => [$this->req(1, 'A', 4)],
        ];
        $levels = [101 => [1 => 4.0, 2 => 2.0, 3 => 1.0], 102 => [1 => 2.0], 103 => [1 => 4.0]];
        $evidence = [
            101 => [1 => ['self_only' => false, 'newest' => '2026-12-01 10:00:00'], 2 => ['self_only' => true, 'newest' => '2026-12-02 10:00:00'], 3 => ['self_only' => false, 'newest' => '2026-01-01 10:00:00']],
            102 => [1 => ['self_only' => true, 'newest' => '2026-12-02 10:00:00']],
            103 => [1 => ['self_only' => true, 'newest' => '2026-12-03 10:00:00']],
        ];

        return [$people, $requirements, $levels, $evidence];
    }

    private function summary(array $switches, bool $withEvidence = true): array
    {
        [$people, $requirements, $levels, $evidence] = $this->world();

        return CapabilityCoverage::summarise($people, $requirements, $levels, [], [], 5, $withEvidence ? $evidence : [], $switches, self::TODAY);
    }

    public function test_no_switches_or_every_switch_off_gives_exactly_the_answer_it_always_gave(): void
    {
        [$people, $requirements, $levels] = $this->world();
        $today = CapabilityCoverage::summarise($people, $requirements, $levels);

        $this->assertSame(json_encode($today), json_encode($this->summary(['no_target_is_not_met' => false, 'self_rating_is_unverified' => false, 'stale_after_days' => 0])));
        $this->assertSame(json_encode($today), json_encode(CapabilityCoverage::summarise($people, $requirements, $levels, [], [], 5, [], null, self::TODAY)));
        $this->assertSame(['total' => 7, 'met' => 2, 'gap' => 2, 'unmeasured' => 1, 'no_target' => 2], $today['requirements']);
        $this->assertSame(['in_scope' => 4, 'with_role' => 3, 'assessable' => 3, 'measured' => 3, 'with_gap' => 2, 'meeting_all' => 1], $today['people']);
        $this->assertArrayNotHasKey('engine', $today);
    }

    public function test_classify_with_switches_keeps_no_target_first_and_leaves_the_two_argument_form_alone(): void
    {
        $on = ['no_target_is_not_met' => false, 'self_rating_is_unverified' => true, 'stale_after_days' => 30];

        $this->assertSame('met', CapabilityCoverage::classify(4.0, 3));
        $this->assertSame('unverified', CapabilityCoverage::classify(4.0, 3, true, '2026-12-01', $on, self::TODAY));
        $this->assertSame('stale', CapabilityCoverage::classify(2.0, 3, false, '2026-10-01', $on, self::TODAY));
        $this->assertSame('met', CapabilityCoverage::classify(4.0, 3, false, '2026-12-01', $on, self::TODAY));
        $this->assertSame('no_target', CapabilityCoverage::classify(4.0, null, true, '2026-12-01', $on, self::TODAY), 'the dashboard has always shown "no target" first');
        $this->assertSame('unmeasured', CapabilityCoverage::classify(null, 3, false, null, $on, self::TODAY));
    }

    public function test_unverified_rows_are_not_met_not_gaps_and_stop_people_meeting_all(): void
    {
        $out = $this->summary(['no_target_is_not_met' => false, 'self_rating_is_unverified' => true, 'stale_after_days' => 0]);

        // 101: A met, B no_target, C gap | 102: A gap (rated herself short: DEC23, a self-rating can raise a flag), B no_target, C unmeasured | 103: A unverified (rated himself at the bar)
        $this->assertSame(['total' => 7, 'met' => 1, 'gap' => 2, 'unmeasured' => 1, 'no_target' => 2, 'unverified' => 1, 'stale' => 0], $out['requirements']);
        $this->assertSame(['in_scope' => 4, 'with_role' => 3, 'assessable' => 3, 'measured' => 2, 'with_gap' => 2, 'meeting_all' => 0], $out['people']);
        $this->assertSame(['no_target_is_not_met' => false, 'self_rating_is_unverified' => true, 'stale_after_days' => 0], $out['engine']);
    }

    public function test_stale_rows_are_their_own_state_and_the_boundary_is_whole_calendar_days(): void
    {
        $out = $this->summary(['no_target_is_not_met' => false, 'self_rating_is_unverified' => false, 'stale_after_days' => 180]);

        // only 101's C (rated 2026-01-01, 338 days ago) is stale
        $this->assertSame(['total' => 7, 'met' => 2, 'gap' => 1, 'unmeasured' => 1, 'no_target' => 2, 'unverified' => 0, 'stale' => 1], $out['requirements']);
        $this->assertSame(['in_scope' => 4, 'with_role' => 3, 'assessable' => 3, 'measured' => 3, 'with_gap' => 1, 'meeting_all' => 1], $out['people']);

        // 2026-06-08 is exactly 180 days before 2026-12-05: fresh. One day older is stale.
        $this->assertSame('met', CapabilityCoverage::classify(4.0, 3, false, '2026-06-08 00:00:01', ['stale_after_days' => 180], self::TODAY));
        $this->assertSame('stale', CapabilityCoverage::classify(4.0, 3, false, '2026-06-07 23:59:59', ['stale_after_days' => 180], self::TODAY));
    }
}
