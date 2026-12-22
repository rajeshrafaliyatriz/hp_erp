<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Engine\ProcessCaller;
use App\Domain\Process\Engine\ProcessRunEngine;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `ProcessRunEngine::reconcile` and the scan command that runs it (Docs/platform-services/process-builder/CONTRACT.md section 4): the safety net that finds where a step and its
 * task disagree because a writer never told the engine, and puts it right in the direction the task side's own record says. A dry run writes nothing. A disabled assignee and a
 * deleted task are flagged for the process owner, once, never "fixed" by guessing. Nothing a person did is undone.
 */
class EngineReconcileTest extends TestCase
{
    use ProcessEngineScenarios;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpProcessScenarios();
    }

    protected function tearDown(): void
    {
        $this->tearDownProcessScenarios();
        parent::tearDown();
    }

    private function engine(): ProcessRunEngine
    {
        return app(ProcessRunEngine::class);
    }

    /** start -> a (Ann) -> b (Bob) -> end, started by the administrator. */
    private function chain(): int
    {
        return $this->startRun($this->published($this->makeProcess(
            ['start' => $this->n('start'), 'a' => $this->n('task', 'First', ['specific_user', $this->ann]), 'b' => $this->n('task', 'Second', ['specific_user', $this->bob]), 'end' => $this->n('end')],
            [['start', 'a'], ['a', 'b'], ['b', 'end']]
        )), $this->admin);
    }

    private function taskOf(int $run, string $node): int
    {
        return (int) $this->runStep($run, $node)->task_id;
    }

    /** Everything a reconcile could write, as one string so two snapshots compare by value. */
    private function snapshot(): string
    {
        return json_encode([
            DB::table('department_process_run_steps')->orderBy('id')->get(),
            DB::table('department_process_runs')->orderBy('id')->get(),
            DB::table('task')->orderBy('id')->get(),
            DB::table('department_process_run_events')->count(),
            DB::table('g2g_event')->count(),
            DB::table('task_management_notifications')->count(),
        ]);
    }

    public function test_a_task_finished_by_a_writer_that_never_told_the_engine_completes_its_step(): void
    {
        $run = $this->chain();
        $a = $this->taskOf($run, 'a');
        DB::table('task')->where('id', $a)->update(['status' => 'COMPLETED', 'updated_by' => $this->ann, 'updated_at' => now()]);

        $before = $this->snapshot();
        $report = $this->engine()->reconcile(null, 500, false);
        $this->assertSame($before, $this->snapshot(), 'a dry run writes nothing at all');
        $this->assertSame(['applied' => false, 'examined' => 1, 'drift' => 1, 'fixed' => 0], array_intersect_key($report, array_flip(['applied', 'examined', 'drift', 'fixed'])));
        $this->assertSame(['task_done_step_open' => 1], $report['counts']);
        $this->assertSame([['run_id' => $run, 'run_step_id' => (int) $this->runStep($run, 'a')->id, 'node' => 'a', 'kind' => 'task_done_step_open', 'fixed' => false]], $report['findings']);

        $report = $this->engine()->reconcile(null, 500, true);

        $this->assertSame(1, $report['fixed']);
        $step = $this->runStep($run, 'a');
        $this->assertSame('completed', $step->status);
        $this->assertSame($this->ann, (int) $step->completed_by, 'by whoever last touched the task');
        $this->assertSame('in_progress', $this->runStep($run, 'b')->status, 'and the run went on');
        $this->assertSame(0, $this->engine()->reconcile(null, 500, true)['drift'], 'nothing left to put right');
    }

    public function test_a_step_completed_where_the_task_never_followed_finishes_the_task_as_the_person_who_did_it(): void
    {
        $run = $this->chain();
        $a = $this->taskOf($run, 'a');
        // the run view committed the step and then the task move was lost; nobody has touched the task since
        DB::table('department_process_run_steps')->where('id', $this->runStep($run, 'a')->id)->update(['status' => 'completed', 'completed_by' => $this->ann, 'completed_at' => '2026-12-08 09:05:00']);

        $before = $this->snapshot();
        $dry = $this->engine()->reconcile(null, 500, false);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(['step_done_task_open' => 1], $dry['counts']);

        $this->assertSame(1, $this->engine()->reconcile(null, 500, true)['fixed']);

        $task = DB::table('task')->where('id', $a)->first();
        $this->assertSame('COMPLETED', $task->status);
        $this->assertSame($this->ann, (int) $task->updated_by);
        $this->assertSame('completed', $this->runStep($run, 'a')->status);
    }

    public function test_a_task_a_person_reopened_reopens_its_step_and_is_never_finished_again_behind_their_back(): void
    {
        $run = $this->chain();
        $a = $this->taskOf($run, 'a');
        DB::table('department_process_run_steps')->where('id', $this->runStep($run, 'a')->id)->update(['status' => 'completed', 'completed_by' => $this->ann, 'completed_at' => '2026-12-08 08:50:00']);
        DB::table('task')->where('id', $a)->update(['status' => 'IN-PROGRESS', 'updated_by' => $this->ann, 'updated_at' => '2026-12-08 08:55:00']);   // touched AFTER the step was completed

        $this->assertSame(['task_reopened_step_done' => 1], $this->engine()->reconcile(null, 500, false)['counts']);
        $this->engine()->reconcile(null, 500, true);

        $this->assertSame('IN-PROGRESS', DB::table('task')->where('id', $a)->value('status'), 'the person\'s reopen stands');
        $step = $this->runStep($run, 'a');
        $this->assertSame('in_progress', $step->status);
        $this->assertNull($step->completed_by);
    }

    public function test_an_assignee_changed_on_one_side_only_is_put_back_to_what_the_process_says(): void
    {
        $run = $this->chain();
        $a = $this->taskOf($run, 'a');
        DB::table('task')->where('id', $a)->update(['task_allocated_to' => $this->cat]);   // somebody gave the task away outside the process

        $this->assertSame(['assignee_mismatch' => 1], $this->engine()->reconcile(null, 500, false)['counts']);
        $this->assertSame($this->cat, (int) DB::table('task')->where('id', $a)->value('task_allocated_to'), 'dry run');

        $this->engine()->reconcile(null, 500, true);

        $this->assertSame($this->ann, (int) DB::table('task')->where('id', $a)->value('task_allocated_to'));
        $this->assertSame($this->ann, (int) $this->runStep($run, 'a')->assignee_user_id);
    }

    public function test_a_deleted_task_and_a_disabled_assignee_are_flagged_once_and_nothing_is_decided_for_the_owner(): void
    {
        $run = $this->chain();
        DB::table('task')->where('id', $this->taskOf($run, 'a'))->update(['deleted_at' => now()]);

        $first = $this->engine()->reconcile(null, 500, true);
        $this->assertSame(['task_deleted' => 1], $first['counts']);
        $this->assertSame(1, $first['fixed']);
        $flag = DB::table('department_process_run_events')->where('event_type', 'process.step.attention')->get();
        $this->assertCount(1, $flag);
        $this->assertPayloadHas(['reason' => 'task_deleted', 'step_node_key' => 'a', 'assignee' => $this->ann], json_decode($flag[0]->payload, true));
        $this->assertSame('in_progress', $this->runStep($run, 'a')->status, 'the step is not completed for them');

        $second = $this->engine()->reconcile(null, 500, true);
        $this->assertSame(1, $second['drift'], 'still a problem');
        $this->assertSame(0, $second['fixed'], 'but already flagged');
        $this->assertSame(1, DB::table('department_process_run_events')->where('event_type', 'process.step.attention')->count());

        $this->complete($run, 'a', $this->ann)->assertOk();   // Bob's turn now
        DB::table('tbluser')->where('id', $this->bob)->update(['status' => 0]);   // and then he leaves, with his step in progress
        $report = $this->engine()->reconcile(null, 500, true);
        $this->assertSame(['assignee_not_active' => 1], $report['counts']);
        $this->assertSame(2, DB::table('department_process_run_events')->where('event_type', 'process.step.attention')->count());
        $this->assertSame('in_progress', $this->runStep($run, 'b')->status);
        $this->assertSame($this->bob, (int) $this->runStep($run, 'b')->assignee_user_id, 'nobody was swapped in');
    }

    public function test_a_step_that_never_got_its_task_gets_it_once_a_school_year_exists_and_is_flagged_while_none_does(): void
    {
        DB::table('academic_year')->delete();
        $run = $this->chain();
        $this->assertNull($this->runStep($run, 'a')->task_id);

        $stillNone = $this->engine()->reconcile(null, 500, true);
        $this->assertSame(['task_missing' => 1], $stillNone['counts']);
        $this->assertSame(0, $stillNone['fixed']);
        $this->assertSame([], $this->tasks(), 'never the calendar year');
        $this->assertSame(1, DB::table('department_process_run_events')->where('event_type', 'process.step.attention')->count(), 'one flag, however often it is looked at');

        DB::table('academic_year')->insert(['syear' => '2025', 'sub_institute_id' => $this->T, 'title' => 'AY 25-26', 'start_date' => '2025-04-01', 'end_date' => '2027-03-31']);
        $this->assertSame(['task_missing' => 1], $this->engine()->reconcile(null, 500, false)['counts']);
        $this->assertSame([], $this->tasks(), 'a dry run raises nothing');

        $this->assertSame(1, $this->engine()->reconcile(null, 500, true)['fixed']);

        $task = $this->tasks()[0];
        $this->assertSame((int) $task->id, $this->taskOf($run, 'a'));
        $this->assertSame($this->ann, (int) $task->task_allocated_to);
        $this->assertSame('2025', (string) $task->SYEAR);
        $this->assertSame($this->admin, (int) $task->task_allocated);
        $this->assertSame(0, $this->engine()->reconcile(null, 500, true)['drift']);
        $this->assertCount(1, $this->tasks(), 'once');
    }

    public function test_a_decision_finished_in_a_writer_that_could_not_ask_for_its_outcome_is_flagged_not_guessed(): void
    {
        $run = $this->startRun($this->published($this->makeProcess(
            [
                'start' => $this->n('start'), 'd' => $this->n('decision', 'Offer the job?', ['specific_user', $this->ann]),
                'yes' => $this->n('task', 'Yes', ['specific_user', $this->bob]), 'no' => $this->n('task', 'No', ['specific_user', $this->cat]), 'end' => $this->n('end'),
            ],
            [['start', 'd'], ['d', 'yes', 'Yes'], ['d', 'no', 'No'], ['yes', 'end'], ['no', 'end']]
        )), $this->admin);
        DB::table('task')->where('id', $this->taskOf($run, 'd'))->update(['status' => 'COMPLETED', 'updated_by' => $this->ann, 'updated_at' => now()]);

        $report = $this->engine()->reconcile(null, 500, true);

        $this->assertSame(['task_done_step_open' => 1], $report['counts']);
        $this->assertSame(0, $report['fixed']);
        $this->assertSame('in_progress', $this->runStep($run, 'd')->status, 'which way it goes is a person\'s call');
        $this->assertNull($this->runStep($run, 'yes'));
        $flag = DB::table('department_process_run_events')->where('event_type', 'process.step.attention')->get();
        $this->assertSame('needs_outcome', json_decode($flag[0]->payload, true)['reason']);
        $this->engine()->reconcile(null, 500, true);
        $this->assertCount(1, DB::table('department_process_run_events')->where('event_type', 'process.step.attention')->get());
    }

    public function test_only_runs_that_are_going_are_examined_and_a_step_nobody_holds_is_not_drift(): void
    {
        $this->startRun($this->published($this->makeProcess(
            ['start' => $this->n('start'), 'r' => $this->n('task', 'For HR', ['role', 'hr']), 'end' => $this->n('end')],
            [['start', 'r'], ['r', 'end']]
        )), $this->admin);
        $this->assertSame(0, $this->engine()->reconcile(null, 500, true)['drift'], 'waiting to be taken is not drift');

        $run = $this->chain();
        $a = $this->taskOf($run, 'a');
        $this->engine()->cancelRun($this->T, $run, new ProcessCaller($this->admin, $this->T));
        DB::table('task')->where('id', $a)->update(['status' => 'PENDING', 'task_allocated_to' => $this->cat]);   // whatever happened to it afterwards

        $report = $this->engine()->reconcile(null, 500, true);
        $this->assertSame(0, $report['drift'], 'a cancelled run is history');
        $this->assertSame('cancelled', $this->runStep($run, 'a')->status);
    }

    public function test_finished_steps_with_finished_tasks_do_not_use_up_the_limit_the_newest_drift_is_looked_at_first(): void
    {
        $run = $this->startRun($this->published($this->makeProcess(
            [
                'start' => $this->n('start'), 'a' => $this->n('task', 'One', ['specific_user', $this->ann]), 'b' => $this->n('task', 'Two', ['specific_user', $this->bob]),
                'c' => $this->n('task', 'Three', ['specific_user', $this->cat]), 'd' => $this->n('task', 'Four', ['specific_user', $this->dan]), 'end' => $this->n('end'),
            ],
            [['start', 'a'], ['a', 'b'], ['b', 'c'], ['c', 'd'], ['d', 'end']]
        )), $this->admin);
        foreach (['a' => $this->ann, 'b' => $this->bob, 'c' => $this->cat] as $node => $person) {
            $this->complete($run, $node, $person)->assertOk();
        }
        DB::table('task')->where('id', $this->taskOf($run, 'd'))->update(['task_allocated_to' => $this->hr]);   // the only thing wrong, on the newest step

        $report = $this->engine()->reconcile(null, 3, false);

        $this->assertSame(1, $report['examined'], 'three finished steps with finished tasks were not even looked at, though there was room for them');
        $this->assertSame(['assignee_mismatch' => 1], $report['counts']);
        $this->assertSame('d', $report['findings'][0]['node']);

        // two open steps that have both drifted, room for one: the newest is the one looked at
        $both = $this->startRun($this->published($this->makeProcess(
            ['start' => $this->n('start'), 'p' => $this->n('task', 'P', ['specific_user', $this->ann]), 'q' => $this->n('task', 'Q', ['specific_user', $this->bob]), 'end' => $this->n('end')],
            [['start', 'p'], ['start', 'q'], ['p', 'end'], ['q', 'end']]
        )), $this->admin);
        foreach (['p', 'q'] as $node) {
            DB::table('task')->where('id', $this->taskOf($both, $node))->update(['task_allocated_to' => $this->hr]);
        }
        DB::table('task')->where('id', $this->taskOf($run, 'd'))->update(['task_allocated_to' => $this->dan]);   // d is right again

        $newest = $this->engine()->reconcile(null, 1, false);
        $this->assertSame(1, $newest['examined']);
        $this->assertSame('q', $newest['findings'][0]['node']);
    }

    public function test_it_can_be_limited_to_one_organisation_and_to_a_number_of_steps(): void
    {
        $run = $this->chain();
        DB::table('task')->where('id', $this->taskOf($run, 'a'))->update(['task_allocated_to' => $this->cat]);

        $this->assertSame(0, $this->engine()->reconcile($this->OTHER_T, 500, true)['examined'], 'another organisation sees none of it');
        $this->assertSame(0, $this->engine()->reconcile($this->OTHER_T, 500, true)['drift']);
        $this->assertSame($this->cat, (int) DB::table('task')->where('id', $this->taskOf($run, 'a'))->value('task_allocated_to'));

        $this->assertSame(1, $this->engine()->reconcile($this->T, 1, false)['examined']);
        $this->assertSame(1, $this->engine()->reconcile($this->T, 500, false)['drift']);
    }

    public function test_the_scan_command_runs_it_and_a_report_only_run_changes_nothing(): void
    {
        $run = $this->chain();
        $a = $this->taskOf($run, 'a');
        DB::table('task')->where('id', $a)->update(['status' => 'COMPLETED', 'updated_by' => $this->ann, 'updated_at' => now()]);

        $before = $this->snapshot();
        Artisan::call('process-runs:scan-due', ['--report-only' => true]);
        $this->assertStringContainsString('Reconciled: 1 step(s) examined, 1 where a step and its task disagreed, 0 put right (report only).', Artisan::output());
        $this->assertSame($before, $this->snapshot());

        Artisan::call('process-runs:scan-due');
        $this->assertStringContainsString('Reconciled: 1 step(s) examined, 1 where a step and its task disagreed, 1 put right.', Artisan::output());
        $this->assertSame('completed', $this->runStep($run, 'a')->status);
        $this->assertSame('in_progress', $this->runStep($run, 'b')->status);
    }
}
