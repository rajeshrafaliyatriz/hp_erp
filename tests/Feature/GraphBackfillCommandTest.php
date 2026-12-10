<?php

namespace Tests\Feature;

use App\Services\Graph\CypherRunner;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakeCypherRunner;
use Tests\TestCase;

/**
 * `g2g:graph-backfill` against sqlite + a FakeCypherRunner — no live Neo4j
 * connection. Proves pagination, checkpoint/resume, duplicate-safety across
 * a resume, and per-row tenant isolation, plus the safety gates themselves
 * (dry-run default, --execute requires a table, no --reset exists at all).
 */
class GraphBackfillCommandTest extends TestCase
{
    private FakeCypherRunner $fake;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fake = new FakeCypherRunner();
        $this->app->bind(CypherRunner::class, fn () => $this->fake);

        Schema::create('hrms_departments', function ($t) {
            $t->id();
            $t->string('department');
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->unsignedBigInteger('head_user_id')->nullable();
            $t->string('code')->nullable();
            $t->integer('status')->default(1);
            $t->unsignedBigInteger('sub_institute_id')->nullable();
            $t->timestamp('deleted_at')->nullable();
        });

        // Exact live schema, per the codification migration.
        Schema::create('g2g_graph_backfill_state', function ($t) {
            $t->id();
            $t->string('source_table', 64)->unique();
            $t->unsignedBigInteger('last_id')->default(0);
            $t->unsignedBigInteger('total_rows')->default(0);
            $t->unsignedBigInteger('processed_rows')->default(0);
            $t->unsignedBigInteger('failed_rows')->default(0);
            $t->enum('status', ['pending', 'running', 'completed', 'failed'])->default('pending');
            $t->text('last_error')->nullable();
            $t->dateTime('started_at')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        });
    }

    private function seedDepartments(int $count, int $tenant = 1): void
    {
        for ($i = 0; $i < $count; $i++) {
            DB::table('hrms_departments')->insert(['department' => "Dept {$i}", 'sub_institute_id' => $tenant, 'status' => 1]);
        }
    }

    // ───────────────────────────── Safety gates ─────────────────────────────

    public function test_without_execute_nothing_is_written_to_sql_or_neo4j(): void
    {
        $this->seedDepartments(3);

        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments']);

        $this->assertSame(0, DB::table('g2g_graph_backfill_state')->count(), 'dry run must not even create the checkpoint row');
        $this->assertCount(0, $this->fake->calls);
    }

    public function test_execute_without_table_is_refused(): void
    {
        $exitCode = Artisan::call('g2g:graph-backfill', ['--execute' => true]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('requires a table', Artisan::output());
        $this->assertCount(0, $this->fake->calls);
    }

    public function test_an_unknown_table_is_refused(): void
    {
        $exitCode = Artisan::call('g2g:graph-backfill', ['--table' => 'not_a_real_table']);
        $this->assertSame(1, $exitCode);
    }

    public function test_execute_and_dry_run_together_is_refused(): void
    {
        $exitCode = Artisan::call('g2g:graph-backfill', ['table' => 'hrms_departments', '--execute' => true, '--dry-run' => true]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('mutually exclusive', Artisan::output());
        $this->assertCount(0, $this->fake->calls);
    }

    public function test_explicit_dry_run_flag_behaves_exactly_like_the_default(): void
    {
        $this->seedDepartments(3);

        Artisan::call('g2g:graph-backfill', ['table' => 'hrms_departments', '--dry-run' => true]);

        $this->assertSame(0, DB::table('g2g_graph_backfill_state')->count());
        $this->assertCount(0, $this->fake->calls);
    }

    public function test_the_table_may_be_given_positionally_instead_of_via_table_option(): void
    {
        $this->seedDepartments(2);

        Artisan::call('g2g:graph-backfill', ['table' => 'hrms_departments', '--execute' => true]);

        $merges = $this->fake->callsContaining('MERGE (n:G2gNode:Department');
        $this->assertCount(2, $merges);
    }

    public function test_there_is_no_reset_option_at_all(): void
    {
        $definition = (new \App\Console\Commands\GraphBackfillCommand())->getDefinition();
        $this->assertFalse($definition->hasOption('reset'), 'a --reset option must never exist on this command');
    }

    // ───────────────────────────── Pagination ───────────────────────────────

    public function test_execute_paginates_by_primary_key_in_batches(): void
    {
        $this->seedDepartments(5);

        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true, '--batch-size' => 2]);

        $merges = $this->fake->callsContaining('MERGE (n:G2gNode:Department');
        $this->assertCount(5, $merges, 'every row must be synced exactly once across 3 chunks of size 2,2,1');

        $state = DB::table('g2g_graph_backfill_state')->where('source_table', 'hrms_departments')->first();
        $this->assertSame('completed', $state->status);
        $this->assertSame(5, $state->processed_rows);
        $this->assertSame(5, $state->last_id);
        $this->assertNotNull($state->completed_at);
    }

    // ───────────────────────── Checkpoint / resume ──────────────────────────

    public function test_a_second_run_resumes_from_the_checkpoint_rather_than_restarting(): void
    {
        $this->seedDepartments(3);
        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true, '--batch-size' => 2]);

        $this->fake->calls = []; // clear — this run's calls are what we're checking

        // More rows arrive after the first (completed) run — exactly the
        // ongoing-backlog scenario resume exists for.
        $this->seedDepartments(2);

        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true, '--batch-size' => 2]);

        $merges = $this->fake->callsContaining('MERGE (n:G2gNode:Department');
        $this->assertCount(2, $merges, 'the second run must only touch the 2 NEW rows, not re-walk the first 3');

        $state = DB::table('g2g_graph_backfill_state')->where('source_table', 'hrms_departments')->first();
        $this->assertSame(5, $state->last_id);
        $this->assertSame(5, $state->processed_rows, 'processed_rows accumulates across runs: 3 + 2');
    }

    public function test_resuming_after_a_crash_mid_chunk_does_not_lose_or_duplicate_the_in_flight_row(): void
    {
        $this->seedDepartments(3);

        // Simulate a crash that got as far as id=2 but never reached the
        // post-chunk checkpoint update (last_id still 0, as if the process
        // died inside the first chunk before the UPDATE ran).
        DB::table('g2g_graph_backfill_state')->insert([
            'source_table' => 'hrms_departments', 'last_id' => 0, 'total_rows' => 3,
            'processed_rows' => 0, 'failed_rows' => 0, 'status' => 'running', 'started_at' => now(), 'updated_at' => now(),
        ]);

        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true, '--batch-size' => 10]);

        // Re-processing from last_id=0 re-syncs all 3 — safe precisely
        // because syncRecord() is MERGE-based: re-running it is a no-op
        // update, not a second node. Exactly 3 calls, not fewer (lost) or
        // more (duplicated as a DIFFERENT node).
        $merges = $this->fake->callsContaining('MERGE (n:G2gNode:Department');
        $this->assertCount(3, $merges);
        $uids = array_map(fn ($c) => $c['params']['uid'], $merges);
        $this->assertCount(3, array_unique($uids), 'three distinct rows must produce three distinct uids, not a collapsed/duplicated one');

        $state = DB::table('g2g_graph_backfill_state')->where('source_table', 'hrms_departments')->first();
        $this->assertSame('completed', $state->status);
        $this->assertSame(3, $state->processed_rows);
    }

    public function test_running_execute_again_after_completion_with_no_new_rows_is_a_safe_no_op(): void
    {
        $this->seedDepartments(2);
        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true]);
        $this->fake->calls = [];

        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true]);

        $this->assertCount(0, $this->fake->calls, 'nothing past the checkpoint means nothing to do');
        $state = DB::table('g2g_graph_backfill_state')->where('source_table', 'hrms_departments')->first();
        $this->assertSame(2, $state->processed_rows, 'must not double-count rows that were not reprocessed');
    }

    // ───────────────────────────── Tenant isolation ─────────────────────────

    public function test_each_row_resolves_its_own_tenant_independently_within_the_same_chunk(): void
    {
        DB::table('hrms_departments')->insert(['department' => 'Tenant A Dept', 'sub_institute_id' => 1, 'status' => 1]);
        DB::table('hrms_departments')->insert(['department' => 'Tenant B Dept', 'sub_institute_id' => 2, 'status' => 1]);

        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true, '--batch-size' => 10]);

        $merges = $this->fake->callsContaining('MERGE (n:G2gNode:Department');
        $uids = array_map(fn ($c) => $c['params']['uid'], $merges);

        $this->assertContains('g2g:Department:1:1', $uids);
        $this->assertContains('g2g:Department:2:2', $uids);
        // Neither row's tenant leaked into the other's uid.
        $this->assertNotContains('g2g:Department:1:2', $uids);
        $this->assertNotContains('g2g:Department:2:1', $uids);
    }

    // ───────────────────────────── Failure handling ─────────────────────────

    public function test_a_failing_row_is_counted_failed_and_does_not_block_the_rest_of_the_chunk(): void
    {
        $this->seedDepartments(3);
        $this->fake->shouldThrow = true;

        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true]);

        $state = DB::table('g2g_graph_backfill_state')->where('source_table', 'hrms_departments')->first();
        $this->assertSame(3, $state->failed_rows);
        $this->assertSame(0, $state->processed_rows);
        $this->assertSame('completed', $state->status, 'the table still reaches completed — failures are recorded, not left hanging');
        // The cursor still advances past a failed row (unchanged from before
        // the failure-recovery fix) — but, unlike before, the row is now ALSO
        // recorded in last_error for retry on the next run. See the
        // "Failure recovery" section below for that behaviour.
        $this->assertSame(3, $state->last_id);
    }

    // ───────────────── Failure recovery (Phase 2D) ──────────────────────────

    /** One row fails while the rest of the chunk succeeds. */
    public function test_one_row_failing_does_not_affect_the_others_in_the_same_chunk(): void
    {
        $this->seedDepartments(3); // ids 1, 2, 3
        $this->fake->failUids = ['g2g:Department:1:2'];

        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true]);

        $state = DB::table('g2g_graph_backfill_state')->where('source_table', 'hrms_departments')->first();
        $this->assertSame(2, $state->processed_rows);
        $this->assertSame(1, $state->failed_rows);
        $this->assertSame(3, $state->last_id, 'the cursor still advances past the failed row');

        $failed = json_decode($state->last_error, true)['failed'];
        $this->assertSame([2], array_keys($failed));
        $this->assertSame(1, $failed[2]['attempts']);
        $this->assertStringContainsString('uid=g2g:Department:1:2', $failed[2]['reason']);
    }

    /** Multiple rows fail in one chunk — each tracked by its own id, not collapsed into one entry. */
    public function test_multiple_rows_failing_in_one_chunk_are_each_tracked_individually(): void
    {
        $this->seedDepartments(5); // ids 1-5
        $this->fake->failUids = ['g2g:Department:1:2', 'g2g:Department:1:4'];

        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true]);

        $state = DB::table('g2g_graph_backfill_state')->where('source_table', 'hrms_departments')->first();
        $this->assertSame(3, $state->processed_rows);
        $this->assertSame(2, $state->failed_rows);

        $failed = json_decode($state->last_error, true)['failed'];
        $this->assertEqualsCanonicalizing([2, 4], array_keys($failed));
    }

    /** A transient failure, then the condition clears, then a later run retries and succeeds. */
    public function test_a_transient_failure_is_retried_and_clears_on_success(): void
    {
        $this->seedDepartments(3); // ids 1-3
        $this->fake->failUids = ['g2g:Department:1:2'];
        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true]);

        $state = DB::table('g2g_graph_backfill_state')->where('source_table', 'hrms_departments')->first();
        $this->assertSame(1, $state->failed_rows);

        // The transient condition is gone — e.g. Neo4j is reachable again.
        $this->fake->failUids = [];
        $this->fake->calls = [];

        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true]);

        // The retry must have actually happened (not silently skipped).
        $retried = $this->fake->callsContaining('MERGE (n:G2gNode:Department');
        $this->assertCount(1, $retried, 'the second run must retry exactly the 1 previously-failed row, since nothing else is new');
        $this->assertSame('g2g:Department:1:2', $retried[0]['params']['uid']);

        $state = DB::table('g2g_graph_backfill_state')->where('source_table', 'hrms_departments')->first();
        $this->assertSame(0, $state->failed_rows, 'a successful retry must clear the failure');
        $this->assertSame(3, $state->processed_rows, 'the retried row now counts as processed: 2 from run 1 + 1 from the retry');
        $this->assertNull($state->last_error);
    }

    /** A row that keeps failing across several runs stays visible with a growing attempt count — never silently dropped. */
    public function test_a_permanent_failure_remains_visible_across_many_runs(): void
    {
        $this->seedDepartments(2); // ids 1-2
        $this->fake->failUids = ['g2g:Department:1:1'];

        for ($run = 1; $run <= 3; $run++) {
            Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true]);
        }

        $state = DB::table('g2g_graph_backfill_state')->where('source_table', 'hrms_departments')->first();
        $this->assertSame(1, $state->failed_rows, 'still visibly failing, not dead-lettered or dropped');
        $failed = json_decode($state->last_error, true)['failed'];
        $this->assertSame(3, $failed[1]['attempts'], 'attempted once per run: forward scan (run 1) + 2 retries (runs 2-3)');
        $this->assertSame(1, $state->processed_rows, 'only row 2 ever succeeded');
    }

    /**
     * "Crash during failure tracking": the per-chunk UPDATE (cursor +
     * processed/failed counters + the failure map) is the ONLY place any of
     * this is persisted — proven here by calling the chunk-processing step
     * without the persisting step and confirming the database is still
     * exactly where it started. A real crash in that gap behaves the same
     * way: nothing half-written, a resume just repeats the chunk.
     */
    public function test_nothing_persists_until_the_single_per_chunk_update_runs(): void
    {
        $this->seedDepartments(2);
        DB::table('g2g_graph_backfill_state')->insert([
            'source_table' => 'hrms_departments', 'last_id' => 0, 'total_rows' => 2,
            'processed_rows' => 0, 'failed_rows' => 0, 'status' => 'running', 'started_at' => now(), 'updated_at' => now(),
        ]);
        $before = DB::table('g2g_graph_backfill_state')->where('source_table', 'hrms_departments')->first();

        $command = new \App\Console\Commands\GraphBackfillCommand();
        $processChunk = (new \ReflectionClass($command))->getMethod('processChunk');
        $processChunk->setAccessible(true);
        $rows = DB::table('hrms_departments')->get(['id']);
        $failedIds = [];
        $processChunk->invokeArgs($command, [app(\App\Services\Graph\G2gGraphProjector::class), 'hrms_departments', 'id', $rows, &$failedIds]);

        // The in-memory $failedIds/$processed were computed (proving the
        // method did real work)...
        $this->assertCount(2, $this->fake->callsContaining('MERGE (n:G2gNode:Department'));
        // ...but nothing reached the database, because persistProgress() —
        // the single atomic UPDATE — was never called.
        $after = DB::table('g2g_graph_backfill_state')->where('source_table', 'hrms_departments')->first();
        $this->assertEquals($before, $after);
    }

    /** Resume after a restart must pick the failure map back up from the database, not start it empty. */
    public function test_resume_after_restart_reloads_the_failure_map_from_the_database(): void
    {
        $this->seedDepartments(2);
        $this->fake->failUids = ['g2g:Department:1:1'];
        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true]);

        // A brand-new command instance per Artisan::call() already simulates
        // "a new process" as far as this command's own state goes (it is
        // stateless between invocations); what matters is that the failure
        // map lives in the database, not in any in-memory field.
        $this->fake->failUids = [];
        $this->fake->calls = [];
        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true]);

        $retried = $this->fake->callsContaining('MERGE (n:G2gNode:Department');
        $this->assertCount(1, $retried);
        $this->assertSame('g2g:Department:1:1', $retried[0]['params']['uid']);
    }

    /** Retrying a row (success or repeated failure) must never create a second node — same uid every time. */
    public function test_retrying_the_same_row_is_duplicate_safe(): void
    {
        $this->seedDepartments(1); // id 1
        $this->fake->failUids = ['g2g:Department:1:1'];

        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true]);
        $this->fake->failUids = [];
        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true]);
        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true]); // already succeeded — nothing left to retry

        $merges = $this->fake->callsContaining('MERGE (n:G2gNode:Department');
        $uids = array_unique(array_map(fn ($c) => $c['params']['uid'], $merges));
        $this->assertSame(['g2g:Department:1:1'], $uids, 'every attempt, however many, targets the exact same uid — MERGE, never a second node');
    }

    /** A retry resolves its own tenant independently, same as the original forward-scan pass. */
    public function test_retry_phase_preserves_tenant_isolation(): void
    {
        DB::table('hrms_departments')->insert(['department' => 'Tenant A', 'sub_institute_id' => 1, 'status' => 1]); // id 1
        DB::table('hrms_departments')->insert(['department' => 'Tenant B', 'sub_institute_id' => 2, 'status' => 1]); // id 2
        $this->fake->failUids = ['g2g:Department:1:1', 'g2g:Department:2:2'];

        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true]);
        $this->fake->failUids = [];
        $this->fake->calls = [];
        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true]);

        $retried = $this->fake->callsContaining('MERGE (n:G2gNode:Department');
        $uids = array_map(fn ($c) => $c['params']['uid'], $retried);
        $this->assertContains('g2g:Department:1:1', $uids);
        $this->assertContains('g2g:Department:2:2', $uids);
        $this->assertNotContains('g2g:Department:1:2', $uids);
        $this->assertNotContains('g2g:Department:2:1', $uids);
    }

    /** processed_rows, failed_rows, and the failure map must always agree with each other and with total_rows. */
    public function test_checkpoint_counters_stay_consistent_across_a_fail_then_fix_sequence(): void
    {
        $this->seedDepartments(5); // ids 1-5
        $this->fake->failUids = ['g2g:Department:1:2', 'g2g:Department:1:4'];

        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true]);
        $state = DB::table('g2g_graph_backfill_state')->where('source_table', 'hrms_departments')->first();
        $this->assertSame(3, $state->processed_rows);
        $this->assertSame(2, $state->failed_rows);
        $this->assertSame(2, count(json_decode($state->last_error, true)['failed']), 'failed_rows must equal the number of entries in the map, not drift from it');

        $this->fake->failUids = [];
        Artisan::call('g2g:graph-backfill', ['--table' => 'hrms_departments', '--execute' => true]);
        $state = DB::table('g2g_graph_backfill_state')->where('source_table', 'hrms_departments')->first();
        $this->assertSame(5, $state->processed_rows, 'all 5 rows have now succeeded at least once');
        $this->assertSame(0, $state->failed_rows);
        $this->assertNull($state->last_error);
    }
}
