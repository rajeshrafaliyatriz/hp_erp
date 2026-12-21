<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Definition\DefinitionValidator;
use App\Domain\Automation\Engine\Tick;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Registry\Providers\CoreProvider;
use App\Domain\Automation\Registry\Providers\ProcessProvider;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAutomationWorld;
use Tests\TestCase;

/**
 * A workflow listening to the Process builder: the two moments it writes (`process.run.completed`, `process.step.attention`) and nothing else of the Process
 * builder is touched. The payload used here is the one ProcessRunEngine::withFacts() writes, read from that code.
 *
 * The world's frozen clock is Monday 14 Dec 2026, 10:00 UTC.
 */
class ProcessProviderTest extends TestCase
{
    use BuildsAutomationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAutomationWorld();
        $this->buildTaskTables();
        ProviderRegistry::useProviders([new CoreProvider(), new ProcessProvider()]);
    }

    protected function tearDown(): void
    {
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $payload */
    private function happen(string $type, int $runId, array $payload, int $tenant = self::T): int
    {
        return app(EventRecorder::class)->record($type, $tenant, 'process_run', $runId, null, $payload, null, null, null, null, null, $this->now->subMinutes(2)->format('Y-m-d H:i:s.v'));
    }

    /** @return array<string, mixed> */
    private function finished(string $process = 'Employee onboarding', string $run = 'Onboarding: Ravi Patel'): array
    {
        return ['process_id' => 5, 'process_name' => $process, 'run_id' => 77, 'run_name' => $run];
    }

    /** A workflow on a process moment that tells its owner, optionally only for one process. */
    private function listener(string $event, ?string $onlyProcess = null): int
    {
        return $this->workflow([
            'trigger' => ['kind' => 'event', 'event' => $event, 'subject' => 'any'],
            'conditions' => $onlyProcess === null ? [] : [['field' => 'process_name', 'op' => '=', 'value' => $onlyProcess]],
            'steps' => [['key' => 'told', 'type' => 'notify', 'when' => [], 'params' => ['to' => 'owner', 'title' => '{{run_name}} is finished', 'body' => 'Please check it.']]],
        ], ['name' => 'Process listener', 'module' => 'task', 'scope_type' => 'tenant']);
    }

    public function test_the_provider_declares_the_two_moments_for_the_task_module_with_no_one_person_as_subject(): void
    {
        $catalogue = ProviderRegistry::shared()->catalogue();
        $triggers = collect($catalogue['triggers'])->keyBy('type');

        $this->assertEqualsCanonicalizing(['process.run.completed', 'process.step.attention'], $triggers->keys()->all());
        $this->assertSame(['task', 'task'], [$triggers['process.run.completed']['module'], $triggers['process.step.attention']['module']]);
        $this->assertSame([false, false], [$triggers['process.run.completed']['has_subject'], $triggers['process.step.attention']['has_subject']], 'a run is about a process, not about one person');
        $this->assertSame(['process_name', 'run_name'], collect($triggers['process.run.completed']['fields'])->pluck('key')->all());
        $this->assertSame(['process_name', 'run_name', 'step_title'], collect($triggers['process.step.attention']['fields'])->pluck('key')->all(), 'the reason is a machine code and is not offered to people');
        $this->assertSame([], collect($catalogue['actions'])->where('module', 'task')->values()->all(), 'no step is offered yet: "Start a process" is not built');
    }

    public function test_the_two_event_names_and_the_facts_are_the_ones_the_process_engine_really_writes(): void
    {
        $engine = file_get_contents(base_path('app/Domain/Process/Engine/ProcessRunEngine.php'));

        $this->assertStringContainsString("'process.run.completed'", $engine);
        $this->assertStringContainsString("'process.step.attention'", $engine);
        foreach (['process_name', 'run_name', 'step_title'] as $fact) {
            $this->assertStringContainsString("'$fact'", $engine, "the engine writes the fact `$fact` that a condition may name");
        }
    }

    public function test_a_finished_process_tells_the_workflows_owner_in_the_name_of_that_run(): void
    {
        $id = $this->listener('process.run.completed');
        $this->happen('process.run.completed', 77, $this->finished());

        $result = (new Tick())->run();

        $this->assertSame([], $result['errors']);
        $run = DB::table(Tables::RUN)->where('automation_id', $id)->first();
        $this->assertSame([Status::RUN_SUCCEEDED, null, 'event'], [$run->status, $run->subject_user_id, $run->trigger_kind], 'the run is about the process run, not about a person');
        $notice = DB::table('g2g_notification')->first();
        $this->assertSame('Onboarding: Ravi Patel is finished', $notice->subject);
    }

    public function test_a_condition_on_the_process_name_lets_only_that_process_through(): void
    {
        $id = $this->listener('process.run.completed', 'Employee onboarding');
        $this->happen('process.run.completed', 77, $this->finished('Employee onboarding'));
        $this->happen('process.run.completed', 78, $this->finished('Expense approval', 'Expenses: October') + ['run_id' => 78]);

        (new Tick())->run();

        $this->assertSame(1, DB::table(Tables::RUN)->where('automation_id', $id)->count(), 'only the onboarding run starts the workflow');
        $this->assertSame('Onboarding: Ravi Patel is finished', DB::table('g2g_notification')->first()->subject);
    }

    public function test_another_organisations_process_never_starts_this_organisations_workflow(): void
    {
        $id = $this->listener('process.run.completed');
        $this->happen('process.run.completed', 91, $this->finished(), self::T + 1);

        (new Tick())->run();

        $this->assertSame(0, DB::table(Tables::RUN)->where('automation_id', $id)->count());
    }

    public function test_a_step_that_needs_attention_can_be_listened_to_by_the_steps_title(): void
    {
        $id = $this->workflow([
            'trigger' => ['kind' => 'event', 'event' => 'process.step.attention', 'subject' => 'any'],
            'conditions' => [['field' => 'step_title', 'op' => '=', 'value' => 'Collect documents']],
            'steps' => [['key' => 'told', 'type' => 'notify', 'when' => [], 'params' => ['to' => 'owner', 'title' => '{{step_title}} has nobody to do it', 'body' => 'Please choose a person.']]],
        ], ['name' => 'Stuck step', 'module' => 'task', 'scope_type' => 'tenant']);
        $this->happen('process.step.attention', 77, $this->finished() + ['step_title' => 'Collect documents', 'reason' => 'assignee_not_active']);
        $this->happen('process.step.attention', 78, $this->finished() + ['step_title' => 'Sign', 'reason' => 'needs_outcome', 'run_id' => 78]);

        (new Tick())->run();

        $this->assertSame(1, DB::table(Tables::RUN)->where('automation_id', $id)->count());
        $this->assertSame('Collect documents has nobody to do it', DB::table('g2g_notification')->first()->subject);
    }

    public function test_a_workflow_on_a_process_moment_saves_for_a_whole_organisation_but_not_as_a_personal_one(): void
    {
        $validator = new DefinitionValidator(ProviderRegistry::shared());
        $definition = ['trigger' => ['kind' => 'event', 'event' => 'process.run.completed', 'subject' => 'any'], 'conditions' => [], 'steps' => [['key' => 'told', 'type' => 'notify', 'when' => [], 'params' => ['to' => 'owner', 'title' => 'Done', 'body' => 'Done.']]]];

        $this->assertSame([], $validator->validate($definition, 'tenant', 'Asia/Kolkata')['errors']);
        $this->assertNotSame([], $validator->validate($definition, 'personal', 'Asia/Kolkata')['errors'], 'a personal workflow cannot listen for events about other people\'s work');
    }

    public function test_the_provider_is_listed_in_the_shipped_config_so_a_real_organisation_is_offered_it(): void
    {
        $shipped = (require base_path('config/automation.php'))['providers'];

        $this->assertContains(ProcessProvider::class, $shipped);
    }
}
