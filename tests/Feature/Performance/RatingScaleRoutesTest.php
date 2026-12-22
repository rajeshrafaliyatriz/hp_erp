<?php

namespace Tests\Feature\Performance;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsPerformanceRatingWorld;
use Tests\TestCase;

/**
 * A review cycle is rated on its OWN scale of 3 to 10 points, through the real `/api/performance/...` routes (22 Dec 2026, Track 9B of Master Setup).
 *
 * Before this the cycle's `rating_scale_max` was stored and shown and read by nothing that mattered: a rating was accepted up to 10 on every cycle and worded by five fixed words on a
 * 5-point scale. Now a rating is held to its cycle's scale (a plain sentence when it is outside), the words follow the scale, a cycle made without choosing gets the organisation's
 * default (Master Setup > Performance rating scale), and a cycle on the default 5 points behaves exactly as before.
 *
 * Real tokens, real middleware, the real migration of the Performance tables and of the policy table, in-memory sqlite. The organisation is 6; its HR manager and its reporting manager
 * write, its employee reads.
 */
class RatingScaleRoutesTest extends TestCase
{
    use BuildsPerformanceRatingWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPerformanceRatingWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownPerformanceRatingWorld();
        parent::tearDown();
    }

    /** The message of a refused rating, by field. @return array<string, string> */
    private function refusedMessages(\Illuminate\Testing\TestResponse $response): array
    {
        $response->assertStatus(422);

        return array_map(static fn (array $messages): string => $messages[0], $response->json('errors'));
    }

    // ── a new cycle ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_cycle_made_without_a_scale_is_rated_on_five_points_until_the_organisation_says_otherwise(): void
    {
        $response = $this->perf('POST', '/cycles', $this->perfHr, ['name' => 'FY27']);

        $response->assertStatus(201);
        $this->assertSame(5, $response->json('data.rating_scale_max'));
        $this->assertSame(5, (int) DB::table('s_performance_cycles')->where('name', 'FY27')->value('rating_scale_max'));
    }

    public function test_a_cycle_made_without_a_scale_gets_the_organisations_default(): void
    {
        $this->perfSaveDefaultPoints(7);

        $absent = $this->perf('POST', '/cycles', $this->perfHr, ['name' => 'FY27 absent']);
        $empty = $this->perf('POST', '/cycles', $this->perfHr, ['name' => 'FY27 empty', 'rating_scale_max' => null]);

        $this->assertSame(7, $absent->json('data.rating_scale_max'));
        $this->assertSame(7, $empty->json('data.rating_scale_max'), 'an empty box is "not chosen"');
        $this->assertSame([7, 7], array_map('intval', DB::table('s_performance_cycles')->whereIn('name', ['FY27 absent', 'FY27 empty'])->orderBy('id')->pluck('rating_scale_max')->all()));
    }

    public function test_a_cycle_that_chooses_its_own_scale_keeps_it_whatever_the_default(): void
    {
        $this->perfSaveDefaultPoints(7);

        $chosen = $this->perf('POST', '/cycles', $this->perfHr, ['name' => 'FY27 ten', 'rating_scale_max' => 10]);
        $five = $this->perf('POST', '/cycles', $this->perfHr, ['name' => 'FY27 five', 'rating_scale_max' => 5]);

        $this->assertSame(10, $chosen->json('data.rating_scale_max'));
        $this->assertSame(5, $five->json('data.rating_scale_max'), 'choosing 5 is a choice, not "default"');
    }

    public function test_the_default_never_moves_a_cycle_that_already_exists(): void
    {
        $five = $this->perfCycle(5);
        $this->perfSaveDefaultPoints(9);

        $this->assertSame(5, $this->perf('GET', '/cycles/' . $five, $this->perfHr)->json('data.rating_scale_max'));
        $this->assertSame(5, (int) DB::table('s_performance_cycles')->where('id', $five)->value('rating_scale_max'));
    }

    public function test_another_organisations_default_is_never_used(): void
    {
        $this->perfSaveDefaultPoints(10, self::PERF_OTHER_ORG);

        $this->assertSame(5, $this->perf('POST', '/cycles', $this->perfHr, ['name' => 'FY27'])->json('data.rating_scale_max'));
    }

    public function test_a_scale_a_cycle_chooses_is_still_3_to_10(): void
    {
        foreach ([2, 11, 'many', 7.5] as $bad) {
            $this->perf('POST', '/cycles', $this->perfHr, ['name' => 'FY27', 'rating_scale_max' => $bad])->assertStatus(422);
        }
        $this->assertSame(0, DB::table('s_performance_cycles')->count());

        $this->perf('POST', '/cycles', $this->perfHr, ['name' => 'FY27 three', 'rating_scale_max' => 3])->assertStatus(201);
    }

    public function test_the_cycle_form_is_given_the_default_to_start_from_and_nothing_else_changes_in_what_it_is_given(): void
    {
        $before = $this->perf('GET', '/filters', $this->perfHr);
        $before->assertOk();
        $this->assertSame(5, $before->json('data.default_rating_scale_max'));

        $this->perfSaveDefaultPoints(8);
        $after = $this->perf('GET', '/filters', $this->perfHr);
        $this->assertSame(8, $after->json('data.default_rating_scale_max'));

        $this->assertSame(
            array_keys($before->json('data')),
            array_keys($after->json('data')),
            'the same options, in the same shape',
        );
        $this->assertSame(
            ['cycles', 'departments', 'managers', 'employees', 'jobroles', 'stages', 'statuses', 'decision_statuses', 'goal_categories', 'recommendations', 'revision_types', 'bonus_types', 'cycle_types', 'default_rating_scale_max'],
            array_keys($after->json('data')),
        );
        $this->assertSame(8, $this->perf('GET', '/filters', $this->perfEmployee)->json('data.default_rating_scale_max'), 'an ordinary employee gets the field too: the form is HR\'s, the field is harmless');
    }

    // ── the scale of a cycle that has ratings ───────────────────────────────────────────────────────────────────────────────────

    private const SCALE_LOCKED = 'This cycle already has ratings, so its scale cannot be changed.';

    private function scaleOf(int $cycleId): int
    {
        return (int) DB::table('s_performance_cycles')->where('id', $cycleId)->value('rating_scale_max');
    }

    public function test_a_cycle_nobody_has_rated_can_still_be_moved_to_another_scale(): void
    {
        $empty = $this->perfCycle(5);
        $this->perf('PUT', '/cycles/' . $empty, $this->perfHr, ['rating_scale_max' => 8])->assertOk()->assertJsonPath('data.rating_scale_max', 8);
        $this->assertSame(8, $this->scaleOf($empty));

        // reviews that exist but hold no rating yet (a launched cycle) are not "rated"
        $launched = $this->perfCycle(5, 'Launched');
        $this->perfReview($launched, 'self_review');
        $this->perf('PUT', '/cycles/' . $launched, $this->perfHr, ['rating_scale_max' => 10])->assertOk();
        $this->assertSame(10, $this->scaleOf($launched));
    }

    /** @return array<string, array{0: string, 1: float}> every rating a review holds, 0 included (a nought is a rating) */
    public static function ratingColumns(): array
    {
        return [
            'the person\'s own' => ['self_rating', 3.0], 'the manager\'s' => ['manager_rating', 4.0], 'the calibrated' => ['calibrated_rating', 4.0],
            'the overall' => ['overall_rating', 4.0], 'the potential' => ['potential_rating', 2.0], 'a nought' => ['overall_rating', 0.0],
        ];
    }

    #[DataProvider('ratingColumns')]
    public function test_the_scale_of_a_cycle_cannot_be_changed_once_a_review_of_it_holds_a_rating(string $column, float $rating): void
    {
        $cycle = $this->perfCycle(5);
        $this->perfReview($cycle, 'manager_review', [$column => $rating]);

        $response = $this->perf('PUT', '/cycles/' . $cycle, $this->perfHr, ['rating_scale_max' => 7]);

        $response->assertStatus(422);
        $this->assertSame(['rating_scale_max' => self::SCALE_LOCKED], array_map(static fn (array $m): string => $m[0], $response->json('errors')));
        $this->assertSame(5, $this->scaleOf($cycle), 'the cycle keeps the scale its reviews were rated on');
    }

    public function test_an_appraisal_with_a_final_rating_also_locks_the_scale(): void
    {
        $cycle = $this->perfCycle(5);
        $this->perfReview($cycle, 'self_review');   // no rating on the review itself
        DB::table('s_performance_appraisals')->insert([
            'sub_institute_id' => self::PERF_ORG, 'user_id' => $this->perfEmployee, 'cycle_id' => $cycle, 'final_rating' => 4.0, 'status' => 'draft',
            'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);

        $this->assertSame(['rating_scale_max' => self::SCALE_LOCKED], array_map(static fn (array $m): string => $m[0], $this->perf('PUT', '/cycles/' . $cycle, $this->perfHr, ['rating_scale_max' => 6])->assertStatus(422)->json('errors')));
        $this->assertSame(5, $this->scaleOf($cycle));
    }

    public function test_the_same_scale_sent_again_is_not_a_change_and_saves_exactly_as_before(): void
    {
        $cycle = $this->perfCycle(7, 'Rated');
        $this->perfReview($cycle, 'manager_review', ['manager_rating' => 5.0]);

        foreach ([7, '7'] as $same) {
            $this->perf('PUT', '/cycles/' . $cycle, $this->perfHr, ['name' => 'Renamed ' . $same, 'rating_scale_max' => $same])->assertOk()->assertJsonPath('data.rating_scale_max', 7);
        }
        $this->assertSame('Renamed 7', DB::table('s_performance_cycles')->where('id', $cycle)->value('name'));

        // and an edit that does not mention the scale at all
        $this->perf('PUT', '/cycles/' . $cycle, $this->perfHr, ['description' => 'Annual review'])->assertOk();
        $this->assertSame(7, $this->scaleOf($cycle));
    }

    public function test_a_refused_change_of_scale_writes_nothing_else_of_the_same_edit(): void
    {
        $cycle = $this->perfCycle(5, 'Whole');
        $this->perfReview($cycle, 'manager_review', ['overall_rating' => 3.0]);

        $this->perf('PUT', '/cycles/' . $cycle, $this->perfHr, ['name' => 'Changed name', 'rating_scale_max' => 9])->assertStatus(422);

        $this->assertSame('Whole 5', DB::table('s_performance_cycles')->where('id', $cycle)->value('name'));
        $this->assertSame(5, $this->scaleOf($cycle));
        $this->assertSame(0, DB::table('s_performance_activity_log')->where('action', 'updated_cycle')->count(), 'and nothing was logged as changed');
    }

    public function test_only_ratings_that_are_really_there_lock_the_scale(): void
    {
        $cycle = $this->perfCycle(5, 'Mine');
        $other = $this->perfCycle(5, 'Other');

        // a rating in ANOTHER cycle, a removed review's rating, a removed appraisal's rating, and a goal's own rating are not this cycle's ratings
        $this->perfReview($other, 'manager_review', ['manager_rating' => 4.0]);
        $this->perfReview($cycle, 'manager_review', ['manager_rating' => 4.0, 'deleted_at' => '2026-12-02 10:00:00']);
        DB::table('s_performance_appraisals')->insert([
            'sub_institute_id' => self::PERF_ORG, 'user_id' => $this->perfEmployee, 'cycle_id' => $cycle, 'final_rating' => 4.0, 'status' => 'draft', 'deleted_at' => '2026-12-02 10:00:00',
            'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
        DB::table('s_performance_goals')->insert([
            'sub_institute_id' => self::PERF_ORG, 'user_id' => $this->perfEmployee, 'cycle_id' => $cycle, 'title' => 'A goal', 'self_rating' => 4.0, 'manager_rating' => 4.0,
            'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);

        $this->perf('PUT', '/cycles/' . $cycle, $this->perfHr, ['rating_scale_max' => 9])->assertOk();
        $this->assertSame(9, $this->scaleOf($cycle));
        $this->assertSame(5, $this->scaleOf($other), 'the other cycle was not touched');
    }

    // ── a rating on a review ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_rating_is_accepted_up_to_the_scale_of_the_cycle_and_worded_on_it(): void
    {
        $ten = $this->perfReview($this->perfCycle(10));
        $three = $this->perfReview($this->perfCycle(3));

        $response = $this->perf('PUT', '/reviews/' . $ten, $this->perfManager, ['overall_rating' => 7, 'potential_rating' => 10]);
        $response->assertOk();
        $this->assertSame('7 - Exceeds', DB::table('s_performance_reviews')->where('id', $ten)->value('overall_rating_label'));
        $this->assertSame('10 - Outstanding', DB::table('s_performance_reviews')->where('id', $ten)->value('potential_rating_label'));

        $this->perf('PUT', '/reviews/' . $three, $this->perfManager, ['overall_rating' => 3])->assertOk();
        $this->assertSame('3 - Outstanding', DB::table('s_performance_reviews')->where('id', $three)->value('overall_rating_label'));
    }

    public function test_a_rating_above_the_scale_of_its_cycle_is_refused_with_a_plain_sentence_and_nothing_is_written(): void
    {
        $cases = [3 => 3.5, 5 => 5.1, 7 => 8, 10 => 10.5];
        foreach ($cases as $points => $tooHigh) {
            $review = $this->perfReview($this->perfCycle($points));

            foreach (['self_rating', 'manager_rating', 'overall_rating', 'potential_rating'] as $field) {
                $messages = $this->refusedMessages($this->perf('PUT', '/reviews/' . $review, $this->perfHr, [$field => $tooHigh]));
                $this->assertSame([$field => 'A rating on this cycle is from 0 to ' . $points . '.'], $messages, "{$points} points, {$field}");
            }

            $row = DB::table('s_performance_reviews')->where('id', $review)->first();
            $this->assertNull($row->overall_rating);
            $this->assertNull($row->overall_rating_label);
            $this->assertNull($row->self_rating);
        }
    }

    public function test_the_top_of_the_scale_is_accepted_on_every_scale_and_a_rating_below_nought_is_refused(): void
    {
        foreach (range(3, 10) as $points) {
            $review = $this->perfReview($this->perfCycle($points));

            $this->perf('PUT', '/reviews/' . $review, $this->perfHr, ['overall_rating' => $points])->assertOk();
            $this->assertSame($points . ' - Outstanding', DB::table('s_performance_reviews')->where('id', $review)->value('overall_rating_label'));
            $this->perf('PUT', '/reviews/' . $review, $this->perfHr, ['overall_rating' => 0])->assertOk();
            $this->assertSame('0 - Below Expectations', DB::table('s_performance_reviews')->where('id', $review)->value('overall_rating_label'));

            $this->assertSame(['overall_rating' => 'A rating on this cycle is from 0 to ' . $points . '.'], $this->refusedMessages($this->perf('PUT', '/reviews/' . $review, $this->perfHr, ['overall_rating' => -1])));
        }
    }

    public function test_a_review_on_the_default_five_points_is_worded_exactly_as_before(): void
    {
        $review = $this->perfReview($this->perfCycle(5));
        $expected = [
            [0, '0 - Below Expectations'], [1, '1 - Below Expectations'], [1.5, '1.5 - Needs Improvement'], [2, '2 - Needs Improvement'], [2.5, '2.5 - Meets'],
            [3, '3 - Meets'], [3.5, '3.5 - Exceeds'], [4, '4 - Exceeds'], [4.5, '4.5 - Outstanding'], [5, '5 - Outstanding'],
        ];

        foreach ($expected as [$rating, $label]) {
            $this->perf('PUT', '/reviews/' . $review, $this->perfManager, ['overall_rating' => $rating])->assertOk();
            $this->assertSame($label, DB::table('s_performance_reviews')->where('id', $review)->value('overall_rating_label'), 'rating ' . $rating);
        }
    }

    public function test_a_review_of_no_known_cycle_keeps_the_default_five_points(): void
    {
        $review = $this->perfReview(9999);   // a cycle that is not there

        $this->perf('PUT', '/reviews/' . $review, $this->perfHr, ['overall_rating' => 5])->assertOk();
        $this->assertSame(['overall_rating' => 'A rating on this cycle is from 0 to 5.'], $this->refusedMessages($this->perf('PUT', '/reviews/' . $review, $this->perfHr, ['overall_rating' => 6])));
    }

    public function test_a_review_that_was_made_on_a_scale_keeps_it_when_the_default_changes_later(): void
    {
        $review = $this->perfReview($this->perfCycle(5));
        $this->perfSaveDefaultPoints(10);

        $this->assertSame(['overall_rating' => 'A rating on this cycle is from 0 to 5.'], $this->refusedMessages($this->perf('PUT', '/reviews/' . $review, $this->perfHr, ['overall_rating' => 8])));
        $this->perf('PUT', '/reviews/' . $review, $this->perfHr, ['overall_rating' => 4])->assertOk();
        $this->assertSame('4 - Exceeds', DB::table('s_performance_reviews')->where('id', $review)->value('overall_rating_label'));
    }

    public function test_advancing_a_review_holds_its_rating_to_the_scale_and_words_the_overall_rating_on_it(): void
    {
        $ten = $this->perfReview($this->perfCycle(10), 'calibration');
        $five = $this->perfReview($this->perfCycle(5), 'calibration');

        $this->assertSame(['rating' => 'A rating on this cycle is from 0 to 10.'], $this->refusedMessages($this->perf('POST', '/reviews/' . $ten . '/advance', $this->perfHr, ['rating' => 11])));
        $this->assertSame(['rating' => 'A rating on this cycle is from 0 to 5.'], $this->refusedMessages($this->perf('POST', '/reviews/' . $five . '/advance', $this->perfHr, ['rating' => 6])));
        $this->assertSame('calibration', DB::table('s_performance_reviews')->where('id', $five)->value('stage'), 'a refused rating moves nothing');

        $this->perf('POST', '/reviews/' . $ten . '/advance', $this->perfHr, ['rating' => 8, 'stage' => 'final_review'])->assertOk();
        $this->perf('POST', '/reviews/' . $five . '/advance', $this->perfHr, ['rating' => 4, 'stage' => 'final_review'])->assertOk();

        $this->assertSame('8 - Exceeds', DB::table('s_performance_reviews')->where('id', $ten)->value('overall_rating_label'));
        $this->assertSame('4 - Exceeds', DB::table('s_performance_reviews')->where('id', $five)->value('overall_rating_label'));
    }

    public function test_completing_reviews_in_bulk_words_each_on_the_scale_of_its_own_cycle(): void
    {
        $five = $this->perfReview($this->perfCycle(5), 'final_review', ['manager_rating' => 4.0]);
        $ten = $this->perfReview($this->perfCycle(10), 'final_review', ['manager_rating' => 4.0]);
        $seven = $this->perfReview($this->perfCycle(7), 'final_review', ['calibrated_rating' => 6.0, 'manager_rating' => 2.0]);

        $this->perf('POST', '/reviews/bulk', $this->perfHr, ['ids' => [$five, $ten, $seven], 'action' => 'complete'])->assertOk();

        $label = fn (int $id) => DB::table('s_performance_reviews')->where('id', $id)->value('overall_rating_label');
        $this->assertSame('4 - Exceeds', $label($five));
        $this->assertSame('4 - Needs Improvement', $label($ten), 'the same 4 is a lower word on a wider scale');
        $this->assertSame('6 - Exceeds', $label($seven), 'a calibrated 6 of 7 is word 4 (7 is the top word)');
    }

    // ── calibration ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function calibrationSession(int $cycleId): int
    {
        return (int) DB::table('s_performance_calibration_sessions')->insertGetId([
            'sub_institute_id' => self::PERF_ORG, 'cycle_id' => $cycleId, 'department_id' => 11, 'name' => 'Session ' . $cycleId, 'status' => 'scheduled',
            'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
    }

    public function test_calibrating_holds_each_rating_to_the_scale_of_its_reviews_cycle_and_words_it_on_that_scale(): void
    {
        $ten = $this->perfCycle(10);
        $session = $this->calibrationSession($ten);
        $review = $this->perfReview($ten, 'calibration', ['calibration_session_id' => $session]);

        $this->assertSame(
            ['rating' => 'A rating can be at most 10.'],
            $this->refusedMessages($this->perf('PUT', '/calibration-sessions/' . $session . '/calibrate', $this->perfHr, ['review_id' => $review, 'rating' => 11])),
            'above even the widest scale is refused by the validation, before any cycle is looked at',
        );

        $this->perf('PUT', '/calibration-sessions/' . $session . '/calibrate', $this->perfHr, ['review_id' => $review, 'rating' => 9, 'potential_rating' => 4])->assertOk();
        $row = DB::table('s_performance_reviews')->where('id', $review)->first();
        $this->assertEquals(9, $row->calibrated_rating);
        $this->assertSame('9 - Outstanding', $row->overall_rating_label);
        $this->assertSame('4 - Needs Improvement', $row->potential_rating_label);
    }

    public function test_a_rating_above_the_five_points_of_its_cycle_is_refused_on_calibration_and_the_whole_grid_is_all_or_none(): void
    {
        $five = $this->perfCycle(5);
        $ten = $this->perfCycle(10);
        $session = $this->calibrationSession($five);
        $fiveReview = $this->perfReview($five, 'calibration', ['calibration_session_id' => $session]);
        $tenReview = $this->perfReview($ten, 'calibration', ['calibration_session_id' => $session, 'user_id' => $this->perfManager]);

        $response = $this->perf('PUT', '/calibration-sessions/' . $session . '/calibrate', $this->perfHr, ['ratings' => [
            ['review_id' => $tenReview, 'rating' => 9],
            ['review_id' => $fiveReview, 'rating' => 7],
        ]]);

        $this->assertSame(['ratings.1.rating' => 'A rating on this cycle is from 0 to 5.'], $this->refusedMessages($response));
        $this->assertNull(DB::table('s_performance_reviews')->where('id', $tenReview)->value('calibrated_rating'), 'the good rating of the same grid was not written either');
        $this->assertNull(DB::table('s_performance_reviews')->where('id', $fiveReview)->value('calibrated_rating'));

        $this->perf('PUT', '/calibration-sessions/' . $session . '/calibrate', $this->perfHr, ['ratings' => [
            ['review_id' => $tenReview, 'rating' => 9],
            ['review_id' => $fiveReview, 'rating' => 5],
        ]])->assertOk();
        $this->assertSame('9 - Outstanding', DB::table('s_performance_reviews')->where('id', $tenReview)->value('overall_rating_label'));
        $this->assertSame('5 - Outstanding', DB::table('s_performance_reviews')->where('id', $fiveReview)->value('overall_rating_label'));
    }

    public function test_the_calibration_grid_words_and_counts_each_rating_on_its_own_scale(): void
    {
        $five = $this->perfCycle(5);
        $ten = $this->perfCycle(10);
        $session = $this->calibrationSession($five);
        $this->perfReview($five, 'calibration', ['calibration_session_id' => $session, 'manager_rating' => 4.0, 'overall_rating' => 4.0]);
        $this->perfReview($ten, 'calibration', ['calibration_session_id' => $session, 'user_id' => $this->perfManager, 'manager_rating' => 9.0, 'calibrated_rating' => 7.0, 'overall_rating' => 7.0]);

        $grid = $this->perf('GET', '/calibration-sessions/' . $session . '/grid', $this->perfHr);
        $grid->assertOk();

        $byUser = collect($grid->json('data.participants'))->keyBy('user_id');
        $this->assertSame('4 - Exceeds', $byUser[$this->perfEmployee]['proposed_label']);
        $this->assertSame('9 - Outstanding', $byUser[$this->perfManager]['proposed_label']);
        $this->assertSame('7 - Exceeds', $byUser[$this->perfManager]['calibrated_label']);

        // the five-word bands: 4 of 5 and 7 of 10 are both "Exceeds"
        $counts = collect($grid->json('data.distribution'))->pluck('count', 'band')->all();
        $this->assertSame([5 => 0, 4 => 2, 3 => 0, 2 => 0, 1 => 0], $counts);
    }

    // ── an appraisal ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_appraisal_final_rating_is_held_to_the_scale_of_the_cycle_it_is_in_and_worded_on_it(): void
    {
        $ten = $this->perfReview($this->perfCycle(10), 'final_review');
        $five = $this->perfReview($this->perfCycle(5), 'final_review', ['user_id' => $this->perfManager]);

        $this->assertSame(['final_rating' => 'A rating on this cycle is from 0 to 5.'], $this->refusedMessages($this->perf('POST', '/appraisals', $this->perfHr, ['user_id_target' => $this->perfManager, 'review_id' => $five, 'final_rating' => 6])));
        $this->assertSame(0, DB::table('s_performance_appraisals')->count());

        $this->perf('POST', '/appraisals', $this->perfHr, ['user_id_target' => $this->perfEmployee, 'review_id' => $ten, 'final_rating' => 9])->assertStatus(201);
        $this->perf('POST', '/appraisals', $this->perfHr, ['user_id_target' => $this->perfManager, 'review_id' => $five, 'final_rating' => 5])->assertStatus(201);
        $labels = DB::table('s_performance_appraisals')->orderBy('id')->pluck('final_rating_label')->all();
        $this->assertSame(['9 - Outstanding', '5 - Outstanding'], $labels);

        $tenAppraisal = (int) DB::table('s_performance_appraisals')->where('user_id', $this->perfEmployee)->value('id');
        $this->assertSame(['final_rating' => 'A rating on this cycle is from 0 to 10.'], $this->refusedMessages($this->perf('PUT', '/appraisals/' . $tenAppraisal, $this->perfHr, ['final_rating' => 10.5])));
        $this->perf('PUT', '/appraisals/' . $tenAppraisal, $this->perfHr, ['final_rating' => 6])->assertOk();
        $this->assertSame('6 - Meets', DB::table('s_performance_appraisals')->where('id', $tenAppraisal)->value('final_rating_label'));
    }

    public function test_an_appraisal_in_no_cycle_has_no_scale_to_be_held_to_and_keeps_the_words_and_the_bound_it_always_had(): void
    {
        $this->perf('POST', '/appraisals', $this->perfHr, ['user_id_target' => $this->perfEmployee, 'final_rating' => 4.5])->assertStatus(201);
        $this->perf('POST', '/appraisals', $this->perfHr, ['user_id_target' => $this->perfManager, 'final_rating' => 7])->assertStatus(201);
        $this->assertSame(['4.5 - Outstanding', '7 - Outstanding'], DB::table('s_performance_appraisals')->orderBy('id')->pluck('final_rating_label')->all());

        $this->assertSame(['final_rating' => 'A rating can be at most 10.'], $this->refusedMessages($this->perf('POST', '/appraisals', $this->perfHr, ['user_id_target' => $this->perfHr, 'final_rating' => 11])));

        $id = (int) DB::table('s_performance_appraisals')->where('user_id', $this->perfManager)->value('id');
        $this->perf('PUT', '/appraisals/' . $id, $this->perfHr, ['final_rating' => 9])->assertOk();
        $this->assertSame('9 - Outstanding', DB::table('s_performance_appraisals')->where('id', $id)->value('final_rating_label'));
    }

    // ── the team comparison ─────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_team_comparison_of_a_ten_point_cycle_counts_and_words_on_ten_points(): void
    {
        $ten = $this->perfCycle(10);
        // 9 and 8 are the top (7.75 or more on 10 points), 4 and 2 are the low (under 4.375); the average of 9, 8, 4 and 2 is 5.75, which rounds to point 6 and is "Meets" on 10 points.
        // The bands (whole points 1 to 10 are the words 1, 1, 2, 2, 3, 3, 4, 4, 5, 5): 9 is word 5, 8 is word 4, 4 is word 2, 2 is word 1, nobody is word 3.
        foreach ([9.0, 8.0, 4.0, 2.0] as $i => $rating) {
            $this->perfReview($ten, 'completed', ['user_id' => $this->perfPerson('P' . $i, 17, self::PERF_ORG), 'overall_rating' => $rating]);
        }

        $data = $this->perf('GET', '/team-comparison?department_id=11&cycle_id=' . $ten, $this->perfHr)->json('data');

        $this->assertSame(4, $data['rated_count']);
        $this->assertSame(5.75, $data['average_rating']);
        $this->assertSame('Meets', $data['average_label']);
        $this->assertSame([50, 50, 2, 2], [$data['top_performer_pct'], $data['low_performer_pct'], $data['top_performers'], $data['low_performers']]);
        $this->assertSame([5 => 1, 4 => 1, 3 => 0, 2 => 1, 1 => 1], collect($data['distribution'])->pluck('count', 'band')->all());
        $this->assertSame('5 - Outstanding', $data['distribution'][0]['label'], 'a band is a position on the five words');
    }

    public function test_the_team_comparison_of_a_three_point_cycle_leaves_the_two_words_nobody_can_be_empty(): void
    {
        $three = $this->perfCycle(3);
        // whole points 1, 2, 3 are the words 1, 3, 5: 3 is word 5, 2 is word 3, both 1s are word 1, and "Needs Improvement" and "Exceeds" are nobody's. The average 1.75 rounds to point 2.
        // Top is 2.5 or more (3 only), low is under 1.75 (the two 1s).
        foreach ([3.0, 2.0, 1.0, 1.0] as $i => $rating) {
            $this->perfReview($three, 'completed', ['user_id' => $this->perfPerson('R' . $i, 17, self::PERF_ORG), 'overall_rating' => $rating]);
        }

        $data = $this->perf('GET', '/team-comparison?department_id=11&cycle_id=' . $three, $this->perfHr)->json('data');

        $this->assertSame(1.75, $data['average_rating']);
        $this->assertSame('Meets', $data['average_label']);
        $this->assertSame([25, 50, 1, 2], [$data['top_performer_pct'], $data['low_performer_pct'], $data['top_performers'], $data['low_performers']]);
        $this->assertSame([5 => 1, 4 => 0, 3 => 1, 2 => 0, 1 => 2], collect($data['distribution'])->pluck('count', 'band')->all());
    }

    public function test_the_team_comparison_of_a_five_point_cycle_and_of_no_cycle_is_what_it_always_was(): void
    {
        $five = $this->perfCycle(5);
        foreach ([4.5, 4.0, 2.0, 1.0] as $i => $rating) {
            $this->perfReview($five, 'completed', ['user_id' => $this->perfPerson('Q' . $i, 17, self::PERF_ORG), 'overall_rating' => $rating]);
        }

        foreach (['&cycle_id=' . $five, ''] as $filter) {
            $data = $this->perf('GET', '/team-comparison?department_id=11' . $filter, $this->perfHr)->json('data');

            $this->assertSame(2.88, $data['average_rating']);
            $this->assertSame('Meets', $data['average_label']);
            $this->assertSame([50, 50], [$data['top_performer_pct'], $data['low_performer_pct']], '4 or more is top, under 2.5 is low');
            $this->assertSame([5 => 1, 4 => 1, 3 => 0, 2 => 1, 1 => 1], collect($data['distribution'])->pluck('count', 'band')->all());
        }
    }
}
