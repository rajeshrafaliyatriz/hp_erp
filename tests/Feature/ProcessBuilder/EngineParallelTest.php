<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Engine\ProcessCaller;
use App\Domain\Process\Engine\ProcessRunEngine;
use App\Services\TaskManagement\TaskStatusWriter;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Parallel work in a run (Docs/platform-services/process-builder/CONTRACT.md section 4, "Parallel"): a step with several ways out starts them all; a step several ways lead
 * into starts when every branch that was taken has finished; the run is over when no step is open and an End was reached. `GraphJoinTest` proves the rule as a pure function;
 * these run it through the engine, the database and the people who finish the steps, in every order they might finish them in.
 */
class EngineParallelTest extends TestCase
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

    private function caller(int $user, int $tenant = 1): ProcessCaller
    {
        return new ProcessCaller($user, $tenant);
    }

    /** Start a run of this process (published through the route) as the administrator. */
    private function begin(int $process): int
    {
        return $this->engine()->start(DB::table('department_processes')->where('id', $process)->first(), $this->caller($this->admin), []);
    }

    private function finish(int $run, string $node, int $user, ?string $outcome = null): void
    {
        $this->engine()->completeStep($this->T, $run, $node, $this->caller($user), $outcome);
    }

    /** s -> a (Ann), s -> b (Bob); a -> j (Cat); b -> j; j -> end */
    private function diamond(): int
    {
        return $this->published($this->makeProcess(
            [
                'start' => $this->n('start'), 'a' => $this->n('task', 'A', ['specific_user', $this->ann]), 'b' => $this->n('task', 'B', ['specific_user', $this->bob]),
                'j' => $this->n('task', 'Join', ['specific_user', $this->cat]), 'end' => $this->n('end'),
            ],
            [['start', 'a'], ['start', 'b'], ['a', 'j'], ['b', 'j'], ['j', 'end']]
        ));
    }

    public function test_the_join_starts_once_whichever_branch_finishes_last(): void
    {
        foreach ([['a', 'b'], ['b', 'a']] as [$first, $second]) {
            $run = $this->begin($this->diamond());
            $who = ['a' => $this->ann, 'b' => $this->bob];

            $this->finish($run, $first, $who[$first]);
            $this->assertNull($this->runStep($run, 'j'), "after {$first} alone");
            $this->assertSame([$second], json_decode($this->runRow($run)->current_step_node_keys, true));

            $this->finish($run, $second, $who[$second]);
            $this->assertSame('in_progress', $this->runStep($run, 'j')->status, "after {$first} then {$second}");
            $this->assertSame(1, DB::table('department_process_run_steps')->where('run_id', $run)->where('step_node_key', 'j')->count());
            $this->assertSame($this->cat, (int) $this->runStep($run, 'j')->assignee_user_id);

            $this->finish($run, 'j', $this->cat);
            $this->assertSame('completed', $this->runRow($run)->status);
            $this->assertSame(1, collect($this->timeline($run))->filter(fn ($e) => $e === 'process.step.activated:j')->count());
        }
    }

    public function test_a_join_waits_for_a_branch_that_has_not_even_started_when_it_lies_ahead_of_something_open(): void
    {
        $p = $this->published($this->makeProcess(
            [
                'start' => $this->n('start'), 'a' => $this->n('task', 'A', ['specific_user', $this->ann]), 'b' => $this->n('task', 'B', ['specific_user', $this->bob]),
                'c' => $this->n('task', 'C', ['specific_user', $this->cat]), 'j' => $this->n('task', 'Join', ['specific_user', $this->dan]), 'end' => $this->n('end'),
            ],
            [['start', 'a'], ['start', 'b'], ['a', 'j'], ['b', 'c'], ['c', 'j'], ['j', 'end']]
        ));
        $run = $this->begin($p);

        $this->finish($run, 'a', $this->ann);
        $this->assertNull($this->runStep($run, 'j'));
        $this->finish($run, 'b', $this->bob);
        $this->assertSame(['start' => 'completed', 'a' => 'completed', 'b' => 'completed', 'c' => 'in_progress'], $this->states($run), 'C started, J still waits for it');
        $this->finish($run, 'c', $this->cat);
        $this->assertSame('in_progress', $this->runStep($run, 'j')->status);
    }

    public function test_a_decision_joins_its_two_sides_without_waiting_for_the_side_that_was_not_taken(): void
    {
        $p = $this->published($this->makeProcess(
            [
                'start' => $this->n('start'), 'd' => $this->n('decision', 'Fast track?', ['specific_user', $this->ann]),
                'fast' => $this->n('task', 'Fast', ['specific_user', $this->bob]), 'slow' => $this->n('task', 'Slow', ['specific_user', $this->cat]), 'end' => $this->n('end'),
            ],
            [['start', 'd'], ['d', 'fast', 'Yes'], ['d', 'slow', 'No'], ['fast', 'end'], ['slow', 'end']]
        ));
        $run = $this->begin($p);

        $this->finish($run, 'd', $this->ann, 'Yes');
        $this->assertSame(['start' => 'completed', 'd' => 'completed', 'fast' => 'in_progress'], $this->states($run));
        $this->finish($run, 'fast', $this->bob);

        $this->assertSame('completed', $this->runRow($run)->status, 'the End did not wait for a branch that was never taken');
        $this->assertNull($this->runStep($run, 'slow'));
        $this->assertSame([$this->ann, $this->bob], DB::table('task')->orderBy('id')->pluck('task_allocated_to')->map(fn ($v) => (int) $v)->all());
        $this->assertCount(2, $this->tasks(), 'two tasks, none for the branch not taken');
    }

    public function test_a_branch_the_decision_did_not_take_does_not_hold_up_a_join_with_work_running_beside_it(): void
    {
        $p = $this->published($this->makeProcess(
            [
                'start' => $this->n('start'), 'd' => $this->n('decision', 'Which?', ['specific_user', $this->ann]), 'p' => $this->n('task', 'Parallel', ['specific_user', $this->bob]),
                'x' => $this->n('task', 'X', ['specific_user', $this->cat]), 'y' => $this->n('task', 'Y', ['specific_user', $this->dan]),
                'j' => $this->n('task', 'Join', ['specific_user', $this->hr]), 'end' => $this->n('end'),
            ],
            [['start', 'd'], ['start', 'p'], ['d', 'x', 'X'], ['d', 'y', 'Y'], ['x', 'j'], ['y', 'j'], ['p', 'j'], ['j', 'end']]
        ));
        $run = $this->begin($p);

        $this->finish($run, 'd', $this->ann, 'X');
        $this->finish($run, 'x', $this->cat);
        $this->assertNull($this->runStep($run, 'j'), 'P is still open');
        $this->finish($run, 'p', $this->bob);
        $this->assertSame('in_progress', $this->runStep($run, 'j')->status, 'now the join goes: Y was never going to happen');
    }

    public function test_a_step_that_finishes_by_itself_inside_a_branch_does_not_hold_the_join_up(): void
    {
        $p = $this->published($this->makeProcess(
            [
                'start' => $this->n('start'), 'a' => $this->n('task', 'A', ['specific_user', $this->ann]), 'n' => $this->n('notification', 'Tell them', ['specific_user', $this->hr]),
                'sop' => $this->n('sop_reference', 'Read the SOP'), 'j' => $this->n('task', 'Join', ['specific_user', $this->cat]), 'end' => $this->n('end'),
            ],
            [['start', 'a'], ['start', 'n'], ['n', 'sop'], ['sop', 'j'], ['a', 'j'], ['j', 'end']]
        ));
        $run = $this->begin($p);

        $this->assertSame(['start' => 'completed', 'a' => 'in_progress', 'n' => 'completed', 'sop' => 'completed'], $this->states($run));
        $this->finish($run, 'a', $this->ann);
        $this->assertSame('in_progress', $this->runStep($run, 'j')->status);
    }

    public function test_each_end_of_a_run_with_three_branches_counts_and_the_run_finishes_with_the_last_branch(): void
    {
        $p = $this->published($this->makeProcess(
            [
                'start' => $this->n('start'), 'a' => $this->n('task', 'A', ['specific_user', $this->ann]), 'b' => $this->n('task', 'B', ['specific_user', $this->bob]),
                'c' => $this->n('task', 'C', ['specific_user', $this->cat]), 'e1' => $this->n('end', 'End 1'), 'e2' => $this->n('end', 'End 2'), 'e3' => $this->n('end', 'End 3'),
            ],
            [['start', 'a'], ['start', 'b'], ['start', 'c'], ['a', 'e1'], ['b', 'e2'], ['c', 'e3']]
        ));
        $run = $this->begin($p);

        $this->finish($run, 'b', $this->bob);
        $this->finish($run, 'c', $this->cat);
        $this->assertSame('running', $this->runRow($run)->status);
        $this->assertSame(['a'], json_decode($this->runRow($run)->current_step_node_keys, true));
        $this->finish($run, 'a', $this->ann);

        $this->assertSame('completed', $this->runRow($run)->status);
        $this->assertSame(3, DB::table('department_process_run_steps')->where('run_id', $run)->where('step_node_key', 'like', 'e%')->where('status', 'completed')->count());
    }

    public function test_skipping_a_step_in_one_branch_lets_the_join_go_once_the_other_is_done(): void
    {
        $p = $this->published($this->makeProcess(
            [
                'start' => $this->n('start'), 'a' => $this->n('task', 'A', ['specific_user', $this->ann], ['is_required' => 0]), 'b' => $this->n('task', 'B', ['specific_user', $this->bob]),
                'j' => $this->n('task', 'Join', ['specific_user', $this->cat]), 'end' => $this->n('end'),
            ],
            [['start', 'a'], ['start', 'b'], ['a', 'j'], ['b', 'j'], ['j', 'end']]
        ));
        $run = $this->begin($p);

        $this->engine()->skipStep($this->T, $run, 'a', $this->caller($this->bob));
        $this->assertNull($this->runStep($run, 'j'), 'B is still being done');
        $this->finish($run, 'b', $this->bob);

        $this->assertSame('in_progress', $this->runStep($run, 'j')->status);
    }

    public function test_a_join_after_a_wait_waits_for_the_clock_and_for_the_person(): void
    {
        $p = $this->published($this->makeProcess(
            [
                'start' => $this->n('start'), 'a' => $this->n('task', 'A', ['specific_user', $this->ann]), 'w' => $this->n('wait_delay', 'Cool off', null, ['sla_value' => 2, 'sla_unit' => 'hours']),
                'j' => $this->n('task', 'Join', ['specific_user', $this->cat]), 'end' => $this->n('end'),
            ],
            [['start', 'a'], ['start', 'w'], ['a', 'j'], ['w', 'j'], ['j', 'end']]
        ));
        $run = $this->begin($p);

        $this->finish($run, 'a', $this->ann);
        $this->assertNull($this->runStep($run, 'j'), 'the wait is not over');

        Carbon::setTestNow('2026-12-08 11:30:00');
        $this->assertTrue($this->engine()->completeWaitStep($run, 'w'));
        $this->assertSame('in_progress', $this->runStep($run, 'j')->status);
        $this->assertSame($this->cat, (int) $this->runStep($run, 'j')->assignee_user_id);
    }

    public function test_branches_finished_in_my_tasks_join_the_same_way(): void
    {
        $run = $this->begin($this->diamond());
        $a = (int) $this->runStep($run, 'a')->task_id;
        $b = (int) $this->runStep($run, 'b')->task_id;

        app(TaskStatusWriter::class)->moveTo($b, 'COMPLETED', $this->T, $this->bob);
        $this->assertNull($this->runStep($run, 'j'));
        app(TaskStatusWriter::class)->moveTo($a, 'COMPLETED', $this->T, $this->ann);

        $this->assertSame('in_progress', $this->runStep($run, 'j')->status);
        $this->assertSame(1, DB::table('department_process_run_steps')->where('run_id', $run)->where('step_node_key', 'j')->count());
        $this->assertCount(3, $this->tasks());
    }

    public function test_reopening_a_branch_makes_the_join_wait_for_it_again_only_if_the_join_has_not_started(): void
    {
        $run = $this->begin($this->diamond());
        $a = (int) $this->runStep($run, 'a')->task_id;
        app(TaskStatusWriter::class)->moveTo($a, 'COMPLETED', $this->T, $this->ann);
        app(TaskStatusWriter::class)->moveTo($a, 'IN-PROGRESS', $this->T, $this->ann);   // reopened before B finished
        $this->assertSame('in_progress', $this->runStep($run, 'a')->status);

        $this->finish($run, 'b', $this->bob);
        $this->assertNull($this->runStep($run, 'j'), 'A is open again: the join waits');
        $this->finish($run, 'a', $this->ann);
        $this->assertSame('in_progress', $this->runStep($run, 'j')->status);

        // and once the join has started, reopening a branch does not take it back
        app(TaskStatusWriter::class)->moveTo((int) $this->runStep($run, 'b')->task_id, 'IN-PROGRESS', $this->T, $this->bob);
        $this->assertSame('in_progress', $this->runStep($run, 'j')->status);
        $this->assertSame('in_progress', $this->runStep($run, 'b')->status);
        $this->assertSame(1, DB::table('department_process_run_steps')->where('run_id', $run)->where('step_node_key', 'j')->count());
    }

    public function test_a_run_with_sixty_steps_side_by_side_starts_them_all_and_joins_once(): void
    {
        $nodes = ['start' => $this->n('start'), 'j' => $this->n('task', 'Join', ['specific_user', $this->cat]), 'end' => $this->n('end')];
        $edges = [['j', 'end']];
        for ($i = 1; $i <= 60; $i++) {
            $nodes["s{$i}"] = $this->n('task', "Step {$i}", ['specific_user', $i % 2 ? $this->ann : $this->bob]);
            $edges[] = ['start', "s{$i}"];
            $edges[] = ["s{$i}", 'j'];
        }
        $run = $this->begin($this->published($this->makeProcess($nodes, $edges)));

        $this->assertCount(60, json_decode($this->runRow($run)->current_step_node_keys, true));
        $this->assertCount(60, $this->tasks());
        for ($i = 1; $i <= 60; $i++) {
            $this->assertNull($this->runStep($run, 'j'), "after {$i} of 60 steps are done the join is still waiting");
            $this->finish($run, "s{$i}", $i % 2 ? $this->ann : $this->bob);
        }
        $this->assertSame('in_progress', $this->runStep($run, 'j')->status);
        $this->assertSame(1, DB::table('department_process_run_steps')->where('run_id', $run)->where('step_node_key', 'j')->count());
        $this->assertCount(61, $this->tasks());
    }
}
