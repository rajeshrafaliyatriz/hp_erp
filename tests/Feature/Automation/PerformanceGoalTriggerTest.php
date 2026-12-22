<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Engine\Tick;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Registry\Providers\CoreProvider;
use App\Domain\Automation\Registry\Providers\TalentProvider;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAutomationWorld;
use Tests\TestCase;

/**
 * A workflow listening to the Performance centre: `performance_goal.changed`, which PerformanceGoalController already writes when a goal is saved (with `user_id`,
 * `title`, `status`) or removed (with nothing else). The Performance back end was not changed for this; the payloads below are the controller's own, read from
 * recordGoalFact() and destroy().
 *
 * The world's frozen clock is Monday 14 Dec 2026, 10:00 UTC.
 */
class PerformanceGoalTriggerTest extends TestCase
{
    use BuildsAutomationWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAutomationWorld();
        $this->buildTaskTables();
        ProviderRegistry::useProviders([new CoreProvider(), new TalentProvider()]);
    }

    protected function tearDown(): void
    {
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $payload */
    private function happen(int $goalId, array $payload, int $tenant = self::T): int
    {
        return app(EventRecorder::class)->record('performance_goal.changed', $tenant, 'goal', $goalId, null, $payload, null, null, null, null, null, $this->now->subMinutes(2)->format('Y-m-d H:i:s.v'));
    }

    /** The payload of a saved goal, as the controller writes it. @return array<string, mixed> */
    private function saved(int $userId, string $status, string $title = 'Close 20 deals', int $tenant = self::T): array
    {
        return ['action' => 'upsert', 'user_id' => $userId, 'competency_id' => null, 'title' => $title, 'status' => $status, 'sub_institute_id' => $tenant];
    }

    /** A workflow that tells its owner, only for a goal with the given status. */
    private function listener(string $status = 'achieved'): int
    {
        return $this->workflow([
            'trigger' => ['kind' => 'event', 'event' => 'performance_goal.changed', 'subject' => 'any'],
            'conditions' => [['field' => 'status', 'op' => '=', 'value' => $status]],
            'steps' => [['key' => 'told', 'type' => 'notify', 'when' => [], 'params' => ['to' => 'owner', 'title' => '{{subject_name}}: {{title}}', 'body' => 'A goal was saved.']]],
        ], ['name' => 'Goal listener', 'module' => 'talent', 'scope_type' => 'tenant']);
    }

    public function test_talent_declares_the_goal_moment_about_the_person_whose_goal_it_is(): void
    {
        $trigger = collect(ProviderRegistry::shared()->catalogue()['triggers'])->firstWhere('type', 'performance_goal.changed');

        $this->assertNotNull($trigger);
        $this->assertSame(['talent', true], [$trigger['module'], $trigger['has_subject']]);
        $this->assertSame(['status', 'title'], collect($trigger['fields'])->pluck('key')->all());
        $status = collect($trigger['fields'])->firstWhere('key', 'status');
        $this->assertSame(['enum', ['draft', 'active', 'achieved', 'partially_achieved', 'missed', 'cancelled']], [$status['type'], $status['options']]);
    }

    public function test_the_event_name_the_payload_keys_and_the_status_words_are_the_ones_the_performance_controller_really_uses(): void
    {
        $controller = file_get_contents(base_path('app/Http/Controllers/Api/Performance/PerformanceGoalController.php'));

        $this->assertStringContainsString("'performance_goal.changed'", $controller);
        foreach (['user_id', 'title', 'status', 'upsert', 'remove'] as $word) {
            $this->assertStringContainsString("'$word'", $controller, "the controller writes `$word`");
        }
        $this->assertStringContainsString('draft,active,achieved,partially_achieved,missed,cancelled', $controller, 'the status words offered are the ones a goal can have');
    }

    public function test_an_achieved_goal_starts_the_workflow_about_the_person_and_names_the_goal(): void
    {
        $person = $this->person('employee', [], self::T, ['first_name' => 'Ravi', 'last_name' => 'Patel']);
        $id = $this->listener('achieved');
        $this->happen(8, $this->saved($person['id'], 'achieved'));

        $result = (new Tick())->run();

        $this->assertSame([], $result['errors']);
        $run = DB::table(Tables::RUN)->where('automation_id', $id)->first();
        $this->assertSame([Status::RUN_SUCCEEDED, $person['id'], 'event'], [$run->status, (int) $run->subject_user_id, $run->trigger_kind], 'the run is about the person whose goal it is');
        $this->assertSame('Ravi Patel: Close 20 deals', DB::table('g2g_notification')->first()->subject);
    }

    public function test_a_goal_with_another_status_and_a_removed_goal_leave_a_status_limited_workflow_alone(): void
    {
        $person = $this->person('employee');
        $id = $this->listener('achieved');
        $this->happen(8, $this->saved($person['id'], 'active'));
        $this->happen(9, ['action' => 'remove']);

        (new Tick())->run();

        $this->assertSame(0, DB::table(Tables::RUN)->where('automation_id', $id)->count(), 'neither an active goal nor a removal has the status the workflow waits for');
    }

    public function test_another_organisations_goal_never_starts_this_organisations_workflow(): void
    {
        $other = $this->person('employee', [], self::T + 1);
        $id = $this->listener('achieved');
        $this->happen(10, $this->saved($other['id'], 'achieved', 'Their goal', self::T + 1), self::T + 1);

        (new Tick())->run();

        $this->assertSame(0, DB::table(Tables::RUN)->where('automation_id', $id)->count());
    }
}
