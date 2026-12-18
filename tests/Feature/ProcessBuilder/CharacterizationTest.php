<?php

namespace Tests\Feature\ProcessBuilder;

use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Process Builder, Track A, step A1: what the Department process routes do TODAY, pinned through the real routes (`/api/department-processes...`,
 * `/api/department-process-runs...`) with real Sanctum tokens, before the engine moves out of its controller.
 *
 * Written against the UNMODIFIED controllers and green there. The same file must stay green after the validator and the engine are extracted (A2, A3): it is the proof
 * that the refactor changed nothing by accident. What the contract changes ON PURPOSE (a parallel join, tasks for approvals, the school year, ...) is NOT here: it is in
 * `CharacterizationFixedOnPurposeTest`, each test with a `// changes in A4: <why>` comment, so the lead can read the list of deliberate changes in one place.
 *
 * Which KIND of check: feature tests on the in-memory database (`BuildsProcessWorld`), the real routes, the real Task Management tables and the real event recorder.
 */
class CharacterizationTest extends TestCase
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

    /** Publish and return the list of problems the publish refused with (asserting that it did refuse). @return list<string> */
    private function problemsOf(int $processId): array
    {
        $response = $this->req('POST', "department-processes/{$processId}/publish", $this->admin);
        $response->assertStatus(422)->assertJsonPath('status', 0)->assertJsonPath('message', 'Process is not ready to publish');

        return $response->json('errors');
    }

    // ── publish: the graph check, one rule at a time ───────────────────────────────────────────

    public function test_an_empty_process_cannot_be_published(): void
    {
        $this->assertSame(['Add at least a Start and an End step before publishing.'], $this->problemsOf($this->makeProcess([], [])));
    }

    public function test_a_process_needs_exactly_one_start(): void
    {
        $none = $this->makeProcess(['a' => $this->n('task', 'Collect', ['specific_user', $this->ann]), 'end' => $this->n('end')], [['a', 'end']]);
        $this->assertSame(['A process must have exactly one Start step (found 0).', '"Collect" is not connected from any step.'], $this->problemsOf($none));

        $two = $this->makeProcess(
            ['s1' => $this->n('start'), 's2' => $this->n('start'), 'a' => $this->n('task', 'Collect', ['specific_user', $this->ann]), 'end' => $this->n('end')],
            [['s1', 'a'], ['s2', 'a'], ['a', 'end']]
        );
        $this->assertSame(['A process must have exactly one Start step (found 2).'], $this->problemsOf($two));
    }

    public function test_a_process_needs_an_end_and_every_other_step_needs_a_way_out(): void
    {
        $noEnd = $this->makeProcess(['start' => $this->n('start'), 'a' => $this->n('task', 'Collect', ['specific_user', $this->ann])], [['start', 'a']]);

        $this->assertSame(['A process must have at least one End step.', '"Collect" has no outgoing connection.'], $this->problemsOf($noEnd));
    }

    public function test_a_step_nothing_leads_to_is_reported_twice_once_as_unconnected_and_once_as_unreachable(): void
    {
        $p = $this->makeProcess(
            ['start' => $this->n('start'), 'a' => $this->n('task', 'Collect', ['specific_user', $this->ann]), 'orphan' => $this->n('task', 'Orphan', ['specific_user', $this->ann]), 'end' => $this->n('end')],
            [['start', 'a'], ['a', 'end'], ['orphan', 'end']]
        );

        $this->assertSame(['"Orphan" is not connected from any step.', '"Orphan" is not reachable from Start.'], $this->problemsOf($p));
    }

    public function test_a_step_that_leads_nowhere_is_reported(): void
    {
        $p = $this->makeProcess(
            ['start' => $this->n('start'), 'a' => $this->n('task', 'Collect', ['specific_user', $this->ann]), 'c' => $this->n('task', 'Dead end', ['specific_user', $this->ann]), 'end' => $this->n('end')],
            [['start', 'a'], ['a', 'end'], ['a', 'c']]
        );

        $this->assertSame(['"Dead end" has no outgoing connection.'], $this->problemsOf($p));
    }

    public function test_a_decision_needs_two_labeled_branches(): void
    {
        $nodes = ['start' => $this->n('start'), 'd' => $this->n('decision', 'Approve?', ['department_head']), 'a' => $this->n('task', 'Do it', ['specific_user', $this->ann]), 'end' => $this->n('end')];
        $message = 'Decision step "Approve?" needs at least two labeled branches.';

        $oneBranch = $this->makeProcess($nodes, [['start', 'd'], ['d', 'a', 'Yes'], ['a', 'end']]);
        $this->assertSame([$message], $this->problemsOf($oneBranch));

        $oneUnlabeled = $this->makeProcess($nodes, [['start', 'd'], ['d', 'a', 'Yes'], ['d', 'end'], ['a', 'end']]);
        $this->assertSame([$message], $this->problemsOf($oneUnlabeled));

        $fine = $this->makeProcess($nodes, [['start', 'd'], ['d', 'a', 'Yes'], ['d', 'end', 'No'], ['a', 'end']]);
        $this->req('POST', "department-processes/{$fine}/publish", $this->admin)->assertOk();
    }

    public function test_a_task_and_an_approval_need_an_assignee_before_publishing(): void
    {
        $p = $this->makeProcess(
            ['start' => $this->n('start'), 'a' => $this->n('task', 'Collect'), 'b' => $this->n('approval', 'Sign off'), 'end' => $this->n('end')],
            [['start', 'a'], ['a', 'b'], ['b', 'end']]
        );

        $this->assertSame(['"Collect" needs an assignee before publishing.', '"Sign off" needs an assignee before publishing.'], $this->problemsOf($p));
    }

    public function test_a_loop_is_refused_and_so_is_an_island_nothing_reaches(): void
    {
        $loop = $this->makeProcess(
            ['start' => $this->n('start'), 'a' => $this->n('task', 'A', ['specific_user', $this->ann]), 'b' => $this->n('task', 'B', ['specific_user', $this->ann]), 'end' => $this->n('end')],
            [['start', 'a'], ['a', 'b'], ['b', 'a'], ['a', 'end']]
        );
        $loopMessage = 'The process contains a loop - steps must flow forward from Start to an End without looping back.';
        $this->assertSame([$loopMessage], $this->problemsOf($loop));

        $island = $this->makeProcess(
            [
                'start' => $this->n('start'), 'a' => $this->n('task', 'A', ['specific_user', $this->ann]), 'end' => $this->n('end'),
                'x' => $this->n('task', 'X', ['specific_user', $this->ann]), 'y' => $this->n('task', 'Y', ['specific_user', $this->ann]),
            ],
            [['start', 'a'], ['a', 'end'], ['x', 'y'], ['y', 'x']]
        );
        $this->assertSame(['"X" is not reachable from Start.', '"Y" is not reachable from Start.', $loopMessage], $this->problemsOf($island));
    }

    /** A Notify step used to belong here too; it names the person it tells since 15 Dec 2026 (`CharacterizationFixedOnPurposeTest`). */
    public function test_wait_and_reference_steps_publish_without_an_assignee_today(): void
    {
        $p = $this->makeProcess(
            [
                'start' => $this->n('start'), 'w' => $this->n('wait_delay', 'Wait', null, ['sla_value' => 2, 'sla_unit' => 'hours']),
                'sop' => $this->n('sop_reference', 'Read the SOP'), 'end' => $this->n('end'),
            ],
            [['start', 'w'], ['w', 'sop'], ['sop', 'end']]
        );

        $this->req('POST', "department-processes/{$p}/publish", $this->admin)->assertOk();
    }

    // ── publish: the version it writes ────────────────────────────────────────────────────────

    public function test_publish_writes_an_immutable_version_and_activates_the_process(): void
    {
        $p = $this->oneStepProcess();

        $response = $this->req('POST', "department-processes/{$p}/publish", $this->admin);

        $response->assertOk()->assertJsonPath('status', 1)->assertJsonPath('message', 'Process published as version 1')
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.current_version', 1);
        $version = DB::table('department_process_versions')->where('process_id', $p)->first();
        $this->assertSame($this->admin, (int) $version->published_by);
        $snapshot = json_decode($version->snapshot, true);
        $this->assertSame(['name', 'category', 'description', 'steps', 'edges'], array_keys($snapshot), 'the snapshot shape the engine and the new API read');
        $this->assertSame('Onboarding', $snapshot['name']);
        // `publish()` reads the steps with no ORDER BY, so their order in the snapshot is the database's (sqlite hands them back by the unique index, i.e. by node key): the engine must never rely on it.
        $keys = array_column($snapshot['steps'], 'node_key');
        sort($keys);
        $this->assertSame(['a', 'end', 'start'], $keys);
        $this->assertSame([['start', 'a'], ['a', 'end']], array_map(fn ($e) => [$e['source_node_key'], $e['target_node_key']], $snapshot['edges']));

        // a second publish is version 2 and the first stays exactly as it was
        $this->req('POST', "department-processes/{$p}/publish", $this->admin)->assertOk()->assertJsonPath('data.current_version', 2);
        $this->assertSame([1, 2], DB::table('department_process_versions')->where('process_id', $p)->orderBy('version_number')->pluck('version_number')->map(fn ($v) => (int) $v)->all());
        $this->assertSame($version->snapshot, DB::table('department_process_versions')->where('process_id', $p)->where('version_number', 1)->value('snapshot'));
    }

    public function test_another_organisations_process_is_not_found(): void
    {
        $theirs = $this->makeProcess(['start' => $this->n('start'), 'end' => $this->n('end')], [['start', 'end']], ['sub_institute_id' => $this->OTHER_T]);

        $this->req('POST', "department-processes/{$theirs}/publish", $this->admin)->assertNotFound()->assertJsonPath('message', 'Process not found');
        $this->req('GET', "department-processes/{$theirs}", $this->admin)->assertNotFound();
        $this->req('POST', "department-processes/{$theirs}/runs", $this->admin)->assertNotFound()->assertJsonPath('message', 'Process not found');
    }

    public function test_a_department_can_start_from_a_template_and_publish_it_without_changing_anything(): void
    {
        // The seeded graph gives every task and approval the department head; decisions fan out to the same next step as Yes / No; milestones come without an assignee.
        foreach (['onboarding', 'recruitment'] as $template) {   // performance_review has a Notify step: see CharacterizationFixedOnPurposeTest
            $created = $this->req('POST', 'department-processes', $this->admin, ['department_id' => $this->deptId, 'name' => $template, 'category' => $template, 'template_key' => $template]);
            $created->assertCreated()->assertJsonPath('data.status', 'draft');
            $this->assertNotEmpty($created->json('data.steps'));

            $this->req('POST', 'department-processes/' . $created->json('data.id') . '/publish', $this->admin)->assertOk()->assertJsonPath('data.status', 'active');
        }
    }

    // ── start ────────────────────────────────────────────────────────────────────────────────

    public function test_a_process_that_is_not_published_cannot_be_started(): void
    {
        $p = $this->oneStepProcess();

        $this->req('POST', "department-processes/{$p}/runs", $this->ann)->assertStatus(422)->assertJsonPath('message', 'Publish the process before starting a run.');
        $this->assertSame(0, DB::table('department_process_runs')->count());
    }

    public function test_start_pins_the_published_version_and_stops_at_the_first_human_step(): void
    {
        $p = $this->published($this->oneStepProcess());
        // The live graph is edited AFTER publishing; the run must follow the version it started from.
        DB::table('department_process_steps')->where('process_id', $p)->where('node_key', 'a')->update(['title' => 'Edited later']);

        $response = $this->req('POST', "department-processes/{$p}/runs", $this->ann, [
            'name' => 'Priya joins', 'subject_type' => 'candidate', 'subject_id' => 41, 'context' => ['candidate_name' => 'Priya'],
        ]);

        $response->assertCreated()->assertJsonPath('status', 1)->assertJsonPath('message', 'Process run started.');
        $run = $this->runRow((int) $response->json('data.id'));
        $this->assertSame('running', $run->status);
        $this->assertSame(1, (int) $run->process_version);
        $this->assertSame($this->deptId, (int) $run->department_id);
        $this->assertSame($this->T, (int) $run->sub_institute_id);
        $this->assertSame('Priya joins', $run->name);
        $this->assertSame('candidate', $run->subject_type);
        $this->assertSame(41, (int) $run->subject_id);
        $this->assertSame($this->ann, (int) $run->started_by);
        $this->assertSame($this->ann, (int) $run->created_by);
        $this->assertSame(['candidate_name' => 'Priya'], json_decode($run->context, true));
        $this->assertSame(['a'], json_decode($run->current_step_node_keys, true));
        $this->assertNull($run->completed_at);

        $this->assertSame(['start' => 'completed', 'a' => 'in_progress'], $this->states($run->id));
        $start = $this->runStep($run->id, 'start');
        $this->assertNotNull($start->completed_at);
        $this->assertNull($start->completed_by, 'a step the engine completes by itself has no person');
        $a = $this->runStep($run->id, 'a');
        $this->assertSame('Collect documents', $a->step_title_snapshot, 'the title of the version, not of the live draft');
        $this->assertSame('task', $a->step_type_snapshot);
        $this->assertSame($this->ann, (int) $a->assignee_user_id);
        $this->assertNotNull($a->started_at);
        $this->assertNull($a->completed_at);
        $this->assertSame(
            ['process.run.started', 'process.step.activated:start', 'process.step.completed:start', 'process.step.activated:a'],
            $this->timeline($run->id)
        );
    }

    public function test_a_run_name_defaults_to_the_process_name_and_the_body_is_validated(): void
    {
        $p = $this->published($this->oneStepProcess());

        $run = $this->startRun($p, $this->ann);
        $this->assertSame('Onboarding', $this->runRow($run)->name);
        $this->assertSame([], json_decode($this->runRow($run)->context, true));

        $this->req('POST', "department-processes/{$p}/runs", $this->ann, ['subject_id' => 'not a number'])
            ->assertStatus(422)->assertJsonPath('message', 'Validation failed')->assertJsonValidationErrorFor('subject_id', 'errors');
        $this->req('POST', "department-processes/{$p}/runs", $this->ann, ['context' => 'text'])->assertStatus(422);
        $this->req('POST', "department-processes/{$p}/runs", $this->ann, ['name' => str_repeat('x', 192)])->assertStatus(422);
    }

    public function test_a_task_step_raises_one_task_for_its_assignee_due_after_its_sla(): void
    {
        $p = $this->makeProcess(
            [
                'start' => $this->n('start'),
                'a' => $this->n('task', 'Prepare the desk', ['specific_user', $this->bob], ['sla_value' => 5, 'sla_unit' => 'days']),
                'end' => $this->n('end'),
            ],
            [['start', 'a'], ['a', 'end']],
            ['name' => 'Desk setup']
        );
        $run = $this->startRun($this->published($p), $this->admin);

        $tasks = $this->tasks();
        $this->assertCount(1, $tasks);
        $this->assertSame('Prepare the desk', $tasks[0]->task_title);
        $this->assertSame($this->bob, (int) $tasks[0]->task_allocated_to);
        $this->assertSame($this->admin, (int) $tasks[0]->task_allocated, 'the giver: whoever started the run');
        $this->assertSame('PENDING', $tasks[0]->status);
        $this->assertSame('Medium', $tasks[0]->task_type);
        $this->assertSame($this->T, (int) $tasks[0]->sub_institute_id);
        $this->assertSame('2026-12-13', $tasks[0]->task_date, 'now + 5 days');
        $step = $this->runStep($run, 'a');
        $this->assertSame((int) $tasks[0]->id, (int) $step->task_id, 'the step knows its task');
        $this->assertSame('2026-12-13 09:00:00', $step->due_at);
    }

    public function test_a_task_without_an_sla_is_due_in_three_days_and_in_hours_when_the_sla_says_hours(): void
    {
        $plain = $this->published($this->oneStepProcess());
        $this->startRun($plain, $this->ann);
        $this->assertSame('2026-12-11', $this->tasks()[0]->task_date, 'no SLA: three days');

        $hours = $this->makeProcess(
            ['start' => $this->n('start'), 'a' => $this->n('task', 'Quick', ['specific_user', $this->ann], ['sla_value' => 2, 'sla_unit' => 'hours']), 'end' => $this->n('end')],
            [['start', 'a'], ['a', 'end']]
        );
        $run = $this->startRun($this->published($hours), $this->ann);
        $this->assertSame('2026-12-08 11:00:00', $this->runStep($run, 'a')->due_at);
    }

    public function test_who_a_step_is_for_is_resolved_from_its_assignee_rule(): void
    {
        $p = $this->makeProcess(
            [
                'start' => $this->n('start'),
                'person' => $this->n('task', 'Named person', ['specific_user', $this->bob]),
                'head' => $this->n('task', 'The head', ['department_head']),
                'field' => $this->n('task', 'From the form', ['dynamic_field', 'candidate_id']),
                'role' => $this->n('task', 'Any HR', ['role', 'hr']),
                'end' => $this->n('end'),
            ],
            [['start', 'person'], ['start', 'head'], ['start', 'field'], ['start', 'role'], ['person', 'end'], ['head', 'end'], ['field', 'end'], ['role', 'end']]
        );
        $run = $this->startRun($this->published($p), $this->admin, ['context' => ['candidate_id' => $this->cat]]);

        $this->assertSame($this->bob, (int) $this->runStep($run, 'person')->assignee_user_id);
        $this->assertSame($this->head, (int) $this->runStep($run, 'head')->assignee_user_id, 'hrms_departments.head_user_id');
        $this->assertSame($this->cat, (int) $this->runStep($run, 'field')->assignee_user_id, 'the number held in the run context under that key');
        $this->assertNull($this->runStep($run, 'role')->assignee_user_id, 'a role waits for somebody to claim it');
        $this->assertSame('pending', $this->runStep($run, 'role')->status);
        $this->assertNull($this->runStep($run, 'role')->task_id, 'no person, no task');
        $this->assertSame('in_progress', $this->runStep($run, 'person')->status);
        $this->assertCount(3, $this->tasks(), 'a task for each step that has a person');
    }

    public function test_a_dynamic_field_that_is_missing_or_not_a_number_leaves_the_step_waiting_for_somebody(): void
    {
        $p = $this->makeProcess(
            ['start' => $this->n('start'), 'f' => $this->n('task', 'From the form', ['dynamic_field', 'candidate_id']), 'end' => $this->n('end')],
            [['start', 'f'], ['f', 'end']]
        );
        $p = $this->published($p);

        $this->assertNull($this->runStep($this->startRun($p, $this->admin), 'f')->assignee_user_id);
        $this->assertNull($this->runStep($this->startRun($p, $this->admin, ['context' => ['candidate_id' => 'Priya']]), 'f')->assignee_user_id);
    }

    public function test_notification_and_reference_steps_complete_by_themselves_and_the_chain_runs_on(): void
    {
        $p = $this->makeProcess(
            [
                'start' => $this->n('start'), 'n' => $this->n('notification', 'Tell everyone', ['specific_user', $this->hr]), 'sop' => $this->n('sop_reference', 'Read the SOP'),
                'a' => $this->n('task', 'Collect', ['specific_user', $this->ann]), 'end' => $this->n('end'),
            ],
            [['start', 'n'], ['n', 'sop'], ['sop', 'a'], ['a', 'end']]
        );

        $run = $this->startRun($this->published($p), $this->admin);

        $this->assertSame(['start' => 'completed', 'n' => 'completed', 'sop' => 'completed', 'a' => 'in_progress'], $this->states($run));
        $this->assertSame(['a'], json_decode($this->runRow($run)->current_step_node_keys, true));
    }

    public function test_a_wait_step_stays_open_with_a_due_time_and_nothing_after_it_starts(): void
    {
        $p = $this->makeProcess(
            [
                'start' => $this->n('start'), 'w' => $this->n('wait_delay', 'Cool off', null, ['sla_value' => 2, 'sla_unit' => 'hours']),
                'a' => $this->n('task', 'Collect', ['specific_user', $this->ann]), 'end' => $this->n('end'),
            ],
            [['start', 'w'], ['w', 'a'], ['a', 'end']]
        );

        $run = $this->startRun($this->published($p), $this->ann);

        $this->assertSame(['start' => 'completed', 'w' => 'in_progress'], $this->states($run));
        $this->assertSame('2026-12-08 11:00:00', $this->runStep($run, 'w')->due_at);
        $this->assertSame(['w'], json_decode($this->runRow($run)->current_step_node_keys, true));
        $this->assertSame([], $this->tasks());
    }

    public function test_an_unpublished_version_or_a_version_without_a_start_cannot_be_started(): void
    {
        $p = $this->published($this->oneStepProcess());

        DB::table('department_process_versions')->where('process_id', $p)->update(['snapshot' => json_encode(['steps' => [], 'edges' => []])]);
        $this->req('POST', "department-processes/{$p}/runs", $this->ann)->assertStatus(500)->assertJsonPath('message', 'This version has no Start step.');

        DB::table('department_process_versions')->where('process_id', $p)->delete();
        $this->req('POST', "department-processes/{$p}/runs", $this->ann)->assertStatus(500)->assertJsonPath('message', 'Published version could not be found.');
        $this->assertSame(0, DB::table('department_process_runs')->count());
    }

    // ── claim ────────────────────────────────────────────────────────────────────────────────

    // Started by Ann, who holds the role of nothing here: a person is refused a step for its role only after they can see the run, and the starter can (a person with no part in a run
    // finds it "not found": CharacterizationFixedOnPurposeTest). Before PB-35 the administrator started it and Ann, who had no part in it, was refused the role.
    private function roleRun(): int
    {
        $p = $this->makeProcess(
            ['start' => $this->n('start'), 'r' => $this->n('task', 'Review the contract', ['role', 'hr']), 'end' => $this->n('end')],
            [['start', 'r'], ['r', 'end']]
        );

        return $this->startRun($this->published($p), $this->ann);
    }

    public function test_only_somebody_who_holds_the_role_can_claim_a_role_step(): void
    {
        $run = $this->roleRun();

        $this->req('POST', "department-process-runs/{$run}/steps/r/claim", $this->ann)
            ->assertForbidden()->assertJsonPath('message', 'Your role does not match who this step is for.');
        $this->assertNull($this->runStep($run, 'r')->assignee_user_id);

        $this->req('POST', "department-process-runs/{$run}/steps/r/claim", $this->hr)->assertOk()->assertJsonPath('message', 'Step claimed.');
        $step = $this->runStep($run, 'r');
        $this->assertSame($this->hr, (int) $step->assignee_user_id);
        $this->assertSame('in_progress', $step->status);
        $this->assertNotNull($step->started_at);
        $this->assertNotNull($step->task_id, 'a task step raises its task when somebody takes it');
        $this->assertSame($this->hr, (int) DB::table('task')->where('id', $step->task_id)->value('task_allocated_to'));
        $this->assertContains('process.step.claimed:r', $this->timeline($run));
    }

    public function test_a_claimed_step_cannot_be_claimed_again_and_an_unknown_step_or_run_is_not_found(): void
    {
        $run = $this->roleRun();
        $this->req('POST', "department-process-runs/{$run}/steps/r/claim", $this->hr)->assertOk();

        $this->req('POST', "department-process-runs/{$run}/steps/r/claim", $this->hr)->assertStatus(422)->assertJsonPath('message', 'This step is already assigned.');
        $this->req('POST', "department-process-runs/{$run}/steps/nope/claim", $this->hr)->assertNotFound()->assertJsonPath('message', 'Step not found on this run');
        $this->req('POST', 'department-process-runs/9999/steps/r/claim', $this->hr)->assertNotFound()->assertJsonPath('message', 'Run not found');
    }

    public function test_a_step_of_another_organisations_run_is_not_found(): void
    {
        $run = $this->roleRun();
        $olive = $this->olive;

        $this->req('POST', "department-process-runs/{$run}/steps/r/claim", $olive)->assertNotFound()->assertJsonPath('message', 'Run not found');
        $this->complete($run, 'r', $olive)->assertNotFound();
        $this->req('POST', "department-process-runs/{$run}/cancel", $olive)->assertNotFound();
        $this->req('GET', "department-process-runs/{$run}", $olive)->assertNotFound();
    }

    // ── complete ─────────────────────────────────────────────────────────────────────────────

    public function test_completing_the_last_step_records_who_and_how_and_closes_the_run_at_the_end(): void
    {
        $p = $this->published($this->oneStepProcess());
        $run = $this->startRun($p, $this->admin);

        $this->complete($run, 'a', $this->ann, ['notes' => 'All four documents are in', 'outcome' => 'Done'])
            ->assertOk()->assertJsonPath('status', 1)->assertJsonPath('message', 'Step completed.')->assertJsonPath('data.status', 'completed');

        $step = $this->runStep($run, 'a');
        $this->assertSame('completed', $step->status);
        $this->assertSame($this->ann, (int) $step->completed_by);
        $this->assertNotNull($step->completed_at);
        $this->assertSame('Done', $step->outcome, 'recorded even though a single way forward never needs it');
        $this->assertSame('All four documents are in', $step->notes);
        $this->assertSame(['start' => 'completed', 'a' => 'completed', 'end' => 'completed'], $this->states($run));
        $row = $this->runRow($run);
        $this->assertSame('completed', $row->status);
        $this->assertNotNull($row->completed_at);
        $this->assertSame([], json_decode($row->current_step_node_keys, true));
        $this->assertSame(
            [
                'process.run.started', 'process.step.activated:start', 'process.step.completed:start', 'process.step.activated:a',
                'process.step.completed:a', 'process.step.activated:end', 'process.step.completed:end', 'process.run.completed',
            ],
            $this->timeline($run)
        );
    }

    public function test_every_transition_is_also_written_to_the_event_store(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->admin);
        $this->complete($run, 'a', $this->ann)->assertOk();

        // the process's own lines (completing the step now also finishes its task, which writes a task event of its own: that is in the engine tests)
        $rows = DB::table('g2g_event')->where('entity_type', 'department_process_run')->orderBy('id')->get(['type', 'entity_type', 'entity_id', 'actor_id', 'payload']);
        $this->assertSame(
            ['process.run.started', 'process.step.activated', 'process.step.completed', 'process.step.activated', 'process.step.completed', 'process.step.activated', 'process.step.completed', 'process.run.completed'],
            $rows->pluck('type')->all()
        );
        $this->assertSame(['department_process_run'], $rows->pluck('entity_type')->unique()->values()->all());
        $this->assertSame([$run], $rows->pluck('entity_id')->map(fn ($v) => (int) $v)->unique()->values()->all());
        $this->assertSame($this->admin, (int) $rows[0]->actor_id, 'the starter');
        $this->assertSame($this->ann, (int) $rows[4]->actor_id, 'the person who completed the step');
        $this->assertPayloadHas(['step_node_key' => 'a', 'outcome' => null], json_decode($rows[4]->payload, true), 'what the line said before the facts were added is still there');
    }

    // Dan gave the work and can see the run, but the step is Ann's. (Bob, who has no part in the run, now finds it "not found", and the administrator may complete it only with a
    // reason: both in CharacterizationFixedOnPurposeTest.)
    public function test_a_step_assigned_to_somebody_else_cannot_be_completed_by_another_person(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->dan);

        $this->complete($run, 'a', $this->dan)->assertForbidden()->assertJsonPath('message', 'This step is assigned to somebody else.');
        $this->assertSame('in_progress', $this->runStep($run, 'a')->status);
    }

    public function test_a_step_that_is_not_awaiting_action_or_a_run_that_is_over_cannot_be_completed(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->admin);

        $this->complete($run, 'end', $this->ann)->assertStatus(422)->assertJsonPath('message', 'Step is not awaiting action');   // not reached yet: no row
        $this->complete($run, 'start', $this->ann)->assertStatus(422)->assertJsonPath('message', 'Step is not awaiting action');   // already completed
        $this->complete($run, 'a', $this->ann)->assertOk();
        $this->complete($run, 'a', $this->ann)->assertStatus(422)->assertJsonPath('message', 'This run is no longer active.');
    }

    public function test_completing_an_unassigned_role_step_takes_it_for_the_caller_in_the_same_action(): void
    {
        $run = $this->roleRun();

        $this->complete($run, 'r', $this->ann)->assertForbidden()->assertJsonPath('message', 'Your role does not match who this step is for.');
        $this->complete($run, 'r', $this->hr)->assertOk();

        $step = $this->runStep($run, 'r');
        $this->assertSame($this->hr, (int) $step->assignee_user_id);
        $this->assertSame($this->hr, (int) $step->completed_by);
        $this->assertSame('completed', $this->runRow($run)->status);
    }

    private function decisionRun(): int
    {
        $p = $this->makeProcess(
            [
                'start' => $this->n('start'), 'd' => $this->n('decision', 'Offer the job?', ['specific_user', $this->ann]),
                'yes' => $this->n('task', 'Send the offer', ['specific_user', $this->bob]), 'no' => $this->n('task', 'Send the regret', ['specific_user', $this->cat]), 'end' => $this->n('end'),
            ],
            [['start', 'd'], ['d', 'yes', 'Yes'], ['d', 'no', 'No'], ['yes', 'end'], ['no', 'end']]
        );

        return $this->startRun($this->published($p), $this->admin);
    }

    public function test_a_decision_must_say_which_branch_and_only_that_branch_starts(): void
    {
        $run = $this->decisionRun();

        $this->complete($run, 'd', $this->ann)->assertStatus(422)->assertJsonPath('message', 'Choose which branch this step takes.')->assertJsonPath('errors', ['Yes', 'No']);
        $this->complete($run, 'd', $this->ann, ['outcome' => 'Maybe'])->assertStatus(422)->assertJsonPath('errors', ['Yes', 'No']);
        $this->assertSame('in_progress', $this->runStep($run, 'd')->status, 'a refused completion writes nothing');

        $this->complete($run, 'd', $this->ann, ['outcome' => 'No'])->assertOk();

        $this->assertSame(['start' => 'completed', 'd' => 'completed', 'no' => 'in_progress'], $this->states($run), 'the branch not taken is never reached');
        $this->assertSame('No', $this->runStep($run, 'd')->outcome);
        $this->assertSame(['no'], json_decode($this->runRow($run)->current_step_node_keys, true));
        $this->assertSame($this->cat, (int) $this->runStep($run, 'no')->assignee_user_id);
    }

    public function test_a_run_that_has_gone_two_steps_forward_lists_only_the_open_steps_as_current(): void
    {
        $p = $this->makeProcess(
            [
                'start' => $this->n('start'), 'a' => $this->n('task', 'A', ['specific_user', $this->ann]), 'b' => $this->n('task', 'B', ['specific_user', $this->bob]),
                'c' => $this->n('task', 'C', ['specific_user', $this->cat]), 'end' => $this->n('end'),
            ],
            [['start', 'a'], ['a', 'b'], ['b', 'c'], ['c', 'end']]
        );
        $run = $this->startRun($this->published($p), $this->admin);
        $this->assertSame(['a'], json_decode($this->runRow($run)->current_step_node_keys, true));

        $this->complete($run, 'a', $this->ann)->assertOk();
        $this->assertSame(['b'], json_decode($this->runRow($run)->current_step_node_keys, true));

        $this->complete($run, 'b', $this->bob)->assertOk();
        $this->assertSame(['c'], json_decode($this->runRow($run)->current_step_node_keys, true));
        $this->assertSame(['start' => 'completed', 'a' => 'completed', 'b' => 'completed', 'c' => 'in_progress'], $this->states($run));
    }

    // ── skip ─────────────────────────────────────────────────────────────────────────────────

    private function optionalRun(string $type = 'task'): int
    {
        $p = $this->makeProcess(
            ['start' => $this->n('start'), 'o' => $this->n($type, 'Optional step', ['specific_user', $this->ann], ['is_required' => 0]), 'end' => $this->n('end')],
            [['start', 'o'], ['o', 'end']]
        );

        return $this->startRun($this->published($p), $this->admin);
    }

    public function test_a_required_step_cannot_be_skipped(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->admin);

        $this->req('POST', "department-process-runs/{$run}/steps/a/skip", $this->ann)->assertStatus(422)->assertJsonPath('message', 'This step is required and cannot be skipped.');
        $this->assertSame('in_progress', $this->runStep($run, 'a')->status);
    }

    public function test_an_optional_step_can_be_skipped_and_the_run_moves_on(): void
    {
        $run = $this->optionalRun();

        $this->req('POST', "department-process-runs/{$run}/steps/o/skip", $this->ann)->assertOk()->assertJsonPath('message', 'Step skipped.');

        $step = $this->runStep($run, 'o');
        $this->assertSame('skipped', $step->status);
        $this->assertSame($this->ann, (int) $step->completed_by, 'whoever pressed Skip (before PB-35 anybody with a token could, Bob included: CharacterizationFixedOnPurposeTest)');
        $this->assertNotNull($step->completed_at);
        $this->assertSame('completed', $this->runRow($run)->status);
        $this->assertContains('process.step.skipped:o', $this->timeline($run));
    }

    public function test_a_decision_or_an_approval_cannot_be_skipped_even_when_optional(): void
    {
        $run = $this->optionalRun('approval');

        $this->req('POST', "department-process-runs/{$run}/steps/o/skip", $this->ann)->assertStatus(422)->assertJsonPath('message', 'A decision or approval step cannot be skipped.');
    }

    public function test_a_step_that_is_not_awaiting_action_cannot_be_skipped(): void
    {
        $run = $this->optionalRun();

        $this->req('POST', "department-process-runs/{$run}/steps/start/skip", $this->ann)->assertStatus(422)->assertJsonPath('message', 'Step is not awaiting action');
        $this->req('POST', "department-process-runs/{$run}/steps/nope/skip", $this->ann)->assertStatus(422)->assertJsonPath('message', 'Step is not awaiting action');
    }

    // ── cancel ───────────────────────────────────────────────────────────────────────────────

    public function test_a_running_process_can_be_cancelled_once(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->admin);

        // by the person who started it (before PB-35 anybody with a token could, Ann included: CharacterizationFixedOnPurposeTest)
        $this->req('POST', "department-process-runs/{$run}/cancel", $this->admin)->assertOk()->assertJsonPath('message', 'Run cancelled.')->assertJsonPath('data.status', 'cancelled');

        $row = $this->runRow($run);
        $this->assertSame('cancelled', $row->status);
        $this->assertNotNull($row->completed_at);
        $this->assertSame($this->admin, (int) $row->updated_by);
        $this->assertContains('process.run.cancelled', $this->timeline($run));

        $this->req('POST', "department-process-runs/{$run}/cancel", $this->admin)->assertStatus(422)->assertJsonPath('message', 'Only a running process can be cancelled.');
        $this->complete($run, 'a', $this->ann)->assertStatus(422)->assertJsonPath('message', 'This run is no longer active.');
    }

    // ── the clock: wait steps and "due soon" ────────────────────────────────────────────────────

    private function scan(): string
    {
        Artisan::call('process-runs:scan-due');

        return Artisan::output();
    }

    public function test_a_wait_step_is_completed_by_the_scan_once_its_time_has_come_and_the_run_moves_on(): void
    {
        $p = $this->makeProcess(
            [
                'start' => $this->n('start'), 'w' => $this->n('wait_delay', 'Cool off', null, ['sla_value' => 2, 'sla_unit' => 'hours']),
                'a' => $this->n('task', 'Collect', ['specific_user', $this->ann]), 'end' => $this->n('end'),
            ],
            [['start', 'w'], ['w', 'a'], ['a', 'end']]
        );
        $run = $this->startRun($this->published($p), $this->admin);

        $this->assertStringContainsString('Scanned: 0 elapsed wait step(s) found, 0 completed.', $this->scan());
        $this->assertSame('in_progress', $this->runStep($run, 'w')->status, 'two hours have not passed');

        Carbon::setTestNow('2026-12-08 11:30:00');
        $this->assertStringContainsString('Scanned: 1 elapsed wait step(s) found, 1 completed.', $this->scan());

        $w = $this->runStep($run, 'w');
        $this->assertSame('completed', $w->status);
        $this->assertNull($w->completed_by, 'time is nobody\'s action');
        $this->assertSame('in_progress', $this->runStep($run, 'a')->status);
        $this->assertSame($this->ann, (int) $this->tasks()[0]->task_allocated_to);
        $this->assertSame($this->admin, (int) $this->tasks()[0]->task_allocated, 'a task the clock raises is given by whoever started the run');
        $this->assertContains('process.step.completed:w', $this->timeline($run));
        $waited = DB::table('department_process_run_events')->where('run_id', $run)->where('event_type', 'process.step.completed')->get()
            ->map(fn ($e) => json_decode($e->payload, true))->firstWhere('step_node_key', 'w');
        $this->assertPayloadHas(['step_node_key' => 'w', 'reason' => 'sla_elapsed'], $waited);

        $this->assertStringContainsString('Scanned: 0 elapsed wait step(s) found, 0 completed.', $this->scan());   // nothing is done twice
    }

    public function test_a_step_closing_in_on_its_due_time_is_flagged_once(): void
    {
        $p = $this->makeProcess(
            ['start' => $this->n('start'), 'a' => $this->n('task', 'Quick one', ['specific_user', $this->ann], ['sla_value' => 5, 'sla_unit' => 'hours']), 'end' => $this->n('end')],
            [['start', 'a'], ['a', 'end']]
        );
        $run = $this->startRun($this->published($p), $this->admin);

        $this->assertStringContainsString('1 step(s) flagged due soon.', $this->scan());
        $this->assertStringContainsString('0 step(s) flagged due soon.', $this->scan());

        $this->assertSame(1, DB::table('department_process_run_events')->where('run_id', $run)->where('event_type', 'process.step.due_soon')->count());
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'process.step.due_soon')->count());
    }

    // ── reading ─────────────────────────────────────────────────────────────────────────────

    public function test_the_run_screen_reads_the_run_its_steps_its_events_and_the_pinned_definition(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->admin);
        $this->complete($run, 'a', $this->ann)->assertOk();

        // read by Ann, whose step it was (before PB-35 Bob, who had no part in the run, could read it too: CharacterizationFixedOnPurposeTest)
        $response = $this->req('GET', "department-process-runs/{$run}", $this->ann)->assertOk()->assertJsonPath('status', 1);

        $this->assertSame($run, (int) $response->json('data.id'));
        $this->assertSame(['start', 'a', 'end'], array_column($response->json('data.steps'), 'step_node_key'));
        $this->assertSame('Ann Assignee', $response->json('data.steps.1.assignee_name'));
        $this->assertSame('process.run.completed', $response->json('data.events.0.event_type'), 'newest first');
        $definition = array_column($response->json('data.definition.steps'), 'node_key');
        sort($definition);
        $this->assertSame(['a', 'end', 'start'], $definition, 'the whole pinned definition, not only the steps reached');
        $this->assertCount(2, $response->json('data.definition.edges'));
    }

    public function test_the_run_list_needs_a_process_or_a_department_and_filters_by_status(): void
    {
        $p = $this->published($this->oneStepProcess());
        $one = $this->startRun($p, $this->admin);
        $two = $this->startRun($p, $this->admin);
        $this->req('POST', "department-process-runs/{$two}/cancel", $this->admin)->assertOk();

        $this->req('GET', 'department-process-runs', $this->ann)->assertStatus(422)->assertJsonPath('message', 'process_id or department_id is required');
        $this->assertSame([$two, $one], array_map('intval', array_column($this->req('GET', "department-process-runs?process_id={$p}", $this->ann)->json('data'), 'id')), 'newest first');
        $this->assertSame([$one], array_map('intval', array_column($this->req('GET', "department-process-runs?department_id={$this->deptId}&status=running", $this->ann)->json('data'), 'id')));
        $this->assertSame('Onboarding', $this->req('GET', "department-process-runs?process_id={$p}", $this->ann)->json('data.0.process_name'));
        $this->assertSame([], $this->req('GET', "department-process-runs?process_id={$p}", $this->olive)->json('data'), 'another organisation sees none of them');
    }

    public function test_the_runs_route_under_a_process_answers_422_because_it_ignores_the_id_in_its_own_path(): void
    {
        // Pinned as it is (finding PB-14): the route hands the id to a method that reads `process_id` from the query string.
        $p = $this->published($this->oneStepProcess());

        $this->req('GET', "department-processes/{$p}/runs", $this->admin)->assertStatus(422)->assertJsonPath('message', 'process_id or department_id is required');
    }

    // ── the definition side that the validator extraction touches ───────────────────────────────

    public function test_a_process_is_created_read_edited_duplicated_and_deleted_for_a_department_of_the_organisation(): void
    {
        $created = $this->req('POST', 'department-processes', $this->admin, ['department_id' => $this->deptId, 'name' => '  Exit interview  ', 'code' => 'EXIT', 'category' => 'offboarding'])
            ->assertCreated()->assertJsonPath('message', 'Process created successfully')->assertJsonPath('data.name', 'Exit interview')->assertJsonPath('data.status', 'draft');
        $id = (int) $created->json('data.id');
        $this->assertSame($this->deptId, (int) $created->json('data.department_id'));
        $this->assertSame(0, (int) $created->json('data.current_version'));

        $this->req('POST', 'department-processes', $this->admin, ['department_id' => 9999, 'name' => 'X'])->assertNotFound()->assertJsonPath('message', 'Department not found');
        $this->req('POST', 'department-processes', $this->admin, ['department_id' => $this->deptId])->assertStatus(422)->assertJsonPath('message', 'Validation failed');

        $this->req('PUT', "department-processes/{$id}", $this->admin, ['name' => 'Exit chat'])->assertOk()->assertJsonPath('data.name', 'Exit chat');
        $this->assertSame($this->admin, (int) DB::table('department_processes')->where('id', $id)->value('updated_by'));
        $this->req('PUT', "department-processes/{$id}", $this->admin, [])->assertOk()->assertJsonPath('message', 'Nothing to update');

        $copy = $this->req('POST', "department-processes/{$id}/duplicate", $this->admin)->assertCreated()->assertJsonPath('data.name', 'Exit chat (Copy)')->assertJsonPath('data.status', 'draft');
        $this->assertSame($this->deptId, (int) $copy->json('data.department_id'));

        // read as the administrator (before PB-35 any token could list them, Ann's included: CharacterizationFixedOnPurposeTest)
        $list = $this->req('GET', "department-processes?department_id={$this->deptId}", $this->admin)->assertOk();
        $this->assertCount(2, $list->json('data'));
        $this->req('GET', 'department-processes', $this->admin)->assertStatus(422)->assertJsonPath('message', 'department_id is required');

        $this->req('DELETE', "department-processes/{$id}", $this->admin)->assertOk()->assertJsonPath('message', 'Process deleted successfully');
        $this->req('GET', "department-processes/{$id}", $this->admin)->assertNotFound();
        $this->assertNotNull(DB::table('department_processes')->where('id', $id)->value('deleted_at'), 'soft-deleted, never removed');
    }

    public function test_the_canvas_save_replaces_the_whole_graph_and_the_history_and_restore_work_on_it(): void
    {
        $p = $this->published($this->oneStepProcess());

        $this->req('PUT', "department-processes/{$p}/canvas", $this->admin, [
            'steps' => [
                ['node_key' => 'start', 'step_type' => 'start', 'title' => 'Start'],
                ['node_key' => 'z', 'step_type' => 'task', 'title' => 'Only step', 'assignee_type' => 'specific_user', 'assignee_value' => (string) $this->bob],
                ['node_key' => 'end', 'step_type' => 'end', 'title' => 'End'],
            ],
            'edges' => [['source_node_key' => 'start', 'target_node_key' => 'z'], ['source_node_key' => 'z', 'target_node_key' => 'end']],
        ])->assertOk()->assertJsonPath('message', 'Canvas saved');
        $this->assertSame(['start', 'z', 'end'], DB::table('department_process_steps')->where('process_id', $p)->orderBy('id')->pluck('node_key')->all());

        $this->req('PUT', "department-processes/{$p}/canvas", $this->admin, ['steps' => [['node_key' => 'x', 'step_type' => 'nonsense', 'title' => 'T']], 'edges' => []])
            ->assertStatus(422)->assertJsonPath('message', 'Validation failed');

        $this->req('POST', "department-processes/{$p}/publish", $this->admin)->assertOk()->assertJsonPath('data.current_version', 2);
        $history = $this->req('GET', "department-processes/{$p}/history", $this->admin)->assertOk();
        $this->assertSame([2, 1], array_map('intval', array_column($history->json('data'), 'version_number')));

        $this->req('POST', "department-processes/{$p}/history/1/restore", $this->admin)->assertOk()->assertJsonPath('data.status', 'draft');
        $restored = DB::table('department_process_steps')->where('process_id', $p)->pluck('node_key')->all();
        sort($restored);
        $this->assertSame(['a', 'end', 'start'], $restored);
        $this->req('POST', "department-processes/{$p}/history/9/restore", $this->admin)->assertNotFound()->assertJsonPath('message', 'Version not found');
        $this->req('POST', "department-processes/{$p}/runs", $this->ann)->assertStatus(422)->assertJsonPath('message', 'Publish the process before starting a run.');
    }

    public function test_every_old_route_asks_for_a_valid_token(): void
    {
        $p = $this->published($this->oneStepProcess());
        $run = $this->startRun($p, $this->admin);

        foreach ([
            ['GET', "department-processes?department_id={$this->deptId}"], ['POST', 'department-processes'], ['GET', "department-processes/{$p}"], ['POST', "department-processes/{$p}/publish"],
            ['POST', "department-processes/{$p}/runs"], ['GET', "department-process-runs/{$run}"], ['POST', "department-process-runs/{$run}/cancel"],
            ['POST', "department-process-runs/{$run}/steps/a/complete"], ['POST', "department-process-runs/{$run}/steps/a/claim"], ['POST', "department-process-runs/{$run}/steps/a/skip"],
        ] as [$method, $uri]) {
            $this->flushHeaders();   // withHeaders() keeps the last token on the test case: start each pair from nobody
            $this->json($method, '/api/' . $uri)->assertStatus(401)->assertJsonPath('message', 'Token not provided');
            $this->withHeaders(['Authorization' => 'Bearer not-a-real-token'])->json($method, '/api/' . $uri)->assertStatus(401)->assertJsonPath('message', 'Invalid token');
        }
    }
}
