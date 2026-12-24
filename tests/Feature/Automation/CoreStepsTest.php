<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Engine\RunExecutor;
use App\Domain\Automation\Registry\ActionContext;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Support\InternalPath;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\TargetResolver;
use App\Domain\Automation\Support\Utc;
use App\Domain\MasterSetup\Areas\TaskPrioritySlaArea;
use App\Domain\MasterSetup\PolicyStore;
use App\Domain\MasterSetup\Scope;
use App\Domain\MasterSetup\Version;
use App\Services\TaskManagement\TaskSla;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Tests\Support\BuildsAutomationWorld;
use Tests\TestCase;

/**
 * The two things every workflow can really do, `notify` and `create_task` (CONTRACT.md section 8), on the real tables.
 *
 * What they must never do: tell anyone outside the product, reach a person who is not an active member of the organisation, send a person to another site, or
 * do it twice because the step ran twice. Every expected value is written by hand from the contract.
 */
class CoreStepsTest extends TestCase
{
    use BuildsAutomationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAutomationWorld();
        $this->buildTaskTables();
    }

    protected function tearDown(): void
    {
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    private function go(int $runId): string
    {
        $executor = new RunExecutor(ProviderRegistry::shared());
        $run = $executor->claim($runId, Utc::now());
        $this->assertNotNull($run, 'the run could not be claimed');

        return $executor->execute($run, Utc::now()->addSeconds(30));
    }

    /** What the executor would hand an action, so a test can call the action a second time exactly as a retry does. */
    private function context(int $automationId, int $runId, string $key): ActionContext
    {
        $a = DB::table(Tables::AUTOMATION)->find($automationId);

        return new ActionContext(
            tenantId: (int) $a->sub_institute_id, automationId: $automationId, runId: $runId, stepKey: 's1', idempotencyKey: $key, runAsUserId: (int) $a->owner_user_id,
            subjectUserId: null, scopeType: (string) $a->scope_type, scopeRef: (int) $a->scope_ref, facts: [], now: Utc::now(), targets: new TargetResolver(),
        );
    }

    /** @param  array<string, mixed>  $params */
    private function runStep(string $type, array $params, array $over = []): array
    {
        $id = $this->workflow(['steps' => [$this->step('s1', $type, $params)]], $over);
        $run = $this->queueRun($id);
        $outcome = $this->go($run);

        return ['automation' => $id, 'run' => $run, 'outcome' => $outcome, 'step' => DB::table(Tables::STEP)->where('run_id', $run)->first()];
    }

    // ─── notify ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_notice_reaches_each_person_in_the_bell_with_the_words_filled_in_and_names_the_event_that_caused_it(): void
    {
        $owner = $this->person('administrator', [], self::T, ['first_name' => 'Asha', 'last_name' => 'Rao']);
        $meera = $this->person('employee', [], self::T, ['first_name' => 'Meera', 'last_name' => 'Shah']);
        $dev = $this->person('employee');

        $made = $this->runStep('notify', ['to' => 'role:employee', 'title' => 'From {{owner_name}}: please review', 'body' => 'Look at it today, {{today}}.', 'link' => '/module/lms'], ['owner_user_id' => $owner['id']]);

        $this->assertSame('succeeded', $made['outcome']);
        $notices = DB::table('g2g_notification')->orderBy('user_id')->get();
        $this->assertSame([$meera['id'], $dev['id']], $notices->pluck('user_id')->map(fn ($id) => (int) $id)->all(), 'the two employees, and not the administrator who wrote it');
        foreach ($notices as $notice) {
            $this->assertSame('From Asha Rao: please review', $notice->subject);
            $this->assertSame('Look at it today, 2026-12-14.', $notice->body);
            $this->assertSame('/module/lms', $notice->action_url);
            $this->assertSame(['inapp', 'automation.notice', 'workflow', 1], [$notice->channel, $notice->event_type, $notice->recipient_reason, (int) $notice->sub_institute_id]);
            $this->assertSame('2026-12-14 10:00:00', $notice->created_at);
        }
        $event = DB::table('g2g_event')->where('id', $notices[0]->event_id)->first();
        $this->assertNotNull($event, 'every notice points at the recorded event that explains it');
        $this->assertSame(['automation.notice', 1], [$event->type, (int) $event->sub_institute_id]);
        $this->assertSame($notices[0]->event_id, $notices[1]->event_id, 'one event for the step, however many people');
        $this->assertSame(2, (int) $made['step']->records_affected);
        $this->assertSame('Told 2 people: "From Asha Rao: please review".', $made['step']->result);
    }

    public function test_a_notice_step_that_runs_again_with_the_same_key_leaves_one_notice_per_person_and_one_event(): void
    {
        $manager = $this->person('manager');
        foreach (range(1, 3) as $i) {
            $this->person('employee', [], self::T, ['reporting_manager_id' => $manager['id']]);
        }
        $id = $this->workflow(['steps' => [$this->step('s1')]], ['scope_type' => 'team', 'scope_ref' => $manager['id'], 'owner_user_id' => $manager['id']]);
        $run = $this->queueRun($id);
        $notify = ProviderRegistry::shared()->action('notify');
        $params = ['to' => 'team', 'title' => 'Weekly check'];

        $first = ($notify->runner)($this->context($id, $run, 'key-one'), $params);
        $again = ($notify->runner)($this->context($id, $run, 'key-one'), $params);

        $this->assertSame(3, $first->records);
        $this->assertSame(3, $again->records, 'it still reports who it covered');
        $this->assertSame(3, DB::table('g2g_notification')->count(), 'a retry after a crash must not tell anyone twice');
        $this->assertSame(1, DB::table('g2g_event')->where('type', 'automation.notice')->count());

        ($notify->runner)($this->context($id, $run, 'key-two'), $params);
        $this->assertSame(6, DB::table('g2g_notification')->count(), 'a different step is a different notice: the guard is not over-broad');
        $this->assertSame(2, DB::table('g2g_event')->where('type', 'automation.notice')->count());
    }

    public function test_a_notice_never_leaves_the_product(): void
    {
        Mail::fake();
        Notification::fake();
        Http::fake();
        $this->person('employee');

        $made = $this->runStep('notify', ['to' => 'role:employee', 'title' => 'Hello', 'body' => 'Body']);

        $this->assertSame('succeeded', $made['outcome']);
        $this->assertSame(1, DB::table('g2g_notification')->count());
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_a_stored_link_that_would_send_a_person_elsewhere_fails_the_run_with_a_plain_sentence_and_writes_nothing(): void
    {
        $this->person('employee');

        // These cannot be saved (the validator refuses them), but a definition can reach the table by another road: the run must refuse them as well.
        foreach (['https://elsewhere.example', '//elsewhere.example', '/\\elsewhere.example', 'javascript:alert(1)', 'module/lms'] as $link) {
            $made = $this->runStep('notify', ['to' => 'role:employee', 'title' => 'Hello', 'link' => $link]);

            $this->assertSame('failed', $made['outcome'], $link);
            $this->assertSame(InternalPath::SENTENCE, $made['step']->error, $link);
            $this->assertSame(InternalPath::SENTENCE, DB::table(Tables::RUN)->where('id', $made['run'])->value('reason'));
        }
        $this->assertSame(0, DB::table('g2g_notification')->count());
    }

    public function test_a_notice_is_never_written_for_a_person_who_has_left(): void
    {
        $stays = $this->person('employee');
        $this->person('employee', [], self::T, ['status' => 0]);
        $this->person('employee', [], self::T, ['deleted_at' => '2026-12-01 00:00:00']);
        $this->person('employee', [], self::T2);

        $made = $this->runStep('notify', ['to' => 'role:employee', 'title' => 'Hello']);

        $this->assertSame('succeeded', $made['outcome']);
        $this->assertSame([$stays['id']], DB::table('g2g_notification')->pluck('user_id')->map(fn ($id) => (int) $id)->all(), 'not the disabled, not the deleted, not another organisation\'s');
    }

    // ─── create_task ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_task_step_puts_a_real_task_in_each_persons_list_once(): void
    {
        $owner = $this->person('administrator', [], self::T, ['first_name' => 'Asha', 'last_name' => 'Rao']);
        $meera = $this->person('employee');
        $dev = $this->person('employee');

        $made = $this->runStep('create_task', ['to' => 'role:employee', 'title' => 'Review the plan from {{owner_name}}', 'description' => 'Details here', 'due_in_days' => 3, 'priority' => 'High'], ['owner_user_id' => $owner['id']]);

        $this->assertSame('succeeded', $made['outcome']);
        $tasks = DB::table('task')->orderBy('task_allocated_to')->get();
        $this->assertCount(2, $tasks);
        $this->assertSame([$meera['id'], $dev['id']], $tasks->pluck('task_allocated_to')->map(fn ($id) => (int) $id)->all());
        foreach ($tasks as $task) {
            $this->assertSame('Review the plan from Asha Rao', $task->task_title);
            $this->assertSame('Details here', $task->task_description);
            $this->assertSame('2026-12-17', $task->task_date, 'three days after the run');
            $this->assertSame(['High', 'PENDING', $owner['id'], 1, '2026'], [$task->task_type, $task->status, (int) $task->task_allocated, (int) $task->sub_institute_id, $task->SYEAR]);
        }
        $this->assertSame(2, (int) $made['step']->records_affected);
        $this->assertSame('Created 2 tasks, due 17 Dec 2026.', $made['step']->result);

        // One idempotency key per person, derived from the step's own key: the contract's sha1(tenant|automation|run|step) and then the person.
        $stepKey = sha1('1|' . $made['automation'] . '|' . $made['run'] . '|s1');
        $keys = DB::table('task_management_idempotency_keys')->orderBy('task_id')->pluck('idempotency_key')->all();
        $this->assertSame([sha1($stepKey . ':' . $meera['id']), sha1($stepKey . ':' . $dev['id'])], $keys);
    }

    public function test_a_task_step_that_runs_again_with_the_same_key_makes_no_second_task(): void
    {
        $owner = $this->person('administrator');
        $this->person('employee');
        $this->person('employee');
        $id = $this->workflow(['steps' => [$this->step('s1')]], ['owner_user_id' => $owner['id']]);
        $run = $this->queueRun($id);
        $task = ProviderRegistry::shared()->action('create_task');
        $params = ['to' => 'role:employee', 'title' => 'Review', 'due_in_days' => 2];

        ($task->runner)($this->context($id, $run, 'key-one'), $params);
        $again = ($task->runner)($this->context($id, $run, 'key-one'), $params);

        $this->assertSame(2, $again->records);
        $this->assertSame(2, DB::table('task')->count(), 'a retry after a crash must not hand anyone the same task twice');
        $this->assertSame(2, DB::table('task_management_idempotency_keys')->count());

        ($task->runner)($this->context($id, $run, 'key-two'), $params);
        $this->assertSame(4, DB::table('task')->count(), 'a different step is different work');
    }

    public function test_a_task_with_only_the_required_fields_uses_the_defaults(): void
    {
        $owner = $this->person('administrator');

        $made = $this->runStep('create_task', ['to' => 'owner', 'title' => 'Just this'], ['owner_user_id' => $owner['id']]);

        $this->assertSame('succeeded', $made['outcome']);
        $task = DB::table('task')->first();
        $this->assertSame(['Created by a workflow.', 'Medium', '2026-12-21'], [$task->task_description, $task->task_type, $task->task_date], 'a week from Monday 14 Dec');
        $this->assertSame('Created 1 task, due 21 Dec 2026.', $made['step']->result);
    }

    // ─── create_task: the four levels and the organisation's own words (Master Setup, Task priority words; the owner's D34) ─────────────

    public function test_a_task_step_keeps_urgent_as_urgent_and_reads_the_organisations_own_word_for_a_level_as_its_key(): void
    {
        (require base_path('database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php'))->up();
        try {
            $owner = $this->person('administrator');
            $levels = ['urgent' => ['label' => 'P1'], 'low' => ['label' => 'Whenever']];
            (new PolicyStore())->append(self::T, TaskSla::AREA, Scope::ORGANISATION, '', Version::SET, (new TaskPrioritySlaArea())->normalise(self::T, ['work_start' => '09:00', 'work_end' => '18:00', 'levels' => $levels]), '2026-12-01', '2026-12-01', null, $owner['id']);
            app(TaskSla::class)->forget();

            // what each word is stored as: the key, always, whatever the person who built the workflow typed (Urgent used to become Medium here)
            foreach (['Urgent' => 'Urgent', 'urgent' => 'Urgent', 'P1' => 'Urgent', 'Whenever' => 'Low', 'High' => 'High'] as $typed => $stored) {
                DB::table('task')->delete();
                $made = $this->runStep('create_task', ['to' => 'owner', 'title' => 'A level', 'priority' => $typed], ['owner_user_id' => $owner['id']]);
                $this->assertSame('succeeded', $made['outcome'], $typed);
                $this->assertSame($stored, DB::table('task')->value('task_type'), $typed);
                $this->assertSame('Created 1 task, due 21 Dec 2026.', $made['step']->result, 'a known word says nothing more');
            }
            $this->assertSame([], DB::table('task')->whereIn('task_type', ['P1', 'Whenever'])->pluck('id')->all(), 'a label is never stored');
        } finally {
            Schema::dropIfExists(PolicyStore::TABLE);
        }
    }

    public function test_a_task_step_with_a_priority_that_is_none_of_them_still_runs_as_medium_and_the_result_says_so(): void
    {
        $owner = $this->person('administrator');
        app(TaskSla::class)->forget();

        $made = $this->runStep('create_task', ['to' => 'owner', 'title' => 'Odd', 'priority' => 'Nope'], ['owner_user_id' => $owner['id']]);

        $this->assertSame('succeeded', $made['outcome']);
        $this->assertSame('Medium', DB::table('task')->value('task_type'));
        $this->assertSame('Created 1 task, due 21 Dec 2026. "Nope" is not a priority of this organisation, so Medium was used.', $made['step']->result);
    }

    public function test_a_task_is_never_given_to_a_person_who_has_left_or_belongs_to_another_organisation(): void
    {
        $stays = $this->person('employee');
        $this->person('employee', [], self::T, ['status' => 0]);
        $this->person('employee', [], self::T2);

        $made = $this->runStep('create_task', ['to' => 'role:employee', 'title' => 'Review']);

        $this->assertSame('succeeded', $made['outcome']);
        $this->assertSame([$stays['id']], DB::table('task')->pluck('task_allocated_to')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(Status::RUN_SUCCEEDED, DB::table(Tables::RUN)->where('id', $made['run'])->value('status'));
    }
}
