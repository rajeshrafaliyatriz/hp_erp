<?php

namespace App\Domain\SharedContext;

/**
 * G2G's Context Object — the schema defined in
 * `next_lms_erp/docs/context-graph/SHARED_CONTEXT_MODEL.md` §2 (field list)
 * and §8 (versioning: additive-only from `contextSchemaVersion = 1`
 * onward).
 *
 * Every field here maps to something an existing G2G service already
 * produces — `App\Services\Ai\AiRequestScope` for identity/authorization,
 * `App\Domain\AI\Recommendations\RecommendationRepository::explain()` for
 * decision context, `App\Services\Ai\KgAnchorResolver` for knowledge-graph
 * references. This class assembles REFERENCES to that data; per
 * `SHARED_CONTEXT_MODEL.md` §2.4 it never carries a copied KG subgraph, and
 * per its §6 security model it never carries more than the task needs.
 *
 * Readonly and immutable. The only way to obtain one is a successful
 * `ContextAssembler::assemble()` call — anything short of full
 * authorization returns a `Rejected` instead, never a partially-filled
 * instance of this class.
 */
final class ContextObject
{
    /**
     * @param  array<string, mixed>  $authorizationScope  Server-computed only — built from the resolved `AiRequestScope`,
     *         never from a caller-supplied scope value.
     * @param  array<int, array{entity_key: string, entity_id: mixed, tenant_id: mixed, source: string, verified: bool}>  $knowledgeRefs
     *         Entity-key + id + tenant references only — never a copied KG subgraph (`SHARED_CONTEXT_MODEL.md` §2.4).
     *         Each entry carries ITS OWN `source`/`verified` — a multi-entry list can legitimately mix sources, so
     *         `$knowledgeGraphSource` below must never be read in place of a reference's own field.
     * @param  array<int, array<string, mixed>>  $evidenceRefs  Pass-through of `RecommendationRepository::explain()`'s
     *         own evidence rows — not recomputed here.
     */
    public function __construct(
        public readonly int $contextSchemaVersion,
        public readonly int $tenantId,
        public readonly int $userId,
        public readonly ?string $sessionId,
        public readonly ?string $taskId,
        public readonly ?string $intentHint,
        public readonly ?string $role,
        public readonly ?string $roleCategory,
        public readonly ?string $module,
        public readonly array $authorizationScope,
        public readonly ?string $entityType,
        public readonly int|string|null $entityId,
        public readonly array $knowledgeRefs,
        /**
         * One of `neo4j_live|not_synced|graph_unavailable|mixed`, or `null`
         * when `knowledgeRefs` is empty.
         *
         * ADVISORY ONLY, NEVER AUTHORITATIVE. `'mixed'` when `knowledgeRefs`
         * entries don't all share one source — and `'mixed'` MUST NEVER be
         * read as "verified". A caller that cares whether a SPECIFIC
         * reference is Neo4j-verified reads that reference's own
         * `source`/`verified` field, never this aggregate.
         */
        public readonly ?string $knowledgeGraphSource,
        public readonly ?string $situation,
        public readonly ?string $decisionId,
        public readonly ?string $decisionType,
        public readonly array $evidenceRefs,
        public readonly ?float $confidence,
        public readonly ?string $explanation,
        public readonly string $traceId,
        public readonly string $assemblyTimestamp,
        public readonly string $accessControlResult,
        public readonly int $ttlSeconds = 300,
        public readonly bool $isDurable = false,
        public readonly ?string $expiresAt = null,
    ) {
    }

    public function isExpired(?\DateTimeImmutable $now = null): bool
    {
        if ($this->isDurable || $this->expiresAt === null) {
            return false;
        }

        $current = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $expiry = new \DateTimeImmutable($this->expiresAt);

        return $current >= $expiry;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'context_schema_version' => $this->contextSchemaVersion,
            'tenant_id' => $this->tenantId,
            'user_id' => $this->userId,
            'session_id' => $this->sessionId,
            'task_id' => $this->taskId,
            'intent_hint' => $this->intentHint,
            'role' => $this->role,
            'role_category' => $this->roleCategory,
            'module' => $this->module,
            'authorization_scope' => $this->authorizationScope,
            'entity_type' => $this->entityType,
            'entity_id' => $this->entityId,
            'knowledge_refs' => $this->knowledgeRefs,
            'knowledge_graph_source' => $this->knowledgeGraphSource,
            'situation' => $this->situation,
            'decision_id' => $this->decisionId,
            'decision_type' => $this->decisionType,
            'evidence_refs' => $this->evidenceRefs,
            'confidence' => $this->confidence,
            'explanation' => $this->explanation,
            'trace_id' => $this->traceId,
            'assembly_timestamp' => $this->assemblyTimestamp,
            'access_control_result' => $this->accessControlResult,
            'ttl_seconds' => $this->ttlSeconds,
            'is_durable' => $this->isDurable,
            'expires_at' => $this->expiresAt,
        ];
    }
}
