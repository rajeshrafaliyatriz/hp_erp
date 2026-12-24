<?php

namespace Tests\Feature\Performance;

use App\Http\Controllers\Api\Performance\PerformanceActivityController;
use App\Http\Controllers\Api\Performance\PerformanceAppraisalController;
use App\Http\Controllers\Api\Performance\PerformanceBonusController;
use App\Http\Controllers\Api\Performance\PerformanceCompensationController;
use App\Http\Controllers\Api\Performance\PerformanceReviewController;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * An Employee does not read an appraisal, a pay revision or a bonus that is still being decided about them (cold review, 23 Dec 2026).
 *
 * The three lists of an Employee's own rows answered with every status: a draft appraisal with the recommendation `exit` and the remark "consider exit", a pay revision with a proposed cut,
 * a bonus of nothing. The screen drew only the decided ones; the API sent the rest, with the totals above the list counted over them. A row now reaches the person it is about only when it
 * is decided: appraisals and pay revisions `approved`, bonuses `approved` or `paid`. HR, executives and auditors keep every row of the organisation, their own included. The count of pay
 * revisions and bonuses on the sidebar of a review, and the activity feed, follow the same rule.
 */
class OwnPendingRowsHiddenTest extends OwnReviewWorldTestCase
{
    /** @var array<int, array<string, int>> person => status => id of their row, one array per table */
    private array $appraisals = [];

    private array $revisions = [];

    private array $bonuses = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->rowsOf($this->asha);
    }

    /** One row of every status for a person, in each of the three tables. */
    private function rowsOf(int $userId): void
    {
        $common = ['sub_institute_id' => self::ORG, 'user_id' => $userId, 'created_at' => '2026-12-01 10:00:00', 'updated_at' => '2026-12-01 10:00:00'];

        foreach (['draft', 'pending_approval', 'rejected', 'approved'] as $status) {
            $this->appraisals[$userId][$status] = (int) DB::table('s_performance_appraisals')->insertGetId($common + [
                'status' => $status, 'recommendation' => $status === 'approved' ? 'promote' : 'exit', 'remarks' => $status === 'approved' ? 'Well earned' : 'REMARK-HIDDEN: consider exit',
            ]);
            $this->revisions[$userId][$status] = (int) DB::table('s_performance_compensation_revisions')->insertGetId($common + [
                'status' => $status, 'current_ctc' => 100000, 'proposed_ctc' => $status === 'approved' ? 110000 : 90000, 'increment_amount' => $status === 'approved' ? 10000 : -10000,
                'increment_pct' => $status === 'approved' ? 10 : -10, 'remarks' => $status === 'approved' ? null : 'REMARK-HIDDEN: proposed cut',
            ]);
        }
        foreach (['draft', 'pending_approval', 'rejected', 'approved', 'paid'] as $status) {
            $this->bonuses[$userId][$status] = (int) DB::table('s_performance_bonus_awards')->insertGetId($common + [
                'status' => $status, 'amount' => in_array($status, ['approved', 'paid'], true) ? 5000 : 99999,
            ]);
        }
    }

    /** @return array<string, array{0: class-string, 1: list<string>}> */
    public static function lists(): array
    {
        return [
            'appraisals'   => [PerformanceAppraisalController::class, ['approved']],
            'compensation' => [PerformanceCompensationController::class, ['approved']],
            'bonus'        => [PerformanceBonusController::class, ['approved', 'paid']],
        ];
    }

    /** @param array<string, mixed> $query */
    private function read(string $controller, int $caller, array $query = []): array
    {
        [$status, $body] = $this->asPerson($caller, $controller, 'index', 'GET', $query + ['per_page' => 100]);
        $this->assertSame(200, $status);

        return $body;
    }

    /** @param list<string> $finished */
    #[DataProvider('lists')]
    public function test_an_employee_reads_only_the_rows_that_are_decided(string $controller, array $finished): void
    {
        $body = $this->read($controller, $this->asha);

        $statuses = array_unique(array_column($body['data'], 'status'));
        sort($statuses);
        $this->assertSame($finished, $statuses);
        $this->assertCount(count($finished), $body['data']);
        $this->assertSame(count($finished), $body['pagination']['total'], 'the page count is not told about the rows that are held back');
        $this->assertStringNotContainsString('REMARK-HIDDEN', (string) json_encode($body));
        $this->assertStringNotContainsString('99999', (string) json_encode($body));
    }

    /** @param list<string> $finished */
    #[DataProvider('lists')]
    public function test_the_totals_above_the_list_are_counted_over_the_decided_rows_only(string $controller, array $finished): void
    {
        $summary = $this->read($controller, $this->asha)['summary'];

        $this->assertSame(count($finished), $summary['total']);
        foreach (['draft', 'pending_approval', 'rejected'] as $held) {
            $this->assertSame(0, $summary[$held], $held . ' is not told');
        }
        $this->assertSame(1, $summary['approved']);
    }

    public function test_the_money_totals_leave_out_the_rows_that_are_not_decided(): void
    {
        $pay = $this->read(PerformanceCompensationController::class, $this->asha)['summary'];
        $this->assertEquals(10000, $pay['total_increment'], 'the proposed cuts of the drafts do not pull the total down');
        $this->assertEquals(10, $pay['avg_increment_pct']);

        $bonus = $this->read(PerformanceBonusController::class, $this->asha)['summary'];
        $this->assertEquals(10000, $bonus['total_amount']);
        $this->assertSame(1, $bonus['paid']);
        $this->assertSame(1, $bonus['approved']);
    }

    #[DataProvider('lists')]
    public function test_asking_for_a_status_that_is_held_back_answers_nothing(string $controller): void
    {
        foreach (['draft', 'pending_approval', 'rejected'] as $held) {
            $body = $this->read($controller, $this->asha, ['status' => $held]);

            $this->assertSame([], $body['data'], 'status=' . $held);
            $this->assertSame(0, $body['pagination']['total']);
        }
    }

    #[DataProvider('lists')]
    public function test_hr_reads_every_row_of_the_organisation_including_their_own_undecided_ones(string $controller, array $finished): void
    {
        $this->rowsOf($this->hema);

        $body = $this->read($controller, $this->hema);

        $mine = array_values(array_filter($body['data'], fn (array $row) => $row['user_id'] === $this->hema));
        $ashas = array_values(array_filter($body['data'], fn (array $row) => $row['user_id'] === $this->asha));
        $this->assertGreaterThan(count($finished), count($mine), 'HR reads their own row while it is still being decided');
        $this->assertGreaterThan(count($finished), count($ashas), 'and Asha\'s');
        $this->assertContains('draft', array_column($ashas, 'status'));
        $this->assertSame(count($body['data']), $body['summary']['total']);
    }

    #[DataProvider('lists')]
    public function test_a_people_manager_is_held_to_the_rule_for_their_own_rows_only(string $controller, array $finished): void
    {
        $this->rowsOf($this->meera);

        $body = $this->read($controller, $this->meera);

        $this->assertSame([$this->meera], array_values(array_unique(array_column($body['data'], 'user_id'))), 'their own rows, as before');
        $statuses = array_unique(array_column($body['data'], 'status'));
        sort($statuses);
        $this->assertSame($finished, $statuses, 'and only the decided ones');
    }

    public function test_the_counts_on_the_sidebar_of_a_review_follow_who_is_asking(): void
    {
        // Asha reports to Meera: a manager who REACHES the person counts everything of the person (a manager who is only NAMED on the review does not: TeamScopeNamedManagerTest)
        DB::table('tbluser')->where('id', $this->asha)->update(['reporting_manager_id' => $this->meera]);

        $review = $this->review($this->asha, 'manager_review');

        [, $mine] = $this->asPerson($this->asha, PerformanceReviewController::class, 'show', arguments: ['id' => $review]);
        $this->assertSame(1, $mine['data']['counts']['compensation'], 'the person it is about: the decided revision only');
        $this->assertSame(2, $mine['data']['counts']['bonus'], 'approved and paid');

        foreach (['her manager' => $this->meera, 'HR' => $this->hema, 'an auditor' => $this->arun] as $who => $caller) {
            [, $theirs] = $this->asPerson($caller, PerformanceReviewController::class, 'show', arguments: ['id' => $review]);
            $this->assertSame(4, $theirs['data']['counts']['compensation'], $who . ' counts every revision of the person');
            $this->assertSame(5, $theirs['data']['counts']['bonus'], $who . ' counts every bonus of the person');
        }
    }

    // ── the activity feed: the entries about a row that is not decided ─────────────────────────────────────────────────────────────

    private function logEntry(string $subjectType, ?int $subjectId, int $reviewId, string $action, array $changes = [], ?int $actor = null): void
    {
        $actor ??= $this->hema;

        DB::table('s_performance_activity_log')->insert([
            'sub_institute_id' => self::ORG, 'user_id' => $actor, 'actor_name' => $actor === $this->hema ? 'Hema Test' : 'Meera Test', 'action' => $action, 'description' => $action . ' for Asha Test',
            'subject_type' => $subjectType, 'subject_id' => $subjectId, 'subject_name' => 'Asha Test', 'review_id' => $reviewId, 'cycle_id' => 1,
            'changes' => $changes === [] ? null : json_encode($changes), 'created_at' => '2026-12-05 10:00:00', 'updated_at' => '2026-12-05 10:00:00',
        ]);
    }

    public function test_the_feed_does_not_tell_a_person_about_a_decision_that_is_still_being_made_about_them(): void
    {
        $review = $this->review($this->asha, 'completed'); // completed, so the review's own entries are not what is under test
        $draftA = $this->appraisals[$this->asha]['draft'];
        $draftC = $this->revisions[$this->asha]['pending_approval'];
        $draftB = $this->bonuses[$this->asha]['rejected'];
        $this->logEntry('appraisal', $draftA, $review, 'updated_appraisal', [['field' => 'recommendation', 'label' => 'Recommendation', 'old' => 'retain', 'new' => 'exit']]);
        $this->logEntry('compensation', $draftC, $review, 'updated_compensation', [['field' => 'proposed_ctc', 'label' => 'Proposed CTC', 'old' => 100000, 'new' => 90000]]);
        $this->logEntry('bonus', $draftB, $review, 'created_bonus');
        $this->logEntry('appraisal', $this->appraisals[$this->asha]['approved'], $review, 'approved_appraisal');
        // an entry about a whole selection names no row; it carries no value and stays
        $this->logEntry('appraisal', null, $review, 'bulk_approve_appraisal');

        [, $asha] = $this->asPerson($this->asha, PerformanceActivityController::class, 'index', 'GET', ['review_id' => $review]);
        [, $hr] = $this->asPerson($this->hema, PerformanceActivityController::class, 'index', 'GET', ['review_id' => $review]);

        $this->assertEqualsCanonicalizing(['approved_appraisal', 'bulk_approve_appraisal'], array_column($asha['data'], 'action'));
        $this->assertSame(2, $asha['pagination']['total']);
        $this->assertCount(5, $hr['data'], 'HR reads every entry');
        $this->assertStringNotContainsString('exit', (string) json_encode($asha));
        $this->assertStringNotContainsString('90000', (string) json_encode($asha));

        // once the revision is approved the entries about it are hers to read
        DB::table('s_performance_compensation_revisions')->where('id', $draftC)->update(['status' => 'approved']);
        [, $later] = $this->asPerson($this->asha, PerformanceActivityController::class, 'index', 'GET', ['review_id' => $review]);
        $this->assertContains('updated_compensation', array_column($later['data'], 'action'));
    }

    public function test_the_options_of_the_feed_filters_follow_the_same_rule(): void
    {
        $review = $this->review($this->asha, 'completed');
        // the only entry by Meera is about a pay revision of Asha that is not decided; the entries by Hema are about a bonus that is not decided and an appraisal that is
        $this->logEntry('compensation', $this->revisions[$this->asha]['draft'], $review, 'updated_compensation', [], $this->meera);
        $this->logEntry('bonus', $this->bonuses[$this->asha]['draft'], $review, 'created_bonus');
        $this->logEntry('appraisal', $this->appraisals[$this->asha]['approved'], $review, 'approved_appraisal');

        [$status, $asha] = $this->asPerson($this->asha, PerformanceActivityController::class, 'filters');
        $this->assertSame(200, $status);
        $this->assertSame(['appraisal'], array_column($asha['data']['modules'], 'value'), 'no module that has nothing but undecided entries');
        $this->assertSame(['Hema Test'], array_column($asha['data']['actors'], 'label'), 'and nobody whose only entries are about what is undecided');

        [, $hr] = $this->asPerson($this->hema, PerformanceActivityController::class, 'filters');
        $this->assertEqualsCanonicalizing(['appraisal', 'bonus', 'compensation'], array_column($hr['data']['modules'], 'value'));
        $this->assertEqualsCanonicalizing(['Hema Test', 'Meera Test'], array_column($hr['data']['actors'], 'label'));
    }
}
