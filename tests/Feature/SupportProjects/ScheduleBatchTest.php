<?php

namespace Tests\Feature\SupportProjects;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * WP-A6 / DT-16: `POST /api/task-management/schedule/batch`, "Move dependents". ONE transaction, all or nothing, per-item reasons, the same service as the single route.
 *
 * What proves it: after a refused batch every row of every task is byte-identical to what it was (read back, all columns), and no event exists for any of them; after an accepted batch every
 * task has its new dates and ONE event, and the events share the batch id. The failure in the middle is produced twice: once at the check (a task the caller may not move, a completed task, a
 * stale version) and once AFTER the check, between the first write and the last, by changing a task from "outside" while the transaction is open.
 */
class ScheduleBatchTest extends TestCase
{
    use SupportProjectsWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildSupportWorld(['projects' => true, 'crm' => true, 'menus' => true, 'schema' => true]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSupportWorld();
        parent::tearDown();
    }

    private function batch(int $as, array $body)
    {
        return $this->api('POST', 'task-management/schedule/batch', $as, $body);
    }

    /** @return array<int,array<string,mixed>> every column of every named task, to compare before and after */
    private function snapshot(array $ids): array
    {
        return DB::table('task')->whereIn('id', $ids)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
    }

    /** Three tasks the project's manager can move, each due 18 Dec; a chain B -> C -> D waits behind the first. */
    private function chain(): array
    {
        $project = $this->project(['manager_id' => $this->pm]);
        $tasks = [];
        foreach (['B', 'C', 'D'] as $name) {
            $id = $this->task(['task_title' => "Task {$name}", 'task_date' => '2026-12-18', 'planned_start_date' => null]);
            $this->fileTask($project, $id);
            $tasks[$name] = $id;
        }

        return $tasks;
    }

    public function test_dt16_a_batch_of_moves_is_written_in_one_act_with_one_event_per_task_sharing_a_batch_id(): void
    {
        ['B' => $b, 'C' => $c, 'D' => $d] = $this->chain();

        $response = $this->batch($this->pm, ['via' => 'gantt', 'moves' => [
            ['task_id' => $b, 'due_date' => '2026-12-21', 'expected' => ['planned_start_date' => null, 'due_date' => '2026-12-18']],
            ['task_id' => $c, 'planned_start_date' => '2026-12-21', 'due_date' => '2026-12-23'],
            ['task_id' => $d, 'due_date' => '2026-12-24'],
        ]]);

        $response->assertOk()->assertJsonPath('message', '3 tasks moved.');
        $this->assertSame(['2026-12-21', '2026-12-23', '2026-12-24'], array_map(fn ($id) => $this->taskRow($id)->task_date, [$b, $c, $d]));
        $this->assertSame('2026-12-21', $this->taskRow($c)->planned_start_date);
        $this->assertSame([true, true, true], array_column($response->json('data.results'), 'moved'));
        $this->assertSame(['2026-12-23'], [$response->json('data.results.1.schedule.due_date')]);

        $batchId = $response->json('data.batch_id');
        $this->assertNotEmpty($batchId);
        foreach ([$b, $c, $d] as $id) {
            $events = $this->eventsOf($id);
            $this->assertCount(1, $events, "task {$id}: one event");
            $this->assertSame($batchId, $events[0]['payload']['batch_id']);
            $this->assertSame('gantt', $events[0]['payload']['via']);
            $this->assertStringContainsString("batch {$batchId}", $events[0]['payload']['before']['detail']);
            $this->assertSame($this->pm, $events[0]['actor_id']);
            $this->assertSame($this->pm, (int) $this->taskRow($id)->updated_by);
        }
    }

    public function test_dt16_one_refused_move_in_the_middle_leaves_every_row_untouched_and_every_move_has_its_own_reason(): void
    {
        ['B' => $b, 'C' => $c, 'D' => $d] = $this->chain();
        $strangers = $this->task(['task_title' => 'Not in the project', 'task_date' => '2026-12-18']);   // the manager has no authority over it
        $before = $this->snapshot([$b, $c, $d, $strangers]);

        $response = $this->batch($this->pm, ['via' => 'gantt', 'moves' => [
            ['task_id' => $b, 'due_date' => '2026-12-21'],
            ['task_id' => $strangers, 'due_date' => '2026-12-22'],
            ['task_id' => $d, 'due_date' => '2026-12-24'],
        ]]);

        $response->assertStatus(422)->assertJsonPath('code', 'batch_refused')->assertJsonPath('message', 'Nothing was moved: 1 of 3 could not be.');
        $results = $response->json('results');
        $this->assertSame([true, false, true], array_column($results, 'ok'), 'the middle one is the one refused; the others passed their checks');
        $this->assertSame([false, false, false], array_column($results, 'moved'), 'but not one of them moved');
        $this->assertSame(403, $results[1]['status']);
        $this->assertSame('forbidden', $results[1]['code']);
        $this->assertSame('You can change a task only if it is yours, you gave it, or you created it.', $results[1]['message']);

        $this->assertSame($before, $this->snapshot([$b, $c, $d, $strangers]), 'every column of every task is what it was');
        foreach ([$b, $c, $d, $strangers] as $id) {
            $this->assertSame([], $this->eventsOf($id), "task {$id}: no event");
        }
    }

    public function test_dt16_every_refusal_is_reported_not_only_the_first(): void
    {
        $project = $this->project(['manager_id' => $this->pm]);
        $done = $this->task(['status' => 'COMPLETED']);
        $this->fileTask($project, $done);
        $stale = $this->task(['task_date' => '2026-12-18', 'updated_by' => $this->bob]);
        $this->fileTask($project, $stale);
        $reversed = $this->task(['task_date' => '2026-12-18']);
        $this->fileTask($project, $reversed);
        $theirs = $this->task(['sub_institute_id' => $this->OTHER_T]);
        $fine = $this->task();
        $this->fileTask($project, $fine);

        $response = $this->batch($this->pm, ['via' => 'gantt', 'moves' => [
            ['task_id' => $done, 'due_date' => '2026-12-21'],
            ['task_id' => $stale, 'due_date' => '2026-12-21', 'expected' => ['planned_start_date' => null, 'due_date' => '2026-12-01']],
            ['task_id' => $reversed, 'planned_start_date' => '2026-12-25', 'due_date' => '2026-12-21'],
            ['task_id' => $theirs, 'due_date' => '2026-12-21'],
            ['task_id' => $fine, 'due_date' => '2026-12-21'],
            ['task_id' => $fine, 'due_date' => '2026-12-22'],
            ['task_id' => 987654, 'due_date' => '2026-12-22'],
        ]]);

        $response->assertStatus(409)->assertJsonPath('code', 'batch_refused');   // a stale version makes it a conflict
        $results = $response->json('results');
        $this->assertSame([false, false, false, false, true, false, false], array_column($results, 'ok'));
        $this->assertSame(['refused', 'schedule_changed', 'refused', 'not_found', null, 'validation', 'not_found'], array_map(fn ($r) => $r['code'] ?? null, $results));
        $this->assertSame('This task is completed. Reopen it first.', $results[0]['message']);
        $this->assertSame('Bob Colleague', $results[1]['current']['updated_by_name'], 'a stale move says who changed it');
        $this->assertSame('The start date cannot be after the due date.', $results[2]['message']);
        $this->assertSame('Task not found.', $results[3]['message'], 'another organisation\'s task is not found');
        $this->assertSame('This task is in the batch twice.', $results[5]['message']);
        $this->assertSame('2026-12-18', $this->taskRow($fine)->task_date, 'the one that was fine was not moved either');
    }

    public function test_dt16_a_failure_after_the_first_write_rolls_back_every_row_and_every_event(): void
    {
        ['B' => $b, 'C' => $c, 'D' => $d] = $this->chain();
        $before = $this->snapshot([$b, $c, $d]);
        $outsider = false;
        // Somebody else moves D from "outside" the moment the first row of the batch is written: after all the checks passed, before D's turn.
        DB::listen(function ($query) use (&$outsider, $d) {
            if (! $outsider && str_starts_with($query->sql, 'update "task" set') && str_contains($query->sql, '"updated_by"')) {
                $outsider = true;
                DB::connection()->getPdo()->exec("update task set task_date = '2026-12-31' where id = {$d}");
            }
        });

        $response = $this->batch($this->pm, ['via' => 'gantt', 'moves' => [
            ['task_id' => $b, 'due_date' => '2026-12-21', 'expected' => ['planned_start_date' => null, 'due_date' => '2026-12-18']],
            ['task_id' => $c, 'due_date' => '2026-12-22', 'expected' => ['planned_start_date' => null, 'due_date' => '2026-12-18']],
            ['task_id' => $d, 'due_date' => '2026-12-24', 'expected' => ['planned_start_date' => null, 'due_date' => '2026-12-18']],
        ]]);

        $this->assertTrue($outsider, 'the outside change did happen in the middle of the transaction');
        $response->assertStatus(409)->assertJsonPath('code', 'batch_refused');
        $results = $response->json('results');
        $this->assertSame([false, false, false], array_column($results, 'moved'));
        $this->assertSame(['rolled_back', 'rolled_back', 'schedule_changed'], array_column($results, 'code'));
        $this->assertSame('2026-12-31', $results[2]['current']['due_date']);

        $after = $this->snapshot([$b, $c, $d]);
        $this->assertSame($before[0], $after[0], 'B, written first, is back as it was');
        $this->assertSame($before[1], $after[1], 'C is back as it was');
        // D too: on sqlite the "outside" writer shares the one connection, so its change is inside the transaction and goes with it. (On MariaDB it is another connection and D would
        // keep ITS date; either way the batch wrote nothing to D.)
        $this->assertSame($before[2], $after[2], 'D was not written by the batch');
        foreach ([$b, $c, $d] as $id) {
            $this->assertSame([], $this->eventsOf($id), "task {$id}: the events rolled back with the rows");
        }
    }

    public function test_the_batch_is_judged_move_by_move_by_the_callers_authority_over_each_task(): void
    {
        ['B' => $b, 'C' => $c] = $this->chain();

        // The assignee may move her own task only.
        $this->batch($this->ann, ['via' => 'gantt', 'moves' => [['task_id' => $b, 'due_date' => '2026-12-21']]])->assertOk();
        // A person with no authority over any of them is refused on all, with a reason each.
        $before = $this->snapshot([$b, $c]);
        $response = $this->batch($this->bob, ['via' => 'gantt', 'moves' => [['task_id' => $b, 'due_date' => '2026-12-22'], ['task_id' => $c, 'due_date' => '2026-12-22']]]);
        $response->assertStatus(422);
        $this->assertSame([403, 403], array_column($response->json('results'), 'status'));
        $this->assertSame($before, $this->snapshot([$b, $c]));
    }

    public function test_the_shape_of_the_request_is_validated_before_anything_is_looked_at(): void
    {
        ['B' => $b] = $this->chain();
        $before = $this->snapshot([$b]);

        $this->batch($this->pm, ['moves' => [['task_id' => $b, 'due_date' => '2026-12-21']]])->assertStatus(422)->assertJsonPath('errors.via.0', fn ($m) => is_string($m));
        $this->batch($this->pm, ['via' => 'gantt'])->assertStatus(422);
        $this->batch($this->pm, ['via' => 'gantt', 'moves' => []])->assertStatus(422);
        $this->batch($this->pm, ['via' => 'gantt', 'moves' => 'all'])->assertStatus(422);
        $this->batch($this->pm, ['via' => 'gantt', 'moves' => [['due_date' => '2026-12-21']]])->assertStatus(422);
        $this->batch($this->pm, ['via' => 'gantt', 'moves' => array_fill(0, 101, ['task_id' => $b, 'due_date' => '2026-12-21'])])->assertStatus(422);
        $this->batch($this->pm, ['via' => 'Not A Word', 'moves' => [['task_id' => $b, 'due_date' => '2026-12-21']]])->assertStatus(422);
        $this->batch($this->pm, ['via' => 'gantt', 'moves' => [['task_id' => $b, 'due_date' => '2026-12-21T18:30:00.000Z']]])->assertStatus(422);   // strict dates

        $this->assertSame($before, $this->snapshot([$b]));
        $this->assertSame([], $this->eventsOf($b));
    }

    public function test_a_batch_moves_dates_only_and_ignores_hours_and_times_it_was_never_meant_to_carry(): void
    {
        $project = $this->project(['manager_id' => $this->pm]);
        $id = $this->task(['task_date' => '2026-12-18', 'time_start' => '10:00', 'time_end' => '11:00']);
        $this->fileTask($project, $id);

        $this->batch($this->pm, ['via' => 'gantt', 'moves' => [['task_id' => $id, 'due_date' => '2026-12-21', 'time_start' => '15:00', 'time_end' => '16:00', 'estimated_hours' => 99]]])->assertOk();

        $row = $this->taskRow($id);
        $this->assertSame('2026-12-21', $row->task_date);
        $this->assertSame(['10:00', '11:00'], [$row->time_start, $row->time_end], 'the time of day is untouched');
        $this->assertNull($row->estimated_hours);
    }

    public function test_a_batch_needs_a_token_and_a_school_year(): void
    {
        $this->json('POST', '/api/task-management/schedule/batch?syear=2025', ['via' => 'gantt', 'moves' => [['task_id' => 1]]])->assertStatus(401);
        $this->withHeaders($this->as($this->pm))->json('POST', '/api/task-management/schedule/batch', ['via' => 'gantt', 'moves' => [['task_id' => 1]]])->assertStatus(422)
            ->assertJsonPath('message', 'syear is required.');
    }
}
