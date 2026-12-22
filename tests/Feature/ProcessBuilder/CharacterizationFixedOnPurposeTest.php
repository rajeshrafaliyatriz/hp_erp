<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Engine\ProcessCaller;
use App\Domain\Process\Engine\ProcessRunEngine;
use App\Services\TaskManagement\LinkedTaskService;
use App\Services\TaskManagement\TaskStatusWriter;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Process Builder, Track A, step A1 (second half): the things today's Department process routes did that the contract CHANGES ON PURPOSE.
 *
 * Each test was first written to pin the behaviour of the UNMODIFIED code (it was green there before any production file was touched; that run is saved in
 * `_evidence/oracle/A1-characterization-before-change.txt`). Each carries a `// changes in A4: <why>` comment saying what the contract turns it into and, after BEFORE, what
 * it used to do. When the change landed the test was flipped to assert the new behaviour. The lead reads this class for the list of deliberate changes, and
 * `CharacterizationTest` for proof that nothing else moved: that class never needed a change for these.
 *
 * The last five tests are Track D's (`// changes in D`, finding PB-35): the old routes now answer to the Process builder's rights. Each is something the old routes let ANY token
 * do; `CharacterizationTest` was moved off those assertions (a person who may still see the run, or who holds a right, makes the call) and the new answer is pinned here.
 */
class CharacterizationFixedOnPurposeTest extends TestCase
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

    // changes in A2: a decision and a milestone are people's steps too, so they need somebody to do them before the process publishes (CONTRACT section 3: "human steps = task,
    // approval, decision, milestone"). BEFORE: only a task and an approval did, so a decision nobody owned published and then waited for ever with no inbox to find it in.
    public function test_a_decision_and_a_milestone_need_somebody_to_do_them_before_the_process_publishes(): void
    {
        $p = $this->makeProcess(
            [
                'start' => $this->n('start'), 'd' => $this->n('decision', 'Go?'), 'm' => $this->n('milestone', 'Halfway'), 'a' => $this->n('task', 'Do it', ['specific_user', $this->ann]),
                'end' => $this->n('end'),
            ],
            [['start', 'd'], ['d', 'm', 'Yes'], ['d', 'a', 'No'], ['m', 'end'], ['a', 'end']]
        );

        $refused = $this->req('POST', "department-processes/{$p}/publish", $this->admin);
        $refused->assertStatus(422)->assertJsonPath('errors', ['"Go?" needs an assignee before publishing.', '"Halfway" needs an assignee before publishing.']);

        DB::table('department_process_steps')->where('process_id', $p)->whereIn('node_key', ['d', 'm'])->update(['assignee_type' => 'department_head']);
        $this->req('POST', "department-processes/{$p}/publish", $this->admin)->assertOk()->assertJsonPath('data.status', 'active');
    }

    // changes in A4: the task carries the school year the organisation runs on (tenant 6 runs on 2025), never the calendar year, so its own assignee can find it and finish it
    // (findings PB-09 / PB-25). BEFORE: the calendar year, "2026": invisible in My Tasks, and the assignee's own attempt to complete it was a 404.
    public function test_the_task_a_step_raises_carries_the_organisations_school_year_so_its_assignee_can_finish_it(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->admin);
        $task = $this->tasks()[0];

        $this->assertSame('2025', (string) $task->SYEAR, 'the organisation\'s school year, not the calendar year 2026');
        $this->assertSame('2025', $this->runRow($run)->syear, 'the run remembers the year its tasks carry');

        $this->api('PATCH', "my-tasks/{$task->id}/status", $this->ann, ['status' => 'COMPLETED', 'remarks' => 'Done'])->assertOk();
        $this->assertSame('completed', $this->runRow($run)->status, 'and finishing the task finished the run (see TaskSyncTest)');
    }

    // changes in A4: while linked tasks are on, the task is joined to its step by a `task_links` row (type process_step, source = the run step's id) so every task screen shows
    // where it came from; while they are off it is raised under the key `process-step-{runStepId}`. The description says "Process: <name> - step n of m" and the person gets the
    // in-app "New task" notice. BEFORE: key `dept-process-run-{run}-{node}`, no link, the fixed sentence 'Raised from the process "<name>".', and nobody was told.
    public function test_the_task_is_raised_with_a_link_to_its_step_a_readable_description_and_a_notice(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->admin);
        $step = $this->runStep($run, 'a');
        $task = $this->tasks()[0];

        $this->assertSame('Process: Onboarding · step 1 of 1', $task->task_description);
        $link = DB::table('task_links')->first();
        $this->assertSame(LinkedTaskService::PROCESS_STEP, $link->source_type);
        $this->assertSame((int) $step->id, (int) $link->source_id);
        $this->assertSame((int) $task->id, (int) $link->task_id);
        $this->assertSame(0, DB::table('task_management_idempotency_keys')->where('idempotency_key', "dept-process-run-{$run}-a")->count(), 'the old key is no longer written');

        $bell = DB::table('task_management_notifications')->get();
        $this->assertCount(1, $bell);
        $this->assertSame($this->ann, (int) $bell[0]->user_id);
        $this->assertSame('task_assigned', $bell[0]->type);
        $this->assertSame('New task: Collect documents', $bell[0]->title);
        $this->assertSame('Process: Onboarding', $bell[0]->body);
        $this->assertSame((int) $task->id, (int) $bell[0]->task_id);
    }

    // changes in A4: approval, decision and milestone steps raise a task as well, so the people who do them have an inbox (finding PB-08). BEFORE: only a `task` step did.
    public function test_an_approval_a_decision_and_a_milestone_raise_a_task_for_their_person(): void
    {
        $p = $this->makeProcess(
            [
                'start' => $this->n('start'), 'ap' => $this->n('approval', 'Sign off', ['specific_user', $this->ann]),
                'd' => $this->n('decision', 'Go?', ['specific_user', $this->bob]), 'm' => $this->n('milestone', 'Halfway', ['specific_user', $this->cat]), 'end' => $this->n('end'),
            ],
            [['start', 'ap'], ['start', 'd'], ['start', 'm'], ['ap', 'end'], ['d', 'end', 'Yes'], ['d', 'end', 'No'], ['m', 'end']]
        );

        $run = $this->startRun($this->published($p), $this->admin);

        $this->assertSame(['start' => 'completed', 'ap' => 'in_progress', 'd' => 'in_progress', 'm' => 'in_progress'], $this->states($run));
        $this->assertSame(['Sign off', 'Go?', 'Halfway'], array_column($this->tasks(), 'task_title'));
        $this->assertSame([$this->ann, $this->bob, $this->cat], array_map('intval', array_column($this->tasks(), 'task_allocated_to')));
        $this->assertSame((int) $this->tasks()[0]->id, (int) $this->runStep($run, 'ap')->task_id);
    }

    // changes in A4: the person who STARTED the run gives every step's task, including the one a person takes by claiming it. BEFORE: whoever completed the step before it
    // (and, on a claim, the claimer gave it to themself), so the giver kept changing hands down the run.
    public function test_the_giver_of_every_task_is_the_person_who_started_the_run(): void
    {
        $p = $this->makeProcess(
            [
                'start' => $this->n('start'), 'a' => $this->n('task', 'First', ['specific_user', $this->ann]), 'b' => $this->n('task', 'Second', ['specific_user', $this->bob]),
                'r' => $this->n('task', 'Role step', ['role', 'hr']), 'end' => $this->n('end'),
            ],
            [['start', 'a'], ['a', 'b'], ['b', 'r'], ['r', 'end']]
        );
        $run = $this->startRun($this->published($p), $this->admin);

        $this->complete($run, 'a', $this->ann)->assertOk();
        $this->complete($run, 'b', $this->bob)->assertOk();
        $this->assertCount(2, $this->tasks(), 'the role step raises nothing until somebody takes it');
        $this->req('POST', "department-process-runs/{$run}/steps/r/claim", $this->hr)->assertOk();

        $this->assertCount(3, $this->tasks());
        $this->assertSame([$this->admin, $this->admin, $this->admin], array_map('intval', array_column($this->tasks(), 'task_allocated')));
        $this->assertSame($this->hr, (int) $this->tasks()[2]->task_allocated_to);
    }

    // changes in A4: the run view and the task are one record: completing the step completes its task as the person (finding PB-07). BEFORE: the task stayed PENDING for ever.
    public function test_completing_a_step_completes_its_task_as_the_person(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->admin);

        $this->complete($run, 'a', $this->ann)->assertOk();

        $this->assertSame('completed', $this->runRow($run)->status);
        $task = $this->tasks()[0];
        $this->assertSame('COMPLETED', $task->status);
        $this->assertSame($this->ann, (int) $task->updated_by, 'finished by Ann, not by "the linked record"');
        $this->assertNotSame('approved', $task->approve_status, 'a person did this work, so it is not stamped as settled by its source');
    }

    // changes in A4: the run follows the task: finishing the task in My Tasks completes its step and the run goes on (finding PB-07). BEFORE: nothing was listening.
    public function test_finishing_the_task_completes_the_step_and_the_run_goes_on(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->admin);

        $move = app(TaskStatusWriter::class)->moveTo((int) $this->tasks()[0]->id, 'COMPLETED', $this->T, $this->ann);

        $this->assertTrue($move['ok']);
        $step = $this->runStep($run, 'a');
        $this->assertSame('completed', $step->status);
        $this->assertSame($this->ann, (int) $step->completed_by);
        $this->assertSame('completed', $this->runRow($run)->status);
    }

    // changes in A4: cancelling closes the run's open steps (`cancelled`) and finishes their tasks from the source with "Cancelled with the process" (there is no cancelled task
    // status), so nothing nobody can do any more stays on somebody's list. BEFORE: the steps stayed in progress and the tasks PENDING for ever.
    public function test_cancelling_a_run_cancels_its_open_steps_and_finishes_their_tasks_from_the_source(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->admin);

        $this->req('POST', "department-process-runs/{$run}/cancel", $this->admin)->assertOk();

        $this->assertSame('cancelled', $this->runRow($run)->status);
        $this->assertSame('cancelled', $this->runStep($run, 'a')->status);
        $this->assertSame('completed', $this->runStep($run, 'start')->status, 'a step that was done stays done');
        $task = $this->tasks()[0];
        $this->assertSame('COMPLETED', $task->status);
        $this->assertSame('Cancelled with the process', $task->approve_remarks);
        $this->assertNotNull(DB::table('task_links')->value('source_completed_at'), 'marked as finished by its source');
        $this->assertContains('process.run.cancelled', $this->timeline($run));
    }

    private function fanIn(): int
    {
        $p = $this->makeProcess(
            [
                'start' => $this->n('start'), 'a' => $this->n('task', 'A', ['specific_user', $this->ann]), 'b' => $this->n('task', 'B', ['specific_user', $this->bob]),
                'c' => $this->n('task', 'C', ['specific_user', $this->cat]), 'end' => $this->n('end'),
            ],
            [['start', 'a'], ['start', 'b'], ['a', 'c'], ['b', 'c'], ['c', 'end']]
        );

        return $this->startRun($this->published($p), $this->admin);
    }

    // changes in A4: an AND-join. A step that two branches lead into waits until every branch that was taken has finished. BEFORE: the first branch to arrive started it
    // ("first arrival wins") and the second one's arrival was thrown away, so C began while B was still being done.
    public function test_where_two_branches_meet_the_next_step_waits_for_both(): void
    {
        $run = $this->fanIn();
        $this->assertSame(['start' => 'completed', 'a' => 'in_progress', 'b' => 'in_progress'], $this->states($run), 'both branches start together');

        $this->complete($run, 'a', $this->ann)->assertOk();
        $this->assertSame(['start' => 'completed', 'a' => 'completed', 'b' => 'in_progress'], $this->states($run), 'C waits for B');
        $this->assertSame(['b'], json_decode($this->runRow($run)->current_step_node_keys, true));

        $this->complete($run, 'b', $this->bob)->assertOk();
        $this->assertSame(['start' => 'completed', 'a' => 'completed', 'b' => 'completed', 'c' => 'in_progress'], $this->states($run), 'now C starts, once');
        $this->assertSame($this->cat, (int) $this->runStep($run, 'c')->assignee_user_id);
    }

    // changes in A4: the run completes when no step is active and an End was reached; reaching one End no longer abandons the branches still going. BEFORE: the first End
    // closed the run and the other branch stayed open with nobody able to finish it.
    public function test_reaching_one_end_does_not_close_the_run_while_another_branch_is_still_going(): void
    {
        $p = $this->makeProcess(
            [
                'start' => $this->n('start'), 'a' => $this->n('task', 'A', ['specific_user', $this->ann]), 'b' => $this->n('task', 'B', ['specific_user', $this->bob]),
                'end1' => $this->n('end', 'Done A'), 'end2' => $this->n('end', 'Done B'),
            ],
            [['start', 'a'], ['start', 'b'], ['a', 'end1'], ['b', 'end2']]
        );
        $run = $this->startRun($this->published($p), $this->admin);

        $this->complete($run, 'a', $this->ann)->assertOk();
        $this->assertSame('running', $this->runRow($run)->status);
        $this->assertSame('completed', $this->runStep($run, 'end1')->status);
        $this->assertSame(['b'], json_decode($this->runRow($run)->current_step_node_keys, true));

        $this->complete($run, 'b', $this->bob)->assertOk();
        $this->assertSame('completed', $this->runRow($run)->status);
        $this->assertNotNull($this->runRow($run)->completed_at);
        $this->assertSame(1, collect($this->timeline($run))->filter(fn ($e) => $e === 'process.run.completed')->count());
    }

    // changes in A4: a step that is not a decision and has several ways out starts all of them together (an AND-split). BEFORE: it could never be completed: the route asked
    // for a branch name and there were none to choose.
    public function test_a_step_with_two_ways_out_that_is_not_a_decision_starts_both(): void
    {
        $p = $this->makeProcess(
            [
                'start' => $this->n('start'), 'a' => $this->n('task', 'A', ['specific_user', $this->ann]), 'b' => $this->n('task', 'B', ['specific_user', $this->bob]),
                'c' => $this->n('task', 'C', ['specific_user', $this->cat]), 'end' => $this->n('end'),
            ],
            [['start', 'a'], ['a', 'b'], ['a', 'c'], ['b', 'end'], ['c', 'end']]
        );
        $run = $this->startRun($this->published($p), $this->admin);

        $this->complete($run, 'a', $this->ann)->assertOk();

        $this->assertSame(['start' => 'completed', 'a' => 'completed', 'b' => 'in_progress', 'c' => 'in_progress'], $this->states($run));
        $this->assertSame(['b', 'c'], json_decode($this->runRow($run)->current_step_node_keys, true));
    }

    // changes in A4: claim and skip refuse on a run that is over ("This run is no longer active."). BEFORE they ignored the run's status, and a skip on a cancelled run even
    // activated the End and turned the cancelled run into a completed one.
    public function test_claim_and_skip_refuse_on_a_run_that_is_already_over(): void
    {
        $role = $this->makeProcess(
            ['start' => $this->n('start'), 'r' => $this->n('task', 'Review', ['role', 'hr']), 'end' => $this->n('end')],
            [['start', 'r'], ['r', 'end']]
        );
        $runA = $this->startRun($this->published($role), $this->admin);
        $this->req('POST', "department-process-runs/{$runA}/cancel", $this->admin)->assertOk();
        // by the person who started it: somebody with no part in a run finds it "not found" (test_a_run_a_person_has_no_part_in_is_not_found_by_every_action)
        $this->req('POST', "department-process-runs/{$runA}/steps/r/claim", $this->admin)->assertStatus(422)->assertJsonPath('message', 'This run is no longer active.');
        $this->assertNull($this->runStep($runA, 'r')->assignee_user_id);

        $optional = $this->makeProcess(
            ['start' => $this->n('start'), 'o' => $this->n('task', 'Optional', ['specific_user', $this->ann], ['is_required' => 0]), 'end' => $this->n('end')],
            [['start', 'o'], ['o', 'end']]
        );
        $runB = $this->startRun($this->published($optional), $this->admin);
        $this->req('POST', "department-process-runs/{$runB}/cancel", $this->admin)->assertOk();
        $this->req('POST', "department-process-runs/{$runB}/steps/o/skip", $this->ann)->assertStatus(422)->assertJsonPath('message', 'This run is no longer active.');
        $this->assertSame('cancelled', $this->runRow($runB)->status, 'a cancelled run stays cancelled');
    }

    // changes in A4: only a step that is waiting for somebody can be claimed. BEFORE the claim of a step that was already finished (here the Start, which has nobody) put it
    // back to in progress.
    public function test_a_finished_step_cannot_be_claimed(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->admin);

        $this->req('POST', "department-process-runs/{$run}/steps/start/claim", $this->admin)->assertStatus(422)->assertJsonPath('message', 'Step is not awaiting action');

        $start = $this->runStep($run, 'start');
        $this->assertSame('completed', $start->status);
        $this->assertNull($start->assignee_user_id);
    }

    // changes in A4: a named person must be an ACTIVE member of THIS organisation (finding: cross-tenant assignee). Anybody else leaves the step waiting for somebody to take it
    // and flags it for the process owner. BEFORE: whatever user id the step held was trusted, another organisation's included, and a task was raised for them in this one.
    public function test_a_step_for_a_person_of_another_organisation_is_not_given_to_them(): void
    {
        $p = $this->makeProcess(
            ['start' => $this->n('start'), 'a' => $this->n('task', 'For a stranger', ['specific_user', $this->olive]), 'end' => $this->n('end')],
            [['start', 'a'], ['a', 'end']]
        );

        $run = $this->startRun($this->published($p), $this->admin);

        $step = $this->runStep($run, 'a');
        $this->assertNull($step->assignee_user_id);
        $this->assertSame('pending', $step->status);
        $this->assertSame([], $this->tasks());
        $this->assertContains('process.step.attention:a', $this->timeline($run));
        $flag = DB::table('department_process_run_events')->where('event_type', 'process.step.attention')->first();
        $this->assertSame('assignee_not_active', json_decode($flag->payload, true)['reason']);
    }

    // changes in A4: a step a person does always has a due time, and it is the same one as its task (the step's own SLA, else three days), so the "due soon" flag can see it.
    // BEFORE `due_at` was empty while the task was due in three days.
    public function test_a_step_without_an_sla_is_due_when_its_task_is_due(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->admin);

        $this->assertSame('2026-12-11 09:00:00', $this->runStep($run, 'a')->due_at);
        $this->assertSame('2026-12-11', $this->tasks()[0]->task_date);
    }

    // changes in A4: a wait step with no duration is no wait at all and completes at once. BEFORE the clock skipped a wait step that had no due time, so it never ended.
    public function test_a_wait_step_with_no_duration_completes_at_once(): void
    {
        $p = $this->makeProcess(
            ['start' => $this->n('start'), 'w' => $this->n('wait_delay', 'Wait'), 'a' => $this->n('task', 'Collect', ['specific_user', $this->ann]), 'end' => $this->n('end')],
            [['start', 'w'], ['w', 'a'], ['a', 'end']]
        );
        $run = $this->startRun($this->published($p), $this->admin);

        $this->assertSame(['start' => 'completed', 'w' => 'completed', 'a' => 'in_progress'], $this->states($run));

        Carbon::setTestNow('2027-02-01 09:00:00');
        Artisan::call('process-runs:scan-due');
        $this->assertStringContainsString('Scanned: 0 elapsed wait step(s) found, 0 completed.', Artisan::output());
    }

    // changes in A4: the old routes only reach processes of a DEPARTMENT (department_id > 0): a process of the organisation or of a module (department_id 0) is not found
    // through them, so a token that can use these routes cannot read or act on one by guessing its id. BEFORE any process of the organisation answered, whatever its scope.
    public function test_a_process_that_belongs_to_no_department_is_not_reachable_through_the_department_routes(): void
    {
        $p = $this->publishedDirectly($this->oneStepProcess(['department_id' => 0, 'scope_type' => 'organization']));

        $this->req('GET', "department-processes/{$p}", $this->admin)->assertNotFound()->assertJsonPath('message', 'Process not found');
        $this->req('PUT', "department-processes/{$p}", $this->admin, ['name' => 'Changed'])->assertNotFound();
        $this->req('DELETE', "department-processes/{$p}", $this->admin)->assertNotFound();
        $this->req('POST', "department-processes/{$p}/publish", $this->admin)->assertNotFound();
        $this->req('POST', "department-processes/{$p}/duplicate", $this->admin)->assertNotFound();
        $this->req('POST', "department-processes/{$p}/runs", $this->ann)->assertNotFound()->assertJsonPath('message', 'Process not found');
        $this->assertSame('Onboarding', DB::table('department_processes')->where('id', $p)->value('name'), 'nothing was changed');
        $this->assertNull(DB::table('department_processes')->where('id', $p)->value('deleted_at'));

        // a run of such a process (started through the engine, as the new API does) is invisible to the old run routes
        $run = app(ProcessRunEngine::class)->start(DB::table('department_processes')->where('id', $p)->first(), new ProcessCaller($this->ann, $this->T), []);
        $this->req('GET', "department-process-runs/{$run}", $this->ann)->assertNotFound();
        $this->req('POST', "department-process-runs/{$run}/cancel", $this->ann)->assertNotFound();
        $this->complete($run, 'a', $this->ann)->assertNotFound();
        $this->assertSame([], $this->req('GET', "department-process-runs?process_id={$p}", $this->ann)->json('data'));
        $this->assertSame('running', $this->runRow($run)->status);
    }

    // changes in D (finding PB-35): the old Department routes ask for a RIGHT per verb. A person who holds neither the Process builder's row nor the Department Management row for it gets the
    // gate's own refusal (403) and nothing is read or written. BEFORE any token could list, read, make, change, publish and delete a department's processes. (The matrix of persons and verbs
    // is OldDoorsTest.)
    public function test_a_person_with_no_right_cannot_read_or_change_a_departments_processes(): void
    {
        $p = $this->published($this->oneStepProcess());

        foreach ([
            ['GET', "department-processes?department_id={$this->deptId}"], ['GET', "department-processes/{$p}"], ['GET', "department-processes/{$p}/history"],
            ['POST', 'department-processes'], ['PUT', "department-processes/{$p}"], ['PUT', "department-processes/{$p}/canvas"], ['POST', "department-processes/{$p}/publish"],
            ['DELETE', "department-processes/{$p}"],
        ] as [$method, $uri]) {
            $this->req($method, $uri, $this->ann, ['department_id' => $this->deptId, 'name' => 'Mine now', 'steps' => [], 'edges' => []])
                ->assertForbidden()->assertJsonPath('message', 'Your role does not have access to this screen.');
        }

        $this->assertSame('Onboarding', DB::table('department_processes')->where('id', $p)->value('name'));
        $this->assertNull(DB::table('department_processes')->where('id', $p)->value('deleted_at'));
        $this->assertSame(1, DB::table('department_processes')->count(), 'nothing was made');
        $this->assertSame(1, DB::table('department_process_versions')->where('process_id', $p)->count(), 'nothing was published');
    }

    // changes in D (PB-35): what a person has no part in is "not found", whatever they try, and the list does not show it. A person is part of a run when they started it or hold one of its
    // steps, head its department, or hold View on department processes (or, to take a step nobody holds yet, hold its role). BEFORE any token could read any run of the organisation, cancel
    // it, and complete or skip its steps.
    public function test_a_run_a_person_has_no_part_in_is_not_found_by_every_action(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->admin);

        $this->req('GET', "department-process-runs/{$run}", $this->bob)->assertNotFound()->assertJsonPath('status', 0)->assertJsonPath('message', 'Run not found');
        $this->req('POST', "department-process-runs/{$run}/cancel", $this->bob)->assertNotFound()->assertJsonPath('message', 'Run not found');
        $this->req('POST', "department-process-runs/{$run}/steps/a/claim", $this->bob)->assertNotFound()->assertJsonPath('message', 'Run not found');
        $this->complete($run, 'a', $this->bob)->assertNotFound()->assertJsonPath('message', 'Run not found');
        $this->req('POST', "department-process-runs/{$run}/steps/a/skip", $this->bob)->assertNotFound()->assertJsonPath('message', 'Run not found');
        $this->assertSame([], $this->req('GET', "department-process-runs?department_id={$this->deptId}", $this->bob)->assertOk()->json('data'));

        $this->assertSame('running', $this->runRow($run)->status);
        $this->assertSame('in_progress', $this->runStep($run, 'a')->status);
    }

    // changes in D (PB-35): a run is cancelled by the person who started it and by the people who may act in a step's place (an administrator, the head of its department, a holder of Edit);
    // anybody else who can see it is refused. BEFORE anybody with a token could, the step's own person and a stranger alike.
    public function test_only_the_people_who_manage_a_run_can_cancel_it(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->dan);

        $this->req('POST', "department-process-runs/{$run}/cancel", $this->ann)
            ->assertForbidden()->assertJsonPath('status', 0)->assertJsonPath('message', 'You are not allowed to cancel this run.');
        $this->assertSame('running', $this->runRow($run)->status, 'Ann holds a step of it and can see it, but it is not hers to cancel');

        $this->req('POST', "department-process-runs/{$run}/cancel", $this->admin)->assertOk();   // an administrator may, though they did not start it
        $this->assertSame('cancelled', $this->runRow($run)->status);
    }

    // changes in D (PB-35): a step is skipped by the person it is for, or by somebody who may act in their place. BEFORE anybody with a token could ("whoever pressed Skip").
    public function test_only_the_person_a_step_is_for_or_somebody_who_may_act_in_their_place_can_skip_it(): void
    {
        $p = $this->makeProcess(
            ['start' => $this->n('start'), 'o' => $this->n('task', 'Optional step', ['specific_user', $this->ann], ['is_required' => 0]), 'end' => $this->n('end')],
            [['start', 'o'], ['o', 'end']]
        );
        $run = $this->startRun($this->published($p), $this->dan);   // Dan can see the run he started, and the step is not his

        $this->req('POST', "department-process-runs/{$run}/steps/o/skip", $this->dan)->assertForbidden()->assertJsonPath('status', 0)->assertJsonPath('message', 'This step is not yours to skip.');
        $this->assertSame('in_progress', $this->runStep($run, 'o')->status);

        $this->req('POST', "department-process-runs/{$run}/steps/o/skip", $this->admin)->assertOk();
        $this->assertSame('skipped', $this->runStep($run, 'o')->status);
        $this->assertSame($this->admin, (int) $this->runStep($run, 'o')->completed_by);
    }

    // changes in D (PB-35): a step that is somebody else's is completed in their place by an administrator, the head of the department or a holder of Edit, and only with a reason, which the
    // run's history keeps (`process.step.overridden`). BEFORE nobody could: the old route built a caller with no flags, so even the administrator was told "This step is assigned to somebody else."
    public function test_an_administrator_completes_somebody_elses_step_only_with_a_reason(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->admin);

        $this->complete($run, 'a', $this->admin)->assertStatus(422)->assertJsonPath('status', 0)->assertJsonPath('message', 'Say why you are completing this step for somebody else.');
        $this->complete($run, 'a', $this->admin, ['override_reason' => '   '])->assertStatus(422)->assertJsonPath('message', 'Say why you are completing this step for somebody else.');
        $this->assertSame('in_progress', $this->runStep($run, 'a')->status);

        $this->complete($run, 'a', $this->admin, ['override_reason' => 'Ann is on leave'])->assertOk();
        $step = $this->runStep($run, 'a');
        $this->assertSame('completed', $step->status);
        $this->assertSame($this->admin, (int) $step->completed_by);
        $this->assertContains('process.step.overridden:a', $this->timeline($run));
    }

    /**
     * 15 Dec 2026 (the cold review): a Notify step used to publish with nobody named and, when the run reached it, complete at once and tell nobody. It now names the one
     * person it tells (an in-app notice, nothing outside the app), so Publish asks for them, through the old route as through the new API.
     */
    public function test_a_notify_step_that_names_nobody_no_longer_publishes(): void
    {
        $p = $this->makeProcess(
            ['start' => $this->n('start'), 'n' => $this->n('notification', 'Tell everyone'), 'end' => $this->n('end')],
            [['start', 'n'], ['n', 'end']]
        );

        $this->req('POST', "department-processes/{$p}/publish", $this->admin)->assertStatus(422)->assertJsonPath('message', 'Process is not ready to publish')
            ->assertJsonPath('errors.0', 'Say who is told by "Tell everyone": a named person, or somebody who takes part in the run.');
        $this->assertSame(0, (int) DB::table('department_processes')->where('id', $p)->value('current_version'));

        DB::table('department_process_steps')->where('process_id', $p)->where('node_key', 'n')->update(['assignee_type' => 'specific_user', 'assignee_value' => (string) $this->ann]);
        $this->req('POST', "department-processes/{$p}/publish", $this->admin)->assertOk();
    }

    /** A system template that has a Notify step (the review template of the old library) starts as a draft as before, and publishes once somebody is named to be told. */
    public function test_a_template_with_a_notify_step_publishes_once_somebody_is_named_to_be_told(): void
    {
        $created = $this->req('POST', 'department-processes', $this->admin, ['department_id' => $this->deptId, 'name' => 'Reviews', 'category' => 'performance_review', 'template_key' => 'performance_review']);
        $created->assertCreated();
        $id = (int) $created->json('data.id');

        $this->req('POST', "department-processes/{$id}/publish", $this->admin)->assertStatus(422);

        DB::table('department_process_steps')->where('process_id', $id)->where('step_type', 'notification')->update(['assignee_type' => 'run_starter', 'assignee_value' => null]);
        $this->req('POST', "department-processes/{$id}/publish", $this->admin)->assertOk()->assertJsonPath('data.status', 'active');
    }
}
