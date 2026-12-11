<?php

namespace Tests\Feature;

use App\Services\Competency\TaskEvidenceRecorder;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsEvidenceWorld;
use Tests\Support\BuildsTaskEvidenceWorld;
use Tests\TestCase;

/**
 * Track EV-C (7 Dec 2026): a task as competency evidence, through ONE recorder. Regression test 10 of the audit (tasks):
 *
 *   linked and completed          = one `recorded` row, counts nothing
 *   approved by another person    = `verified`
 *   approved by the assignee      = NOT verified (a person never verifies their own task)
 *   re-approval                   = one row
 *   reopened or sent back         = `withdrawn`, and re-completing makes it `recorded` again
 *   unlinked task                 = nothing
 *   rule on (the owner-approved default) = three verified tasks write a level
 *   rule on, 3 verified tasks     = min(link level, 4), never lowers, never over a manual rating, never 5
 *
 * Which KIND of check: unit/feature tests against the in-memory database, the recorder called directly. The hooks in the status writer and the approve route are
 * TaskEvidenceHooksTest; the link endpoints TaskCompetencyLinkEndpointsTest.
 */
class TaskEvidenceRecorderTest extends TestCase
{
    use BuildsEvidenceWorld;
    use BuildsTaskEvidenceWorld;

    private const ASSIGNEE = 40;
    private const MANAGER = 29;

    /** @var list<int> kasba item ids of competency 5 */
    private array $items;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildEvidenceBase();
        $this->buildEvidenceTable(true);
        $this->buildTaskLinkTable();
        $this->buildTaskWorld();
        $this->items = $this->evCompetency(5, 'Report writing', [1, 1]);
    }

    private function recorder(): TaskEvidenceRecorder
    {
        return app(TaskEvidenceRecorder::class);
    }

    /** A completed task linked to competency 5 at $level. */
    private function doneTask(int $id, ?int $level = 3, int $assignee = self::ASSIGNEE, int $competency = 5, int $tenant = self::ET): int
    {
        $this->tkTask($id, $assignee, $tenant, 'COMPLETED');
        $this->tkLink($id, $competency, $level, $tenant);

        return $id;
    }

    public function test_a_completed_linked_task_is_one_recorded_row_for_the_assignee_and_counts_for_nothing(): void
    {
        $this->doneTask(101);

        $result = $this->recorder()->recordCompleted(self::ET, 101, self::ASSIGNEE);

        $rows = $this->tkEvidence(self::ASSIGNEE);
        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame(1, $result['rows']);
        $this->assertSame('recorded', $row->verification);
        $this->assertSame(self::ASSIGNEE, (int) $row->user_id, 'the person is the assignee');
        $this->assertSame(101, (int) $row->source_id);
        $this->assertSame(101, (int) $row->task_id);
        $this->assertSame(5, (int) $row->competency_id);
        $this->assertSame('positive', $row->direction);
        $this->assertNull($row->verified_by);
        $this->assertNull($row->verified_at);
        $this->assertSame(0, DB::table('competency_kasba_rating')->count(), 'completing a task moves no level');
    }

    public function test_a_task_with_no_link_writes_nothing(): void
    {
        $this->tkTask(102, self::ASSIGNEE, self::ET, 'COMPLETED');

        $this->assertSame(0, $this->recorder()->recordCompleted(self::ET, 102, self::ASSIGNEE)['rows']);
        $this->assertSame(0, $this->recorder()->recordApproved(self::ET, 102, self::MANAGER)['rows']);
        $this->assertSame(0, DB::table('competency_evidence')->count());
    }

    public function test_a_removed_link_writes_nothing(): void
    {
        $this->tkTask(103, self::ASSIGNEE, self::ET, 'COMPLETED');
        $this->tkLink(103, 5, 3, self::ET, 'manual', '2026-12-02 10:00:00');

        $this->assertSame(0, $this->recorder()->recordCompleted(self::ET, 103, self::ASSIGNEE)['rows']);
        $this->assertSame(0, DB::table('competency_evidence')->count());
    }

    public function test_approval_by_another_person_verifies_and_names_who_and_when(): void
    {
        $this->doneTask(101);
        $this->recorder()->recordCompleted(self::ET, 101, self::ASSIGNEE);

        $this->recorder()->recordApproved(self::ET, 101, self::MANAGER, '2026-12-05 10:00:00');

        $row = $this->tkEvidence(self::ASSIGNEE)->first();
        $this->assertCount(1, $this->tkEvidence(self::ASSIGNEE), 'the same row, now verified');
        $this->assertSame('verified', $row->verification);
        $this->assertSame(self::MANAGER, (int) $row->verified_by);
        $this->assertSame('2026-12-05 10:00:00', substr((string) $row->verified_at, 0, 19));
        $this->assertSame('task_approved', $row->outcome);
    }

    public function test_an_approval_with_no_earlier_completion_row_still_writes_one_verified_row(): void
    {
        $this->doneTask(101);

        $this->recorder()->recordApproved(self::ET, 101, self::MANAGER);

        $rows = $this->tkEvidence(self::ASSIGNEE);
        $this->assertCount(1, $rows);
        $this->assertSame('verified', $rows[0]->verification);
    }

    public function test_a_person_never_verifies_their_own_task(): void
    {
        $this->doneTask(101);

        $result = $this->recorder()->recordApproved(self::ET, 101, self::ASSIGNEE);

        $row = $this->tkEvidence(self::ASSIGNEE)->first();
        $this->assertSame('recorded', $row->verification, 'approved by the person who did the work: nobody checked it');
        $this->assertNull($row->verified_by);
        $this->assertStringContainsString('the person themselves', (string) $row->applied_note);
        $this->assertSame(0, $result['verified']);
    }

    public function test_a_second_approval_is_still_one_row_and_a_third_task_is_a_third_row(): void
    {
        $this->doneTask(101);
        $this->recorder()->recordApproved(self::ET, 101, self::MANAGER, '2026-12-05 10:00:00');
        $this->recorder()->recordApproved(self::ET, 101, self::MANAGER, '2026-12-05 10:00:01');
        $this->recorder()->recordCompleted(self::ET, 101, self::ASSIGNEE);   // a late replay of the completion must not downgrade a verified row

        $this->assertCount(1, $this->tkEvidence(self::ASSIGNEE));
        $this->assertSame('verified', $this->tkEvidence(self::ASSIGNEE)->first()->verification);

        $this->doneTask(102);
        $this->recorder()->recordApproved(self::ET, 102, self::MANAGER);
        $this->assertCount(2, $this->tkEvidence(self::ASSIGNEE), 'another task is another row');
    }

    public function test_two_linked_competencies_make_two_rows(): void
    {
        $this->evCompetency(6, 'Planning', [1]);
        $this->doneTask(101);
        $this->tkLink(101, 6, null);

        $this->recorder()->recordApproved(self::ET, 101, self::MANAGER);

        $this->assertSame([5, 6], $this->tkEvidence(self::ASSIGNEE)->pluck('competency_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_reopening_withdraws_and_completing_again_records_again_and_withdrawn_rows_are_kept(): void
    {
        $this->doneTask(101);
        $this->recorder()->recordApproved(self::ET, 101, self::MANAGER);

        $this->assertSame(1, $this->recorder()->withdraw(self::ET, 101, 'The task was reopened.'));
        $row = $this->tkEvidence(self::ASSIGNEE)->first();
        $this->assertSame('withdrawn', $row->verification, 'nothing is deleted');
        $this->assertSame('The task was reopened.', $row->applied_note);

        $this->assertSame(0, $this->recorder()->withdraw(self::ET, 101, 'again'), 'a withdrawn row is not withdrawn twice');

        $this->recorder()->recordCompleted(self::ET, 101, self::ASSIGNEE);
        $again = $this->tkEvidence(self::ASSIGNEE);
        $this->assertCount(1, $again);
        $this->assertSame('recorded', $again[0]->verification, 'finished again: recorded, not yet verified');
        $this->assertNull($again[0]->verified_by);
    }

    public function test_the_default_rule_is_on_so_three_verified_tasks_write_evidence_and_level(): void
    {
        foreach ([101, 102, 103] as $id) {
            $this->doneTask($id, 3);
            $this->recorder()->recordApproved(self::ET, $id, self::MANAGER);
        }

        $this->assertSame(2, DB::table('competency_kasba_rating')->count());
        $last = $this->tkEvidence(self::ASSIGNEE)->last();
        $this->assertSame(3, (int) $last->level_allowed);
        $this->assertSame('task_verified_level', $last->rule_key);
        $this->assertNotEmpty($last->applied_note);
    }

    public function test_with_the_rule_on_the_third_verified_task_writes_the_link_level_as_a_task_rating_by_the_verifier(): void
    {
        $this->tkSettings(['task_moves_level' => true]);

        foreach ([101, 102] as $id) {
            $this->doneTask($id, 3);
            $this->recorder()->recordApproved(self::ET, $id, self::MANAGER);
        }
        $this->assertSame(0, DB::table('competency_kasba_rating')->count(), 'two of three: nothing yet');
        $this->assertSame('task_not_enough_verified', $this->tkEvidence(self::ASSIGNEE)->last()->rule_key);

        $this->doneTask(103, 3);
        $this->recorder()->recordApproved(self::ET, 103, self::MANAGER);

        foreach ($this->items as $item) {
            $rating = $this->evRatingOf(self::ASSIGNEE, $item);
            $this->assertNotNull($rating, 'every item of the competency moved');
            $this->assertSame(3, (int) $rating->rating);
            $this->assertSame('task_verified', $rating->source);
            $this->assertSame(self::MANAGER, (int) $rating->assessor_id, 'the verifier, never the person themselves');
            $this->assertSame(103, (int) $rating->source_ref_id);
        }
        $row = $this->tkEvidence(self::ASSIGNEE, 5)->last();
        $this->assertSame(3, (int) $row->level_allowed);
        $this->assertSame('task_verified_level', $row->rule_key);

        // the same approval again changes nothing
        $history = DB::table('competency_rating_history')->count();
        $this->recorder()->recordApproved(self::ET, 103, self::MANAGER);
        $this->assertSame($history, DB::table('competency_rating_history')->count());
    }

    public function test_a_task_never_raises_anyone_above_advanced_whatever_the_link_says(): void
    {
        $this->tkSettings(['task_moves_level' => true, 'task_min_verified' => 1]);
        $this->doneTask(101, 5);   // a link that says 5 (the endpoint refuses to store it; a hand-written row must still be capped)

        $this->recorder()->recordApproved(self::ET, 101, self::MANAGER);

        $this->assertSame(4, (int) $this->evRatingOf(self::ASSIGNEE, $this->items[0])->rating);
    }

    public function test_a_link_with_no_level_shows_strength_and_writes_no_level(): void
    {
        $this->tkSettings(['task_moves_level' => true, 'task_min_verified' => 1]);
        $this->doneTask(101, null);

        $this->recorder()->recordApproved(self::ET, 101, self::MANAGER);

        $this->assertSame(0, DB::table('competency_kasba_rating')->count());
        $this->assertSame('task_no_link_level', $this->tkEvidence(self::ASSIGNEE)->first()->rule_key);
    }

    public function test_it_never_lowers_a_level_and_says_so(): void
    {
        $this->tkSettings(['task_moves_level' => true, 'task_min_verified' => 1]);
        $this->evRate(self::ASSIGNEE, $this->items[0], 4, 'lms_quiz');
        $this->evRate(self::ASSIGNEE, $this->items[1], 4, 'lms_quiz');
        $this->doneTask(101, 2);

        $this->recorder()->recordApproved(self::ET, 101, self::MANAGER);

        $this->assertSame(4, (int) $this->evRatingOf(self::ASSIGNEE, $this->items[0])->rating);
        $this->assertSame('lms_quiz', $this->evRatingOf(self::ASSIGNEE, $this->items[0])->source, 'untouched');
        $this->assertStringContainsString('never lowers', (string) $this->tkEvidence(self::ASSIGNEE)->first()->applied_note);
    }

    public function test_it_never_replaces_a_rating_a_person_set(): void
    {
        $this->tkSettings(['task_moves_level' => true, 'task_min_verified' => 1]);
        $this->evRate(self::ASSIGNEE, $this->items[0], 2, 'manual');
        $this->evRate(self::ASSIGNEE, $this->items[1], 2, 'manual');
        $this->doneTask(101, 4);

        $this->recorder()->recordApproved(self::ET, 101, self::MANAGER);

        $this->assertSame(2, (int) $this->evRatingOf(self::ASSIGNEE, $this->items[0])->rating);
        $this->assertSame('manual', $this->evRatingOf(self::ASSIGNEE, $this->items[0])->source);
        $this->assertStringContainsString('a person set was kept', (string) $this->tkEvidence(self::ASSIGNEE)->first()->applied_note);
    }

    public function test_only_verified_tasks_inside_the_window_count(): void
    {
        $this->tkSettings(['task_moves_level' => true, 'task_min_verified' => 2, 'task_window_days' => 30]);
        $this->doneTask(101, 3);
        $this->recorder()->recordApproved(self::ET, 101, self::MANAGER, now()->subDays(60)->toDateTimeString());
        $this->doneTask(102, 3);
        $this->recorder()->recordApproved(self::ET, 102, self::MANAGER, now()->subDays(2)->toDateTimeString());

        $this->assertSame(0, DB::table('competency_kasba_rating')->count(), 'one old, one new: one inside the window is not two');

        $this->doneTask(103, 3);
        $this->recorder()->recordApproved(self::ET, 103, self::MANAGER, now()->toDateTimeString());
        $this->assertSame(3, (int) $this->evRatingOf(self::ASSIGNEE, $this->items[0])->rating);
    }

    public function test_a_withdrawn_task_no_longer_counts_toward_the_level(): void
    {
        $this->tkSettings(['task_moves_level' => true, 'task_min_verified' => 2]);
        $this->doneTask(101, 3);
        $this->recorder()->recordApproved(self::ET, 101, self::MANAGER);
        $this->recorder()->withdraw(self::ET, 101, 'The task was reopened.');
        $this->doneTask(102, 3);
        $this->recorder()->recordApproved(self::ET, 102, self::MANAGER);

        $this->assertSame(0, DB::table('competency_kasba_rating')->count(), 'one verified task is not two');
    }

    public function test_an_archived_competency_records_evidence_but_never_a_level(): void
    {
        $this->tkSettings(['task_moves_level' => true, 'task_min_verified' => 1]);
        $this->evCompetency(7, 'Retired skill', [1], self::ET, \App\Support\Competency\CompetencyArchive::MARKER);   // archived is stored as the review state 'Cancelled'
        $this->doneTask(101, 3, self::ASSIGNEE, 7);

        $this->recorder()->recordApproved(self::ET, 101, self::MANAGER);

        $this->assertSame('verified', $this->tkEvidence(self::ASSIGNEE, 7)->first()->verification);
        $this->assertSame(0, DB::table('competency_kasba_rating')->count());
        $this->assertSame('competency_not_usable', $this->tkEvidence(self::ASSIGNEE, 7)->first()->rule_key);
    }

    public function test_a_task_of_another_organisation_is_not_found_by_this_organisations_id(): void
    {
        $this->doneTask(201, 3, self::ASSIGNEE, 5, self::EO);   // a task and link of the OTHER organisation

        $this->assertSame(0, $this->recorder()->recordCompleted(self::ET, 201, self::ASSIGNEE)['rows']);
        $this->assertSame(0, $this->recorder()->recordApproved(self::ET, 201, self::MANAGER)['rows']);
        $this->assertSame(0, DB::table('competency_evidence')->count());

        // and the other organisation's own call works and writes under ITS organisation
        $this->assertSame(1, $this->recorder()->recordCompleted(self::EO, 201, self::ASSIGNEE)['rows']);
        $this->assertSame(self::EO, (int) DB::table('competency_evidence')->value('sub_institute_id'));
    }

    public function test_verified_tasks_of_another_organisation_do_not_count_toward_this_organisations_level(): void
    {
        $this->tkSettings(['task_moves_level' => true, 'task_min_verified' => 2]);
        $this->evCompetency(55, 'Elsewhere', [1], self::EO);
        // one verified task here and one verified task of the SAME person id there: two in all, one in each organisation
        $this->doneTask(101, 3);
        $this->recorder()->recordApproved(self::ET, 101, self::MANAGER);
        $this->doneTask(301, 3, self::ASSIGNEE, 55, self::EO);
        $this->recorder()->recordApproved(self::EO, 301, self::MANAGER);

        $this->assertSame(0, DB::table('competency_kasba_rating')->count(), 'one task here, one task there: still one here');
    }

    public function test_a_link_row_of_another_organisation_that_names_the_same_task_id_does_not_lift_the_level(): void
    {
        // the two task id spaces (audit hazard H6): every join carries the organisation on BOTH sides
        $this->tkSettings(['task_moves_level' => true, 'task_min_verified' => 1]);
        $this->doneTask(101, 3);
        $this->tkLink(101, 5, 4, self::EO);   // another organisation's row for the same task id and competency id, at a higher level

        $this->recorder()->recordApproved(self::ET, 101, self::MANAGER);

        $this->assertSame(3, (int) $this->evRatingOf(self::ASSIGNEE, $this->items[0])->rating, 'this organisation\'s own link says 3');
        $this->assertSame(self::ET, (int) $this->tkEvidence(self::ASSIGNEE)->first()->sub_institute_id);
    }

    public function test_a_task_with_nobody_assigned_credits_nobody(): void
    {
        $this->tkTask(104, 40, self::ET, 'COMPLETED', ['task_allocated_to' => null]);
        $this->tkLink(104, 5, 3);

        $this->assertSame(0, $this->recorder()->recordCompleted(self::ET, 104, 41)['rows']);
        $this->assertSame(0, DB::table('competency_evidence')->count());
    }

    public function test_the_hook_entry_points_never_throw_and_say_why_in_the_log_when_the_database_fails(): void
    {
        $this->doneTask(101);
        \Illuminate\Support\Facades\Schema::drop('task');   // every read of the task now fails with a database error

        \Illuminate\Support\Facades\Log::spy();

        $this->recorder()->afterCompleted(self::ET, 101, self::ASSIGNEE);
        $this->recorder()->afterApproved(self::ET, 101, self::MANAGER);
        $this->recorder()->afterWithdrawn(self::ET, 101, 'x');
        $this->recorder()->afterLinksChanged(self::ET, 101);

        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(fn ($message) => $message === 'task evidence not recorded')->atLeast()->times(3);
    }

    public function test_reconcile_follows_the_latest_approval_event_and_ignores_a_stamp_nobody_verified(): void
    {
        $this->doneTask(101);
        // the legacy screen stamps approved_by with no event (hazard H8): it is not a verification
        DB::table('task')->where('id', 101)->update(['approve_status' => 'approved', 'approved_by' => self::MANAGER, 'approved_on' => '2026-12-04 10:00:00']);

        $this->recorder()->reconcile(self::ET, 101, false);
        $this->assertSame('recorded', $this->tkEvidence(self::ASSIGNEE)->first()->verification);

        // the approve route's event is the verifier
        $this->tkApprovalEvent(101, self::ASSIGNEE, self::MANAGER, 'task.approved', '2026-12-05 10:00:00');
        $this->recorder()->reconcile(self::ET, 101, false);
        $row = $this->tkEvidence(self::ASSIGNEE)->first();
        $this->assertSame('verified', $row->verification);
        $this->assertSame(self::MANAGER, (int) $row->verified_by);

        // sent back afterwards: the later event wins and the task is no longer evidence
        $this->tkApprovalEvent(101, self::ASSIGNEE, self::MANAGER, 'task.rejected', '2026-12-06 10:00:00');
        DB::table('task')->where('id', 101)->update(['status' => 'ON HOLD']);
        $this->recorder()->reconcile(self::ET, 101, false);
        $this->assertSame('withdrawn', $this->tkEvidence(self::ASSIGNEE)->first()->verification);
    }

    public function test_a_reconcile_dry_run_writes_nothing(): void
    {
        $this->doneTask(101);

        $plan = $this->recorder()->reconcile(self::ET, 101, false, true);

        $this->assertSame(0, DB::table('competency_evidence')->count());
        $this->assertSame('created', $plan['plan'][0]['action']);
        $this->assertSame('recorded', $plan['plan'][0]['verification']);
    }
}
