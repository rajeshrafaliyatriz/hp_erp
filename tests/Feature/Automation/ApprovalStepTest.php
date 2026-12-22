<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Approval\ApprovalInbox;
use App\Domain\Automation\Engine\RunExecutor;
use App\Domain\Automation\Policy\Caller;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Service\AutomationConflict;
use App\Domain\Automation\Service\AutomationService;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use Illuminate\Support\Facades\DB;
use Tests\Support\AutomationFakeProvider as Fake;
use Tests\Support\BuildsAutomationWorld;
use Tests\TestCase;

/**
 * The `approval` step (Stage B, S1): a workflow asks a person or a role to decide, sleeps while nobody has, and carries on, or stops, on the answer.
 *
 * It borrows the OLD approval engine's table and decision code (`g2g_platform_approval_steps`, ApprovalEngine::recordDecision) under its own subject type
 * `automation_step`, so there is no new table and the old engines are not edited. Every expected value below is written by hand from the design: what a person
 * would see, not what the implementation happens to return.
 */
class ApprovalStepTest extends TestCase
{
    use BuildsAutomationWorld;

    private const APPROVALS = 'g2g_platform_approval_steps';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAutomationWorld();
        $this->buildApprovalTables();
    }

    protected function tearDown(): void
    {
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    // ─── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /** Claim a run and execute it as the clock would; returns what happened to it. */
    private function go(int $runId): string
    {
        $executor = new RunExecutor(ProviderRegistry::shared());
        $run = $executor->claim($runId, Utc::now());
        $this->assertNotNull($run, 'the run could not be claimed');

        return $executor->execute($run, Utc::now()->addSeconds(30));
    }

    /** @param  array<string, mixed>  $extra */
    private function ask(string $key, string $to, string $title = 'Approve the purchase', array $extra = []): array
    {
        return ['key' => $key, 'type' => 'approval', 'when' => [], 'params' => ['to' => $to, 'title' => $title] + $extra];
    }

    private function caller(array $person, string $role): Caller
    {
        return new Caller($person['id'], self::T, $person['profile'], $role);
    }

    /** @return array{admin: array, hr: array, automation: int, run: int} a workflow that asks the HR manager, then records one more step */
    private function askingWorld(array $extra = [], string $to = 'role:hr_manager'): array
    {
        $admin = $this->person('administrator');
        $hr = $this->person('hr_manager');
        $automation = $this->workflow(['steps' => [$this->ask('ask', $to, 'Approve the purchase', $extra), $this->step('after')]], ['owner_user_id' => $admin['id']]);

        return ['admin' => $admin, 'hr' => $hr, 'automation' => $automation, 'run' => $this->queueRun($automation)];
    }

    private function approvalRow(): ?object
    {
        return DB::table(self::APPROVALS)->orderBy('id')->first();
    }

    private function stepRow(int $runId, string $key): object
    {
        return DB::table(Tables::STEP)->where('run_id', $runId)->where('step_key', $key)->first();
    }

    // ─── asking ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_approval_step_opens_one_pending_request_and_puts_the_run_to_sleep_without_running_what_comes_after(): void
    {
        $w = $this->askingWorld();

        $this->assertSame('waiting', $this->go($w['run']));

        $row = $this->approvalRow();
        $this->assertSame(1, DB::table(self::APPROVALS)->count(), 'exactly one request is opened');
        $this->assertSame('automation.approval', $row->flow_key);
        $this->assertSame('automation_step', $row->subject_type);
        $this->assertSame((int) $this->stepRow($w['run'], 'ask')->id, (int) $row->subject_id, 'the request belongs to the engine\'s own step row, so two approval steps of one run cannot collide');
        $this->assertSame(1, (int) $row->step_order);
        $this->assertSame('pending', $row->status);
        $this->assertSame('hr_manager', $row->approver_role);
        $this->assertNull($row->approver_user_id);
        $this->assertSame(self::T, (int) $row->sub_institute_id);
        $this->assertSame('Approve the purchase', $row->step_name);
        $this->assertNotNull($row->pending_since);

        $step = $this->stepRow($w['run'], 'ask');
        $this->assertSame(Status::STEP_WAITING, $step->status);
        $this->assertSame('Waiting for an HR manager to decide.', $step->result);
        $run = DB::table(Tables::RUN)->where('id', $w['run'])->first();
        $this->assertSame(Status::RUN_WAITING, $run->status);
        $this->assertSame('2026-12-14 10:10:00', $run->wake_at, 'it looks again in 10 minutes (a decision wakes it at once)');
        $this->assertSame([], Fake::$calls, 'the step after the question must not run before the answer');
    }

    public function test_the_people_asked_are_told_once_in_the_app_and_a_second_look_does_not_tell_them_again(): void
    {
        $w = $this->askingWorld();
        $second = $this->person('hr_manager');
        $this->person('employee');   // not asked

        $this->assertSame('waiting', $this->go($w['run']));
        $this->tick('+10 minutes');
        $this->assertSame('waiting', $this->go($w['run']));

        $told = DB::table('g2g_notification')->where('event_type', 'automation.approval_requested')->orderBy('user_id')->get();
        $this->assertSame([$w['hr']['id'], $second['id']], $told->pluck('user_id')->map(fn ($i) => (int) $i)->all(), 'every holder of the role, and nobody else, once');
        $this->assertSame('/platform-services/my-approvals', $told[0]->action_url);
        $this->assertSame('Waiting for your decision: Approve the purchase', $told[0]->subject);
        $this->assertSame('inapp', $told[0]->channel);
    }

    public function test_a_question_whose_first_notice_was_never_recorded_tells_the_people_on_the_next_look_and_only_once(): void
    {
        $w = $this->askingWorld();

        $this->assertSame('waiting', $this->go($w['run']));
        // The first attempt died after the question was opened and before its notice was recorded: nobody was told, and the row is already there.
        DB::table('g2g_notification')->where('event_type', 'automation.approval_requested')->delete();
        DB::table('g2g_event')->where('type', 'automation.approval_requested')->delete();

        $this->tick('+10 minutes');
        $this->assertSame('waiting', $this->go($w['run']));
        $this->tick('+10 minutes');
        $this->assertSame('waiting', $this->go($w['run']));

        $this->assertSame(1, DB::table('g2g_notification')->where('event_type', 'automation.approval_requested')->where('user_id', $w['hr']['id'])->count(), 'told on the next look, and a third look tells nobody again');
    }

    public function test_a_second_look_before_anybody_decides_keeps_waiting_and_opens_nothing_new(): void
    {
        $w = $this->askingWorld();
        $this->assertSame('waiting', $this->go($w['run']));
        $this->tick('+10 minutes');

        $this->assertSame('waiting', $this->go($w['run']));

        $this->assertSame(1, DB::table(self::APPROVALS)->count());
        $this->assertSame('pending', $this->approvalRow()->status);
        $this->assertSame('2026-12-14 10:20:00', DB::table(Tables::RUN)->where('id', $w['run'])->value('wake_at'));
    }

    // ─── the answer ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_an_approval_wakes_the_run_and_the_workflow_carries_on_exactly_once(): void
    {
        $w = $this->askingWorld();
        $this->assertSame('waiting', $this->go($w['run']));

        (new ApprovalInbox())->decide($this->caller($w['hr'], 'hr_manager'), (int) $this->approvalRow()->id, 'approved', 'Go ahead.');

        $this->assertSame('2026-12-14 10:00:00', DB::table(Tables::RUN)->where('id', $w['run'])->value('wake_at'), 'the decision wakes the run now, it does not wait for the next look');
        $this->assertSame('succeeded', $this->go($w['run']));

        $this->assertSame(['after'], array_column(Fake::$calls, 'step'), 'the step after the question ran, once');
        $step = $this->stepRow($w['run'], 'ask');
        $this->assertSame(Status::STEP_SUCCEEDED, $step->status);
        $this->assertSame('Approved by Asha Rao: "Go ahead."', $step->result);
        $this->assertSame('approved', $this->approvalRow()->status);
        $this->assertSame(Status::RUN_SUCCEEDED, DB::table(Tables::RUN)->where('id', $w['run'])->value('status'));
    }

    public function test_a_rejection_stops_the_workflow_there_and_is_not_counted_as_a_failure(): void
    {
        $w = $this->askingWorld();
        $this->assertSame('waiting', $this->go($w['run']));

        (new ApprovalInbox())->decide($this->caller($w['hr'], 'hr_manager'), (int) $this->approvalRow()->id, 'rejected', 'The budget is closed.');
        $this->assertSame('succeeded', $this->go($w['run']), 'a person saying no is an answer, not an error');

        $this->assertSame([], Fake::$calls, 'nothing after a rejected question may run');
        $step = $this->stepRow($w['run'], 'ask');
        $this->assertSame('Rejected by Asha Rao: "The budget is closed." The workflow stopped here.', $step->result);
        $run = DB::table(Tables::RUN)->where('id', $w['run'])->first();
        $this->assertSame(Status::RUN_SUCCEEDED, $run->status);
        $this->assertStringContainsString('Rejected by Asha Rao', (string) $run->summary);
        $this->assertSame(Status::ACTIVE, DB::table(Tables::AUTOMATION)->where('id', $w['automation'])->value('status'), 'rejections must never pause the workflow the way failures do');
        $this->assertSame(0, DB::table(Tables::STEP)->where('run_id', $w['run'])->where('step_key', 'after')->count(), 'the later step has no row at all');
    }

    public function test_the_same_question_cannot_be_decided_twice(): void
    {
        $w = $this->askingWorld();
        $this->go($w['run']);
        $id = (int) $this->approvalRow()->id;
        $inbox = new ApprovalInbox();

        $inbox->decide($this->caller($w['hr'], 'hr_manager'), $id, 'approved', null);

        $this->expectException(AutomationConflict::class);
        $inbox->decide($this->caller($w['hr'], 'hr_manager'), $id, 'rejected', 'Changed my mind.');
    }

    // ─── who is asked ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_named_person_is_asked_as_that_person_and_not_as_a_role(): void
    {
        $admin = $this->person('administrator');
        $head = $this->person('department_head');
        $automation = $this->workflow(['steps' => [$this->ask('ask', 'user:' . $head['id']), $this->step('after')]], ['owner_user_id' => $admin['id']]);
        $run = $this->queueRun($automation);

        $this->assertSame('waiting', $this->go($run));

        $row = $this->approvalRow();
        $this->assertSame('user', $row->approver_role);
        $this->assertSame($head['id'], (int) $row->approver_user_id);
        $this->assertSame('Asha Rao', $row->approver_user_name);
        $this->assertSame('Waiting for Asha Rao to decide.', $this->stepRow($run, 'ask')->result, 'a named person is shown by name');
    }

    public function test_the_manager_of_the_person_the_run_is_about_is_asked(): void
    {
        $admin = $this->person('administrator');
        $manager = $this->person('reporting_manager');
        $employee = $this->person('employee', [], self::T, ['reporting_manager_id' => $manager['id']]);
        $automation = $this->workflow(['steps' => [$this->ask('ask', 'subject_manager'), $this->step('after')]], ['owner_user_id' => $admin['id']]);
        $run = $this->queueRun($automation, ['subject_user_id' => $employee['id']]);

        $this->assertSame('waiting', $this->go($run));

        $this->assertSame($manager['id'], (int) $this->approvalRow()->approver_user_id);
    }

    public function test_nobody_holding_the_role_fails_the_run_in_plain_words_and_opens_nothing(): void
    {
        $admin = $this->person('administrator');
        $automation = $this->workflow(['steps' => [$this->ask('ask', 'role:hr_manager'), $this->step('after')]], ['owner_user_id' => $admin['id']]);
        $run = $this->queueRun($automation);

        $this->assertSame('failed', $this->go($run));

        $this->assertSame('Nobody holds the role "hr_manager" in this organisation.', DB::table(Tables::RUN)->where('id', $run)->value('reason'));
        $this->assertSame(0, DB::table(self::APPROVALS)->count(), 'a question nobody can answer must not be left open');
        $this->assertSame(Status::STEP_FAILED, $this->stepRow($run, 'ask')->status);
    }

    // ─── reminders ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_reminder_the_old_sweep_stamped_becomes_one_in_app_reminder_and_not_two(): void
    {
        $w = $this->askingWorld(['remind_after_hours' => 2]);
        $this->go($w['run']);
        $row = $this->approvalRow();
        $this->assertSame(2, (int) $row->sla_hours);
        $this->assertSame('remind', $row->on_breach);

        // What `approvals:escalate` does to a step that waited too long: it stamps the time and writes no message.
        $this->tick('+3 hours');
        DB::table(self::APPROVALS)->where('id', $row->id)->update(['reminded_at' => Utc::str($this->now)]);
        $this->assertSame('waiting', $this->go($w['run']));
        $this->tick('+10 minutes');
        $this->assertSame('waiting', $this->go($w['run']));

        $this->assertSame(1, DB::table('g2g_notification')->where('event_type', 'automation.approval_reminder')->where('user_id', $w['hr']['id'])->count());
        $this->assertSame('Reminder: waiting for your decision: Approve the purchase', DB::table('g2g_notification')->where('event_type', 'automation.approval_reminder')->value('subject'));
    }

    public function test_no_reminder_is_asked_for_means_no_clock_on_the_request(): void
    {
        $w = $this->askingWorld();
        $this->go($w['run']);

        $row = $this->approvalRow();
        $this->assertSame('none', $row->on_breach);
        $this->assertTrue($row->sla_hours === null || (int) $row->sla_hours === 0);
    }

    // ─── when the run ends some other way ────────────────────────────────────────────────────────────────────────────────────────────

    public function test_cancelling_a_waiting_run_withdraws_its_question(): void
    {
        $w = $this->askingWorld();
        $this->go($w['run']);

        (new AutomationService(ProviderRegistry::shared()))->cancelRun($this->caller($w['admin'], 'administrator'), $w['run']);

        $this->assertSame('skipped', $this->approvalRow()->status, 'nobody may be asked to decide something that no longer exists');
        $this->assertSame([], (new ApprovalInbox())->for($this->caller($w['hr'], 'hr_manager'))['items']);
    }

    public function test_archiving_the_workflow_withdraws_the_questions_of_its_waiting_runs(): void
    {
        $w = $this->askingWorld();
        $this->go($w['run']);

        (new AutomationService(ProviderRegistry::shared()))->archive($this->caller($w['admin'], 'administrator'), $w['automation']);

        $this->assertSame('skipped', $this->approvalRow()->status);
    }

    public function test_two_approval_steps_in_one_run_are_two_separate_questions(): void
    {
        $admin = $this->person('administrator');
        $hr = $this->person('hr_manager');
        $head = $this->person('department_head');
        $automation = $this->workflow(['steps' => [$this->ask('first', 'role:hr_manager', 'Budget'), $this->ask('second', 'user:' . $head['id'], 'Final sign-off'), $this->step('after')]], ['owner_user_id' => $admin['id']]);
        $run = $this->queueRun($automation);

        $this->go($run);
        (new ApprovalInbox())->decide($this->caller($hr, 'hr_manager'), (int) $this->approvalRow()->id, 'approved', null);
        $this->assertSame('waiting', $this->go($run), 'the second question opens and the run sleeps again');

        $this->assertSame(2, DB::table(self::APPROVALS)->count());
        $this->assertSame(['Budget', 'Final sign-off'], DB::table(self::APPROVALS)->orderBy('id')->pluck('step_name')->all());
        $this->assertSame([], Fake::$calls);

        (new ApprovalInbox())->decide($this->caller($head, 'department_head'), (int) DB::table(self::APPROVALS)->where('step_name', 'Final sign-off')->value('id'), 'approved', null);
        $this->assertSame('succeeded', $this->go($run));
        $this->assertSame(['after'], array_column(Fake::$calls, 'step'));
    }
}
