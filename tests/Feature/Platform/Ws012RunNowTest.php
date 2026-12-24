<?php

namespace Tests\Feature\Platform;

use App\Services\Events\EventRecorder;
use App\Services\Leave\LeaveApprovalWorkflow;
use App\Services\Platform\ScheduleReader;
use App\Services\Platform\TaskRunLedger;
use App\Services\Readiness\ReadinessGateRecomputer;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\RecordingEventRecorder;
use Tests\TestCase;

/**
 * WS-012: the Scheduler screen's "Run now" ran the real command inside the web request and
 *
 *   (a) ignored a HOLD: a task held on purpose (`SCHEDULER_HOLD`: two jobs that would act for good on a backlog) could be started by anyone with the right to open the screen;
 *   (b) wrote its ledger row under the CATALOGUE key (`readiness.recompute`) while every scheduled run, and the screen's "last run", use the command name
 *       (`readiness:recompute`), so a manual run never showed as the task's last run;
 *   (c) answered "Run complete." without saying what ran.
 *
 * Which KIND of check this is: a feature test through the real route, middleware and tokens, running the REAL artisan command inside the request. What the two commands
 * call (the readiness recomputer, the leave sweep) is replaced by recording copies, so "runs nothing" means "the command never reached its work", not "no row was written".
 * (The framework's `CommandStarting` event is NOT dispatched under unit tests, so it cannot be listened to here: an earlier draft did, and its positive control caught that.)
 * Each "never ran" assertion has a positive control in this file where the same copy records the run once it is allowed.
 */
class Ws012RunNowTest extends TestCase
{
    use BuildsPlatformFixWorld;

    /** @var array{id: int, profile: int, h: array<string, string>} */
    private array $admin;

    private object $recomputer;

    private object $leaveSpy;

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
        // A failing manual run raises an audit event, so the real event store is part of this world (every host has it).
        (require base_path('database/migrations/2026_08_10_140000_create_g2g_event_store.php'))->up();

        $this->admin = $this->person('administrator', ['hrms' => ['view']]);
        $this->recomputer = new class extends ReadinessGateRecomputer {
            /** @var list<int> */
            public array $recomputed = [];

            public ?int $failFor = null;

            public function recompute(int $tenant): array
            {
                if ($tenant === $this->failFor) {
                    throw new \RuntimeException('the gates of this organisation could not be read');
                }
                $this->recomputed[] = $tenant;

                return [];
            }

            public function tenantsToRecompute(): array
            {
                return [1, 2];
            }
        };
        $this->app->instance(ReadinessGateRecomputer::class, $this->recomputer);

        // What `leave:escalate` calls when it really runs: it only records, and sweeps nothing.
        $this->leaveSpy = new class extends LeaveApprovalWorkflow {
            /** @var list<int|null> the organisation each sweep was asked for */
            public array $swept = [];

            public function escalateOverdue(?int $onlyTenant = null): array
            {
                $this->swept[] = $onlyTenant;

                return [];
            }
        };
        $this->app->instance(LeaveApprovalWorkflow::class, $this->leaveSpy);

        Artisan::call('list');   // loads routes/console.php, which registers the schedule the screen reads
    }

    protected function tearDown(): void
    {
        $this->tearDownPlatformFixWorld();
        parent::tearDown();
    }

    private function runNow(string $taskKey, ?array $as = null): \Illuminate\Testing\TestResponse
    {
        return $this->api('POST', '/scheduler/tasks/run', $as ?? $this->admin, ['task_key' => $taskKey]);
    }

    private function ledger()
    {
        return DB::table('g2g_platform_task_runs')->orderBy('id')->get();
    }

    /** The Scheduler screen's own line for a task, as the organisation sees it. @return array<string, mixed> */
    private function screenLine(string $command, int $tenant = self::T): array
    {
        return collect(app(ScheduleReader::class)->tasks($tenant)['tasks'])->firstWhere('command', $command);
    }

    // ─── (a) a hold is a hold ──────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_held_task_is_not_run_and_the_person_is_told_it_is_held_and_why(): void
    {
        config(['platform_services.scheduler_hold' => ['leave.escalate']]);

        $response = $this->runNow('leave.escalate')->assertStatus(422);

        $this->assertStringStartsWith('This task is on hold, so it was not run. Escalating a waiting leave step is permanent, and a backlog of waiting steps exists', $response->json('message'));
        $this->assertStringContainsString('it cannot be released from this screen.', $response->json('message'));
        $this->assertSame(['On hold.'], $response->json('errors.task_key'));
        $this->assertSame([], $this->leaveSpy->swept, 'the command never reached its work');
        $this->assertSame(0, $this->ledger()->count(), 'and nothing was written to the run ledger');
    }

    public function test_the_same_task_runs_as_soon_as_the_hold_is_released_which_is_what_makes_the_test_above_mean_something(): void
    {
        config(['platform_services.scheduler_hold' => []]);

        $this->runNow('leave.escalate')->assertOk();

        $this->assertSame([self::T], $this->leaveSpy->swept, 'the recording copy does see the command run when it is allowed to, and for this organisation only');
        $this->assertSame(['leave:escalate'], $this->ledger()->pluck('task_key')->all());
    }

    public function test_the_hold_is_read_from_the_same_setting_the_schedule_uses(): void
    {
        config(['platform_services.scheduler_hold' => ['readiness.recompute']]);
        $this->runNow('readiness.recompute')->assertStatus(422);
        $this->assertSame([], $this->recomputer->recomputed);

        // released: the same task runs
        config(['platform_services.scheduler_hold' => []]);
        $this->runNow('readiness.recompute')->assertOk();
        $this->assertSame([self::T], $this->recomputer->recomputed, 'and the recording copy sees it, so "ran nothing" above means what it says');
    }

    public function test_the_hold_has_a_plain_reason_for_every_task_not_only_the_two_that_have_their_own(): void
    {
        config(['platform_services.scheduler_hold' => ['readiness.recompute']]);

        $message = $this->runNow('readiness.recompute')->assertStatus(422)->json('message');

        $this->assertStringContainsString('It was held back on purpose until its backlog has been looked at.', $message);
    }

    public function test_a_task_that_was_never_tenant_scoped_is_still_refused_for_the_reason_it_always_was(): void
    {
        $this->runNow('events.project')->assertStatus(422)->assertJsonPath('errors.task_key.0', 'Not configurable per organisation.');
        $this->runNow('nothing.here')->assertStatus(422)->assertJsonPath('errors.task_key.0', 'Unknown task.');
        $this->assertSame(0, $this->ledger()->count());
    }

    // ─── (a, second half) the scheduled run of the same task is going ─────────────────────────────────────────────────────────────────

    public function test_run_now_waits_while_the_scheduled_run_of_the_same_task_is_going(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'readiness:recompute'));
        $this->assertNotNull($event, 'the readiness job is on the schedule');
        $this->assertTrue($event->mutex->create($event), 'the scheduler takes its lock when it starts the job');

        $response = $this->runNow('readiness.recompute')->assertStatus(422);

        $this->assertStringStartsWith('This task is already running, started by the schedule, so it was not run again.', $response->json('message'));
        $this->assertSame(['Already running.'], $response->json('errors.task_key'));
        $this->assertSame([], $this->recomputer->recomputed);
        $this->assertSame(0, $this->ledger()->count());

        $event->mutex->forget($event);
        $this->runNow('readiness.recompute')->assertOk();
        $this->assertSame([self::T], $this->recomputer->recomputed);
    }

    public function test_a_second_run_now_for_the_same_task_and_organisation_is_refused_while_the_first_holds_the_lock(): void
    {
        $lock = Cache::lock('platform:scheduler:run-now:' . self::T . ':readiness.recompute', 300);
        $this->assertTrue($lock->get(), 'the first Run now request holds the manual-run lock');
        $this->assertFalse(Cache::lock('platform:scheduler:run-now:' . self::T . ':readiness.recompute', 300)->get(), 'a second lock attempt for the same task is refused');

        try {
            $response = $this->runNow('readiness.recompute');
            $response->assertStatus(422);

            $this->assertStringStartsWith('This task is already running, started by another Run now request', $response->json('message'));
            $this->assertSame([], $this->recomputer->recomputed);
            $this->assertSame(0, $this->ledger()->count());
        } finally {
            $lock->release();
        }
    }

    public function test_run_now_releases_the_manual_lock_after_the_command_finishes(): void
    {
        $this->runNow('readiness.recompute')->assertOk();

        $lock = Cache::lock('platform:scheduler:run-now:' . self::T . ':readiness.recompute', 300);
        $this->assertTrue($lock->get(), 'a completed Run now request releases its manual-run lock');
        $lock->release();
    }

    // ─── (b) a manual run is the task's last run ───────────────────────────────────────────────────────────────────────────────────────

    public function test_a_manual_run_is_recorded_under_the_commands_name_and_shows_as_the_last_run(): void
    {
        $this->assertFalse($this->screenLine('readiness:recompute')['available']['last_run'], 'before: nothing has run');

        $this->runNow('readiness.recompute')->assertOk();

        $row = $this->ledger()->sole();
        $this->assertSame('readiness:recompute', $row->task_key, 'the key every scheduled run, the screen and the other readers use');
        $this->assertSame(self::T, (int) $row->sub_institute_id, 'with the organisation it was run for');
        $this->assertSame('ok', $row->status);
        $this->assertNotNull($row->finished_at);
        $this->assertStringContainsString('readiness:recompute - 1 tenant(s) ok', (string) $row->output_head);

        $line = $this->screenLine('readiness:recompute');
        $this->assertTrue($line['available']['last_run']);
        $this->assertSame('ok', $line['last_run_status']);
        $this->assertNotNull($line['last_run_at']);
    }

    public function test_a_failed_manual_run_shows_as_the_last_run_and_is_audited_for_the_organisation(): void
    {
        $recorder = new RecordingEventRecorder();
        $this->app->instance(EventRecorder::class, $recorder);
        $this->recomputer->failFor = self::T;

        $response = $this->runNow('readiness.recompute')->assertOk();

        $this->assertFalse($response->json('data.ok'));
        $this->assertSame('failed', $this->screenLine('readiness:recompute')['last_run_status']);
        $this->assertSame(['readiness:recompute'], $this->ledger()->pluck('task_key')->all());
        $this->assertCount(1, $recorder->of('platform.scheduler.task_run_failed'));
    }

    public function test_another_organisations_manual_run_is_not_this_organisations_last_run(): void
    {
        $other = $this->person('administrator', ['hrms' => ['view']], self::T2);
        $this->runNow('readiness.recompute', $other)->assertOk();

        $this->assertTrue($this->screenLine('readiness:recompute', self::T2)['available']['last_run'], 'the organisation that ran it sees it');
        $this->assertFalse($this->screenLine('readiness:recompute', self::T)['available']['last_run'], 'another organisation does not');
        $this->assertNull($this->screenLine('readiness:recompute', self::T)['last_run_at']);

        // a scheduled pass belongs to nobody in particular, so it is everybody's last run
        DB::table('g2g_platform_task_runs')->insert(['task_key' => 'readiness:recompute', 'sub_institute_id' => null, 'started_at' => now()->subHour()->format('Y-m-d H:i:s.v'),
            'finished_at' => now()->subHour()->format('Y-m-d H:i:s.v'), 'status' => 'ok', 'exit_code' => 0, 'duration_ms' => 5]);
        $this->assertTrue($this->screenLine('readiness:recompute', self::T)['available']['last_run']);
    }

    public function test_the_manual_run_closes_its_own_row_and_never_a_scheduled_runs(): void
    {
        $manual = TaskRunLedger::start('readiness:recompute', self::T);
        // the scheduler starts its own run of the same task while the manual one is still going
        $scheduled = (int) DB::table('g2g_platform_task_runs')->insertGetId(['task_key' => 'readiness:recompute', 'sub_institute_id' => null,
            'started_at' => now()->addSecond()->format('Y-m-d H:i:s.v'), 'host' => 'server']);

        TaskRunLedger::finish('readiness:recompute', 0, 'done', $manual);

        $this->assertSame('ok', DB::table('g2g_platform_task_runs')->where('id', $manual)->value('status'));
        $this->assertNull(DB::table('g2g_platform_task_runs')->where('id', $scheduled)->value('status'), 'the scheduled run is still open: it is not this call\'s to close');
    }

    public function test_start_and_finish_still_work_without_a_row_id_for_callers_that_have_none(): void
    {
        TaskRunLedger::start('events:project', 6);
        TaskRunLedger::finish('events:project', 3, 'it broke');

        $row = $this->ledger()->sole();
        $this->assertSame('failed', $row->status);
        $this->assertSame(3, (int) $row->exit_code);
    }

    // ─── (c) the answer says what ran ──────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_answer_says_what_ran_and_for_whom(): void
    {
        $response = $this->runNow('readiness.recompute')->assertOk();

        $this->assertSame('Recompute readiness gates ran for your organisation.', $response->json('message'));
        $this->assertSame([
            'task_key' => 'readiness.recompute',
            'command' => 'readiness:recompute',
            'label' => 'Recompute readiness gates',
            'sub_institute_id' => self::T,
            'exit_code' => 0,
            'ok' => true,
        ], collect($response->json('data'))->except('output')->all());
        $this->assertStringContainsString('readiness:recompute - 1 tenant(s) ok', $response->json('data.output'));
        $this->assertSame([self::T], $this->recomputer->recomputed, 'for this organisation only');
    }

    public function test_a_failing_run_says_so_in_the_same_words(): void
    {
        $this->recomputer->failFor = self::T;

        $response = $this->runNow('readiness.recompute')->assertOk();

        $this->assertSame('Recompute readiness gates ran for your organisation and reported a failure.', $response->json('message'));
        $this->assertSame(1, $response->json('data.exit_code'));
    }

    // ─── what the screens asked for on 15 Dec (F1): the server's own clock on the list of system jobs ────────────────────────────────

    public function test_the_list_of_system_jobs_carries_the_servers_own_clock_so_last_run_is_measured_against_it(): void
    {
        $now = $this->api('GET', '/scheduler/tasks', $this->admin)->assertOk()->json('data.now');

        $this->assertIsString($now);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $now);
        $this->assertLessThan(5, abs(time() - strtotime($now)), 'it is the time it was asked');
    }
}
