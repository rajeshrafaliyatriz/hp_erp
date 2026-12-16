<?php

namespace Tests\Feature\ProcessBuilder;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsProcessApiWorld;
use Tests\TestCase;

/**
 * The API against track A's REAL validator and REAL engine, end to end (B5 with A's side of the contract): everything else in this folder runs on fakes, so this is the file
 * that says the two tracks meet: what the controllers pass the engine is what it reads, what it refuses reaches the person in the right words and the right status, and a process
 * made and published here is one the validator accepts and the engine walks.
 *
 * Nothing here asserts what the engine or the validator decide in general (their own tests do); each test follows one person's path through the API and checks the API's answer
 * and what is left in the tables.
 */
class ApiEngineTest extends TestCase
{
    use BuildsProcessApiWorld;

    private array $boss;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProcessApiWorld();
        $this->useRealValidator();
        $this->useRealEngine();
        $this->boss = $this->makeAdmin();
    }

    protected function tearDown(): void
    {
        $this->tearDownProcessApiWorld();
        parent::tearDown();
    }

    private function as_(int $user): array
    {
        return ['h' => $this->as($user)];
    }

    /**
     * Make a process through the API: the steps `[key, type, title, assignee-or-null]` joined by the edges `[from, to, label?]`, then publish it.
     *
     * @param  list<array{0: string, 1: string, 2: string, 3?: array<string, mixed>}>  $steps
     * @param  list<array{0: string, 1: string, 2?: string}>  $edges
     * @return array{id: int, etag: string}
     */
    private function published(array $steps, array $edges, array $make = []): array
    {
        $made = $this->callApi('POST', '/processes', $this->boss, $make + ['name' => 'Walked', 'scope_type' => 'organization'])->assertCreated()->json('data');
        $saved = $this->callApi('PUT', "/processes/{$made['id']}/graph", $this->boss, [
            'etag' => $made['etag'],
            'steps' => array_map(fn (array $s) => $this->wireStep($s[0], $s[1], $s[2], $s[3] ?? []), $steps),
            'edges' => array_map(fn (array $e) => ['source_node_key' => $e[0], 'target_node_key' => $e[1], 'label' => $e[2] ?? null], $edges),
        ])->assertOk();
        $this->assertSame([], $saved->json('data.validation'), 'the real validator finds nothing wrong with the process the test made');
        $this->callApi('POST', "/processes/{$made['id']}/publish", $this->boss, ['etag' => $saved->json('data.etag')])->assertOk();

        return ['id' => $made['id'], 'etag' => $saved->json('data.etag')];
    }

    /** The assignee fields of a step given to one named person (not `person()`: the readers world already has one by that name). */
    private function assignedTo(int $user): array
    {
        return ['assignee_type' => 'specific_user', 'assignee_value' => (string) $user];
    }

    /** @return array<string, mixed> */
    private function twoSteps(): array
    {
        return $this->published(
            [['s', 'start', 'Start'], ['a', 'task', 'First step', $this->assignedTo($this->ann)], ['b', 'task', 'Second step', $this->assignedTo($this->bob)], ['e', 'end', 'Done']],
            [['s', 'a'], ['a', 'b'], ['b', 'e']]
        );
    }

    // ─── a process walked from start to end ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_process_made_published_started_and_walked_through_the_api_ends_with_every_step_done_and_every_task_closed(): void
    {
        $p = $this->twoSteps();

        $run = $this->callApi('POST', "/processes/{$p['id']}/runs", $this->boss, ['name' => 'Case 1', 'subject_label' => 'The Smith file', 'idempotency_key' => 'k1'])->assertCreated()->json('data');

        $this->assertSame(['done', 'now', 'next', 'upcoming'], array_column($run['steps'], 'state'));
        $this->assertSame(['running', 'Case 1', 'The Smith file', $this->boss['id']], [$run['status'], $run['name'], $run['subject_label'], $run['started_by']]);
        $task = DB::table('task')->where('task_allocated_to', $this->ann)->first();
        $this->assertNotNull($task, 'the person whose turn it is has a task');
        $this->assertSame(['First step', 'PENDING', '2025', $this->boss['id']], [$task->task_title, $task->status, $task->SYEAR, (int) $task->task_allocated], 'in the organisation\'s own school year, given by the person who started the run');
        $this->assertNull(DB::table('task')->where('task_allocated_to', $this->bob)->first(), 'the second person has nothing yet: assigned only when the step before is done');
        $this->assertSame($task->id, $run['steps'][1]['task']['id']);

        // ann does hers: in the run view
        $second = $this->callApi('POST', "/runs/{$run['id']}/steps/a/complete", $this->as_($this->ann), ['notes' => 'Checked'])->assertOk()->json('data');
        $this->assertSame(['done', 'done', 'now', 'next'], array_column($second['steps'], 'state'), 'the End is the one after the step now open');
        $this->assertSame('COMPLETED', DB::table('task')->where('id', $task->id)->value('status'), 'her task was closed as her');
        $this->assertNotNull(DB::table('task')->where('task_allocated_to', $this->bob)->first(), 'and now it is bob\'s turn');
        $this->assertSame([['node_key' => 'b', 'assignee_name' => 'Bob Colleague']], array_map(fn ($w) => array_intersect_key($w, ['node_key' => 1, 'assignee_name' => 1]), $second['waiting_on']));

        // bob does his: the run is over
        $done = $this->callApi('POST', "/runs/{$run['id']}/steps/b/complete", $this->as_($this->bob))->assertOk()->json('data');
        $this->assertSame(['completed', ['done' => 2, 'total' => 2]], [$done['status'], $done['progress']]);
        $this->assertSame([], $done['waiting_on']);
        $this->assertNotNull($done['completed_at']);
    }

    public function test_finishing_the_task_in_my_tasks_moves_the_run_and_the_run_view_shows_it(): void
    {
        $p = $this->twoSteps();
        $run = $this->callApi('POST', "/processes/{$p['id']}/runs", $this->boss)->assertCreated()->json('data');
        $task = (int) DB::table('task')->where('task_allocated_to', $this->ann)->value('id');

        // ann finishes the task where she finishes all her tasks
        $this->api('PATCH', "my-tasks/{$task}/status", $this->ann, ['status' => 'COMPLETED', 'remarks' => 'Done in My Tasks'])->assertOk();

        $seen = $this->callApi('GET', "/runs/{$run['id']}", $this->as_($this->bob))->assertOk()->json('data');
        $this->assertSame(['done', 'done', 'now', 'next'], array_column($seen['steps'], 'state'), 'the task is where "done" is recorded: the run followed it');
    }

    public function test_an_administrator_completes_a_step_for_somebody_with_a_reason_and_it_is_in_the_history(): void
    {
        $p = $this->twoSteps();
        $run = $this->callApi('POST', "/processes/{$p['id']}/runs", $this->boss)->assertCreated()->json('data');

        $this->callApi('POST', "/runs/{$run['id']}/steps/a/complete", $this->boss)->assertStatus(422)->assertJsonPath('message', 'Say why you are completing this step for somebody else.');
        $this->callApi('POST', "/runs/{$run['id']}/steps/a/complete", $this->boss, ['override_reason' => 'Ann is on leave'])->assertOk();

        $event = DB::table('g2g_event')->where('type', 'process.step.overridden')->first();
        $this->assertNotNull($event, 'recorded, with the reason');
        $this->assertSame('Ann is on leave', json_decode($event->payload, true)['reason']);
        $this->assertSame($this->boss['id'], (int) $event->actor_id);
    }

    public function test_a_decision_needs_its_answer_and_the_refusal_lists_the_ways_it_can_go(): void
    {
        $p = $this->published(
            [['s', 'start', 'Start'], ['d', 'decision', 'Is it fine?', $this->assignedTo($this->ann)], ['y', 'task', 'Go on', $this->assignedTo($this->bob)], ['n', 'task', 'Rework', $this->assignedTo($this->cat)], ['e', 'end', 'Done']],
            [['s', 'd'], ['d', 'y', 'Yes'], ['d', 'n', 'No'], ['y', 'e'], ['n', 'e']]
        );
        $run = $this->callApi('POST', "/processes/{$p['id']}/runs", $this->boss)->assertCreated()->json('data');

        $this->callApi('POST', "/runs/{$run['id']}/steps/d/complete", $this->as_($this->ann))->assertStatus(422)
            ->assertJsonPath('message', 'Choose which branch this step takes.')->assertJsonPath('errors', ['Yes', 'No']);

        $after = $this->callApi('POST', "/runs/{$run['id']}/steps/d/complete", $this->as_($this->ann), ['outcome' => 'No'])->assertOk()->json('data');
        $this->assertSame(['d' => 'done', 'n' => 'now'], collect($after['steps'])->whereIn('node_key', ['d', 'n'])->pluck('state', 'node_key')->all());
        $this->assertNotContains('y', array_column($after['steps'], 'node_key'), 'the branch that was not taken is not shown as coming');
        $this->assertNotNull(DB::table('task')->where('task_allocated_to', $this->cat)->first());
        $this->assertNull(DB::table('task')->where('task_allocated_to', $this->bob)->first());
    }

    public function test_a_step_for_a_role_is_taken_from_the_queue_and_only_then_has_a_task(): void
    {
        $p = $this->published(
            [['s', 'start', 'Start'], ['r', 'task', 'Review it', ['assignee_type' => 'role', 'assignee_value' => 'hr_manager']], ['e', 'end', 'Done']],
            [['s', 'r'], ['r', 'e']]
        );
        $run = $this->callApi('POST', "/processes/{$p['id']}/runs", $this->boss)->assertCreated()->json('data');
        $hr = $this->makePerson('Hari', 'hr_manager');

        $this->assertSame(0, DB::table('task')->count(), 'a task needs a person: none yet');
        $queue = $this->callApi('GET', '/queue', $hr)->assertOk()->json('data.rows');
        $this->assertSame([[$run['id'], 'Review it']], array_map(fn ($r) => [$r['run_id'], $r['title']], $queue));

        $this->callApi('POST', "/runs/{$run['id']}/steps/r/claim", $this->boss)->assertForbidden();
        $claimed = $this->callApi('POST', "/runs/{$run['id']}/steps/r/claim", $hr)->assertOk()->json('data');

        $this->assertSame([$hr['id'], 'Hari Tester'], [$claimed['steps'][1]['assignee_user_id'], $claimed['steps'][1]['assignee_name']]);
        $this->assertNotNull($claimed['steps'][1]['task'], 'now it has a person, so now it has a task');
        $this->assertSame(1, DB::table('task')->where('task_allocated_to', $hr['id'])->count());
        $this->assertSame([], $this->callApi('GET', '/queue', $hr)->json('data.rows'), 'and it is no longer waiting for somebody of the role');
    }

    public function test_cancelling_a_run_closes_it_and_its_open_tasks_and_hands_a_person_nothing_more(): void
    {
        $p = $this->twoSteps();
        $run = $this->callApi('POST', "/processes/{$p['id']}/runs", $this->boss)->assertCreated()->json('data');
        $task = (int) DB::table('task')->where('task_allocated_to', $this->ann)->value('id');

        $cancelled = $this->callApi('POST', "/runs/{$run['id']}/cancel", $this->boss, ['reason' => 'Raised by mistake'])->assertOk()->json('data');

        $this->assertSame('cancelled', $cancelled['status']);
        $this->assertSame(['done', 'cancelled'], array_column($cancelled['steps'], 'state'), 'nothing is "next" in a run that is over');
        $this->assertSame('COMPLETED', DB::table('task')->where('id', $task)->value('status'), 'there is no CANCELLED task status: it is closed, with the reason in the process\'s history');
        $this->assertNull(DB::table('task')->where('task_allocated_to', $this->bob)->first());
        $this->callApi('POST', "/runs/{$run['id']}/cancel", $this->boss)->assertStatus(422);
    }

    public function test_handing_a_step_to_somebody_moves_its_task_with_it(): void
    {
        $p = $this->twoSteps();
        $run = $this->callApi('POST', "/processes/{$p['id']}/runs", $this->boss)->assertCreated()->json('data');
        $task = (int) DB::table('task')->where('task_allocated_to', $this->ann)->value('id');

        $handed = $this->callApi('POST', "/runs/{$run['id']}/steps/a/reassign", $this->boss, ['user_id' => $this->cat, 'reason' => 'Ann is away'])->assertOk()->json('data');

        $this->assertSame([$this->cat, 'Cat Manager'], [$handed['steps'][1]['assignee_user_id'], $handed['steps'][1]['assignee_name']]);
        $this->assertSame($this->cat, (int) DB::table('task')->where('id', $task)->value('task_allocated_to'), 'the task follows the step');
    }

    public function test_starting_twice_with_one_key_is_one_run_on_the_real_engine_too(): void
    {
        $p = $this->twoSteps();
        $go = fn () => $this->callApi('POST', "/processes/{$p['id']}/runs", $this->boss, ['idempotency_key' => 'once']);

        $first = $go()->assertCreated();
        $second = $go()->assertOk();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame(1, DB::table('department_process_runs')->count());
        $this->assertSame(1, DB::table('task')->where('task_allocated_to', $this->ann)->count(), 'one task, not two');
    }

    public function test_a_school_year_the_person_names_is_used_and_one_the_organisation_does_not_have_is_refused(): void
    {
        $p = $this->twoSteps();

        $this->callApi('POST', "/processes/{$p['id']}/runs", $this->boss, ['syear' => '2031'])->assertStatus(422);
        $this->callApi('POST', "/processes/{$p['id']}/runs", $this->boss, ['syear' => '2025'])->assertCreated();

        $this->assertSame('2025', DB::table('department_process_runs')->value('syear'));
        $this->assertSame('2025', DB::table('task')->where('task_allocated_to', $this->ann)->value('SYEAR'), 'never the calendar year (2026)');
    }

    // ─── the real validator ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_real_validator_stops_a_publish_the_fake_would_have_let_through(): void
    {
        $made = $this->callApi('POST', '/processes', $this->boss, ['name' => 'Broken', 'scope_type' => 'organization'])->assertCreated()->json('data');
        $steps = [
            $this->wireStep('s', 'start', 'Start'), $this->wireStep('a', 'task', 'Reachable', $this->assignedTo($this->ann)), $this->wireStep('x', 'task', 'An island', $this->assignedTo($this->bob)),
            $this->wireStep('e', 'end', 'End'),
        ];
        $saved = $this->callApi('PUT', "/processes/{$made['id']}/graph", $this->boss, [
            'etag' => $made['etag'], 'steps' => $steps, 'edges' => [['source_node_key' => 's', 'target_node_key' => 'a'], ['source_node_key' => 'a', 'target_node_key' => 'e']],
        ])->assertOk();

        $codes = array_column($saved->json('data.validation'), 'code');
        $this->assertContains('unreachable', $codes, 'a graph with problems is SAVED, and the problems come back with it');
        $this->callApi('POST', "/processes/{$made['id']}/publish", $this->boss)->assertStatus(422)->assertJsonPath('message', 'This process is not ready to publish.');
        $this->assertSame(0, DB::table('department_process_versions')->count());
    }

    public function test_a_head_of_department_step_means_nothing_outside_a_department_and_the_real_validator_says_so(): void
    {
        $made = $this->callApi('POST', '/processes', $this->boss, ['name' => 'Heads', 'scope_type' => 'organization'])->assertCreated()->json('data');
        $saved = $this->callApi('PUT', "/processes/{$made['id']}/graph", $this->boss, [
            'etag' => $made['etag'],
            'steps' => [$this->wireStep('s', 'start', 'Start'), $this->wireStep('a', 'task', 'Ask the head', ['assignee_type' => 'department_head']), $this->wireStep('e', 'end', 'End')],
            'edges' => [['source_node_key' => 's', 'target_node_key' => 'a'], ['source_node_key' => 'a', 'target_node_key' => 'e']],
        ])->assertOk();

        $this->assertContains('scope_assignee', array_column($saved->json('data.validation'), 'code'));
    }

    public function test_more_steps_than_the_validator_allows_can_be_saved_but_not_published(): void
    {
        $made = $this->callApi('POST', '/processes', $this->boss, ['name' => 'Long', 'scope_type' => 'organization'])->assertCreated()->json('data');
        $steps = [$this->wireStep('s', 'start', 'Start')];
        $edges = [];
        for ($i = 1; $i <= 201; $i++) {
            $steps[] = $this->wireStep("t{$i}", 'task', "Step {$i}", $this->assignedTo($this->ann));
            $edges[] = ['source_node_key' => $i === 1 ? 's' : 't' . ($i - 1), 'target_node_key' => "t{$i}"];
        }
        $steps[] = $this->wireStep('e', 'end', 'End');
        $edges[] = ['source_node_key' => 't201', 'target_node_key' => 'e'];

        $saved = $this->callApi('PUT', "/processes/{$made['id']}/graph", $this->boss, ['etag' => $made['etag'], 'steps' => $steps, 'edges' => $edges])->assertOk();

        $this->assertContains('too_many_steps', array_column($saved->json('data.validation'), 'code'));
        $this->assertSame(203, DB::table('department_process_steps')->where('process_id', $made['id'])->count());
        $this->callApi('POST', "/processes/{$made['id']}/publish", $this->boss)->assertStatus(422);
    }
}
