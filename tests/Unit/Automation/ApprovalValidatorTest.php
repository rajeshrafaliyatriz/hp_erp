<?php

namespace Tests\Unit\Automation;

use App\Domain\Automation\Approval\ApprovalSteps;
use App\Domain\Automation\Definition\DefinitionValidator;
use App\Domain\Automation\Definition\Summary;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Registry\Providers\CoreProvider;
use Tests\Support\AutomationFakeProvider;
use Tests\TestCase;

/**
 * The `approval` step before it can be switched on, and the sentence a person reads for it (Stage B, S1). Pure: no database. The sentences are pinned because the
 * builder shows them next to the field exactly as written.
 */
class ApprovalValidatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ProviderRegistry::useProviders([new CoreProvider(), new AutomationFakeProvider()]);
    }

    protected function tearDown(): void
    {
        ProviderRegistry::flush();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $params @return array{errors: array<string, string>, definition: array<string, mixed>, modules: list<string>} */
    private function check(array $params, string $scope = 'tenant'): array
    {
        $step = ['key' => 'ask', 'type' => 'approval', 'params' => $params];

        return (new DefinitionValidator(ProviderRegistry::shared()))->validate(['trigger' => ['kind' => 'manual'], 'steps' => [$step]], $scope, 'Asia/Kolkata');
    }

    public function test_a_question_to_a_role_with_a_title_is_valid_and_comes_back_normalised(): void
    {
        $result = $this->check(['to' => 'role:hr_manager', 'title' => 'Approve the purchase']);

        $this->assertSame([], $result['errors']);
        $params = $result['definition']['steps'][0]['params'];
        $this->assertSame('role:hr_manager', $params['to']);
        $this->assertSame('Approve the purchase', $params['title']);
        $this->assertSame(0, $params['remind_after_hours'], 'no reminder unless one is asked for');
        $this->assertSame([], $result['modules'], 'a core step belongs to no module, like notify and wait');
    }

    public function test_who_decides_is_a_person_a_role_or_somebody_relative_to_the_person_the_run_is_about(): void
    {
        foreach (['role:hr_manager', 'user:12', 'subject_manager', 'subject_department_head'] as $to) {
            $this->assertSame([], $this->check(['to' => $to, 'title' => 'Approve'])['errors'], $to);
        }
    }

    public function test_a_group_or_the_workflows_own_owner_cannot_be_the_decider(): void
    {
        $sentence = 'An approval is decided by one named person, by a role, or by the manager or department head of the person the workflow is about.';

        foreach (['owner', 'subject', 'team', 'department'] as $to) {
            $this->assertSame($sentence, $this->check(['to' => $to, 'title' => 'Approve'], 'tenant')['errors']['steps.0.params.to'] ?? null, $to . ' must be refused');
        }
    }

    public function test_the_title_is_needed_and_who_decides_is_needed(): void
    {
        $errors = $this->check(['to' => 'role:hr_manager'])['errors'];
        $this->assertSame('What they are asked is needed.', $errors['steps.0.params.title']);

        $errors = $this->check(['title' => 'Approve'])['errors'];
        $this->assertSame('Who decides is needed.', $errors['steps.0.params.to']);
    }

    public function test_the_reminder_is_between_none_and_thirty_days(): void
    {
        $this->assertSame([], $this->check(['to' => 'role:hr_manager', 'title' => 'T', 'remind_after_hours' => 720])['errors']);
        $this->assertArrayHasKey('steps.0.params.remind_after_hours', $this->check(['to' => 'role:hr_manager', 'title' => 'T', 'remind_after_hours' => 721])['errors']);
        $this->assertArrayHasKey('steps.0.params.remind_after_hours', $this->check(['to' => 'role:hr_manager', 'title' => 'T', 'remind_after_hours' => -1])['errors']);
    }

    public function test_a_personal_workflow_cannot_ask_somebody_else_to_decide(): void
    {
        $this->assertArrayHasKey('steps.0.params.to', $this->check(['to' => 'role:hr_manager', 'title' => 'Approve'], 'personal')['errors'], 'a personal workflow may only reach its owner');
    }

    public function test_a_role_the_product_does_not_have_is_refused(): void
    {
        $this->assertArrayHasKey('steps.0.params.to', $this->check(['to' => 'role:made_up_role', 'title' => 'Approve'])['errors']);
    }

    // ─── the words ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_sentence_says_who_is_asked_the_way_a_person_says_it(): void
    {
        $say = fn (string $to) => Summary::sentence(['trigger' => ['kind' => 'manual'], 'steps' => [['key' => 'ask', 'type' => 'approval', 'params' => ['to' => $to, 'title' => 'T']]]], ProviderRegistry::shared());

        $this->assertSame('When someone presses Run, ask an HR manager to approve.', $say('role:hr_manager'), 'one of the role decides, so it is not "everyone who is"');
        $this->assertSame('When someone presses Run, ask their manager to approve.', $say('subject_manager'));
        $this->assertSame('When someone presses Run, ask one named person to approve.', $say('user:12'));
    }

    public function test_the_registry_tells_the_builder_which_words_may_decide_so_it_never_offers_one_the_server_refuses(): void
    {
        $registry = ProviderRegistry::shared()->action('approval');
        $to = $registry->param('to');

        $this->assertSame(['user', 'role', 'subject_manager', 'subject_department_head'], $to->options, 'the same four words the validator enforces');
        $this->assertSame(ApprovalSteps::DECIDER_WORDS, $to->toArray()['options'], 'and they travel to the screen in the field\'s options');
        foreach ($to->options as $word) {
            $this->assertTrue(ApprovalSteps::deciderAllowed($word), $word);
        }
    }

    public function test_the_decider_words_are_exactly_these_four(): void
    {
        $this->assertTrue(ApprovalSteps::deciderAllowed('role:hr_manager'));
        $this->assertTrue(ApprovalSteps::deciderAllowed('user:5'));
        $this->assertTrue(ApprovalSteps::deciderAllowed('subject_manager'));
        $this->assertTrue(ApprovalSteps::deciderAllowed('subject_department_head'));
        foreach (['owner', 'subject', 'team', 'department', '', 'everyone'] as $to) {
            $this->assertFalse(ApprovalSteps::deciderAllowed($to), "'$to'");
        }
    }
}
