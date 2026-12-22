<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

/**
 * Contract for all knowledge graph enrichment extractors.
 *
 * @deprecated This interface, and every implementation of it, belongs to the
 *     `App\Domain\Graph\Enrichment` pipeline superseded by the centralized
 *     engine in `hpbrain_backend`. No route ever reached this pipeline, and
 *     the quarantine table it ultimately feeds
 *     (`hpbrain_kg_enrichment_quarantine`) was never migrated. Retained
 *     pending an explicit removal decision — not deleted, logic unchanged.
 */
interface EnrichmentExtractor
{
    public function supports(string $sourceType): bool;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function extract(array $payload, string $tenant, string $domainContext = 'K-12'): ExtractionBundle;
}
