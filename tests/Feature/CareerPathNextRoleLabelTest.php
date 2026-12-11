<?php

namespace Tests\Feature;

use App\Support\Competency\CareerReadiness;
use Tests\TestCase;

/**
 * PL3 (7 Dec 2026): the readiness LABEL for the next step of a career path, and the admin's one-line summary of a path. Pure rules, no database - the controller test
 * (CareerPathNextRoleExplorerTest) proves the same words reach the explorer for a real person.
 *
 * The label is computed only from what the one engine measured; it carries no time and is not a promotion decision. Each threshold is pinned at its edge: "at least 80 percent
 * measured" is the line between Ready now and Close, "fewer than half measured" the line into Not enough information, "at most two not met" the line between Close and Still
 * developing. A requirement the engine could not judge (unmeasured, or no_target / unverified / stale once a switch is on) is NOT a shortfall and NOT a pass: it only lowers the
 * measured share.
 */
class CareerPathNextRoleLabelTest extends TestCase
{
    /** key(required, measured, unmet) */
    public function test_each_label_at_its_edges(): void
    {
        $key = fn (int $required, int $measured, int $unmet) => CareerReadiness::key($required, $measured, $unmet);

        // no requirements at all
        $this->assertSame('not_enough_information', $key(0, 0, 0));

        // ready: everything measured is met AND >= 80 percent of the requirements were measured
        $this->assertSame('ready', $key(5, 5, 0), '5 of 5 measured, none short');
        $this->assertSame('ready', $key(5, 4, 0), 'exactly 80 percent measured is enough');
        $this->assertSame('close', $key(10, 7, 0), '70 percent measured and none short is close, not ready');
        $this->assertSame('ready', $key(100, 80, 0), 'exactly 80 of 100');
        $this->assertSame('close', $key(100, 79, 0), '79 of 100 is one short of the line');

        // not enough information: fewer than half measured (exactly half is enough)
        $this->assertSame('not_enough_information', $key(10, 4, 0), '4 of 10 is under half');
        $this->assertSame('close', $key(10, 5, 0), 'exactly half measured, none short');
        $this->assertSame('not_enough_information', $key(5, 2, 0), '2 of 5 is under half');
        $this->assertSame('close', $key(5, 3, 0), '3 of 5');
        $this->assertSame('not_enough_information', $key(5, 2, 2), 'two short but under half measured: too little to say');

        // close: at most two not met; developing: three or more
        $this->assertSame('close', $key(5, 5, 1));
        $this->assertSame('close', $key(5, 5, 2), 'two not met is still close');
        $this->assertSame('developing', $key(5, 5, 3), 'three not met');
        $this->assertSame('developing', $key(8, 8, 8));
        $this->assertSame('close', $key(1, 1, 1), 'one requirement, short');
        $this->assertSame('ready', $key(1, 1, 0), 'one requirement, met');
    }

    public function test_the_four_words_and_the_note(): void
    {
        $this->assertSame(
            ['ready' => 'Ready now', 'close' => 'Close', 'developing' => 'Still developing', 'not_enough_information' => 'Not enough information'],
            CareerReadiness::LABELS
        );
        $this->assertStringNotContainsStringIgnoringCase('year', json_encode(CareerReadiness::LABELS), 'no time estimate in any label');
        $this->assertSame('This is a reading of the ratings on file. It is not a promotion decision.', CareerReadiness::NOTE);
    }

    public function test_r4_automatic_readiness_uses_weighted_met_share_and_mandatory_guard(): void
    {
        $rows = [];
        for ($id = 1; $id <= 5; $id++) {
            $rows[] = [
                'competency_id' => $id,
                'required_proficiency' => 3,
                'is_mandatory' => true,
                'measured_level' => $id === 5 ? 1.0 : 3.0,
                'state' => $id === 5 ? 'gap' : 'met',
            ];
        }
        $blocked = CareerReadiness::automatic($rows);
        $this->assertSame('not_ready', $blocked['key'], '80% is blocked by a mandatory requirement more than one level short');
        $this->assertSame(80.0, $blocked['score']);
        $this->assertTrue($blocked['mandatory_more_than_one_short']);

        $rows[4]['measured_level'] = 2.0;
        $ready = CareerReadiness::automatic($rows);
        $this->assertSame(['ready', 'Ready', 80.0], [$ready['key'], $ready['label'], $ready['score']]);
        $this->assertFalse($ready['mandatory_more_than_one_short']);

        $almost = CareerReadiness::automatic(array_map(
            fn (array $row, int $index): array => $index < 3 ? $row : array_merge($row, ['state' => 'gap', 'measured_level' => 1.0]),
            $rows,
            array_keys($rows)
        ));
        $this->assertSame(['almost_ready', 'Almost ready', 60.0], [$almost['key'], $almost['label'], $almost['score']]);

        $notReady = CareerReadiness::automatic(array_map(
            fn (array $row, int $index): array => $index < 2 ? $row : array_merge($row, ['state' => 'gap', 'measured_level' => 1.0]),
            $rows,
            array_keys($rows)
        ));
        $this->assertSame('not_ready', $notReady['key']);
        $this->assertSame(40.0, $notReady['score']);
    }

    public function test_next_role_counts_the_engine_rows_and_lists_what_is_not_met_worst_first(): void
    {
        $rows = [
            $this->row(1, 'Alpha', 3, 3.5, 'met'),
            $this->row(2, 'Bravo', 3, 2.0, 'gap', 1.0),
            $this->row(3, 'Charlie', 4, 1.0, 'gap', 3.0),
            $this->row(4, 'Delta', 3, null, 'unmeasured'),
            $this->row(5, 'Echo', 3, 3.2, 'unverified'),
            $this->row(6, 'Foxtrot', 0, 2.0, 'no_target'),
            $this->row(7, 'Golf', 3, 3.1, 'stale'),
        ];
        $out = CareerReadiness::nextRole(['jobrole' => 'Senior Developer', 'jobrole_id' => 1002, 'job_level' => 'L4'], $rows, 'career_path', 501);

        $this->assertSame(7, $out['requirement_count']);
        $this->assertSame(3, $out['measured_count'], 'met + gap only');
        $this->assertSame(1, $out['met_count']);
        $this->assertSame(2, $out['unmet_count']);
        $this->assertSame('not_enough_information', $out['readiness'], '3 of 7 measured is under half');
        $this->assertSame('little_measured', $out['reason']);
        $this->assertSame(
            ['Charlie', 'Bravo', 'Golf', 'Echo', 'Foxtrot', 'Delta'],
            array_column($out['not_met'], 'competency_name'),
            'biggest shortfall first, then stale, unverified, no target, then unrated'
        );
        $this->assertNull($out['not_met'][4]['required_level'], 'a requirement with no level says null, not 0');
        $this->assertSame(['career_path', 501], [$out['source'], $out['career_path_id']]);
    }

    public function test_the_reason_for_not_enough_information(): void
    {
        $unknownRole = CareerReadiness::nextRole(['jobrole' => 'Backend Developer', 'jobrole_id' => null], [], 'related', null);
        $this->assertSame(['not_enough_information', 'no_role'], [$unknownRole['readiness'], $unknownRole['reason']]);
        $this->assertStringContainsString('not in the job role list', $unknownRole['sentence']);

        $noRequirements = CareerReadiness::nextRole(['jobrole' => 'Lead', 'jobrole_id' => 1003], [], 'career_path', 501);
        $this->assertSame(['not_enough_information', 'no_requirements', 0], [$noRequirements['readiness'], $noRequirements['reason'], $noRequirements['requirement_count']]);
        $this->assertSame('Lead has no requirements yet, so there is nothing to measure against.', $noRequirements['sentence']);
    }

    public function test_the_sentences_agree_in_number(): void
    {
        $this->assertSame('Every requirement measured for Lead is met, and 5 of 5 requirements have a reading.', CareerReadiness::sentence('ready', 'Lead', 5, 5, 0, null));
        $this->assertSame('1 of 5 requirements for Lead is not met yet.', CareerReadiness::sentence('close', 'Lead', 5, 5, 1, null));
        $this->assertSame('2 of 5 requirements for Lead are not met yet.', CareerReadiness::sentence('close', 'Lead', 5, 5, 2, null));
        $this->assertSame('3 of 5 requirements for Lead are not met yet.', CareerReadiness::sentence('developing', 'Lead', 5, 5, 3, null));
        $this->assertSame('Nothing measured for Lead is short, but only 3 of 5 requirements have a reading.', CareerReadiness::sentence('close', 'Lead', 5, 3, 0, null));
        $this->assertSame('Only 1 of 4 requirements for Lead has a reading, which is not enough to say.', CareerReadiness::sentence('not_enough_information', 'Lead', 4, 1, 0, 'little_measured'));
    }

    public function test_a_paths_summary_sentence(): void
    {
        $this->assertSame(['steps' => 4, 'with_requirements' => 1, 'without_requirements' => 3, 'sentence' => '3 of 4 steps have no requirements, so readiness cannot be measured for them.'], CareerReadiness::summary([0, 5, 0, 0]));
        $this->assertSame('1 of 4 steps has no requirements, so readiness cannot be measured for it.', CareerReadiness::summary([2, 5, 0, 1])['sentence']);
        $this->assertSame('All 3 steps have requirements.', CareerReadiness::summary([2, 5, 1])['sentence']);
        $this->assertSame('The only step has no requirements, so readiness cannot be measured for it.', CareerReadiness::summary([0])['sentence']);
        $this->assertSame('This path has no steps yet.', CareerReadiness::summary([])['sentence']);
        $this->assertSame(0, CareerReadiness::summary([])['steps']);
    }

    /** @return array<string, mixed> one engine row */
    private function row(int $id, string $name, int $required, ?float $level, string $state, ?float $gap = null): array
    {
        return [
            'competency_id' => $id, 'competency_name' => $name, 'competency_code' => 'C' . $id, 'required_proficiency' => $required, 'is_mandatory' => true,
            'measured_level' => $level, 'state' => $state, 'gap' => $gap, 'coverage' => 1.0,
        ];
    }
}
