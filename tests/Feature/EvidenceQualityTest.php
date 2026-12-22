<?php

namespace Tests\Feature;

use App\Services\Competency\CommandCenterService;
use Tests\Support\BuildsCompetencyEngineWorld;
use Tests\TestCase;

/**
 * How the Dashboard splits its ratings into "self-reported" and "assessor-rated" (QF29, 5 Dec 2026; gap GAP1).
 *
 * The split used to look only at `source`. A rating the person entered about THEMSELVES through the HR rating panel is stored with source 'manual' and assessor = that same
 * person, so it was counted as assessor-rated: on live tenant 6 that is 14 of 80 ratings (the self-reported share read 11 where it is 25), on dev tenant 7 all 8 of 12.
 * A rating counts as self-reported when its source says so OR when the person who gave it is the person it is about.
 *
 * evidenceQuality() is private and reads one table, so it is called through reflection on an instance built without its constructor.
 */
class EvidenceQualityTest extends TestCase
{
    use BuildsCompetencyEngineWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildCompetencyEngineWorld();
    }

    /** @param list<int> $userIds */
    private function quality(array $userIds, int $tenant = self::TENANT): array
    {
        $service = (new \ReflectionClass(CommandCenterService::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod($service, 'evidenceQuality');

        return $method->invoke($service, $tenant, $userIds);
    }

    public function test_a_rating_whose_source_says_self_is_self_reported(): void
    {
        $items = $this->competency(1, 'Comp', [1, 1, 1]);
        $this->rate(self::PERSON_A, $items[0], 4, 'self', self::PERSON_A);
        $this->rate(self::PERSON_A, $items[1], 4, 'self_assessment', null);

        $q = $this->quality([self::PERSON_A]);

        $this->assertSame(2, $q['ratings']);
        $this->assertSame(2, $q['self_reported']);
        $this->assertSame(0, $q['assessor_rated']);
    }

    public function test_a_rating_a_person_entered_about_themselves_through_the_hr_panel_is_self_reported(): void
    {
        // Source 'manual' (the HR panel) with assessor = the rated person: the 14 live tenant-6 rows.
        $items = $this->competency(1, 'Comp', [1, 1]);
        $this->rate(self::PERSON_A, $items[0], 5, 'manual', self::PERSON_A);

        $q = $this->quality([self::PERSON_A]);

        $this->assertSame(1, $q['self_reported']);
        $this->assertSame(0, $q['assessor_rated']);
    }

    public function test_a_rating_somebody_else_gave_is_assessor_rated(): void
    {
        $items = $this->competency(1, 'Comp', [1, 1]);
        $this->rate(self::PERSON_A, $items[0], 3, 'manual', self::PERSON_B);   // person B rated person A

        $q = $this->quality([self::PERSON_A]);

        $this->assertSame(0, $q['self_reported']);
        $this->assertSame(1, $q['assessor_rated']);
    }

    public function test_a_system_or_quiz_rating_with_no_assessor_is_not_self_reported(): void
    {
        $items = $this->competency(1, 'Comp', [1, 1]);
        $this->rate(self::PERSON_A, $items[0], 3, 'assessment', null);

        $q = $this->quality([self::PERSON_A]);

        $this->assertSame(0, $q['self_reported']);
        $this->assertSame(1, $q['assessor_rated']);
    }

    public function test_the_two_halves_always_add_up_to_the_total(): void
    {
        $items = $this->competency(1, 'Comp', [1, 1, 1, 1, 1]);
        $this->rate(self::PERSON_A, $items[0], 4, 'self', self::PERSON_A);
        $this->rate(self::PERSON_A, $items[1], 4, 'manual', self::PERSON_A);
        $this->rate(self::PERSON_A, $items[2], 4, 'manual', self::PERSON_B);
        $this->rate(self::PERSON_A, $items[3], 4, 'assessment', null);
        $this->rate(self::PERSON_B, $items[4], 2, 'manual', self::PERSON_C);

        $q = $this->quality([self::PERSON_A, self::PERSON_B]);

        $this->assertSame(5, $q['ratings']);
        $this->assertSame(2, $q['self_reported']);
        $this->assertSame(3, $q['assessor_rated']);
        $this->assertSame($q['ratings'], $q['self_reported'] + $q['assessor_rated']);
    }

    public function test_only_the_people_asked_about_and_only_this_organisation_are_counted(): void
    {
        $items = $this->competency(1, 'Comp', [1, 1, 1]);
        $other = $this->competency(2, 'Other org comp', [1], self::OTHER_TENANT);
        $this->rate(self::PERSON_A, $items[0], 4, 'manual', self::PERSON_A);
        $this->rate(self::PERSON_B, $items[1], 4, 'manual', self::PERSON_B);                       // not asked about
        $this->rate(self::PERSON_A, $other[0], 4, 'manual', self::PERSON_A, '2026-12-01 10:00:00', self::OTHER_TENANT);

        $q = $this->quality([self::PERSON_A]);

        $this->assertSame(1, $q['ratings']);
        $this->assertSame(1, $q['self_reported']);
    }

    public function test_the_latest_rating_time_and_the_empty_case(): void
    {
        $items = $this->competency(1, 'Comp', [1, 1]);
        $this->rate(self::PERSON_A, $items[0], 4, 'manual', self::PERSON_B, '2026-10-14 13:16:47');
        $this->rate(self::PERSON_A, $items[1], 4, 'manual', self::PERSON_B, '2026-12-01 10:00:00');

        $this->assertStringStartsWith('2026-12-01 10:00:00', (string) $this->quality([self::PERSON_A])['last_rated_at']);
        $this->assertSame(['ratings' => 0, 'self_reported' => 0, 'assessor_rated' => 0, 'last_rated_at' => null], $this->quality([]));
    }
}
