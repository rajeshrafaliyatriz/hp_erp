<?php

namespace Tests\Unit;

use App\Services\Competency\CapabilityCoverage;
use Tests\TestCase;

/**
 * The capability dashboard's arithmetic, on plain arrays. The one rule worth pinning hardest: a requirement with NO level is neither met nor a gap, and a
 * person nobody has rated is neither zero nor a pass (the competencyGapFor 85.9% / 393-empty-passes lesson, Docs/capability-intelligence/00-ANALYSIS.md).
 */
class CapabilityCoverageTest extends TestCase
{
    public function test_classify_keeps_the_four_states_apart(): void
    {
        $this->assertSame('met', CapabilityCoverage::classify(3.0, 3));
        $this->assertSame('met', CapabilityCoverage::classify(4.5, 3));
        $this->assertSame('gap', CapabilityCoverage::classify(2.99, 3));
        $this->assertSame('unmeasured', CapabilityCoverage::classify(null, 3));
        $this->assertSame('no_target', CapabilityCoverage::classify(5.0, null));
        $this->assertSame('no_target', CapabilityCoverage::classify(null, null));
        // A target of 0 is not a bar anyone can fall below: it must not turn into an automatic pass.
        $this->assertSame('no_target', CapabilityCoverage::classify(1.0, 0));
    }

    private function req(int $cid, string $name, ?int $required, bool $mandatory = true): array
    {
        return ['competency_id' => $cid, 'name' => $name, 'required' => $required, 'mandatory' => $mandatory];
    }

    public function test_people_and_requirement_counts(): void
    {
        $people = [
            ['id' => 1, 'center_id' => 10, 'role_id' => 100], // gap on A, met on B
            ['id' => 2, 'center_id' => 10, 'role_id' => 100], // nothing rated
            ['id' => 3, 'center_id' => 20, 'role_id' => 100], // meets everything
            ['id' => 4, 'center_id' => null, 'role_id' => 200], // role whose only requirement has no level
            ['id' => 5, 'center_id' => 20, 'role_id' => null],  // no role at all
        ];
        $requirements = [
            100 => [$this->req(1, 'A', 3), $this->req(2, 'B', 3)],
            200 => [$this->req(3, 'C', null)],
        ];
        $levels = [
            1 => [1 => 1.0, 2 => 3.5],
            3 => [1 => 3.0, 2 => 4.0],
        ];
        $centers = [['id' => 10, 'name' => 'Adajan'], ['id' => 20, 'name' => 'Pal']];

        $out = CapabilityCoverage::summarise($people, $requirements, $levels, $centers, [1 => true]);

        $this->assertSame(
            ['in_scope' => 5, 'with_role' => 4, 'assessable' => 3, 'measured' => 2, 'with_gap' => 1, 'meeting_all' => 1],
            $out['people']
        );
        // person 1: gap + met, person 2: 2 unmeasured, person 3: 2 met, person 4: 1 no_target
        $this->assertSame(['total' => 7, 'met' => 3, 'gap' => 1, 'unmeasured' => 2, 'no_target' => 1], $out['requirements']);
        $this->assertSame(['in_use' => 2, 'with_requirements' => 1], $out['roles']);
        $this->assertSame(1, $out['diagnostics']['roles_in_use_without_requirements']);
        $this->assertSame(1, $out['diagnostics']['requirements_without_level']);
        $this->assertSame(1, $out['diagnostics']['people_without_role']);
        $this->assertSame(1, $out['diagnostics']['people_without_center']);
    }

    public function test_by_center_lists_every_center_and_a_no_center_row(): void
    {
        $people = [
            ['id' => 1, 'center_id' => 10, 'role_id' => 100],
            ['id' => 2, 'center_id' => 10, 'role_id' => 100],
            ['id' => 3, 'center_id' => null, 'role_id' => 100],
            // A center that is no longer active must not vanish people: they fall under "No center".
            ['id' => 4, 'center_id' => 99, 'role_id' => 100],
        ];
        $requirements = [100 => [$this->req(1, 'A', 3)]];
        $levels = [1 => [1 => 1.0], 2 => [1 => 3.0]];
        $centers = [['id' => 10, 'name' => 'Adajan'], ['id' => 20, 'name' => 'Pal']];

        $rows = CapabilityCoverage::summarise($people, $requirements, $levels, $centers)['by_center'];

        $this->assertCount(3, $rows);
        $this->assertSame(['Adajan', 2, 2, 2, 1], [$rows[0]['center'], $rows[0]['people'], $rows[0]['assessable'], $rows[0]['measured'], $rows[0]['with_gap']]);
        // A center with nobody in it is still listed, so a new center is visible straight away.
        $this->assertSame(['Pal', 0], [$rows[1]['center'], $rows[1]['people']]);
        $this->assertNull($rows[2]['center_id']);
        $this->assertSame(['No center', 2], [$rows[2]['center'], $rows[2]['people']]);
    }

    public function test_without_centers_there_is_no_breakdown_and_no_center_diagnostic(): void
    {
        $out = CapabilityCoverage::summarise([['id' => 1, 'center_id' => null, 'role_id' => 100]], [100 => [$this->req(1, 'A', 3)]], [], []);

        $this->assertSame([], $out['by_center']);
        $this->assertNull($out['diagnostics']['people_without_center']);
    }

    public function test_top_gaps_rank_by_people_below_and_flag_a_missing_course(): void
    {
        $people = [];
        $levels = [];
        // Competency 1: 3 people below. Competency 2: 1 person below (worse). Competency 3: nobody below, one unmeasured.
        foreach ([1, 2, 3, 4] as $uid) {
            $people[] = ['id' => $uid, 'center_id' => null, 'role_id' => 100];
        }
        $levels[1] = [1 => 2.0, 2 => 1.0];
        $levels[2] = [1 => 2.0, 2 => 3.0];
        $levels[3] = [1 => 2.5, 2 => 3.0];
        $levels[4] = [1 => 4.0, 2 => 3.0];
        $requirements = [100 => [$this->req(1, 'Alpha', 3), $this->req(2, 'Beta', 3), $this->req(3, 'Gamma', 3)]];

        $top = CapabilityCoverage::summarise($people, $requirements, $levels, [], [2 => true])['top_gaps'];

        $this->assertSame(['Alpha', 'Beta'], array_column($top, 'name'));
        $this->assertSame(3, $top[0]['people_below']);
        $this->assertSame(1.0, $top[0]['worst_gap']);
        $this->assertFalse($top[0]['has_course']);
        $this->assertSame(1, $top[1]['people_below']);
        $this->assertSame(2.0, $top[1]['worst_gap']);
        $this->assertTrue($top[1]['has_course']);
        // Gamma has nobody below the bar, so it is not a gap at all.
        $this->assertNotContains('Gamma', array_column($top, 'name'));
    }

    public function test_an_empty_population_is_all_zeros_not_an_error(): void
    {
        $out = CapabilityCoverage::summarise([], [], []);

        $this->assertSame(0, $out['people']['in_scope']);
        $this->assertSame(0, $out['requirements']['total']);
        $this->assertSame([], $out['top_gaps']);
    }
}
