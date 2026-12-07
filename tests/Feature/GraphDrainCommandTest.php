<?php

namespace Tests\Feature;

use App\Services\Graph\CypherRunner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakeCypherRunner;
use Tests\TestCase;

/**
 * `g2g:graph-drain` end-to-end against sqlite + a FakeCypherRunner — the
 * command this phase exists to ship, since nothing previously read
 * `g2g_graph_outbox` at all. No live Neo4j connection anywhere in this file.
 */
class GraphDrainCommandTest extends TestCase
{
    private FakeCypherRunner $fake;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fake = new FakeCypherRunner();
        $this->app->bind(CypherRunner::class, fn () => $this->fake);

        // Exact live schema, per the codification migration.
        Schema::create('g2g_graph_outbox', function ($t) {
            $t->id();
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->string('source_table', 64);
            $t->enum('operation', ['INSERT', 'UPDATE', 'DELETE']);
            $t->unsignedBigInteger('record_id');
            $t->enum('status', ['pending', 'processing', 'done', 'failed', 'dead_letter'])->default('pending');
            $t->unsignedInteger('attempts')->default(0);
            $t->dateTime('next_retry_at')->nullable();
            $t->text('last_error')->nullable();
            $t->dateTime('created_at', 3);
            $t->dateTime('processed_at', 3)->nullable();
        });

        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department');
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->integer('status')->default(1);
            $t->timestamp('deleted_at')->nullable();
        });
    }

    private function enqueue(string $table, string $operation, int $recordId, ?int $tenant = 1): int
    {
        return DB::table('g2g_graph_outbox')->insertGetId([
            'sub_institute_id' => $tenant, 'source_table' => $table, 'operation' => $operation,
            'record_id' => $recordId, 'status' => 'pending', 'created_at' => now(),
        ]);
    }

    public function test_drains_a_pending_row_to_done(): void
    {
        $deptId = DB::table('hrms_departments')->insertGetId(['department' => 'Eng', 'sub_institute_id' => 1]);
        $outboxId = $this->enqueue('hrms_departments', 'INSERT', $deptId);

        $this->artisan('g2g:graph-drain')->assertExitCode(0);

        $row = DB::table('g2g_graph_outbox')->find($outboxId);
        $this->assertSame('done', $row->status);
        $this->assertNotNull($row->processed_at);
        $this->assertCount(1, $this->fake->callsContaining('MERGE (n:G2gNode:Department'));
    }

    public function test_a_delete_operation_needs_no_sql_row_and_still_drains(): void
    {
        // record_id 999 never existed in hrms_departments — the delete path
        // must not need to read it.
        $outboxId = $this->enqueue('hrms_departments', 'DELETE', 999);

        $this->artisan('g2g:graph-drain')->assertExitCode(0);

        $this->assertSame('done', DB::table('g2g_graph_outbox')->find($outboxId)->status);
        $this->assertStringContainsString('DETACH DELETE', $this->fake->calls[0]['cypher']);
    }

    public function test_batch_size_limits_how_many_rows_are_claimed_per_run(): void
    {
        $deptId = DB::table('hrms_departments')->insertGetId(['department' => 'Eng', 'sub_institute_id' => 1]);
        for ($i = 0; $i < 5; $i++) {
            $this->enqueue('hrms_departments', 'UPDATE', $deptId);
        }

        $this->artisan('g2g:graph-drain', ['--batch-size' => 2])->assertExitCode(0);

        $this->assertSame(2, DB::table('g2g_graph_outbox')->where('status', 'done')->count());
        $this->assertSame(3, DB::table('g2g_graph_outbox')->where('status', 'pending')->count());
    }

    public function test_a_row_whose_next_retry_at_is_in_the_future_is_not_claimed(): void
    {
        $this->enqueue('hrms_departments', 'UPDATE', 1);
        DB::table('g2g_graph_outbox')->update(['status' => 'pending', 'next_retry_at' => now()->addMinutes(10)]);

        $this->artisan('g2g:graph-drain')->assertExitCode(0);

        $this->assertSame('pending', DB::table('g2g_graph_outbox')->first()->status);
        $this->assertCount(0, $this->fake->calls);
    }

    public function test_a_row_whose_next_retry_at_has_passed_is_claimed(): void
    {
        $deptId = DB::table('hrms_departments')->insertGetId(['department' => 'Eng', 'sub_institute_id' => 1]);
        $outboxId = $this->enqueue('hrms_departments', 'UPDATE', $deptId);
        DB::table('g2g_graph_outbox')->where('id', $outboxId)->update(['next_retry_at' => now()->subMinute()]);

        $this->artisan('g2g:graph-drain')->assertExitCode(0);

        $this->assertSame('done', DB::table('g2g_graph_outbox')->find($outboxId)->status);
    }

    public function test_a_failure_under_the_retry_limit_goes_back_to_pending_with_backoff_and_an_attempt_recorded(): void
    {
        config(['neo4j.sync.max_retries' => 5]);
        $this->fake->shouldThrow = true;

        $deptId = DB::table('hrms_departments')->insertGetId(['department' => 'Eng', 'sub_institute_id' => 1]);
        $outboxId = $this->enqueue('hrms_departments', 'UPDATE', $deptId);

        $this->artisan('g2g:graph-drain')->assertExitCode(0);

        $row = DB::table('g2g_graph_outbox')->find($outboxId);
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertNotNull($row->next_retry_at);
        $this->assertTrue(\Carbon\Carbon::parse($row->next_retry_at)->isFuture());
        $this->assertStringContainsString('simulated Neo4j failure', $row->last_error);
    }

    public function test_a_failure_at_the_retry_limit_is_dead_lettered_not_retried_again(): void
    {
        config(['neo4j.sync.max_retries' => 2]);
        $this->fake->shouldThrow = true;

        $deptId = DB::table('hrms_departments')->insertGetId(['department' => 'Eng', 'sub_institute_id' => 1]);
        $outboxId = $this->enqueue('hrms_departments', 'UPDATE', $deptId);
        DB::table('g2g_graph_outbox')->where('id', $outboxId)->update(['attempts' => 1]); // one failure already recorded

        $exitCode = $this->artisan('g2g:graph-drain')->run();
        $this->assertSame(1, $exitCode); // non-zero when anything was dead-lettered this run

        $row = DB::table('g2g_graph_outbox')->find($outboxId);
        $this->assertSame('dead_letter', $row->status);
        $this->assertSame(2, $row->attempts);
    }

    public function test_requeue_dead_letters_resets_status_attempts_and_clears_the_error(): void
    {
        $outboxId = $this->enqueue('hrms_departments', 'UPDATE', 1);
        DB::table('g2g_graph_outbox')->where('id', $outboxId)->update([
            'status' => 'dead_letter', 'attempts' => 5, 'last_error' => 'boom', 'next_retry_at' => now()->addHour(),
        ]);

        $this->artisan('g2g:graph-drain', ['--requeue-dead-letters' => true])->assertExitCode(0);

        $row = DB::table('g2g_graph_outbox')->find($outboxId);
        $this->assertSame('pending', $row->status);
        $this->assertSame(0, $row->attempts);
        $this->assertNull($row->last_error);
        $this->assertNull($row->next_retry_at);
        $this->assertCount(0, $this->fake->calls, 'requeue must not itself touch Neo4j');
    }

    public function test_dry_run_reports_without_claiming_writing_or_changing_any_status(): void
    {
        $outboxId = $this->enqueue('hrms_departments', 'UPDATE', 1);

        $this->artisan('g2g:graph-drain', ['--dry-run' => true])->assertExitCode(0);

        $this->assertSame('pending', DB::table('g2g_graph_outbox')->find($outboxId)->status);
        $this->assertCount(0, $this->fake->calls);
    }

    public function test_nothing_pending_is_a_clean_no_op(): void
    {
        $this->artisan('g2g:graph-drain')->assertExitCode(0);
        $this->assertCount(0, $this->fake->calls);
    }
}
