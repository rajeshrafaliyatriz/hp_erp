<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Epic 5 — Intelligent Relationship Discovery & Graph Analytics.
 *
 * G2G has no candidate-edge review table to extend (unlike K-12's
 * `pal_concept_relations`), so this is a new one, for
 * `CompetencyRelationshipDiscoveryEngine`'s output: a proposed node-to-node
 * link the live graph does not yet carry, awaiting human review before it is
 * ever written back to Neo4j. Nothing in this migration, and nothing in the
 * discovery engine, writes to Neo4j — this table is SQL-only storage for a
 * suggestion.
 *
 * ── NAMING, DELIBERATELY NOT COPIED FROM A NEARBY MISTAKE ───────────────────
 *
 * `app/Domain/Graph/Enrichment/QuarantineRepository.php`, already in this
 * repo, writes to `hpbrain_kg_enrichment_quarantine` using EB's own
 * `tenant_id` column name and a `domain_context` that defaults to `'K-12'` —
 * a copy-pasted-without-adaptation artifact from a different epic, never
 * fixed because the table was never migrated. This table uses G2G's REAL
 * tenant column, `sub_institute_id` (confirmed via
 * `RequirePlatformRight::handle()`: `$tenant = (int)($user->sub_institute_id ?? 0)`),
 * carries no `domain_context` at all (there is only one domain here), and is
 * named `g2g_*` rather than borrowing another product's prefix.
 *
 * `source_uid`/`target_uid` (not `source_id`/`target_id`) match
 * `GraphSchema::key()`'s uid-based convention — every `:G2gNode` is matched
 * and MERGEd on `uid`, never Neo4j's internal id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('g2g_competency_relationship_candidates', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sub_institute_id')->index();
            $table->string('source_label', 64);
            // 191, not 255: both uids are in the unique key below, and live is MariaDB 10.1 where a utf8mb4 index column over 191 characters (767 bytes) is refused.
            $table->string('source_uid', 191);
            $table->string('target_label', 64);
            $table->string('target_uid', 191);
            $table->string('relationship_type', 64);
            // DISCOVERED|QUARANTINED|PENDING_APPROVAL|APPROVED|REJECTED — kept as a plain
            // string rather than an ENUM column so a future status can be added without an
            // ALTER TABLE ... MODIFY, consistent with GraphQuarantineRepository's analogous
            // `status` column elsewhere in this codebase.
            $table->string('status', 32)->default('DISCOVERED')->index();
            $table->decimal('confidence', 5, 4)->default(0);
            // JSON text in a LONGTEXT: live is MariaDB 10.1, which has no JSON type (10.2.7+). The code encodes and decodes it itself.
            $table->longText('evidence')->nullable();
            $table->string('discovery_method', 32);
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['sub_institute_id', 'source_uid', 'target_uid', 'relationship_type'],
                'g2g_rel_candidates_tenant_pair_type_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('g2g_competency_relationship_candidates');
    }
};
