<?php

namespace Tests\Feature;

use App\Services\Platform\ScheduleReader;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * S1 / SCH, the lead's follow-up (7 Dec 2026): the Scheduler screen's data carries `held` and `held_reason` on every task and a `held` count in the summary, so the screen can say
 * "held" without parsing a description. The two tasks held by default are the ones that act for good (leave:escalate, documents:purge-trash); nothing else is held.
 */
class ScheduleReaderHeldFieldsTest extends TestCase
{
    private function data(): array
    {
        Artisan::call('list');   // loads routes/console.php, which registers the schedule

        return app(ScheduleReader::class)->tasks();
    }

    public function test_every_task_says_whether_it_is_held_and_the_two_default_holds_say_why(): void
    {
        $data = $this->data();
        $held = collect($data['tasks'])->where('held', true);

        $this->assertEqualsCanonicalizing(['leave.escalate', 'documents.purge_trash'], $held->pluck('task_key')->all(), 'exactly the two default holds');
        foreach ($held as $task) {
            $this->assertStringContainsString('SCHEDULER_HOLD', (string) $task['held_reason'], "{$task['command']}: the reason says how to release it");
        }

        foreach (collect($data['tasks'])->where('held', false) as $task) {
            $this->assertNull($task['held_reason'], "{$task['command']}: a task that is not held has no reason");
        }

        $this->assertSame(2, $data['summary']['held']);
    }

    public function test_releasing_a_task_by_setting_changes_the_screens_data(): void
    {
        config(['platform_services.scheduler_hold' => []]);
        $data = $this->data();

        $this->assertSame(0, $data['summary']['held']);
        $this->assertSame([], collect($data['tasks'])->where('held', true)->all());
    }
}
