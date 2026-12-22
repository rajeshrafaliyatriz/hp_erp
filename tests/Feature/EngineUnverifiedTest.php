<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Tests\Support\BuildsEngineSwitchWorld;
use Tests\TestCase;

/**
 * FO1b - "a rating a person gives THEMSELVES is input, not proof", behind the switch self_rating_is_unverified (GAP1, decision DEC18). Through the REAL gap trait.
 *
 * A rating is the person's own when its source says so (self, self_assessment) OR the person who gave it is the person it is about (the HR rating panel stores source `manual` with
 * assessor = the person: 10 such rows on tenant 6). A quiz result (source lms_quiz) is a test and stays verified even though the quiz stores the learner as `assessor_id`
 * (4 live tenant-6 rows). A competency is "unverified" only when EVERY rating behind its level is the person's own; one assessor's rating among them makes it verified.
 *
 * With the switch on, `met` is reserved for readings someone else made: a self-rated reading that would pass is unverified. DEC23 (the owner, 5 Dec evening): "a self-rating can
 * raise a flag but can never clear a requirement" - so a self-rated SHORTFALL stays a gap (EngineSelfRatedShortfallTest pins that; Track F had built it as unverified too).
 */
class EngineUnverifiedTest extends TestCase
{
    use BuildsEngineSwitchWorld;

    private const A = self::PERSON_A;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEngineSwitchWorld();
        Carbon::setTestNow('2026-12-05 12:00:00');

        // every requirement needs 3
        [$i] = $this->requirement(1, 'Self only', 3);
        $this->rate(self::A, $i, 4, 'self', self::A);
        [$i] = $this->requirement(2, 'HR panel about self', 3);
        $this->rate(self::A, $i, 4, 'manual', self::A);
        [$i] = $this->requirement(3, 'Verified by an assessor', 3);
        $this->rate(self::A, $i, 4, 'manual', 999);
        [$self, $assessed] = $this->requirement(4, 'Mixed', 3, [1, 1]);
        $this->rate(self::A, $self, 4, 'self', self::A);
        $this->rate(self::A, $assessed, 4, 'manual', 999);
        [$i] = $this->requirement(5, 'Quiz', 3);
        $this->rate(self::A, $i, 4, 'lms_quiz', self::A);
        [$i] = $this->requirement(6, 'Self below target', 3);
        $this->rate(self::A, $i, 2, 'self', self::A);
        [$i] = $this->requirement(7, 'Bulk script', 3);
        $this->rate(self::A, $i, 4, 'self_assessment', self::A);
        $this->requirement(8, 'Nothing rated', 3);
        // an assessor rated an item that carries no weight: it adds nothing to the level, so it cannot make the level "verified"
        [$weighted, $weightless] = $this->requirement(9, 'Assessor rated only a zero-weight item', 3, [1, 0]);
        $this->rate(self::A, $weighted, 4, 'self', self::A);
        $this->rate(self::A, $weightless, 4, 'manual', 999);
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

    public function test_switch_off_a_self_rating_is_proof_exactly_as_today(): void
    {
        $gap = $this->realEngine()->gap(self::TENANT, self::A, self::ROLE);

        $this->assertSame([1 => 'met', 2 => 'met', 3 => 'met', 4 => 'met', 5 => 'met', 6 => 'gap', 7 => 'met', 8 => 'unmeasured', 9 => 'met'], $this->states($gap));
        $this->assertSame(['competencies', 'mandatory_below_required', 'coverage'], array_keys($gap));
    }

    public function test_switch_on_only_ratings_the_person_gave_themselves_make_a_competency_unverified(): void
    {
        $this->setSwitch('self_rating_is_unverified', true);

        $gap = $this->realEngine()->gap(self::TENANT, self::A, self::ROLE);
        $rows = $this->byCompetency($gap);

        $this->assertSame(
            [1 => 'unverified', 2 => 'unverified', 3 => 'met', 4 => 'met', 5 => 'met', 6 => 'gap', 7 => 'unverified', 8 => 'unmeasured', 9 => 'unverified'],
            $this->states($gap),
            'self / HR-panel-about-self / bulk script that would pass = unverified; an assessor, a mix with an assessor and a quiz stay verified; an assessor on a zero-weight item does not help; nothing rated stays unmeasured; a self-rated shortfall stays a gap (DEC23)'
        );

        // the fact is reported on every row, whatever the headline state is
        $this->assertTrue($rows[1]['self_rated_only']);
        $this->assertTrue($rows[6]['self_rated_only']);
        $this->assertFalse($rows[3]['self_rated_only']);
        $this->assertFalse($rows[4]['self_rated_only']);
        $this->assertFalse($rows[5]['self_rated_only'], 'a quiz is a test, not the person rating themselves');
        $this->assertFalse($rows[8]['self_rated_only']);

        // DEC23: a self-rated shortfall stays a gap, with its gap number (a self-rating can raise a flag); the self-rated fact is still reported on the row
        $this->assertEqualsWithDelta(1.0, $rows[6]['gap'], 0.0001);
        $this->assertEqualsWithDelta(2.0, $rows[6]['measured_level'], 0.0001);
        $this->assertSame(3, $rows[6]['required_proficiency']);

        $this->assertTrue($rows[9]['self_rated_only'], 'the level rests on the weighted item, and that one is a self-rating');
        $this->assertSame(4, $gap['coverage']['competencies_unverified'], 'rows 1, 2, 7 and 9: the self-rated readings that would pass');
        $this->assertSame(1, $gap['coverage']['competencies_unmeasured']);
        $this->assertSame(['no_target_is_not_met' => false, 'self_rating_is_unverified' => true, 'stale_after_days' => 0], $gap['engine']);

        // the SECOND number is a safety list and says what it always said: the self-rated item below the bar is still listed
        $this->assertSame([6], array_column($gap['mandatory_below_required'], 'competency_id'));
    }

    public function test_it_is_decided_per_person_and_per_organisation(): void
    {
        $this->setSwitch('self_rating_is_unverified', true);
        [$i] = $this->requirement(20, 'Rated by B themselves and by a manager for C', 3);
        $this->rate(self::PERSON_B, $i, 4, 'self', self::PERSON_B);
        $this->rate(self::PERSON_C, $i, 4, 'manual', 999);

        $b = $this->byCompetency($this->realEngine()->gap(self::TENANT, self::PERSON_B, self::ROLE));
        $c = $this->byCompetency($this->realEngine()->gap(self::TENANT, self::PERSON_C, self::ROLE));
        $this->assertSame('unverified', $b[20]['state']);
        $this->assertSame('met', $c[20]['state']);

        // the same self-rating in another organisation, which never switched it on, is proof as it always was - and the answer there has no new key
        [$otherItem] = $this->competency(31, 'Other organisation', [1], self::OTHER_TENANT);
        $this->needsLevel(31, 3, true, self::ROLE, self::OTHER_TENANT);
        $this->rate(self::A, $otherItem, 4, 'self', self::A, '2026-12-01 10:00:00', self::OTHER_TENANT);
        $other = $this->realEngine()->gap(self::OTHER_TENANT, self::A, self::ROLE);
        $this->assertSame('met', $this->byCompetency($other)[31]['state']);
        $this->assertSame(['competencies', 'mandatory_below_required', 'coverage'], array_keys($other));
    }
}
