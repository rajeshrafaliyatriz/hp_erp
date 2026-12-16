<?php

namespace Tests\Feature\ProcessBuilder;

use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsProcessApiWorld;
use Tests\TestCase;

/**
 * Starting a process and working a run through the real routes and tokens (B5, CONTRACT.md sections 4 to 6). The engine is a fake that records what it was asked (track A's is
 * a skeleton): these tests prove WHO may ask it WHAT, what it is told, and what the person is shown; whether the engine then does the right thing is track A's to prove.
 *
 * The people: `ann`, `bob`, `cat`, `dan` are ordinary employees with a token and NO right on any Process builder row (they do the work); `boss` is an administrator.
 */
class ApiRunTest extends TestCase
{
    use BuildsProcessApiWorld;

    private array $boss;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProcessApiWorld();
        $this->boss = $this->makeAdmin();
    }

    protected function tearDown(): void
    {
        $this->tearDownProcessApiWorld();
        parent::tearDown();
    }

    /** An employee of the organisation, by user id: a token and nothing else. @return array{h: array<string, string>} */
    private function as_(int $user): array
    {
        return ['h' => $this->as($user)];
    }

    /**
     * A published process Start -> A (ann) -> B (bob) -> C (cat) -> End, written straight into the tables, with node keys `n-a`, `n-b`, `n-c`.
     *
     * @param  array<string, mixed>  $over  columns of the process
     * @param  array<string, int|null>  $who  a|b|c => user id
     * @return array{id: int, a: string, b: string, c: string, start: string, end: string}
     */
    private function linear(array $over = [], array $who = []): array
    {
        $who += ['a' => $this->ann, 'b' => $this->bob, 'c' => $this->cat];
        $id = $this->makeProcess($over, null, false);
        $rows = [['start', 'start', 'Start', null], ['a', 'task', 'Step A', $who['a']], ['b', 'task', 'Step B', $who['b']], ['c', 'task', 'Step C', $who['c']], ['end', 'end', 'Done', null]];
        foreach ($rows as $i => [$k, $type, $title, $user]) {
            DB::table('department_process_steps')->insert([
                'process_id' => $id, 'sub_institute_id' => $over['sub_institute_id'] ?? $this->T, 'node_key' => "n-{$k}", 'step_type' => $type, 'title' => $title,
                'assignee_type' => $user === null ? null : 'specific_user', 'assignee_value' => $user === null ? null : (string) $user,
                'is_required' => 1, 'position_x' => 0, 'position_y' => $i * 120, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($i > 0) {
                DB::table('department_process_edges')->insert([
                    'process_id' => $id, 'sub_institute_id' => $over['sub_institute_id'] ?? $this->T, 'source_node_key' => 'n-' . $rows[$i - 1][0], 'target_node_key' => "n-{$k}",
                    'order' => $i, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        $this->makePublished($id);

        return ['id' => $id, 'a' => 'n-a', 'b' => 'n-b', 'c' => 'n-c', 'start' => 'n-start', 'end' => 'n-end'];
    }

    // ─── what can be started ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_employee_with_no_right_at_all_is_offered_the_published_processes_anybody_may_start(): void
    {
        $everyone = $this->linear(['name' => 'Anybody may start', 'start_policy' => 'everyone'])['id'];
        $this->linear(['name' => 'Builders only', 'start_policy' => 'builders']);
        $this->makeProcess(['name' => 'Only a draft', 'start_policy' => 'everyone']);
        $archived = $this->linear(['name' => 'Archived one', 'start_policy' => 'everyone'])['id'];
        DB::table('department_processes')->where('id', $archived)->update(['status' => 'archived']);
        $this->linear(['name' => 'Another organisation', 'start_policy' => 'everyone', 'sub_institute_id' => $this->OTHER_T]);
        $this->linear(['name' => 'Deleted', 'start_policy' => 'everyone', 'deleted_at' => now()]);

        $ann = $this->callApi('GET', '/startable', $this->as_($this->ann))->assertOk();

        $this->assertSame(['Anybody may start'], array_column($ann->json('data.rows'), 'name'));
        $this->assertSame(['id', 'name', 'description', 'scope_type', 'module_key', 'module_label', 'department_id', 'department_name', 'group_key', 'group_label', 'current_version', 'step_count'], array_keys($ann->json('data.rows.0')));
        $this->assertSame(3, $ann->json('data.rows.0.step_count'));
        $this->assertEqualsCanonicalizing(['Anybody may start', 'Builders only'], array_column($this->callApi('GET', '/startable', $this->boss)->json('data.rows'), 'name'), 'an administrator may start the builders-only one too');
        $this->assertSame($everyone, $ann->json('data.rows.0.id'));
    }

    public function test_the_people_who_build_a_process_are_offered_the_builders_only_ones_of_their_own_place(): void
    {
        $dept = $this->makeDepartment('Ops', $this->cat);
        $this->linear(['name' => 'Org builders', 'scope_type' => 'organization']);
        $this->linear(['name' => 'HR builders', 'scope_type' => 'module', 'module_key' => 'hrit-solutions', 'module_label' => 'HRIT Management']);
        $this->linear(['name' => 'LMS builders', 'scope_type' => 'module', 'module_key' => 'lms', 'module_label' => 'LMS']);
        $this->linear(['name' => 'Ops builders', 'scope_type' => 'department', 'department_id' => $dept]);
        $hr = $this->makePerson('Hari', 'hr_manager', [self::HRMS => ['view', 'add']]);
        $viewer = $this->makePerson('Vera', 'employee', [self::HRMS => ['view']]);

        $names = fn (array $as) => array_column($this->callApi('GET', '/startable', $as)->json('data.rows'), 'name');

        $this->assertSame(['HR builders'], $names($hr), 'Add on the HR module row: the HR module\'s builders-only processes, not LMS\'s and not the organisation\'s');
        $this->assertSame([], $names($viewer), 'View is not building');
        $this->assertSame(['Ops builders'], $names($this->as_($this->cat)), 'the head of the department builds in it');
        $this->assertSame([], $names($this->as_($this->bob)));
    }

    // ─── starting ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_employee_starts_a_process_anybody_may_start_and_the_engine_is_told_who_and_what(): void
    {
        $p = $this->linear(['name' => 'Leave exception', 'start_policy' => 'everyone']);

        $r = $this->callApi('POST', "/processes/{$p['id']}/runs", $this->as_($this->ann), [
            'subject_type' => 'employee', 'subject_id' => $this->bob, 'subject_label' => 'Bob Colleague', 'name' => 'Bob\'s leave', 'context' => ['approver' => $this->cat, 'urgent' => true, 'note' => 'x'],
            'syear' => '2025', 'idempotency_key' => 'click-1',
        ])->assertCreated();

        $this->assertSame('Process started.', $r->json('message'));
        $this->assertSame(['Leave exception', 'running', 'Bob Colleague', 'employee', $this->ann], [$r->json('data.process_name'), $r->json('data.status'), $r->json('data.subject_label'), $r->json('data.subject_type'), $r->json('data.started_by')]);

        $call = $this->engine->last('start');
        $this->assertSame($p['id'], $call['process']);
        $this->assertSame([$this->ann, $this->T, false, false, false], [$call['by']->userId, $call['by']->tenantId, $call['by']->isAdmin, $call['by']->isDepartmentHead, $call['by']->canEdit]);
        $this->assertSame('2025', $call['syear'], 'the validated school year is handed over');
        $this->assertSame(['employee', $this->bob, 'Bob Colleague', 'Bob\'s leave', ['approver' => $this->cat, 'urgent' => true, 'note' => 'x']],
            [$call['input']['subject_type'], $call['input']['subject_id'], $call['input']['subject_label'], $call['input']['name'], $call['input']['context']]);
    }

    public function test_a_builders_only_process_refuses_an_employee_and_an_unpublished_or_archived_one_refuses_everybody(): void
    {
        $builders = $this->linear(['start_policy' => 'builders'])['id'];
        $draft = $this->makeProcess(['start_policy' => 'everyone']);
        $archived = $this->linear(['start_policy' => 'everyone'])['id'];
        DB::table('department_processes')->where('id', $archived)->update(['status' => 'archived']);

        $this->callApi('POST', "/processes/{$builders}/runs", $this->as_($this->ann))->assertForbidden()->assertJsonPath('message', 'Only the people who build processes can start this one.');
        $this->callApi('POST', "/processes/{$draft}/runs", $this->boss)->assertStatus(422)->assertJsonPath('message', 'Publish the process before starting a run.');
        $this->callApi('POST', "/processes/{$archived}/runs", $this->boss)->assertStatus(422)->assertJsonPath('message', 'This process is archived, so it cannot be started.');
        $this->callApi('POST', "/processes/{$builders}/runs", $this->boss)->assertCreated();
        $this->assertSame(1, DB::table('department_process_runs')->count(), 'only the one that was allowed');
    }

    public function test_an_administrator_and_the_head_of_the_department_are_told_to_the_engine_as_such(): void
    {
        $dept = $this->makeDepartment('Ops', $this->cat);
        $p = $this->linear(['scope_type' => 'department', 'department_id' => $dept, 'start_policy' => 'builders']);

        $this->callApi('POST', "/processes/{$p['id']}/runs", $this->as_($this->cat))->assertCreated();
        $head = $this->engine->last('start')['by'];
        $this->assertSame([true, false], [$head->isDepartmentHead, $head->isAdmin]);

        $this->callApi('POST', "/processes/{$p['id']}/runs", $this->boss)->assertCreated();
        $admin = $this->engine->last('start')['by'];
        $this->assertSame([false, true, true], [$admin->isDepartmentHead, $admin->isAdmin, $admin->canEdit]);
    }

    public function test_starting_is_idempotent_per_key_and_the_key_belongs_to_the_person_and_the_process(): void
    {
        $p = $this->linear(['start_policy' => 'everyone']);
        $q = $this->linear(['start_policy' => 'everyone']);
        $go = fn (int $process, int $user, string $key) => $this->callApi('POST', "/processes/{$process}/runs", $this->as_($user), ['idempotency_key' => $key]);

        $first = $go($p['id'], $this->ann, 'click-1')->assertCreated();
        $again = $go($p['id'], $this->ann, 'click-1')->assertOk();

        $this->assertSame($first->json('data.id'), $again->json('data.id'), 'a second click is the same run');
        $this->assertSame('This run was already started.', $again->json('message'));
        $this->assertSame(1, DB::table('department_process_runs')->where('process_id', $p['id'])->count());

        $other = $go($p['id'], $this->bob, 'click-1')->assertCreated();
        $this->assertNotSame($first->json('data.id'), $other->json('data.id'), 'somebody else\'s click with the same words is their own run, never a view of the first person\'s');
        $elsewhere = $go($q['id'], $this->ann, 'click-1')->assertCreated();
        $this->assertNotSame($first->json('data.id'), $elsewhere->json('data.id'), 'and so is the same person\'s click on another process');

        $stored = DB::table('department_process_runs')->where('id', $first->json('data.id'))->value('start_key');
        $this->assertNotSame('click-1', $stored, 'the key that is stored is not the raw one');
        $this->assertLessThanOrEqual(100, strlen($stored));

        $header = $this->withHeaders($this->as_($this->ann)['h'] + ['Idempotency-Key' => 'from-a-header'])->postJson(self::BASE . "/processes/{$p['id']}/runs");
        $header->assertCreated();
        $this->withHeaders($this->as_($this->ann)['h'] + ['Idempotency-Key' => 'from-a-header'])->postJson(self::BASE . "/processes/{$p['id']}/runs")->assertOk()->assertJsonPath('data.id', $header->json('data.id'));

        $this->flushHeaders();   // withHeaders() sticks to the test: the next calls must not carry the key above
        $noKey = [$go($p['id'], $this->ann, '')->json('data.id'), $this->callApi('POST', "/processes/{$p['id']}/runs", $this->as_($this->ann))->json('data.id')];
        $this->assertNotSame($noKey[0], $noKey[1], 'with no key every click is a run: the key is how a person says "the same one"');
    }

    public function test_what_a_run_is_started_with_is_checked(): void
    {
        $p = $this->linear(['start_policy' => 'everyone'])['id'];
        $start = fn (array $body) => $this->callApi('POST', "/processes/{$p}/runs", $this->as_($this->ann), $body);

        $start(['subject_type' => 'wizard'])->assertStatus(422)->assertJsonPath('message', 'Choose what this is about from the list.');
        $start(['subject_label' => str_repeat('x', 192)])->assertStatus(422);
        $start(['name' => str_repeat('x', 192)])->assertStatus(422);
        $start(['context' => 'text'])->assertStatus(422);
        $start(['context' => ['Bad Key' => 1]])->assertStatus(422);
        $start(['context' => ['nested' => ['a' => 1]]])->assertStatus(422);
        $start(['context' => array_fill_keys(array_map(fn ($i) => "k{$i}", range(1, 21)), 1)])->assertStatus(422);
        $start(['syear' => '25'])->assertStatus(422)->assertJsonPath('message', 'The school year looks wrong. Use a year such as 2025.');
        $start(['syear' => '2031'])->assertStatus(422)->assertJsonPath('message', 'This organisation has no school year 2031.');
        $this->assertSame(0, DB::table('department_process_runs')->count(), 'nothing was started by any refused call');

        $start(['syear' => '2025', 'subject_type' => 'ticket', 'subject_id' => '0', 'subject_label' => '<b>Ticket 7</b>', 'context' => ['count' => 3, 'who' => '<i>me</i>']])->assertCreated();
        $given = $this->engine->last('start');
        $this->assertSame([null, 'Ticket 7', ['count' => 3, 'who' => 'me']], [$given['input']['subject_id'], $given['input']['subject_label'], $given['input']['context']], 'an id that is not a positive number is none; markup is not kept');
    }

    public function test_a_process_of_another_organisation_a_deleted_one_and_a_missing_one_cannot_be_started(): void
    {
        $theirs = $this->linear(['start_policy' => 'everyone', 'sub_institute_id' => $this->OTHER_T])['id'];
        $gone = $this->linear(['start_policy' => 'everyone', 'deleted_at' => now()])['id'];

        foreach ([$theirs, $gone, 99999] as $id) {
            $this->callApi('POST', "/processes/{$id}/runs", $this->boss)->assertNotFound();
        }
        $this->assertSame([], $this->engine->calls);
    }

    // ─── one run, seen by the people in it ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_run_shows_every_step_done_now_next_and_upcoming_and_who_it_is_waiting_on(): void
    {
        $p = $this->linear(['name' => 'Four steps']);
        ['run' => $run] = $this->makeRun($p['id'], $p['a'], $this->ann);

        $data = $this->callApi('GET', "/runs/{$run}", $this->as_($this->ann))->assertOk()->json('data');

        $this->assertSame(['start', 'a', 'b', 'c', 'end'], array_map(fn ($s) => substr($s['node_key'], 2), $data['steps']));
        $this->assertSame(['done', 'now', 'next', 'upcoming', 'upcoming'], array_column($data['steps'], 'state'));
        $this->assertSame(['completed', 'in_progress', null, null, null], array_column($data['steps'], 'status'));
        $this->assertSame([null, 'Ann Assignee', null, null, null], array_column($data['steps'], 'assignee_name'));
        $this->assertSame([null, 'Ann Assignee', 'Bob Colleague', 'Cat Manager', null], array_column($data['steps'], 'assignee_label'), 'a step not reached yet says who it will be for');
        $this->assertSame(['done' => 0, 'total' => 3], $data['progress'], 'the steps a person does: Start and End are not counted');
        $this->assertSame(['Four steps', 1, 'running', $this->dan, 'Dan Giver'], [$data['process_name'], $data['process_version'], $data['status'], $data['started_by'], $data['started_by_name']]);
        $this->assertSame([['node_key' => 'n-a', 'title' => 'Step A', 'assignee_id' => $this->ann, 'assignee_name' => 'Ann Assignee', 'assignee_label' => 'Ann Assignee', 'due_at' => null, 'task_id' => null]], $data['waiting_on']);
        $this->assertSame(['steps', 'edges'], array_keys($data['definition']));
        $this->assertSame(['Start', 'Step A', 'Step B', 'Step C', 'Done'], array_column($data['definition']['steps'], 'title'), 'the pinned version, in the author\'s order');
        $this->assertCount(4, $data['definition']['edges']);
        $this->assertSame(['complete' => true, 'override' => false, 'claim' => false, 'skip' => false, 'reassign' => false], $data['steps'][1]['can']);
        $this->assertSame(['cancel' => false, 'reassign' => false], $data['can'], 'Ann is neither the starter nor a manager');
    }

    public function test_a_step_that_was_not_reached_has_an_id_of_null_and_one_that_was_has_its_own(): void
    {
        $p = $this->linear();
        ['run' => $run, 'steps' => $ids] = $this->makeRun($p['id'], $p['a'], $this->ann);

        $steps = $this->callApi('GET', "/runs/{$run}", $this->boss)->json('data.steps');

        $this->assertSame([$ids['n-start'], $ids['n-a'], null, null, null], array_column($steps, 'id'));
    }

    public function test_the_branch_of_a_decision_that_was_not_taken_is_not_shown_as_upcoming(): void
    {
        $p = $this->makeProcess(['name' => 'Fork'], null, false);
        $rows = [['start', 'start', 'Start'], ['d', 'decision', 'Decide'], ['yes', 'task', 'Yes branch'], ['no', 'task', 'No branch'], ['end', 'end', 'Done']];
        foreach ($rows as [$k, $type, $title]) {
            DB::table('department_process_steps')->insert(['process_id' => $p, 'sub_institute_id' => $this->T, 'node_key' => "n-{$k}", 'step_type' => $type, 'title' => $title, 'assignee_type' => in_array($type, ['task', 'decision'], true) ? 'specific_user' : null, 'assignee_value' => (string) $this->ann, 'is_required' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
        foreach ([['start', 'd', null], ['d', 'yes', 'Yes'], ['d', 'no', 'No'], ['yes', 'end', null], ['no', 'end', null]] as $i => [$a, $b, $label]) {
            DB::table('department_process_edges')->insert(['process_id' => $p, 'sub_institute_id' => $this->T, 'source_node_key' => "n-{$a}", 'target_node_key' => "n-{$b}", 'label' => $label, 'order' => $i, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->makePublished($p);

        // while the decision is open, both ways are "next"
        ['run' => $open] = $this->makeRun($p, 'n-d', $this->ann);
        $this->assertSame(['done', 'now', 'next', 'next', 'upcoming'], array_column($this->callApi('GET', "/runs/{$open}", $this->boss)->json('data.steps'), 'state'));

        // once it was answered "Yes", the "No" branch is gone from the picture
        ['run' => $run, 'steps' => $ids] = $this->makeRun($p, 'n-d', $this->ann);
        DB::table('department_process_run_steps')->where('id', $ids['n-d'])->update(['status' => 'completed', 'outcome' => 'Yes', 'completed_at' => now(), 'completed_by' => $this->ann]);
        DB::table('department_process_run_steps')->insert(['run_id' => $run, 'sub_institute_id' => $this->T, 'step_node_key' => 'n-yes', 'step_title_snapshot' => 'Yes branch', 'step_type_snapshot' => 'task', 'assignee_user_id' => $this->ann, 'status' => 'in_progress', 'created_at' => now(), 'updated_at' => now()]);

        $steps = $this->callApi('GET', "/runs/{$run}", $this->boss)->json('data.steps');
        $this->assertSame(['n-start', 'n-d', 'n-yes', 'n-end'], array_column($steps, 'node_key'));
        $this->assertSame(['done', 'done', 'now', 'next'], array_column($steps, 'state'));
        $this->assertSame('Yes', $steps[1]['outcome']);
        $this->assertSame('Ann Assignee', $steps[1]['completed_by_name']);
    }

    public function test_a_finished_or_cancelled_run_shows_only_what_happened(): void
    {
        $p = $this->linear();
        ['run' => $run, 'steps' => $ids] = $this->makeRun($p['id'], $p['a'], $this->ann);
        DB::table('department_process_runs')->where('id', $run)->update(['status' => 'cancelled', 'completed_at' => now()]);
        DB::table('department_process_run_steps')->where('id', $ids['n-a'])->update(['status' => 'cancelled']);

        $data = $this->callApi('GET', "/runs/{$run}", $this->boss)->json('data');

        $this->assertSame(['n-start', 'n-a'], array_column($data['steps'], 'node_key'), 'nothing is "upcoming" in a run that is over');
        $this->assertSame(['done', 'cancelled'], array_column($data['steps'], 'state'));
        $this->assertSame([], $data['waiting_on']);
        $this->assertFalse($data['steps'][1]['can']['complete']);
    }

    public function test_the_two_states_the_owner_needs_to_see_are_derived_not_stored(): void
    {
        $p = $this->linear(['name' => 'Attention'], ['a' => $this->ann]);
        ['run' => $run, 'steps' => $ids] = $this->makeRun($p['id'], $p['a'], $this->ann);
        $state = fn () => $this->callApi('GET', "/runs/{$run}", $this->boss)->json('data.steps.1');

        // the person has a task: all is well
        $task = $this->task(['task_title' => 'Step A', 'task_allocated_to' => $this->ann]);
        DB::table('department_process_run_steps')->where('id', $ids['n-a'])->update(['task_id' => $task]);
        $this->assertSame([null, ['id' => $task, 'status' => 'PENDING']], [$state()['attention'], $state()['task']]);

        // the task was deleted in Task Management: the step is not done and nobody is looking at it
        DB::table('task')->where('id', $task)->update(['deleted_at' => now()]);
        $this->assertSame(['needs_attention', null], [$state()['attention'], $state()['task']]);

        // no task was ever raised
        DB::table('department_process_run_steps')->where('id', $ids['n-a'])->update(['task_id' => null]);
        $this->assertSame('needs_attention', $state()['attention']);

        // the person has left
        DB::table('tbluser')->where('id', $this->ann)->update(['status' => 0]);
        $this->assertSame('needs_person', $state()['attention']);
        DB::table('tbluser')->where('id', $this->ann)->update(['status' => 1, 'deleted_at' => now()]);
        $this->assertSame('needs_person', $state()['attention']);

        // nobody is on it and nobody can take it
        DB::table('tbluser')->where('id', $this->ann)->update(['deleted_at' => null]);
        DB::table('department_process_run_steps')->where('id', $ids['n-a'])->update(['assignee_user_id' => null]);
        $this->assertSame(['needs_person', 'Ann Assignee'], [$state()['attention'], $state()['assignee_label']], 'and the step still says who it was meant for');
    }

    public function test_a_step_for_a_role_waits_for_its_role_and_is_not_a_fault(): void
    {
        ['run' => $run] = $this->roleRun('Role step', 'hr_manager');

        $step = $this->callApi('GET', "/runs/{$run}", $this->boss)->json('data.steps.1');

        $this->assertSame([null, 'Anyone with the HR manager role', 'now'], [$step['attention'], $step['assignee_label'], $step['state']]);
        $this->assertNull($step['assignee_user_id']);
    }

    public function test_only_the_people_in_a_run_and_those_with_rights_over_its_place_can_see_it(): void
    {
        $p = $this->linear();
        ['run' => $run] = $this->makeRun($p['id'], $p['a'], $this->ann);
        $hr = $this->makePerson('Hari', 'hr_manager', [self::HRMS => ['view']]);
        $orgViewer = $this->makePerson('Orla', 'employee', [self::ADD_PROCESS => ['view']]);

        $this->callApi('GET', "/runs/{$run}", $this->as_($this->ann))->assertOk();     // holds its step
        $this->callApi('GET', "/runs/{$run}", $this->as_($this->dan))->assertOk();     // started it
        $this->callApi('GET', "/runs/{$run}", $this->boss)->assertOk();
        $this->callApi('GET', "/runs/{$run}", $orgViewer)->assertOk();
        $this->callApi('GET', "/runs/{$run}", $hr)->assertOk();                         // an organisation-wide process: anybody who passed any gate may read it
        $this->callApi('GET', "/runs/{$run}", $this->as_($this->bob))->assertNotFound()->assertJsonPath('message', 'That run was not found.');
        $this->callApi('GET', "/runs/{$run}", $this->makeAdmin($this->OTHER_T))->assertNotFound();
        $this->callApi('GET', '/runs/999999', $this->boss)->assertNotFound();
    }

    public function test_a_holder_of_the_steps_role_can_open_the_run_to_claim_the_step(): void
    {
        ['run' => $run] = $this->roleRun('Review', 'hr_manager');
        $hrPerson = $this->makePerson('Hari', 'hr_manager');

        $this->callApi('GET', "/runs/{$run}", $hrPerson)->assertOk()->assertJsonPath('data.steps.1.can.claim', true);
        $this->callApi('GET', "/runs/{$run}", $this->as_($this->bob))->assertNotFound();
    }

    // ─── lists ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_list_of_runs_is_what_the_person_may_see_and_mine_is_what_they_are_in(): void
    {
        $p = $this->linear(['name' => 'Listed']);
        ['run' => $annsStep] = $this->makeRun($p['id'], $p['a'], $this->ann);                                   // started by dan, step with ann
        ['run' => $bobStarted] = $this->makeRun($p['id'], $p['a'], $this->cat, ['started_by' => $this->bob]);   // started by bob, step with cat
        $this->makeRun($p['id'], $p['a'], $this->cat, ['sub_institute_id' => $this->OTHER_T]);                  // another organisation's

        $ids = fn (array $as, string $q = '') => array_column($this->callApi('GET', '/runs' . $q, $as)->assertOk()->json('data.rows'), 'id');

        $this->assertEqualsCanonicalizing([$annsStep, $bobStarted], $ids($this->boss), 'an administrator: this organisation\'s runs and no other');
        $this->assertSame([$annsStep], $ids($this->as_($this->ann)), 'an employee with no right: the runs they are in');
        $this->assertSame([$bobStarted], $ids($this->as_($this->bob)));
        $this->assertSame([$annsStep], $ids($this->as_($this->dan)), 'dan started one of them');
        $this->assertSame([$bobStarted], $ids($this->as_($this->cat)), 'cat holds the step of one and has nothing to do with the other');
    }

    public function test_the_head_of_a_department_finds_the_runs_of_that_department_in_the_list_with_no_menu_right_and_no_other_departments(): void
    {
        $ops = $this->makeDepartment('Ops', $this->cat);
        $sales = $this->makeDepartment('Sales', $this->dan);
        $inOps = $this->linear(['name' => 'Ops process', 'scope_type' => 'department', 'department_id' => $ops, 'start_policy' => 'everyone']);
        $inSales = $this->linear(['name' => 'Sales process', 'scope_type' => 'department', 'department_id' => $sales, 'start_policy' => 'everyone']);
        ['run' => $opsRun] = $this->makeRun($inOps['id'], $inOps['a'], $this->ann, ['started_by' => $this->bob]);
        ['run' => $salesRun] = $this->makeRun($inSales['id'], $inSales['a'], $this->ann, ['started_by' => $this->bob]);

        $ids = fn (int $user) => array_column($this->callApi('GET', '/runs', $this->as_($user))->assertOk()->json('data.rows'), 'id');

        $this->assertSame([$opsRun], $ids($this->cat), 'cat heads Ops and holds no row: the runs of Ops are found through the headship, and Sales\'s are not');
        $this->assertSame([$salesRun], $ids($this->dan), 'dan heads Sales: the other way round');
        $this->assertEqualsCanonicalizing([$opsRun, $salesRun], $ids($this->ann), 'ann holds a step of each: the list is theirs by taking part, as before');
    }

    public function test_the_run_list_filters_pages_and_summarises_without_the_steps(): void
    {
        $p = $this->linear(['name' => 'Summaries']);
        $q = $this->linear(['name' => 'Other process']);
        ['run' => $running] = $this->makeRun($p['id'], $p['a'], $this->ann);
        ['run' => $done] = $this->makeRun($p['id'], $p['a'], $this->ann, ['status' => 'completed', 'name' => 'Finished one']);
        $this->makeRun($q['id'], $q['a'], $this->ann);

        $rows = fn (string $query) => $this->callApi('GET', '/runs' . $query, $this->boss)->assertOk()->json('data');

        $this->assertEqualsCanonicalizing([$running, $done], array_column($rows("?process_id={$p['id']}")['rows'], 'id'));
        $this->assertSame([$done], array_column($rows('?status=completed')['rows'], 'id'));
        $this->assertSame([$done], array_column($rows('?q=Finished')['rows'], 'id'));
        $this->assertSame(2, $rows('?limit=2')['per_page']);
        $this->assertTrue($rows('?limit=2')['has_more']);
        $this->callApi('GET', '/runs?status=weird', $this->boss)->assertStatus(422);

        $row = $rows("?process_id={$p['id']}&status=running")['rows'][0];
        $this->assertSame(['id', 'process_id', 'process_name', 'process_version', 'scope_type', 'module_key', 'department_id', 'subject_type', 'subject_id', 'subject_label', 'name', 'status', 'progress', 'started_by', 'started_by_name', 'started_at', 'completed_at', 'waiting_on', 'can'], array_keys($row), 'the Run of the contract, without steps and definition (those come with one run)');
        $this->assertSame(['done' => 0, 'total' => 3], $row['progress']);
        $this->assertSame('Step A', $row['waiting_on'][0]['title']);
    }

    // ─── the queue ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * A published process Start -> "Take it: <name>" (for anyone with the role `$roleKey`) -> End, with a run waiting on that step.
     *
     * @return array{run: int, steps: array<string, int>}
     */
    private function roleRun(string $name, string $roleKey, ?int $tenant = null): array
    {
        $tenant ??= $this->T;
        $p = $this->makeProcess(['name' => $name, 'status' => 'active', 'current_version' => 1, 'sub_institute_id' => $tenant], null, false);
        foreach ([['start', 'start', 'Start', null, null], ['r', 'task', "Take it: {$name}", 'role', $roleKey], ['end', 'end', 'Done', null, null]] as [$k, $type, $title, $aType, $aValue]) {
            DB::table('department_process_steps')->insert(['process_id' => $p, 'sub_institute_id' => $tenant, 'node_key' => "n-{$k}", 'step_type' => $type, 'title' => $title, 'assignee_type' => $aType, 'assignee_value' => $aValue, 'is_required' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->makePublished($p);

        return $this->makeRun($p, 'n-r', null);
    }

    public function test_the_queue_is_the_steps_waiting_for_the_callers_own_role_and_nobody_elses(): void
    {
        $role = fn (string $name, string $roleKey, ?int $tenant = null) => $this->roleRun($name, $roleKey, $tenant);

        $mine = $role('For HR', 'hr_manager');
        $role('For admins', 'administrator');
        $taken = $role('Already taken', 'hr_manager');
        DB::table('department_process_run_steps')->where('id', $taken['steps']['n-r'])->update(['assignee_user_id' => $this->bob]);
        $over = $role('Run is over', 'hr_manager');
        DB::table('department_process_runs')->where('id', $over['run'])->update(['status' => 'completed']);
        $role('Their organisation', 'hr_manager', $this->OTHER_T);
        $hr = $this->makePerson('Hari', 'hr_manager');

        $rows = $this->callApi('GET', '/queue', $hr)->assertOk()->json('data.rows');

        $this->assertSame([$mine['run']], array_column($rows, 'run_id'));
        $this->assertSame(['run_id' => $mine['run'], 'run_name' => 'For HR', 'process_id' => DB::table('department_process_runs')->where('id', $mine['run'])->value('process_id'), 'process_name' => 'For HR', 'node_key' => 'n-r', 'title' => 'Take it: For HR', 'role' => 'hr_manager', 'role_label' => 'HR manager', 'due_at' => null, 'waiting_since' => $rows[0]['waiting_since']], $rows[0]);
        $this->assertSame([], $this->callApi('GET', '/queue', $this->as_($this->bob))->json('data.rows'), 'an employee is not an HR manager');
        $this->assertSame(['For admins'], array_column($this->callApi('GET', '/queue', $this->boss)->json('data.rows'), 'run_name'));
    }

    // ─── completing ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    private function open(array $over = [], ?int $assignee = null): array
    {
        $p = $this->linear($over);
        $made = $this->makeRun($p['id'], $p['a'], $assignee ?? $this->ann);

        return ['process' => $p, 'run' => $made['run'], 'step' => $made['steps']['n-a']];
    }

    public function test_the_assignee_completes_their_step_and_the_engine_is_told_exactly_what_they_said(): void
    {
        ['run' => $run] = $this->open();

        $r = $this->callApi('POST', "/runs/{$run}/steps/n-a/complete", $this->as_($this->ann), ['outcome' => '  Approved ', 'notes' => "Checked <b>twice</b>\nall fine"])->assertOk();

        $this->assertSame('Step completed.', $r->json('message'));
        $this->assertSame($run, $r->json('data.id'), 'the answer is the run as it is now');
        $call = $this->engine->last('completeStep');
        $this->assertSame([$this->T, $run, 'n-a', 'Approved', "Checked twice\nall fine", null], [$call['tenant'], $call['run'], $call['node'], $call['outcome'], $call['notes'], $call['overrideReason']]);
        $this->assertSame([$this->ann, false, false, false], [$call['by']->userId, $call['by']->isAdmin, $call['by']->isDepartmentHead, $call['by']->canEdit]);
    }

    public function test_a_step_that_is_somebody_elses_cannot_be_completed_by_a_colleague(): void
    {
        ['run' => $run] = $this->open();
        $viewer = $this->makePerson('Vera', 'employee', [self::ADD_PROCESS => ['view']]);

        $this->callApi('POST', "/runs/{$run}/steps/n-a/complete", $this->as_($this->dan))->assertForbidden()->assertJsonPath('message', 'This step is not yours to complete.');   // dan started the run
        $this->callApi('POST', "/runs/{$run}/steps/n-a/complete", $viewer)->assertForbidden();                                                                                 // View is not Edit
        $this->callApi('POST', "/runs/{$run}/steps/n-a/complete", $this->as_($this->bob))->assertNotFound();                                                                    // bob cannot even see the run
        $this->assertSame([], $this->engine->calls, 'the engine was asked nothing');
    }

    public function test_an_administrator_the_department_head_and_a_holder_of_edit_may_complete_for_somebody_but_must_say_why(): void
    {
        $dept = $this->makeDepartment('Ops', $this->cat);
        $in = $this->open(['scope_type' => 'department', 'department_id' => $dept]);
        $run = $in['run'];
        $editor = $this->makePerson('Edna', 'employee', [self::DEPARTMENT_MANAGEMENT => ['view', 'edit']]);

        foreach ([$this->boss, $this->as_($this->cat), $editor] as $who) {
            $this->callApi('POST', "/runs/{$run}/steps/n-a/complete", $who, ['outcome' => 'Done'])->assertStatus(422)
                ->assertJsonPath('message', 'Say why you are completing this step for somebody else.')->assertJsonPath('errors.override_reason.0', 'Required.');
        }
        $this->assertSame([], $this->engine->calls);

        $this->callApi('POST', "/runs/{$run}/steps/n-a/complete", $this->boss, ['override_reason' => '  Ann is on leave <b>today</b> '])->assertOk();
        $this->assertSame('Ann is on leave today', $this->engine->last('completeStep')['overrideReason']);
        $this->assertTrue($this->engine->last('completeStep')['by']->isAdmin);

        $this->callApi('POST', "/runs/{$run}/steps/n-a/complete", $this->as_($this->cat), ['override_reason' => 'I head the department'])->assertOk();
        $this->assertTrue($this->engine->last('completeStep')['by']->isDepartmentHead);

        $this->callApi('POST', "/runs/{$run}/steps/n-a/complete", $editor, ['override_reason' => 'Ann asked me to'])->assertOk();
        $this->assertTrue($this->engine->last('completeStep')['by']->canEdit);
    }

    public function test_the_assignee_never_needs_a_reason_and_none_is_passed_on(): void
    {
        ['run' => $run] = $this->open();

        $this->callApi('POST', "/runs/{$run}/steps/n-a/complete", $this->as_($this->ann), ['override_reason' => 'not needed'])->assertOk();

        $this->assertNull($this->engine->last('completeStep')['overrideReason'], 'a reason is for doing it in somebody else\'s place');
    }

    public function test_a_step_that_cannot_be_completed_just_now_says_why(): void
    {
        ['run' => $run, 'process' => $p] = $this->open();
        $ann = $this->as_($this->ann);

        $this->callApi('POST', "/runs/{$run}/steps/n-b/complete", $this->boss)->assertStatus(422)->assertJsonPath('message', 'This step has not started yet.');
        $this->callApi('POST', "/runs/{$run}/steps/n-start/complete", $this->boss)->assertStatus(422)->assertJsonPath('message', 'This step is not waiting for anybody.');
        $this->callApi('POST', "/runs/{$run}/steps/n-nowhere/complete", $this->boss)->assertStatus(422);
        $this->callApi('POST', "/runs/{$run}/steps/n-a/complete", $ann, ['outcome' => str_repeat('o', 101)])->assertStatus(422)->assertJsonPath('message', 'The answer can be at most 100 characters.');

        DB::table('department_process_runs')->where('id', $run)->update(['status' => 'completed']);
        $this->callApi('POST', "/runs/{$run}/steps/n-a/complete", $ann)->assertStatus(422)->assertJsonPath('message', 'This run is no longer going.');
        $this->assertSame([], $this->engine->calls);
    }

    public function test_a_refusal_the_engine_words_reaches_the_person_as_written(): void
    {
        ['run' => $run] = $this->open();
        $this->engine->after = function () {
            throw new \RuntimeException('Choose the outcome: Yes or No.');
        };

        $this->callApi('POST', "/runs/{$run}/steps/n-a/complete", $this->as_($this->ann))->assertStatus(422)->assertJsonPath('message', 'Choose the outcome: Yes or No.');
    }

    // ─── claiming, skipping, handing over, cancelling ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_step_for_a_role_is_claimed_by_a_holder_of_that_role_only(): void
    {
        $p = $this->makeProcess(['status' => 'active', 'current_version' => 1], null, false);
        foreach ([['start', 'start', 'Start', null, null], ['r', 'task', 'Review it', 'role', 'hr_manager'], ['u', 'task', 'Anybody', 'department_head', null], ['end', 'end', 'Done', null, null]] as [$k, $type, $title, $aType, $aValue]) {
            DB::table('department_process_steps')->insert(['process_id' => $p, 'sub_institute_id' => $this->T, 'node_key' => "n-{$k}", 'step_type' => $type, 'title' => $title, 'assignee_type' => $aType, 'assignee_value' => $aValue, 'is_required' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->makePublished($p);
        ['run' => $run] = $this->makeRun($p, 'n-r', null);
        DB::table('department_process_run_steps')->insert(['run_id' => $run, 'sub_institute_id' => $this->T, 'step_node_key' => 'n-u', 'step_title_snapshot' => 'Anybody', 'step_type_snapshot' => 'task', 'status' => 'in_progress', 'created_at' => now(), 'updated_at' => now()]);
        $hr = $this->makePerson('Hari', 'hr_manager');
        $other = $this->makePerson('Otto', 'employee');

        $this->callApi('POST', "/runs/{$run}/steps/n-r/claim", $this->boss)->assertForbidden()->assertJsonPath('message', 'Your role does not match who this step is for.');   // an administrator is not an HR manager
        $this->callApi('GET', "/runs/{$run}", $other)->assertNotFound();   // and somebody of another role cannot even open the run
        $this->callApi('POST', "/runs/{$run}/steps/n-r/claim", $other)->assertNotFound();

        $this->callApi('POST', "/runs/{$run}/steps/n-r/claim", $hr)->assertOk()->assertJsonPath('message', 'You took this step.');
        $this->assertSame([$this->T, $run, 'n-r', $hr['id']], [$this->engine->last('claimStep')['tenant'], $this->engine->last('claimStep')['run'], $this->engine->last('claimStep')['node'], $this->engine->last('claimStep')['by']->userId]);

        // a step that names no role may be taken by any member who can see the run
        $this->callApi('POST', "/runs/{$run}/steps/n-u/claim", $this->boss)->assertOk();
    }

    public function test_a_step_that_already_has_somebody_cannot_be_claimed(): void
    {
        ['run' => $run] = $this->open();

        $this->callApi('POST', "/runs/{$run}/steps/n-a/claim", $this->boss)->assertStatus(422)->assertJsonPath('message', 'This step already has somebody.');
        $this->assertNull($this->engine->last('claimStep'));
    }

    public function test_skipping_is_the_assignees_or_a_managers_and_the_engine_decides_whether_the_step_may_be_skipped(): void
    {
        ['run' => $run] = $this->open();

        $this->callApi('POST', "/runs/{$run}/steps/n-a/skip", $this->as_($this->dan))->assertForbidden()->assertJsonPath('message', 'This step is not yours to skip.');
        $this->callApi('POST', "/runs/{$run}/steps/n-a/skip", $this->as_($this->ann))->assertOk()->assertJsonPath('message', 'Step skipped.');
        $this->callApi('POST', "/runs/{$run}/steps/n-a/skip", $this->boss)->assertOk();
        $this->assertSame([$this->ann, $this->boss['id']], array_map(fn ($c) => $c[1]['by']->userId, array_values(array_filter($this->engine->calls, fn ($c) => $c[0] === 'skipStep'))));
    }

    public function test_a_step_is_handed_to_somebody_by_the_people_who_run_the_process_only(): void
    {
        ['run' => $run] = $this->open();
        $body = ['user_id' => $this->cat, 'reason' => ' She knows the case '];

        $this->callApi('POST', "/runs/{$run}/steps/n-a/reassign", $this->as_($this->ann), $body)->assertForbidden()->assertJsonPath('message', 'You are not allowed to hand this step to somebody else.');
        $this->callApi('POST', "/runs/{$run}/steps/n-a/reassign", $this->as_($this->dan), $body)->assertOk()->assertJsonPath('message', 'Step handed over.');   // dan started the run
        $call = $this->engine->last('reassignStep');
        $this->assertSame([$run, 'n-a', $this->cat, 'She knows the case', $this->dan], [$call['run'], $call['node'], $call['userId'], $call['reason'], $call['by']->userId]);

        $this->callApi('POST', "/runs/{$run}/steps/n-a/reassign", $this->boss, ['user_id' => $this->cat])->assertOk();
        $this->assertNull($this->engine->last('reassignStep')['reason']);
    }

    public function test_a_step_can_only_be_handed_to_an_active_member_of_the_same_organisation(): void
    {
        ['run' => $run] = $this->open();
        $gone = $this->person('Gone', 'Person', 9651, $this->T);
        DB::table('tbluser')->where('id', $gone)->update(['status' => 0]);

        foreach ([$this->olive, $gone, 99999, 0, 'abc', null] as $who) {
            $this->callApi('POST', "/runs/{$run}/steps/n-a/reassign", $this->boss, ['user_id' => $who])->assertStatus(422)->assertJsonPath('message', 'Choose an active person of this organisation.');
        }
        $this->assertNull($this->engine->last('reassignStep'));
    }

    public function test_a_run_is_cancelled_by_its_starter_a_manager_and_nobody_else(): void
    {
        $dept = $this->makeDepartment('Ops', $this->cat);
        ['run' => $run] = $this->open(['scope_type' => 'department', 'department_id' => $dept]);
        ['run' => $second] = $this->open(['scope_type' => 'department', 'department_id' => $dept]);
        $editor = $this->makePerson('Edna', 'employee', [self::DEPARTMENT_MANAGEMENT => ['view', 'edit']]);
        $viewer = $this->makePerson('Vera', 'employee', [self::DEPARTMENT_MANAGEMENT => ['view']]);

        $this->callApi('POST', "/runs/{$run}/cancel", $this->as_($this->ann))->assertForbidden()->assertJsonPath('message', 'You are not allowed to cancel this run.');   // the assignee
        $this->callApi('POST', "/runs/{$run}/cancel", $viewer)->assertForbidden();
        $this->assertNull($this->engine->last('cancelRun'));

        $this->callApi('POST', "/runs/{$run}/cancel", $this->as_($this->dan), ['reason' => 'Raised by mistake'])->assertOk()->assertJsonPath('message', 'Run cancelled.');   // the starter
        $this->assertSame(['Raised by mistake', $this->dan], [$this->engine->last('cancelRun')['reason'], $this->engine->last('cancelRun')['by']->userId]);
        foreach ([$this->boss, $this->as_($this->cat), $editor] as $who) {
            $this->callApi('POST', "/runs/{$second}/cancel", $who)->assertOk();
        }
        $this->assertSame(4, count(array_filter($this->engine->calls, fn ($c) => $c[0] === 'cancelRun')));
    }

    public function test_a_run_that_is_over_cannot_be_cancelled(): void
    {
        ['run' => $run] = $this->open();
        DB::table('department_process_runs')->where('id', $run)->update(['status' => 'completed']);

        $this->callApi('POST', "/runs/{$run}/cancel", $this->boss)->assertStatus(422)->assertJsonPath('message', 'Only a run that is still going can be cancelled.');
    }
}
