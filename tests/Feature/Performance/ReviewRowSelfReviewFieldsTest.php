<?php

namespace Tests\Feature\Performance;

use App\Http\Controllers\Api\Performance\PerformanceReviewController;
use App\Models\auth\tbluserModel;
use Illuminate\Support\Facades\DB;

/**
 * Two new things on the rows of the review list and of the review sidebar, for the Employee's self-review screen (BE-C, C2 of SELF-REVIEW-AND-AUDIT-CONTRACT, 23 Dec 2026):
 *
 *   `rating_scale`     the points the review's cycle is rated on (a whole number from 3 to 10; 5 when the cycle has none that is a scale), looked up for the whole page in ONE query;
 *   `can_self_review`  true when the caller is the person the review is about AND it is at the self-review stage.
 *
 * Every key the row already had stays, in the same place, and nothing else is added. The board, the answer of an update and the answer of an advance need not carry them.
 */
class ReviewRowSelfReviewFieldsTest extends OwnReviewWorldTestCase
{
    /** The keys of a review row today (PerformanceReviewController::presentRow), in order. */
    private const ROW_KEYS = [
        'id', 'employee', 'department_id', 'department', 'jobrole', 'manager_id', 'manager', 'manager_initials', 'cycle_id', 'cycle', 'cycle_type', 'cycle_type_label', 'stage', 'stage_label',
        'status', 'status_label', 'self_rating', 'manager_rating', 'calibrated_rating', 'overall_rating', 'overall_rating_label', 'potential_rating', 'potential_rating_label', 'is_draft',
        'self_comments', 'manager_comments', 'due_date', 'due_label', 'is_overdue', 'self_submitted_label', 'manager_submitted_label', 'calibrated_label', 'finalized_label',
        'last_reminder_label', 'updated_at', 'updated_label', 'updated_by_id', 'updated_by', 'updated_by_initials',
    ];

    private const NEW_KEYS = ['rating_scale', 'can_self_review'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
    }

    /** A review of a person at a stage, on a cycle rated on `$points` (stored as is: a number that is not a scale is how a hand-edited row would look). */
    private function reviewOn(int $userId, string $stage, int $points, array $over = []): int
    {
        $cycle = $this->cycle('Scale ' . $points . ' ' . $userId . ' ' . $stage);
        DB::table('s_performance_cycles')->where('id', $cycle)->update(['rating_scale_max' => $points]);

        return $this->review($userId, $stage, ['cycle_id' => $cycle] + $over);
    }

    /** @return array<int, array<string, mixed>> the rows of the list as a person reads it, by review id */
    private function listAs(int $caller, array $query = []): array
    {
        [$status, $body] = $this->asPerson($caller, PerformanceReviewController::class, 'index', 'GET', $query);
        $this->assertSame(200, $status);

        return collect($body['data'])->keyBy('id')->all();
    }

    /** @return array<string, mixed> */
    private function showAs(int $caller, int $reviewId): array
    {
        [$status, $body] = $this->asPerson($caller, PerformanceReviewController::class, 'show', 'GET', [], ['id' => $reviewId]);
        $this->assertSame(200, $status);

        return $body['data'];
    }

    // ── the list ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_each_row_of_the_list_carries_the_points_of_its_own_cycle(): void
    {
        $seven = $this->reviewOn($this->asha, 'self_review', 7);
        $ten = $this->reviewOn($this->asha, 'manager_review', 10);
        $three = $this->reviewOn($this->asha, 'completed', 3);

        $rows = $this->listAs($this->asha);

        $this->assertSame(7, $rows[$seven]['rating_scale']);
        $this->assertSame(10, $rows[$ten]['rating_scale']);
        $this->assertSame(3, $rows[$three]['rating_scale']);
    }

    public function test_a_cycle_that_has_no_scale_is_rated_on_five_points(): void
    {
        $tooLow = $this->reviewOn($this->asha, 'self_review', 2);
        $tooHigh = $this->reviewOn($this->asha, 'manager_review', 12);
        $zero = $this->reviewOn($this->asha, 'calibration', 0);
        $default = $this->review($this->asha, 'final_review');
        $noSuchCycle = $this->review($this->asha, 'completed', ['cycle_id' => 9999]);
        $noCycleId = $this->review($this->asha, 'completed', ['cycle_id' => 0]);

        $rows = $this->listAs($this->asha);

        foreach ([$tooLow, $tooHigh, $zero, $default, $noSuchCycle, $noCycleId] as $id) {
            $this->assertSame(5, $rows[$id]['rating_scale'], 'review ' . $id);
        }
    }

    public function test_the_self_review_may_be_written_only_on_the_row_that_is_at_the_self_review_stage(): void
    {
        $open = $this->review($this->asha, 'self_review');
        $others = [];
        foreach (['manager_review', 'calibration', 'final_review', 'completed'] as $stage) {
            $others[$stage] = $this->review($this->asha, $stage);
        }

        $rows = $this->listAs($this->asha);

        $this->assertTrue($rows[$open]['can_self_review']);
        foreach ($others as $stage => $id) {
            $this->assertFalse($rows[$id]['can_self_review'], 'the review at stage ' . $stage);
        }
    }

    public function test_the_two_new_keys_have_the_types_the_screen_reads(): void
    {
        $this->review($this->asha, 'self_review');

        $row = array_values($this->listAs($this->asha))[0];

        $this->assertIsInt($row['rating_scale']);
        $this->assertIsBool($row['can_self_review']);
    }

    public function test_hr_reads_the_whole_list_and_is_offered_only_their_own_self_review(): void
    {
        $ashas = $this->review($this->asha, 'self_review');
        $ravis = $this->review($this->ravi, 'self_review');
        $hemas = $this->review($this->hema, 'self_review', ['manager_id' => $this->meera]);
        $hemasLater = $this->review($this->hema, 'manager_review', ['manager_id' => $this->meera]);

        $rows = $this->listAs($this->hema);

        $this->assertFalse($rows[$ashas]['can_self_review'], 'HR may key the paper form of somebody else, but it is not HR\'s own self-review');
        $this->assertFalse($rows[$ravis]['can_self_review']);
        $this->assertTrue($rows[$hemas]['can_self_review'], 'their own, at the self-review stage');
        $this->assertFalse($rows[$hemasLater]['can_self_review'], 'the stage has passed, whatever keys HR keeps');
    }

    public function test_a_people_manager_and_an_auditor_are_offered_their_own_self_review_too(): void
    {
        $own = [];
        foreach (['meera', 'dhruv', 'arun'] as $who) {
            $own[$who] = $this->review($this->{$who}, 'self_review', ['manager_id' => $this->hema]);
        }
        $ashas = $this->review($this->asha, 'self_review');
        DB::table('tbluser')->where('id', $this->asha)->update(['reporting_manager_id' => $this->dhruv]);   // Asha is in Dhruv's team (23 Dec 2026): they may open her review

        foreach ($own as $who => $id) {
            $this->assertTrue($this->showAs($this->{$who}, $id)['can_self_review'], $who . ' opens their own review');
            $this->assertFalse($this->showAs($this->{$who}, $ashas)['can_self_review'], $who . ' opens the review of somebody else');
        }
    }

    public function test_a_colleague_learns_nothing_and_the_list_of_an_employee_is_their_own(): void
    {
        $ashas = $this->review($this->asha, 'self_review');
        $ravis = $this->review($this->ravi, 'self_review');

        [$status, $body] = $this->asPerson($this->ravi, PerformanceReviewController::class, 'show', 'GET', [], ['id' => $ashas]);
        $this->assertSame(403, $status);
        $this->assertArrayNotHasKey('data', $body);

        $rows = $this->listAs($this->ravi);
        $this->assertSame([$ravis], array_keys($rows));
        $this->assertTrue($rows[$ravis]['can_self_review']);
    }

    public function test_the_list_looks_the_points_up_once_not_once_per_row(): void
    {
        foreach ([3, 4, 6, 8, 9, 10] as $points) {
            $this->reviewOn($this->asha, 'manager_review', $points);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $rows = $this->listAs($this->asha);
        $lookups = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'rating_scale_max'));
        DB::disableQueryLog();

        $this->assertCount(6, $rows);
        $this->assertCount(1, $lookups, 'one query for the points of every cycle on the page');
        $this->assertEqualsCanonicalizing([3, 4, 6, 8, 9, 10], array_column($rows, 'rating_scale'));
    }

    // ── the sidebar ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_sidebar_carries_the_same_two_keys(): void
    {
        $open = $this->reviewOn($this->asha, 'self_review', 8);
        $later = $this->reviewOn($this->asha, 'manager_review', 6);

        $first = $this->showAs($this->asha, $open);
        $second = $this->showAs($this->asha, $later);

        $this->assertSame([8, true], [$first['rating_scale'], $first['can_self_review']]);
        $this->assertSame([6, false], [$second['rating_scale'], $second['can_self_review']]);
    }

    public function test_the_manager_reading_the_sidebar_of_a_report_gets_the_scale_and_no_offer(): void
    {
        $id = $this->reviewOn($this->asha, 'self_review', 9);

        $data = $this->showAs($this->meera, $id);

        $this->assertSame(9, $data['rating_scale']);
        $this->assertFalse($data['can_self_review']);
    }

    // ── nothing else changed ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_key_the_row_had_is_still_there_and_exactly_two_are_new(): void
    {
        $id = $this->review($this->asha, 'self_review');

        $row = $this->listAs($this->asha)[$id];
        $sidebar = $this->showAs($this->asha, $id);

        foreach (['the list' => $row, 'the sidebar' => $sidebar] as $where => $present) {
            $this->assertSame([], array_values(array_diff(self::ROW_KEYS, array_keys($present))), 'a key of ' . $where . ' is gone');
            $extra = array_values(array_diff(array_keys($present), self::ROW_KEYS));
            $expected = $where === 'the list' ? self::NEW_KEYS : array_merge(self::NEW_KEYS, ['steps', 'counts', 'review_history']);
            $this->assertEqualsCanonicalizing($expected, $extra, 'the keys ' . $where . ' adds to the row');
        }
        $this->assertSame(array_merge(self::ROW_KEYS, self::NEW_KEYS), array_keys($row), 'the old keys keep their place and the two new ones come last');
    }

    public function test_the_values_a_review_holds_back_are_still_held_back_and_the_new_keys_say_nothing_about_them(): void
    {
        $id = $this->review($this->asha, 'calibration');

        $mine = $this->listAs($this->asha)[$id];
        $this->assertNull($mine['overall_rating']);
        $this->assertSame(5, $mine['rating_scale']);
        $this->assertNothingHeldBackIn($this->showAs($this->asha, $id), 'the sidebar of her own review');

        $this->assertEquals(4.37, $this->listAs($this->hema)[$id]['overall_rating'], 'HR still reads the real rating');
    }

    // ── through the real route ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_real_routes_carry_the_two_keys(): void
    {
        $id = $this->reviewOn($this->asha, 'self_review', 7);
        $headers = ['Authorization' => 'Bearer ' . tbluserModel::findOrFail($this->asha)->createToken('test')->plainTextToken, 'Accept' => 'application/json'];

        $this->withHeaders($headers)->getJson('/api/performance/reviews')
            ->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.rating_scale', 7)
            ->assertJsonPath('data.0.can_self_review', true);

        $this->withHeaders($headers)->getJson('/api/performance/reviews/' . $id)
            ->assertOk()
            ->assertJsonPath('data.rating_scale', 7)
            ->assertJsonPath('data.can_self_review', true);
    }
}
