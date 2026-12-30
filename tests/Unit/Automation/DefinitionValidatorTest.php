<?php

namespace Tests\Unit\Automation;

use App\Domain\Automation\Definition\DefinitionValidator;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Registry\Providers\CoreProvider;
use Tests\Support\AutomationFakeProvider;
use Tests\TestCase;

/**
 * What a workflow definition must be before it can be switched on (CONTRACT.md section 4), and the plain sentence each refusal gives. The validator is pure, so
 * these tests need no database; they pin the sentences because the builder shows them next to the field exactly as written.
 */
class DefinitionValidatorTest extends TestCase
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

    /**
     * @param  array<string, mixed>  $definition
     * @return array{errors: array<string, string>, definition: array<string, mixed>, modules: list<string>}
     */
    private function check(array $definition, string $scope = 'tenant'): array
    {
        return (new DefinitionValidator(ProviderRegistry::shared()))->validate($definition, $scope, 'Asia/Kolkata');
    }

    /** @return array<string, mixed> */
    private function notify(array $params = [], array $step = []): array
    {
        return $step + ['key' => 's1', 'type' => 'notify', 'params' => $params + ['to' => 'owner', 'title' => 'Hello']];
    }

    /** @return array<string, mixed> */
    private function manual(array ...$steps): array
    {
        return ['trigger' => ['kind' => 'manual'], 'steps' => $steps ?: [$this->notify()]];
    }

    public function test_a_good_workflow_has_no_problems_and_comes_back_normalised(): void
    {
        $result = $this->check($this->manual($this->notify(['body' => 'Body'], ['key' => '', 'when' => []])));

        $this->assertSame([], $result['errors']);
        $this->assertSame('s1', $result['definition']['steps'][0]['key'], 'a step with no name gets one');
        $this->assertSame([], $result['definition']['conditions']);
        $this->assertSame(['retries' => 3, 'overlap' => 'skip', 'misfire' => 'fire_once', 'misfire_grace_min' => 60, 'pause_after_failures' => 5], $result['definition']['settings']);
        $this->assertSame([], $result['modules']);
    }

    // ─── the trigger ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_trigger_must_be_chosen_and_an_event_must_exist(): void
    {
        $this->assertSame('Choose how this workflow starts: by hand, when something happens, or on a schedule.', $this->check(['steps' => [$this->notify()]])['errors']['trigger.kind']);
        $this->assertSame('Choose what has to happen for this workflow to start.', $this->check(['trigger' => ['kind' => 'event'], 'steps' => [$this->notify()]])['errors']['trigger.event']);
        $this->assertSame('That event is not one this workflow can start from.', $this->check(['trigger' => ['kind' => 'event', 'event' => 'made.up'], 'steps' => [$this->notify()]])['errors']['trigger.event']);
        $this->assertSame([], $this->check(['trigger' => ['kind' => 'event', 'event' => 'test.thing_happened'], 'steps' => [$this->notify(['to' => 'subject'])]])['errors']);
    }

    public function test_an_event_that_is_not_about_a_person_cannot_start_a_workflow_about_people(): void
    {
        $def = ['trigger' => ['kind' => 'event', 'event' => 'test.no_person'], 'steps' => [$this->notify()]];

        foreach (['personal', 'team', 'department'] as $scope) {
            $this->assertStringContainsString('not about one particular person', $this->check($def, $scope)['errors']['trigger.event'] ?? '', $scope);
        }
        $this->assertArrayNotHasKey('trigger.event', $this->check($def, 'tenant')['errors']);
        $this->assertArrayNotHasKey('trigger.event', $this->check($def, 'role')['errors']);
    }

    public function test_listening_for_events_about_the_owner_alone_is_a_personal_workflow_thing(): void
    {
        $def = ['trigger' => ['kind' => 'event', 'event' => 'test.thing_happened', 'subject' => 'self'], 'steps' => [$this->notify()]];

        $this->assertArrayNotHasKey('trigger.subject', $this->check($def, 'personal')['errors']);
        $this->assertSame('Only a personal workflow can listen for events about the owner alone.', $this->check($def, 'tenant')['errors']['trigger.subject']);
    }

    public function test_a_schedule_rule_that_is_wrong_is_reported_per_field_in_the_builders_words(): void
    {
        $errors = $this->check(['trigger' => ['kind' => 'schedule', 'rule' => ['freq' => 'sometimes', 'time' => '9am', 'start' => 'tomorrow']], 'steps' => [$this->notify()]])['errors'];

        $this->assertArrayHasKey('trigger.rule.freq', $errors);
        $this->assertArrayHasKey('trigger.rule.time', $errors);
        $this->assertArrayHasKey('trigger.rule.start', $errors);
        foreach (['freq', 'time', 'start'] as $field) {
            $this->assertMatchesRegularExpression('/\.$/', $errors["trigger.rule.$field"], 'one sentence');
        }
    }

    public function test_a_good_schedule_takes_the_organisations_zone_when_none_is_given(): void
    {
        $result = $this->check(['trigger' => ['kind' => 'schedule', 'rule' => ['freq' => 'weekly', 'byweekday' => ['MO'], 'time' => '09:00', 'start' => '2026-12-14']], 'steps' => [$this->notify()]]);

        $this->assertSame([], $result['errors']);
        $this->assertSame('Asia/Kolkata', $result['definition']['trigger']['rule']['tz']);
    }

    // ─── conditions ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_condition_may_only_name_a_fact_the_trigger_supplies(): void
    {
        $event = ['kind' => 'event', 'event' => 'test.thing_happened'];

        $this->assertSame([], $this->check(['trigger' => $event, 'conditions' => [['field' => 'amount', 'op' => '>', 'value' => 100]], 'steps' => [$this->notify()]])['errors']);
        $errors = $this->check(['trigger' => $event, 'conditions' => [['field' => 'colour', 'op' => '=', 'value' => 'red']], 'steps' => [$this->notify()]])['errors'];
        $this->assertSame('Choose one of the facts this workflow knows about.', $errors['conditions.0.field']);
        $this->assertSame('Choose how to compare.', $this->check(['trigger' => $event, 'conditions' => [['field' => 'amount', 'op' => 'about']], 'steps' => [$this->notify()]])['errors']['conditions.0.op']);
        $this->assertSame('Enter the value to compare with.', $this->check(['trigger' => $event, 'conditions' => [['field' => 'amount', 'op' => '=']], 'steps' => [$this->notify()]])['errors']['conditions.0.value']);
        $this->assertSame('Enter a number.', $this->check(['trigger' => $event, 'conditions' => [['field' => 'amount', 'op' => '>', 'value' => 'lots']], 'steps' => [$this->notify()]])['errors']['conditions.0.value']);
        $this->assertSame([], $this->check(['trigger' => $event, 'conditions' => [['field' => 'title', 'op' => 'is_empty']], 'steps' => [$this->notify()]])['errors'], 'is_empty needs no value');
    }

    public function test_a_manual_workflow_can_only_test_the_built_in_facts(): void
    {
        $this->assertSame([], $this->check(['trigger' => ['kind' => 'manual'], 'conditions' => [['field' => 'now', 'op' => '>', 'value' => '2026-01-01']], 'steps' => [$this->notify()]])['errors']);
        $this->assertArrayHasKey('conditions.0.field', $this->check(['trigger' => ['kind' => 'manual'], 'conditions' => [['field' => 'amount', 'op' => '>', 'value' => 1]], 'steps' => [$this->notify()]])['errors']);
    }

    public function test_at_most_ten_conditions(): void
    {
        $conditions = array_fill(0, 11, ['field' => 'now', 'op' => '>', 'value' => '2026-01-01']);

        $this->assertSame('A workflow can have at most 10 conditions.', $this->check(['trigger' => ['kind' => 'manual'], 'conditions' => $conditions, 'steps' => [$this->notify()]])['errors']['conditions']);
    }

    // ─── steps ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_there_must_be_a_step_and_not_too_many(): void
    {
        $this->assertSame('Add at least one step: what should happen?', $this->check(['trigger' => ['kind' => 'manual'], 'steps' => []])['errors']['steps']);

        $many = array_map(fn ($i) => $this->notify([], ['key' => "s$i"]), range(1, 13));
        $this->assertSame('A workflow can have at most 12 steps.', $this->check(['trigger' => ['kind' => 'manual'], 'steps' => $many])['errors']['steps']);
    }

    public function test_step_names_must_be_unique_and_tidy(): void
    {
        $errors = $this->check($this->manual($this->notify([], ['key' => 'same']), $this->notify([], ['key' => 'same']), $this->notify([], ['key' => 'Bad Name!'])))['errors'];

        $this->assertSame('Two steps have the same name.', $errors['steps.1.key']);
        $this->assertSame('A step\'s name may use lower-case letters, digits and underscores only.', $errors['steps.2.key']);
    }

    public function test_an_unknown_step_and_an_unknown_parameter_are_refused(): void
    {
        $errors = $this->check($this->manual(['key' => 'a', 'type' => 'launch_rocket', 'params' => []], $this->notify(['colour' => 'red'], ['key' => 'b']), ['key' => 'c', 'type' => '', 'params' => []]))['errors'];

        $this->assertSame('That is not something this workflow can do.', $errors['steps.0.type']);
        $this->assertSame('This step does not take "colour".', $errors['steps.1.params.colour']);
        $this->assertSame('Choose what this step does.', $errors['steps.2.type']);
    }

    public function test_required_parameters_and_their_limits(): void
    {
        $errors = $this->check($this->manual($this->notify(['title' => '', 'to' => ''], ['key' => 'a']), $this->notify(['title' => str_repeat('x', 161)], ['key' => 'b'])))['errors'];

        $this->assertSame('Title is needed.', $errors['steps.0.params.title']);
        $this->assertSame('Who to tell is needed.', $errors['steps.0.params.to']);
        $this->assertSame('Title can be at most 160 characters.', $errors['steps.1.params.title']);
    }

    public function test_a_numbers_range_and_an_enums_choices_are_enforced_and_defaults_fill_in(): void
    {
        $task = fn (array $p, string $key = 's1') => ['key' => $key, 'type' => 'create_task', 'params' => $p + ['to' => 'owner', 'title' => 'T']];

        $errors = $this->check($this->manual($task(['due_in_days' => 400], 'a'), $task(['priority' => 'Whenever'], 'b'), $task(['due_in_days' => 'soon'], 'c')))['errors'];
        $this->assertSame('Due in (days) must be between 0 and 365.', $errors['steps.0.params.due_in_days']);
        // Urgent became a valid word on 23 Dec 2026 (the four levels of a Task priority), so the enum is proved with a word that is none of them.
        $this->assertSame('Choose one of: Low, Medium, High, Urgent.', $errors['steps.1.params.priority']);
        $this->assertSame('Due in (days) must be a number.', $errors['steps.2.params.due_in_days']);

        $ok = $this->check($this->manual($task([])));
        $this->assertSame([], $ok['errors']);
        $this->assertSame(7, $ok['definition']['steps'][0]['params']['due_in_days'], 'the default is filled in');
        $this->assertSame('Medium', $ok['definition']['steps'][0]['params']['priority']);
    }

    public function test_a_task_title_may_not_be_longer_than_the_column_that_stores_it(): void
    {
        $task = fn (int $length) => $this->check($this->manual(['key' => 's1', 'type' => 'create_task', 'params' => ['to' => 'owner', 'title' => str_repeat('x', $length)]]))['errors']['steps.0.params.title'] ?? null;

        $this->assertNull($task(191));
        $this->assertSame('Task can be at most 191 characters.', $task(192), '`task`.`task_title` is 191 wide: a longer one would be refused by a strict database, or cut by a lax one');
    }

    public function test_the_words_in_a_text_must_be_ones_the_workflow_can_supply(): void
    {
        $event = ['kind' => 'event', 'event' => 'test.thing_happened'];

        $this->assertSame([], $this->check(['trigger' => $event, 'steps' => [$this->notify(['title' => 'Hello {{subject_name}}, {{title}} ({{amount}}) on {{today}}', 'to' => 'subject'])]])['errors']);
        $bad = $this->check(['trigger' => $event, 'steps' => [$this->notify(['title' => 'Hello {{colour}}', 'to' => 'subject'])]])['errors']['steps.0.params.title'];
        $this->assertStringStartsWith('{{colour}} is not available in this workflow. You can use:', $bad);
        $this->assertStringContainsString('{{subject_name}}', $bad, 'it says what IS available');
    }

    public function test_the_screen_a_notice_opens_must_be_inside_the_product(): void
    {
        $sentence = 'Enter an address inside the product, starting with a single "/", for example /module/lms.';
        $link = fn (string $value) => $this->check($this->manual($this->notify(['link' => $value])))['errors']['steps.0.params.link'] ?? null;

        // A notice from the product must never send a person out of it: another site, a protocol-relative address (also written with a backslash), a script.
        foreach (['https://elsewhere.example/x', '//elsewhere.example', '/\\elsewhere.example', 'javascript:alert(1)', 'module/lms', '/has space', "/line\nbreak", '/a://b'] as $bad) {
            $this->assertSame($sentence, $link($bad), $bad);
        }
        foreach (['/module/lms', '/platform-services/workflow?module=lms&tab=runs', '/'] as $good) {
            $this->assertNull($link($good), $good);
        }
        $this->assertNull($link(''), 'the link is optional');
    }

    public function test_who_a_step_may_reach_depends_on_the_scope(): void
    {
        $team = $this->notify(['to' => 'team']);

        $this->assertArrayHasKey('steps.0.params.to', $this->check($this->manual($team), 'personal')['errors']);
        $this->assertArrayHasKey('steps.0.params.to', $this->check($this->manual($team), 'department')['errors']);
        $this->assertArrayNotHasKey('steps.0.params.to', $this->check($this->manual($team), 'team')['errors']);
        $this->assertArrayNotHasKey('steps.0.params.to', $this->check($this->manual($this->notify(['to' => 'role:hr_manager'])), 'tenant')['errors']);
        $this->assertArrayHasKey('steps.0.params.to', $this->check($this->manual($this->notify(['to' => 'role:wizard'])), 'tenant')['errors']);
    }

    public function test_a_step_that_changes_shared_records_needs_a_role_or_organisation_workflow(): void
    {
        $changes = ['key' => 's1', 'type' => 'test.change_records', 'params' => ['to' => 'owner']];
        $message = 'A personal, team or department workflow can only act on the people it is aimed at. This step changes shared records, so it needs a role or whole-organisation workflow.';

        foreach (['team', 'department'] as $scope) {
            $this->assertSame($message, $this->check($this->manual($changes), $scope)['errors']['steps.0.type'], $scope);
        }
        $this->assertArrayNotHasKey('steps.0.type', $this->check($this->manual($changes), 'tenant')['errors']);
        $this->assertArrayNotHasKey('steps.0.type', $this->check($this->manual($changes), 'role')['errors']);
    }

    public function test_a_personal_workflow_may_only_use_the_core_steps(): void
    {
        $other = ['key' => 's1', 'type' => 'test.lms_only', 'params' => ['to' => 'owner']];

        $this->assertSame('A personal workflow can only remind you or give you tasks. This step belongs to another module.', $this->check($this->manual($other), 'personal')['errors']['steps.0.type']);
        $this->assertSame([], $this->check($this->manual($this->notify()), 'personal')['errors']);
    }

    public function test_the_modules_a_workflow_uses_are_reported(): void
    {
        $result = $this->check($this->manual($this->notify([], ['key' => 'a']), ['key' => 'b', 'type' => 'test.lms_only', 'params' => ['to' => 'owner']]));

        $this->assertSame(['lms'], $result['modules'], 'the core steps belong to no module');
    }

    // ─── waiting ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_wait_needs_a_whole_number_and_at_most_thirty_days(): void
    {
        $wait = fn (array $p, string $key) => ['key' => $key, 'type' => 'wait', 'params' => $p];

        $errors = $this->check($this->manual($wait(['amount' => 0, 'unit' => 'hours'], 'a'), $wait(['amount' => 31, 'unit' => 'days'], 'b'), $wait(['amount' => 2, 'unit' => 'fortnights'], 'c'), $this->notify([], ['key' => 'd'])))['errors'];

        $this->assertSame('Enter how long to wait, as a whole number of 1 or more.', $errors['steps.0.params.amount']);
        $this->assertSame('A workflow can wait at most 30 days.', $errors['steps.1.params.amount']);
        $this->assertSame('Choose minutes, hours or days.', $errors['steps.2.params.unit']);
        $this->assertSame([], $this->check($this->manual($wait(['amount' => 30, 'unit' => 'days'], 'a'), $this->notify([], ['key' => 'd'])))['errors'], 'exactly thirty days is allowed');
    }

    // ─── settings ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_settings_are_checked_and_fall_back_to_safe_values(): void
    {
        $result = $this->check($this->manual($this->notify()) + ['settings' => ['retries' => 9, 'overlap' => 'whenever', 'misfire' => 'panic', 'misfire_grace_min' => 5000, 'pause_after_failures' => -1]]);

        $this->assertSame(['settings.retries', 'settings.overlap', 'settings.misfire', 'settings.misfire_grace_min', 'settings.pause_after_failures'], array_keys($result['errors']));
        $this->assertSame(['retries' => 3, 'overlap' => 'skip', 'misfire' => 'fire_once', 'misfire_grace_min' => 60, 'pause_after_failures' => 5], $result['definition']['settings']);
    }

    public function test_catching_up_on_missed_runs_is_refused_together_with_skipping_overlaps(): void
    {
        $contradiction = $this->check($this->manual($this->notify()) + ['settings' => ['misfire' => 'catch_up', 'overlap' => 'skip']])['errors'];
        $this->assertSame('To catch up on missed runs, let runs overlap or wait behind the last one. "Skip" would drop all but the first.', $contradiction['settings.overlap']);

        $this->assertSame([], $this->check($this->manual($this->notify()) + ['settings' => ['misfire' => 'catch_up', 'overlap' => 'allow']])['errors']);
        $this->assertSame([], $this->check($this->manual($this->notify()) + ['settings' => ['misfire' => 'catch_up', 'overlap' => 'queue_one']])['errors']);
    }
}
