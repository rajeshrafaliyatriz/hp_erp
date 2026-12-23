<?php

namespace Tests\Feature\Performance;

use App\Http\Controllers\Api\Performance\PerformanceReviewController;
use Illuminate\Support\Facades\DB;

/**
 * Moving a review out of the self-review stage must not type the employee's rating for them (BE-C's "seen, not fixed", 23 Dec 2026).
 *
 * `advance()` has always taken an optional `rating`, and when the review LEAVES the self-review stage that rating was stored as the PERSON'S OWN `self_rating`. The route admits every
 * `manager` profile, so a reporting manager could advance an employee's review with a rating and the employee's "own" rating would be the manager's number: the falsification the
 * review controller's own comments name ("typing an employee's own words for them"). HR keys paper forms and keeps that key; nobody else has it. The product's own screens never send a
 * rating when they advance a review, so nothing they do changes.
 */
class AdvanceDoesNotWriteTheEmployeesRatingTest extends OwnReviewWorldTestCase
{
    private function advance(int $caller, int $reviewId, array $params): array
    {
        return $this->asPerson($caller, PerformanceReviewController::class, 'advance', 'POST', $params, ['id' => $reviewId]);
    }

    private function row(int $reviewId): object
    {
        return DB::table('s_performance_reviews')->where('id', $reviewId)->first();
    }

    public function test_a_manager_who_moves_a_review_on_with_a_rating_does_not_write_the_employees_own_rating(): void
    {
        $id = $this->review($this->asha, 'self_review', ['self_rating' => 3.0, 'manager_id' => $this->meera]);

        [$status] = $this->advance($this->meera, $id, ['rating' => 5]);

        $this->assertSame(200, $status, 'the review still moves on');
        $after = $this->row($id);
        $this->assertSame('manager_review', $after->stage);
        $this->assertEquals(3.0, $after->self_rating, 'the employee\'s own rating is what the employee wrote, not what the manager sent');
        $this->assertNotNull($after->self_submitted_at, 'and the self-review is stamped as submitted, as before');
    }

    public function test_a_department_head_is_held_to_the_same_rule(): void
    {
        $id = $this->review($this->asha, 'self_review', ['self_rating' => 2.0]);

        $this->advance($this->dhruv, $id, ['rating' => 5]);

        $this->assertEquals(2.0, $this->row($id)->self_rating);
    }

    public function test_hr_keeps_the_key_they_key_paper_forms(): void
    {
        $id = $this->review($this->asha, 'self_review', ['self_rating' => null, 'manager_id' => $this->meera]);

        [$status] = $this->advance($this->hema, $id, ['rating' => 4]);

        $this->assertSame(200, $status);
        $this->assertEquals(4.0, $this->row($id)->self_rating, 'HR typing the rating of a paper form is the one case that stays');
    }

    public function test_a_manager_still_writes_the_managers_rating_when_leaving_the_managers_stage(): void
    {
        $id = $this->review($this->asha, 'manager_review', ['manager_rating' => null, 'manager_id' => $this->meera]);

        $this->advance($this->meera, $id, ['rating' => 3.5]);

        $after = $this->row($id);
        $this->assertSame('calibration', $after->stage);
        $this->assertEquals(3.5, $after->manager_rating, 'what is the manager\'s to write is still written');
    }

    public function test_moving_a_review_on_without_a_rating_changes_nothing_else(): void
    {
        $id = $this->review($this->asha, 'self_review', ['self_rating' => 3.0]);

        $this->advance($this->meera, $id, []);

        $after = $this->row($id);
        $this->assertSame('manager_review', $after->stage);
        $this->assertEquals(3.0, $after->self_rating);
    }
}
