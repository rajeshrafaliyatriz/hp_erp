<?php

namespace App\Domain\Intelligence\Findings;

use InvalidArgumentException;

/**
 * G2G's own copy of the Finding value object — same invariants as K-12's
 * (next_lms_erp), enforced independently here rather than shared, per this
 * program's established convention of "same contract, no shared code".
 *
 * Only ever constructed by FindingComposer, after FindingSufficiency has
 * confirmed there is enough to say anything and FindingClassifier has
 * derived `classification` from `claim_kind` + `review` — confidence never
 * participates in that derivation.
 */
final class Finding
{
    /**
     * @param  array{sub_institute_id:int|string, module:?string}  $tenantScope
     * @param  array<int, array<string, mixed>>  $entities
     * @param  array<int, array<string, mixed>>  $graphPaths
     * @param  array<int, array<string, mixed>>  $evidence
     * @param  array{kind:string, method:?string, explanation:string}  $confidenceBasis
     * @param  array{status:string, reviewed_by:?string, reviewed_at:?string}  $review
     * @param  array<int, string>  $limitations
     * @param  array{table:?string, id:int|string|null}  $sourceRef
     */
    public function __construct(
        public readonly string $id,
        public readonly bool $persisted,
        public readonly array $tenantScope,
        public readonly string $findingType,
        public readonly string $claimKind,
        public readonly string $classification,
        public readonly array $classificationBasis,
        public readonly string $statement,
        public readonly ?float $confidence,
        public readonly array $confidenceBasis,
        public readonly array $evidence,
        public readonly array $graphPaths,
        public readonly array $sourceRef,
        public readonly string $detectedAt,
        public readonly array $review,
        public readonly array $limitations,
        public readonly bool $assertsCausation,
        public readonly string $explanation,
    ) {
        $this->assertValid();
    }

    private function assertValid(): void
    {
        if (! in_array($this->classification, FindingVocabulary::CLASSIFICATIONS, true)) {
            throw new InvalidArgumentException("Finding: unknown classification \"{$this->classification}\".");
        }

        if (! in_array($this->claimKind, FindingVocabulary::CLAIM_KINDS, true)) {
            throw new InvalidArgumentException("Finding: unknown claim_kind \"{$this->claimKind}\".");
        }

        $tenant = $this->tenantScope['sub_institute_id'] ?? null;
        if ($tenant === null || $tenant === '' || $tenant === 0 || $tenant === '0') {
            throw new InvalidArgumentException('Finding: tenant_scope.sub_institute_id is required and must be a real tenant — never platform-wide.');
        }

        if ($this->evidence === []) {
            throw new InvalidArgumentException("Finding {$this->id}: a finding without evidence is an opinion — evidence must not be empty.");
        }

        if ($this->limitations === []) {
            throw new InvalidArgumentException("Finding {$this->id}: limitations must not be empty.");
        }

        if ($this->claimKind === FindingVocabulary::FORECAST) {
            if ($this->classification !== FindingVocabulary::PREDICTION) {
                throw new InvalidArgumentException("Finding {$this->id}: claim_kind=forecast must classify as PREDICTION.");
            }
            if ($this->assertsCausation) {
                throw new InvalidArgumentException("Finding {$this->id}: a PREDICTION must never assert causation.");
            }
        }

        if ($this->claimKind === FindingVocabulary::EXPLANATORY_INFERENCE && $this->classification === FindingVocabulary::VALIDATED_FACT) {
            throw new InvalidArgumentException("Finding {$this->id}: an explanatory_inference claim can never classify as VALIDATED_FACT.");
        }

        if ($this->classification === FindingVocabulary::VALIDATED_FACT
            && $this->confidence !== null
            && in_array($this->confidenceBasis['kind'] ?? null, [FindingVocabulary::CONFIDENCE_UNRECORDED, FindingVocabulary::CONFIDENCE_AI_ESTIMATE], true)
        ) {
            throw new InvalidArgumentException("Finding {$this->id}: VALIDATED_FACT cannot carry a confidence number whose basis is \"{$this->confidenceBasis['kind']}\".");
        }

        if ($this->confidence !== null && ($this->confidence < 0.0 || $this->confidence > 1.0)) {
            throw new InvalidArgumentException("Finding {$this->id}: confidence must be between 0 and 1.");
        }

        if (! in_array($this->review['status'] ?? null, FindingVocabulary::REVIEW_STATUSES, true)) {
            throw new InvalidArgumentException("Finding {$this->id}: unknown review.status.");
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'persisted' => $this->persisted,
            'tenant_scope' => $this->tenantScope,
            'finding_type' => $this->findingType,
            'claim_kind' => $this->claimKind,
            'classification' => $this->classification,
            'classification_basis' => $this->classificationBasis,
            'statement' => $this->statement,
            'confidence' => $this->confidence,
            'confidence_basis' => $this->confidenceBasis,
            'evidence' => $this->evidence,
            'graph_paths' => $this->graphPaths,
            'source_ref' => $this->sourceRef,
            'detected_at' => $this->detectedAt,
            'review' => $this->review,
            'limitations' => $this->limitations,
            'asserts_causation' => $this->assertsCausation,
            'explanation' => $this->explanation,
        ];
    }
}
