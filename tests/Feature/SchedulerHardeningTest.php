<?php

namespace Tests\Feature;

use App\Services\Platform\ScheduleReader;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The schedule itself (routes/console.php) after the S1 / SCH hardening of 7 Dec 2026. Read in the way `php artisan schedule:list` reads it: the real registered events, no job is run.
 *
 * Which KIND of check this is: a feature test on the registered schedule. It proves what the schedule says, not that a clock runs anywhere, and it starts no command.
 *
 * What is pinned, and why:
 *  - no command is scheduled twice, and every scheduled command is one Artisan really knows (`sync:data` named one that did not exist and failed every night);
 *  - every `withoutOverlapping` has an explicit, short expiry (the default is 24 hours, and a stuck lock then blocks a one-minute job for a day);
 *  - the two held tasks do not start by default, the hold is a setting that can name any catalogued task or none, and everything else is not held;
 *  - the three competency-owned sweeps run at 07:00 India time, the plan scan is on the schedule once, `events:react` carries the e-mail valve options;
 *  - the graph drain is skipped while its table is missing, and the document purge names its own database.
 */
class SchedulerHardeningTest extends TestCase
{
    /** @return \Illuminate\Support\Collection<int, Event> */
    private function events()
    {
        Artisan::call('list');   // loads routes/console.php, which registers the schedule

        return collect(app(Schedule::class)->events());
    }

    private function nameOf(Event $event): string
    {
        // '"php" "artisan" events:react --email=off' -> 'events:react'
        return preg_match('/artisan[\'"]?\s+(?:[\'"])?([a-z0-9:_-]+)/i', (string) $event->command, $m) === 1 ? $m[1] : (string) $event->command;
    }

    private function eventFor(string $name): Event
    {
        $found = $this->events()->filter(fn (Event $e) => $this->nameOf($e) === $name);
        $this->assertCount(1, $found, "{$name} must be scheduled exactly once");

        return $found->first();
    }

    public function test_no_command_is_scheduled_twice_and_every_scheduled_command_exists(): void
    {
        $names = $this->events()->map(fn (Event $e) => $this->nameOf($e))->all();

        // The SAME command with the same arguments twice is a mistake; one command with different arguments is not (`kg:ingest-hr-activity --source=leave` and `--source=payroll` are two
        // entries on purpose, at 03:25 and 03:35), so what must be unique is the whole command line.
        $lines = $this->events()->map(fn (Event $e) => (string) $e->command)->all();
        $this->assertSame(array_values(array_unique($lines)), $lines, 'a command is scheduled twice');
        $known = array_keys(Artisan::all());
        foreach ($names as $name) {
            $this->assertContains($name, $known, "{$name} is scheduled but Artisan has no such command");
        }
        $this->assertNotContains('sync:data', $names);
        $this->assertArrayNotHasKey('sync.data', config('platform_services.tasks'), 'the catalogue entry of the missing command is gone too');
    }

    public function test_every_overlap_lock_has_an_explicit_short_expiry(): void
    {
        $expected = [
            'readiness:recompute' => 120, 'calendar:materialize-recurrences' => 120, 'calendar:fire-reminders' => 15, 'events:project' => 15, 'g2g:graph-drain' => 30,
            'events:react' => 15, 'certifications:scan-expiry' => 120, 'competency:scan-overdue-plans' => 120, 'learning:scan-due-assignments' => 120, 'process-runs:scan-due' => 30,
            'leave:escalate' => 60, 'approvals:escalate' => 60, 'crm:tickets-escalate-sla' => 60, 'signals:connectors:sync-scheduled' => 2, 'documents:purge-trash' => 120,
            'idms:purge-trash' => 120, 'gtm:tick' => 10, 'reports:send-scheduled' => 30, 'opportunities:forecast-snapshot' => 120, 'product-master:check' => 120,
            'ai:sync-modules' => 120, 'group:reap' => 60, 'tasks:sync-crm-assignments' => 30,
            // Workflows and Schedules (CONTRACT.md section 7): the clock job runs inside its own minute, so a lock left behind by a killed tick must not outlive five.
            'automations:tick' => 5,
            // Communication (CONTRACT.md section 8): the delivery clock, also one bounded pass inside its own minute.
            'communications:dispatch' => 5,
            // Added on 8 Dec (b3dd0bde) without being recorded here, which left this test red at HEAD: hourly, so its lock expires after an hour like the other hourly jobs.
            'g2g:eb-crossref-sync' => 60,
            // Competency course autopilot: a pass prepares at most a few draft courses, so a 30-minute lock is generous.
            'ai:competency-course-autopilot' => 30, 'ai:task-role-mapping' => 10,
            // Social agent clock (29 Dec 2026): one bounded pass inside its own minute, like social:publish-due.
            'social:agent-tick' => 10,
            // Outbox health alert (28 Dec 2026): a fast read-only check every five minutes, so a lock left by a killed run must not outlive two runs.
            'g2g:graph-outbox-health-alert' => 10,
            // Added between 25 and 29 Dec without being written down here, which left this test red at HEAD: the daily Enterprise Brain loads and the push (one hour, the house rule for a
            // daily job that runs a few minutes), `social:publish-due` (one bounded pass inside its own minute, like social:agent-tick), the three audit jobs (five-minute jobs 10, the nightly
            // verify 30) and the two Talent sweeps (fifteen-minute jobs 30).
            'kg:ingest-connector-sources' => 60, 'kg:ingest-jobrole-postings' => 60, 'kg:ingest-hr-activity' => 60, 'g2g:push-competency-relationships-to-eb' => 60,
            'social:publish-due' => 10, 'audit:seal' => 10, 'audit:verify' => 30, 'audit:spool-drain' => 10, 'talent:interview-sweep' => 30, 'talent:assessment-sweep' => 30,
        ];
        $seen = [];

        foreach ($this->events() as $event) {
            if (! $event->withoutOverlapping) {
                continue;
            }
            $name = $this->nameOf($event);
            $seen[] = $name;
            $this->assertArrayHasKey($name, $expected, "{$name}: no expected expiry is written down for this overlap lock");
            $this->assertSame($expected[$name], $event->expiresAt, "{$name}: the overlap lock must expire in {$expected[$name]} minutes, not the framework's 1440");
        }

        // A command registered twice with different arguments (`kg:ingest-hr-activity`) is one name here.
        $this->assertEqualsCanonicalizing(array_keys($expected), array_values(array_unique($seen)), 'a job lost or gained its overlap lock');
    }

    public function test_nothing_closes_the_doors_of_an_exit_by_itself(): void
    {
        // The owner's rule of 31 Dec 2026: a person stays until an administrator removes them. The command that CAN close the doors is a tool to read and run by hand; no scheduler entry,
        // no catalogue entry and no setting on a server can start it.
        foreach ($this->events() as $event) {
            $this->assertStringNotContainsString('exit:apply-access-doors', (string) $event->command, 'the exit doors job must not be on the schedule');
        }
        $this->assertArrayNotHasKey('exit.apply_access_doors', (array) config('platform_services.tasks'), 'and not in the catalogue of scheduled tasks');
        $this->assertNotContains('exit.apply_access_doors', (array) config('platform_services.scheduler_hold'));
        $this->assertTrue(class_exists(\App\Console\Commands\ExitApplyAccessDoorsCommand::class), 'the command itself stays, for a person to read its dry run');
    }

    public function test_the_two_held_tasks_do_not_start_by_default_and_nothing_else_is_held(): void
    {
        // the two permanent ones. (The job of the two doors of an exit is not held, it is not scheduled at all: see test_nothing_closes_the_doors_of_an_exit_by_itself.)
        $this->assertSame(['leave.escalate', 'documents.purge_trash'], config('platform_services.scheduler_hold'));

        foreach ($this->events() as $event) {
            $name = $this->nameOf($event);
            $held = in_array($name, ['leave:escalate', 'documents:purge-trash'], true);

            // the table guards are tested on their own; this loop is about the hold
            if (in_array($name, ['g2g:graph-drain', 'g2g:graph-outbox-health-alert', 'opportunities:forecast-snapshot', 'product-master:check', 'g2g:eb-crossref-sync', 'automations:tick', 'communications:dispatch', 'audit:seal', 'audit:verify', 'audit:spool-drain'], true)) {
                continue;
            }
            $this->assertSame(! $held, $event->filtersPass(app()), "{$name}: " . ($held ? 'held, so it must be skipped' : 'not held, so it must be allowed to start'));
        }
    }

    public function test_the_audit_seal_and_verify_are_inert_until_the_key_and_the_seal_table_exist(): void
    {
        $seal = $this->eventFor('audit:seal');
        $verify = $this->eventFor('audit:verify');

        config(['audit.seal.hmac_key' => null]);
        $this->assertFalse(Schema::hasTable('g2g_audit_seal'));
        $this->assertFalse($seal->filtersPass(app()), 'no key and no table: skipped, not failed every five minutes');
        $this->assertFalse($verify->filtersPass(app()));

        config(['audit.seal.hmac_key' => 'a-test-key-that-exists-only-in-this-test']);
        $this->assertFalse($seal->filtersPass(app()), 'a key without the seal table is still skipped');
        $this->assertFalse($verify->filtersPass(app()));

        Schema::create('g2g_audit_seal', function ($t) {
            $t->bigIncrements('id');
        });
        $this->assertTrue($seal->filtersPass(app()), 'key and table: it may start');
        $this->assertTrue($verify->filtersPass(app()));

        config(['audit.seal.hmac_key' => null]);
        $this->assertFalse($seal->filtersPass(app()), 'a table without the key is skipped too');
    }

    public function test_the_hold_is_a_setting_naming_any_task_or_none(): void
    {
        $escalate = $this->eventFor('leave:escalate');
        $purge = $this->eventFor('documents:purge-trash');
        $approvals = $this->eventFor('approvals:escalate');

        config(['platform_services.scheduler_hold' => ['documents.purge_trash']]);
        $this->assertTrue($escalate->filtersPass(app()), 'released: leave:escalate may start');
        $this->assertFalse($purge->filtersPass(app()), 'still held');

        config(['platform_services.scheduler_hold' => []]);
        $this->assertTrue($purge->filtersPass(app()), 'both released');

        config(['platform_services.scheduler_hold' => ['approvals.escalate']]);
        $this->assertFalse($approvals->filtersPass(app()), 'any catalogued task can be held');
        $this->assertTrue($escalate->filtersPass(app()));
    }

    public function test_the_scheduler_screens_data_says_a_task_is_held_and_why(): void
    {
        $tasks = collect(app(ScheduleReader::class)->tasks()['tasks'])->keyBy('command');

        foreach (['leave:escalate', 'documents:purge-trash'] as $command) {
            $description = (string) $tasks[$command]['description'];
            $this->assertStringContainsString('HELD', $description, $command);
            $this->assertStringContainsString('SCHEDULER_HOLD', $description, "{$command}: it says how to release it");
        }
        $this->assertStringNotContainsString('HELD', (string) $tasks['approvals:escalate']['description'] ?? '', 'a task that is not held does not say so');
    }

    public function test_the_competency_sweeps_run_daily_at_seven_india_time_and_the_plan_scan_is_scheduled(): void
    {
        foreach (['certifications:scan-expiry', 'competency:scan-overdue-plans'] as $name) {
            $event = $this->eventFor($name);
            $this->assertSame('0 7 * * *', $event->expression, $name);
            $this->assertSame('Asia/Kolkata', (string) $event->timezone, "{$name}: 07:00 India time, not 07:00 UTC");
            $this->assertTrue($event->onOneServer);
            // In the background everywhere but on Windows, where TaskRunLedger::track() turns it off on purpose (a background entry freezes schedule:run on a Windows host).
            $this->assertSame(! windows_os(), $event->runInBackground, "{$name}: background on Linux, inline on Windows");
        }
        $this->assertStringContainsString('--within-days=30', (string) $this->eventFor('competency:scan-overdue-plans')->command, 'a first run announces the last 30 days, not months of backlog');
        $this->assertSame('30 7 * * *', $this->eventFor('learning:scan-due-assignments')->expression, 'another team\'s job keeps its time');
        $this->assertNotSame('Asia/Kolkata', (string) $this->eventFor('learning:scan-due-assignments')->timezone);
    }

    public function test_events_react_carries_the_email_valve_and_runs_once_every_ten_minutes(): void
    {
        $event = $this->eventFor('events:react');

        $this->assertSame('*/10 * * * *', $event->expression);
        $this->assertStringContainsString('--email=off', (string) $event->command);
        $this->assertStringContainsString('--max-age-days=7', (string) $event->command);
    }

    public function test_the_graph_drain_is_skipped_while_its_table_is_missing_and_runs_once_it_exists(): void
    {
        $event = $this->eventFor('g2g:graph-drain');

        $this->assertFalse(Schema::hasTable('g2g_graph_outbox'));
        $this->assertFalse($event->filtersPass(app()), 'no outbox table on this database: skipped, not failed every minute');

        Schema::create('g2g_graph_outbox', function ($t) {
            $t->bigIncrements('id');
        });
        $this->assertTrue($event->filtersPass(app()));
    }

    public function test_the_workflow_clock_runs_every_minute_in_the_foreground_and_waits_for_its_table(): void
    {
        $event = $this->eventFor('automations:tick');

        $this->assertSame('* * * * *', $event->expression);
        $this->assertFalse($event->runInBackground, 'a background entry is closed by schedule:finish, which never reports on the Windows machines: its ledger row would stay open for ever');
        $this->assertTrue($event->onOneServer);
        $this->assertSame('automations.tick', collect(config('platform_services.tasks'))->search(fn ($t) => ($t['command'] ?? null) === 'automations:tick'), 'catalogued, so the System jobs screen can name it');

        $this->assertFalse(Schema::hasTable('g2g_automation_run'));
        $this->assertFalse($event->filtersPass(app()), 'a host that has not run the migration yet skips the clock instead of failing every minute');

        Schema::create('g2g_automation_run', function ($t) {
            $t->bigIncrements('id');
        });
        $this->assertTrue($event->filtersPass(app()));
    }

    public function test_the_document_purge_names_its_own_database_and_still_executes(): void
    {
        $command = (string) $this->eventFor('documents:purge-trash')->command;

        $this->assertStringContainsString('--execute', $command);
        $this->assertStringContainsString('--database=' . config('database.default'), $command, 'without it the command purges the dev AND the live database from whichever host runs it');
    }

    public function test_the_catalogue_describes_the_jobs_that_message_people_and_each_command_once(): void
    {
        $tasks = config('platform_services.tasks');
        $commands = array_column($tasks, 'command');

        $this->assertSame(array_values(array_unique($commands)), $commands, 'two catalogue entries name one command');
        foreach (['gtm.tick' => 'gtm:tick', 'reports.send_scheduled' => 'reports:send-scheduled', 'calendar.fire_reminders' => 'calendar:fire-reminders', 'documents.purge_trash' => 'documents:purge-trash'] as $key => $command) {
            $this->assertSame($command, $tasks[$key]['command'] ?? null, $key);
            $this->eventFor($command);
        }
        foreach (config('platform_services.scheduler_hold') as $key) {
            $this->assertArrayHasKey($key, $tasks, "{$key} is held but is not a catalogued task");
        }
    }
}
