<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Epic 6 — Knowledge Graph Health Monitoring & Self-Improvement.
 *
 * Same three governance tables as `hpbrain_backend`'s
 * `2026_12_19_000001_create_graph_health_governance_tables.php`
 * (`graph_health_proposals`, `graph_entity_versions`,
 * `graph_health_audit_logs`), with ONE deliberate difference: the tenant
 * column is `sub_institute_id` — G2G's real tenant column — not EB's
 * `tenant_id`. Kept as a string column (not `unsignedBigInteger`) because
 * `GraphChangeGovernanceService`/`EloquentGraphGovernanceRepository` both
 * treat it as a generic string throughout (including the `'default'`
 * fallback), exactly as the ported EB code does — only the column NAME
 * changes, not its type or how the governance layer uses it.
 *
 * Write this file, do not run it — see this epic's own constraints.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('graph_health_proposals', function (Blueprint $table): void {
            $table->string('proposal_id', 64)->primary();
            $table->string('sub_institute_id', 64)->index();
            $table->string('product', 32)->default('default')->index();
            $table->string('status', 32)->default('pending_approval')->index();
            $table->string('category', 64);
            $table->string('action', 64);
            // The four JSON columns of this file are JSON text in a LONGTEXT: live is MariaDB 10.1, which has no JSON type (10.2.7+). The repository encodes and decodes them itself.
            $table->longText('target_ids');
            $table->longText('proposed_patch');
            $table->text('rationale')->nullable();
            $table->string('proposed_by', 128);
            $table->timestamp('proposed_at');
            $table->string('reviewed_by', 128)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_comment')->nullable();
            $table->string('applied_by', 128)->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();
        });

        Schema::create('graph_entity_versions', function (Blueprint $table): void {
            $table->id();
            $table->string('sub_institute_id', 64)->index();
            // 191, not 255: the column is indexed, and on MariaDB 10.1 (live) a utf8mb4 index column over 191 characters (767 bytes) is refused.
            $table->string('entity_key', 191)->index();
            $table->unsignedInteger('version');
            $table->string('proposal_id', 64)->index();
            $table->longText('before_state');
            $table->longText('after_state');
            $table->string('changed_by', 128);
            $table->timestamp('changed_at');
        });

        Schema::create('graph_health_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('sub_institute_id', 64)->index();
            $table->string('event', 64)->index();
            $table->string('proposal_id', 64)->index();
            $table->string('actor', 128);
            $table->longText('metadata')->nullable();
            $table->timestamp('occurred_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('graph_health_audit_logs');
        Schema::dropIfExists('graph_entity_versions');
        Schema::dropIfExists('graph_health_proposals');
    }
};
