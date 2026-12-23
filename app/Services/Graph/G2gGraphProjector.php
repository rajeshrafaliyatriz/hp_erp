<?php

namespace App\Services\Graph;

use App\Domain\KnowledgeGraph\Adapters\CrossRefEdge;
use App\Domain\KnowledgeGraph\Adapters\CrossRefRecord;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Applies one outbox row (or, for the backfill command, one SQL row read
 * directly) to Neo4j — idempotent MERGE for INSERT/UPDATE, matched-and-
 * removed for DELETE. Reads its entire model from GraphSchema; this class
 * is the engine, GraphSchema is the data.
 *
 * Every write is scoped to `:G2gNode` and stamped with `source_table`/
 * `source_pk` (doc §3.2), so delete can always target the exact node/edge a
 * SQL row produced without ever touching the pre-existing, unrelated
 * non-`:G2gNode` data that shares this Neo4j instance (`:Content`,
 * `:Ability`, `:Skill`, `:Knowledge`, `:Misconception`, legacy `:Student`,
 * and `:Signal`, `:Evidence`, `:Case`, `:Hypothesis`, `:Recommendation` —
 * the latter five belong to **Enterprise Brain** (`hp-enterprise-brain`,
 * internal code `eb`), a separate product that shares this app's MySQL
 * database under an `hpbrain_*` table prefix but has its own codebase
 * elsewhere).
 */
class G2gGraphProjector
{
    public function __construct(private CypherRunner $cypher)
    {
    }

    /**
     * Upsert path: re-read the current SQL row and project it. Used for
     * outbox operation INSERT/UPDATE, and directly by the backfill command.
     *
     * `$outboxTenantId` is the tenant the OUTBOX row carried at capture
     * time — used only for the one table whose own column is unreliable
     * (`s_mobility_talent_pool_members`, see GraphSchema) and as a
     * fallback when a table's own column is legitimately null but the
     * capture-time value was not.
     */
    public function syncRecord(string $table, int $id, ?int $outboxTenantId = null): void
    {
        if (GraphSchema::isNodeTable($table)) {
            $this->syncNode($table, $id, $outboxTenantId);

            return;
        }

        if (GraphSchema::isEdgeTable($table)) {
            $this->syncEdge($table, $id, $outboxTenantId);

            return;
        }

        Log::warning('G2gGraphProjector: unknown source_table, skipping.', ['table' => $table, 'id' => $id]);
    }

    /**
     * Delete path: deliberately does NOT re-read SQL (for a hard DELETE the
     * row is already gone). Node and edge deletes both match purely on
     * `{source_table, source_pk}`, which every write already stamps — no
     * tenant or uid recomputation needed to delete something by the
     * identity it was written under.
     */
    public function deleteRecord(string $table, int $id): void
    {
        if (GraphSchema::isNodeTable($table)) {
            $def = GraphSchema::nodes()[$table];

            if ($def['enriches'] === 'tenant_is_org_id') {
                // org_details enriches the Organization node owned by
                // school_setup — deleting the org_details row must only
                // clear the properties IT contributed, never DETACH DELETE
                // the Organization node itself.
                $this->cypher->run(
                    'MATCH (n:G2gNode:Organization {source_table: $table, source_pk: $pk})
                     REMOVE n.legalName, n.organizationType, n.industry, n.website, n.contactEmail',
                    ['table' => $table, 'pk' => $id]
                );

                return;
            }

            $this->cypher->run(
                'MATCH (n:G2gNode {source_table: $table, source_pk: $pk}) DETACH DELETE n',
                ['table' => $table, 'pk' => $id]
            );

            return;
        }

        if (GraphSchema::isEdgeTable($table)) {
            $this->cypher->run(
                'MATCH ()-[r {source_table: $table, source_pk: $pk}]->() DELETE r',
                ['table' => $table, 'pk' => $id]
            );

            return;
        }

        Log::warning('G2gGraphProjector: unknown source_table on delete, skipping.', ['table' => $table, 'id' => $id]);
    }

    // ──────────────────── Cross-Reference (product-scoped) ────────────────────
    //
    // Writes for a `ProductGraphAdapter`'s pulled rows (today: only
    // `EnterpriseBrainGraphAdapter`, reading `hpbrain_*`). Deliberately
    // separate from syncRecord()/deleteRecord() above: those two dispatch
    // purely off `GraphSchema::nodes()`/`edges()`, the 48-table trigger/outbox
    // universe, and must stay that way so `GraphBackfillCommand`/
    // `GraphReconcileCommand` — which iterate those same two maps directly —
    // never mistake a polled foreign table for an outbox-fed one. These
    // methods never call `DB::table()` themselves; the adapter has already
    // read the row and resolved its tenant (including the
    // `hpbrain_entity_mappings` string/`'*'` convention down to a nullable
    // int) before handing it a `CrossRefRecord`.

    /**
     * Upsert path for one cross-reference row — same idempotent
     * `MERGE ... SET n += $props` as every other node write, reusing
     * `mergeNode()`, just keyed on a product-scoped uid (`eb:Label:tenant:pk`)
     * instead of `g2g:Label:tenant:pk` so it can never collide with an
     * existing G2G-native node of a similarly-named label.
     */
    public function upsertCrossReferenceNode(CrossRefRecord $record, string $touchpoint, string $sourceProduct, string $schemaVersion): void
    {
        $uid = $this->crossRefUid($sourceProduct, $record->label, $record->tenantId, $record->sourcePk);

        $props = $record->properties;
        $props['sub_institute_id'] = $record->tenantId;
        $props['source_table'] = $touchpoint;
        $props['source_pk'] = $record->sourcePk;
        $props['source_product'] = $sourceProduct;
        $props['source_schema_version'] = $schemaVersion;
        $props['synced_at'] = now()->toIso8601String();

        $this->mergeNode($record->label, $uid, $props);

        foreach ($record->edges as $edge) {
            $this->upsertCrossReferenceEdge($record, $edge, $touchpoint, $sourceProduct, $schemaVersion);
        }
    }

    /**
     * Assumes at most one edge of a given `$edge->type` per source row —
     * true for all 4 touchpoints today (`EbSignal`-&gt;`ABOUT` either exists
     * once or not at all; `EbEvidence`-&gt;`EVIDENCE_FOR` and
     * `EbReasoningStep`-&gt;`REASONING_FOR` are exactly one each). A future
     * touchpoint producing several edges per row would need a composite
     * `source_pk` here (as the trigger-fed edge tables never need to,
     * because each of THEIR rows already IS one edge instance) — revisit
     * this assumption before reusing it for one.
     *
     * Stamps `source_product`/`source_schema_version` on the RELATIONSHIP
     * itself, not just the node — added specifically so a rollback or
     * reconciliation query can identify "every relationship this
     * integration created" by the relationship's own properties alone,
     * the same multi-signal ownership check `upsertCrossReferenceNode()`
     * already gives nodes, without having to infer edge ownership from
     * which node it happens to touch (a `g2g:Person` node's own
     * relationships are NOT owned by this integration even when one of
     * them happens to be this ABOUT edge — the edge's own stamp is what
     * actually proves it, not proximity to an `eb:` node).
     */
    private function upsertCrossReferenceEdge(CrossRefRecord $from, CrossRefEdge $edge, string $touchpoint, string $sourceProduct, string $schemaVersion): void
    {
        $fromUid = $this->crossRefUid($sourceProduct, $from->label, $from->tenantId, $from->sourcePk);

        if ($edge->toProduct === $sourceProduct) {
            $targetUid = $this->crossRefUid($sourceProduct, $edge->toLabel, $from->tenantId, $edge->toPk);
        } elseif ($edge->toProduct === 'g2g') {
            if ($from->tenantId === null) {
                Log::warning('G2gGraphProjector: cannot link a tenant-less cross-reference node to a g2g node, skipping edge.', [
                    'touchpoint' => $touchpoint, 'source_pk' => $from->sourcePk, 'to_label' => $edge->toLabel,
                ]);

                return;
            }

            $targetUid = $this->nodeUid($edge->toLabel, $from->tenantId, (int) $edge->toPk);
        } else {
            Log::warning('G2gGraphProjector: unknown cross-reference edge target product, skipping.', ['product' => $edge->toProduct]);

            return;
        }

        $props = $edge->properties;
        $props['source_product'] = $sourceProduct;
        $props['source_schema_version'] = $schemaVersion;

        $this->writeEdgeInstance($touchpoint, $from->sourcePk, $edge->type, $fromUid, $from->label, $targetUid, $edge->toLabel, $props);
    }

    /**
     * Delete path for one cross-reference node or edge, matched purely on
     * `{source_table, source_pk}` — same identity every write stamps,
     * mirroring `deleteRecord()`'s own matching but accepting a non-integer
     * `$sourcePk` (the foreign table's own primary key, often a UUID).
     */
    public function deleteCrossReferenceRecord(string $touchpoint, int|string $sourcePk, bool $isEdge = false): void
    {
        if ($isEdge) {
            $this->cypher->run(
                'MATCH ()-[r {source_table: $table, source_pk: $pk}]->() DELETE r',
                ['table' => $touchpoint, 'pk' => $sourcePk]
            );

            return;
        }

        $this->cypher->run(
            'MATCH (n:G2gNode {source_table: $table, source_pk: $pk}) DETACH DELETE n',
            ['table' => $touchpoint, 'pk' => $sourcePk]
        );
    }

    private function crossRefUid(string $product, string $label, ?int $tenantId, string $pk): string
    {
        $prefix = match ($product) {
            'enterprise_brain' => 'eb',
            'g2g' => 'g2g',
            default => $product,
        };
        $tenantPart = $tenantId !== null ? (string) $tenantId : 'global';

        return "{$prefix}:{$label}:{$tenantPart}:{$pk}";
    }

    // ───────────────────────────── Nodes ─────────────────────────────────

    private function syncNode(string $table, int $id, ?int $outboxTenantId): void
    {
        $def = GraphSchema::nodes()[$table];
        $row = DB::table($table)->where($def['pk'], $id)->first();

        if ($row === null) {
            // Row is gone — a hard delete the outbox recorded as UPDATE/INSERT
            // is not possible, but a race with a since-superseded outbox
            // entry is. Fall back to the delete path rather than crash.
            $this->deleteRecord($table, $id);

            return;
        }

        if (isset($row->deleted_at) && $row->deleted_at !== null) {
            $this->deleteRecord($table, $id);

            return;
        }

        $tenantId = $this->resolveTenant($def, $row, $outboxTenantId);

        if ($tenantId === null) {
            Log::warning('G2gGraphProjector: no tenant resolvable, skipping node sync.', ['table' => $table, 'id' => $id]);

            return;
        }

        $kasbaType = GraphSchema::kasbaTypeFor($table);
        $uid = $kasbaType !== null
            ? $this->kasbaUid($tenantId, $kasbaType, $id)
            : ($def['enriches'] === 'tenant_is_org_id'
                ? $this->nodeUid('Organization', $tenantId, $tenantId)
                : $this->nodeUid($def['label'], $tenantId, $id));

        $props = $this->buildProperties($def['properties'], $row);

        // sub_institute_id is safe to stamp regardless of who's writing —
        // every contributor to a shared node must agree on the same tenant
        // anyway. source_table/source_pk are different: they identify the
        // OWNING row for delete purposes, and an enrichment table (org_details)
        // doesn't own this uid — school_setup does. Skipping them here means
        // that if org_details is ever synced before school_setup has created
        // the node at all, the resulting stub is still correctly tenant-stamped
        // even though it's not yet deletable by source_table — it will be, once
        // school_setup's own sync (which always re-sets these) catches up.
        $props['sub_institute_id'] = $tenantId;

        if ($def['enriches'] === null) {
            $props['source_table'] = $table;
            $props['source_pk'] = $id;
        }

        $this->mergeNode($def['label'], $uid, $props);

        foreach ($def['relationships'] as $rel) {
            $this->syncFkRelationship($uid, $tenantId, $rel, $row);
        }
    }

    private function syncFkRelationship(string $sourceUid, int $tenantId, array $rel, object $row): void
    {
        $reverse = $rel['reverse'] ?? false;

        // N:1 from this node's end regardless of arrow direction, so the
        // old edge of this type at THIS node's end is deleted before a
        // (possibly different) new one is created from the current FK value.
        $this->cypher->run(
            $reverse
                ? 'MATCH (s:G2gNode {uid: $uid})<-[old:'.$rel['type'].']-() DELETE old'
                : 'MATCH (s:G2gNode {uid: $uid})-[old:'.$rel['type'].']->() DELETE old',
            ['uid' => $sourceUid]
        );

        $fkValue = $row->{$rel['fk_column']} ?? null;

        if ($fkValue === null) {
            return;
        }

        $targetUid = $this->nodeUid($rel['to_label'], $tenantId, (int) $fkValue);

        $this->cypher->run(
            $reverse
                ? "MATCH (s:G2gNode {uid: \$sourceUid})
                   MERGE (t:G2gNode {uid: \$targetUid}) ON CREATE SET t:{$rel['to_label']}
                   MERGE (t)-[:{$rel['type']}]->(s)"
                : "MATCH (s:G2gNode {uid: \$sourceUid})
                   MERGE (t:G2gNode {uid: \$targetUid}) ON CREATE SET t:{$rel['to_label']}
                   MERGE (s)-[:{$rel['type']}]->(t)",
            ['sourceUid' => $sourceUid, 'targetUid' => $targetUid]
        );
    }

    private function resolveTenant(array $def, object $row, ?int $outboxTenantId): ?int
    {
        if ($def['enriches'] === 'tenant_is_org_id') {
            $v = $row->sub_institute_id ?? $outboxTenantId;

            return $v !== null ? (int) $v : null;
        }

        // 'outbox' mode: the trigger already resolved tenant correctly for
        // every node table (verified per-table against the live trigger
        // bodies) — prefer it, falling back to the row's own column only if
        // the outbox value is somehow missing (e.g. direct backfill, which
        // has no outbox row at all).
        if ($outboxTenantId !== null) {
            return $outboxTenantId;
        }

        return isset($row->sub_institute_id) && $row->sub_institute_id !== null ? (int) $row->sub_institute_id : null;
    }

    // ───────────────────────────── Edges ─────────────────────────────────

    private function syncEdge(string $table, int $id, ?int $outboxTenantId): void
    {
        $def = GraphSchema::edges()[$table];
        $row = DB::table($table)->where('id', $id)->first();

        if ($row === null) {
            $this->deleteRecord($table, $id);

            return;
        }

        if ($def['soft_delete'] && isset($row->deleted_at) && $row->deleted_at !== null) {
            $this->deleteRecord($table, $id);

            return;
        }

        if ($def['resolver'] !== null) {
            $this->{$def['resolver']}($table, $id, $row, $outboxTenantId);

            return;
        }

        $tenantId = $outboxTenantId ?? (isset($row->sub_institute_id) ? (int) $row->sub_institute_id : null);

        if ($tenantId === null) {
            Log::warning('G2gGraphProjector: no tenant resolvable, skipping edge sync.', ['table' => $table, 'id' => $id]);

            return;
        }

        $fromPk = (int) $row->{$def['from']['column']};
        $toPk = (int) $row->{$def['to']['column']};

        $fromUid = $this->nodeUid($def['from']['label'], $this->realTenantOrFallback($def['from']['label'], $fromPk, $tenantId), $fromPk);
        $toUid = $this->nodeUid($def['to']['label'], $this->realTenantOrFallback($def['to']['label'], $toPk, $tenantId), $toPk);

        $this->writeEdgeInstance($table, $id, $def['type'], $fromUid, $def['from']['label'], $toUid, $def['to']['label'], $this->buildProperties($def['properties'], $row));
    }

    /**
     * An edge endpoint's uid must be built from ITS OWN genuine tenant, never assumed to
     * match the edge row's tenant — an edge can legitimately reference a row that belongs to
     * a different tenant (e.g. a Framework referencing a Competency it doesn't own). Assuming
     * they match silently MERGEs a new, wrong-tenant stub node instead of matching the real
     * one, since the computed uid never matches the target's actual uid. Confirmed live,
     * 2026-12-23: 32 of 299 live :Competency nodes were exactly this — empty stubs with only
     * a uid, baking in the Framework's tenant instead of the Competency's real one.
     *
     * Falls back to $fallbackTenantId (the edge row's own tenant — the previous, buggy
     * behaviour) only when the referenced row's real tenant can't be determined at all (the
     * row's table has no sub_institute_id column, the row is gone, or no table maps to this
     * label) — a same-tenant edge is unaffected either way.
     */
    private function realTenantOrFallback(string $label, int $pk, int $fallbackTenantId): int
    {
        $table = $this->tableForLabel($label);

        if ($table === null) {
            return $fallbackTenantId;
        }

        try {
            $nodeDef = GraphSchema::nodes()[$table] ?? null;
            $value = $nodeDef === null ? null : DB::table($table)->where($nodeDef['pk'], $pk)->value('sub_institute_id');
        } catch (\Throwable) {
            return $fallbackTenantId;
        }

        return $value !== null ? (int) $value : $fallbackTenantId;
    }

    private function tableForLabel(string $label): ?string
    {
        foreach (GraphSchema::nodes() as $table => $def) {
            if ($def['label'] === $label) {
                return $table;
            }
        }

        return null;
    }

    /**
     * Deletes any existing instance of this exact outbox-tracked edge
     * (wherever its endpoints currently are, in case an FK column changed
     * since the last sync) and recreates it fresh — correct even across an
     * endpoint change, at the cost of a second round trip.
     */
    private function writeEdgeInstance(string $table, int|string $id, string $type, string $fromUid, string $fromLabel, string $toUid, string $toLabel, array $props): void
    {
        $this->cypher->run(
            'MATCH ()-[r {source_table: $table, source_pk: $pk}]->() DELETE r',
            ['table' => $table, 'pk' => $id]
        );

        $props['source_table'] = $table;
        $props['source_pk'] = $id;

        $this->cypher->run(
            "MERGE (a:G2gNode {uid: \$fromUid}) ON CREATE SET a:{$fromLabel}
             MERGE (b:G2gNode {uid: \$toUid}) ON CREATE SET b:{$toLabel}
             MERGE (a)-[r:{$type} {source_table: \$table, source_pk: \$pk}]->(b)
             SET r += \$props",
            ['fromUid' => $fromUid, 'toUid' => $toUid, 'table' => $table, 'pk' => $id, 'props' => $props]
        );
    }

    // ───────────────────── Special per-table resolvers ─────────────────────

    /**
     * Found during Phase 1 self-review: every resolver below used to inline
     * `$outboxTenantId ?? (int) $row->sub_institute_id`, which silently casts
     * a genuinely null tenant to integer 0 instead of skipping — producing a
     * bogus `g2g:<Label>:0:<pk>` node/edge rather than no write at all. Two
     * of the five (`s_user_skill_jobrole`, `lms_session_registrations`) have
     * a *nullable* `sub_institute_id` column, so this was reachable, not
     * theoretical. Centralising the null-safe version here (matching the
     * generic edge path's existing behaviour) closes it for all five at
     * once, including the three backed by a NOT NULL column today — schema
     * nullability is not something this class should have to re-verify
     * forever to stay safe.
     */
    private function resolveEdgeTenant(object $row, ?int $outboxTenantId): ?int
    {
        if ($outboxTenantId !== null) {
            return $outboxTenantId;
        }

        return isset($row->sub_institute_id) && $row->sub_institute_id !== null ? (int) $row->sub_institute_id : null;
    }

    /**
     * competency_kasba_item: doc §5.1 — skipped entirely while `item_id IS
     * NULL` (a label-only row with no linked catalogue item yet).
     */
    private function competencyKasbaItem(string $table, int $id, object $row, ?int $outboxTenantId): void
    {
        $tenantId = $this->resolveEdgeTenant($row, $outboxTenantId);

        if ($row->item_id === null || $tenantId === null) {
            $this->cypher->run('MATCH ()-[r {source_table: $table, source_pk: $pk}]->() DELETE r', ['table' => $table, 'pk' => $id]);

            return;
        }

        $fromUid = $this->nodeUid('Competency', $tenantId, (int) $row->competency_id);
        $toUid = $this->kasbaUid($tenantId, (string) $row->kasba_type, (int) $row->item_id);

        $this->writeEdgeInstance($table, $id, 'HAS_KASBA_ITEM', $fromUid, 'Competency', $toUid, 'KasbaItem', $this->buildProperties(['weight' => ['column' => 'weight', 'type' => 'float']], $row));
    }

    /**
     * s_user_skill_jobrole: target is always a KasbaItem typed 'skill'.
     *
     * L1-C (7 Dec 2026): the edge is built from the MIGRATED role-skill reference (`role_skill_reference`, reached through `legacy_skill_map`), by key. The old row's own `skill_id` is NULL on
     * every row, so it never produced an edge. The old row is still what the outbox and the backfill name (its triggers are live), so the edge stays stamped with the old row and a delete of
     * that row still removes it. When the migration tables do not exist (an older database), or a row has no reference, the old `skill_id` path below is the fallback, exactly as before.
     */
    private function skillJobroleMap(string $table, int $id, object $row, ?int $outboxTenantId): void
    {
        $tenantId = $this->resolveEdgeTenant($row, $outboxTenantId);

        if ($tenantId === null) {
            $this->cypher->run('MATCH ()-[r {source_table: $table, source_pk: $pk}]->() DELETE r', ['table' => $table, 'pk' => $id]);

            return;
        }

        $reference = $this->roleSkillReferenceFor($tenantId, $id);

        if ($reference !== null) {
            // one edge per reference: a held row, or a duplicate collapsed into another old row, writes none
            $winner = $reference !== false && ($reference->legacy_row_id === null || (int) $reference->legacy_row_id === $id);

            if (! $winner) {
                $this->cypher->run('MATCH ()-[r {source_table: $table, source_pk: $pk}]->() DELETE r', ['table' => $table, 'pk' => $id]);

                return;
            }

            $this->writeEdgeInstance(
                $table,
                $id,
                'REQUIRES_SKILL',
                $this->nodeUid('JobRole', $tenantId, (int) $reference->jobrole_id),
                'JobRole',
                $this->kasbaUid($tenantId, 'skill', (int) $reference->skill_item_id),
                'KasbaItem',
                ['requiredProficiency' => (string) (int) $reference->required_level]
            );

            return;
        }

        if ($row->jobrole_id === null || $row->skill_id === null) {
            $this->cypher->run('MATCH ()-[r {source_table: $table, source_pk: $pk}]->() DELETE r', ['table' => $table, 'pk' => $id]);

            return;
        }

        $fromUid = $this->nodeUid('JobRole', $tenantId, (int) $row->jobrole_id);
        $toUid = $this->kasbaUid($tenantId, 'skill', (int) $row->skill_id);

        $this->writeEdgeInstance($table, $id, 'REQUIRES_SKILL', $fromUid, 'JobRole', $toUid, 'KasbaItem', $this->buildProperties(['requiredProficiency' => ['column' => 'proficiency_level', 'type' => 'string']], $row));
    }

    /** @var bool|null whether `legacy_skill_map` and `role_skill_reference` exist on this connection (asked once per projector) */
    private ?bool $referenceTables = null;

    /**
     * The migrated reference of ONE old role-skill row, found by the map's unique key (organisation, entity role_skill, legacy table, legacy id) and joined on the SAME organisation.
     *
     * null  = no answer from the migration: the tables are missing, or the old row has no map row at all (use the old path);
     * false = the map holds the row but the migration held it back, or its reference is not in this organisation (write no edge);
     * object = the reference row (jobrole_id, skill_item_id, required_level, legacy_row_id).
     */
    private function roleSkillReferenceFor(int $tenantId, int $legacyId): object|false|null
    {
        if ($this->referenceTables === null) {
            $this->referenceTables = $this->tablesExist(['legacy_skill_map', 'role_skill_reference']);
        }

        if (! $this->referenceTables) {
            return null;
        }

        $map = DB::table('legacy_skill_map')
            ->where('sub_institute_id', $tenantId)
            ->where('entity', 'role_skill')
            ->where('legacy_table', 's_user_skill_jobrole')
            ->where('legacy_id', $legacyId)
            ->first(['new_table', 'new_id']);

        if ($map === null) {
            return null;
        }

        if ($map->new_table !== 'role_skill_reference' || $map->new_id === null) {
            return false;
        }

        $reference = DB::table('role_skill_reference')
            ->where('id', (int) $map->new_id)
            ->where('sub_institute_id', $tenantId)
            ->first(['jobrole_id', 'skill_item_id', 'required_level', 'legacy_row_id']);

        return $reference ?? false;
    }

    /** @param list<string> $tables */
    private function tablesExist(array $tables): bool
    {
        try {
            $connection = DB::connection();

            if (in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
                $marks = implode(', ', array_fill(0, count($tables), '?'));
                $found = $connection->selectOne("SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ({$marks})", $tables);

                return (int) ($found->c ?? 0) === count($tables);
            }

            foreach ($tables as $table) {
                if (! Schema::hasTable($table)) {
                    return false;
                }
            }

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * jobrole_task_competency_map: `from` resolves to the tenant's own
     * `user_jobrole_task_id` when set, else the shared catalogue
     * `jobrole_task_id` — same either/or the SQL schema itself allows
     * (both nullable, doc §5.1).
     */
    private function jobroleTaskCompetencyMap(string $table, int $id, object $row, ?int $outboxTenantId): void
    {
        $taskId = $row->user_jobrole_task_id ?? $row->jobrole_task_id;
        $tenantId = $this->resolveEdgeTenant($row, $outboxTenantId);

        if ($taskId === null || $tenantId === null) {
            $this->cypher->run('MATCH ()-[r {source_table: $table, source_pk: $pk}]->() DELETE r', ['table' => $table, 'pk' => $id]);

            return;
        }

        $fromUid = $this->nodeUid('JobRoleTask', $tenantId, (int) $taskId);
        $toUid = $this->nodeUid('Competency', $tenantId, (int) $row->competency_id);

        $this->writeEdgeInstance($table, $id, 'EXERCISES_COMPETENCY', $fromUid, 'JobRoleTask', $toUid, 'Competency', []);
    }

    /**
     * competency_kasba_rating: resolves the KasbaItem either directly via
     * `(kasba_type, item_id)` on the SAME row, or indirectly via
     * `competency_kasba_item.id` — mirrors the resolution
     * Neo4jProjector::projectKasbaRating() already proved correct. Doc
     * §5.1: skips the label-only state (no resolvable item).
     */
    private function kasbaRating(string $table, int $id, object $row, ?int $outboxTenantId): void
    {
        $kasbaType = $row->kasba_type;
        $itemId = $row->item_id;

        if (($kasbaType === null || $itemId === null) && $row->kasba_item_id !== null) {
            $link = DB::table('competency_kasba_item')->where('id', $row->kasba_item_id)->first();
            $kasbaType = $link->kasba_type ?? null;
            $itemId = $link->item_id ?? null;
        }

        $tenantId = $this->resolveEdgeTenant($row, $outboxTenantId);

        if ($kasbaType === null || $itemId === null || $tenantId === null) {
            $this->cypher->run('MATCH ()-[r {source_table: $table, source_pk: $pk}]->() DELETE r', ['table' => $table, 'pk' => $id]);

            return;
        }

        $fromUid = $this->nodeUid('Person', $tenantId, (int) $row->user_id);
        $toUid = $this->kasbaUid($tenantId, (string) $kasbaType, (int) $itemId);

        $this->writeEdgeInstance($table, $id, 'RATED', $fromUid, 'Person', $toUid, 'KasbaItem', $this->buildProperties([
            'rating' => ['column' => 'rating', 'type' => 'int'],
            'source' => ['column' => 'source', 'type' => 'string'],
            'ratedAt' => ['column' => 'rated_at', 'type' => 'string'],
        ], $row));
    }

    /**
     * lms_assignments: `competency_id` is resolved first against
     * `competency`, then against `s_users_skills` within the same tenant —
     * the exact dual-id-space resolution
     * Neo4jProjector::projectLearningAssignment() already implements.
     */
    private function learningAssignment(string $table, int $id, object $row, ?int $outboxTenantId): void
    {
        $tenantId = $this->resolveEdgeTenant($row, $outboxTenantId);

        if ($tenantId === null || $row->competency_id === null) {
            $this->cypher->run('MATCH ()-[r {source_table: $table, source_pk: $pk}]->() DELETE r', ['table' => $table, 'pk' => $id]);

            return;
        }

        $fromUid = $this->nodeUid('Person', $tenantId, (int) $row->user_id);

        $isCompetency = DB::table('competency')->where('id', $row->competency_id)->where('sub_institute_id', $tenantId)->exists();

        if ($isCompetency) {
            $toUid = $this->nodeUid('Competency', $tenantId, (int) $row->competency_id);
            $toLabel = 'Competency';
        } elseif (DB::table('s_users_skills')->where('id', $row->competency_id)->where('sub_institute_id', $tenantId)->exists()) {
            $toUid = $this->kasbaUid($tenantId, 'skill', (int) $row->competency_id);
            $toLabel = 'KasbaItem';
        } else {
            // Neither id space resolved within this tenant — a dangling
            // reference. Remove any prior edge rather than point at nothing.
            $this->cypher->run('MATCH ()-[r {source_table: $table, source_pk: $pk}]->() DELETE r', ['table' => $table, 'pk' => $id]);

            return;
        }

        $this->writeEdgeInstance($table, $id, 'ASSIGNED_LEARNING', $fromUid, 'Person', $toUid, $toLabel, $this->buildProperties(GraphSchema::edges()['lms_assignments']['properties'], $row));
    }

    /** lms_session_registrations: doc §5.1 — edge exists only when status = 'attended'. */
    private function sessionRegistration(string $table, int $id, object $row, ?int $outboxTenantId): void
    {
        $tenantId = $this->resolveEdgeTenant($row, $outboxTenantId);

        if ($row->status !== 'attended' || $tenantId === null) {
            $this->cypher->run('MATCH ()-[r {source_table: $table, source_pk: $pk}]->() DELETE r', ['table' => $table, 'pk' => $id]);

            return;
        }

        $fromUid = $this->nodeUid('Person', $tenantId, (int) $row->user_id);
        $toUid = $this->nodeUid('Training', $tenantId, (int) $row->session_id);

        $this->writeEdgeInstance($table, $id, 'ATTENDED', $fromUid, 'Person', $toUid, 'Training', []);
    }

    /**
     * s_mobility_talent_pool_members: the only table whose outbox row
     * carries `sub_institute_id = NULL` (verified against the live trigger
     * body — it has no such column of its own). Tenant is resolved via the
     * parent pool.
     */
    private function talentPoolMember(string $table, int $id, object $row, ?int $outboxTenantId): void
    {
        $tenantId = DB::table('s_mobility_talent_pools')->where('id', $row->pool_id)->value('sub_institute_id');

        if ($tenantId === null) {
            Log::warning('G2gGraphProjector: talent pool member\'s parent pool has no tenant, skipping.', ['table' => $table, 'id' => $id]);

            return;
        }

        $tenantId = (int) $tenantId;
        $fromUid = $this->nodeUid('Person', $tenantId, (int) $row->user_id);
        $toUid = $this->nodeUid('TalentPool', $tenantId, (int) $row->pool_id);

        $this->writeEdgeInstance($table, $id, 'MEMBER_OF', $fromUid, 'Person', $toUid, 'TalentPool', $this->buildProperties(['addedOn' => ['column' => 'added_on', 'type' => 'string']], $row));
    }

    // ───────────────────────────── Helpers ─────────────────────────────────

    /** The one `MERGE ... SET n += $props` template every node write (trigger-fed or cross-reference) shares. */
    private function mergeNode(string $label, string $uid, array $props): void
    {
        $this->cypher->run(
            "MERGE (n:G2gNode:{$label} {uid: \$uid}) SET n += \$props",
            ['uid' => $uid, 'props' => $props]
        );
    }

    private function nodeUid(string $label, int $tenantId, int $pk): string
    {
        return "g2g:{$label}:{$tenantId}:{$pk}";
    }

    private function kasbaUid(int $tenantId, string $kasbaType, int $pk): string
    {
        return "g2g:KasbaItem:{$tenantId}:{$kasbaType}:{$pk}";
    }

    /**
     * @param  array<string, array{column: string|null, type: string, literal?: mixed}>  $map
     */
    private function buildProperties(array $map, object $row): array
    {
        $props = [];

        foreach ($map as $property => $spec) {
            if ($spec['type'] === 'literal') {
                $props[$property] = $spec['literal'];

                continue;
            }

            $raw = $row->{$spec['column']} ?? null;
            $props[$property] = $this->castValue($raw, $spec['type']);
        }

        return $props;
    }

    private function castValue(mixed $raw, string $type): mixed
    {
        if ($raw === null) {
            // Passed through as null on purpose: `SET n += {prop: null}` is
            // how Neo4j REMOVES a property via the `+=` operator, which is
            // exactly the behaviour wanted when a SQL column's value is
            // cleared — not "leave whatever Neo4j already had".
            return null;
        }

        return match ($type) {
            'int' => (int) $raw,
            'float' => (float) $raw,
            'bool' => (bool) $raw,
            default => (string) $raw,
        };
    }
}
