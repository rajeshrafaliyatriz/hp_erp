<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Engine\ProcessCaller;
use App\Domain\Process\Engine\ProcessRefusal;
use App\Domain\Process\Engine\ProcessRunEngine;
use App\Services\Events\EventRecorder;
use App\Services\TaskManagement\LinkedTaskService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\RecordingEventRecorder;
use Tests\TestCase;

/**
 * The run engine itself (App\Domain\Process\Engine\ProcessRunEngine), called directly the way the Process Builder API calls it: start, who a step is for, and every action a
 * person or the clock can take on a step (Docs/platform-services/process-builder/CONTRACT.md sections 3, 4 and 6). The old routes' behaviour is in `CharacterizationTest`; the
 * task side is in `TaskSyncTest`; parallel branches in `EngineParallelTest`; drift in `EngineReconcileTest`.
 */
class EngineTest extends TestCase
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

    private function caller(int $user, array $rights = [], ?int $tenant = null): ProcessCaller
    {
        return new ProcessCaller($user, $tenant ?? $this->T, $rights['admin'] ?? false, $rights['head'] ?? false, $rights['edit'] ?? false);
    }

    private function processRow(int $id): object
    {
        return DB::table('department_processes')->where('id', $id)->first();
    }

    /** Start a run of this process through the engine, as the API does. */
    private function begin(int $processId, int $user = 0, array $input = [], ?string $hint = null, array $rights = []): int
    {
        return $this->engine()->start($this->processRow($processId), $this->caller($user ?: $this->admin, $rights), $input, $hint);
    }

    /** Assert that the engine refuses, with this status and sentence; returns the refusal. */
    private function refused(callable $do, int $status, string $message): ProcessRefusal
    {
        try {
            $do();
        } catch (ProcessRefusal $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertSame($status, $e->status);

            return $e;
        }
        $this->fail("the engine should have refused: {$message}");
    }

    /** start -> task for $kind -> end */
    private function oneStep(?array $assignee, array $over = [], array $extra = []): int
    {
        return $this->makeProcess(
            ['start' => $this->n('start'), 'a' => $this->n('task', 'The step', $assignee, $extra), 'end' => $this->n('end')],
            [['start', 'a'], ['a', 'end']],
            $over
        );
    }

    // ── start ───────────────────────────────────────────────────────────────────────────────────

    public function test_a_run_copies_where_its_process_belongs_and_who_it_is_about_and_never_leaves_the_department_to_a_default(): void
    {
        $p = $this->publishedDirectly($this->oneStep(['run_starter'], ['department_id' => 0, 'scope_type' => 'module', 'module_key' => 'crm', 'submodule_key' => 'crm/support']));

        $run = $this->begin($p, $this->ann, ['subject_type' => 'ticket', 'subject_id' => 77, 'subject_label' => 'Ticket T-77', 'name' => 'Escalate T-77', 'context' => ['severity' => 'high'], 'start_key' => 'click-1']);

        $row = $this->runRow($run);
        $this->assertSame(0, $row->department_id, 'written, as a number: "no department" is 0');
        $this->assertSame('module', $row->scope_type);
        $this->assertSame('crm', $row->module_key);
        $this->assertSame('crm/support', $row->submodule_key);
        $this->assertSame('ticket', $row->subject_type);
        $this->assertSame(77, (int) $row->subject_id);
        $this->assertSame('Ticket T-77', $row->subject_label);
        $this->assertSame('Escalate T-77', $row->name);
        $this->assertSame('2025', $row->syear);
        $this->assertSame('click-1', $row->start_key);
        $this->assertSame($this->ann, (int) $row->started_by);
        $this->assertSame(['severity' => 'high'], json_decode($row->context, true));
        $this->assertSame($this->ann, (int) $this->runStep($run, 'a')->assignee_user_id, 'the person who started the run');
    }

    public function test_a_department_process_gives_its_department_to_the_run_and_the_name_defaults_to_the_process(): void
    {
        $run = $this->begin($this->published($this->oneStep(['run_starter'])), $this->ann);

        $row = $this->runRow($run);
        $this->assertSame($this->deptId, (int) $row->department_id);
        $this->assertSame('department', $row->scope_type);
        $this->assertSame('Onboarding', $row->name);
        $this->assertNull($row->start_key);
    }

    public function test_a_second_start_with_the_same_key_returns_the_first_run_and_changes_nothing(): void
    {
        $p = $this->published($this->oneStep(['run_starter']));

        $first = $this->begin($p, $this->ann, ['start_key' => 'k-1']);
        $tasks = DB::table('task')->count();
        $events = DB::table('department_process_run_events')->count();
        DB::enableQueryLog();
        $second = $this->begin($p, $this->ann, ['start_key' => 'k-1', 'name' => 'Not used']);
        $touched = array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => preg_match('/academic_year|"task"|run_steps|run_events|g2g_event|task_links|notifications/i', $sql) === 1));
        DB::disableQueryLog();

        $this->assertSame($first, $second);
        // A failed INSERT is not in the query log, so "no insert" would prove nothing. What a start that goes on to try would have read or written first is: the school year, tasks, steps, events.
        $this->assertSame([], $touched, 'a replay finds the first run and stops: it does not begin a second start and let the unique key turn it away (that key is only the second line of defence)');
        $this->assertSame(1, DB::table('department_process_runs')->count());
        $this->assertSame($tasks, DB::table('task')->count());
        $this->assertSame($events, DB::table('department_process_run_events')->count());
        $this->assertSame('Onboarding', $this->runRow($first)->name);

        $this->assertNotSame($first, $this->begin($p, $this->ann, ['start_key' => 'k-2']), 'another key is another run');
        $this->assertNotSame($first, $this->begin($p, $this->ann), 'no key: no promise');
        $this->assertNotSame($first, $this->begin($p, $this->ann), 'and again');
        $this->assertCount(4, DB::table('department_process_runs')->get());
    }

    public function test_a_start_key_belongs_to_one_process_and_one_organisation(): void
    {
        $one = $this->published($this->oneStep(['run_starter']));
        $two = $this->published($this->oneStep(['run_starter'], ['name' => 'Another process']));
        $this->begin($one, $this->ann, ['start_key' => 'shared']);

        $this->refused(fn () => $this->begin($two, $this->ann, ['start_key' => 'shared']), 422, 'That start key was already used to start a different process.');

        // another organisation may use the same words
        $theirs = $this->publishedDirectly($this->oneStep(['run_starter'], ['sub_institute_id' => $this->OTHER_T]));
        $run = $this->engine()->start($this->processRow($theirs), $this->caller($this->olive, [], $this->OTHER_T), ['start_key' => 'shared']);
        $this->assertSame($this->OTHER_T, (int) $this->runRow($run)->sub_institute_id);
    }

    public function test_two_starts_that_race_with_one_key_end_up_with_one_run(): void
    {
        $p = $this->published($this->oneStep(['run_starter']));
        $winner = $this->begin($p, $this->ann, ['start_key' => 'race']);

        // the second request looked for the key before the first one had written it, found nothing, and meets the unique key when it writes
        $engine = new class extends ProcessRunEngine {
            public int $looks = 0;

            protected function runStartedWith(int $tenant, string $key): ?object
            {
                return $this->looks++ === 0 ? null : parent::runStartedWith($tenant, $key);
            }
        };
        $second = $engine->start($this->processRow($p), $this->caller($this->bob), ['start_key' => 'race']);

        $this->assertSame($winner, $second);
        $this->assertSame(1, DB::table('department_process_runs')->count());
        $this->assertCount(1, $this->tasks(), 'the losing request left no task behind: its transaction was rolled back');
    }

    public function test_the_year_a_request_names_is_used_only_when_it_is_one_of_the_organisations_own(): void
    {
        DB::table('academic_year')->insert([
            ['syear' => '2024', 'sub_institute_id' => $this->T, 'title' => 'AY 24-25', 'start_date' => '2024-04-01', 'end_date' => '2025-03-31'],
            ['syear' => '2030', 'sub_institute_id' => $this->OTHER_T, 'title' => 'Theirs', 'start_date' => '2030-04-01', 'end_date' => '2031-03-31'],
        ]);
        $p = $this->published($this->oneStep(['run_starter']));

        $named = $this->begin($p, $this->ann, [], '2024');
        $this->assertSame('2024', $this->runRow($named)->syear);
        $this->assertSame('2024', (string) DB::table('task')->where('id', $this->runStep($named, 'a')->task_id)->value('SYEAR'), 'the first task carries the year the request named');

        foreach (['1999', '2030', '', '  ', 'not-a-year-at-all'] as $hint) {
            $run = $this->begin($p, $this->ann, [], $hint);
            $this->assertSame('2025', $this->runRow($run)->syear, "'{$hint}' is not one of this organisation's years: ignored");
            $this->assertSame('2025', (string) DB::table('task')->where('id', $this->runStep($run, 'a')->task_id)->value('SYEAR'));
        }
    }

    public function test_with_no_school_year_anywhere_nothing_is_raised_the_step_waits_and_is_flagged_once_and_never_the_calendar_year(): void
    {
        DB::table('academic_year')->delete();
        $p = $this->published($this->oneStep(['specific_user', $this->ann]));

        $run = $this->begin($p, $this->admin);

        $step = $this->runStep($run, 'a');
        $this->assertSame('in_progress', $step->status);
        $this->assertSame($this->ann, (int) $step->assignee_user_id);
        $this->assertNull($step->task_id);
        $this->assertSame([], $this->tasks(), 'no task with 2026 on it');
        $this->assertNull($this->runRow($run)->syear);
        $flags = DB::table('department_process_run_events')->where('run_id', $run)->where('event_type', 'process.step.attention')->get();
        $this->assertCount(1, $flags);
        $this->assertPayloadHas(['reason' => 'no_school_year', 'step_node_key' => 'a'], json_decode($flags[0]->payload, true));
    }

    public function test_a_process_of_another_organisation_a_draft_and_a_version_that_has_gone_cannot_be_started(): void
    {
        $draft = $this->oneStep(['run_starter']);
        $this->refused(fn () => $this->begin($draft, $this->ann), 422, 'Publish the process before starting a run.');

        $theirs = $this->publishedDirectly($this->oneStep(['run_starter'], ['sub_institute_id' => $this->OTHER_T]));
        $this->refused(fn () => $this->begin($theirs, $this->ann), 404, 'Process not found');

        $deleted = $this->published($this->oneStep(['run_starter']));
        DB::table('department_processes')->where('id', $deleted)->update(['deleted_at' => now()]);
        $this->refused(fn () => $this->begin($deleted, $this->ann), 404, 'Process not found');

        $p = $this->published($this->oneStep(['run_starter']));
        DB::table('department_process_versions')->where('process_id', $p)->delete();
        $this->refused(fn () => $this->begin($p, $this->ann), 500, 'Published version could not be found.');

        $this->assertSame(0, DB::table('department_process_runs')->count());
    }

    public function test_a_failure_part_way_through_starting_leaves_no_run_no_task_and_no_event_behind(): void
    {
        $p = $this->published($this->oneStep(['run_starter']));
        Schema::drop('department_process_run_events');   // the second thing a start writes

        try {
            $this->begin($p, $this->ann);
            $this->fail('the start should have failed');
        } catch (\Throwable $e) {
            $this->assertNotInstanceOf(ProcessRefusal::class, $e);
        }

        $this->assertSame(0, DB::table('department_process_runs')->count());
        $this->assertSame(0, DB::table('department_process_run_steps')->count());
        $this->assertSame(0, DB::table('task')->count());
        $this->assertSame(0, DB::table('task_management_notifications')->count(), 'nobody was told about a run that does not exist');
        $this->assertSame(0, DB::table('g2g_event')->count());
    }

    public function test_a_host_the_process_builder_migrations_have_not_reached_runs_as_it_always_did(): void
    {
        $this->tearDownProcessScenarios();
        $this->setUpProcessScenarios(false);   // the old columns only
        $this->assertFalse(Schema::hasColumn('department_process_runs', 'scope_type'));

        $p = $this->published($this->oneStep(['specific_user', $this->ann]));
        $run = $this->begin($p, $this->admin, ['name' => 'Old schema', 'start_key' => 'ignored']);

        $this->assertSame('Old schema', $this->runRow($run)->name);
        $this->assertSame('in_progress', $this->runStep($run, 'a')->status);
        $this->complete($run, 'a', $this->ann)->assertOk();
        $this->assertSame('completed', $this->runRow($run)->status);
        $this->assertNotSame($run, $this->begin($p, $this->admin, ['start_key' => 'ignored']), 'with nowhere to keep the key there is no promise');
    }

    // ── who a step is for ───────────────────────────────────────────────────────────────────────

    public function test_only_an_active_member_of_the_organisation_is_given_a_step(): void
    {
        $disabled = $this->person('Dee', 'Disabled', 9651, $this->T);
        DB::table('tbluser')->where('id', $disabled)->update(['status' => 0]);
        $gone = $this->person('Gus', 'Gone', 9651, $this->T);
        DB::table('tbluser')->where('id', $gone)->update(['deleted_at' => now()]);

        foreach ([['a disabled person', $disabled], ['a deleted person', $gone], ['another organisation\'s person', $this->olive], ['nobody at all', 424242]] as [$what, $user]) {
            $run = $this->begin($this->published($this->oneStep(['specific_user', $user])), $this->admin);

            $step = $this->runStep($run, 'a');
            $this->assertNull($step->assignee_user_id, $what);
            $this->assertSame('pending', $step->status, $what);
            $this->assertNull($step->task_id, $what);
            $this->assertContains('process.step.attention:a', $this->timeline($run), $what . ' is flagged');
        }
        $this->assertSame([], $this->tasks());

        $ok = $this->begin($this->published($this->oneStep(['specific_user', $this->bob])), $this->admin);
        $this->assertSame($this->bob, (int) $this->runStep($ok, 'a')->assignee_user_id);
        $this->assertNotContains('process.step.attention:a', $this->timeline($ok));
    }

    public function test_a_step_for_the_head_of_the_department_follows_the_department_and_nobody_else(): void
    {
        $inDept = $this->begin($this->published($this->oneStep(['department_head'])), $this->ann);
        $this->assertSame($this->head, (int) $this->runStep($inDept, 'a')->assignee_user_id);

        // a head who has left: nobody, and flagged
        DB::table('tbluser')->where('id', $this->head)->update(['status' => 0]);
        $left = $this->begin($this->published($this->oneStep(['department_head'])), $this->ann);
        $this->assertNull($this->runStep($left, 'a')->assignee_user_id);
        $this->assertContains('process.step.attention:a', $this->timeline($left));
        DB::table('tbluser')->where('id', $this->head)->update(['status' => 1]);

        // a department with no head set, and a run that belongs to no department
        DB::table('hrms_departments')->where('id', $this->deptId)->update(['head_user_id' => null]);
        $none = $this->begin($this->published($this->oneStep(['department_head'])), $this->ann);
        $this->assertNull($this->runStep($none, 'a')->assignee_user_id);
        $this->assertNotContains('process.step.attention:a', $this->timeline($none), 'no head set is a gap to fill, not a person who is gone');

        $orgWide = $this->begin($this->publishedDirectly($this->oneStep(['department_head'], ['department_id' => 0, 'scope_type' => 'organization'])), $this->ann);
        $this->assertNull($this->runStep($orgWide, 'a')->assignee_user_id, 'the head of a department means nothing outside one');
    }

    public function test_a_step_for_a_person_named_in_the_run_is_trusted_only_as_far_as_that_person_is_a_member(): void
    {
        $p = $this->published($this->oneStep(['dynamic_field', 'reviewer']));

        $this->assertSame($this->cat, (int) $this->runStep($this->begin($p, $this->admin, ['context' => ['reviewer' => (string) $this->cat]]), 'a')->assignee_user_id);
        $this->assertNull($this->runStep($this->begin($p, $this->admin, ['context' => ['reviewer' => 'Priya']]), 'a')->assignee_user_id, 'a name is not a person');
        $this->assertNull($this->runStep($this->begin($p, $this->admin), 'a')->assignee_user_id, 'a key the run does not hold');

        $stranger = $this->begin($p, $this->admin, ['context' => ['reviewer' => $this->olive]]);
        $this->assertNull($this->runStep($stranger, 'a')->assignee_user_id, 'another organisation\'s person, named in a form field');
        $this->assertContains('process.step.attention:a', $this->timeline($stranger));
    }

    public function test_a_step_for_whoever_started_the_run_and_for_the_person_who_did_the_step_before_it(): void
    {
        $p = $this->published($this->makeProcess(
            [
                'start' => $this->n('start'), 'first' => $this->n('task', 'First', ['run_starter']), 'second' => $this->n('task', 'Second', ['previous_doer']),
                'third' => $this->n('task', 'Third', ['previous_doer']), 'end' => $this->n('end'),
            ],
            [['start', 'first'], ['first', 'second'], ['second', 'third'], ['third', 'end']]
        ));

        $run = $this->begin($p, $this->dan);
        $this->assertSame($this->dan, (int) $this->runStep($run, 'first')->assignee_user_id);

        // the starter did the first step, so the second is theirs again; they hand the third to whoever finishes the second
        $this->engine()->completeStep($this->T, $run, 'first', $this->caller($this->dan));
        $this->assertSame($this->dan, (int) $this->runStep($run, 'second')->assignee_user_id, 'previous doer = Dan');
        $this->engine()->completeStep($this->T, $run, 'second', $this->caller($this->dan));
        $this->assertSame($this->dan, (int) $this->runStep($run, 'third')->assignee_user_id);

        // a step for the previous doer, done by a different person, goes to that person
        $q = $this->published($this->makeProcess(
            ['start' => $this->n('start'), 'a' => $this->n('task', 'A', ['role', 'hr']), 'b' => $this->n('task', 'B', ['previous_doer']), 'end' => $this->n('end')],
            [['start', 'a'], ['a', 'b'], ['b', 'end']]
        ));
        $run2 = $this->begin($q, $this->admin);
        $this->engine()->completeStep($this->T, $run2, 'a', $this->caller($this->hr));
        $this->assertSame($this->hr, (int) $this->runStep($run2, 'b')->assignee_user_id);
    }

    public function test_a_step_for_the_manager_of_the_person_the_run_is_about(): void
    {
        $p = $this->published($this->oneStep(['subject_manager']));

        // Cat is Ann's manager (tbluser.employee_id)
        $about = $this->begin($p, $this->admin, ['subject_type' => 'user', 'subject_id' => $this->ann]);
        $this->assertSame($this->cat, (int) $this->runStep($about, 'a')->assignee_user_id);

        $noManager = $this->begin($p, $this->admin, ['subject_type' => 'employee', 'subject_id' => $this->bob]);
        $this->assertNull($this->runStep($noManager, 'a')->assignee_user_id, 'Bob has no manager on record');

        $notAPerson = $this->begin($p, $this->admin, ['subject_type' => 'ticket', 'subject_id' => $this->ann]);
        $this->assertNull($this->runStep($notAPerson, 'a')->assignee_user_id, 'a ticket numbered like a person is not a person');

        $other = $this->begin($p, $this->admin, ['subject_type' => 'user', 'subject_id' => $this->olive]);
        $this->assertNull($this->runStep($other, 'a')->assignee_user_id, 'another organisation\'s person');
        $this->assertNull($this->runStep($this->begin($p, $this->admin), 'a')->assignee_user_id, 'a run about nobody');
    }

    public function test_a_step_for_a_role_waits_to_be_taken_and_the_person_who_takes_it_gets_its_task_from_the_person_who_started_the_run(): void
    {
        $p = $this->published($this->oneStep(['role', 'hr']));
        $run = $this->begin($p, $this->dan);
        $this->assertNull($this->runStep($run, 'a')->task_id);

        $this->refused(fn () => $this->engine()->claimStep($this->T, $run, 'a', $this->caller($this->ann)), 403, 'Your role does not match who this step is for.');
        $result = $this->engine()->claimStep($this->T, $run, 'a', $this->caller($this->hr));

        $step = $this->runStep($run, 'a');
        $this->assertSame($this->hr, (int) $step->assignee_user_id);
        $this->assertSame('in_progress', $step->status);
        $this->assertSame((int) $step->task_id, $result->taskId);
        $task = DB::table('task')->where('id', $step->task_id)->first();
        $this->assertSame($this->hr, (int) $task->task_allocated_to);
        $this->assertSame($this->dan, (int) $task->task_allocated);
        $this->assertSame([$this->hr], DB::table('task_management_notifications')->pluck('user_id')->map(fn ($v) => (int) $v)->all(), 'the person who took it is told once: the task is theirs');
    }

    public function test_a_step_with_nobody_in_particular_may_be_taken_by_any_member(): void
    {
        $p = $this->published($this->oneStep(['dynamic_field', 'reviewer']));
        $run = $this->begin($p, $this->admin);

        $this->engine()->claimStep($this->T, $run, 'a', $this->caller($this->bob));

        $this->assertSame($this->bob, (int) $this->runStep($run, 'a')->assignee_user_id);
        $this->assertNotNull($this->runStep($run, 'a')->task_id);
    }

    // ── finishing a step ────────────────────────────────────────────────────────────────────────

    private function decisionRun(): int
    {
        return $this->begin($this->published($this->makeProcess(
            [
                'start' => $this->n('start'), 'd' => $this->n('decision', 'Offer the job?', ['specific_user', $this->ann]),
                'yes' => $this->n('task', 'Send the offer', ['specific_user', $this->bob]), 'no' => $this->n('task', 'Send the regret', ['specific_user', $this->cat]), 'end' => $this->n('end'),
            ],
            [['start', 'd'], ['d', 'yes', 'Yes'], ['d', 'no', 'No'], ['yes', 'end'], ['no', 'end']]
        )));
    }

    public function test_a_decision_refuses_to_finish_without_a_way_and_says_which_ways_there_are(): void
    {
        $run = $this->decisionRun();

        foreach ([null, '', '  ', 'Maybe', 'yes'] as $outcome) {
            $refusal = $this->refused(fn () => $this->engine()->completeStep($this->T, $run, 'd', $this->caller($this->ann), $outcome), 422, 'Choose which branch this step takes.');
            $this->assertSame(['Yes', 'No'], $refusal->errors);
        }
        $this->assertSame('in_progress', $this->runStep($run, 'd')->status);
        $this->assertSame(0, DB::table('task')->where('status', 'COMPLETED')->count(), 'a refused completion touches nothing');

        $result = $this->engine()->completeStep($this->T, $run, 'd', $this->caller($this->ann), ' No ', 'Not this time');
        $this->assertSame('No', $this->runStep($run, 'd')->outcome, 'trimmed');
        $this->assertSame('Not this time', $this->runStep($run, 'd')->notes);
        $this->assertSame(['no'], $result->activated);
        $this->assertSame(['d'], $result->completed);
        $this->assertSame('running', $result->runStatus);
        $this->assertSame((int) $this->runStep($run, 'd')->task_id, $result->taskId);
    }

    public function test_the_result_says_what_an_action_did(): void
    {
        $run = $this->begin($this->published($this->makeProcess(
            [
                'start' => $this->n('start'), 'a' => $this->n('task', 'A', ['specific_user', $this->ann]), 'note' => $this->n('notification', 'Tell them', ['specific_user', $this->hr]),
                'b' => $this->n('task', 'B', ['specific_user', $this->bob]), 'end' => $this->n('end'),
            ],
            [['start', 'a'], ['a', 'note'], ['note', 'b'], ['b', 'end']]
        )));

        $one = $this->engine()->completeStep($this->T, $run, 'a', $this->caller($this->ann));
        $this->assertSame(['b'], $one->activated, 'the steps that became somebody\'s turn');
        $this->assertSame(['a', 'note'], $one->completed, 'this one, and the one that finished by itself on the way');

        $two = $this->engine()->completeStep($this->T, $run, 'b', $this->caller($this->bob));
        $this->assertSame('completed', $two->runStatus);
        $this->assertSame([], $two->activated);
        $this->assertSame($run, $two->runId);
    }

    public function test_somebody_elses_step_is_refused_unless_the_caller_may_override_and_says_why(): void
    {
        $p = $this->published($this->oneStepProcess());

        foreach ([['a member', []], ['nobody special', ['admin' => false]]] as [$who, $rights]) {
            $run = $this->begin($p);
            $this->refused(fn () => $this->engine()->completeStep($this->T, $run, 'a', $this->caller($this->bob, $rights), null, null, 'I know best'), 403, 'This step is assigned to somebody else.');
            $this->assertSame('in_progress', $this->runStep($run, 'a')->status, $who);
        }

        foreach (['admin' => $this->admin, 'head' => $this->head, 'edit' => $this->bob] as $right => $person) {
            $run = $this->begin($p);
            $this->refused(fn () => $this->engine()->completeStep($this->T, $run, 'a', $this->caller($person, [$right => true])), 422, 'Say why you are completing this step for somebody else.');
            $this->refused(fn () => $this->engine()->completeStep($this->T, $run, 'a', $this->caller($person, [$right => true]), null, null, '   '), 422, 'Say why you are completing this step for somebody else.');
            $this->assertSame('in_progress', $this->runStep($run, 'a')->status);

            $this->engine()->completeStep($this->T, $run, 'a', $this->caller($person, [$right => true]), null, null, 'Ann is on leave and the form was due');

            $step = $this->runStep($run, 'a');
            $this->assertSame('completed', $step->status, $right);
            $this->assertSame($person, (int) $step->completed_by);
            $this->assertSame($this->ann, (int) $step->assignee_user_id, 'the step stays Ann\'s on the record');
            $task = DB::table('task')->where('id', $step->task_id)->first();
            $this->assertSame('COMPLETED', $task->status);
            $this->assertSame($person, (int) $task->updated_by, 'the task is finished as the person who did it');
            $override = DB::table('department_process_run_events')->where('run_id', $run)->where('event_type', 'process.step.overridden')->first();
            $this->assertPayloadHas(['step_node_key' => 'a', 'reason' => 'Ann is on leave and the form was due', 'was_assigned_to' => $this->ann], json_decode($override->payload, true));
            $this->assertSame($person, (int) $override->actor_user_id);
        }
    }

    public function test_an_assignee_who_is_also_an_administrator_overrides_nobody(): void
    {
        $p = $this->published($this->makeProcess(
            ['start' => $this->n('start'), 'a' => $this->n('task', 'Mine', ['specific_user', $this->admin]), 'end' => $this->n('end')],
            [['start', 'a'], ['a', 'end']]
        ));
        $run = $this->begin($p);

        $this->engine()->completeStep($this->T, $run, 'a', $this->caller($this->admin, ['admin' => true]));

        $this->assertSame(0, DB::table('department_process_run_events')->where('event_type', 'process.step.overridden')->count());
    }

    public function test_an_administrator_may_finish_a_role_step_nobody_took_but_must_say_why_and_a_member_without_the_role_may_not(): void
    {
        $p = $this->published($this->oneStep(['role', 'hr']));
        $run = $this->begin($p);

        $this->refused(fn () => $this->engine()->completeStep($this->T, $run, 'a', $this->caller($this->ann)), 403, 'Your role does not match who this step is for.');
        $this->refused(fn () => $this->engine()->completeStep($this->T, $run, 'a', $this->caller($this->admin, ['admin' => true])), 422, 'Say why you are completing this step for somebody else.');

        $this->engine()->completeStep($this->T, $run, 'a', $this->caller($this->admin, ['admin' => true]), null, null, 'HR is out this week');

        $step = $this->runStep($run, 'a');
        $this->assertSame('completed', $step->status);
        $this->assertSame($this->admin, (int) $step->assignee_user_id, 'taken by whoever finished it');
        $this->assertSame('COMPLETED', DB::table('task')->where('id', $step->task_id)->value('status'), 'a step finished without being taken still leaves its work in Task Management');
        $this->assertSame(0, DB::table('task_management_notifications')->count(), 'no "New task" notice for work that was just done');
        $this->assertSame(1, DB::table('department_process_run_events')->where('event_type', 'process.step.overridden')->count());
    }

    public function test_a_step_that_is_not_waiting_a_run_that_is_over_and_a_run_of_another_organisation_are_refused(): void
    {
        $run = $this->begin($this->published($this->oneStepProcess()));

        $this->refused(fn () => $this->engine()->completeStep($this->T, $run, 'end', $this->caller($this->ann)), 422, 'Step is not awaiting action');
        $this->refused(fn () => $this->engine()->completeStep($this->T, $run, 'nope', $this->caller($this->ann)), 422, 'Step is not awaiting action');
        $this->refused(fn () => $this->engine()->completeStep($this->OTHER_T, $run, 'a', $this->caller($this->olive, [], $this->OTHER_T)), 404, 'Run not found');
        $this->refused(fn () => $this->engine()->completeStep($this->T, 987654, 'a', $this->caller($this->ann)), 404, 'Run not found');

        $this->engine()->cancelRun($this->T, $run, $this->caller($this->admin));
        foreach (['completeStep' => ['a', $this->caller($this->ann)], 'skipStep' => ['a', $this->caller($this->ann)], 'claimStep' => ['a', $this->caller($this->ann)]] as $action => $args) {
            $this->refused(fn () => $this->engine()->{$action}($this->T, $run, ...$args), 422, 'This run is no longer active.');
        }
        $this->refused(fn () => $this->engine()->reassignStep($this->T, $run, 'a', $this->caller($this->admin), $this->bob), 422, 'This run is no longer active.');
    }

    // ── skip ────────────────────────────────────────────────────────────────────────────────────

    public function test_skipping_an_optional_step_hands_over_every_way_out_and_closes_its_task_from_the_source(): void
    {
        $p = $this->published($this->makeProcess(
            [
                'start' => $this->n('start'), 'o' => $this->n('task', 'Optional', ['specific_user', $this->ann], ['is_required' => 0]),
                'x' => $this->n('task', 'X', ['specific_user', $this->bob]), 'y' => $this->n('task', 'Y', ['specific_user', $this->cat]), 'end' => $this->n('end'),
            ],
            [['start', 'o'], ['o', 'x'], ['o', 'y'], ['x', 'end'], ['y', 'end']]
        ));
        $run = $this->begin($p);
        $task = (int) $this->runStep($run, 'o')->task_id;

        $result = $this->engine()->skipStep($this->T, $run, 'o', $this->caller($this->bob));

        $step = $this->runStep($run, 'o');
        $this->assertSame('skipped', $step->status);
        $this->assertSame($this->bob, (int) $step->completed_by);
        $this->assertSame(['x', 'y'], $result->activated);
        $this->assertSame(['o'], $result->completed);
        $this->assertSame($task, $result->taskId);
        $row = DB::table('task')->where('id', $task)->first();
        $this->assertSame('COMPLETED', $row->status);
        $this->assertSame('Skipped in the process', $row->approve_remarks);
        $this->assertNotNull(DB::table('task_links')->where('task_id', $task)->value('source_completed_at'));
    }

    public function test_a_required_step_a_decision_and_an_approval_cannot_be_skipped(): void
    {
        $required = $this->begin($this->published($this->oneStepProcess()));
        $this->refused(fn () => $this->engine()->skipStep($this->T, $required, 'a', $this->caller($this->ann)), 422, 'This step is required and cannot be skipped.');

        foreach (['decision', 'approval'] as $type) {
            $p = $this->published($this->makeProcess(
                ['start' => $this->n('start'), 'o' => $this->n($type, 'Optional', ['specific_user', $this->ann], ['is_required' => 0]), 'end' => $this->n('end')],
                [['start', 'o'], ['o', 'end', $type === 'decision' ? 'Yes' : null], ['o', 'end', $type === 'decision' ? 'No' : null]]
            ));
            $run = $this->begin($p);
            $this->refused(fn () => $this->engine()->skipStep($this->T, $run, 'o', $this->caller($this->ann)), 422, 'A decision or approval step cannot be skipped.');
        }
        $this->assertSame('in_progress', $this->runStep($required, 'a')->status);
    }

    // ── reassign ────────────────────────────────────────────────────────────────────────────────

    public function test_a_step_nobody_took_can_be_given_to_somebody_and_gets_its_task(): void
    {
        $run = $this->begin($this->published($this->oneStep(['role', 'hr'])), $this->dan);

        $result = $this->engine()->reassignStep($this->T, $run, 'a', $this->caller($this->dan, ['edit' => true]), $this->bob);

        $step = $this->runStep($run, 'a');
        $this->assertSame($this->bob, (int) $step->assignee_user_id);
        $this->assertSame('in_progress', $step->status);
        $this->assertSame((int) $step->task_id, $result->taskId);
        $this->assertSame($this->bob, (int) DB::table('task')->where('id', $step->task_id)->value('task_allocated_to'));
        $this->assertSame([$this->bob], DB::table('task_management_notifications')->pluck('user_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_a_step_may_only_be_given_to_an_active_member_and_only_a_step_a_person_does(): void
    {
        $gone = $this->person('Gus', 'Gone', 9651, $this->T);
        DB::table('tbluser')->where('id', $gone)->update(['status' => 0]);
        $run = $this->begin($this->published($this->oneStepProcess()));

        foreach ([$gone, $this->olive, 424242, 0] as $user) {
            $this->refused(fn () => $this->engine()->reassignStep($this->T, $run, 'a', $this->caller($this->admin), $user), 422, 'Choose somebody who is an active member of this organisation.');
        }
        $this->assertSame($this->ann, (int) $this->runStep($run, 'a')->assignee_user_id);

        $wait = $this->begin($this->published($this->makeProcess(
            ['start' => $this->n('start'), 'w' => $this->n('wait_delay', 'Wait', null, ['sla_value' => 4, 'sla_unit' => 'hours']), 'end' => $this->n('end')],
            [['start', 'w'], ['w', 'end']]
        )));
        $this->refused(fn () => $this->engine()->reassignStep($this->T, $wait, 'w', $this->caller($this->admin), $this->bob), 422, 'This step is done by the process itself, so it has nobody to hand over.');
        $this->refused(fn () => $this->engine()->reassignStep($this->T, $run, 'end', $this->caller($this->admin), $this->bob), 422, 'Step is not awaiting action');
    }

    public function test_a_step_whose_task_was_deleted_gets_a_fresh_one_when_the_owner_asks_for_it_again(): void
    {
        foreach ([true, false] as $linked) {
            config(['task_links.enabled' => $linked]);
            LinkedTaskService::forgetTableCache();
            $run = $this->begin($this->published($this->oneStepProcess()));
            $old = (int) $this->runStep($run, 'a')->task_id;
            DB::table('task')->where('id', $old)->update(['deleted_at' => now()]);

            $result = $this->engine()->reassignStep($this->T, $run, 'a', $this->caller($this->admin, ['admin' => true]), $this->ann, 'The task was deleted by mistake');

            $new = (int) $this->runStep($run, 'a')->task_id;
            $this->assertNotSame($old, $new, ($linked ? 'on' : 'off') . ': a new task, not the dead one\'s id');
            $this->assertSame($new, $result->taskId);
            $this->assertNull(DB::table('task')->where('id', $new)->value('deleted_at'));
            $this->assertSame($this->ann, (int) DB::table('task')->where('id', $new)->value('task_allocated_to'));
        }
    }

    // ── cancel ──────────────────────────────────────────────────────────────────────────────────

    public function test_cancelling_closes_every_open_step_and_its_task_and_leaves_finished_work_alone(): void
    {
        $p = $this->published($this->makeProcess(
            [
                'start' => $this->n('start'), 'a' => $this->n('task', 'A', ['specific_user', $this->ann]), 'b' => $this->n('task', 'B', ['specific_user', $this->bob]),
                'c' => $this->n('task', 'C', ['role', 'hr']), 'end' => $this->n('end'),
            ],
            [['start', 'a'], ['start', 'b'], ['a', 'c'], ['b', 'c'], ['c', 'end']]
        ));
        $run = $this->begin($p, $this->dan);
        $this->complete($run, 'a', $this->ann)->assertOk();

        $result = $this->engine()->cancelRun($this->T, $run, $this->caller($this->dan), 'Wrong person hired');

        $this->assertSame('cancelled', $result->runStatus);
        $this->assertSame('cancelled', $this->runRow($run)->status);
        $this->assertNotNull($this->runRow($run)->completed_at);
        $this->assertSame(['start' => 'completed', 'a' => 'completed', 'b' => 'cancelled'], $this->states($run));
        $this->assertSame([], json_decode($this->runRow($run)->current_step_node_keys, true));
        $this->assertSame(['COMPLETED', 'COMPLETED'], array_column($this->tasks(), 'status'));
        $a = $this->tasks()[0];
        $b = $this->tasks()[1];
        $this->assertSame($this->ann, (int) $a->updated_by, 'A was finished by Ann: cancelling does not rewrite who did it');
        $this->assertNotSame('Cancelled with the process', $a->approve_remarks);
        $this->assertSame('Cancelled with the process', $b->approve_remarks);
        $this->assertNull(DB::table('task_links')->where('task_id', $a->id)->value('source_completed_at'));
        $this->assertNotNull(DB::table('task_links')->where('task_id', $b->id)->value('source_completed_at'));
        $event = DB::table('department_process_run_events')->where('event_type', 'process.run.cancelled')->first();
        $this->assertPayloadHas(['reason' => 'Wrong person hired', 'cancelled_steps' => ['b']], json_decode($event->payload, true));
        $this->refused(fn () => $this->engine()->cancelRun($this->T, $run, $this->caller($this->dan)), 422, 'Only a running process can be cancelled.');
        $this->refused(fn () => $this->engine()->cancelRun($this->OTHER_T, $run, $this->caller($this->olive, [], $this->OTHER_T)), 404, 'Run not found');
    }

    public function test_cancelling_with_linked_tasks_off_closes_the_task_and_has_no_link_to_mark(): void
    {
        config(['task_links.enabled' => false]);
        LinkedTaskService::forgetTableCache();
        $run = $this->begin($this->published($this->oneStepProcess()));

        $this->engine()->cancelRun($this->T, $run, $this->caller($this->admin));

        $this->assertSame('COMPLETED', $this->tasks()[0]->status);
        $this->assertSame(0, DB::table('task_links')->count());
    }

    // ── the clock ───────────────────────────────────────────────────────────────────────────────

    public function test_the_clock_completes_only_a_wait_step_that_is_waiting(): void
    {
        $p = $this->published($this->makeProcess(
            [
                'start' => $this->n('start'), 'w' => $this->n('wait_delay', 'Wait', null, ['sla_value' => 2, 'sla_unit' => 'hours']),
                'a' => $this->n('task', 'A', ['specific_user', $this->ann]), 'end' => $this->n('end'),
            ],
            [['start', 'w'], ['w', 'a'], ['a', 'end']]
        ));
        $run = $this->begin($p, $this->dan);

        $this->assertFalse($this->engine()->completeWaitStep($run, 'a'), 'not reached yet');
        $this->assertFalse($this->engine()->completeWaitStep($run, 'start'), 'finished already');
        $this->assertFalse($this->engine()->completeWaitStep(987654, 'w'), 'no such run');
        $this->assertTrue($this->engine()->completeWaitStep($run, 'w'));
        $this->assertFalse($this->engine()->completeWaitStep($run, 'w'), 'once');

        $this->assertNull($this->runStep($run, 'w')->completed_by);
        $this->assertSame('in_progress', $this->runStep($run, 'a')->status);
        $this->assertSame($this->dan, (int) $this->tasks()[0]->task_allocated, 'the task the clock starts is given by whoever started the run');

        // a person's step is never completed by the clock
        $this->assertFalse($this->engine()->completeWaitStep($run, 'a'));
        $this->assertSame('in_progress', $this->runStep($run, 'a')->status);

        $this->engine()->cancelRun($this->T, $run, $this->caller($this->dan));
        $other = $this->begin($p, $this->dan);
        $this->engine()->cancelRun($this->T, $other, $this->caller($this->dan));
        $this->assertFalse($this->engine()->completeWaitStep($other, 'w'), 'a cancelled run does not move');
    }

    // ── locking ─────────────────────────────────────────────────────────────────────────────────

    public function test_every_action_that_moves_a_run_takes_the_run_row_lock_before_it_reads_or_writes(): void
    {
        // sqlite has no row locks (the grammar drops FOR UPDATE), so what is checked here is that each action ASKS for the lock, once it has a run to ask about.
        // Two people finishing the same step at the same moment is then serialised by the database, and the second one finds the step already done.
        $engine = new class extends ProcessRunEngine {
            /** @var list<int> */
            public array $locked = [];

            protected function lockedRunOrNull(int $tenant, int $run): ?object
            {
                $this->locked[] = $run;

                return parent::lockedRunOrNull($tenant, $run);
            }
        };

        $optional = $this->makeProcess(
            ['start' => $this->n('start'), 'o' => $this->n('task', 'Optional', ['specific_user', $this->ann], ['is_required' => 0]), 'end' => $this->n('end')],
            [['start', 'o'], ['o', 'end']]
        );
        $role = $this->oneStep(['role', 'hr']);
        $wait = $this->makeProcess(
            ['start' => $this->n('start'), 'w' => $this->n('wait_delay', 'Wait', null, ['sla_value' => 1, 'sla_unit' => 'hours']), 'end' => $this->n('end')],
            [['start', 'w'], ['w', 'end']]
        );

        $actions = [
            'complete' => [$this->oneStepProcess(), fn (int $run) => $engine->completeStep($this->T, $run, 'a', $this->caller($this->ann))],
            'skip' => [$optional, fn (int $run) => $engine->skipStep($this->T, $run, 'o', $this->caller($this->ann))],
            'claim' => [$role, fn (int $run) => $engine->claimStep($this->T, $run, 'a', $this->caller($this->hr))],
            'reassign' => [$this->oneStepProcess(), fn (int $run) => $engine->reassignStep($this->T, $run, 'a', $this->caller($this->admin), $this->bob)],
            'cancel' => [$this->oneStepProcess(), fn (int $run) => $engine->cancelRun($this->T, $run, $this->caller($this->admin))],
            'the clock' => [$wait, fn (int $run) => $engine->completeWaitStep($run, 'w')],
            'the task side' => [$this->oneStepProcess(), function (int $run) use ($engine) {
                $engine->onTaskStatusChanged($this->T, (int) $this->runStep($run, 'a')->task_id, 'COMPLETED', $this->ann);
            }],
        ];

        foreach ($actions as $name => [$process, $act]) {
            $run = $this->startRun($this->published($process), $this->admin);
            $engine->locked = [];

            $act($run);

            $this->assertContains($run, $engine->locked, "{$name} did not lock the run");
        }
    }

    // ── history ─────────────────────────────────────────────────────────────────────────────────

    public function test_the_event_store_lines_are_written_after_the_commit_and_a_store_that_is_down_never_undoes_a_step(): void
    {
        $recorder = new RecordingEventRecorder();
        $this->app->instance(EventRecorder::class, $recorder);
        $run = $this->begin($this->published($this->oneStepProcess()), $this->dan);
        $this->engine()->completeStep($this->T, $run, 'a', $this->caller($this->ann));

        $mine = array_values(array_filter($recorder->lines, fn (array $line) => $line['entityType'] === 'department_process_run'));
        $this->assertSame(
            ['process.run.started', 'process.step.activated', 'process.step.completed', 'process.step.activated', 'process.step.completed', 'process.step.activated', 'process.step.completed', 'process.run.completed'],
            array_column($mine, 'type')
        );
        $this->assertSame(['task.status_changed'], array_column(array_values(array_filter($recorder->lines, fn (array $line) => $line['entityType'] === 'task')), 'type'), 'the line the task writer keeps for itself');
        $this->assertSame(array_fill(0, count($recorder->lines), 0), $recorder->levels, 'every line was written after the transaction committed');
        $this->assertSame($this->dan, $mine[0]['actor']);

        $recorder->failWith = 'the event store is down';
        $other = $this->begin($this->published($this->oneStepProcess()), $this->dan);
        $this->engine()->completeStep($this->T, $other, 'a', $this->caller($this->ann));

        $this->assertSame('completed', $this->runRow($other)->status, 'the step is done whatever happened to its line in the history');
        $this->assertSame('COMPLETED', DB::table('task')->where('id', $this->runStep($other, 'a')->task_id)->value('status'));
        $this->assertContains('process.run.completed', $this->timeline($other), 'the run\'s own timeline is part of the step and was written');
    }

    public function test_a_notice_that_cannot_be_written_never_stops_a_step_starting(): void
    {
        Schema::drop('task_management_notifications');

        $run = $this->begin($this->published($this->oneStepProcess()), $this->dan);

        $this->assertSame('in_progress', $this->runStep($run, 'a')->status);
        $this->assertNotNull($this->runStep($run, 'a')->task_id);
    }

    // ── no messages ─────────────────────────────────────────────────────────────────────────────

    public function test_nothing_is_ever_sent_whatever_the_run_does(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        \Illuminate\Support\Facades\Notification::fake();
        \Illuminate\Support\Facades\Http::fake();
        \Illuminate\Support\Facades\Queue::fake();
        \Illuminate\Support\Facades\Event::fake();

        $run = $this->begin($this->published($this->oneStep(['role', 'hr'])), $this->dan);
        $this->engine()->claimStep($this->T, $run, 'a', $this->caller($this->hr));
        $this->engine()->reassignStep($this->T, $run, 'a', $this->caller($this->admin, ['admin' => true]), $this->ann);
        $this->engine()->completeStep($this->T, $run, 'a', $this->caller($this->ann));
        $other = $this->begin($this->published($this->oneStepProcess()), $this->dan);
        $this->engine()->cancelRun($this->T, $other, $this->caller($this->dan));
        $this->engine()->reconcile(null, 100, true);
        \Illuminate\Support\Facades\Artisan::call('process-runs:scan-due');

        \Illuminate\Support\Facades\Mail::assertNothingSent();
        \Illuminate\Support\Facades\Notification::assertNothingSent();
        \Illuminate\Support\Facades\Http::assertNothingSent();
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
    }
}
