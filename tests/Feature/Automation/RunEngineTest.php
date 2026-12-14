<?php

namespace Tests\Feature\Automation;

use App\Domain\Automation\Engine\Heartbeat;
use App\Domain\Automation\Engine\Lifecycle;
use App\Domain\Automation\Engine\Pruner;
use App\Domain\Automation\Engine\Reaper;
use App\Domain\Automation\Engine\RunExecutor;
use App\Domain\Automation\Engine\RunFactory;
use App\Domain\Automation\Registry\ProviderRegistry;
use App\Domain\Automation\Support\Status;
use App\Domain\Automation\Support\Tables;
use App\Domain\Automation\Support\Utc;
use Illuminate\Support\Facades\DB;
use Tests\Support\AutomationFakeProvider as Fake;
use Tests\Support\BuildsAutomationWorld;
use Tests\TestCase;

/**
 * The engine's guarantees, one behaviour per test, on the real tables (CONTRACT.md sections 3, 7 and 8).
 *
 * Every test names the failure it exists to prevent. A test that merely repeats the implementation is worthless, so the expected values here are written by hand
 * from the contract, and the mutation script (_evidence/mutate_automation_backend.py) breaks each safeguard to prove the matching test goes red.
 */
class RunEngineTest extends TestCase
{
    use BuildsAutomationWorld;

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

    private function executor(): RunExecutor
    {
        return new RunExecutor(ProviderRegistry::shared());
    }

    /** Claim a run and execute it as the clock would; returns what happened to it (succeeded, failed, waiting, skipped, released). */
    private function go(int $runId): string
    {
        $executor = $this->executor();
        $run = $executor->claim($runId, Utc::now());
        $this->assertNotNull($run, 'the run could not be claimed');

        return $executor->execute($run, Utc::now()->addSeconds(30));
    }

    private function runRow(int $id): ?object
    {
        return DB::table(Tables::RUN)->where('id', $id)->first();
    }

    // ─── a run happens once ────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_same_dedupe_key_can_never_make_a_second_run(): void
    {
        $id = $this->workflow(['steps' => [$this->step('s1')]]);
        $automation = DB::table(Tables::AUTOMATION)->find($id);
        $factory = new RunFactory();

        $first = $factory->create($automation, (int) $automation->current_version_id, 's:20261214100000', ['trigger_kind' => 'schedule']);
        $second = $factory->create($automation, (int) $automation->current_version_id, 's:20261214100000', ['trigger_kind' => 'schedule']);

        $this->assertTrue($first['created']);
        $this->assertFalse($second['created'], 'a repeat of the same slot must be absorbed, not stored');
        $this->assertSame($first['id'], $second['id']);
        $this->assertSame(1, DB::table(Tables::RUN)->where('automation_id', $id)->count());
    }

    public function test_the_database_itself_refuses_a_duplicate_run_and_a_duplicate_step(): void
    {
        $id = $this->workflow(['steps' => [$this->step('s1')]]);
        $run = $this->queueRun($id, ['dedupe_key' => 'm:abc']);

        $this->assertSame(0, DB::table(Tables::RUN)->insertOrIgnore($this->runAttributes($id, 'm:abc')), 'UNIQUE(tenant, automation, dedupe_key) must hold');
        $this->assertSame(1, DB::table(Tables::RUN)->insertOrIgnore($this->runAttributes($id, 'm:other')), 'a different key is a different run');
        // The same key in ANOTHER organisation is allowed: every unique key carries the tenant.
        $other = $this->workflow(['steps' => [$this->step('s1')]], ['sub_institute_id' => self::T2]);
        $this->assertSame(1, DB::table(Tables::RUN)->insertOrIgnore($this->runAttributes($other, 'm:abc')));

        $step = ['sub_institute_id' => self::T, 'run_id' => $run, 'step_key' => 's1', 'step_type' => 'test.record', 'idempotency_key' => 'k'];
        $this->assertSame(1, DB::table(Tables::STEP)->insertOrIgnore($step));
        $this->assertSame(0, DB::table(Tables::STEP)->insertOrIgnore($step), 'UNIQUE(run_id, step_key) must hold');
    }

    /** @return array<string, mixed> */
    private function runAttributes(int $automationId, string $key): array
    {
        $a = DB::table(Tables::AUTOMATION)->find($automationId);

        return ['sub_institute_id' => $a->sub_institute_id, 'automation_id' => $automationId, 'version_id' => $a->current_version_id, 'trigger_kind' => 'manual', 'dedupe_key' => $key, 'run_as_user_id' => $a->owner_user_id, 'status' => 'queued'];
    }

    public function test_a_run_over_the_daily_limit_is_written_as_skipped_with_the_limit_named(): void
    {
        config(['automation.limits.max_runs_per_day_per_automation' => 2]);
        $id = $this->workflow(['steps' => [$this->step('s1')]]);
        $automation = DB::table(Tables::AUTOMATION)->find($id);
        $factory = new RunFactory();

        $made = [];
        foreach (['a', 'b', 'c'] as $key) {
            $made[$key] = $factory->create($automation, (int) $automation->current_version_id, "m:$key", ['trigger_kind' => 'manual']);
        }

        $this->assertSame('queued', $made['a']['status']);
        $this->assertSame('queued', $made['b']['status']);
        $this->assertSame('skipped', $made['c']['status']);
        $this->assertStringContainsString('daily limit', (string) $this->runRow($made['c']['id'])->reason);
        $this->assertNotNull($this->runRow($made['c']['id'])->finished_at, 'a run that was never going to run is finished the moment it is written');
    }

    // ─── claiming ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_two_workers_cannot_both_claim_one_run(): void
    {
        $run = $this->queueRun($this->workflow(['steps' => [$this->step('s1')]]));
        $one = $this->executor();
        $two = $this->executor();

        $this->assertNotNull($one->claim($run, Utc::now()));
        $this->assertNull($two->claim($run, Utc::now()), 'the compare-and-set must give the run to exactly one worker');
        $this->assertSame(1, (int) $this->runRow($run)->attempt);
        $this->assertSame($one->worker(), $this->runRow($run)->claimed_by);
        $this->assertNotSame($one->worker(), $two->worker());
    }

    public function test_a_run_that_is_not_due_yet_is_not_claimed(): void
    {
        $run = $this->queueRun($this->workflow(['steps' => [$this->step('s1')]]), ['not_before' => Utc::str($this->now->addMinutes(5))]);
        $executor = $this->executor();

        $this->assertNull($executor->claim($run, Utc::now()));
        $this->tick('+5 minutes');
        $this->assertNotNull($executor->claim($run, Utc::now()));
    }

    // ─── steps ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_steps_run_in_order_and_the_run_says_what_it_did(): void
    {
        $id = $this->workflow(['steps' => [$this->step('first'), $this->step('second', 'test.record', ['to' => 'owner', 'note' => 'two'])]]);
        $run = $this->queueRun($id);

        $this->assertSame('succeeded', $this->go($run));

        $this->assertSame(['first', 'second'], array_column(Fake::$calls, 'step'));
        $row = $this->runRow($run);
        $this->assertSame(Status::RUN_SUCCEEDED, $row->status);
        $this->assertSame(2, (int) $row->records_affected);
        $this->assertSame('Recorded for 1 person. Recorded for 1 person.', $row->summary);
        $this->assertNotNull($row->finished_at);
        $this->assertNull($row->claimed_by, 'a finished run holds no claim');
        $this->assertSame(['succeeded', 'succeeded'], DB::table(Tables::STEP)->where('run_id', $run)->orderBy('position')->pluck('status')->all());
    }

    public function test_a_step_whose_condition_is_false_is_skipped_not_run(): void
    {
        $id = $this->workflow(['steps' => [
            $this->step('big', 'test.record', ['to' => 'owner'], [['field' => 'amount', 'op' => '>', 'value' => 100]]),
            $this->step('small', 'test.record', ['to' => 'owner'], [['field' => 'amount', 'op' => '<=', 'value' => 100]]),
        ]]);
        $run = $this->queueRun($id, ['context' => json_encode(['facts' => ['amount' => 40]])]);

        $this->assertSame('succeeded', $this->go($run));

        $this->assertSame(['small'], array_column(Fake::$calls, 'step'));
        $this->assertSame(['skipped', 'succeeded'], DB::table(Tables::STEP)->where('run_id', $run)->orderBy('position')->pluck('status')->all());
    }

    public function test_text_params_get_their_words_filled_in_from_the_run(): void
    {
        $owner = $this->person('administrator', [], self::T, ['first_name' => 'Meera', 'last_name' => 'Shah']);
        $id = $this->workflow(['steps' => [$this->step('s1', 'test.record', ['to' => 'owner', 'note' => 'Hello {{owner_name}} on {{today}}'])]], ['owner_user_id' => $owner['id']]);

        $this->assertSame('succeeded', $this->go($this->queueRun($id)));

        $this->assertSame('Hello Meera Shah on 2026-12-14', Fake::$calls[0]['params']['note']);
    }

    // ─── time: waiting and retrying ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_wait_step_puts_the_run_to_sleep_and_it_wakes_on_time_without_repeating_the_first_step(): void
    {
        $id = $this->workflow(['steps' => [
            $this->step('before'),
            ['key' => 'pause', 'type' => 'wait', 'when' => [], 'params' => ['amount' => 2, 'unit' => 'hours']],
            $this->step('after'),
        ]]);
        $run = $this->queueRun($id);

        $this->assertSame('waiting', $this->go($run));
        $row = $this->runRow($run);
        $this->assertSame(Status::RUN_WAITING, $row->status);
        $this->assertSame('2026-12-14 12:00:00', $row->wake_at);
        $this->assertNull($row->claimed_by);
        $this->assertSame(['before'], array_column(Fake::$calls, 'step'));

        $this->tick('+119 minutes');
        $this->assertNull($this->executor()->claim($run, Utc::now()), 'one minute early: still asleep');

        $this->tick('+1 minute');
        $this->assertSame('succeeded', $this->go($run));
        $this->assertSame(['before', 'after'], array_column(Fake::$calls, 'step'), 'the step before the wait must not run again');
        $this->assertSame(['succeeded', 'succeeded', 'succeeded'], DB::table(Tables::STEP)->where('run_id', $run)->orderBy('position')->pluck('status')->all());
    }

    public function test_a_step_that_fails_for_a_passing_reason_is_retried_after_the_backoff(): void
    {
        Fake::$failTimes = 1;
        $run = $this->queueRun($this->workflow(['steps' => [$this->step('s1', 'test.flaky')]]));

        $this->assertSame('waiting', $this->go($run));
        $step = DB::table(Tables::STEP)->where('run_id', $run)->first();
        $this->assertSame(Status::STEP_RETRY_WAIT, $step->status);
        $this->assertSame('2026-12-14 10:02:00', $step->next_attempt_at, 'the first retry waits 2 minutes');
        $this->assertSame('The other module was busy.', $step->error);
        $this->assertSame('2026-12-14 10:02:00', $this->runRow($run)->wake_at);

        $this->tick('+1 minute');
        $this->assertNull($this->executor()->claim($run, Utc::now()), 'not before its time');
        $this->tick('+1 minute');
        $this->assertSame('succeeded', $this->go($run));

        $step = DB::table(Tables::STEP)->where('run_id', $run)->first();
        $this->assertSame(Status::STEP_SUCCEEDED, $step->status);
        $this->assertSame(2, (int) $step->attempt);
        $this->assertCount(1, Fake::$calls, 'the action completed once, on the second attempt');
    }

    public function test_a_step_that_keeps_failing_gives_up_with_a_plain_sentence(): void
    {
        Fake::$failTimes = 99;
        $id = $this->workflow(['steps' => [$this->step('s1', 'test.flaky'), $this->step('s2')],
            'settings' => ['retries' => 1, 'overlap' => 'skip', 'misfire' => 'fire_once', 'misfire_grace_min' => 60, 'pause_after_failures' => 0]]);
        $run = $this->queueRun($id);

        $this->assertSame('waiting', $this->go($run));
        $this->tick('+2 minutes');
        $this->assertSame('failed', $this->go($run));

        $row = $this->runRow($run);
        $this->assertSame(Status::RUN_FAILED, $row->status);
        $this->assertSame('The other module was busy.', $row->reason);
        $this->assertSame(['failed'], DB::table(Tables::STEP)->where('run_id', $run)->orderBy('position')->pluck('status')->all(), 'the step after a failure is not even started');
        $this->assertSame([], Fake::$calls, 'and the action behind it never ran');
    }

    // ─── failing well ──────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_refusal_fails_the_run_at_once_and_says_why(): void
    {
        $run = $this->queueRun($this->workflow(['steps' => [$this->step('s1', 'test.refuse'), $this->step('s2')]]));

        $this->assertSame('failed', $this->go($run));

        $this->assertSame('That course no longer exists.', $this->runRow($run)->reason);
        $this->assertSame(1, (int) DB::table(Tables::STEP)->where('run_id', $run)->where('step_key', 's1')->value('attempt'), 'a refusal is final: no retry');
        $this->assertSame([], Fake::$calls);
    }

    public function test_an_unexpected_error_is_logged_and_shown_as_a_generic_sentence_never_as_its_text(): void
    {
        $run = $this->queueRun($this->workflow(['steps' => [$this->step('s1', 'test.boom')]]));

        $this->assertSame('failed', $this->go($run));

        $everything = json_encode([$this->runRow($run), DB::table(Tables::STEP)->where('run_id', $run)->get()]);
        $this->assertStringNotContainsString('SQLSTATE', $everything);
        $this->assertStringNotContainsString('secret internal detail', $everything);
        $this->assertStringContainsString('could not be completed', (string) $this->runRow($run)->reason);
    }

    public function test_a_person_cancelling_the_run_between_steps_stops_it(): void
    {
        $run = $this->queueRun($this->workflow(['steps' => [$this->step('s1', 'test.hook'), $this->step('s2')]]));
        Fake::$hook = fn () => DB::table(Tables::RUN)->where('id', $run)->update(['status' => Status::RUN_CANCELLED]);

        $this->assertSame('released', $this->go($run));

        $this->assertSame(Status::RUN_CANCELLED, $this->runRow($run)->status, 'the engine must not overwrite a cancellation');
        $this->assertSame(['s1'], array_column(Fake::$calls, 'step'), 'the second step must never run');
    }

    // ─── crashes ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_after_a_crash_the_reaper_requeues_the_run_and_the_finished_step_is_not_repeated(): void
    {
        $id = $this->workflow(['steps' => [$this->step('done'), $this->step('inflight')]]);
        $run = $this->queueRun($id);
        // The state a dead worker leaves: claimed, lease run out, one step finished, one step started and never finished.
        DB::table(Tables::RUN)->where('id', $run)->update(['status' => 'running', 'claimed_by' => 'dead-host:1:x', 'lease_expires_at' => Utc::str($this->now->subMinute()), 'attempt' => 1]);
        foreach ([['done', 'succeeded'], ['inflight', 'running']] as $i => [$key, $status]) {
            DB::table(Tables::STEP)->insert(['sub_institute_id' => self::T, 'run_id' => $run, 'step_key' => $key, 'step_type' => 'test.record', 'position' => $i, 'status' => $status, 'attempt' => 1, 'idempotency_key' => $key]);
        }

        $this->assertSame(['requeued' => 1, 'failed' => 0], (new Reaper())->run(Utc::now()));
        $this->assertSame(Status::RUN_QUEUED, $this->runRow($run)->status);

        $this->assertSame('succeeded', $this->go($run));
        $this->assertSame(['inflight'], array_column(Fake::$calls, 'step'), 'only the unfinished step runs again');
    }

    public function test_a_run_that_keeps_killing_its_worker_is_failed_not_retried_for_ever(): void
    {
        config(['automation.tick.max_claims' => 3]);
        $run = $this->queueRun($this->workflow(['steps' => [$this->step('s1')]]));
        $reaper = new Reaper();
        $expire = fn () => DB::table(Tables::RUN)->where('id', $run)->update(['status' => 'running', 'claimed_by' => 'dead', 'lease_expires_at' => Utc::str($this->now->subMinute())]);

        $expire();
        $this->assertSame(['requeued' => 1, 'failed' => 0], $reaper->run(Utc::now()));
        $expire();
        $this->assertSame(['requeued' => 1, 'failed' => 0], $reaper->run(Utc::now()));
        $expire();
        DB::table(Tables::STEP)->insert(['sub_institute_id' => self::T, 'run_id' => $run, 'step_key' => 's1', 'step_type' => 'test.record', 'position' => 0, 'status' => 'running', 'attempt' => 1, 'idempotency_key' => 'k']);
        $this->assertSame(['requeued' => 0, 'failed' => 1], $reaper->run(Utc::now()));

        $this->assertSame(Status::RUN_FAILED, $this->runRow($run)->status);
        $this->assertSame('The worker stopped before finishing.', $this->runRow($run)->reason);
        $this->assertSame('failed', DB::table(Tables::STEP)->where('run_id', $run)->value('status'), 'the in-flight step is closed too');
    }

    public function test_the_reaper_leaves_a_run_whose_worker_is_merely_slow(): void
    {
        $run = $this->queueRun($this->workflow(['steps' => [$this->step('s1')]]));
        DB::table(Tables::RUN)->where('id', $run)->update(['status' => 'running', 'claimed_by' => 'slow', 'lease_expires_at' => Utc::str($this->now->addMinutes(2))]);

        $this->assertSame(['requeued' => 0, 'failed' => 0], (new Reaper())->run(Utc::now()));
        $this->assertSame('running', $this->runRow($run)->status);
    }

    // ─── run-as, and stopping a workflow that keeps failing ────────────────────────────────────────────────────────────────────────────

    public function test_a_run_whose_owner_lost_access_is_skipped_and_the_workflow_paused_and_the_administrators_told(): void
    {
        $admin = $this->person('administrator');
        $owner = $this->person('administrator');
        $id = $this->workflow(['steps' => [$this->step('s1')]], ['owner_user_id' => $owner['id'], 'name' => 'Monday review']);
        $run = $this->queueRun($id);
        DB::table('tbluser')->where('id', $owner['id'])->update(['status' => 0]);

        $this->assertSame('skipped', $this->go($run));

        $this->assertSame(Status::RUN_SKIPPED, $this->runRow($run)->status);
        $this->assertSame('The owner no longer has access to this organisation.', $this->runRow($run)->reason);
        $this->assertSame([], Fake::$calls, 'nothing may run with access that is gone');
        $automation = DB::table(Tables::AUTOMATION)->find($id);
        $this->assertSame(Status::PAUSED, $automation->status);
        $this->assertSame('The owner no longer has access to this organisation.', $automation->paused_reason);
        $notice = DB::table('g2g_notification')->where('user_id', $admin['id'])->first();
        $this->assertNotNull($notice, 'the organisation\'s administrators must be told');
        $this->assertStringContainsString('Monday review', $notice->subject);
    }

    public function test_a_personal_workflow_stops_when_its_owner_loses_the_personal_right_but_an_administrators_does_not(): void
    {
        $employee = $this->person('employee', ['/platform-services/my-workflows' => ['view']]);
        $id = $this->workflow(['steps' => [$this->step('s1')]], ['owner_user_id' => $employee['id'], 'scope_type' => 'personal', 'scope_ref' => $employee['id']]);

        $this->assertSame('succeeded', $this->go($this->queueRun($id)), 'with the right, it runs');

        DB::table('tblgroupwise_rights_g2g')->where('profile_id', $employee['profile'])->update(['can_view' => 0]);
        $this->assertSame('skipped', $this->go($this->queueRun($id)), 'without it, the second run is refused');
        $this->assertStringContainsString('personal workflows', (string) DB::table(Tables::RUN)->where('automation_id', $id)->where('status', 'skipped')->value('reason'));
    }

    public function test_the_pause_rule_itself_never_pauses_on_successes_or_on_a_streak_broken_by_the_newest_run(): void
    {
        // The only callers ask right after a failure, so a streak of successes never reaches the rule in practice: this asks the rule directly, so that the
        // check which keeps it that way cannot be removed in a refactor without a test saying so.
        $successes = $this->workflow(['steps' => [$this->step('s1')]]);
        foreach (range(1, 5) as $n) {
            $this->queueRun($successes, ['status' => Status::RUN_SUCCEEDED]);
        }
        $this->assertFalse(Lifecycle::pauseIfFailingRepeatedly(DB::table(Tables::AUTOMATION)->find($successes), 5), 'five successes in a row are not a reason to pause');
        $this->assertSame(Status::ACTIVE, DB::table(Tables::AUTOMATION)->find($successes)->status);

        $broken = $this->workflow(['steps' => [$this->step('s1')]]);
        foreach (range(1, 4) as $n) {
            $this->queueRun($broken, ['status' => Status::RUN_FAILED]);
        }
        $this->queueRun($broken, ['status' => Status::RUN_SUCCEEDED]);   // the newest run worked
        $this->assertFalse(Lifecycle::pauseIfFailingRepeatedly(DB::table(Tables::AUTOMATION)->find($broken), 5), 'four failures and then a success are not five failures in a row');
        $this->assertSame(Status::ACTIVE, DB::table(Tables::AUTOMATION)->find($broken)->status);

        $this->assertFalse(Lifecycle::pauseIfFailingRepeatedly(DB::table(Tables::AUTOMATION)->find($broken), 0), 'a limit of 0 means never');
    }

    public function test_three_failed_runs_in_a_row_pause_the_workflow_and_a_success_in_between_does_not_count_against_it(): void
    {
        $settings = ['retries' => 0, 'overlap' => 'skip', 'misfire' => 'fire_once', 'misfire_grace_min' => 60, 'pause_after_failures' => 3];
        $failing = $this->workflow(['steps' => [$this->step('s1', 'test.refuse')], 'settings' => $settings], ['name' => 'Always fails']);
        foreach (range(1, 3) as $n) {
            $this->assertSame('failed', $this->go($this->queueRun($failing)));
            $this->assertSame($n < 3 ? Status::ACTIVE : Status::PAUSED, DB::table(Tables::AUTOMATION)->find($failing)->status, "after failure $n");
        }
        $this->assertSame('Paused after 3 failed runs in a row.', DB::table(Tables::AUTOMATION)->find($failing)->paused_reason);

        // F, F, success, F, F: never three in a row.
        $mixed = $this->workflow(['steps' => [$this->step('s1', 'test.hook')], 'settings' => $settings], ['name' => 'Sometimes fails']);
        foreach ([true, true, false, true, true] as $fail) {
            DB::table(Tables::STEP)->whereIn('run_id', DB::table(Tables::RUN)->where('automation_id', $mixed)->pluck('id'))->delete();
            Fake::$hook = $fail ? function () {
                throw new \App\Domain\Automation\Registry\ActionRefused('No.');
            } : null;
            $this->go($this->queueRun($mixed));
        }
        $this->assertSame(Status::ACTIVE, DB::table(Tables::AUTOMATION)->find($mixed)->status);
    }

    // ─── housekeeping and the pulse ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_pruner_removes_only_old_finished_runs_and_their_steps(): void
    {
        config(['automation.retention_days' => 30]);
        $id = $this->workflow(['steps' => [$this->step('s1')]]);
        $old = $this->queueRun($id, ['status' => 'succeeded', 'created_at' => Utc::str($this->now->subDays(40))]);
        $oldOpen = $this->queueRun($id, ['status' => 'waiting', 'wake_at' => Utc::str($this->now->addDay()), 'created_at' => Utc::str($this->now->subDays(40))]);
        $recent = $this->queueRun($id, ['status' => 'succeeded', 'created_at' => Utc::str($this->now->subDays(5))]);
        foreach ([$old, $recent] as $r) {
            DB::table(Tables::STEP)->insert(['sub_institute_id' => self::T, 'run_id' => $r, 'step_key' => 's1', 'step_type' => 'x', 'status' => 'succeeded', 'idempotency_key' => 'k' . $r]);
        }

        $this->assertSame(1, (new Pruner())->run(Utc::now()));

        $this->assertNull($this->runRow($old));
        $this->assertNotNull($this->runRow($oldOpen), 'a run that has not finished is never pruned, however old');
        $this->assertNotNull($this->runRow($recent));
        $this->assertSame([$recent], DB::table(Tables::STEP)->pluck('run_id')->map(fn ($v) => (int) $v)->all(), 'the pruned run\'s steps go with it');
        $this->assertSame(1, DB::table(Tables::VERSION)->count(), 'versions are never pruned');
    }

    public function test_the_heartbeat_tells_the_screen_whether_the_clock_is_alive(): void
    {
        $this->assertSame('never', Heartbeat::status(Utc::now())['status'], 'a database no tick has ever touched');

        Heartbeat::record(Utc::now(), 120, ['runs' => 1], null);
        $this->assertSame('running', Heartbeat::status(Utc::now())['status']);

        $this->tick('+3 minutes');
        $this->assertSame('late', Heartbeat::status(Utc::now())['status'], '180 s since the last tick');

        $this->tick('+3 minutes');
        $status = Heartbeat::status(Utc::now());
        $this->assertSame('stopped', $status['status'], '360 s since the last tick');
        $this->assertSame(360, $status['seconds_since']);

        Heartbeat::record(Utc::now(), 80, [], 'events: it broke');
        $after = Heartbeat::status(Utc::now());
        $this->assertSame('running', $after['status']);
        $this->assertSame(2, $after['hosts'][0]['ticks']);
        $this->assertSame('events: it broke', $after['hosts'][0]['last_error']);
    }

    public function test_the_heartbeat_counts_work_that_is_waiting_for_a_clock_that_is_not_running(): void
    {
        $id = $this->workflow(['steps' => [$this->step('s1')]]);
        $this->queueRun($id);
        $this->queueRun($id, ['not_before' => Utc::str($this->now->addHour())]);
        $stuck = $this->queueRun($id);
        DB::table(Tables::RUN)->where('id', $stuck)->update(['status' => 'running', 'lease_expires_at' => Utc::str($this->now->subMinute())]);

        $status = Heartbeat::status(Utc::now());

        $this->assertSame(1, $status['due_now'], 'one run is due; the other is not due until later');
        $this->assertSame(1, $status['stuck_runs']);
    }

    public function test_one_busy_organisation_does_not_starve_another(): void
    {
        $busy = $this->workflow(['steps' => [$this->step('s1')]]);
        foreach (range(1, 10) as $i) {
            $this->queueRun($busy);
        }
        $quiet = $this->workflow(['steps' => [$this->step('s1')]], ['sub_institute_id' => self::T2]);
        $quietRun = $this->queueRun($quiet);

        $stats = $this->executor()->runDue(Utc::now(), Utc::now()->addSeconds(30), 4);

        $this->assertSame(4, $stats['claimed']);
        $this->assertSame(Status::RUN_SUCCEEDED, $this->runRow($quietRun)->status, 'the quiet organisation must be served inside the first batch');
    }
}
