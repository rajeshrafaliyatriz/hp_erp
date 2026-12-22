<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Checkpoint table for `g2g:eb-crossref-sync`, one row per Enterprise Brain
 * touchpoint (`hpbrain_signals`, `hpbrain_evidence`, `hpbrain_reasoning_steps`,
 * `hpbrain_entity_mappings`). Modeled on `g2g_graph_backfill_state`'s
 * resumable-cursor + JSON-failure-map shape (see `GraphBackfillCommand`), but
 * a separate table because the semantics differ: `g2g_graph_backfill_state`
 * means "one-time backfill, done forever" for a trigger-fed table;
 * `eb_crossref_sync_state` means "the last cursor position of an ongoing,
 * recurring poll" against a table hp_erp doesn't own and has no trigger feed
 * for. `last_cursor` is a string, not an int, because `hpbrain_signals.id`
 * (and likely its siblings) is a UUID, not an auto-increment integer.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('eb_crossref_sync_state')) {
            return;
        }

        Schema::create('eb_crossref_sync_state', function ($table) {
            $table->id();
            $table->string('touchpoint', 64)->unique('uq_eb_crossref_touchpoint');
            $table->string('last_cursor', 191)->nullable();
            $table->unsignedBigInteger('total_rows_seen')->default(0);
            $table->unsignedBigInteger('processed_rows')->default(0);
            $table->unsignedBigInteger('failed_rows')->default(0);
            $table->enum('status', ['pending', 'running', 'completed', 'failed'])->default('pending');
            $table->text('last_error')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('updated_at')->nullable();
        });
    }

    /**
     * DATA LOSS ON ROLLBACK, BY NECESSITY — documented explicitly, not
     * buried in a one-line `dropIfExists`: this drops the table outright,
     * which erases every touchpoint's `last_cursor` (so the next sync
     * starts over from the beginning of each `hpbrain_*` table rather than
     * resuming), `processed_rows`/`failed_rows` counters, and the JSON
     * failure map of any row still pending retry. It does NOT touch Neo4j
     * or any `hpbrain_*`/G2G source data — only this layer's own
     * checkpoint bookkeeping. A re-run after rollback is safe (every write
     * is idempotent `MERGE`, see `G2gGraphProjector`), just not free: it
     * re-scans and re-MERGEs rows already synced instead of skipping them.
     */
    public function down(): void
    {
        Schema::dropIfExists('eb_crossref_sync_state');
    }
};
