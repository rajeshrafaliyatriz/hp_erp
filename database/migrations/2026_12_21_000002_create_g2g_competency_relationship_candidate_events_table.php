<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Epic 5 companion to `2026_12_21_000001_create_g2g_competency_relationship_candidates_table.php`:
 * an append-only event ledger for one candidate's lifecycle (discovered,
 * requeued, status changed, reviewed), the same "never overwrite history,
 * only append to it" shape `graph_health_audit_logs` uses for Epic 6's
 * governance trail. Kept as its own table rather than extra columns on the
 * candidate row so a candidate can be re-discovered or re-reviewed without
 * losing the record of what happened to it the first time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('g2g_competency_relationship_candidate_events', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('candidate_id');
            $table->unsignedBigInteger('sub_institute_id');
            // discovered|requeued|status_changed|reviewed|applied — free-form, validated in
            // application code rather than constrained here, same reasoning as the
            // candidate table's own `status` column.
            $table->string('event_type', 32);
            $table->string('from_status', 32)->nullable();
            $table->string('to_status', 32)->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            // JSON text in a LONGTEXT: live is MariaDB 10.1, which has no JSON type (10.2.7+).
            $table->longText('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            // Explicit short name: Laravel's default convention
            // (`{table}_{column}_foreign`) exceeds MySQL's 64-character
            // identifier limit for these two long table names.
            $table->foreign('candidate_id', 'g2g_crc_events_candidate_fk')
                ->references('id')
                ->on('g2g_competency_relationship_candidates')
                ->cascadeOnDelete();

            $table->index(['candidate_id', 'created_at'], 'g2g_crc_events_candidate_created_idx');
            $table->index('sub_institute_id', 'g2g_crc_events_sub_institute_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('g2g_competency_relationship_candidate_events');
    }
};
