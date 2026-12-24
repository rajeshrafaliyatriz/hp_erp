<?php

namespace Tests\Feature\Performance;

use App\Http\Controllers\Api\Performance\PerformanceActivityController;
use App\Http\Controllers\Api\Performance\PerformanceGoalController;
use App\Http\Controllers\Api\Performance\PerformanceReviewController;
use App\Services\Competency\GraphRagRetriever;
use App\Services\DeepSeekService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The rule "an Employee does not read the manager's rating and comments, the calibrated, the potential or the overall rating of THEIR OWN review until it is completed" holds on every path
 * that sends review fields, not only on the list (cold review, 23 Dec 2026).
 *
 * The first version of the rule masked the row on the list, the board and the sidebar's main block. The cold review then read the same values back through the sidebar's review history, the
 * activity feed and audit trail (old and new ratings of every edit), the rating filter and the sort of the list (a hidden value can be found by asking "is it above 4.2?"), the goals of the
 * review and, for a reporting manager or a department head, simply by opening their own review. HR, executives and auditors keep everything; a manager keeps what they see of their team.
 */
class OwnReviewMaskEveryPathTest extends OwnReviewWorldTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // nothing in these tests may reach a language model or the graph database
        config(['deepseek.api_key' => null]);
        $this->app->instance(DeepSeekService::class, new class extends DeepSeekService {
            public function isConfigured(): bool
            {
                return false;
            }

            public function chat(array $messages, array $options = []): string
            {
                throw new \LogicException('a test must not call a language model');
            }
        });
        $this->app->instance(GraphRagRetriever::class, $this->createStub(GraphRagRetriever::class));
    }

    /** One goal of a person, with the manager's rating and comment on it. */
    private function goal(int $userId, ?int $reviewId): int
    {
        return (int) DB::table('s_performance_goals')->insertGetId([
            'sub_institute_id' => self::ORG, 'user_id' => $userId, 'review_id' => $reviewId, 'title' => 'Ship the Q4 release', 'category' => 'kra', 'status' => 'active',
            'self_rating' => 2.5, 'manager_rating' => 3.33, 'manager_comments' => 'GOAL-COMMENT-HIDDEN', 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00',
        ]);
    }

    // ── A1: every serializer that sends a review ───────────────────────────────────────────────────────────────────────────────────

    public function test_the_sidebar_review_history_does_not_carry_the_rating_the_row_hides(): void
    {
        $past = $this->review($this->asha, 'completed', ['overall_rating' => 3.9, 'overall_rating_label' => 'Meets', 'manager_rating' => 3.8]);
        $current = $this->review($this->asha, 'calibration');

        [$status, $body] = $this->asPerson($this->asha, PerformanceReviewController::class, 'show', arguments: ['id' => $current]);

        $this->assertSame(200, $status);
        $this->assertNull($body['data']['overall_rating'], 'the row itself is masked');
        $history = collect($body['data']['review_history']);
        $this->assertCount(2, $history);
        $this->assertNull($history->firstWhere('id', $current)['overall_rating'], 'the history of the same unfinished review is masked too');
        $this->assertNull($history->firstWhere('id', $current)['overall_rating_label']);
        $this->assertEquals(3.9, $history->firstWhere('id', $past)['overall_rating'], 'a review that is completed keeps its rating in the history');
        $this->assertSame('Meets', $history->firstWhere('id', $past)['overall_rating_label']);
        $this->assertNothingHeldBackIn($body, 'show()');
    }

    public function test_narrative_and_explain_carry_nothing_the_review_holds_back(): void
    {
        $id = $this->review($this->asha, 'calibration');
        $this->goal($this->asha, $id);

        [$status, $narrative] = $this->asPerson($this->asha, PerformanceReviewController::class, 'narrative', arguments: ['id' => $id]);
        $this->assertSame(200, $status);
        $this->assertNull($narrative['data']['review']['overall_rating']);
        $this->assertNothingHeldBackIn($narrative, 'narrative()');
        $this->assertStringNotContainsString('3.33', (string) json_encode($narrative), 'the manager rating of the goals is held back too');

        [$status, $explain] = $this->asPerson($this->asha, PerformanceReviewController::class, 'explain', arguments: ['id' => $id]);
        $this->assertSame(200, $status);
        $this->assertNull($explain['data']['review']['overall_rating']);
        $this->assertNothingHeldBackIn($explain, 'explain()');
    }

    public function test_the_manager_and_hr_still_read_the_whole_review_through_show_narrative_and_explain(): void
    {
        // Asha reports to Meera: a manager who REACHES the person reads everything of the review (a manager who is only NAMED on it gets the review and nothing else of the person: TeamScopeNamedManagerTest)
        DB::table('tbluser')->where('id', $this->asha)->update(['reporting_manager_id' => $this->meera]);

        $id = $this->review($this->asha, 'calibration');
        $this->goal($this->asha, $id);

        foreach ([$this->meera, $this->hema, $this->arun] as $caller) {
            [, $show] = $this->asPerson($caller, PerformanceReviewController::class, 'show', arguments: ['id' => $id]);
            $this->assertEquals(4.37, $show['data']['overall_rating'], 'caller ' . $caller);
            $this->assertEquals(4.37, collect($show['data']['review_history'])->firstWhere('id', $id)['overall_rating'], 'caller ' . $caller . ' reads the history unmasked');
        }

        [, $narrative] = $this->asPerson($this->hema, PerformanceReviewController::class, 'narrative', arguments: ['id' => $id]);
        $this->assertEquals(4.37, $narrative['data']['review']['overall_rating']);
        $this->assertEquals(3.33, $narrative['data']['goals'][0]['manager_rating']);

        [, $explain] = $this->asPerson($this->meera, PerformanceReviewController::class, 'explain', arguments: ['id' => $id]);
        $this->assertEquals(4.37, $explain['data']['review']['overall_rating']);
    }

    public function test_the_board_cards_of_the_unfinished_review_are_masked(): void
    {
        $this->review($this->asha, 'calibration');

        [, $board] = $this->asPerson($this->asha, PerformanceReviewController::class, 'board');

        $cards = collect($board['data'])->flatMap(fn ($column) => $column['cards']);
        $this->assertCount(1, $cards);
        $this->assertNull($cards->first()['overall_rating']);
        $this->assertNothingHeldBackIn($board, 'the board');

        [, $hr] = $this->asPerson($this->hema, PerformanceReviewController::class, 'board');
        $this->assertEquals(4.37, collect($hr['data'])->flatMap(fn ($column) => $column['cards'])->first()['overall_rating'], 'HR still sees the rating on the card');
    }

    public function test_the_audit_trail_and_the_feed_carry_no_value_the_review_holds_back(): void
    {
        $id = $this->review($this->asha, 'calibration');
        // the row's manager writes through the real endpoint, which is what produces the audit entry: old and new values of three held-back fields
        [$status] = $this->asPerson($this->meera, PerformanceReviewController::class, 'update', 'PUT', ['manager_rating' => 1.23, 'overall_rating' => 1.87, 'manager_comments' => 'NEW-COMMENT-HIDDEN'], ['id' => $id]);
        $this->assertSame(200, $status);

        [$status, $audit] = $this->asPerson($this->asha, PerformanceActivityController::class, 'index', 'GET', ['review_id' => $id, 'tab' => 'audit']);
        $this->assertSame(200, $status);
        $this->assertSame([], $audit['data'], 'every change of this entry is one the review holds back: nothing is left for the audit trail');
        $this->assertSame(0, $audit['pagination']['total'], 'and the total says so too');

        [, $feed] = $this->asPerson($this->asha, PerformanceActivityController::class, 'index', 'GET', ['review_id' => $id]);
        $this->assertCount(1, $feed['data'], 'the feed still says that the review was updated');
        $this->assertNull($feed['data'][0]['changes']);
        $this->assertFalse($feed['data'][0]['has_changes']);
        foreach ([$audit, $feed] as $payload) {
            $this->assertNothingHeldBackIn($payload, 'the activity');
            $this->assertStringNotContainsString('1.23', (string) json_encode($payload));
            $this->assertStringNotContainsString('1.87', (string) json_encode($payload));
            $this->assertStringNotContainsString('NEW-COMMENT-HIDDEN', (string) json_encode($payload));
        }

        // HR, and a department head whose team Asha is in, read the same entry with every value: the rule is for the person the review is about
        DB::table('tbluser')->where('id', $this->asha)->update(['reporting_manager_id' => $this->dhruv]);
        foreach ([$this->hema, $this->dhruv] as $reader) {
            [, $full] = $this->asPerson($reader, PerformanceActivityController::class, 'index', 'GET', ['review_id' => $id, 'tab' => 'audit']);
            $this->assertCount(1, $full['data'], 'caller ' . $reader);
            $this->assertEqualsCanonicalizing(['manager_rating', 'overall_rating', 'manager_comments'], array_column($full['data'][0]['changes'], 'field'), 'caller ' . $reader);
        }
    }

    public function test_an_audit_entry_that_changed_a_visible_field_too_keeps_that_field_and_only_that_one(): void
    {
        $id = $this->review($this->asha, 'calibration');
        // HR keys the paper form: the person's own rating and the manager's rating in one save
        [$status] = $this->asPerson($this->hema, PerformanceReviewController::class, 'update', 'PUT', ['self_rating' => 2.5, 'manager_rating' => 1.23], ['id' => $id]);
        $this->assertSame(200, $status);

        [, $audit] = $this->asPerson($this->asha, PerformanceActivityController::class, 'index', 'GET', ['review_id' => $id, 'tab' => 'audit']);

        $this->assertCount(1, $audit['data']);
        $this->assertSame(['self_rating'], array_column($audit['data'][0]['changes'], 'field'), 'her own rating stays, the manager\'s rating goes');
        $this->assertStringNotContainsString('1.23', (string) json_encode($audit));
        $this->assertNothingHeldBackIn($audit, 'the audit trail');
    }

    public function test_the_audit_trail_shows_the_values_once_the_review_is_completed(): void
    {
        $id = $this->review($this->asha, 'calibration');
        $this->asPerson($this->meera, PerformanceReviewController::class, 'update', 'PUT', ['manager_rating' => 1.23], ['id' => $id]);
        [, $before] = $this->asPerson($this->asha, PerformanceActivityController::class, 'index', 'GET', ['review_id' => $id, 'tab' => 'audit']);
        $this->assertSame([], $before['data']);

        [$status] = $this->asPerson($this->hema, PerformanceReviewController::class, 'advance', 'POST', ['stage' => 'completed'], ['id' => $id]);
        $this->assertSame(200, $status);

        // the same rule as the row: nothing is held back once the review is completed
        [, $after] = $this->asPerson($this->asha, PerformanceActivityController::class, 'index', 'GET', ['review_id' => $id, 'tab' => 'audit']);
        $fields = collect($after['data'])->pluck('changes')->flatten(1)->pluck('field')->all();
        $this->assertContains('manager_rating', $fields);
        $this->assertContains('stage', $fields);
    }

    public function test_a_calibration_entry_about_the_unfinished_review_is_not_in_the_feed_of_its_subject(): void
    {
        // the review row hides when it was calibrated (`calibrated_label`); the feed must not say it either
        $id = $this->review($this->asha, 'calibration');
        DB::table('s_performance_activity_log')->insert([
            'sub_institute_id' => self::ORG, 'user_id' => $this->hema, 'actor_name' => 'Hema Test', 'action' => 'calibrated_rating', 'description' => 'calibrated the rating for Asha Test in Q4',
            'subject_type' => 'calibration', 'subject_id' => 5, 'subject_name' => 'Asha Test', 'review_id' => $id, 'cycle_id' => 1,
            'changes' => json_encode([['field' => 'calibrated_rating', 'label' => 'Calibrated Rating', 'old' => 4.13, 'new' => 4.37]]), 'created_at' => '2026-12-05 10:00:00', 'updated_at' => '2026-12-05 10:00:00',
        ]);

        [, $asha] = $this->asPerson($this->asha, PerformanceActivityController::class, 'index', 'GET', ['review_id' => $id]);
        [, $hr] = $this->asPerson($this->hema, PerformanceActivityController::class, 'index', 'GET', ['review_id' => $id]);

        $this->assertSame([], $asha['data']);
        $this->assertSame(0, $asha['pagination']['total']);
        $this->assertCount(1, $hr['data'], 'HR still sees it');
    }

    public function test_the_goals_of_the_unfinished_review_hold_back_the_manager_rating_and_comment(): void
    {
        $id = $this->review($this->asha, 'calibration');
        $withReview = $this->goal($this->asha, $id);
        $withoutReview = $this->goal($this->asha, null);

        [, $mine] = $this->asPerson($this->asha, PerformanceGoalController::class, 'index');
        $rows = collect($mine['data'])->keyBy('id');

        $this->assertNull($rows[$withReview]['manager_rating']);
        $this->assertNull($rows[$withReview]['manager_comments']);
        $this->assertEquals(2.5, $rows[$withReview]['self_rating'], 'her own rating of the goal is hers');
        $this->assertEquals(3.33, $rows[$withoutReview]['manager_rating'], 'a goal that belongs to no review has nothing to wait for');
        $this->assertSame('GOAL-COMMENT-HIDDEN', $rows[$withoutReview]['manager_comments']);

        [, $hr] = $this->asPerson($this->hema, PerformanceGoalController::class, 'index');
        $this->assertEquals(3.33, collect($hr['data'])->firstWhere('id', $withReview)['manager_rating'], 'HR reads the goals as before');

        // and once the review is completed, the goal is hers to read in full
        DB::table('s_performance_reviews')->where('id', $id)->update(['stage' => 'completed', 'status' => 'completed']);
        [, $after] = $this->asPerson($this->asha, PerformanceGoalController::class, 'index');
        $this->assertEquals(3.33, collect($after['data'])->firstWhere('id', $withReview)['manager_rating']);
    }

    public function test_the_activity_feed_does_not_carry_the_manager_rating_of_a_goal_of_the_unfinished_review(): void
    {
        $id = $this->review($this->asha, 'calibration');
        DB::table('s_performance_activity_log')->insert([
            'sub_institute_id' => self::ORG, 'user_id' => $this->meera, 'actor_name' => 'Meera Test', 'action' => 'updated_goal', 'description' => 'updated goal "Ship the Q4 release"',
            'subject_type' => 'goal', 'subject_id' => 9, 'subject_name' => 'Ship the Q4 release', 'review_id' => $id, 'cycle_id' => 1,
            'changes' => json_encode([
                ['field' => 'progress', 'label' => 'Progress', 'old' => 10, 'new' => 60],
                ['field' => 'manager_rating', 'label' => 'Manager Rating', 'old' => null, 'new' => 3.33],
                ['field' => 'manager_comments', 'label' => 'Manager Comments', 'old' => null, 'new' => 'GOAL-COMMENT-HIDDEN'],
            ]), 'created_at' => '2026-12-05 10:00:00', 'updated_at' => '2026-12-05 10:00:00',
        ]);

        [, $audit] = $this->asPerson($this->asha, PerformanceActivityController::class, 'index', 'GET', ['review_id' => $id, 'tab' => 'audit']);

        $this->assertSame(['progress'], array_column($audit['data'][0]['changes'], 'field'));
        $this->assertStringNotContainsString('3.33', (string) json_encode($audit));
        $this->assertStringNotContainsString('GOAL-COMMENT-HIDDEN', (string) json_encode($audit));
    }

    // ── A2: the filter and the sort of the list ────────────────────────────────────────────────────────────────────────────────────

    public function test_the_rating_filter_does_not_answer_differently_depending_on_the_hidden_rating(): void
    {
        $this->review($this->asha, 'calibration'); // overall 4.37, hidden

        foreach (['index', 'board'] as $method) {
            foreach ([['rating_min' => 4.3, 'rating_max' => 4.4], ['rating_min' => 4.5, 'rating_max' => 5], ['rating_min' => 4], ['rating_max' => 4.5], ['rating_max' => 4]] as $filter) {
                [, $body] = $this->asPerson($this->asha, PerformanceReviewController::class, $method, 'GET', $filter);
                $found = $method === 'index' ? count($body['data']) : collect($body['data'])->sum(fn ($column) => count($column['cards']));
                $this->assertSame(0, $found, $method . ' with ' . json_encode($filter) . ': an unfinished review of her own never matches a rating filter');
                if ($method === 'board') {
                    $this->assertSame(0, collect($body['data'])->sum('column_total'), 'the column totals do not count it either');
                }
            }
        }
    }

    public function test_the_rating_filter_still_works_on_a_completed_review_and_for_hr(): void
    {
        $this->review($this->asha, 'completed', ['overall_rating' => 3.2, 'manager_rating' => 3.1]);
        $unfinished = $this->review($this->asha, 'calibration');

        [, $mine] = $this->asPerson($this->asha, PerformanceReviewController::class, 'index', 'GET', ['rating_min' => 3, 'rating_max' => 3.5]);
        $this->assertCount(1, $mine['data'], 'a completed review is hers to find by its rating');
        $this->assertEquals(3.2, $mine['data'][0]['overall_rating']);

        [, $hr] = $this->asPerson($this->hema, PerformanceReviewController::class, 'index', 'GET', ['rating_min' => 4.3, 'rating_max' => 4.4]);
        $this->assertSame([$unfinished], array_column($hr['data'], 'id'), 'HR filters on the real rating');
        [, $hrBoard] = $this->asPerson($this->hema, PerformanceReviewController::class, 'board', 'GET', ['rating_min' => 4.3, 'rating_max' => 4.4]);
        $this->assertSame(1, collect($hrBoard['data'])->sum('column_total'));
    }

    public function test_the_sort_does_not_follow_the_hidden_rating(): void
    {
        $low = $this->review($this->asha, 'calibration', ['overall_rating' => 1.5]);
        $high = $this->review($this->asha, 'manager_review', ['overall_rating' => 4.5]);

        $order = function (string $direction): array {
            [, $body] = $this->asPerson($this->asha, PerformanceReviewController::class, 'index', 'GET', ['sort_by' => 'overall_rating', 'sort_dir' => $direction]);

            return array_column($body['data'], 'id');
        };

        $this->assertSame($order('asc'), $order('desc'), 'ascending and descending give the same order: it does not depend on the hidden values');
        $this->assertSame([$high, $low], $order('asc'), 'rows with no visible rating keep the order the list always breaks a tie in (newest first)');

        // the hidden values swapped: the same order
        DB::table('s_performance_reviews')->where('id', $low)->update(['overall_rating' => 4.5]);
        DB::table('s_performance_reviews')->where('id', $high)->update(['overall_rating' => 1.5]);
        $this->assertSame([$high, $low], $order('asc'));
        $this->assertSame([$high, $low], $order('desc'));
    }

    public function test_the_sort_still_follows_the_rating_of_completed_reviews_and_of_the_hr_view(): void
    {
        $two = $this->review($this->asha, 'completed', ['overall_rating' => 2.0]);
        $four = $this->review($this->asha, 'completed', ['overall_rating' => 4.0]);

        [, $asc] = $this->asPerson($this->asha, PerformanceReviewController::class, 'index', 'GET', ['sort_by' => 'overall_rating', 'sort_dir' => 'asc']);
        [, $desc] = $this->asPerson($this->asha, PerformanceReviewController::class, 'index', 'GET', ['sort_by' => 'overall_rating', 'sort_dir' => 'desc']);
        $this->assertSame([$two, $four], array_column($asc['data'], 'id'));
        $this->assertSame([$four, $two], array_column($desc['data'], 'id'));

        // HR sorts a mixed list by the real ratings, hidden ones included
        $hidden = $this->review($this->ravi, 'calibration', ['overall_rating' => 3.0]);
        [, $hrAsc] = $this->asPerson($this->hema, PerformanceReviewController::class, 'index', 'GET', ['sort_by' => 'overall_rating', 'sort_dir' => 'asc']);
        $this->assertSame([$two, $hidden, $four], array_column($hrAsc['data'], 'id'));
    }

    // ── A3: a manager is the subject of their own review ───────────────────────────────────────────────────────────────────────────

    /** @return array<string, array{0: string}> */
    public static function peopleManagers(): array
    {
        return ['a reporting manager' => ['meera'], 'a department head' => ['dhruv']];
    }

    #[DataProvider('peopleManagers')]
    public function test_a_people_manager_reads_their_own_unfinished_review_masked(string $who): void
    {
        $mine = $this->review($this->{$who}, 'calibration', ['manager_id' => $this->hema]);

        [$status, $show] = $this->asPerson($this->{$who}, PerformanceReviewController::class, 'show', arguments: ['id' => $mine]);
        $this->assertSame(200, $status);
        $this->assertNothingHeldBackIn($show, 'their own review');
        $this->assertNull($show['data']['overall_rating']);
        $this->assertEquals(3.0, $show['data']['self_rating'], 'their own rating is theirs');

        [, $list] = $this->asPerson($this->{$who}, PerformanceReviewController::class, 'index');
        $this->assertNothingHeldBackIn($list, 'the list of their own reviews');
        $this->assertCount(1, $list['data']);
    }

    #[DataProvider('peopleManagers')]
    public function test_a_people_manager_still_reads_a_report_review_in_full(string $who): void
    {
        $theirs = $this->review($this->asha, 'calibration', ['manager_id' => $this->{$who}]);

        [, $show] = $this->asPerson($this->{$who}, PerformanceReviewController::class, 'show', arguments: ['id' => $theirs]);

        $this->assertEquals(4.37, $show['data']['overall_rating']);
        $this->assertEquals(3.77, $show['data']['manager_rating']);
        $this->assertSame('MANAGER-COMMENT-HIDDEN', $show['data']['manager_comments']);
    }

    public function test_a_people_manager_reads_their_own_review_in_full_once_it_is_completed(): void
    {
        $mine = $this->review($this->meera, 'completed', ['manager_id' => $this->hema]);

        [, $show] = $this->asPerson($this->meera, PerformanceReviewController::class, 'show', arguments: ['id' => $mine]);

        $this->assertEquals(4.37, $show['data']['overall_rating']);
    }

    public function test_the_people_who_read_the_whole_organisation_keep_their_own_unfinished_ratings(): void
    {
        foreach ([$this->hema, $this->arun] as $caller) {
            $mine = $this->review($caller, 'calibration', ['manager_id' => $this->meera]);

            [, $show] = $this->asPerson($caller, PerformanceReviewController::class, 'show', arguments: ['id' => $mine]);

            $this->assertEquals(4.37, $show['data']['overall_rating'], 'caller ' . $caller . ' is HR or an auditor: the rule is for everybody else');
            $this->assertEquals(3.77, $show['data']['manager_rating']);
        }
    }
}
