<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

/**
 * An entity extracted from a connector, document, or system activity
 * prior to or after semantic mapping and entity resolution.
 *
 * @deprecated Part of the `App\Domain\Graph\Enrichment` pipeline, superseded
 *     by the centralized engine in `hpbrain_backend`. Never reachable from a
 *     route, and the quarantine table downstream of it
 *     (`hpbrain_kg_enrichment_quarantine`) was never migrated. Kept pending
 *     an explicit removal decision; not deleted, logic unchanged.
 */
final readonly class ExtractedEntity
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function __construct(
        public string $label,
        public string $externalId,
        public string $name,
        public array $attributes,
        public string $domainContext,
        public ProvenanceRecord $provenance,
        public float $confidence = 0.0,
    ) {}

    public function withMapped(
        string $label,
        array $attributes,
        float $confidence,
    ): self {
        return new self(
            label: $label,
            externalId: $this->externalId,
            name: $this->name,
            attributes: $attributes,
            domainContext: $this->domainContext,
            provenance: $this->provenance,
            confidence: $confidence,
        );
    }
}
