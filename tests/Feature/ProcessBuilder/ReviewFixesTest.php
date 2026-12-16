<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Engine\ProcessRunEngine;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What the cold review of 15 Dec 2026 found wrong with the engine, each fixed and pinned here. The mutants these kill are in `_evidence/mutation/mutate_review_fixes.py`.
 *
 *   - a Notify step said "Someone is told" and told nobody: it now puts a notice in the bell of the person it names (and nothing outside the app);
 *   - "Ask for a short note when it is done" was enforced by the run page's dialog alone: the server now refuses a completion with no note;
 *   - the task said "step 3 of 3" where the run page said 4: both count every step between Start and End;
 *   - finishing a step's task in My Tasks for somebody else wrote nothing to say so: the history now carries the person it was for.
 */
class ReviewFixesTest extends TestCase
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

    /** start -> Prepare the room (Ann) -> a Notify step -> end, published. */
    private function notifyProcess(?array $who, array $extra = [], bool $olderProcess = false): int
    {
        $publish = fn (int $id) => $olderProcess ? $this->publishedDirectly($id) : $this->published($id);   // an older process was published before Publish asked who is told

        return $publish($this->makeProcess(
            ['start' => $this->n('start'), 'a' => $this->n('task', 'Prepare the room', ['specific_user', $this->ann]), 'tell' => $this->n('notification', 'Tell the learner the room is ready', $who, $extra), 'end' => $this->n('end')],
            [['start', 'a'], ['a', 'tell'], ['tell', 'end']]
        ));
    }

    /** @return array<string, mixed> the payload of the run's completed event for this step */
    private function completedEvent(int $runId, string $node): array
    {
        foreach (DB::table('department_process_run_events')->where('run_id', $runId)->where('event_type', 'process.step.completed')->orderBy('id')->get() as $event) {
            $payload = json_decode((string) $event->payload, true);
            if (($payload['step_node_key'] ?? null) === $node) {
                return $payload;
            }
        }

        return [];
    }

    // ── Notify ──────────────────────────────────────────────────────────────────────────────────

    /** Mutant: "a Notify step is completed and tells nobody" (the person is not looked for, or the notice is never queued). */
    public function test_a_notify_step_puts_a_notice_in_the_bell_of_the_person_it_names(): void
    {
        $process = $this->notifyProcess(['specific_user', $this->bob], ['description' => '<b>Room 4</b> is ready from nine.']);
        $run = $this->startRun($process, $this->admin, ['name' => 'Cohort 7']);
        $this->complete($run, 'a', $this->ann)->assertOk();

        $notices = DB::table('task_management_notifications')->where('user_id', $this->bob)->where('type', 'process_notice')->get();
        $this->assertCount(1, $notices, 'bob is told once, in the app');
        $this->assertSame('Tell the learner the room is ready', $notices[0]->title);
        $this->assertNull($notices[0]->task_id, 'a notice has no task behind it');
        $this->assertStringContainsString('Room 4 is ready from nine.', (string) $notices[0]->body, 'the step\'s instructions are the words of the notice, as plain text');
        $this->assertStringNotContainsString('<b>', (string) $notices[0]->body);
        $this->assertStringContainsString('Process: Cohort 7', (string) $notices[0]->body, 'and it says which run it is about');

        $step = $this->runStep($run, 'tell');
        $this->assertSame('completed', $step->status, 'telling is done the moment it is reached');
        $this->assertSame($this->bob, (int) $step->assignee_user_id, 'the run page can say who was told');
        $this->assertNull($step->task_id);
        $this->assertCount(1, $this->tasks(), 'no second task: only the Prepare step has one');
        $this->assertSame('completed', $this->runRow($run)->status, 'the run goes on to its end');
        $this->assertSame($this->bob, $this->completedEvent($run, 'tell')['told'] ?? null, 'the history keeps who was told, as an id');
    }

    /** Mutant: "a person who left is told anyway" (the active-member test dropped for a Notify step), or "the refusal is not written down". */
    public function test_a_notify_step_for_a_person_who_has_left_tells_nobody_and_the_history_says_why(): void
    {
        DB::table('tbluser')->where('id', $this->bob)->update(['status' => 0]);
        $process = $this->notifyProcess(['specific_user', $this->bob]);
        $run = $this->startRun($process, $this->admin);
        $this->complete($run, 'a', $this->ann)->assertOk();

        $this->assertSame(0, DB::table('task_management_notifications')->where('user_id', $this->bob)->count());
        $attention = DB::table('department_process_run_events')->where('run_id', $run)->where('event_type', 'process.step.attention')->get();
        $this->assertCount(1, $attention);
        $this->assertSame('assignee_not_active', json_decode((string) $attention[0]->payload, true)['reason']);
        $this->assertSame('completed', $this->runRow($run)->status, 'the run is not held up by a notice nobody can read');
    }

    /** An older process whose Notify step names nobody keeps doing what it always did: nothing, and the run goes on. */
    public function test_a_notify_step_that_names_nobody_tells_nobody_and_the_run_goes_on(): void
    {
        $process = $this->notifyProcess(null, [], true);
        $run = $this->startRun($process, $this->admin);
        $this->complete($run, 'a', $this->ann)->assertOk();

        $this->assertSame(0, DB::table('task_management_notifications')->where('type', 'process_notice')->count());
        $this->assertSame([], DB::table('department_process_run_events')->where('run_id', $run)->where('event_type', 'process.step.attention')->get()->all());
        $this->assertSame('completed', $this->runRow($run)->status);
        $this->assertNull($this->runStep($run, 'tell')->assignee_user_id);
    }

    /** A notice is a bell line, not a task: it is told in the organisation of the run only. */
    public function test_a_notice_is_written_in_the_organisation_of_the_run(): void
    {
        $process = $this->notifyProcess(['specific_user', $this->bob]);
        $run = $this->startRun($process, $this->admin);
        $this->complete($run, 'a', $this->ann)->assertOk();

        $this->assertSame($this->T, (int) DB::table('task_management_notifications')->where('type', 'process_notice')->value('sub_institute_id'));
    }

    // ── the note ────────────────────────────────────────────────────────────────────────────────

    /** Mutant: "a step that asks for a note is completed without one" (the guard in completeStep dropped). */
    public function test_a_step_that_asks_for_a_note_is_not_completed_without_one(): void
    {
        $process = $this->published($this->makeProcess(
            ['start' => $this->n('start'), 'a' => $this->n('task', 'Check the room', ['specific_user', $this->ann], ['config' => json_encode(['evidence' => ['kind' => 'note']])]), 'end' => $this->n('end')],
            [['start', 'a'], ['a', 'end']]
        ));
        $run = $this->startRun($process, $this->admin);

        foreach ([[], ['notes' => ''], ['notes' => '   ']] as $body) {
            $refused = $this->complete($run, 'a', $this->ann, $body);
            $refused->assertStatus(422);
            $this->assertStringContainsString('asks for a short note', $refused->getContent());
            $this->assertSame('in_progress', $this->runStep($run, 'a')->status, 'nothing moved');
        }

        $this->complete($run, 'a', $this->ann, ['notes' => 'All chairs are out.'])->assertOk();
        $this->assertSame('completed', $this->runStep($run, 'a')->status);
        $this->assertSame('All chairs are out.', $this->runStep($run, 'a')->notes);
    }

    /** A step that does not ask for a note is completed without one, as before (the guard is not over-eager). */
    public function test_a_step_that_does_not_ask_for_a_note_needs_none(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->admin);

        $this->complete($run, 'a', $this->ann)->assertOk();
        $this->assertSame('completed', $this->runStep($run, 'a')->status);
    }

    // ── numbering ───────────────────────────────────────────────────────────────────────────────

    /** Mutant: "the task counts only the steps a person does" (humanSteps used again): a Reference between two tasks made the task say 2 of 2 where the run page says 3. */
    public function test_a_task_says_the_step_number_the_run_page_says(): void
    {
        $process = $this->published($this->makeProcess(
            [
                'start' => $this->n('start'), 'a' => $this->n('task', 'Collect documents', ['specific_user', $this->ann]), 'ref' => $this->n('sop_reference', 'Read the hiring policy'),
                'b' => $this->n('task', 'Sign the offer', ['specific_user', $this->bob]), 'end' => $this->n('end'),
            ],
            [['start', 'a'], ['a', 'ref'], ['ref', 'b'], ['b', 'end']]
        ));
        $run = $this->startRun($process, $this->admin);
        $this->complete($run, 'a', $this->ann)->assertOk();

        $tasks = $this->tasks();
        $this->assertCount(2, $tasks);
        $this->assertSame('Process: Onboarding · step 1 of 3', explode("\n", (string) $tasks[0]->task_description)[0]);
        $this->assertSame('Process: Onboarding · step 3 of 3', explode("\n", (string) $tasks[1]->task_description)[0], 'the Reference is step 2: the third step is the third step on the run page too');
    }

    // ── done for somebody else in My Tasks ──────────────────────────────────────────────────────

    /** Mutant: "the history reads as if the step's own person finished it" (the `for` fact dropped). */
    public function test_finishing_a_step_in_my_tasks_for_somebody_else_says_who_it_was_for(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->admin);
        $task = (int) $this->runStep($run, 'a')->task_id;

        // the run's starter (who gave the task) finishes Ann's task; Task Management lets them, and asks no reason
        app(ProcessRunEngine::class)->onTaskStatusChanged($this->T, $task, 'COMPLETED', $this->admin);

        $this->assertSame('completed', $this->runStep($run, 'a')->status);
        $this->assertSame($this->admin, (int) $this->runStep($run, 'a')->completed_by);
        $payload = $this->completedEvent($run, 'a');
        $this->assertSame('task', $payload['via']);
        $this->assertSame($this->ann, $payload['for'], 'the history names the person the step was for, beside the person who did it');
    }

    /** The ordinary case stays plain: the person it was for finishes their own task, and no `for` is written. */
    public function test_finishing_your_own_step_in_my_tasks_writes_no_for(): void
    {
        $run = $this->startRun($this->published($this->oneStepProcess()), $this->admin);
        $task = (int) $this->runStep($run, 'a')->task_id;

        app(ProcessRunEngine::class)->onTaskStatusChanged($this->T, $task, 'COMPLETED', $this->ann);

        $payload = $this->completedEvent($run, 'a');
        $this->assertSame('task', $payload['via']);
        $this->assertArrayNotHasKey('for', $payload);
    }
}
