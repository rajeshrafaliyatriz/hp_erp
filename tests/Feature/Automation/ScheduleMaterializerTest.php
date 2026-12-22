<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Engine\ScheduleMaterializer;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsAutomationWorld;
use Tests\TestCase;

/**
 * What the clock does with a schedule whose time has come (CONTRACT.md section 5): fire once, on time, or late, or not at all, and move on.
 *
 * The times are written by hand. A daily 09:00 workflow in Asia/Kolkata (UTC+05:30, no daylight saving) is due at 03:30 UTC, so the slot of Monday 14 Dec 2026 is
 * 2026-12-14 03:30:00 UTC. The tests move the frozen clock around that instant and read the runs, the schedule row and the statuses back.
 */
class ScheduleMaterializerTest extends TestCase
{
    use BuildsAutomationWorld;

    /** @var array<string, mixed> daily at 09:00 India time */
    private const DAILY = ['freq' => 'daily', 'interval' => 1, 'time' => '09:00', 'tz' => 'Asia/Kolkata', 'start' => '2026-12-01'];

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

    /** Move the frozen clock to an exact UTC instant. */
    private function at(string $utc): void
    {
        $this->now = CarbonImmutable::parse($utc, 'UTC');
        $this->tick('+0 seconds');
    }

    /**
     * A switched-on scheduled workflow whose next slot is `$next` (UTC).
     *
     * @param  array<string, mixed>  $rule
     * @param  array<string, mixed>  $schedule  overrides for the schedule row (policies, active)
     * @param  array<string, mixed>  $over  overrides for the automation row
     */
    private function scheduled(string $next, array $rule = self::DAILY, array $schedule = [], array $over = []): int
    {
        return $this->workflow(
            ['trigger' => ['kind' => 'schedule', 'rule' => $rule], 'steps' => [$this->step('s1')]],
            $over,
            $schedule + ['rule' => json_encode($rule), 'timezone' => $rule['tz'], 'next_fire_at' => $next],
        );
    }

    /** @return list<object> */
    private function runs(int $automation): array
    {
        return DB::table(Tables::RUN)->where('automation_id', $automation)->orderBy('id')->get()->all();
    }

    private function schedule(int $automation): object
    {
        return DB::table(Tables::SCHEDULE)->where('automation_id', $automation)->first();
    }

    private function materialize(int $limit = 50): array
    {
        return (new ScheduleMaterializer())->run(Utc::now(), $limit);
    }

    // ─── on time ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_slot_that_has_come_makes_one_run_and_the_schedule_moves_to_the_next_day(): void
    {
        $id = $this->scheduled('2026-12-14 03:30:00');
        $this->at('2026-12-14 03:31:00');

        $stats = $this->materialize();

        $this->assertSame(['due' => 1, 'fired' => 1, 'missed' => 0, 'skipped' => 0], $stats);
        $runs = $this->runs($id);
        $this->assertCount(1, $runs);
        $this->assertSame('s:20261214033000', $runs[0]->dedupe_key);
        $this->assertSame('queued', $runs[0]->status);
        $this->assertSame('schedule', $runs[0]->trigger_kind);
        $this->assertSame('2026-12-14 03:30:00', $runs[0]->scheduled_for);
        $schedule = $this->schedule($id);
        $this->assertSame('2026-12-15 03:30:00', $schedule->next_fire_at, 'tomorrow 09:00 India time');
        $this->assertSame('2026-12-14 03:30:00', $schedule->last_fire_at);
        $this->assertSame(1, (int) $schedule->fired_count);
    }

    public function test_a_schedule_that_is_not_due_does_nothing(): void
    {
        $id = $this->scheduled('2026-12-14 03:30:00');
        $this->at('2026-12-14 03:29:59');

        $this->assertSame(['due' => 0, 'fired' => 0, 'missed' => 0, 'skipped' => 0], $this->materialize());
        $this->assertCount(0, $this->runs($id));
        $this->assertSame('2026-12-14 03:30:00', $this->schedule($id)->next_fire_at);
    }

    public function test_ticking_twice_in_the_same_minute_makes_one_run(): void
    {
        $id = $this->scheduled('2026-12-14 03:30:00');
        $this->at('2026-12-14 03:30:30');

        $this->materialize();
        $second = $this->materialize();

        $this->assertSame(0, $second['due'], 'the schedule already moved on');
        $this->assertCount(1, $this->runs($id));
    }

    public function test_the_personal_workflows_run_is_about_its_owner(): void
    {
        $owner = $this->person('employee');
        $id = $this->scheduled('2026-12-14 03:30:00', self::DAILY, [], ['owner_user_id' => $owner['id'], 'scope_type' => 'personal', 'scope_ref' => $owner['id']]);
        $this->at('2026-12-14 03:30:10');

        $this->materialize();

        $this->assertSame($owner['id'], (int) $this->runs($id)[0]->subject_user_id);
    }

    // ─── late: the policy decides ──────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_slot_four_minutes_late_is_on_time_under_every_policy(): void
    {
        foreach (['fire_once', 'skip', 'catch_up'] as $policy) {
            $id = $this->scheduled('2026-12-14 03:30:00', self::DAILY, ['misfire_policy' => $policy]);
            $this->at('2026-12-14 03:34:00');

            $stats = $this->materialize();

            $this->assertSame(1, $stats['fired'], "$policy: a tick that is a few minutes behind is normal, not a misfire");
            $this->assertSame('queued', $this->runs($id)[0]->status, $policy);
            DB::table(Tables::SCHEDULE)->where('automation_id', $id)->update(['active' => 0]);
        }
    }

    public function test_fire_once_fires_a_slot_that_is_late_but_inside_the_grace_period(): void
    {
        $id = $this->scheduled('2026-12-14 03:30:00');
        $this->at('2026-12-14 04:10:00');   // 40 minutes late, grace is 60

        $stats = $this->materialize();

        $this->assertSame(['due' => 1, 'fired' => 1, 'missed' => 0, 'skipped' => 0], $stats);
        $this->assertSame('queued', $this->runs($id)[0]->status);
        $this->assertSame('2026-12-15 03:30:00', $this->schedule($id)->next_fire_at);
    }

    public function test_fire_once_beyond_the_grace_period_records_a_missed_run_and_fires_nothing(): void
    {
        $id = $this->scheduled('2026-12-14 03:30:00');
        $this->at('2026-12-14 05:00:00');   // 90 minutes late

        $stats = $this->materialize();

        $this->assertSame(['due' => 1, 'fired' => 0, 'missed' => 1, 'skipped' => 0], $stats);
        $run = $this->runs($id)[0];
        $this->assertSame('missed', $run->status);
        $this->assertStringContainsString('The clock was not running at Mon 14 Dec 2026, 9:00 AM (Asia/Kolkata)', (string) $run->reason, 'said in the schedule\'s own zone');
        $this->assertNotNull($run->finished_at, 'a missed slot is a finished record, not a queued run');
        $this->assertSame('2026-12-15 03:30:00', $this->schedule($id)->next_fire_at, 'it moves on and does not fire late tomorrow either');
        $this->assertSame(0, (int) $this->schedule($id)->fired_count);
    }

    public function test_after_a_three_day_outage_the_latest_slot_fires_if_on_time_and_the_earlier_ones_are_recorded_as_missed(): void
    {
        $id = $this->scheduled('2026-12-11 03:30:00');
        $this->at('2026-12-14 03:31:00');   // slots on the 11th, 12th, 13th and 14th are due; the 14th is one minute old

        $stats = $this->materialize();

        $this->assertSame(1, $stats['fired']);
        $this->assertSame(1, $stats['missed']);
        $byStatus = collect($this->runs($id))->groupBy('status')->map->count()->sortKeys()->all();
        $this->assertSame(['missed' => 1, 'queued' => 1], $byStatus);
        $missed = collect($this->runs($id))->firstWhere('status', 'missed');
        $this->assertStringContainsString('3 runs were missed', (string) $missed->reason);
        $this->assertSame('s:20261213033000', $missed->dedupe_key, 'recorded against the most recent missed slot');
        $this->assertSame('2026-12-15 03:30:00', $this->schedule($id)->next_fire_at);
    }

    public function test_the_skip_policy_never_fires_a_late_slot(): void
    {
        $id = $this->scheduled('2026-12-14 03:30:00', self::DAILY, ['misfire_policy' => 'skip']);
        $this->at('2026-12-14 03:50:00');   // 20 minutes late: inside the grace, but this workflow chose "skip"

        $stats = $this->materialize();

        $this->assertSame(0, $stats['fired']);
        $this->assertSame('missed', $this->runs($id)[0]->status);
    }

    public function test_catch_up_fires_every_missed_slot_up_to_five_a_tick(): void
    {
        // catch_up needs runs to be allowed to overlap (the validator refuses "catch up" together with "skip": see DefinitionValidatorTest).
        $id = $this->scheduled('2026-12-08 03:30:00', self::DAILY, ['misfire_policy' => 'catch_up', 'overlap_policy' => 'allow']);
        $this->at('2026-12-14 08:00:00');   // seven slots are due (8th to 14th) and all are late

        $first = $this->materialize();

        $this->assertSame(5, $first['fired'], 'five a tick');
        $this->assertSame(['s:20261208033000', 's:20261209033000', 's:20261210033000', 's:20261211033000', 's:20261212033000'], array_column($this->runs($id), 'dedupe_key'));
        $this->assertSame('2026-12-13 03:30:00', $this->schedule($id)->next_fire_at, 'it carries on from the next unprocessed slot');

        $second = $this->materialize();
        $this->assertSame(2, $second['fired']);
        $this->assertSame('2026-12-15 03:30:00', $this->schedule($id)->next_fire_at, 'caught up: back to the next real slot');
        $this->assertSame(7, DB::table(Tables::RUN)->where('automation_id', $id)->where('status', 'queued')->count());
    }

    // ─── overlap ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_overlap_skip_records_a_skipped_run_when_the_previous_one_is_still_going(): void
    {
        $id = $this->scheduled('2026-12-14 03:30:00');
        $this->queueRun($id, ['status' => 'running', 'dedupe_key' => 'm:still-going']);
        $this->at('2026-12-14 03:30:10');

        $stats = $this->materialize();

        $this->assertSame(['due' => 1, 'fired' => 0, 'missed' => 0, 'skipped' => 1], $stats);
        $slot = DB::table(Tables::RUN)->where('dedupe_key', 's:20261214033000')->first();
        $this->assertSame('skipped', $slot->status);
        $this->assertSame('The previous run was still going.', $slot->reason);
        $this->assertSame('2026-12-15 03:30:00', $this->schedule($id)->next_fire_at, 'the schedule still moves on');
    }

    public function test_overlap_queue_one_keeps_one_waiting_behind_the_running_one_and_skips_the_rest(): void
    {
        $id = $this->scheduled('2026-12-14 03:30:00', self::DAILY, ['overlap_policy' => 'queue_one', 'misfire_policy' => 'catch_up']);
        $this->queueRun($id, ['status' => 'running', 'dedupe_key' => 'm:going']);
        $this->at('2026-12-14 05:00:00');
        DB::table(Tables::SCHEDULE)->where('automation_id', $id)->update(['next_fire_at' => '2026-12-13 03:30:00']);   // two slots late: the 13th and the 14th

        $stats = $this->materialize();

        $statuses = DB::table(Tables::RUN)->where('automation_id', $id)->where('dedupe_key', 'like', 's:%')->orderBy('dedupe_key')->pluck('status', 'dedupe_key')->all();
        $this->assertSame(['s:20261213033000' => 'queued', 's:20261214033000' => 'skipped'], $statuses);
        $this->assertSame(1, $stats['skipped']);
    }

    public function test_overlap_allow_starts_regardless(): void
    {
        $id = $this->scheduled('2026-12-14 03:30:00', self::DAILY, ['overlap_policy' => 'allow']);
        $this->queueRun($id, ['status' => 'running', 'dedupe_key' => 'm:going']);
        $this->at('2026-12-14 03:30:10');

        $this->assertSame(1, $this->materialize()['fired']);
    }

    // ─── finishing, stopping, repairing ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_once_schedule_fires_and_then_switches_itself_off(): void
    {
        $rule = ['freq' => 'once', 'time' => '09:00', 'tz' => 'Asia/Kolkata', 'start' => '2026-12-14'];
        $id = $this->scheduled('2026-12-14 03:30:00', $rule);
        $this->at('2026-12-14 03:30:05');

        $this->assertSame(1, $this->materialize()['fired']);

        $schedule = $this->schedule($id);
        $this->assertNull($schedule->next_fire_at);
        $this->assertSame(0, (int) $schedule->active, 'a finished schedule leaves the due index');
        $this->assertNotNull($schedule->end_at);
        $this->assertSame(['due' => 0, 'fired' => 0, 'missed' => 0, 'skipped' => 0], $this->materialize(), 'and never fires again');
    }

    public function test_a_paused_or_archived_workflow_never_fires_and_its_schedule_is_switched_off(): void
    {
        foreach (['paused', 'archived'] as $status) {
            $id = $this->scheduled('2026-12-14 03:30:00', self::DAILY, [], ['status' => $status]);
            $this->at('2026-12-14 03:30:10');

            $this->assertSame(0, $this->materialize()['fired']);
            $this->assertCount(0, $this->runs($id), $status);
            $this->assertSame(0, (int) $this->schedule($id)->active, "$status: off the due index");
        }
    }

    public function test_a_crash_between_the_run_and_the_schedule_advance_loses_nothing_and_doubles_nothing(): void
    {
        $id = $this->scheduled('2026-12-14 03:30:00');
        $automation = DB::table(Tables::AUTOMATION)->find($id);
        // The crash: the run was written, the schedule was not moved.
        (new \App\Domain\Automation\Engine\RunFactory())->create($automation, (int) $automation->current_version_id, 's:20261214033000', ['trigger_kind' => 'schedule', 'scheduled_for' => CarbonImmutable::parse('2026-12-14 03:30:00', 'UTC')]);
        $this->at('2026-12-14 03:31:00');

        $stats = $this->materialize();

        $this->assertSame(0, $stats['fired'], 'the run already exists: not counted a second time');
        $this->assertCount(1, $this->runs($id));
        $this->assertSame('2026-12-15 03:30:00', $this->schedule($id)->next_fire_at, 'but the schedule did move on');
    }

    public function test_a_stored_time_that_no_longer_matches_an_edited_rule_just_moves_on_quietly(): void
    {
        // The rule now says 09:00 India time; the stored next time is 03:45 UTC, which is not a slot of it.
        $id = $this->scheduled('2026-12-14 03:45:00');
        $this->at('2026-12-14 04:00:00');

        $stats = $this->materialize();

        $this->assertSame(['due' => 1, 'fired' => 0, 'missed' => 0, 'skipped' => 0], $stats);
        $this->assertCount(0, $this->runs($id));
        $this->assertSame('2026-12-15 03:30:00', $this->schedule($id)->next_fire_at);
    }

    public function test_one_broken_schedule_does_not_stop_the_others(): void
    {
        $broken = $this->scheduled('2026-12-14 03:00:00');
        DB::table(Tables::SCHEDULE)->where('automation_id', $broken)->update(['rule' => '{"freq":"never"}']);
        $good = $this->scheduled('2026-12-14 03:30:00');
        $this->at('2026-12-14 03:31:00');

        $stats = $this->materialize();

        $this->assertSame(2, $stats['due']);
        $this->assertSame(1, $stats['fired']);
        $this->assertCount(1, $this->runs($good));
        $this->assertCount(0, $this->runs($broken));
        $this->assertSame('2026-12-14 03:00:00', $this->schedule($broken)->next_fire_at, 'it stays due, to be looked at again');
    }

    public function test_the_clock_serves_every_organisation(): void
    {
        $one = $this->scheduled('2026-12-14 03:30:00');
        $two = $this->scheduled('2026-12-14 03:30:00', self::DAILY, [], ['sub_institute_id' => self::T2]);
        $this->at('2026-12-14 03:31:00');

        $this->assertSame(2, $this->materialize()['fired']);
        $this->assertSame(self::T, (int) $this->runs($one)[0]->sub_institute_id);
        $this->assertSame(self::T2, (int) $this->runs($two)[0]->sub_institute_id);
    }

    // ─── a day the clocks change ───────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_daily_time_that_does_not_exist_is_kept_and_fires_at_the_instant_before_the_gap(): void
    {
        // New York, 02:30 every day. On Sunday 8 March 2026 the clocks go from 02:00 to 03:00, so 02:30 does not exist: RFC 5545 3.3.5 uses the offset before the gap,
        // which makes it 07:30 UTC (the same instant as 03:30 after the jump). Every other day it is 07:30 UTC in winter and 06:30 UTC in summer.
        $rule = ['freq' => 'daily', 'interval' => 1, 'time' => '02:30', 'tz' => 'America/New_York', 'start' => '2026-03-01'];
        $id = $this->scheduled('2026-03-07 07:30:00', $rule);
        $fired = [];

        foreach (['2026-03-07 07:31:00', '2026-03-08 07:31:00', '2026-03-09 06:31:00'] as $when) {
            $this->at($when);
            $this->materialize();
            $fired[] = $this->schedule($id)->last_fire_at;
        }

        $this->assertSame(['2026-03-07 07:30:00', '2026-03-08 07:30:00', '2026-03-09 06:30:00'], $fired, 'one run a day, including the day 02:30 did not exist');
        $this->assertCount(3, $this->runs($id));
    }

    public function test_a_daily_time_that_happens_twice_fires_once_at_the_first(): void
    {
        // New York, 01:30 every day. On Sunday 1 November 2026 the clocks go back from 02:00 to 01:00, so 01:30 happens twice. It must fire ONCE, at the first (05:30 UTC).
        $rule = ['freq' => 'daily', 'interval' => 1, 'time' => '01:30', 'tz' => 'America/New_York', 'start' => '2026-10-25'];
        $id = $this->scheduled('2026-10-31 05:30:00', $rule);

        foreach (['2026-10-31 05:31:00', '2026-11-01 05:31:00', '2026-11-01 06:31:00', '2026-11-02 06:31:00'] as $when) {
            $this->at($when);
            $this->materialize();
        }

        $this->assertSame(['s:20261031053000', 's:20261101053000', 's:20261102063000'], array_column($this->runs($id), 'dedupe_key'), 'three days, three runs: the repeated 01:30 did not fire twice');
    }
}
