<?php

namespace Tests\Feature;

use App\Services\Platform\ScheduleReader;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * THE SWEEP ON THE SCHEDULE (Talent interviewer programme, wave 3, 26 Dec 2026, slice S6): `talent:interview-sweep` is registered in routes/console.php like its neighbours (through
 * TaskRunLedger::track, with an explicit overlap lock, on one server) and described in the platform's task catalogue under its own key, so the Scheduler screen can name it and a hold can stop it
 * without an edit. It is NOT in SchedulerPreflightCommand (a file of the other work in the tree), and it is not held by default: a host without the interview migrations simply has nothing to do.
 * SchedulerHardeningTest pins the overlap expiry of every job (30 minutes for this one: the house rule of the routes/console.php header, fifteen-minute jobs 30); this file pins the rest of what is specific to the sweep.
 */
class InterviewSweepScheduleTest extends TestCase
{
    private function sweep(): Event
    {
        Artisan::call('list');   // loads routes/console.php, which registers the schedule

        $found = collect(app(Schedule::class)->events())->filter(fn (Event $e) => str_contains((string) $e->command, 'talent:interview-sweep'));
        $this->assertCount(1, $found, 'scheduled exactly once');

        return $found->first();
    }

    public function test_it_runs_every_fifteen_minutes_on_one_server_with_a_short_lock_and_a_command_artisan_knows(): void
    {
        $event = $this->sweep();

        $this->assertSame('*/15 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(30, $event->expiresAt, 'the house rule of the routes/console.php header: a fifteen-minute job holds its lock for 30 minutes at most');
        $this->assertTrue($event->onOneServer);
        // like its neighbours: in the background where that works (TaskRunLedger::track switches it off on Windows)
        $this->assertSame(! windows_os(), $event->runInBackground);
        $this->assertArrayHasKey('talent:interview-sweep', Artisan::all());
        $this->assertStringNotContainsString('--dry-run', (string) $event->command, 'the scheduled run is the real one');
    }

    public function test_it_is_catalogued_under_its_own_key_is_not_held_and_the_scheduler_screen_describes_it(): void
    {
        $tasks = config('platform_services.tasks');

        $this->assertSame('talent:interview-sweep', $tasks['talent.interview_sweep']['command'] ?? null);
        $this->assertFalse($tasks['talent.interview_sweep']['tenant_scoped'], 'one pass covers every organisation: the screen offers no per-organisation schedule');
        $this->assertNotContains('talent.interview_sweep', config('platform_services.scheduler_hold'), 'not held: on a host without the migrations the command says it has nothing to do');
        $this->assertTrue($this->sweep()->filtersPass(app()));

        // the Scheduler screen joins the schedule to the catalogue by the command's name, so it can name the job and say it is estate-wide
        $line = collect(app(ScheduleReader::class)->tasks()['tasks'])->keyBy('command')['talent:interview-sweep'];
        $this->assertSame(['talent.interview_sweep', 'Interview scorecard reminders', false, false], [$line['task_key'], $line['label'], $line['tenant_scoped'], $line['held']]);
        $this->assertSame("One pass covers every organisation together; each reminder is judged on its own organisation's clock.", $line['estate_reason']);

        $description = (string) $tasks['talent.interview_sweep']['description'];
        $this->assertStringContainsString('Every 15 minutes', $description);
        $this->assertStringContainsString('between 08:00 and 20:00', $description);
        $this->assertStringContainsString('at most 7', $description);
        $this->assertStringContainsString('It never settles an interview.', $description);
        $this->assertStringNotContainsString('HELD', $description, 'a task that is not held does not say so');
    }

    public function test_the_other_clock_of_the_platform_is_untouched(): void
    {
        $source = (string) file_get_contents(base_path('app/Console/Commands/SchedulerPreflightCommand.php'));

        $this->assertStringNotContainsString('interview-sweep', $source, 'the preflight command is another session\'s file and is not part of this');
    }
}
