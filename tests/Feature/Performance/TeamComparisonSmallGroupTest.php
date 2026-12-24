<?php

namespace Tests\Feature\Performance;

use App\Http\Controllers\Api\Performance\PerformanceOverviewController;
use Illuminate\Support\Facades\DB;

/**
 * "Team comparison" of a group of fewer than three rated people is not an average (cold review, 23 Dec 2026).
 *
 * `/performance/team-comparison?department_id=` answered any Employee with the average, the share of top and low performers and the band distribution of the department. For a department
 * with one rated person that is that person's rating, as "the average", "100% low performers" and a count in one band. Anybody who may read the people of the organisation (HR,
 * executives, auditors) is told as before; everybody else is told how many reviews are rated, and that a group this small has no average to show.
 */
class TeamComparisonSmallGroupTest extends OwnReviewWorldTestCase
{
    private int $cycleId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cycleId = $this->cycle('FY26');
    }

    /** A rated review of a person in a department of this cycle (or another one). */
    private function rated(int $userId, float $rating, int $department = 12, ?int $cycleId = null, int $tenant = self::ORG): int
    {
        return $this->review($userId, 'completed', [
            'sub_institute_id' => $tenant, 'cycle_id' => $cycleId ?? $this->cycleId, 'department_id' => $department, 'overall_rating' => $rating,
        ]);
    }

    private function compare(int $caller, array $query = ['department_id' => 12]): array
    {
        [$status, $body] = $this->asPerson($caller, PerformanceOverviewController::class, 'teamComparison', 'GET', $query);
        $this->assertSame(200, $status);

        return $body['data'];
    }

    /** @param array<string, mixed> $data */
    private function assertNothingToShow(array $data, int $rated): void
    {
        $this->assertNull($data['average_rating']);
        $this->assertNull($data['average_label']);
        $this->assertSame($rated, $data['rated_count'], 'how many reviews are rated is still told');
        $this->assertSame(0, $data['top_performers']);
        $this->assertSame(0, $data['low_performers'], 'a count, as the screen reads it: nobody is named as the lowest');
        $this->assertSame(0, $data['top_performer_pct']);
        $this->assertSame(0, $data['low_performer_pct']);
        $this->assertSame([0, 0, 0, 0, 0], array_column($data['distribution'], 'count'), 'no band holds a person');
        $this->assertSame([5, 4, 3, 2, 1], array_column($data['distribution'], 'band'), 'the bands themselves stay, so the panel draws as before');
    }

    public function test_a_department_with_one_rated_person_has_no_average_for_an_employee(): void
    {
        $this->rated($this->ravi, 1.2);

        $data = $this->compare($this->asha);

        $this->assertNothingToShow($data, 1);
        $this->assertSame(1, $data['total_reviews']);
        $this->assertSame('Legal', $data['department']);
        $this->assertStringNotContainsString('1.2', (string) json_encode($data), 'that person\'s rating is nowhere in the answer');
    }

    public function test_a_department_with_two_rated_people_has_no_average_either(): void
    {
        $this->rated($this->ravi, 1.2);
        $this->rated($this->hema, 4.8);

        $this->assertNothingToShow($this->compare($this->asha), 2);
    }

    public function test_three_rated_people_are_a_group(): void
    {
        $this->rated($this->ravi, 1.2);
        $this->rated($this->hema, 3.0);
        $this->rated($this->meera, 4.2);

        $data = $this->compare($this->asha);

        $this->assertEquals(2.8, $data['average_rating']);
        $this->assertSame(3, $data['rated_count']);
        $this->assertSame(1, $data['top_performers']);
        $this->assertSame(1, $data['low_performers']);
        $this->assertSame(33, $data['top_performer_pct']);
    }

    public function test_one_person_rated_in_three_cycles_is_still_one_person(): void
    {
        foreach (['FY24', 'FY25', 'FY26b'] as $name) {
            $this->rated($this->ravi, 1.2, 12, $this->cycle($name));
        }

        $data = $this->compare($this->asha);

        $this->assertNothingToShow($data, 3);
    }

    public function test_hr_executives_and_auditors_still_read_the_figures_of_a_small_group(): void
    {
        $this->rated($this->ravi, 1.2);

        foreach ([$this->hema, $this->arun] as $caller) {
            $data = $this->compare($caller);

            $this->assertEquals(1.2, $data['average_rating'], 'caller ' . $caller);
            $this->assertSame(1, $data['low_performers']);
            $this->assertSame(100, $data['low_performer_pct']);
            $this->assertSame(1, collect($data['distribution'])->sum('count'));
        }
    }

    public function test_a_manager_who_is_not_hr_is_held_to_the_same_minimum(): void
    {
        $this->rated($this->ravi, 1.2);
        DB::table('tbluser')->where('id', $this->ravi)->update(['reporting_manager_id' => $this->dhruv]);   // Meera is named as the manager of the review; Ravi is in Dhruv's team (23 Dec 2026)

        $this->assertNothingToShow($this->compare($this->meera), 1);
        $this->assertNothingToShow($this->compare($this->dhruv), 1);
    }

    public function test_the_people_of_another_organisation_are_not_counted_towards_the_minimum(): void
    {
        $this->rated($this->ravi, 1.2);
        $this->rated($this->olga, 4.0, 12, $this->cycle('Other', self::OTHER_ORG), self::OTHER_ORG);
        $this->rated($this->olga, 4.1, 12, $this->cycle('Other 2', self::OTHER_ORG), self::OTHER_ORG);

        $this->assertNothingToShow($this->compare($this->asha), 1);
    }

    public function test_a_cycle_can_still_be_chosen_and_a_department_is_still_required(): void
    {
        $this->rated($this->ravi, 1.2);
        $this->rated($this->hema, 3.0);
        $this->rated($this->meera, 4.2);
        $this->rated($this->dhruv, 2.0, 12, $this->cycle('FY27'));

        $this->assertEquals(2.8, $this->compare($this->asha, ['department_id' => 12, 'cycle_id' => $this->cycleId])['average_rating']);
        $this->assertNull($this->compare($this->asha, ['department_id' => 12, 'cycle_id' => DB::table('s_performance_cycles')->where('name', 'FY27')->value('id')])['average_rating']);

        [$status, $body] = $this->asPerson($this->asha, PerformanceOverviewController::class, 'teamComparison');
        $this->assertSame(400, $status);
        $this->assertSame('department_id is required', $body['message']);
    }
}
