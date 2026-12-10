<?php

namespace App\Domain\KnowledgeGraph\Adapters;

/**
 * One row pulled from a foreign product's table (e.g. `hpbrain_signals`),
 * already shaped for `G2gGraphProjector::upsertCrossReferenceNode()` /
 * `upsertCrossReferenceEdge()` — the adapter has already resolved the
 * touchpoint's own tenant-column convention into `tenantId`, so the
 * projector never needs to know that `hpbrain_signals` uses `tenant_id`
 * while `hpbrain_entity_mappings` uses a string/`'*'` convention.
 *
 * `tenantId === null` means "no single tenant this row belongs to" (the
 * `hpbrain_entity_mappings` `'*'`-wildcard case) — the resulting node is
 * stamped with no `sub_institute_id`, so it is visible only to an unscoped
 * (tenant-less) read, never leaked into a specific tenant's view.
 */
final class CrossRefRecord
{
    /**
     * @param  array<string, mixed>  $properties
     * @param  list<CrossRefEdge>  $edges
     */
    public function __construct(
        public readonly string $label,
        public readonly string $sourcePk,
        public readonly ?int $tenantId,
        public readonly array $properties,
        public readonly array $edges = [],
    ) {
    }
}
