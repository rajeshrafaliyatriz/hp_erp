<?php

declare(strict_types=1);

namespace App\Domain\Graph\Enrichment;

use App\Domain\Graph\GraphVocabulary;

/**
 * Validates enriched entities and relationships against GraphVocabulary,
 * confidence thresholds, and structural integrity rules.
 *
 * @deprecated Superseded by the centralized enrichment engine in
 *     `hpbrain_backend`. This `App\Domain\Graph\Enrichment` pipeline was
 *     never wired to a route, and the quarantine table it feeds
 *     (`hpbrain_kg_enrichment_quarantine`) was never migrated. Retained
 *     pending an explicit removal decision; not deleted, logic unchanged.
 */
final class EnrichmentValidator
{
    public function __construct(
        private readonly float $minConfidence = 0.50,
    ) {}

    /**
     * @return array{valid: bool, reason: ?string}
     */
    public function validateEntity(ExtractedEntity $entity): array
    {
        if (! isset(GraphVocabulary::LABEL_FAMILY[$entity->label])) {
            return ['valid' => false, 'reason' => "Unknown label: {$entity->label}"];
        }

        if (trim($entity->externalId) === '' || trim($entity->name) === '') {
            return ['valid' => false, 'reason' => 'Missing externalId or name'];
        }

        if ($entity->confidence < $this->minConfidence) {
            return ['valid' => false, 'reason' => "Confidence {$entity->confidence} below threshold {$this->minConfidence}"];
        }

        return ['valid' => true, 'reason' => null];
    }

    /**
     * @return array{valid: bool, reason: ?string}
     */
    public function validateRelationship(ExtractedRelationship $relationship): array
    {
        if (! isset(GraphVocabulary::RELATIONSHIPS[$relationship->type])) {
            return ['valid' => false, 'reason' => "Unknown relationship: {$relationship->type}"];
        }

        if ($relationship->fromLabel === $relationship->toLabel && $relationship->fromExternalId === $relationship->toExternalId) {
            return ['valid' => false, 'reason' => 'Self-loop relationship rejected'];
        }

        if ($relationship->confidence < $this->minConfidence) {
            return ['valid' => false, 'reason' => "Confidence {$relationship->confidence} below threshold {$this->minConfidence}"];
        }

        return ['valid' => true, 'reason' => null];
    }
}
