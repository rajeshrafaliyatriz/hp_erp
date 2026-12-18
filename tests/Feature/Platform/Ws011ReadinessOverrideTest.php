<?php

namespace Tests\Feature\Platform;

use App\Services\Platform\ScheduleReader;
use App\Services\Platform\TenantTaskSchedule;
use App\Services\Readiness\ReadinessGateRecomputer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * WS-011: the Scheduler screen let an organisation switch `readiness.recompute` off or give it another time, and saved the choice, but `readiness:recompute` never asked
 * anybody (only `leave:escalate` asked `TenantTaskSchedule`). Live holds one such saved choice.
 *
 * WHAT HONOURING IT MEANS HERE, AND WHY NOT "EXACTLY LIKE LEAVE":
 *
 * `leave:escalate` runs every HOUR and each organisation's own expression decides whether a pass is theirs (`TenantTaskSchedule::dueTenants`, which looks back one hour).
 * `readiness:recompute` runs ONCE A DAY at 02:00, on purpose (its "sustained periods" count whole days). Asked the same way, an organisation that moved it to 04:30 would be
 * skipped by every 02:00 pass for ever: the one outcome worse than ignoring the choice (pinned below, so nobody "completes the job" by copying leave). A once-a-day pass cannot
 * be moved for one organisation without running it more often, and running it more often would advance the counters more than once a day. So:
 *
 *   - OFF is honoured, like leave: an automatic pass leaves out an organisation that switched it off; `--tenant=N` (what Run now passes) runs it anyway, like leave's.
 *   - a different TIME is refused at save, in a sentence, for any task whose shipped schedule is less often than hourly; the screen's data says `retimable: false`; a time that
 *     an older screen already saved is not shown as the effective one and does not stop the task. Nothing stored is deleted.
 *
 * Which KIND of check this is: feature tests of the real command (its recomputer replaced by a recording copy) and of the real routes, middleware and tokens, on the in-memory
 * database. They do not prove anything about a clock: no scheduler runs here.
 */
class Ws011ReadinessOverrideTest extends TestCase
{
    use BuildsPlatformFixWorld;

    /** @var array{id: int, profile: int, h: array<string, string>} */
    private array $admin;

    private object $recomputer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildPlatformFixWorld();
        Schema::create('tenant_readiness_gate', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id');
            $t->string('gate_key');
            $t->string('state');
        });

        $this->admin = $this->person('administrator', ['hrms' => ['view']]);
        $this->recomputer = new class extends ReadinessGateRecomputer {
            /** @var list<int> */
            public array $recomputed = [];

            public function recompute(int $tenant): array
            {
                $this->recomputed[] = $tenant;

                return [];
            }

            public function tenantsToRecompute(): array
            {
                return [1, 2, 3];
            }
        };
        $this->app->instance(ReadinessGateRecomputer::class, $this->recomputer);

        Artisan::call('list');   // loads routes/console.php, which registers the schedule
    }

    protected function tearDown(): void
    {
        $this->tearDownPlatformFixWorld();
        parent::tearDown();
    }

    /** An override row exactly as the screen saves it. @param  array<string, mixed>  $over */
    private function override(int $tenant, array $over = []): void
    {
        DB::table('g2g_platform_scheduled_tasks')->insert($over + ['sub_institute_id' => $tenant, 'task_key' => 'readiness.recompute', 'minute' => '0', 'hour' => '2', 'day' => '*', 'month' => '*',
            'day_of_week' => '*', 'disabled' => 0, 'updated_by' => 'Test (1)', 'created_at' => now(), 'updated_at' => now()]);
    }

    /** One automatic pass, as the scheduler starts it. */
    private function pass(array $options = []): string
    {
        $this->recomputer->recomputed = [];
        $code = Artisan::call('readiness:recompute', $options + ['--quiet-summary' => true]);
        $output = Artisan::output();   // read once: the buffer is emptied by reading it
        $this->assertSame(0, $code, $output);

        return $output;
    }

    private function line(string $taskKey = 'readiness.recompute', int $tenant = self::T): array
    {
        return collect(app(ScheduleReader::class)->tasks($tenant)['tasks'])->firstWhere('task_key', $taskKey);
    }

    // ─── the command ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_with_no_override_every_organisation_is_recomputed_on_every_pass(): void
    {
        $this->pass();

        $this->assertSame([1, 2, 3], $this->recomputer->recomputed);
    }

    public function test_an_organisation_that_switched_it_off_is_left_out_of_the_automatic_pass_and_the_others_are_not(): void
    {
        $this->override(2, ['disabled' => 1, 'minute' => '*', 'hour' => '*']);   // exactly what the screen's "switch off" stores

        $output = $this->pass();

        $this->assertSame([1, 3], $this->recomputer->recomputed);
        $this->assertStringContainsString('2 tenant(s) ok', $output);
        $this->assertStringContainsString('1 switched off', $output, 'the totals say that somebody was left out');
    }

    public function test_a_saved_time_does_not_stop_a_once_a_day_pass_for_that_organisation(): void
    {
        $this->override(2, ['minute' => '30', 'hour' => '4']);

        $this->pass();

        $this->assertSame([1, 2, 3], $this->recomputer->recomputed, 'it still runs: the time of a once-a-day pass is not the organisation\'s to move');
    }

    public function test_leaves_hourly_window_would_have_skipped_that_organisation_on_every_pass_for_ever(): void
    {
        // WHY the command does not ask `dueTenants`, which is how leave honours its override: an hour's look-back cannot serve a job that runs once a day.
        $this->override(2, ['minute' => '30', 'hour' => '4']);
        $schedule = app(TenantTaskSchedule::class);

        $this->assertSame([], $schedule->dueTenants('readiness.recompute', [2], Carbon::parse('2026-12-15 02:00:04', 'UTC')), 'the 02:00 pass: skipped');
        $this->assertSame([], $schedule->dueTenants('readiness.recompute', [2], Carbon::parse('2026-12-16 02:00:04', 'UTC')), 'and the next day\'s, and every day\'s');
        $this->assertSame([2], $schedule->dueTenants('readiness.recompute', [2], Carbon::parse('2026-12-15 04:30:04', 'UTC')), 'it would only ever run at a pass that does not exist');
    }

    public function test_a_manual_run_for_one_organisation_runs_even_if_that_organisation_switched_it_off(): void
    {
        // what leave:escalate does with --tenant: "somebody running this deliberately", so the automatic schedule's opinion does not apply
        $this->override(2, ['disabled' => 1]);

        $this->pass(['--tenant' => 2]);
        $this->assertSame([2], $this->recomputer->recomputed);

        $this->pass(['--tenant' => 1]);
        $this->assertSame([1], $this->recomputer->recomputed, 'and only that one');
    }

    public function test_when_every_organisation_is_switched_off_the_pass_says_so_instead_of_saying_there_are_no_organisations(): void
    {
        foreach ([1, 2, 3] as $tenant) {
            $this->override($tenant, ['disabled' => 1]);
        }

        $output = $this->pass();

        $this->assertSame([], $this->recomputer->recomputed);
        $this->assertStringContainsString('3 organisation(s) have switched this off', $output);
        $this->assertStringNotContainsString('No tenants found', $output);
    }

    public function test_an_override_of_another_task_is_none_of_this_commands_business(): void
    {
        $this->override(2, ['task_key' => 'leave.escalate', 'disabled' => 1]);

        $this->pass();

        $this->assertSame([1, 2, 3], $this->recomputer->recomputed);
    }

    public function test_the_helper_the_command_asks_leaves_out_only_switched_off_organisations_and_never_throws_for_a_missing_table(): void
    {
        $schedule = app(TenantTaskSchedule::class);
        $this->override(2, ['disabled' => 1]);
        $this->override(3);

        $this->assertSame([1, 3], $schedule->enabledTenants('readiness.recompute', [1, 2, 3]));
        $this->assertSame([], $schedule->enabledTenants('readiness.recompute', []));
        $this->assertSame([1, 2, 3], $schedule->enabledTenants('events.project', [1, 2, 3]), 'a task that is not per-organisation has no per-organisation answer');

        Schema::drop('g2g_platform_scheduled_tasks');
        $this->assertSame([1, 2, 3], $schedule->enabledTenants('readiness.recompute', [1, 2, 3]));
    }

    // ─── what the screen is told, and what it may save ─────────────────────────────────────────────────────────────────────────────────

    public function test_the_screen_is_told_which_tasks_can_be_moved_and_which_cannot(): void
    {
        $this->assertFalse($this->line('readiness.recompute')['retimable'], 'once a day');
        $this->assertTrue($this->line('leave.escalate')['retimable'], 'every hour');
        $this->assertFalse($this->line('events.project')['retimable'], 'a task that is not per-organisation can be neither moved nor switched off');
        $this->assertNotNull($this->line('readiness.recompute')['retime_note']);
        $this->assertNull($this->line('leave.escalate')['retime_note']);
    }

    public function test_a_time_saved_by_an_older_screen_is_not_shown_as_the_time_it_runs_and_the_switch_still_is(): void
    {
        $this->override(self::T, ['minute' => '30', 'hour' => '4']);

        $line = $this->line();
        $this->assertSame('0 2 * * *', $line['expression'], 'it runs at the time it ships with');
        $this->assertSame('0 2 * * *', $line['shipped_expression']);
        $this->assertSame(['minute' => '0', 'hour' => '2', 'day' => '*', 'month' => '*', 'day_of_week' => '*'], $line['schedule']);
        $this->assertSame('Daily at 02:00', $line['describes']);
        $this->assertNotNull($line['next_run_at']);
        $this->assertTrue($line['overridden'], 'the saved row is still there and still reported');
        $this->assertTrue($line['override_time_ignored']);

        DB::table('g2g_platform_scheduled_tasks')->update(['disabled' => 1]);
        $off = $this->line();
        $this->assertTrue($off['disabled_here']);
        $this->assertNull($off['next_run_at'], 'switched off: no next run');
    }

    public function test_a_saved_time_on_an_hourly_task_is_still_shown_as_the_time_it_runs(): void
    {
        $this->override(self::T, ['task_key' => 'leave.escalate', 'minute' => '30', 'hour' => '*']);

        $line = $this->line('leave.escalate');
        $this->assertSame('30 * * * *', $line['expression']);
        $this->assertSame('0 * * * *', $line['shipped_expression']);
        $this->assertFalse($line['override_time_ignored']);
    }

    public function test_a_different_time_for_a_once_a_day_task_is_refused_in_a_sentence_and_nothing_is_stored(): void
    {
        $response = $this->api('POST', '/scheduler/tasks', $this->admin, ['task_key' => 'readiness.recompute', 'schedule' => ['hour' => '5']])->assertStatus(422);

        $this->assertSame('This task runs at a fixed time for the whole installation, so its time cannot be changed for one organisation. You can switch it off or on for yours.', $response->json('message'));
        $this->assertSame(['hour'], array_keys($response->json('errors')), 'the answer names the field the person changed');
        $this->assertSame(0, DB::table('g2g_platform_scheduled_tasks')->count());
    }

    public function test_switching_a_once_a_day_task_off_is_saved_with_its_shipped_time_and_back_on_removes_the_row(): void
    {
        $this->api('POST', '/scheduler/tasks', $this->admin, ['task_key' => 'readiness.recompute', 'disabled' => true])->assertOk();

        $row = DB::table('g2g_platform_scheduled_tasks')->sole();
        $this->assertSame(1, (int) $row->disabled);
        $this->assertSame(['0', '2', '*', '*', '*'], [$row->minute, $row->hour, $row->day, $row->month, $row->day_of_week], 'never "every minute": the stored time is the shipped one');

        $this->api('POST', '/scheduler/tasks', $this->admin, ['task_key' => 'readiness.recompute', 'reset' => true])->assertOk();
        $this->assertSame(0, DB::table('g2g_platform_scheduled_tasks')->count());
    }

    public function test_saving_without_disabled_does_not_reenable_a_task_that_is_already_off(): void
    {
        $this->api('POST', '/scheduler/tasks', $this->admin, [
            'task_key' => 'readiness.recompute',
            'disabled' => true,
        ])->assertOk();

        $this->api('POST', '/scheduler/tasks', $this->admin, [
            'task_key' => 'readiness.recompute',
        ])->assertOk();

        $this->assertSame(1, (int) DB::table('g2g_platform_scheduled_tasks')->value('disabled'));
    }

    public function test_sending_the_shipped_time_back_is_not_a_change(): void
    {
        $this->api('POST', '/scheduler/tasks', $this->admin, [
            'task_key' => 'readiness.recompute', 'disabled' => true,
            'schedule' => ['minute' => '0', 'hour' => '2', 'day' => '*', 'month' => '*', 'day_of_week' => '*'],
        ])->assertOk();

        $this->assertSame(1, (int) DB::table('g2g_platform_scheduled_tasks')->value('disabled'));
    }

    public function test_saving_over_an_older_saved_time_puts_the_shipped_time_back(): void
    {
        $this->override(self::T, ['minute' => '30', 'hour' => '4']);

        $this->api('POST', '/scheduler/tasks', $this->admin, ['task_key' => 'readiness.recompute', 'disabled' => true])->assertOk();

        $row = DB::table('g2g_platform_scheduled_tasks')->sole();
        $this->assertSame(['0', '2'], [$row->minute, $row->hour], 'the stale time is not carried forward into a new save');
    }

    public function test_an_hourly_task_can_still_be_given_another_time_as_before(): void
    {
        $this->api('POST', '/scheduler/tasks', $this->admin, ['task_key' => 'leave.escalate', 'schedule' => ['minute' => '30']])->assertOk();

        $this->assertSame('30', DB::table('g2g_platform_scheduled_tasks')->where('task_key', 'leave.escalate')->value('minute'));
    }

    // ─── what a time is, to this code ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_only_a_job_that_runs_at_least_every_hour_can_be_given_another_time(): void
    {
        $this->assertTrue(TenantTaskSchedule::canBeRetimed('0 * * * *'), 'hourly');
        $this->assertTrue(TenantTaskSchedule::canBeRetimed('*/5 * * * *'), 'every five minutes');
        $this->assertTrue(TenantTaskSchedule::canBeRetimed('* * * * *'), 'every minute');
        $this->assertFalse(TenantTaskSchedule::canBeRetimed('0 2 * * *'), 'daily');
        $this->assertFalse(TenantTaskSchedule::canBeRetimed('0 */2 * * *'), 'every two hours: an odd hour would never be reached');
        $this->assertFalse(TenantTaskSchedule::canBeRetimed('0 9 * * 1-5'), 'weekdays at nine');
        $this->assertFalse(TenantTaskSchedule::canBeRetimed('0 0 1 * *'), 'monthly');
        $this->assertFalse(TenantTaskSchedule::canBeRetimed('not a schedule'), 'unreadable: not offered');
    }
}
