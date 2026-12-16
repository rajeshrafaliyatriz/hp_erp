<?php

namespace App\Domain\GraphRag;

/**
 * Shared Evidence Contract (Phase 6 of the cross-product Context Graph
 * initiative) — G2G's copy. Hand-copied into Enterprise Brain (`hpbrain_backend`,
 * `App\Domain\GraphRag\RagEvidenceItem`) and K-12 (`next_lms_erp`) with the
 * same field shape; no shared package, no network boundary — same precedent
 * `App\Domain\SharedContext\ContextAssemblyContract`'s own docblock already
 * set for this codebase.
 *
 * NOT named EvidenceItem: this app already has a differently-shaped
 * `App\Domain\AI\Evidence\EvidenceItem` (structured factual claims backing a
 * recommendation/explanation, persisted to `ai_evidence`). "Rag" marks this
 * as the retrieval/citation contract specifically, never that one.
 *
 * Every field an evidence item cannot truthfully populate is null — never a
 * plausible-looking default. `document_library` has no relevance-score
 * column of its own (DocumentSearchService's MATCH() ranking is used only in
 * its ORDER BY, never SELECTed), so `relevanceScore` for a document_chunk
 * item is a positional value reflecting DocumentSearchService's own search
 * order, not a computed similarity — see EvidenceOrchestrator's own docblock.
 *
 * `authorizationChecksPerformed` is the literal list of permission checks
 * that ran for THIS item. `permissionValidationStatus` is a short derived
 * summary of that same list and must never claim more than the list shows —
 * a tenant-only check must never read as "fully validated".
 */
final class RagEvidenceItem
{
    public function __construct(
        public readonly string $evidenceId,
        public readonly string $evidenceType,
        public readonly string $productId,
        public readonly int $tenantId,
        public readonly string $sourceType,
        public readonly ?string $sourceId = null,
        public readonly ?string $sourceReference = null,
        public readonly ?string $sourceVersion = null,
        public readonly ?string $sourceTimestamp = null,
        /** @var array<int, string> */
        public readonly array $graphNodeIds = [],
        /** @var array<int, string> */
        public readonly array $graphRelationshipIds = [],
        /** @var array<string, mixed>|null */
        public readonly ?array $graphPath = null,
        public readonly ?string $documentId = null,
        public readonly ?string $documentChunkId = null,
        public readonly ?string $documentReference = null,
        public readonly string $evidenceContent = '',
        public readonly float $relevanceScore = 0.0,
        public readonly string $retrievalMethod = '',
        public readonly string $permissionValidationStatus = 'tenant_scope_checked',
        /** @var array<int, string> */
        public readonly array $authorizationChecksPerformed = ['tenant_scope'],
        /** @var array<string, mixed> */
        public readonly array $provenanceMetadata = [],
    ) {
    }

    /**
     * The identity used for deduplication and conflict detection: document
     * evidence identifies by (documentId, documentChunkId) together, never
     * documentId alone; everything else identifies by its own evidenceId,
     * itself derived from the specific graph node/relationship or source row
     * it came from — never a generic per-query or per-label bucket.
     */
    public function identityKey(): string
    {
        if ($this->documentId !== null) {
            return 'document:' . $this->documentId . ':' . ($this->documentChunkId ?? '');
        }

        return $this->evidenceType . ':' . $this->evidenceId;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'evidence_id' => $this->evidenceId,
            'evidence_type' => $this->evidenceType,
            'product_id' => $this->productId,
            'tenant_id' => $this->tenantId,
            'source_type' => $this->sourceType,
            'source_id' => $this->sourceId,
            'source_reference' => $this->sourceReference,
            'source_version' => $this->sourceVersion,
            'source_timestamp' => $this->sourceTimestamp,
            'graph_node_ids' => $this->graphNodeIds,
            'graph_relationship_ids' => $this->graphRelationshipIds,
            'graph_path' => $this->graphPath,
            'document_id' => $this->documentId,
            'document_chunk_id' => $this->documentChunkId,
            'document_reference' => $this->documentReference,
            'evidence_content' => $this->evidenceContent,
            'relevance_score' => $this->relevanceScore,
            'retrieval_method' => $this->retrievalMethod,
            'permission_validation_status' => $this->permissionValidationStatus,
            'authorization_checks_performed' => $this->authorizationChecksPerformed,
            'provenance_metadata' => $this->provenanceMetadata,
        ];
    }
}
