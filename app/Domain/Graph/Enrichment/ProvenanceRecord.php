<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

/**
 * Immutable provenance metadata tracing an enriched entity or relationship
 * back to its originating source, tenant, and domain context.
 *
 * @deprecated Superseded by the centralized enrichment engine in
 *     `hpbrain_backend`. This whole `App\Domain\Graph\Enrichment` namespace
 *     was never wired to a route, and the quarantine table it feeds
 *     (`hpbrain_kg_enrichment_quarantine`) was never migrated. Retained
 *     pending an explicit removal decision — not deleted, logic unchanged.
 */
final readonly class ProvenanceRecord
{
    public function __construct(
        public string $sourceType,
        public string $sourceId,
        public string $sourceName,
        public string $tenant,
        public string $domainContext,
        public string $extractedAt,
        public string $extractorClass,
        public ?string $evidenceSnippet = null,
        public array $rawReference = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'source_type' => $this->sourceType,
            'source_id' => $this->sourceId,
            'source_name' => $this->sourceName,
            'tenant' => $this->tenant,
            'domain_context' => $this->domainContext,
            'extracted_at' => $this->extractedAt,
            'extractor_class' => $this->extractorClass,
            'evidence_snippet' => $this->evidenceSnippet,
            'raw_reference' => $this->rawReference,
        ];
    }
}
