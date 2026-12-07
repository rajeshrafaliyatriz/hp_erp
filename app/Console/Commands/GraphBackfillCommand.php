<?php

namespace App\Console\Commands;

use App\Services\Graph\G2gGraphProjector;
use App\Services\Graph\GraphSchema;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Resumable initial backfill: paginates a source table by primary key and
 * calls the SAME `G2gGraphProjector::syncRecord()` the drain command uses —
 * no second Cypher-writing code path. Checkpoints into the existing
 * `g2g_graph_backfill_state` table after every chunk, so a crash mid-run
 * resumes from the last completed chunk rather than restarting the table.
 *
 * SAFE BY DEFAULT: without `--execute`, this command writes to NEITHER
 * MySQL NOR Neo4j — it only reports what it would do. `--execute` also
 * REQUIRES `--table` (one table per invocation): an accidental
 * `php artisan g2g:graph-backfill --execute` with no table is refused
 * rather than silently backfilling all 48 tables. There is deliberately NO
 * `--reset` option — nothing here can rewind or erase existing progress;
 * that is a separate, explicitly-approved operation if ever needed.
 *
 * ── FAILURE RECOVERY (found during review, fixed before any real run) ───────
 *
 * The forward cursor (`last_id`) and "did this row actually succeed" used to
 * be the same variable: `$lastId = $id` ran unconditionally in the catch
 * block too, so a row that threw (a transient Neo4j hiccup, say) was skipped
 * by every future run forever — the only trace was an aggregate counter, not
 * which row.
 *
 * Fixed by decoupling them. The cursor still only ever moves forward (a row
 * is "seen" exactly once by the forward scan, succeed or fail — that part
 * was already correct and is unchanged). What changes is that a failure is
 * now ALSO recorded, by id, in a small JSON map — reason, attempts,
 * last_attempt_at — persisted in `g2g_graph_backfill_state.last_error`
 * (already a nullable TEXT column, currently NULL on all 48 live rows; no
 * migration needed). Every run retries that map FIRST, before continuing
 * the forward scan. A row leaves the map the moment it succeeds, whichever
 * phase retries it. A row that keeps failing stays in the map — visible,
 * discoverable, retried again next run — indefinitely; there is no
 * attempts cap or dead-letter cutoff here (unlike the drain command, which
 * has one via the outbox's own columns), because nothing in this phase's
 * brief asked for one and adding an unrequested cutoff would just be a new
 * way to silently stop retrying.
 */
class GraphBackfillCommand extends Command
{
    protected $signature = 'g2g:graph-backfill
                            {table? : The source table to backfill (positional form of --table)}
                            {--table= : The source table to backfill (required with --execute)}
                            {--execute : Actually write to Neo4j and advance the checkpoint. Without this, the command only reports.}
                            {--dry-run : Explicitly request the (already-default) read-only report. Rejected together with --execute.}
                            {--batch-size=500 : Rows per chunk}';

    protected $description = 'Resumable backfill of one source table into Neo4j, checkpointed via g2g_graph_backfill_state. Dry-run unless --execute is given.';

    public function handle(G2gGraphProjector $projector): int
    {
        $execute = (bool) $this->option('execute');
        $dryRun = (bool) $this->option('dry-run');
        $table = $this->argument('table') ?? $this->option('table');
        $batchSize = max(1, (int) $this->option('batch-size'));

        if ($execute && $dryRun) {
            $this->error('--execute and --dry-run are mutually exclusive — pick one.');

            return self::FAILURE;
        }

        if ($execute && $table === null) {
            $this->error('--execute requires a table (positional or --table=<name>) — a bulk backfill across every table is not a one-flag operation.');

            return self::FAILURE;
        }

        $tables = $table !== null ? [$table] : array_keys(array_merge(GraphSchema::nodes(), GraphSchema::edges()));

        foreach ($tables as $t) {
            if (! GraphSchema::isNodeTable($t) && ! GraphSchema::isEdgeTable($t)) {
                $this->error("'{$t}' is not a table GraphSchema knows about.");

                return self::FAILURE;
            }
        }

        foreach ($tables as $t) {
            $execute ? $this->executeTable($projector, $t, $batchSize) : $this->reportTable($t);
        }

        if (! $execute) {
            $this->warn('Dry run — nothing was written to MySQL or Neo4j. Pass --table=<name> --execute to actually backfill one table.');
        }

        return self::SUCCESS;
    }

    private function pk(string $table): string
    {
        return GraphSchema::isNodeTable($table) ? GraphSchema::nodes()[$table]['pk'] : 'id';
    }

    private function reportTable(string $table): void
    {
        $pk = $this->pk($table);
        $state = DB::table('g2g_graph_backfill_state')->where('source_table', $table)->first();
        $totalRows = DB::table($table)->count();
        $lastId = $state->last_id ?? 0;
        $remaining = DB::table($table)->where($pk, '>', $lastId)->count();
        $failedIds = $this->decodeFailedIds($state->last_error ?? null);

        $this->line(sprintf(
            '%-32s status=%-10s last_id=%-8d total_rows=%-8d remaining=%-8d processed=%-8d failed=%-5d retryable_ids=%s',
            $table, $state->status ?? 'not started', $lastId, $totalRows, $remaining, $state->processed_rows ?? 0,
            count($failedIds), $failedIds === [] ? '-' : implode(',', array_slice(array_keys($failedIds), 0, 5)) . (count($failedIds) > 5 ? '...' : '')
        ));
    }

    private function executeTable(G2gGraphProjector $projector, string $table, int $batchSize): void
    {
        $pk = $this->pk($table);

        $state = DB::table('g2g_graph_backfill_state')->where('source_table', $table)->first();

        if ($state === null) {
            DB::table('g2g_graph_backfill_state')->insert([
                'source_table' => $table, 'last_id' => 0, 'total_rows' => DB::table($table)->count(),
                'processed_rows' => 0, 'failed_rows' => 0, 'status' => 'running', 'started_at' => now(), 'updated_at' => now(),
            ]);
            $lastId = 0;
            $failedIds = [];
        } else {
            // RESUME: continue from the existing checkpoint rather than
            // restart — this is the entire point of tracking last_id.
            $lastId = (int) $state->last_id;
            $failedIds = $this->decodeFailedIds($state->last_error);
            DB::table('g2g_graph_backfill_state')->where('source_table', $table)->update([
                'status' => 'running', 'started_at' => $state->started_at ?? now(),
            ]);
        }

        $this->info("Backfilling {$table} from {$pk} > {$lastId}, retrying " . count($failedIds) . ' previously-failed row(s)...');

        // Phase A: retry every row still in the failure map FIRST, before
        // touching anything new. Does not move $lastId at all — these ids
        // are, by construction, all <= $lastId already (the forward scan
        // only ever records a failure for a row it has already passed).
        foreach (array_chunk(array_keys($failedIds), $batchSize) as $idsChunk) {
            $rows = DB::table($table)->whereIn($pk, $idsChunk)->get([$pk]);
            $processed = $this->processChunk($projector, $table, $pk, $rows, $failedIds);
            $this->persistProgress($table, $lastId, $failedIds, $processed);
            $this->line("  {$table}: retried " . count($idsChunk) . " previously-failed row(s), +{$processed} now succeeded, " . count($failedIds) . ' still failing');
        }

        // Phase B: the forward scan, unchanged in shape from before — a row
        // is "seen" exactly once here, success or failure, and $lastId
        // always advances past it. The only change is that a failure here
        // is now ALSO recorded in $failedIds instead of just counted.
        while (true) {
            $rows = DB::table($table)->where($pk, '>', $lastId)->orderBy($pk)->limit($batchSize)->get([$pk]);

            if ($rows->isEmpty()) {
                break;
            }

            $processed = $this->processChunk($projector, $table, $pk, $rows, $failedIds);
            foreach ($rows as $row) {
                $lastId = (int) $row->{$pk};
            }

            $this->persistProgress($table, $lastId, $failedIds, $processed);
            $this->line("  {$table}: chunk done, last_id={$lastId}, +{$processed} processed, " . count($failedIds) . ' total still failing');
        }

        DB::table('g2g_graph_backfill_state')->where('source_table', $table)->update([
            'status' => 'completed', 'completed_at' => now(), 'updated_at' => now(),
        ]);

        $this->info("{$table}: completed.");
    }

    /**
     * Attempts every given row exactly once, mutating `$failedIds` by
     * reference: a success removes the id's entry (whether it was a fresh
     * row or a retry); a failure adds/updates it with the latest reason,
     * an incremented attempt count, and a timestamp. Returns how many
     * succeeded, for the processed_rows counter.
     *
     * @param  array<int, array{reason: string, attempts: int, last_attempt_at: string}>  $failedIds
     */
    private function processChunk(G2gGraphProjector $projector, string $table, string $pk, iterable $rows, array &$failedIds): int
    {
        $processed = 0;

        foreach ($rows as $row) {
            $id = (int) $row->{$pk};

            try {
                $projector->syncRecord($table, $id); // no outbox tenant — resolved from the row's own column
                $processed++;
                unset($failedIds[$id]);
            } catch (Throwable $e) {
                $attempts = ($failedIds[$id]['attempts'] ?? 0) + 1;
                $failedIds[$id] = [
                    'reason' => mb_substr($e->getMessage(), 0, 500),
                    'attempts' => $attempts,
                    'last_attempt_at' => now()->toIso8601String(),
                ];
                Log::error('GraphBackfillCommand: failed to project row.', [
                    'table' => $table, 'id' => $id, 'attempts' => $attempts, 'error' => $e->getMessage(),
                ]);
            }
        }

        return $processed;
    }

    /**
     * One atomic UPDATE per chunk, same as before the failure-recovery fix —
     * this is what makes a crash mid-chunk safe: nothing about this chunk
     * (cursor position, processed count, or the failure map) is persisted
     * until the whole chunk has been attempted, so a resume re-attempts the
     * same rows rather than silently losing track of partial progress.
     *
     * @param  array<int, array{reason: string, attempts: int, last_attempt_at: string}>  $failedIds
     */
    private function persistProgress(string $table, int $lastId, array $failedIds, int $processedDelta): void
    {
        DB::table('g2g_graph_backfill_state')->where('source_table', $table)->update([
            'last_id' => $lastId,
            'processed_rows' => DB::raw('processed_rows + ' . $processedDelta),
            'failed_rows' => count($failedIds),
            'last_error' => $failedIds === [] ? null : json_encode(['failed' => $failedIds]),
            'updated_at' => now(),
        ]);
    }

    /**
     * @return array<int, array{reason: string, attempts: int, last_attempt_at: string}>
     */
    private function decodeFailedIds(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        // Defensive, not expected in practice: this column is NULL on every
        // live row today. If it ever held something else (a plain-text
        // message from a format this method doesn't recognise), start fresh
        // rather than crash the whole backfill over an unparsable string.
        if (!is_array($decoded) || !isset($decoded['failed']) || !is_array($decoded['failed'])) {
            return [];
        }

        return $decoded['failed'];
    }
}
