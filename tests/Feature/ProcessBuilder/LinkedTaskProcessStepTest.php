<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Engine\ProcessRunEngine;
use App\Domain\Reports\TaskManagement\TaskManagementReportModules;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskStatusWriter;
use App\Services\Tasks\TaskPublisher;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Support\BuildsProcessWorld;
use Tests\TestCase;

/**
 * The lead's hunks in the shared task code (Docs/platform-services/process-builder/CONTRACT.md section 4): what a step of a running process looks like to Task Management.
 *
 *   - the chip: where a step's task says it came from and where it opens, for one task and for a page of them in two queries;
 *   - the task side telling the engine a status changed, WITH the linked-task switch off, and never when the engine itself is the one moving the task (no echo);
 *   - `moveTaskStatus(..., byPerson: true)` writes the change as the person's own (approval chain and evidence apply), the default stays "from the source";
 *   - a faulting engine never turns a completed task into an error (fail open), and the engine is asked for its refusals only when somebody else touches the task;
 *   - changing who does a step in Task Management is refused with a pointer; the report engine labels the source;
 *   - `TaskPublisher`: a step title longer than the column is cut at 191, and the school year may be a string.
 *
 * A FAKE engine stands in for track A's: these tests are about the seam, which must hold whatever the engine does.
 */
class LinkedTaskProcessStepTest extends TestCase
{
    use BuildsProcessWorld;
    use MockeryPHPUnitIntegration;   // a mock's expectations count as assertions and are checked at the end of each test

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProcessWorld();
        Carbon::setTestNow('2026-12-08 09:00:00');
        config(['task_links.enabled' => true]);
        LinkedTaskService::forgetTableCache();
    }

    protected function tearDown(): void
    {
        $this->tearDownProcessWorld();
        parent::tearDown();
    }

    public function test_a_step_task_says_which_process_it_belongs_to_and_where_that_opens(): void
    {
        [$taskId, , $runId] = $this->stepTask('New joiner onboarding');

        $source = app(LinkedTaskService::class)->describe($this->T, $taskId);

        $this->assertSame('process_step', $source['type']);
        $this->assertSame('Process: New joiner onboarding', $source['label']);
        $this->assertSame('/platform-services/add-process/runs/' . $runId, $source['url']);
        $this->assertSame('action', $source['kind'], 'a process step is work to do, never an ongoing responsibility');
    }

    public function test_a_page_of_step_tasks_is_described_without_one_query_per_row(): void
    {
        $ids = [];
        for ($i = 1; $i <= 6; $i++) {
            [$ids[]] = $this->stepTask("Process {$i}");
        }

        DB::enableQueryLog();
        $described = app(LinkedTaskService::class)->describeMany($this->T, $ids);
        // The check that the table exists (sqlite_master) is cached per connection and is not a read of a link; what is counted is every read of a link or of a run.
        $queries = array_filter(DB::getQueryLog(), fn ($q) => ! str_contains($q['query'], 'sqlite_master') && (str_contains($q['query'], 'task_links') || str_contains($q['query'], 'department_process')));
        DB::disableQueryLog();

        $this->assertCount(6, $described);
        $this->assertSame('Process: Process 4', $described[$ids[3]]['label']);
        $this->assertLessThanOrEqual(2, count($queries), 'one query for the links and one for every step\'s run: never one per task');
    }

    public function test_a_step_whose_run_cannot_be_found_is_still_described_and_never_throws(): void
    {
        $task = $this->task();
        $this->link($task, 'process_step', 987654);

        $source = app(LinkedTaskService::class)->describe($this->T, $task);

        $this->assertSame('Process step', $source['label']);
        $this->assertNull($source['url']);
    }

    public function test_changing_who_does_a_step_in_task_management_is_refused_with_a_pointer_to_the_process(): void
    {
        [$taskId] = $this->stepTask('Onboarding');
        $service = app(LinkedTaskService::class);

        $refusal = $service->assigneeChangeRefusal($this->T, $taskId, $this->bob);

        $this->assertNotNull($refusal);
        $this->assertStringContainsString('step of a process', $refusal);
        $this->assertNull($service->assigneeChangeRefusal($this->T, $taskId, $this->ann), 'the same person is not a change');
    }

    public function test_the_engine_is_told_a_step_task_changed_status_even_while_the_linked_task_switch_is_off(): void
    {
        [$taskId] = $this->stepTask('Onboarding');
        $engine = Mockery::mock(ProcessRunEngine::class);
        $engine->shouldReceive('onTaskStatusChanged')->once()->with($this->T, $taskId, 'COMPLETED', $this->ann);
        $this->app->instance(ProcessRunEngine::class, $engine);

        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();

        app(LinkedTaskService::class)->onTaskStatusChanged($this->T, $taskId, 'COMPLETED', $this->ann);
    }

    public function test_the_engine_is_not_told_about_a_change_the_engine_itself_is_making(): void
    {
        [$taskId] = $this->stepTask('Onboarding');
        $engine = Mockery::mock(ProcessRunEngine::class);
        $engine->shouldReceive('onTaskStatusChanged')->never();
        $engine->shouldReceive('refusalFor')->never();
        $this->app->instance(ProcessRunEngine::class, $engine);

        app(LinkedTaskService::class)->moveTaskStatus($taskId, 'COMPLETED', $this->T, $this->ann, true);

        $this->assertSame('COMPLETED', DB::table('task')->where('id', $taskId)->value('status'), 'the task did move');
    }

    public function test_the_run_view_completes_the_task_as_the_persons_own_and_a_source_change_stays_a_source_change(): void
    {
        [$taskId] = $this->stepTask('Onboarding');
        $seen = [];
        $writer = Mockery::mock(TaskStatusWriter::class);
        $writer->shouldReceive('moveTo')->twice()->andReturnUsing(function ($id, $status, $tenant, $actor, $extra) use (&$seen) {
            $seen[] = $extra['from_source'];

            return ['ok' => true, 'reason' => null, 'from' => 'PENDING', 'to' => $status];
        });
        $this->app->instance(TaskStatusWriter::class, $writer);

        $service = app(LinkedTaskService::class);
        $service->moveTaskStatus($taskId, 'COMPLETED', $this->T, $this->ann, true);
        $service->moveTaskStatus($taskId, 'COMPLETED', $this->T, $this->ann);

        $this->assertSame([false, true], $seen, 'by a person: not from the source (approval chain and evidence apply); by default: from the source, as before');
    }

    public function test_a_faulting_engine_never_turns_a_completed_task_into_an_error(): void
    {
        [$taskId] = $this->stepTask('Onboarding');
        $engine = Mockery::mock(ProcessRunEngine::class);
        $engine->shouldReceive('refusalFor')->andThrow(new \RuntimeException('engine down'));
        $engine->shouldReceive('onTaskStatusChanged')->once()->andThrow(new \RuntimeException('engine down'));
        $this->app->instance(ProcessRunEngine::class, $engine);

        $result = app(TaskStatusWriter::class)->moveTo($taskId, 'COMPLETED', $this->T, $this->ann);

        $this->assertTrue($result['ok'], 'the task changed status although the engine failed twice');
        $this->assertSame('COMPLETED', DB::table('task')->where('id', $taskId)->value('status'));
    }

    public function test_the_hook_itself_swallows_an_engine_fault_so_no_other_caller_can_be_broken_by_it(): void
    {
        // TaskStatusWriter also wraps this call, so a test through the writer cannot tell the two guards apart: this one calls the hook directly.
        [$taskId] = $this->stepTask('Onboarding');
        $engine = Mockery::mock(ProcessRunEngine::class);
        $engine->shouldReceive('onTaskStatusChanged')->once()->andThrow(new \RuntimeException('engine down'));
        $this->app->instance(ProcessRunEngine::class, $engine);

        app(LinkedTaskService::class)->onTaskStatusChanged($this->T, $taskId, 'COMPLETED', $this->ann);

        $this->addToAssertionCount(1);   // reaching here is the assertion: nothing was thrown
    }

    public function test_the_engine_may_refuse_a_completion_somebody_else_makes_and_its_sentence_is_the_one_shown(): void
    {
        [$taskId] = $this->stepTask('Approve the offer');
        $engine = Mockery::mock(ProcessRunEngine::class);
        $engine->shouldReceive('refusalFor')->with($this->T, $taskId, 'complete')->andReturn('Choose the outcome in the process.');
        $engine->shouldReceive('onTaskStatusChanged')->never();
        $this->app->instance(ProcessRunEngine::class, $engine);

        $result = app(TaskStatusWriter::class)->moveTo($taskId, 'COMPLETED', $this->T, $this->ann);

        $this->assertFalse($result['ok']);
        $this->assertSame('Choose the outcome in the process.', $result['reason']);
        $this->assertSame('PENDING', DB::table('task')->where('id', $taskId)->value('status'), 'a refusal is asked BEFORE the first write');
    }

    public function test_an_ordinary_task_is_untouched_by_all_of_this(): void
    {
        $task = $this->task();
        $engine = Mockery::mock(ProcessRunEngine::class);
        $engine->shouldReceive('refusalFor')->andReturnNull();
        $engine->shouldReceive('onTaskStatusChanged')->once();
        $this->app->instance(ProcessRunEngine::class, $engine);

        $result = app(TaskStatusWriter::class)->moveTo($task, 'COMPLETED', $this->T, $this->ann);

        $this->assertTrue($result['ok']);
        $this->assertNull(app(LinkedTaskService::class)->describe($this->T, $task), 'no link, no chip');
    }

    public function test_the_report_engine_names_a_process_step_as_the_source(): void
    {
        $sql = TaskManagementReportModules::sourceLabelSql('tl');

        $this->assertStringContainsString("WHEN 'process_step' THEN 'Process step'", $sql);
    }

    public function test_a_step_title_longer_than_the_column_is_cut_at_191_and_the_school_year_may_be_a_string(): void
    {
        $publisher = app(TaskPublisher::class);

        $id = $publisher->publish(str_repeat('Interview the candidate ', 20), 'Raised from the process.', Carbon::parse('2026-12-20'), $this->ann, $this->dan, $this->T, '2025', 'pb-test-1');
        $row = DB::table('task')->where('id', $id)->first();

        $this->assertSame(191, mb_strlen($row->task_title), 'the column is varchar(191): 255 failed on strict dev and was cut silently on live');
        $this->assertSame('2025', (string) $row->SYEAR);
        $this->assertSame($id, $publisher->publish('Again', 'x', Carbon::parse('2026-12-20'), $this->ann, $this->dan, $this->T, 2025, 'pb-test-1'), 'the same key returns the same task');
    }

    /**
     * One step's task, its run step, its run and its link, as the engine leaves them.
     *
     * @return array{0:int,1:int,2:int} task id, run step id, run id
     */
    private function stepTask(string $runName): array
    {
        $runId = (int) DB::table('department_process_runs')->insertGetId([
            'process_id' => 1, 'process_version' => 1, 'department_id' => 0, 'sub_institute_id' => $this->T, 'name' => $runName, 'status' => 'running',
            'started_by' => $this->dan, 'syear' => '2025', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $taskId = $this->task(['task_title' => 'Step of ' . $runName, 'task_allocated' => $this->dan, 'created_by' => $this->dan]);
        $stepId = (int) DB::table('department_process_run_steps')->insertGetId([
            'run_id' => $runId, 'sub_institute_id' => $this->T, 'step_node_key' => 'node-' . $runId, 'step_title_snapshot' => 'Step', 'step_type_snapshot' => 'task',
            'assignee_user_id' => $this->ann, 'status' => 'in_progress', 'task_id' => $taskId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->link($taskId, 'process_step', $stepId);

        return [$taskId, $stepId, $runId];
    }
}
