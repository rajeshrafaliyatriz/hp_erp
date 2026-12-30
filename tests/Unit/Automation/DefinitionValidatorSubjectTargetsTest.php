<?php

namespace Tests\Unit\Automation;

use App\Domain\Automation\Definition\DefinitionValidator;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Registry\Providers\CoreProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AutomationFakeProvider;
use Tests\TestCase;

/**
 * "The person it is about", their manager and their department head, in a workflow that has no such person (D8 of the S4 plan).
 *
 * A schedule, a button and an event about a group start runs that are about nobody in particular, so a step aimed at one of those three words can only be refused when the run
 * starts: the clock writes a failed run, in a sentence, at three in the morning. The validator now says it when the workflow is built, under the step's own field, so the builder
 * shows it beside the step. A personal workflow is the one place where "the person it is about" is always somebody: its owner. Pure: no database.
 */
class DefinitionValidatorSubjectTargetsTest extends TestCase
{
    private const SCHEDULE = ['kind' => 'schedule', 'rule' => ['freq' => 'daily', 'interval' => 1, 'time' => '09:00', 'tz' => 'Asia/Kolkata', 'start' => '2026-12-01']];

    private const SENTENCES = [
        'subject' => 'This workflow does not start from one particular person, so "the person it is about" has no one to point to. Choose someone else to reach.',
        'subject_manager' => 'This workflow does not start from one particular person, so "their manager" has no one to point to. Choose someone else to reach.',
        'subject_department_head' => 'This workflow does not start from one particular person, so "their department head" has no one to point to. Choose someone else to reach.',
    ];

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

    /** @param  array<string, mixed>  $trigger @return array<string, string> */
    private function errors(array $trigger, string $to, string $scope = 'tenant', int $steps = 1): array
    {
        $step = fn (int $i) => ['key' => 's' . ($i + 1), 'type' => 'notify', 'params' => ['to' => $i === $steps - 1 ? $to : 'owner', 'title' => 'Hello']];

        return (new DefinitionValidator(ProviderRegistry::shared()))->validate(['trigger' => $trigger, 'steps' => array_map($step, range(0, $steps - 1))], $scope, 'Asia/Kolkata')['errors'];
    }

    /** @return array<string, array{0: array<string, mixed>}> the three ways a run can start that are about nobody in particular */
    public static function triggersWithNoPerson(): array
    {
        return [
            'by hand' => [['kind' => 'manual']],
            'on a schedule' => [self::SCHEDULE],
            'an event about a group' => [['kind' => 'event', 'event' => 'test.no_person', 'subject' => 'any']],
        ];
    }

    #[DataProvider('triggersWithNoPerson')]
    public function test_the_three_words_are_refused_beside_the_step_when_nobody_in_particular_starts_the_run(array $trigger): void
    {
        foreach (self::SENTENCES as $word => $sentence) {
            foreach (['tenant', 'role'] as $scope) {
                $this->assertSame(['steps.0.params.to' => $sentence], $this->errors($trigger, $word, $scope), "$word in a $scope workflow");
            }
        }
        // the departments' own workflows may use all three words too
        if ($trigger['kind'] !== 'event') {
            $this->assertSame(['steps.0.params.to' => self::SENTENCES['subject_manager']], $this->errors($trigger, 'subject_manager', 'department'));
        }
    }

    public function test_the_error_belongs_to_the_step_that_has_the_word_and_to_no_other(): void
    {
        $errors = $this->errors(['kind' => 'manual'], 'subject_manager', 'tenant', 3);

        $this->assertSame(['steps.2.params.to'], array_keys($errors), 'the third step names "their manager": the first two (aimed at the owner) are fine');
    }

    public function test_the_same_words_are_fine_when_the_event_names_a_person(): void
    {
        $event = ['kind' => 'event', 'event' => 'test.thing_happened', 'subject' => 'any'];

        foreach (['subject', 'subject_manager', 'subject_department_head'] as $word) {
            foreach (['tenant', 'role', 'department'] as $scope) {
                $this->assertSame([], $this->errors($event, $word, $scope), "$word in a $scope workflow about a person");
            }
        }
    }

    public function test_a_personal_workflow_is_always_about_its_owner_so_the_person_it_is_about_is_fine_there(): void
    {
        foreach ([['kind' => 'manual'], self::SCHEDULE] as $trigger) {
            $this->assertSame([], $this->errors($trigger, 'subject', 'personal'), 'a personal run is about the owner');
        }
        // "their manager" is not a word a personal workflow may use at all: that old sentence stays, and the new one is not piled on top of it
        $this->assertSame(
            ['steps.0.params.to' => 'Choose who this reaches. A personal workflow can only reach the people it is allowed to.'],
            $this->errors(['kind' => 'manual'], 'subject_manager', 'personal'),
        );
    }

    public function test_the_words_that_do_not_need_a_person_are_never_refused_for_lack_of_one(): void
    {
        foreach (['owner', 'role:hr_manager', 'user:12'] as $to) {
            foreach ([['kind' => 'manual'], self::SCHEDULE] as $trigger) {
                $this->assertSame([], $this->errors($trigger, $to), $to);
            }
        }
        $this->assertSame([], $this->errors(self::SCHEDULE, 'department', 'department'), 'the department is reached through the workflow\'s own department, not through a person');
    }

    public function test_a_trigger_with_a_problem_of_its_own_gets_no_second_complaint_about_the_person(): void
    {
        $this->assertSame(['trigger.event' => 'That event is not one this workflow can start from.'], $this->errors(['kind' => 'event', 'event' => 'made.up'], 'subject_manager'));
        $this->assertSame(['trigger.kind' => 'Choose how this workflow starts: by hand, when something happens, or on a schedule.'], $this->errors([], 'subject_manager'));
    }
}
