<?php

namespace App\Console\Commands;

use App\Services\Graph\G2gGraphProjector;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Drains `g2g_graph_outbox` into Neo4j via G2gGraphProjector — the piece
 * that didn't exist: 144 live triggers write to this table correctly, but
 * nothing was reading it, so it has been accumulating unprocessed rows
 * since the triggers went live.
 *
 * Concurrency: claims a batch inside a short `SELECT ... FOR UPDATE`
 * transaction, flips those rows to `processing`, commits, then does the
 * Neo4j work OUTSIDE that transaction so a slow Bolt round trip never holds
 * a MySQL row lock. `SKIP LOCKED` is deliberately NOT used — this codebase
 * explicitly supports older MariaDB (see MariaDb101SafetyTest) where it may
 * not exist; a concurrent claim attempt blocks briefly instead of skipping,
 * which is acceptable because the actual concurrency guard is the scheduled
 * command's own `withoutOverlapping()->onOneServer()`, the same pattern
 * `events:project` already uses — this is defence in depth for a manual
 * second run, not the primary safety.
 */
class GraphDrainCommand extends Command
{
    protected $signature = 'g2g:graph-drain
                            {--batch-size= : Rows to claim per run (default: config neo4j.sync.batch_size)}
                            {--dry-run : Report what would be claimed without writing to Neo4j or changing outbox status}
                            {--requeue-dead-letters : Reset every dead_letter row back to pending and exit}';

    protected $description = 'Drain pending g2g_graph_outbox rows into Neo4j';

    /** The same as the schedule entry's withoutOverlapping() expiry. */
    private const ABANDONED_AFTER_MINUTES = 30;

    public function handle(G2gGraphProjector $projector): int
    {
        if ($this->option('requeue-dead-letters')) {
            $n = DB::table('g2g_graph_outbox')->where('status', 'dead_letter')->update([
                'status' => 'pending', 'attempts' => 0, 'next_retry_at' => null, 'last_error' => null,
            ]);
            $this->info("Requeued {$n} dead-letter row(s) back to pending.");

            return self::SUCCESS;
        }

        $batchSize = (int) ($this->option('batch-size') ?: config('neo4j.sync.batch_size', 500));
        $maxRetries = (int) config('neo4j.sync.max_retries', 5);
        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun) {
            $this->reclaimAbandoned($maxRetries);
        }

        $claimedIds = $dryRun ? $this->peekPendingIds($batchSize) : $this->claimBatch($batchSize);

        if ($claimedIds === []) {
            $this->info('Nothing pending.');

            return self::SUCCESS;
        }

        $rows = DB::table('g2g_graph_outbox')->whereIn('id', $claimedIds)->orderBy('id')->get();

        if ($dryRun) {
            $this->table(['id', 'table', 'operation', 'record_id', 'sub_institute_id'],
                $rows->map(fn ($r) => [$r->id, $r->source_table, $r->operation, $r->record_id, $r->sub_institute_id])->all());
            $this->warn('Dry run — nothing claimed, nothing written to Neo4j.');

            return self::SUCCESS;
        }

        $done = 0;
        $failed = 0;
        $deadLettered = 0;

        foreach ($rows as $row) {
            try {
                if ($row->operation === 'DELETE') {
                    $projector->deleteRecord($row->source_table, (int) $row->record_id);
                } else {
                    $projector->syncRecord($row->source_table, (int) $row->record_id, $row->sub_institute_id !== null ? (int) $row->sub_institute_id : null);
                }

                DB::table('g2g_graph_outbox')->where('id', $row->id)->update([
                    'status' => 'done', 'processed_at' => now(), 'last_error' => null,
                ]);
                $done++;
            } catch (Throwable $e) {
                $attempts = (int) $row->attempts + 1;
                Log::error('GraphDrainCommand: failed to project outbox row.', [
                    'outbox_id' => $row->id, 'table' => $row->source_table, 'record_id' => $row->record_id,
                    'attempt' => $attempts, 'error' => $e->getMessage(),
                ]);

                if ($attempts >= $maxRetries) {
                    DB::table('g2g_graph_outbox')->where('id', $row->id)->update([
                        'status' => 'dead_letter', 'attempts' => $attempts, 'last_error' => mb_substr($e->getMessage(), 0, 2000),
                    ]);
                    $deadLettered++;
                } else {
                    DB::table('g2g_graph_outbox')->where('id', $row->id)->update([
                        'status' => 'pending', 'attempts' => $attempts,
                        'next_retry_at' => now()->addSeconds($this->backoffSeconds($attempts)),
                        'last_error' => mb_substr($e->getMessage(), 0, 2000),
                    ]);
                    $failed++;
                }
            }
        }

        $this->info(sprintf(
            'Drained %d row(s): %d done, %d failed (will retry), %d dead-lettered.',
            count($rows), $done, $failed, $deadLettered
        ));

        return $deadLettered > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<int> */
    private function claimBatch(int $batchSize): array
    {
        $claimedIds = [];

        DB::transaction(function () use (&$claimedIds, $batchSize) {
            $ids = DB::table('g2g_graph_outbox')
                ->where('status', 'pending')
                ->where(fn ($q) => $q->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now()))
                ->orderBy('id')
                ->limit($batchSize)
                ->lockForUpdate()
                ->pluck('id')
                ->all();

            if ($ids !== []) {
                // While a row is processing, next_retry_at holds when it was taken, so an abandoned one can be told apart.
                DB::table('g2g_graph_outbox')->whereIn('id', $ids)->update(['status' => 'processing', 'next_retry_at' => now()]);
            }

            $claimedIds = $ids;
        });

        return $claimedIds;
    }

    /**
     * A drain that died mid-batch leaves its rows "processing" for ever. After the overlap lock has expired nothing can
     * still be working on them, so they go back to pending; each time counts as an attempt, so a row that kills the
     * worker ends in dead_letter instead of looping.
     */
    private function reclaimAbandoned(int $maxRetries): void
    {
        $abandoned = fn () => DB::table('g2g_graph_outbox')->where('status', 'processing')
            ->where(fn ($q) => $q->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now()->subMinutes(self::ABANDONED_AFTER_MINUTES)));

        $abandoned()->where('attempts', '>=', $maxRetries - 1)->update([
            'status' => 'dead_letter', 'last_error' => 'The drain stopped while working on this row.',
        ]);
        $n = $abandoned()->update(['status' => 'pending', 'attempts' => DB::raw('attempts + 1'), 'next_retry_at' => null]);
        if ($n > 0) {
            Log::warning("GraphDrainCommand: returned {$n} abandoned row(s) to pending.");
        }
    }

    /** @return list<int> */
    private function peekPendingIds(int $batchSize): array
    {
        return DB::table('g2g_graph_outbox')
            ->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now()))
            ->orderBy('id')
            ->limit($batchSize)
            ->pluck('id')
            ->all();
    }

    /** Exponential backoff, capped at 5 minutes: 10s, 20s, 40s, 80s, 160s, 300s, 300s... */
    private function backoffSeconds(int $attempts): int
    {
        return min(300, 10 * (2 ** min($attempts, 5)));
    }
}
