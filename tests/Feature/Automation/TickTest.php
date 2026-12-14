<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Engine\Heartbeat;
use App\Domain\Automation\Engine\Tick;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use App\Services\Events\EventRecorder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AutomationFakeProvider;
use Tests\Support\BuildsAutomationWorld;
use Tests\TestCase;

/**
 * The clock itself (CONTRACT.md section 10): one beat does everything that has come due, in a fixed order, survives a phase that breaks, never needs a queue
 * worker, and always says whether it is alive.
 *
 * The properties that matter:
 *   - the pulse is written by every tick and the screen's word for it ("running", "late", "stopped", "never") follows from how long ago it was;
 *   - a slot that comes due in this tick is also RUN in this tick (schedules before events before runs);
 *   - a phase that throws does not stop the phases after it, and the pulse carries the error instead of claiming health;
 *   - a tick limited to one organisation leaves everyone else's work alone;
 *   - nothing is ever pushed to a queue.
 */
class TickTest extends TestCase
{
    use BuildsAutomationWorld;

    /** @var array<string, mixed> daily at 09:58 UTC, so that at the frozen 10:00 the slot is two minutes old: on time */
    private const NEARLY_NOW = ['freq' => 'daily', 'interval' => 1, 'time' => '09:58', 'tz' => 'UTC', 'start' => '2026-12-01'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildAutomationWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownAutomationWorld();
        parent::tearDown();
    }

    private function pulse(): ?object
    {
        return DB::table(Tables::HEARTBEAT)->where('host', Heartbeat::host())->first();
    }

    /** @return array<string, string> status of every run, by trigger kind (so a test can name the run it means) */
    private function statusByKind(): array
    {
        $out = DB::table(Tables::RUN)->orderBy('id')->pluck('status', 'trigger_kind')->all();
        ksort($out);

        return $out;
    }

    private function scheduledWorkflow(array $over = []): int
    {
        return $this->workflow(
            ['trigger' => ['kind' => 'schedule', 'rule' => self::NEARLY_NOW], 'steps' => [$this->step('s1')]],
            $over,
            ['rule' => json_encode(self::NEARLY_NOW), 'timezone' => 'UTC', 'next_fire_at' => '2026-12-14 09:58:00'],
        );
    }

    private function eventWorkflow(array $over = []): int
    {
        return $this->workflow(['trigger' => ['kind' => 'event', 'event' => 'test.thing_happened', 'subject' => 'any'], 'steps' => [$this->step('s1')]], $over);
    }

    private function happen(int $userId, int $tenant = self::T): int
    {
        return app(EventRecorder::class)->record('test.thing_happened', $tenant, 'thing', 1, null, ['user_id' => $userId], null, null, null, null, null, $this->now->subMinutes(2)->format('Y-m-d H:i:s.v'));
    }

    // ─── the pulse ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_tick_on_an_empty_database_writes_the_pulse_and_the_clock_says_it_is_running(): void
    {
        $this->assertSame('never', Heartbeat::status($this->now)['status'], 'before the first tick nobody can say the clock runs');

        $result = (new Tick())->run();

        $this->assertSame([], $result['errors']);
        $this->assertSame(['due' => 0, 'fired' => 0, 'missed' => 0, 'skipped' => 0], $result['schedules']);
        $this->assertSame(['events' => 0, 'matched' => 0, 'runs' => 0], $result['events']);
        $this->assertSame(['claimed' => 0, 'succeeded' => 0, 'failed' => 0, 'waiting' => 0, 'skipped' => 0], $result['runs']);
        $this->assertSame(['requeued' => 0, 'failed' => 0], $result['reaped']);
        $this->assertSame(0, $result['pruned'], 'the very first tick of an hour prunes');

        $row = $this->pulse();
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row->ticks);
        $this->assertTrue(Utc::parse($row->last_tick_at)->equalTo($this->now));
        $this->assertTrue(Utc::parse($row->last_ok_at)->equalTo($this->now));
        $this->assertNull($row->last_error);
        $this->assertArrayHasKey('schedules', json_decode($row->last_summary, true), 'the pulse keeps what the tick did');

        $status = Heartbeat::status($this->now);
        $this->assertSame('running', $status['status']);
        $this->assertSame(0, $status['seconds_since']);
    }

    public function test_the_clock_is_running_late_or_stopped_by_how_long_ago_the_last_tick_was(): void
    {
        (new Tick())->run();

        foreach ([0 => 'running', 120 => 'running', 121 => 'late', 300 => 'late', 301 => 'stopped', 86400 => 'stopped'] as $seconds => $word) {
            $status = Heartbeat::status($this->now->addSeconds($seconds));
            $this->assertSame($word, $status['status'], "$seconds seconds after the last tick");
            $this->assertSame($seconds, $status['seconds_since']);
        }
    }

    public function test_any_server_ticking_keeps_the_clock_running_and_every_server_is_listed(): void
    {
        DB::table(Tables::HEARTBEAT)->insert(['host' => 'old-laptop', 'last_tick_at' => Utc::ms($this->now->subHour()), 'last_ok_at' => Utc::ms($this->now->subHour()), 'ticks' => 40, 'last_duration_ms' => 9]);
        (new Tick())->run();

        $status = Heartbeat::status($this->now);

        $this->assertSame('running', $status['status'], 'a stale server must not make a live one look dead');
        $this->assertSame([Heartbeat::host(), 'old-laptop'], array_column($status['hosts'], 'host'), 'newest first');
    }

    public function test_the_status_counts_what_is_due_and_what_is_stuck_per_organisation(): void
    {
        $first = $this->workflow(['steps' => [$this->step('s1')]]);
        $second = $this->workflow(['steps' => [$this->step('s1')]], ['sub_institute_id' => self::T2]);
        $this->scheduledWorkflow();                                                                                      // due schedule (T)
        $this->queueRun($first);                                                                                         // due (T)
        $this->queueRun($first, ['not_before' => Utc::str($this->now->addMinutes(10))]);                                  // queued, not yet
        $this->queueRun($first, ['status' => Status::RUN_WAITING, 'wake_at' => Utc::str($this->now->subMinute())]);       // waiting, due (T)
        $this->queueRun($first, ['status' => Status::RUN_WAITING, 'wake_at' => Utc::str($this->now->addHour())]);         // waiting, not yet
        $this->queueRun($first, ['status' => Status::RUN_RUNNING, 'lease_expires_at' => Utc::str($this->now->subMinute())]); // stuck (T)
        $this->queueRun($first, ['status' => Status::RUN_RUNNING, 'lease_expires_at' => Utc::str($this->now->addMinutes(4))]); // working normally
        $this->queueRun($second);                                                                                        // due (T2)

        $all = Heartbeat::status($this->now);
        $mine = Heartbeat::status($this->now, self::T);
        $theirs = Heartbeat::status($this->now, self::T2);

        $this->assertSame([4, 1], [$all['due_now'], $all['stuck_runs']], 'one schedule + one queued + one waking, and the other organisation\'s queued run');
        $this->assertSame([3, 1], [$mine['due_now'], $mine['stuck_runs']]);
        $this->assertSame([1, 0], [$theirs['due_now'], $theirs['stuck_runs']]);
    }

    // ─── what one beat does ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_one_tick_starts_what_is_due_and_runs_it_in_the_same_beat_and_the_next_tick_does_not_repeat_it(): void
    {
        $this->scheduledWorkflow();
        $person = $this->person('employee');
        $this->eventWorkflow();
        $this->happen($person['id']);
        $manual = $this->workflow(['steps' => [$this->step('s1')]]);
        $this->queueRun($manual);

        $result = (new Tick())->run();

        $this->assertSame([], $result['errors']);
        $this->assertSame(1, $result['schedules']['fired']);
        $this->assertSame(1, $result['events']['runs']);
        $this->assertSame(['claimed' => 3, 'succeeded' => 3, 'failed' => 0, 'waiting' => 0, 'skipped' => 0], $result['runs']);
        $this->assertSame(['event' => 'succeeded', 'manual' => 'succeeded', 'schedule' => 'succeeded'], $this->statusByKind(), 'a slot that came due this minute is also run this minute');
        $this->assertCount(3, AutomationFakeProvider::$calls);

        $this->tick('+1 minute');
        $again = (new Tick())->run();

        $this->assertSame(0, $again['schedules']['fired'], 'the slot was used; the schedule moved on');
        $this->assertSame(0, $again['events']['events'], 'the ledger remembers the event');
        $this->assertSame(0, $again['runs']['claimed']);
        $this->assertSame(3, DB::table(Tables::RUN)->count());
        $this->assertCount(3, AutomationFakeProvider::$calls, 'nothing happened twice');
        $this->assertSame(2, (int) $this->pulse()->ticks);
    }

    public function test_a_tick_does_all_its_work_itself_and_pushes_nothing_to_a_queue(): void
    {
        Queue::fake();
        $this->scheduledWorkflow();
        $this->queueRun($this->workflow(['steps' => [$this->step('s1')]]));

        $result = (new Tick())->run();

        $this->assertSame(2, $result['runs']['succeeded'], 'the work was done inside the tick');
        Queue::assertNothingPushed();
    }

    // ─── a broken phase ────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_phase_that_breaks_does_not_stop_the_ones_after_it_and_the_pulse_carries_the_error(): void
    {
        $this->eventWorkflow();
        $first = $this->workflow(['steps' => [$this->step('s1')]]);
        $this->queueRun($first);
        (new Tick())->run();
        $goodPulse = $this->pulse();
        $this->assertNull($goodPulse->last_error);

        // The event store disappears. The events phase cannot read it; everything else still has to happen.
        Schema::disableForeignKeyConstraints();
        Schema::drop('g2g_event');
        Schema::enableForeignKeyConstraints();
        $this->tick('+1 minute');
        $waiting = $this->queueRun($first);
        $this->scheduledWorkflow();

        $result = (new Tick())->run();

        $this->assertSame('failed', $result['events']);
        $this->assertCount(1, $result['errors']);
        $this->assertStringStartsWith('events: ', $result['errors'][0]);
        $this->assertSame(1, $result['schedules']['fired'], 'the phase before it ran');
        $this->assertSame(Status::RUN_SUCCEEDED, DB::table(Tables::RUN)->where('id', $waiting)->value('status'), 'and so did the phase after it');
        $this->assertArrayHasKey('reaped', $result);

        $row = $this->pulse();
        $this->assertSame(2, (int) $row->ticks);
        $this->assertStringStartsWith('events: ', (string) $row->last_error, 'the pulse tells the truth');
        $this->assertSame($goodPulse->last_ok_at, $row->last_ok_at, 'and "last ok" stays at the last tick that really was');
    }

    public function test_a_tick_whose_pulse_cannot_be_written_still_does_its_work(): void
    {
        $run = $this->queueRun($this->workflow(['steps' => [$this->step('s1')]]));
        Schema::drop(Tables::HEARTBEAT);

        $result = (new Tick())->run();

        $this->assertSame([], $result['errors'], 'the pulse is not a phase');
        $this->assertSame(Status::RUN_SUCCEEDED, DB::table(Tables::RUN)->where('id', $run)->value('status'));
    }

    // ─── one organisation ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_tick_limited_to_one_organisation_leaves_the_others_work_alone(): void
    {
        $mine = $this->queueRun($this->workflow(['steps' => [$this->step('s1')]]));
        $theirs = $this->queueRun($this->workflow(['steps' => [$this->step('s1')]], ['sub_institute_id' => self::T2]));
        $theirSchedule = $this->scheduledWorkflow(['sub_institute_id' => self::T2]);

        $result = (new Tick())->run(self::T);

        $this->assertSame(1, $result['runs']['claimed']);
        $this->assertSame(Status::RUN_SUCCEEDED, DB::table(Tables::RUN)->where('id', $mine)->value('status'));
        $this->assertSame(Status::RUN_QUEUED, DB::table(Tables::RUN)->where('id', $theirs)->value('status'));
        $this->assertSame(0, $result['schedules']['due'], 'their due schedule was not even looked at');
        $this->assertSame('2026-12-14 09:58:00', DB::table(Tables::SCHEDULE)->where('automation_id', $theirSchedule)->value('next_fire_at'));
    }

    // ─── housekeeping ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_old_finished_runs_are_pruned_once_an_hour_and_nothing_else_is(): void
    {
        $automation = $this->workflow(['steps' => [$this->step('s1')]]);
        $old = $this->queueRun($automation);
        $this->tickAndAge($old);        // a real finished run with a real step row, then made 400 days old
        $oldQueued = $this->queueRun($automation, ['created_at' => Utc::str($this->now->subDays(400)), 'not_before' => Utc::str($this->now->addYear())]);
        $recent = $this->queueRun($automation);
        (new Tick())->run();            // the recent one finishes: it is finished but young

        $this->assertSame(1, DB::table(Tables::STEP)->where('run_id', $old)->count());
        $this->tick('+1 hour');         // a new clock hour: the next tick prunes
        $result = (new Tick())->run();

        $this->assertSame(1, $result['pruned']);
        $this->assertNull(DB::table(Tables::RUN)->where('id', $old)->first(), 'the old finished run is gone');
        $this->assertSame(0, DB::table(Tables::STEP)->where('run_id', $old)->count(), 'with its steps');
        $this->assertNotNull(DB::table(Tables::RUN)->where('id', $oldQueued)->first(), 'a run that is still waiting is never pruned, however old');
        $this->assertNotNull(DB::table(Tables::RUN)->where('id', $recent)->first(), 'nor a young finished one');
        $this->assertSame(1, DB::table(Tables::VERSION)->where('automation_id', $automation)->count(), 'versions are kept for good');

        // another old run appears inside the same clock hour: it waits for the next hour
        $second = $this->queueRun($automation);
        $this->tickAndAge($second);
        $this->tick('+10 minutes');
        $this->assertArrayNotHasKey('pruned', (new Tick())->run(), 'at most once per clock hour');
        $this->assertNotNull(DB::table(Tables::RUN)->where('id', $second)->first());

        $this->tick('+1 hour');
        $this->assertSame(1, (new Tick())->run()['pruned']);
        $this->assertNull(DB::table(Tables::RUN)->where('id', $second)->first());
    }

    /** Run the clock once so the run finishes for real, then make it look 400 days old. */
    private function tickAndAge(int $runId): void
    {
        (new Tick())->run();
        $this->assertSame(Status::RUN_SUCCEEDED, DB::table(Tables::RUN)->where('id', $runId)->value('status'));
        DB::table(Tables::RUN)->where('id', $runId)->update(['created_at' => Utc::str($this->now->subDays(400))]);
    }

    // ─── the command ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_status_option_says_whether_the_clock_is_alive_and_changes_nothing(): void
    {
        $this->assertSame(0, Artisan::call('automations:tick', ['--status' => true]));
        $this->assertStringContainsString('clock: never', Artisan::output());
        $this->assertNull($this->pulse(), 'asking is not ticking');

        (new Tick())->run();
        $this->tick('+90 seconds');

        $this->assertSame(0, Artisan::call('automations:tick', ['--status' => true]));
        $output = Artisan::output();
        $this->assertStringContainsString('clock: running (last tick 90 s ago)', $output);
        $this->assertStringContainsString('due now: 0, stuck runs: 0', $output);
        $this->assertStringContainsString(Heartbeat::host(), $output);
        $this->assertSame(1, (int) $this->pulse()->ticks, 'still one tick');
    }

    public function test_the_command_ticks_and_exits_cleanly(): void
    {
        $run = $this->queueRun($this->workflow(['steps' => [$this->step('s1')]]));

        $this->assertSame(0, Artisan::call('automations:tick'));

        $this->assertStringStartsWith('tick: {', Artisan::output());
        $this->assertSame(Status::RUN_SUCCEEDED, DB::table(Tables::RUN)->where('id', $run)->value('status'));
        $this->assertSame(1, (int) $this->pulse()->ticks);
    }

    public function test_the_command_exits_with_failure_when_a_phase_broke_and_names_it(): void
    {
        $this->eventWorkflow();
        Schema::disableForeignKeyConstraints();
        Schema::drop('g2g_event');
        Schema::enableForeignKeyConstraints();

        $this->assertSame(1, Artisan::call('automations:tick'));

        $this->assertStringContainsString('events: ', Artisan::output());
    }

    public function test_a_number_option_that_is_not_a_number_is_refused_before_anything_runs(): void
    {
        $run = $this->queueRun($this->workflow(['steps' => [$this->step('s1')]]));

        foreach (['--batch' => '0', '--tenant' => 'abc', '--max-seconds' => '-5'] as $option => $value) {
            $this->assertSame(1, Artisan::call('automations:tick', [$option => $value]), "$option=$value");
            $this->assertStringContainsString('must be a whole number of 1 or more. Nothing was run.', Artisan::output());
        }

        $this->assertSame(Status::RUN_QUEUED, DB::table(Tables::RUN)->where('id', $run)->value('status'));
        $this->assertNull($this->pulse(), 'a refused command does not pretend to be a tick');
    }

    public function test_the_command_can_be_limited_to_one_organisation(): void
    {
        $mine = $this->queueRun($this->workflow(['steps' => [$this->step('s1')]]));
        $theirs = $this->queueRun($this->workflow(['steps' => [$this->step('s1')]], ['sub_institute_id' => self::T2]));

        $this->assertSame(0, Artisan::call('automations:tick', ['--tenant' => (string) self::T2]));

        $this->assertSame(Status::RUN_QUEUED, DB::table(Tables::RUN)->where('id', $mine)->value('status'));
        $this->assertSame(Status::RUN_SUCCEEDED, DB::table(Tables::RUN)->where('id', $theirs)->value('status'));
    }
}
