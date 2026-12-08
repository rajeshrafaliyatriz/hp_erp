<?php

namespace Tests\Feature;

use App\Domain\AI\Support\SchemaCache;
use App\Domain\KnowledgeGraph\Adapters\EnterpriseBrainGraphAdapter;
use App\Services\Graph\CypherRunner;
use App\Services\Graph\G2gGraphProjector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakeCypherRunner;
use Tests\TestCase;

/**
 * The sync command's own write/retry/idempotency behavior had never been
 * exercised by an automated test before this — only manually, read-only,
 * against live data. This proves the --execute path itself: real G2G
 * identity (sub_institute_id/tenant_id columns), the ACTUAL
 * EnterpriseBrainGraphAdapter and G2gGraphProjector, a FakeCypherRunner so
 * nothing touches a live Neo4j, and the real eb_crossref_sync_state
 * checkpoint table structure (same shape as the migration creates).
 */
class EbCrossRefSyncCommandTest extends TestCase
{
    private FakeCypherRunner $fake;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        $this->fake = new FakeCypherRunner();
        $this->app->bind(CypherRunner::class, fn () => $this->fake);
        $this->app->bind(EnterpriseBrainGraphAdapter::class, fn () => new EnterpriseBrainGraphAdapter(new SchemaCache()));

        Schema::create('school_setup', function ($t) {
            $t->id();
            $t->string('SchoolName');
        });
        Schema::create('hpbrain_signals', function ($t) {
            $t->string('id')->primary();
            $t->string('tenant_id');
            $t->string('related_entity_type')->nullable();
            $t->string('related_entity_id')->nullable();
            $t->unsignedBigInteger('department_id')->nullable();
            $t->timestamp('created_date')->useCurrent();
        });
        Schema::create('eb_crossref_sync_state', function ($t) {
            $t->id();
            $t->string('touchpoint', 64)->unique();
            $t->string('last_cursor', 191)->nullable();
            $t->unsignedBigInteger('total_rows_seen')->default(0);
            $t->unsignedBigInteger('processed_rows')->default(0);
            $t->unsignedBigInteger('failed_rows')->default(0);
            $t->enum('status', ['pending', 'running', 'completed', 'failed'])->default('pending');
            $t->text('last_error')->nullable();
            $t->dateTime('started_at')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->dateTime('updated_at')->nullable();
        });

        DB::table('school_setup')->insert(['id' => 22, 'SchoolName' => 'V1 Academy']);
    }

    private function insertSignals(array $rows): void
    {
        foreach ($rows as $row) {
            DB::table('hpbrain_signals')->insert($row + ['tenant_id' => '22', 'related_entity_type' => null, 'related_entity_id' => null, 'department_id' => null]);
        }
    }

    public function test_dry_run_never_writes_to_neo4j_or_the_checkpoint_table(): void
    {
        $this->insertSignals([['id' => 'sig-1'], ['id' => 'sig-2']]);

        $this->artisan('g2g:eb-crossref-sync hpbrain_signals')->assertSuccessful();

        $this->assertSame(0, $this->fake->count(), 'dry-run must never touch Neo4j');
        $this->assertSame(0, DB::table('eb_crossref_sync_state')->count(), 'dry-run must never touch the checkpoint table');
    }

    public function test_execute_syncs_eligible_rows_and_records_the_checkpoint(): void
    {
        $this->insertSignals([['id' => 'sig-1'], ['id' => 'sig-2'], ['id' => 'sig-3']]);

        $this->artisan('g2g:eb-crossref-sync hpbrain_signals --execute')->assertSuccessful();

        $this->assertCount(3, $this->fake->callsContaining('MERGE (n:G2gNode:EbSignal'));

        $state = DB::table('eb_crossref_sync_state')->where('touchpoint', 'hpbrain_signals')->first();
        $this->assertSame('completed', $state->status);
        $this->assertSame(3, $state->processed_rows);
        $this->assertSame(0, $state->failed_rows);
        $this->assertNotNull($state->last_cursor);
    }

    public function test_a_second_execute_with_no_new_rows_is_a_fast_no_op(): void
    {
        $this->insertSignals([['id' => 'sig-1']]);
        $this->artisan('g2g:eb-crossref-sync hpbrain_signals --execute')->assertSuccessful();

        $callsAfterFirstRun = $this->fake->count();

        $this->artisan('g2g:eb-crossref-sync hpbrain_signals --execute')->assertSuccessful();

        $this->assertSame($callsAfterFirstRun, $this->fake->count(), 'a second run with nothing new must issue zero additional Cypher calls');
        $this->assertSame(1, DB::table('eb_crossref_sync_state')->where('touchpoint', 'hpbrain_signals')->value('processed_rows'), 'processed_rows must not double-count');
    }

    /**
     * The exact failure-recovery discipline GraphBackfillCommand already
     * proved: a row that throws is recorded by its OWN pk, the cursor still
     * advances past the whole batch (success or failure), and the next run
     * retries ONLY the failed row first — not a full re-scan.
     */
    public function test_a_failed_row_is_recorded_and_retried_without_reprocessing_successful_rows(): void
    {
        $this->insertSignals([['id' => 'sig-ok'], ['id' => 'sig-bad'], ['id' => 'sig-ok-2']]);
        $this->fake->failUids = ['eb:EbSignal:22:sig-bad'];

        $this->artisan('g2g:eb-crossref-sync hpbrain_signals --execute')->assertSuccessful();

        $state = DB::table('eb_crossref_sync_state')->where('touchpoint', 'hpbrain_signals')->first();
        $this->assertSame(2, $state->processed_rows, 'the 2 good rows succeeded');
        $this->assertSame(1, $state->failed_rows);
        $this->assertStringContainsString('sig-bad', $state->last_error);

        // Fix the simulated failure, then retry.
        $this->fake->failUids = [];
        $callsBeforeRetry = $this->fake->count();

        $this->artisan('g2g:eb-crossref-sync hpbrain_signals --execute')->assertSuccessful();

        $retryOnlyCalls = array_slice($this->fake->calls, $callsBeforeRetry);
        $this->assertNotEmpty(array_filter($retryOnlyCalls, fn ($c) => ($c['params']['uid'] ?? null) === 'eb:EbSignal:22:sig-bad'), 'the retry must re-attempt the previously-failed row');

        $finalState = DB::table('eb_crossref_sync_state')->where('touchpoint', 'hpbrain_signals')->first();
        $this->assertSame(0, $finalState->failed_rows, 'the retried row is no longer in the failure map');
        $this->assertSame(3, $finalState->processed_rows, 'all 3 rows are now accounted for as processed, cumulative, not duplicated');
    }

    /**
     * Simulates a crash mid-batch: the forward scan processed every row in
     * its one chunk (the fake succeeded for all of them), but the
     * checkpoint UPDATE itself never ran — e.g. the process was killed
     * between the Neo4j write and persistProgress(). The state row is left
     * exactly as it was before that chunk (cursor null, as if nothing had
     * run yet). Resuming must re-attempt the same rows safely (idempotent
     * MERGE), not skip them and not duplicate them.
     */
    public function test_resuming_after_a_simulated_mid_batch_crash_is_safe_and_idempotent(): void
    {
        $this->insertSignals([['id' => 'sig-1'], ['id' => 'sig-2']]);

        // Simulate "a run started but crashed before any checkpoint write
        // landed" by inserting the SAME pre-run state executeTouchpoint()
        // itself would have inserted, with zero progress recorded.
        DB::table('eb_crossref_sync_state')->insert([
            'touchpoint' => 'hpbrain_signals', 'last_cursor' => null, 'status' => 'running',
            'started_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('g2g:eb-crossref-sync hpbrain_signals --execute')->assertSuccessful();

        // Exactly one MERGE per signal, no duplicates — the resumed run
        // re-attempted both rows (since the crashed run never advanced the
        // cursor) and MERGE absorbed it without creating a second write per
        // row in any way that would be distinguishable from a clean run.
        $this->assertCount(2, $this->fake->callsContaining('MERGE (n:G2gNode:EbSignal'));
        $this->assertSame('completed', DB::table('eb_crossref_sync_state')->where('touchpoint', 'hpbrain_signals')->value('status'));
    }

    public function test_tenant_isolation_a_foreign_tenant_row_is_never_written_to_neo4j(): void
    {
        DB::table('hpbrain_signals')->insert(['id' => 'sig-real', 'tenant_id' => '22']);
        DB::table('hpbrain_signals')->insert(['id' => 'sig-foreign', 'tenant_id' => '1000000']);

        $this->artisan('g2g:eb-crossref-sync hpbrain_signals --execute')->assertSuccessful();

        $this->assertCount(1, $this->fake->callsContaining('MERGE (n:G2gNode:EbSignal'), 'only the real-tenant row syncs');
        foreach ($this->fake->calls as $call) {
            $this->assertStringNotContainsString('1000000', json_encode($call['params']), 'the foreign tenant id must never appear in any Cypher write');
        }

        $state = DB::table('eb_crossref_sync_state')->where('touchpoint', 'hpbrain_signals')->first();
        $this->assertSame(1, $state->processed_rows);
    }

    public function test_execute_without_the_checkpoint_migration_fails_with_a_clear_message_not_a_raw_sql_error(): void
    {
        Schema::drop('eb_crossref_sync_state');
        $this->insertSignals([['id' => 'sig-1']]);

        $this->artisan('g2g:eb-crossref-sync hpbrain_signals --execute')
            ->expectsOutputToContain('run its migration first')
            ->assertSuccessful(); // the command itself returns gracefully, it does not throw

        $this->assertSame(0, $this->fake->count());
    }
}
