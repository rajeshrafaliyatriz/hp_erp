<?php

namespace App\Domain\KnowledgeGraph\Adapters;

/**
 * The seam for pulling another product's data into the G2G knowledge graph
 * as a bounded, read-only cross-reference — never a full ingestion of that
 * product's own domain model. hp_erp does not own the source tables an
 * implementation reads (triggers can't be placed on them, per the
 * documented "API-contract only, never shared tables" principle), so every
 * implementation is a scheduled pull with its own cursor, not an
 * outbox/trigger feed.
 *
 * `EnterpriseBrainGraphAdapter` is the only implementation today; this
 * interface exists so a second product's cross-reference layer (should one
 * ever be needed) follows the same shape rather than growing its own
 * one-off sync command.
 */
interface ProductGraphAdapter
{
    /** Short key stamped onto every node/edge this adapter writes as `source_product` (e.g. 'enterprise_brain'). */
    public function productKey(): string;

    /** Adapter-declared version stamped as `source_schema_version` — bump it whenever the touchpoint's assumed column shape changes. */
    public function schemaVersion(): string;

    /** @return string[] every touchpoint (foreign table name) this adapter can pull, in recommended sync order. */
    public function touchpoints(): array;

    /**
     * One bounded, cursor-paginated page of nodes from one touchpoint.
     * `$afterCursor` is the last-seen cursor from `eb_crossref_sync_state`
     * (null on first run); implementations must treat it as an opaque
     * resume token, not re-derive it from a different column.
     */
    public function pullNodes(string $touchpoint, ?string $afterCursor, int $limit): CrossRefBatch;
}
