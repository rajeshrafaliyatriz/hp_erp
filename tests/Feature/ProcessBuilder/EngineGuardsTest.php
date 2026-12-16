<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Engine\ProcessCaller;
use App\Domain\Process\Engine\ProcessRunEngine;
use App\Domain\Process\Engine\RunWork;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Guards of the run engine that the lead's own mutation run (15 Dec 2026, `_evidence/mutation/mutate_track_a.py`) found no test for. Each test names the mutant it now kills.
 *
 * They reach into the engine on purpose: the guard is defence in depth against a state the engine's own `ProcessGraph::ready()` never offers, so no request can produce it.
 */
class EngineGuardsTest extends TestCase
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

    /** Calls a private method of the engine, keeping the by-reference arguments by reference. */
    private function inside(ProcessRunEngine $engine, string $method, array $args): mixed
    {
        $call = new \ReflectionMethod($engine, $method);
        $call->setAccessible(true);

        return $call->invokeArgs($engine, $args);
    }

    /** Mutant: "a step that was already reached can be started a second time" (the `|| stepRow(...)` half of `activate()`'s first guard removed). */
    public function test_a_step_the_run_has_already_reached_is_never_started_a_second_time(): void
    {
        $process = DB::table('department_processes')->where('id', $this->publishedDirectly($this->oneStepProcess()))->first();
        $engine = app(ProcessRunEngine::class);
        $runId = $engine->start($process, new ProcessCaller($this->admin, $this->T, true), [], null);
        $run = DB::table('department_process_runs')->where('id', $runId)->first();

        $graph = $this->inside($engine, 'graphOf', [$run]);
        $node = (string) DB::table('department_process_run_steps')->where('run_id', $runId)->where('step_type_snapshot', 'task')->value('step_node_key');
        $this->assertNotSame('', $node, 'the run has reached its first task');

        $counts = fn () => [
            'run steps' => DB::table('department_process_run_steps')->where('run_id', $runId)->count(),
            'timeline' => DB::table('department_process_run_events')->where('run_id', $runId)->count(),
            'tasks' => DB::table('task')->count(),
        ];
        $before = $counts();

        $activated = [];
        $completed = [];
        $this->inside($engine, 'activate', [$run, $graph, $node, $this->admin, new RunWork(), &$activated, &$completed]);

        $this->assertSame($before, $counts(), 'no second row for the step, no second line in the timeline, no second task');
        $this->assertSame([], $activated);
        $this->assertSame([], $completed);
    }
}
