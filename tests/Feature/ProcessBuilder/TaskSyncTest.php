<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Engine\ProcessCaller;
use App\Domain\Process\Engine\ProcessRunEngine;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskExecutionApprovalWorkflow;
use App\Services\TaskManagement\TaskStatusWriter;
use App\Services\Competency\TaskEvidenceRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Task Management is the one place "done" is recorded (Docs/platform-services/process-builder/CONTRACT.md section 4): finishing a step's task in My Tasks advances the run;
 * finishing the step in the run view finishes its task as the person; neither side echoes the other; a task that needs a decision's outcome is not finished in My Tasks;
 * a step's task cannot be deleted or repeated by hand; a reopened task reopens its step; and a fault in all of this never stops a person finishing their task.
 *
 * Every test runs TWICE, with linked tasks on and off: the engine finds a step by `run_steps.task_id`, not by a `task_links` row, so the sync must not depend on the switch.
 * Through the real My Tasks route, the real status writer and the real linked-task service, on the in-memory database.
 */
class TaskSyncTest extends TestCase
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

    /** @return array<string, array{0: bool}> */
    public static function theSwitch(): array
    {
        return ['linked tasks on' => [true], 'linked tasks off' => [false]];
    }

    private function linked(bool $on): void
    {
        config(['task_links.enabled' => $on]);
        LinkedTaskService::forgetTableCache();
    }

    /** start -> a (Ann) -> b (Bob) -> end, started by the administrator. @return array{0: int, 1: int} [run, process] */
    private function chain(): array
    {
        $p = $this->published($this->makeProcess(
            ['start' => $this->n('start'), 'a' => $this->n('task', 'First', ['specific_user', $this->ann]), 'b' => $this->n('task', 'Second', ['specific_user', $this->bob]), 'end' => $this->n('end')],
            [['start', 'a'], ['a', 'b'], ['b', 'end']]
        ));

        return [$this->startRun($p, $this->admin), $p];
    }

    private function taskOf(int $run, string $node): int
    {
        return (int) $this->runStep($run, $node)->task_id;
    }

    private function done(int $taskId, int $as, string $status = 'COMPLETED')
    {
        return $this->api('PATCH', "my-tasks/{$taskId}/status", $as, ['status' => $status, 'remarks' => 'Done']);
    }

    // ── a step's task exists, with the switch on or off ───────────────────────────────────────

    #[DataProvider('theSwitch')]
    public function test_a_step_a_person_does_always_has_a_task_and_the_step_knows_it(bool $on): void
    {
        $this->linked($on);
        [$run] = $this->chain();

        $step = $this->runStep($run, 'a');
        $this->assertNotNull($step->task_id, 'written whichever way the task was raised');
        $task = DB::table('task')->where('id', $step->task_id)->first();
        $this->assertSame($this->ann, (int) $task->task_allocated_to);
        $this->assertSame($this->admin, (int) $task->task_allocated, 'the giver is whoever started the run');
        $this->assertSame('2025', (string) $task->SYEAR);
        $this->assertSame($on ? 1 : 0, DB::table('task_links')->where('source_type', 'process_step')->where('source_id', $step->id)->count(), 'the link row exists only while linked tasks are on');
        $this->assertSame($on ? 0 : 1, DB::table('task_management_idempotency_keys')->where('idempotency_key', 'process-step-' . $step->id)->count(), 'and the plain publisher key only while they are off');
        $this->assertNull($this->runStep($run, 'b'), 'the next step has no task yet: it is raised when it becomes somebody\'s turn');
    }

    #[DataProvider('theSwitch')]
    public function test_the_person_whose_turn_it_is_gets_the_in_app_notice_and_nothing_else_is_sent(bool $on): void
    {
        $this->linked($on);
        \Illuminate\Support\Facades\Mail::fake();
        \Illuminate\Support\Facades\Notification::fake();
        \Illuminate\Support\Facades\Http::fake();
        \Illuminate\Support\Facades\Queue::fake();

        [$run] = $this->chain();
        $this->done($this->taskOf($run, 'a'), $this->ann)->assertOk();

        $bells = DB::table('task_management_notifications')->orderBy('id')->get();
        $this->assertSame([$this->ann, $this->bob], $bells->pluck('user_id')->map(fn ($v) => (int) $v)->all(), 'Ann when the run started, Bob when Ann finished');
        $this->assertSame(['New task: First', 'New task: Second'], $bells->pluck('title')->all());
        \Illuminate\Support\Facades\Mail::assertNothingSent();
        \Illuminate\Support\Facades\Notification::assertNothingSent();
        \Illuminate\Support\Facades\Http::assertNothingSent();
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
    }

    // ── My Tasks -> the run ─────────────────────────────────────────────────────────────────────

    #[DataProvider('theSwitch')]
    public function test_finishing_the_task_in_my_tasks_completes_the_step_and_starts_the_next(bool $on): void
    {
        $this->linked($on);
        [$run] = $this->chain();

        $this->done($this->taskOf($run, 'a'), $this->ann)->assertOk();

        $a = $this->runStep($run, 'a');
        $this->assertSame('completed', $a->status);
        $this->assertSame($this->ann, (int) $a->completed_by, 'by whoever finished the task');
        $this->assertNotNull($a->completed_at);
        $b = $this->runStep($run, 'b');
        $this->assertSame('in_progress', $b->status);
        $this->assertSame($this->bob, (int) $b->assignee_user_id);
        $this->assertSame($this->bob, (int) DB::table('task')->where('id', $b->task_id)->value('task_allocated_to'));
        $this->assertSame(['b'], json_decode($this->runRow($run)->current_step_node_keys, true));
        $this->assertSame('running', $this->runRow($run)->status);

        $this->done($this->taskOf($run, 'b'), $this->bob)->assertOk();
        $this->assertSame('completed', $this->runRow($run)->status);
        $this->assertSame(['process.step.completed:a', 'process.step.activated:end'], array_values(array_intersect($this->timeline($run), ['process.step.completed:a', 'process.step.activated:end'])));
    }

    #[DataProvider('theSwitch')]
    public function test_a_step_the_person_finishes_in_my_tasks_is_not_completed_twice(bool $on): void
    {
        $this->linked($on);
        [$run] = $this->chain();
        $task = $this->taskOf($run, 'a');

        $this->done($task, $this->ann)->assertOk();
        // The same news arriving again (a second writer, a retry) changes nothing and starts nothing a second time.
        app(ProcessRunEngine::class)->onTaskStatusChanged($this->T, $task, 'COMPLETED', $this->ann);

        $this->assertSame(1, collect($this->timeline($run))->filter(fn ($e) => $e === 'process.step.completed:a')->count());
        $this->assertSame(1, DB::table('department_process_run_steps')->where('run_id', $run)->where('step_node_key', 'b')->count());
        $this->assertCount(2, $this->tasks());
    }

    #[DataProvider('theSwitch')]
    public function test_a_status_that_is_not_a_completion_or_a_reopen_changes_nothing(bool $on): void
    {
        $this->linked($on);
        [$run] = $this->chain();
        $task = $this->taskOf($run, 'a');

        foreach (['ON HOLD', 'PENDING', 'IN-PROGRESS', 'something else'] as $status) {
            app(ProcessRunEngine::class)->onTaskStatusChanged($this->T, $task, $status, $this->ann);
        }

        $this->assertSame(['start' => 'completed', 'a' => 'in_progress'], $this->states($run));
    }

    #[DataProvider('theSwitch')]
    public function test_a_task_of_another_organisation_or_of_no_step_is_none_of_the_engines_business(bool $on): void
    {
        $this->linked($on);
        [$run] = $this->chain();
        $task = $this->taskOf($run, 'a');
        $ordinary = $this->task();
        $engine = app(ProcessRunEngine::class);

        $engine->onTaskStatusChanged($this->OTHER_T, $task, 'COMPLETED', $this->olive);   // right task, wrong organisation
        $engine->onTaskStatusChanged($this->T, $ordinary, 'COMPLETED', $this->ann);        // a task of nobody's process
        $engine->onTaskStatusChanged($this->T, 987654, 'COMPLETED', $this->ann);           // no such task

        $this->assertSame('in_progress', $this->runStep($run, 'a')->status);
        $this->assertNull($engine->refusalFor($this->OTHER_T, $task, 'complete'));
        $this->assertNull($engine->refusalFor($this->T, $ordinary, 'delete'));
    }

    #[DataProvider('theSwitch')]
    public function test_a_run_that_is_over_ignores_what_happens_to_its_tasks(bool $on): void
    {
        $this->linked($on);
        [$run] = $this->chain();
        $task = $this->taskOf($run, 'a');
        $this->req('POST', "department-process-runs/{$run}/cancel", $this->admin)->assertOk();
        $this->assertSame('cancelled', $this->runStep($run, 'a')->status);

        // the task was finished from the source; a person now "reopens" and finishes it again: the cancelled run does not move
        app(TaskStatusWriter::class)->moveTo($task, 'IN-PROGRESS', $this->T, $this->ann);
        app(TaskStatusWriter::class)->moveTo($task, 'COMPLETED', $this->T, $this->ann);

        $this->assertSame('cancelled', $this->runStep($run, 'a')->status);
        $this->assertSame('cancelled', $this->runRow($run)->status);
        $this->assertNull($this->runStep($run, 'b'));
    }

    // ── a decision is not finished in My Tasks ──────────────────────────────────────────────────

    private function decisionRun(): array
    {
        $p = $this->published($this->makeProcess(
            [
                'start' => $this->n('start'), 'd' => $this->n('decision', 'Offer the job?', ['specific_user', $this->ann]),
                'yes' => $this->n('task', 'Send the offer', ['specific_user', $this->bob]), 'no' => $this->n('task', 'Send the regret', ['specific_user', $this->cat]), 'end' => $this->n('end'),
            ],
            [['start', 'd'], ['d', 'yes', 'Yes'], ['d', 'no', 'No'], ['yes', 'end'], ['no', 'end']]
        ));

        return [$this->startRun($p, $this->admin), $p];
    }

    #[DataProvider('theSwitch')]
    public function test_a_decision_cannot_be_finished_in_my_tasks_but_can_in_the_run_with_its_outcome(bool $on): void
    {
        $this->linked($on);
        [$run] = $this->decisionRun();
        $task = $this->taskOf($run, 'd');

        $this->done($task, $this->ann)->assertStatus(422)->assertJsonPath('message', "Choose the outcome in the process: /platform-services/add-process/runs/{$run}");
        $this->assertSame('PENDING', DB::table('task')->where('id', $task)->value('status'), 'refused before anything was written');
        $this->assertSame('in_progress', $this->runStep($run, 'd')->status);
        $this->assertSame(0, DB::table('g2g_event')->where('type', 'task.status_changed')->count());

        $this->complete($run, 'd', $this->ann, ['outcome' => 'No'])->assertOk();

        $this->assertSame('COMPLETED', DB::table('task')->where('id', $task)->value('status'), 'the run view finishes the task as the person');
        $this->assertSame('No', $this->runStep($run, 'd')->outcome);
        $this->assertSame('in_progress', $this->runStep($run, 'no')->status);
        $this->assertNull($this->runStep($run, 'yes'));
    }

    #[DataProvider('theSwitch')]
    public function test_an_approval_with_one_way_on_and_a_decision_finished_already_pose_no_objection(bool $on): void
    {
        $this->linked($on);
        $p = $this->published($this->makeProcess(
            ['start' => $this->n('start'), 'ap' => $this->n('approval', 'Sign off', ['specific_user', $this->ann]), 'end' => $this->n('end')],
            [['start', 'ap'], ['ap', 'end']]
        ));
        $run = $this->startRun($p, $this->admin);

        $this->assertNull(app(ProcessRunEngine::class)->refusalFor($this->T, $this->taskOf($run, 'ap'), 'complete'), 'one way forward: nothing to choose');
        $this->done($this->taskOf($run, 'ap'), $this->ann)->assertOk();
        $this->assertSame('completed', $this->runRow($run)->status);

        [$decisionRun] = $this->decisionRun();
        $task = $this->taskOf($decisionRun, 'd');
        $this->complete($decisionRun, 'd', $this->ann, ['outcome' => 'Yes'])->assertOk();
        $this->assertNull(app(ProcessRunEngine::class)->refusalFor($this->T, $task, 'complete'), 'a step that is already finished needs nothing chosen');
    }

    // ── delete, repeat, reassign ─────────────────────────────────────────────────────────────────

    #[DataProvider('theSwitch')]
    public function test_a_step_task_is_not_deleted_while_its_run_is_going_and_never_repeats(bool $on): void
    {
        $this->linked($on);
        [$run] = $this->chain();
        $task = $this->taskOf($run, 'a');
        $links = app(LinkedTaskService::class);

        $delete = $links->ongoingRefusal($this->T, $task, 'delete');
        $this->assertStringStartsWith('This task is a step of a process that is still running.', (string) $delete);
        $this->assertStringContainsString("/platform-services/add-process/runs/{$run}", (string) $delete);
        $this->assertStringContainsString('start the process again', (string) $links->ongoingRefusal($this->T, $task, 'recurrence'));
        $this->assertNull($links->ongoingRefusal($this->T, $task, 'date'), 'a step\'s task may be given a new date');
        $this->assertNull($links->ongoingRefusal($this->T, $task, 'extension'));

        $this->req('POST', "department-process-runs/{$run}/cancel", $this->admin)->assertOk();
        $this->assertNull($links->ongoingRefusal($this->T, $task, 'delete'), 'once the run is over its task may go');
        $this->assertNotNull($links->ongoingRefusal($this->T, $task, 'recurrence'), 'but it still never repeats');
    }

    public function test_while_linked_tasks_are_on_the_task_screens_point_to_the_run_instead_of_changing_its_person_and_say_where_the_task_came_from(): void
    {
        $this->linked(true);
        [$run] = $this->chain();
        $task = $this->taskOf($run, 'a');
        $links = app(LinkedTaskService::class);

        $this->assertSame('This task is a step of a process. Change who does it in the process, and the task follows.', $links->assigneeChangeRefusal($this->T, $task, $this->cat));
        $this->assertNull($links->assigneeChangeRefusal($this->T, $task, $this->ann), 'not changing it is not refused');

        $this->assertSame(
            ['type' => 'process_step', 'id' => (int) $this->runStep($run, 'a')->id, 'label' => 'Process: Onboarding', 'url' => "/platform-services/add-process/runs/{$run}", 'kind' => 'action'],
            $links->describe($this->T, $task)
        );
        $this->assertSame([$task => $links->describe($this->T, $task)], $links->describeMany($this->T, [$task]));
    }

    public function test_while_linked_tasks_are_off_a_step_task_carries_no_chip(): void
    {
        $this->linked(false);
        [$run] = $this->chain();

        $this->assertNull(app(LinkedTaskService::class)->describe($this->T, $this->taskOf($run, 'a')));
    }

    #[DataProvider('theSwitch')]
    public function test_reassigning_the_step_in_the_run_moves_its_task_with_it(bool $on): void
    {
        $this->linked($on);
        [$run] = $this->chain();
        $task = $this->taskOf($run, 'a');
        $before = DB::table('task_management_notifications')->count();

        app(ProcessRunEngine::class)->reassignStep($this->T, $run, 'a', new ProcessCaller($this->admin, $this->T, isAdmin: true), $this->cat, 'Ann is away');

        $this->assertSame($this->cat, (int) $this->runStep($run, 'a')->assignee_user_id);
        $this->assertSame($this->cat, (int) DB::table('task')->where('id', $task)->value('task_allocated_to'));
        $this->assertSame($task, $this->taskOf($run, 'a'), 'the same task, not a new one');
        $notices = DB::table('task_management_notifications')->orderBy('id')->get()->slice($before);
        $this->assertCount(1, $notices, 'one new notice: the person the step was given to is told, nobody else');
        $this->assertSame($this->cat, (int) $notices->first()->user_id);
        $this->assertSame('New task: First', $notices->first()->title);
        $this->assertSame($task, (int) $notices->first()->task_id);

        // giving it to the person who already has it tells nobody
        app(ProcessRunEngine::class)->reassignStep($this->T, $run, 'a', new ProcessCaller($this->admin, $this->T, isAdmin: true), $this->cat);
        $this->assertSame($before + 1, DB::table('task_management_notifications')->count());
        $reassigned = DB::table('department_process_run_events')->where('event_type', 'process.step.reassigned')->first();
        $this->assertPayloadHas(['step_node_key' => 'a', 'from' => $this->ann, 'to' => $this->cat, 'reason' => 'Ann is away'], json_decode($reassigned->payload, true));
    }

    // ── reopen ──────────────────────────────────────────────────────────────────────────────────

    #[DataProvider('theSwitch')]
    public function test_reopening_a_finished_task_reopens_its_step_while_the_run_is_running_and_starts_nothing_twice(bool $on): void
    {
        $this->linked($on);
        [$run] = $this->chain();
        $a = $this->taskOf($run, 'a');
        $this->done($a, $this->ann)->assertOk();
        $this->assertSame('in_progress', $this->runStep($run, 'b')->status);

        app(TaskStatusWriter::class)->moveTo($a, 'IN-PROGRESS', $this->T, $this->ann);

        $step = $this->runStep($run, 'a');
        $this->assertSame('in_progress', $step->status);
        $this->assertNull($step->completed_by);
        $this->assertNull($step->completed_at);
        $this->assertSame('in_progress', $this->runStep($run, 'b')->status, 'what already started stays started');
        $this->assertSame(['a', 'b'], json_decode($this->runRow($run)->current_step_node_keys, true));
        $this->assertSame('running', $this->runRow($run)->status);

        $this->done($a, $this->ann)->assertOk();   // finished again: B is not started a second time
        $this->assertSame(1, DB::table('department_process_run_steps')->where('run_id', $run)->where('step_node_key', 'b')->count());
        $this->assertCount(2, $this->tasks());
        $this->assertSame('completed', $this->runStep($run, 'a')->status);
    }

    #[DataProvider('theSwitch')]
    public function test_a_task_reopened_after_its_run_has_finished_leaves_the_finished_run_alone(bool $on): void
    {
        $this->linked($on);
        [$run] = $this->chain();
        $a = $this->taskOf($run, 'a');
        $this->done($a, $this->ann)->assertOk();
        $this->done($this->taskOf($run, 'b'), $this->bob)->assertOk();
        $this->assertSame('completed', $this->runRow($run)->status);

        app(TaskStatusWriter::class)->moveTo($a, 'IN-PROGRESS', $this->T, $this->ann);

        $this->assertSame('completed', $this->runStep($run, 'a')->status, 'a finished run is history');
        $this->assertSame('completed', $this->runRow($run)->status);
    }

    // ── the run -> the task, as a person ─────────────────────────────────────────────────────────

    #[DataProvider('theSwitch')]
    public function test_completing_in_the_run_finishes_the_task_once_and_the_task_side_does_not_echo_it_back(bool $on): void
    {
        $this->linked($on);
        [$run] = $this->chain();
        $task = $this->taskOf($run, 'a');

        $this->complete($run, 'a', $this->ann)->assertOk();

        $this->assertSame('COMPLETED', DB::table('task')->where('id', $task)->value('status'));
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'task.status_changed')->where('entity_id', $task)->count(), 'one status change, not two');
        $this->assertSame(1, collect($this->timeline($run))->filter(fn ($e) => $e === 'process.step.completed:a')->count(), 'the step was completed once');
        $this->assertSame(1, DB::table('department_process_run_steps')->where('run_id', $run)->where('step_node_key', 'b')->count());
        $this->assertCount(2, $this->tasks());
    }

    public function test_a_person_finishing_the_step_in_the_run_view_still_meets_the_approval_chain_and_the_evidence_of_task_management_but_a_cancelled_run_does_not(): void
    {
        $this->linked(true);
        $this->mock(TaskExecutionApprovalWorkflow::class, function ($m) {
            $m->shouldReceive('openFor')->once()->andReturn([]);
            $m->shouldReceive('stepsFor')->andReturn([]);
            $m->shouldReceive('currentStep')->andReturnNull();
        });
        $this->mock(TaskEvidenceRecorder::class, function ($m) {
            $m->shouldReceive('afterCompleted')->once()->andReturnNull();
            $m->shouldReceive('afterWithdrawn')->andReturnNull();
            $m->shouldReceive('afterApproved')->andReturnNull();
        });
        [$run] = $this->chain();

        $this->complete($run, 'a', $this->ann)->assertOk();    // a person did this work: chain opened once, evidence recorded once
        $this->req('POST', "department-process-runs/{$run}/cancel", $this->admin)->assertOk();   // nobody did this: neither is asked again

        $this->assertSame('COMPLETED', $this->tasks()[1]->status, 'B\'s task was finished from the source');
        $this->assertNull($this->tasks()[0]->approve_status, 'A\'s was left for review, as any task a person finishes');
        $this->assertSame('approved', $this->tasks()[1]->approve_status, 'B\'s needs no review: nobody did the work');
    }

    // ── a fault never stops a person finishing their task ─────────────────────────────────────────

    #[DataProvider('theSwitch')]
    public function test_an_engine_that_throws_never_blocks_finishing_a_task(bool $on): void
    {
        $this->linked($on);
        [$run] = $this->chain();
        $task = $this->taskOf($run, 'a');
        $this->app->bind(ProcessRunEngine::class, fn () => new class extends ProcessRunEngine {
            public function onTaskStatusChanged(int $tenant, int $taskId, string $status, int $actor): void
            {
                throw new \RuntimeException('the engine is down');
            }

            public function refusalFor(int $tenant, int $taskId, string $what): ?string
            {
                throw new \RuntimeException('the engine is down');
            }
        });

        $this->done($task, $this->ann)->assertOk();

        $this->assertSame('COMPLETED', DB::table('task')->where('id', $task)->value('status'));
        $this->assertSame('in_progress', $this->runStep($run, 'a')->status, 'the run was not told; reconcile will see it');
    }

    #[DataProvider('theSwitch')]
    public function test_a_fault_inside_the_engine_leaves_the_run_exactly_as_it_was_and_the_task_finished(bool $on): void
    {
        $this->linked($on);
        [$run] = $this->chain();
        $task = $this->taskOf($run, 'a');
        Schema::drop('department_process_run_events');   // the step's own timeline cannot be written: the engine fails half way through completing the step

        $this->done($task, $this->ann)->assertOk();

        $this->assertSame('COMPLETED', DB::table('task')->where('id', $task)->value('status'), 'the task side is its own transaction and stands');
        $this->assertSame('in_progress', $this->runStep($run, 'a')->status, 'the whole step was rolled back, not half done');
        $this->assertNull($this->runStep($run, 'b'));
        $this->assertSame(['a'], json_decode($this->runRow($run)->current_step_node_keys, true));
    }

    public function test_hosts_without_the_process_tables_are_not_disturbed_by_any_task_changing_status(): void
    {
        foreach (['department_process_run_events', 'department_process_run_steps', 'department_process_runs'] as $table) {
            Schema::drop($table);
        }
        $task = $this->task();

        $this->assertTrue(app(TaskStatusWriter::class)->moveTo($task, 'COMPLETED', $this->T, $this->ann)['ok']);
        $this->assertNull(app(ProcessRunEngine::class)->refusalFor($this->T, $task, 'delete'));
        $this->assertNull(app(LinkedTaskService::class)->ongoingRefusal($this->T, $task, 'delete'));
    }
}
