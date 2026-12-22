<?php

namespace Tests\Feature;

use App\Services\Lms\PipelineHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * D9: the Governance health card must show a stopped clock and unreacted events.
 */
class LmsPipelineHealthTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('g2g_platform_task_runs', function ($t) {
            $t->id();
            $t->string('task_key');
            $t->dateTime('started_at');
            $t->string('host')->nullable();
        });
        Schema::create('g2g_event_delivery', function ($t) {
            $t->id();
            $t->unsignedBigInteger('event_id')->nullable();
            $t->string('consumer')->nullable();
            $t->string('status')->nullable();
            $t->dateTime('completed_at')->nullable();
        });

        PipelineHealth::$reactors = [FakeReactorWaiting::class];
        FakeReactorWaiting::$waiting = 0;
    }

    protected function tearDown(): void
    {
        PipelineHealth::$reactors = null;
        parent::tearDown();
    }

    public function test_no_scheduler_run_ever_is_an_error_that_says_so(): void
    {
        $check = PipelineHealth::scheduler();

        $this->assertSame('error', $check['status']);
        $this->assertStringContainsString('No scheduled run has ever been recorded', $check['detail']);
    }

    public function test_a_recent_run_is_healthy_and_names_the_host(): void
    {
        DB::table('g2g_platform_task_runs')->insert(['task_key' => 'events:project', 'started_at' => now()->subMinutes(3), 'host' => 'web-1']);

        $check = PipelineHealth::scheduler();

        $this->assertSame('healthy', $check['status']);
        $this->assertStringContainsString('web-1', $check['detail']);
    }

    public function test_a_run_hours_ago_is_a_warning_and_days_ago_an_error(): void
    {
        DB::table('g2g_platform_task_runs')->insert(['task_key' => 'x', 'started_at' => now()->subHours(5), 'host' => 'h']);
        $this->assertSame('warning', PipelineHealth::scheduler()['status']);

        DB::table('g2g_platform_task_runs')->delete();
        DB::table('g2g_platform_task_runs')->insert(['task_key' => 'x', 'started_at' => now()->subDays(3), 'host' => 'h']);
        $this->assertSame('error', PipelineHealth::scheduler()['status']);
    }

    public function test_the_laptop_only_ledger_of_the_live_database_reads_as_a_stopped_clock(): void
    {
        DB::table('g2g_platform_task_runs')->insert(['task_key' => 'leave.escalate', 'started_at' => '2026-09-28 10:29:58', 'host' => 'LAPTOP-M6T4LHH9']);

        $this->assertSame('error', PipelineHealth::scheduler()['status']);
    }

    public function test_nothing_waiting_is_healthy_even_if_there_was_never_a_reaction(): void
    {
        $check = PipelineHealth::eventReactions();

        $this->assertSame('healthy', $check['status']);
        $this->assertStringContainsString('0 event(s) waiting', $check['detail']);
    }

    public function test_events_waiting_and_no_reaction_for_weeks_is_an_error(): void
    {
        FakeReactorWaiting::$waiting = 1034;
        DB::table('g2g_event_delivery')->insert(['consumer' => 'c', 'status' => 'done', 'completed_at' => '2026-10-19 10:51:35']);

        $check = PipelineHealth::eventReactions();

        $this->assertSame('error', $check['status']);
        $this->assertStringContainsString('1034 event(s) waiting', $check['detail']);
    }

    public function test_events_waiting_but_a_reaction_minutes_ago_is_healthy_and_hours_ago_a_warning(): void
    {
        FakeReactorWaiting::$waiting = 12;
        DB::table('g2g_event_delivery')->insert(['consumer' => 'c', 'status' => 'done', 'completed_at' => now()->subMinutes(10)]);
        $this->assertSame('healthy', PipelineHealth::eventReactions()['status']);

        DB::table('g2g_event_delivery')->delete();
        DB::table('g2g_event_delivery')->insert(['consumer' => 'c', 'status' => 'done', 'completed_at' => now()->subHours(6)]);
        $this->assertSame('warning', PipelineHealth::eventReactions()['status']);
    }

    public function test_a_reactor_that_cannot_count_does_not_hide_the_others(): void
    {
        PipelineHealth::$reactors = [FakeReactorBroken::class, FakeReactorWaiting::class];
        FakeReactorWaiting::$waiting = 7;

        $this->assertStringContainsString('7 event(s) waiting', PipelineHealth::eventReactions()['detail']);
    }

    public function test_a_missing_ledger_table_is_unknown_not_an_exception(): void
    {
        Schema::drop('g2g_platform_task_runs');

        $this->assertSame('unknown', PipelineHealth::scheduler()['status']);
    }
}

class FakeReactorWaiting
{
    public static int $waiting = 0;

    public function pendingCount(): int
    {
        return self::$waiting;
    }
}

class FakeReactorBroken
{
    public function pendingCount(): int
    {
        throw new \RuntimeException('cannot count');
    }
}
