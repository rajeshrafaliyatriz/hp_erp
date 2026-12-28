<?php

namespace Tests\Feature\Talent;

use App\Services\Platform\ScheduleReader;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * THE SWEEPER ON THE SCHEDULE (Talent interviewer programme, wave 4, 26 Dec 2026, slice S7b): `talent:assessment-sweep` is registered in routes/console.php like its neighbours (through
 * TaskRunLedger::track, with an explicit overlap lock, on one server, every fifteen minutes) and described in the platform's task catalogue under its own key, so the Scheduler screen can name it and a
 * hold can stop it without an edit. It is NOT in SchedulerPreflightCommand (a file of the other work in the tree), and it is not held by default: a host without the rounds migration simply has nothing to do.
 *
 * SchedulerHardeningTest pins the overlap expiry of every job (30 minutes for this one: the house rule of the routes/console.php header, fifteen-minute jobs 30); this file pins the rest of what is
 * specific to the sweeper, and the expiry too, because that test stops at the first command it does not know (three of its tests are red on the branch before this slice, for another team's jobs).
 */
class AssessmentSweepScheduleTest extends TestCase
{
    private function sweep(): Event
    {
        Artisan::call('list');   // loads routes/console.php, which registers the schedule

        $found = collect(app(Schedule::class)->events())->filter(fn (Event $e) => str_contains((string) $e->command, 'talent:assessment-sweep'));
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
        $this->assertArrayHasKey('talent:assessment-sweep', Artisan::all());
        $this->assertStringNotContainsString('--dry-run', (string) $event->command, 'the scheduled run is the real one');
    }

    public function test_it_is_the_only_scheduled_command_of_that_name_and_the_interview_sweep_is_still_there_beside_it(): void
    {
        Artisan::call('list');
        $names = collect(app(Schedule::class)->events())->map(fn (Event $e) => (string) $e->command)->all();

        $this->assertCount(1, array_filter($names, fn (string $command) => str_contains($command, 'talent:assessment-sweep')));
        $this->assertCount(1, array_filter($names, fn (string $command) => str_contains($command, 'talent:interview-sweep')), 'the sweep of the wave before is untouched');
    }

    public function test_it_is_catalogued_under_its_own_key_is_not_held_and_the_scheduler_screen_describes_it(): void
    {
        $tasks = config('platform_services.tasks');

        $this->assertSame('talent:assessment-sweep', $tasks['talent.assessment_sweep']['command'] ?? null);
        $this->assertFalse($tasks['talent.assessment_sweep']['tenant_scoped'], 'one pass covers every organisation: the screen offers no per-organisation schedule');
        $this->assertNotContains('talent.assessment_sweep', config('platform_services.scheduler_hold'), 'not held: on a host without the migration the command says it has nothing to do');
        $this->assertTrue($this->sweep()->filtersPass(app()));

        // the Scheduler screen joins the schedule to the catalogue by the command's name, so it can name the job and say it is estate-wide
        $line = collect(app(ScheduleReader::class)->tasks()['tasks'])->keyBy('command')['talent:assessment-sweep'];
        $this->assertSame(['talent.assessment_sweep', 'Close timed tests nobody handed in', false, false], [$line['task_key'], $line['label'], $line['tenant_scoped'], $line['held']]);
        $this->assertSame('One pass covers every organisation together; each test is closed inside its own organisation.', $line['estate_reason']);

        $description = (string) $tasks['talent.assessment_sweep']['description'];
        $this->assertStringContainsString('Every 15 minutes', $description);
        $this->assertStringContainsString('more than 5 minutes ago', $description);
        $this->assertStringContainsString('nobody is rejected', $description);
        $this->assertStringContainsString('It sends no e-mail and no notice.', $description);
        $this->assertStringNotContainsString('HELD', $description, 'a task that is not held does not say so');
    }

    public function test_every_catalogued_command_is_still_named_once_and_the_catalogue_has_no_second_entry_for_it(): void
    {
        $tasks = config('platform_services.tasks');
        $commands = array_column($tasks, 'command');

        $this->assertSame(1, count(array_keys($commands, 'talent:assessment-sweep', true)), 'two catalogue entries name one command');
        $this->assertSame('talent.assessment_sweep', array_search('talent:assessment-sweep', array_map(fn ($task) => $task['command'] ?? null, $tasks), true));
    }

    public function test_the_other_clock_of_the_platform_is_untouched(): void
    {
        $source = (string) file_get_contents(base_path('app/Console/Commands/SchedulerPreflightCommand.php'));

        $this->assertStringNotContainsString('assessment-sweep', $source, 'the preflight command is another session\'s file and is not part of this');
    }

    public function test_the_scheduler_hardening_test_pins_the_overlap_expiry_of_this_job(): void
    {
        $source = (string) file_get_contents(base_path('tests/Feature/SchedulerHardeningTest.php'));

        $this->assertStringContainsString("'talent:assessment-sweep' => 30", $source, 'its pin is in the list of every overlap lock');
    }
}
