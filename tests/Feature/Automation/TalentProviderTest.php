<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Definition\DefinitionValidator;
use App\Domain\Automation\Engine\Tick;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Registry\Providers\CoreProvider;
use App\Domain\Automation\Registry\Providers\HrmsProvider;
use App\Domain\Automation\Registry\Providers\TalentProvider;
use App\Domain\Automation\Service\Templates;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Services\Events\EventRecorder;
use App\Services\Talent\OnboardingBusyException;
use App\Services\Talent\OnboardingJourneyFactory;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAutomationWorld;
use Tests\TestCase;

/**
 * "Start onboarding for the new hire" (Stage B, step S2): the Talent module's one step, and the two internal facts of the hire trigger that it reads.
 *
 * The factory is a recording fake here, so these tests are about what the STEP reads from the event, what it asks the factory for and what it tells the person; that the
 * real factory makes one journey and never a second, and that the older reactor and this step can run side by side, is OnboardingStepWithReactorTest's.
 *
 * The world's frozen clock is Monday 14 Dec 2026, 10:00 UTC.
 */
class TalentProviderTest extends TestCase
{
    use BuildsAutomationWorld;

    private object $factory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAutomationWorld();
        ProviderRegistry::useProviders([new CoreProvider(), new HrmsProvider(), new TalentProvider()]);

        $this->factory = new class(new EventRecorder()) extends OnboardingJourneyFactory {
            /** @var list<array{0: int, 1: int, 2: mixed}> */
            public array $calls = [];

            /** @var list<array<string, mixed>> */
            public array $answers = [];

            public function fromHire(int $tenant, int $offerId, mixed $departmentId = null): array
            {
                $this->calls[] = [$tenant, $offerId, $departmentId];

                return array_shift($this->answers) ?? ['outcome' => 'created', 'journey' => null, 'reason' => null];
            }
        };
        $this->app->instance(OnboardingJourneyFactory::class, $this->factory);
    }

    protected function tearDown(): void
    {
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $payload */
    private function hired(array $payload, int $tenant = self::T): int
    {
        $hire = $this->person('employee', [], $tenant);

        return app(EventRecorder::class)->record('employee.hired', $tenant, 'employee', $hire['id'], null, $payload, null, null, null, null, null, $this->now->subMinutes(2)->format('Y-m-d H:i:s.v'));
    }

    private function fromTemplate(): int
    {
        $template = (new Templates(ProviderRegistry::shared()))->find('talent.start_onboarding', 'Asia/Kolkata');
        $this->assertNotNull($template);

        return $this->workflow($template['definition'], ['name' => $template['name'], 'module' => $template['module'], 'scope_type' => $template['scope_type']]);
    }

    /** @return array{0: string, 1: string, 2: int} the step's status, its sentence and its records, after one tick */
    private function afterOneTick(int $automation): array
    {
        $result = (new Tick())->run();
        $this->assertSame([], $result['errors']);
        $run = DB::table(Tables::RUN)->where('automation_id', $automation)->first();
        $this->assertNotNull($run, 'the hire started the workflow');
        $step = DB::table(Tables::STEP)->where('run_id', $run->id)->where('step_key', 'start_onboarding')->first();

        return [$run->status . '/' . $step->status, (string) $step->result, (int) $step->records_affected];
    }

    // ─── what the module declares ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_step_is_a_records_step_of_talent_with_nothing_to_fill_in(): void
    {
        $catalogue = ProviderRegistry::shared()->catalogue();
        $step = collect($catalogue['actions'])->firstWhere('key', 'talent.start_onboarding');

        $this->assertSame(['talent', 'records', 'Start onboarding for the new hire', []], [$step['module'], $step['affects'], $step['label'], $step['params']]);
        $this->assertContains('talent', $catalogue['modules']);
    }

    public function test_the_hire_trigger_keeps_its_internal_facts_out_of_the_builder_and_out_of_conditions_and_words(): void
    {
        $trigger = collect(ProviderRegistry::shared()->catalogue()['triggers'])->firstWhere('type', 'employee.hired');
        $this->assertSame(['email'], array_column($trigger['fields'], 'key'), 'the builder is offered the e-mail address and nothing it cannot ask a person to type');

        $validator = new DefinitionValidator(ProviderRegistry::shared());
        $condition = $validator->validate(['trigger' => ['kind' => 'event', 'event' => 'employee.hired', 'subject' => 'any'], 'conditions' => [['field' => 'offer_id', 'op' => '>', 'value' => 0]],
            'steps' => [['key' => 's', 'type' => 'talent.start_onboarding', 'when' => [], 'params' => []]]], 'tenant', 'Asia/Kolkata');
        $this->assertSame('Choose one of the facts this workflow knows about.', $condition['errors']['conditions.0.field'] ?? null, 'nobody can write a rule on an offer number');

        $word = $validator->validate(['trigger' => ['kind' => 'event', 'event' => 'employee.hired', 'subject' => 'any'], 'conditions' => [],
            'steps' => [['key' => 's', 'type' => 'notify', 'when' => [], 'params' => ['to' => 'owner', 'title' => 'Offer {{offer_id}}', 'body' => 'x']]]], 'tenant', 'Asia/Kolkata');
        $this->assertNotSame([], $word['errors'], 'and no {{word}} may name it');
    }

    public function test_only_a_role_or_whole_organisation_workflow_may_use_it(): void
    {
        $validator = new DefinitionValidator(ProviderRegistry::shared());
        $definition = ['trigger' => ['kind' => 'event', 'event' => 'employee.hired', 'subject' => 'any'], 'conditions' => [], 'steps' => [['key' => 's', 'type' => 'talent.start_onboarding', 'when' => [], 'params' => []]]];

        $this->assertSame([], $validator->validate($definition, Status::SCOPE_TENANT, 'Asia/Kolkata')['errors']);
        $this->assertSame([], $validator->validate($definition, Status::SCOPE_ROLE, 'Asia/Kolkata')['errors']);
        foreach ([Status::SCOPE_DEPARTMENT, Status::SCOPE_TEAM] as $scope) {
            $this->assertArrayHasKey('steps.0.type', $validator->validate($definition, $scope, 'Asia/Kolkata')['errors'], $scope . ': it changes shared records, so it is not for a workflow aimed at some people');
        }
    }

    public function test_the_template_is_offered_only_once_the_talent_module_is_installed_and_saves_without_an_edit(): void
    {
        $templates = collect((new Templates(ProviderRegistry::shared()))->all('Asia/Kolkata'))->keyBy('key');
        $this->assertTrue($templates->has('talent.start_onboarding'));
        $template = $templates['talent.start_onboarding'];
        $this->assertSame([], (new DefinitionValidator(ProviderRegistry::shared()))->validate($template['definition'], $template['scope_type'], 'Asia/Kolkata')['errors']);

        ProviderRegistry::useProviders([new CoreProvider(), new HrmsProvider()]);
        $this->assertFalse(collect((new Templates(ProviderRegistry::shared()))->all('Asia/Kolkata'))->pluck('key')->contains('talent.start_onboarding'), 'never shown broken');
    }

    // ─── what the step reads, asks and says ──────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_hire_through_an_offer_starts_the_journey_from_that_offer_and_that_department_and_the_run_says_so(): void
    {
        $automation = $this->fromTemplate();
        $this->hired(['email' => 'ravi@example.org', 'offer_id' => 41, 'department_id' => 7]);

        [$state, $said, $records] = $this->afterOneTick($automation);

        $this->assertSame(['succeeded/succeeded', 'Onboarding was started for the new hire.', 1], [$state, $said, $records]);
        $this->assertSame([[self::T, 41, 7]], $this->factory->calls, 'the organisation of the event, the offer of the payload and the department the hire carries');
    }

    public function test_a_hire_whose_journey_already_exists_makes_nothing_and_says_so(): void
    {
        $this->factory->answers = [['outcome' => 'exists', 'journey' => null, 'reason' => 'already_exists']];
        $automation = $this->fromTemplate();
        $this->hired(['offer_id' => 41, 'department_id' => 7]);

        $this->assertSame(['succeeded/succeeded', 'Onboarding had already been started for this hire, so nothing new was made.', 0], $this->afterOneTick($automation));
    }

    public function test_an_offer_that_is_not_in_this_organisation_is_a_result_not_a_failure(): void
    {
        $this->factory->answers = [['outcome' => 'offer_not_found', 'journey' => null, 'reason' => null]];
        $automation = $this->fromTemplate();
        $this->hired(['offer_id' => 999]);

        $this->assertSame(['succeeded/succeeded', 'The job offer for this hire was not found in this organisation, so no onboarding was started.', 0], $this->afterOneTick($automation));
        $this->assertSame([[self::T, 999, null]], $this->factory->calls, 'no department on the hire is passed as none, not as zero');
    }

    public function test_a_person_added_directly_has_no_offer_so_the_factory_is_never_asked_and_the_run_does_not_fail(): void
    {
        $automation = $this->fromTemplate();
        $this->hired(['email' => 'direct@example.org', 'department_id' => 7]);

        $this->assertSame(['succeeded/succeeded', 'This person was not hired through an accepted job offer (or this workflow did not start from a hire), so there is no onboarding to start.', 0], $this->afterOneTick($automation));
        $this->assertSame([], $this->factory->calls, 'answered before any table is read');
    }

    public function test_a_zero_or_text_offer_id_is_no_offer(): void
    {
        $automation = $this->fromTemplate();
        $this->hired(['offer_id' => 0, 'department_id' => 0]);

        $this->afterOneTick($automation);

        $this->assertSame([], $this->factory->calls);
    }

    public function test_another_organisations_hire_does_not_start_this_organisations_workflow(): void
    {
        $automation = $this->fromTemplate();
        $this->hired(['offer_id' => 41], 2);

        (new Tick())->run();

        $this->assertSame(0, DB::table(Tables::RUN)->where('automation_id', $automation)->count());
        $this->assertSame([], $this->factory->calls);
    }

    public function test_a_failure_of_the_factory_fails_the_step_in_the_runs_history_and_makes_no_claim_of_success(): void
    {
        $this->factory = new class(new EventRecorder()) extends OnboardingJourneyFactory {
            public function fromHire(int $tenant, int $offerId, mixed $departmentId = null): array
            {
                throw new \RuntimeException('the journey could not be written');
            }
        };
        $this->app->instance(OnboardingJourneyFactory::class, $this->factory);
        $automation = $this->fromTemplate();
        $this->hired(['offer_id' => 41]);

        (new Tick())->run();
        $run = DB::table(Tables::RUN)->where('automation_id', $automation)->first();
        $step = DB::table(Tables::STEP)->where('run_id', $run->id)->where('step_key', 'start_onboarding')->first();

        $this->assertNotSame(Status::RUN_SUCCEEDED, $run->status, 'a journey that was not written is never reported as done');
        $this->assertNotSame('succeeded', $step->status);
    }

    public function test_a_busy_offer_lock_makes_the_step_wait_for_a_retry_and_does_not_fail_the_run(): void
    {
        $this->factory = new class(new EventRecorder()) extends OnboardingJourneyFactory {
            public function fromHire(int $tenant, int $offerId, mixed $departmentId = null): array
            {
                throw new OnboardingBusyException('Another process is starting the onboarding of offer 41 at this moment; this attempt waited for it and gave up, and the other process makes the journey.');
            }
        };
        $this->app->instance(OnboardingJourneyFactory::class, $this->factory);
        $automation = $this->fromTemplate();
        $this->hired(['offer_id' => 41]);

        (new Tick())->run();
        $run = DB::table(Tables::RUN)->where('automation_id', $automation)->first();
        $step = DB::table(Tables::STEP)->where('run_id', $run->id)->where('step_key', 'start_onboarding')->first();

        $this->assertSame(Status::STEP_RETRY_WAIT, $step->status, 'a lock held by another process is "ask again a little later", not "failed"');
        $this->assertNotSame(Status::RUN_FAILED, $run->status);
    }
}
