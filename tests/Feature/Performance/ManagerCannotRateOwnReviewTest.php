<?php

namespace Tests\Feature\Performance;

use App\Http\Controllers\Api\Performance\PerformanceReviewController;
use Illuminate\Support\Facades\DB;

/**
 * Who may RATE a review: not the person it is about (cold review of 23 Dec 2026, the write side of "an unfinished review holds its ratings back from its subject").
 *
 * BE-A proved with a probe that a reporting manager or a department head can PUT `manager_rating`, `overall_rating`, `potential_rating` and `manager_comments` on their OWN review and get 200:
 * `reviewWritableFields()` gave the manager keys to everybody in PEOPLE_MANAGERS, the subject included. The same people can POST `advance` on their own review (the route admits every
 * `manager` profile and the method asks nobody), and advancing writes the manager's rating and completes the review. Both are closed here. HR keeps the keys (paper forms, every write logged),
 * and a manager still rates the people they manage.
 */
class ManagerCannotRateOwnReviewTest extends OwnReviewWorldTestCase
{
    private function row(int $reviewId): object
    {
        return DB::table('s_performance_reviews')->where('id', $reviewId)->first();
    }

    /** The department head's own review: somebody else (HR) is the manager named on it. */
    private function dhruvsOwnReview(string $stage = 'manager_review'): int
    {
        return $this->review($this->dhruv, $stage, ['manager_id' => $this->hema]);
    }

    private function update(int $caller, int $reviewId, array $params): array
    {
        return $this->asPerson($caller, PerformanceReviewController::class, 'update', 'PUT', $params, ['id' => $reviewId]);
    }

    public function test_a_department_head_cannot_write_the_managers_fields_of_their_own_review(): void
    {
        $id = $this->dhruvsOwnReview();
        $before = $this->row($id);

        [$status, $body] = $this->update($this->dhruv, $id, ['manager_rating' => 1.0, 'overall_rating' => 1.0, 'potential_rating' => 1.0, 'manager_comments' => 'I am excellent', 'status' => 'completed']);

        $this->assertSame(403, $status, 'every field sent is one they may not write');
        $this->assertEqualsCanonicalizing(['manager_rating', 'overall_rating', 'potential_rating', 'manager_comments', 'status'], $body['ignored'] ?? []);

        $after = $this->row($id);
        foreach (['manager_rating', 'overall_rating', 'overall_rating_label', 'potential_rating', 'manager_comments', 'status'] as $column) {
            $this->assertEquals($before->{$column}, $after->{$column}, "{$column} is as it was");
        }
    }

    public function test_a_reporting_manager_cannot_either(): void
    {
        $id = $this->review($this->meera, 'manager_review', ['manager_id' => $this->hema]);

        [$status] = $this->update($this->meera, $id, ['overall_rating' => 1.0]);

        $this->assertSame(403, $status);
        $this->assertEquals(4.37, $this->row($id)->overall_rating);
    }

    public function test_they_still_write_their_own_words_on_their_own_review(): void
    {
        $id = $this->dhruvsOwnReview('self_review');

        [$status] = $this->update($this->dhruv, $id, ['self_rating' => 4.0, 'self_comments' => 'My year in short.', 'manager_rating' => 1.0]);

        $this->assertSame(200, $status, 'what is theirs is saved');
        $after = $this->row($id);
        $this->assertEquals(4.0, $after->self_rating);
        $this->assertSame('My year in short.', $after->self_comments);
        $this->assertEquals(3.77, $after->manager_rating, 'and what is not theirs was dropped, not written');
    }

    public function test_a_manager_still_rates_the_people_they_manage(): void
    {
        $id = $this->review($this->asha, 'manager_review', ['manager_id' => $this->dhruv]);

        [$status] = $this->update($this->dhruv, $id, ['manager_rating' => 2.5, 'manager_comments' => 'Steady.']);

        $this->assertSame(200, $status);
        $this->assertEquals(2.5, $this->row($id)->manager_rating);
        $this->assertSame('Steady.', $this->row($id)->manager_comments);
    }

    public function test_a_manager_who_is_only_a_peoples_manager_by_role_still_rates_a_report(): void
    {
        $id = $this->review($this->asha, 'manager_review');
        // since 23 Dec 2026 a reporting manager or a department head reaches the people of their own team only: Asha is in Dhruv's team
        DB::table('tbluser')->where('id', $this->asha)->update(['reporting_manager_id' => $this->dhruv]);

        [$status] = $this->update($this->dhruv, $id, ['potential_rating' => 3.0]);

        $this->assertSame(200, $status, 'the rule is about the SUBJECT, not about the role');
        $this->assertEquals(3.0, $this->row($id)->potential_rating);
    }

    public function test_hr_keeps_the_keys_even_on_their_own_review(): void
    {
        $id = $this->review($this->hema, 'manager_review', ['manager_id' => $this->meera]);

        [$status] = $this->update($this->hema, $id, ['manager_rating' => 2.0]);

        $this->assertSame(200, $status);
        $this->assertEquals(2.0, $this->row($id)->manager_rating);
    }

    public function test_the_screen_is_told_whether_the_review_can_be_edited(): void
    {
        $own = $this->dhruvsOwnReview('self_review');
        [$status, $body] = $this->asPerson($this->dhruv, PerformanceReviewController::class, 'show', 'GET', [], ['id' => $own]);

        $this->assertSame(200, $status);
        $this->assertTrue($body['data']['can_edit'] ?? true, 'they may still write their own words, so the review is editable for them');
    }

    public function test_a_manager_cannot_advance_their_own_review(): void
    {
        $id = $this->dhruvsOwnReview();

        [$status, $body] = $this->asPerson($this->dhruv, PerformanceReviewController::class, 'advance', 'POST', ['stage' => 'completed', 'rating' => 5], ['id' => $id]);

        $this->assertSame(403, $status);
        $this->assertSame('You may not move your own review along.', $body['message'] ?? null);
        $after = $this->row($id);
        $this->assertSame('manager_review', $after->stage, 'the stage did not move');
        $this->assertEquals(3.77, $after->manager_rating, 'and no rating was written');
        $this->assertNull($after->finalized_at);
    }

    public function test_a_manager_still_advances_the_review_of_somebody_they_manage(): void
    {
        $id = $this->review($this->asha, 'manager_review', ['manager_id' => $this->dhruv]);

        [$status] = $this->asPerson($this->dhruv, PerformanceReviewController::class, 'advance', 'POST', ['rating' => 3.5], ['id' => $id]);

        $this->assertSame(200, $status);
        $after = $this->row($id);
        $this->assertSame('calibration', $after->stage);
        $this->assertEquals(3.5, $after->manager_rating);
    }

    public function test_hr_advances_a_managers_review_for_them(): void
    {
        $id = $this->dhruvsOwnReview();

        [$status] = $this->asPerson($this->hema, PerformanceReviewController::class, 'advance', 'POST', ['rating' => 3.0], ['id' => $id]);

        $this->assertSame(200, $status);
        $this->assertSame('calibration', $this->row($id)->stage);
    }

    public function test_hr_may_move_their_own_review_along(): void
    {
        $id = $this->review($this->hema, 'manager_review', ['manager_id' => $this->meera]);

        [$status] = $this->asPerson($this->hema, PerformanceReviewController::class, 'advance', 'POST', [], ['id' => $id]);

        $this->assertSame(200, $status, 'HR keeps the keys, as for update');
    }
}
