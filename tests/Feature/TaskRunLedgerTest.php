<?php

namespace Tests\Feature;

use App\Services\Platform\TaskRunLedger;
use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskSkipped;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The run ledger `g2g_platform_task_runs` after the S1 / SCH hardening: ONE row per run, and a background run is CLOSED with its real exit code.
 *
 * Which KIND of check this is: a feature test. The framework's own events are dispatched through the real application listeners, exactly as `schedule:run` and `schedule:finish`
 * dispatch them; no command is run and no scheduler exists here. It does not prove that `schedule:finish` completes on any host (on the dev Windows host it did not, per the audit).
 *
 * The defects pinned: (1) two writers, so every run counted twice; (2) a background job closed as `ok` the moment it was LAUNCHED, whatever it later did; (3) a failing foreground command
 * written twice (once as ok, once as failed); (4) a held or guarded job recorded as "the previous run had not finished".
 */
class TaskRunLedgerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('g2g_platform_task_runs', function ($t) {
            $t->bigIncrements('id');
            $t->string('task_key', 191);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('started_at', 30);
            $t->string('finished_at', 30)->nullable();
            $t->string('status', 16)->nullable();
            $t->integer('exit_code')->nullable();
            $t->unsignedInteger('duration_ms')->nullable();
            $t->string('host', 191)->nullable();
            $t->text('output_head')->nullable();
        });
    }

    private function job(string $command, bool $background = false): Event
    {
        $event = (new Schedule('UTC'))->command($command);

        return $background ? $event->runInBackground() : $event;
    }

    private function rows(?string $key = null)
    {
        return DB::table('g2g_platform_task_runs')->when($key !== null, fn ($q) => $q->where('task_key', $key))->orderBy('id')->get();
    }

    public function test_a_foreground_run_leaves_one_closed_row(): void
    {
        $job = $this->job('events:project');
        $job->exitCode = 0;

        event(new ScheduledTaskStarting($job));
        $this->assertSame([null], $this->rows()->pluck('status')->all(), 'open while it runs');
        event(new ScheduledTaskFinished($job, 0.42));

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame('events:project', $rows[0]->task_key, 'the command name: the key the Scheduler screen reads');
        $this->assertSame('ok', $rows[0]->status);
        $this->assertSame(0, (int) $rows[0]->exit_code);
        $this->assertSame(420, (int) $rows[0]->duration_ms);
    }

    public function test_a_failing_foreground_command_is_one_failed_row_not_an_ok_row_and_a_failed_row(): void
    {
        $job = $this->job('leave:escalate');
        $job->exitCode = 1;

        event(new ScheduledTaskStarting($job));
        event(new ScheduledTaskFinished($job, 0.1));
        event(new ScheduledTaskFailed($job, new \Exception('Scheduled command failed with exit code [1].')));

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame('failed', $rows[0]->status);
        $this->assertSame(1, (int) $rows[0]->exit_code);
    }

    public function test_a_background_run_stays_open_when_it_is_launched_and_is_closed_with_its_real_exit_code_when_schedule_finish_reports(): void
    {
        $ok = $this->job('events:react', true);
        $bad = $this->job('g2g:graph-drain', true);

        event(new ScheduledTaskStarting($ok));
        event(new ScheduledTaskStarting($bad));
        // launched: the framework dispatches Finished right after it started the detached shell, with the runtime of the LAUNCH
        event(new ScheduledTaskFinished($ok, 0.01));
        event(new ScheduledTaskFinished($bad, 0.01));
        $this->assertSame([null, null], $this->rows()->pluck('status')->all(), 'a launched background job is not finished');

        // schedule:finish, which runs in another PHP process and reports the real exit code
        $ok->exitCode = 0;
        $bad->exitCode = 3;
        event(new ScheduledBackgroundTaskFinished($ok));
        event(new ScheduledBackgroundTaskFinished($bad));

        $this->assertSame(['ok', 'failed'], $this->rows()->pluck('status')->all());
        $this->assertSame([0, 3], $this->rows()->pluck('exit_code')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(2, $this->rows()->count(), 'still one row per run');
        $this->assertNotNull($this->rows('events:react')[0]->finished_at);
        $this->assertNotNull($this->rows('events:react')[0]->duration_ms);
    }

    public function test_a_second_report_for_a_run_that_is_already_closed_changes_nothing(): void
    {
        $job = $this->job('events:project', true);
        event(new ScheduledTaskStarting($job));
        $job->exitCode = 0;
        event(new ScheduledBackgroundTaskFinished($job));
        $before = $this->rows()->all();

        $job->exitCode = 1;
        event(new ScheduledBackgroundTaskFinished($job));

        $this->assertEquals($before, $this->rows()->all());
    }

    public function test_the_next_start_closes_a_run_that_never_reported_so_one_task_never_holds_two_open_rows(): void
    {
        $job = $this->job('process-runs:scan-due', true);

        event(new ScheduledTaskStarting($job));
        event(new ScheduledTaskStarting($job));   // the first one's schedule:finish never came

        $rows = $this->rows();
        $this->assertCount(2, $rows);
        $this->assertSame('failed', $rows[0]->status);
        $this->assertStringContainsString('never reported', (string) $rows[0]->output_head);
        $this->assertNull($rows[1]->status, 'the new run is the only open one');
    }

    public function test_track_registers_no_second_writer_and_still_captures_the_output_for_the_ledger(): void
    {
        $job = $this->job('events:project', true);

        $returned = TaskRunLedger::track($job, 'events.project');

        $this->assertSame($job, $returned, 'the call sites keep chaining');
        $job->callBeforeCallbacks(app());
        $job->callAfterCallbacks(app());
        $this->assertSame(0, $this->rows()->count(), 'the listener is the only writer');
        $this->assertStringContainsString('schedule-', (string) $job->output, 'the output file the ledger reads its head from');
    }

    public function test_a_held_job_is_recorded_as_held_with_its_reason_once_not_as_an_overlap_and_not_every_tick(): void
    {
        $job = $this->job('leave:escalate', true);

        event(new ScheduledTaskSkipped($job));
        event(new ScheduledTaskSkipped($job));
        event(new ScheduledTaskSkipped($job));

        $rows = $this->rows();
        $this->assertCount(1, $rows, 'consecutive identical skips are one row, so the ledger does not grow by a row every tick');
        $this->assertSame('skipped', $rows[0]->status);
        $this->assertStringContainsString('SCHEDULER_HOLD', (string) $rows[0]->output_head);
        $this->assertStringNotContainsString('previous run had not finished', (string) $rows[0]->output_head);
        $this->assertNotNull($rows[0]->finished_at);
    }

    public function test_a_graph_drain_skipped_for_its_missing_table_says_so_in_the_ledger(): void
    {
        $job = $this->job('g2g:graph-drain', true);

        event(new ScheduledTaskSkipped($job));

        $this->assertStringContainsString('g2g_graph_outbox', (string) $this->rows('g2g:graph-drain')[0]->output_head);
    }

    public function test_an_overlap_skip_is_still_one_row_per_skip_because_a_job_skipped_again_and_again_is_the_finding(): void
    {
        $job = $this->job('events:project', true);

        event(new ScheduledTaskSkipped($job));
        event(new ScheduledTaskSkipped($job));

        $this->assertCount(2, $this->rows());
        $this->assertStringContainsString('previous run had not finished', (string) $this->rows()[0]->output_head);
    }

    public function test_a_run_now_still_writes_one_closed_row_through_start_and_finish(): void
    {
        TaskRunLedger::start('readiness.recompute', 6);
        TaskRunLedger::finish('readiness.recompute', 0, 'done');

        $rows = $this->rows();
        $this->assertCount(1, $rows);
        $this->assertSame('ok', $rows[0]->status);
        $this->assertSame(6, (int) $rows[0]->sub_institute_id);
        $this->assertSame('done', $rows[0]->output_head);
    }
}
