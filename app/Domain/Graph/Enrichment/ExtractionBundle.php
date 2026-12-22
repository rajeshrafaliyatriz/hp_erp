<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

/**
 * A batch of entities and relationships extracted from a single source payload.
 *
 * @deprecated Belongs to the `App\Domain\Graph\Enrichment` pipeline, which
 *     has been superseded by the centralized engine in `hpbrain_backend`.
 *     Never wired to a route; its quarantine table
 *     (`hpbrain_kg_enrichment_quarantine`) was never migrated either.
 *     Retained pending an explicit removal decision, logic unchanged.
 */
final readonly class ExtractionBundle
{
    /**
     * @param  array<int, ExtractedEntity>  $entities
     * @param  array<int, ExtractedRelationship>  $relationships
     */
    public function __construct(
        public string $sourceType,
        public string $domainContext,
        public array $entities = [],
        public array $relationships = [],
    ) {}
}
