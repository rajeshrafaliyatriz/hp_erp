<?php

namespace App\Console\Commands;

use App\Domain\KnowledgeGraph\Adapters\EnterpriseBrainGraphAdapter;
use App\Domain\KnowledgeGraph\Adapters\ProductGraphAdapter;
use App\Services\Graph\CypherRunner;
use App\Services\Graph\G2gGraphProjector;
use App\Services\Graph\GraphSchema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Resumable, recurring poll of Enterprise Brain's `hpbrain_*` touchpoints
 * into the G2G knowledge graph, via `ProductGraphAdapter::pullNodes()` and
 * `G2gGraphProjector::upsertCrossReferenceNode()`. Checkpointed in
 * `eb_crossref_sync_state`, one row per touchpoint.
 *
 * Deliberately a POLL, not a drain of any outbox: hp_erp doesn't own
 * `hpbrain_*`, so no trigger can be placed on it (the documented
 * "API-contract only, never shared tables" principle) — there is no event
 * feed to drain, only a cursor to resume from. Run this on a schedule (e.g.
 * hourly); it is not real-time.
 *
 * SAFE BY DEFAULT, same posture as `GraphBackfillCommand`: without
 * `--execute`, nothing is written to Neo4j or `eb_crossref_sync_state`. A
 * bulk run across all 4 touchpoints with `--execute` and no touchpoint is
 * fine here (unlike the 48-table backfill, this is always exactly 4
 * touchpoints, not 48 tables) — but `--dry-run` is still the way to preview
 * what would happen first.
 *
 * Failure recovery follows `GraphBackfillCommand`'s own fix exactly: the
 * forward cursor and "did this row succeed" are different concerns. A
 * row's failure is recorded by its source pk into a JSON map in
 * `last_error`, retried first on every subsequent run, and the cursor
 * always advances past a row whether it succeeded or failed — a row is
 * "seen" by the forward scan exactly once.
 */
class EbCrossRefSyncCommand extends Command
{
    protected $signature = 'g2g:eb-crossref-sync
                            {touchpoint? : One touchpoint (positional form of --touchpoint); omitted means all 4}
                            {--touchpoint= : One touchpoint (hpbrain_signals|hpbrain_evidence|hpbrain_reasoning_steps|hpbrain_entity_mappings)}
                            {--execute : Actually write to Neo4j and advance the checkpoint. Without this, the command only reports.}
                            {--dry-run : Explicitly request the (already-default) read-only report. Rejected together with --execute.}
                            {--batch-size=500 : Rows per chunk}
                            {--reconcile : Compare hpbrain_* row counts against live EB-labeled :G2gNode counts for each touchpoint (count-only, read-only, ignores --execute).}';

    protected $description = 'Resumable poll of Enterprise Brain hpbrain_* touchpoints into the G2G knowledge graph, checkpointed via eb_crossref_sync_state.';

    public function handle(G2gGraphProjector $projector, CypherRunner $cypher, EnterpriseBrainGraphAdapter $adapter): int
    {
        $execute = (bool) $this->option('execute');
        $dryRun = (bool) $this->option('dry-run');
        $reconcile = (bool) $this->option('reconcile');
        $touchpoint = $this->argument('touchpoint') ?? $this->option('touchpoint');
        $batchSize = max(1, (int) $this->option('batch-size'));

        if ($execute && $dryRun) {
            $this->error('--execute and --dry-run are mutually exclusive — pick one.');

            return self::FAILURE;
        }

        $touchpoints = $touchpoint !== null ? [$touchpoint] : $adapter->touchpoints();

        foreach ($touchpoints as $t) {
            if (! in_array($t, $adapter->touchpoints(), true)) {
                $this->error("'{$t}' is not a touchpoint EnterpriseBrainGraphAdapter knows about. Known: " . implode(', ', $adapter->touchpoints()));

                return self::FAILURE;
            }
        }

        if ($reconcile) {
            foreach ($touchpoints as $t) {
                $this->reconcileTouchpoint($adapter, $t, $cypher, $batchSize);
            }

            return self::SUCCESS;
        }

        foreach ($touchpoints as $t) {
            $execute ? $this->executeTouchpoint($projector, $adapter, $t, $batchSize) : $this->reportTouchpoint($adapter, $t, $batchSize);
        }

        if (! $execute) {
            $this->warn('Dry run — nothing was written to Neo4j or eb_crossref_sync_state. Pass --execute to actually sync.');
        }

        return self::SUCCESS;
    }

    /**
     * A real, read-only, full scan of the touchpoint (not just the
     * checkpoint row) — SQL-only, no Neo4j calls — so the dry-run report
     * states actual eligible/supported/skipped counts rather than only
     * whatever a prior partial `--execute` run happened to persist.
     */
    private function reportTouchpoint(ProductGraphAdapter $adapter, string $touchpoint, int $batchSize): void
    {
        $scan = $this->scanTouchpoint($adapter, $touchpoint, $batchSize);

        // The checkpoint table only exists once its migration has run —
        // deliberately NOT required for a dry-run preview, which must work
        // BEFORE that migration is approved/applied, not just after.
        $state = $this->checkpointTableExists() ? DB::table('eb_crossref_sync_state')->where('touchpoint', $touchpoint)->first() : null;
        $failedIds = $this->decodeFailed($state->last_error ?? null);

        // supported + skipped always equals rows_seen exactly — edge
        // omissions are a THIRD, separate count: a supported row that
        // synced without one of its expected edges (e.g. a dangling
        // signal_id), not a row that failed to sync at all.
        $this->line(sprintf('%-28s eligible(rows_seen)=%-8d supported=%-8d skipped=%-8d', $touchpoint, $scan['rowsSeen'], $scan['supported'], $scan['rowsSeen'] - $scan['supported']));

        foreach ($scan['skipTally'] as $reason => $count) {
            $this->line("    skipped[{$reason}] = {$count}");
        }

        foreach ($scan['edgeOmissionTally'] as $reason => $count) {
            $this->line("    supported_but_edge_omitted[{$reason}] = {$count}");
        }

        $this->line(sprintf(
            '    checkpoint: status=%-10s last_cursor=%-40s already_processed=%-8d retryable_failed=%s',
            $state->status ?? 'not started',
            $state->last_cursor ?? '(start)',
            $state->processed_rows ?? 0,
            $failedIds === [] ? '-' : implode(',', array_slice(array_keys($failedIds), 0, 5)) . (count($failedIds) > 5 ? '...' : '')
        ));
    }

    /**
     * Pages through the WHOLE touchpoint via the adapter (read-only, no
     * writes, no Neo4j) and tallies rows seen / records the adapter would
     * actually sync / skip reasons — the ground truth the dry-run report
     * and the reconcile comparison are both built from, rather than a naive
     * `SELECT COUNT(*)` that can't distinguish "eligible" from "belongs to
     * one of Enterprise Brain's own foreign/pilot tenants".
     *
     * @return array{rowsSeen: int, supported: int, skipTally: array<string, int>, edgeOmissionTally: array<string, int>}
     */
    private function scanTouchpoint(ProductGraphAdapter $adapter, string $touchpoint, int $batchSize): array
    {
        $rowsSeen = 0;
        $supported = 0;
        $skipTally = [];
        $edgeOmissionTally = [];
        $cursor = null;

        while (true) {
            $batch = $adapter->pullNodes($touchpoint, $cursor, $batchSize);

            $rowsSeen += $batch->rowsSeen;
            $supported += count($batch->records);

            foreach ($batch->skipTally() as $reason => $count) {
                $skipTally[$reason] = ($skipTally[$reason] ?? 0) + $count;
            }

            foreach ($batch->edgeOmissionTally() as $reason => $count) {
                $edgeOmissionTally[$reason] = ($edgeOmissionTally[$reason] ?? 0) + $count;
            }

            if ($batch->rowsSeen === 0) {
                break;
            }

            $cursor = $batch->nextCursor;

            if (! $batch->hasMore) {
                break;
            }
        }

        return ['rowsSeen' => $rowsSeen, 'supported' => $supported, 'skipTally' => $skipTally, 'edgeOmissionTally' => $edgeOmissionTally];
    }

    private function executeTouchpoint(G2gGraphProjector $projector, ProductGraphAdapter $adapter, string $touchpoint, int $batchSize): void
    {
        if (! $this->checkpointTableExists()) {
            $this->error("eb_crossref_sync_state does not exist yet — run its migration first: php artisan migrate --path=database/migrations/2026_12_09_000000_create_eb_crossref_sync_state.php");

            return;
        }

        $state = DB::table('eb_crossref_sync_state')->where('touchpoint', $touchpoint)->first();

        if ($state === null) {
            DB::table('eb_crossref_sync_state')->insert([
                'touchpoint' => $touchpoint, 'last_cursor' => null,
                'status' => 'running', 'started_at' => now(), 'updated_at' => now(),
            ]);
            $cursor = null;
            $failedIds = [];
        } else {
            $cursor = $state->last_cursor;
            $failedIds = $this->decodeFailed($state->last_error);
            DB::table('eb_crossref_sync_state')->where('touchpoint', $touchpoint)->update([
                'status' => 'running', 'started_at' => $state->started_at ?? now(),
            ]);
        }

        $this->info("Syncing {$touchpoint} from cursor " . ($cursor ?? '(start)') . ', retrying ' . count($failedIds) . ' previously-failed row(s)...');

        // Phase A: retry the failure map first — same discipline as GraphBackfillCommand.
        if ($failedIds !== []) {
            $retryIds = array_keys($failedIds);
            $processed = $this->retryFailed($projector, $adapter, $touchpoint, $retryIds, $failedIds);
            $this->persistProgress($touchpoint, $cursor, $failedIds, $processed, count($retryIds));
            $this->line("  {$touchpoint}: retried " . count($retryIds) . " previously-failed row(s), +{$processed} now succeeded, " . count($failedIds) . ' still failing');
        }

        // Phase B: the forward scan. Breaks on rowsSeen === 0 (truly nothing
        // left), NOT on records === [] — a page can legitimately contain
        // zero supported records (e.g. every row in it belongs to one of
        // Enterprise Brain's own foreign tenants) while later pages still
        // have real work; stopping on an empty records array would abandon
        // the scan partway through and never advance past that page again.
        while (true) {
            $batch = $adapter->pullNodes($touchpoint, $cursor, $batchSize);

            if ($batch->rowsSeen === 0) {
                break;
            }

            $processed = 0;

            foreach ($batch->records as $record) {
                try {
                    $projector->upsertCrossReferenceNode($record, $touchpoint, $adapter->productKey(), $adapter->schemaVersion());
                    $processed++;
                    unset($failedIds[$record->sourcePk]);
                } catch (Throwable $e) {
                    $this->recordFailure($failedIds, $record->sourcePk, $e);
                }
            }

            $cursor = $batch->nextCursor;
            $this->persistProgress($touchpoint, $cursor, $failedIds, $processed, $batch->rowsSeen);
            $skipped = $batch->rowsSeen - count($batch->records);
            $this->line("  {$touchpoint}: chunk done, cursor={$cursor}, rows_seen={$batch->rowsSeen}, +{$processed} processed, {$skipped} skipped, " . count($failedIds) . ' total still failing');

            if (! $batch->hasMore) {
                break;
            }
        }

        DB::table('eb_crossref_sync_state')->where('touchpoint', $touchpoint)->update([
            'status' => 'completed', 'completed_at' => now(), 'updated_at' => now(),
        ]);

        $this->info("{$touchpoint}: completed.");
    }

    /**
     * Retries exactly the rows still in the failure map by re-pulling them
     * one at a time (a touchpoint has no "fetch by these specific pks"
     * query of its own — `pullNodes()` is cursor-shaped, not keyed), since
     * the failure count is expected to stay small relative to a full scan.
     */
    private function retryFailed(G2gGraphProjector $projector, ProductGraphAdapter $adapter, string $touchpoint, array $retryIds, array &$failedIds): int
    {
        $processed = 0;

        // Re-pull is cursor-shaped: start from the beginning and keep only
        // the rows whose pk is in the retry set, bounded by one full scan
        // worth of batches so a huge table doesn't spin forever hunting for
        // a handful of ids.
        $cursor = null;
        $remaining = array_flip($retryIds);

        while ($remaining !== []) {
            $batch = $adapter->pullNodes($touchpoint, $cursor, 500);

            if ($batch->rowsSeen === 0) {
                break;
            }

            foreach ($batch->records as $record) {
                if (! isset($remaining[$record->sourcePk])) {
                    continue;
                }

                unset($remaining[$record->sourcePk]);

                try {
                    $projector->upsertCrossReferenceNode($record, $touchpoint, $adapter->productKey(), $adapter->schemaVersion());
                    $processed++;
                    unset($failedIds[$record->sourcePk]);
                } catch (Throwable $e) {
                    $this->recordFailure($failedIds, $record->sourcePk, $e);
                }
            }

            $cursor = $batch->nextCursor;

            if (! $batch->hasMore) {
                break;
            }
        }

        return $processed;
    }

    private function recordFailure(array &$failedIds, string $sourcePk, Throwable $e): void
    {
        $attempts = ($failedIds[$sourcePk]['attempts'] ?? 0) + 1;
        $failedIds[$sourcePk] = [
            'reason' => mb_substr($e->getMessage(), 0, 500),
            'attempts' => $attempts,
            'last_attempt_at' => now()->toIso8601String(),
        ];
        Log::error('EbCrossRefSyncCommand: failed to project row.', ['source_pk' => $sourcePk, 'attempts' => $attempts, 'error' => $e->getMessage()]);
    }

    private function persistProgress(string $touchpoint, ?string $cursor, array $failedIds, int $processedDelta, int $seenDelta): void
    {
        DB::table('eb_crossref_sync_state')->where('touchpoint', $touchpoint)->update([
            'last_cursor' => $cursor,
            'total_rows_seen' => DB::raw('total_rows_seen + ' . $seenDelta),
            'processed_rows' => DB::raw('processed_rows + ' . $processedDelta),
            'failed_rows' => count($failedIds),
            'last_error' => $failedIds === [] ? null : json_encode(['failed' => $failedIds]),
            'updated_at' => now(),
        ]);
    }

    /**
     * `Schema::hasTable()` specifically — not a raw `information_schema`
     * query. Found while writing this command's first automated test: a
     * raw `information_schema.TABLES` query throws under the PHPUnit
     * sqlite connection (no `information_schema` there), was silently
     * caught, and always returned false — meaning `--execute` reported
     * "migration not run" even when the table existed, making this whole
     * command untestable without a live MySQL connection. `Schema::hasTable()`
     * is confirmed safe on both sqlite AND this estate's live MariaDB 10.1
     * (only `hasColumn()`/`getColumnListing()`/`getColumns()` crash there —
     * see `LegacyMariaDbSchemaGrammar`'s own docblock); this method never
     * touches a column, so it was always the right call.
     */
    private function checkpointTableExists(): bool
    {
        try {
            return \Illuminate\Support\Facades\Schema::hasTable('eb_crossref_sync_state');
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array<string, array{reason: string, attempts: int, last_attempt_at: string}> */
    private function decodeFailed(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded) || ! isset($decoded['failed']) || ! is_array($decoded['failed'])) {
            return [];
        }

        return $decoded['failed'];
    }

    /**
     * Count-only reconciliation, same honesty `GraphReconcileCommand`
     * already models for the trigger-fed universe: this compares row
     * counts, not field-by-field entity equality. The graph side queries
     * live Neo4j (`:G2gNode:<Label>` stamped with this exact
     * `source_table`), not the sync-state bookkeeping counter, so it
     * actually verifies the write landed rather than just that the command
     * attempted it.
     */
    private function reconcileTouchpoint(ProductGraphAdapter $adapter, string $touchpoint, CypherRunner $cypher, int $batchSize): void
    {
        $label = array_search($touchpoint, GraphSchema::crossReferenceLabels(), true);

        if ($label === false) {
            $this->error("No label maps to touchpoint '{$touchpoint}'.");

            return;
        }

        $totalSqlRows = DB::table($touchpoint)->count();
        // "Eligible" = what the adapter would actually sync (tenant-valid,
        // not a foreign/pilot-only Enterprise Brain tenant) — comparing
        // against the raw table count would ALWAYS show a mismatch for
        // hpbrain_evidence/hpbrain_entity_mappings, since most of their rows
        // belong to tenants that don't exist in this G2G instance by design.
        $scan = $this->scanTouchpoint($adapter, $touchpoint, $batchSize);

        $rows = $cypher->query(
            "MATCH (n:G2gNode:{$label}) WHERE n.source_table = \$table RETURN count(n) AS c",
            ['table' => $touchpoint]
        );
        $graphCount = (int) ($rows[0]['c'] ?? 0);

        $status = $scan['supported'] === $graphCount ? 'MATCH' : 'MISMATCH';

        $this->line(sprintf(
            '%-28s total_sql_rows=%-10d eligible=%-10d graph_nodes=%-10d %s (label=%s)',
            $touchpoint, $totalSqlRows, $scan['supported'], $graphCount, $status, $label
        ));

        if ($status === 'MISMATCH') {
            $this->warn("  {$touchpoint}: eligible={$scan['supported']} but graph has {$graphCount} — either sync hasn't run/completed yet, or some eligible rows failed (check --dry-run's checkpoint report).");
        }
    }
}
