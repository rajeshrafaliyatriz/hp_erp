<?php

namespace App\Domain\GraphRag;

use App\Domain\AI\Support\AiAuditLogger;
use App\Services\Ai\AiRequestScope;
use App\Services\Competency\GraphRagRetriever;
use App\Services\Documents\Search\DocumentSearchService;
use Illuminate\Support\Str;

/**
 * G2G's Evidence Orchestrator — wraps two existing, unmodified, pure-
 * retrieval services into the shared `RagEvidenceItem` contract, with an
 * honest authorization trail. ZERO NEW RETRIEVAL CODE: every fact this class
 * adds comes from calling `DocumentSearchService::search()` and
 * `GraphRagRetriever::contextFor()` exactly as their own callers already do
 * — never a new query, never a new store.
 *
 * COMPETENCY CONTEXT IS SELF-ACCESS ONLY. `GraphRagRetriever::contextFor()`
 * re-checks that `$jobroleId`/`$userId` belong to the caller's own tenant,
 * but — per its own docblock — never checks that the CALLER is authorized to
 * see the named `$userId`'s ratings specifically. Rather than reintroducing
 * that gap one layer up, this class always passes the caller's own id as
 * `$userId` — "ask about my own competency gap," never "ask about someone
 * else's." A future "ask about a report's gap" capability needs its own,
 * separately-designed authorization check; it is not something this class
 * silently permits today.
 *
 * `relevanceScore` for a document_chunk item is POSITIONAL, not computed:
 * `document_library` has no score column, and `DocumentSearchService`'s own
 * MATCH() ranking is used only in its SQL ORDER BY, never SELECTed. A
 * strictly descending synthetic score (by result position) preserves that
 * already-correct order through EvidenceBudgetEnforcer's per-type sort,
 * without claiming a computed similarity that was never produced.
 */
final class EvidenceOrchestrator
{
    private const PRODUCT_ID = 'g2g';

    public function __construct(
        private readonly DocumentSearchService $documents,
        private readonly GraphRagRetriever $graphRag,
        private readonly AiAuditLogger $auditLogger,
        private readonly EvidenceAccessGate $accessGate,
        private readonly EvidenceBudgetEnforcer $budgetEnforcer,
    ) {
    }

    /**
     * @param  array{departmentId?: int, jobroleId?: int, role?: string, roleCategory?: string, module?: string}  $options
     */
    public function build(int $tenantId, int $callerId, string $query, array $options = [], ?AiRequestScope $scope = null): RagEvidenceResult
    {
        $retrievalStartedAt = microtime(true);

        $items = $this->documentItems($tenantId, $callerId, $query, $options);

        if (isset($options['jobroleId']) && is_numeric($options['jobroleId'])) {
            $items = [...$items, ...$this->competencyItems($tenantId, $callerId, (int) $options['jobroleId'])];
        }

        // Defensive only: the two sources above use disjoint evidenceId
        // namespaces ('doc:'/'graph:'), so no live overlap is expected — the
        // identity rule is still part of the contract, not an assumption
        // about the caller.
        $seen = [];
        $deduped = [];

        foreach ($items as $item) {
            $key = $item->identityKey();

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $deduped[] = $item;
        }

        $items = $deduped;

        $accessResult = $this->accessGate->apply($items, $options['roleCategory'] ?? null);
        $items = $accessResult['items'];

        $budget = EvidenceBudget::fromConfig();
        $retrievalElapsedMs = (int) round((microtime(true) - $retrievalStartedAt) * 1000);
        $overRetrievalTime = $retrievalElapsedMs > $budget->maxRetrievalWallClockMs;

        $budgetOutcome = $this->budgetEnforcer->apply(
            $items,
            $budget,
            $overRetrievalTime ? $budget->degradedItems : $budget->maxItems,
            $overRetrievalTime ? ['retrieval_wall_clock_exceeded'] : [],
        );
        $items = $budgetOutcome->items;

        $conflicts = self::detectConflicts($items);
        $traceId = (string) Str::uuid();

        $requestContext = array_filter([
            'role' => $options['role'] ?? null,
            'role_category' => $options['roleCategory'] ?? null,
            'module' => $options['module'] ?? null,
        ], static fn (mixed $v): bool => $v !== null);

        $this->auditLogger->record(AiAuditLogger::EVIDENCE_RETRIEVED, $scope, [
            'actor_id' => $callerId,
            'sub_institute_id' => $tenantId,
            'related_type' => 'RagEvidenceResult',
            'related_id' => null,
            'payload' => array_filter([
                'trace_id' => $traceId,
                'query' => $query,
                'evidence_count' => count($items),
                'conflict_count' => count($conflicts),
                'retrieval_methods' => array_values(array_unique(array_map(
                    static fn (RagEvidenceItem $i): string => $i->retrievalMethod,
                    $items,
                ))),
                'request_context' => $requestContext === [] ? null : $requestContext,
                'access_denied' => $accessResult['deniedEvidenceIds'] === [] ? null : $accessResult['deniedEvidenceIds'],
            ], static fn ($v) => $v !== null),
        ]);

        if ($budgetOutcome->truncated) {
            $this->auditLogger->record(AiAuditLogger::EVIDENCE_TRUNCATED, $scope, [
                'actor_id' => $callerId,
                'sub_institute_id' => $tenantId,
                'related_type' => 'RagEvidenceResult',
                'related_id' => null,
                'payload' => [
                    'trace_id' => $traceId,
                    'reasons' => $budgetOutcome->truncationReasons,
                    'dropped_evidence_ids' => $budgetOutcome->droppedEvidenceIds,
                    'original_item_count' => $budgetOutcome->originalItemCount,
                    'surviving_item_count' => count($items),
                    'estimated_tokens' => $budgetOutcome->estimatedTokens,
                ],
            ]);
        }

        return new RagEvidenceResult($items, $conflicts, $traceId, $budgetOutcome->truncated, $budgetOutcome->truncationReasons);
    }

    /** @return array<int, RagEvidenceItem> */
    private function documentItems(int $tenantId, int $callerId, string $query, array $options): array
    {
        $departmentId = isset($options['departmentId']) && is_numeric($options['departmentId'])
            ? (int) $options['departmentId']
            : null;

        $result = $this->documents->search(['q' => $query], $tenantId, $callerId, $departmentId, 1, 20);

        $items = [];

        foreach (array_values($result['data']) as $index => $row) {
            $id = (string) $row['id'];
            $title = (string) ($row['title'] ?: $row['original_file_name'] ?? '');
            $snippet = isset($row['snippet']) && $row['snippet'] !== null
                ? trim(strip_tags((string) $row['snippet']))
                : '';

            $content = trim($title . ($snippet !== '' ? '. ' . $snippet : ''));

            $items[] = new RagEvidenceItem(
                evidenceId: 'doc:' . $id,
                evidenceType: 'document_chunk',
                productId: self::PRODUCT_ID,
                tenantId: $tenantId,
                sourceType: 'document_library',
                sourceId: $id,
                documentId: $id,
                documentChunkId: null,
                evidenceContent: $content,
                // Strictly descending, by position — see class docblock.
                relevanceScore: 1.0 - ($index * 0.0001),
                retrievalMethod: 'keyword',
                provenanceMetadata: array_filter([
                    'original_id' => $id,
                    'original_type' => 'DocumentLibrary',
                    'category' => $row['category'] ?? null,
                    'owner_name' => $row['owner_name'] ?? null,
                ], static fn ($v) => $v !== null),
            );
        }

        return $items;
    }

    /** @return array<int, RagEvidenceItem> */
    private function competencyItems(int $tenantId, int $callerId, int $jobroleId): array
    {
        $context = $this->graphRag->contextFor($tenantId, $callerId, $jobroleId);
        $items = [];

        foreach ($context['required_competencies'] as $competency) {
            $competencyId = (int) $competency['competency_id'];

            $content = sprintf(
                'Job role #%d requires competency "%s"%s%s.',
                $jobroleId,
                (string) $competency['name'],
                $competency['required_proficiency'] !== null
                    ? sprintf(' at proficiency level %s', $competency['required_proficiency'])
                    : '',
                ! empty($competency['is_mandatory']) ? ' (mandatory)' : ' (optional)',
            );

            $items[] = new RagEvidenceItem(
                evidenceId: 'graph:JobRoleCompetency:' . $jobroleId . ':' . $competencyId,
                evidenceType: 'graph_fact',
                productId: self::PRODUCT_ID,
                tenantId: $tenantId,
                sourceType: 'GraphRagRetriever::contextFor',
                sourceId: (string) $competencyId,
                graphNodeIds: [(string) $jobroleId, (string) $competencyId],
                graphPath: [
                    'origin' => ['label' => 'JobRole', 'id' => (string) $jobroleId],
                    'steps' => [
                        ['step' => 0, 'label' => 'JobRole', 'id' => (string) $jobroleId, 'relationship' => null],
                        ['step' => 1, 'label' => 'Competency', 'id' => (string) $competencyId, 'relationship' => 'REQUIRES_COMPETENCY'],
                    ],
                ],
                evidenceContent: $content,
                relevanceScore: 1.0,
                retrievalMethod: 'graph_traversal',
                provenanceMetadata: ['original_id' => (string) $competencyId, 'original_type' => 'JobRoleCompetency', 'jobrole_id' => $jobroleId],
            );
        }

        foreach ($context['person_ratings'] as $rating) {
            $itemId = (int) $rating['item_id'];

            $content = sprintf(
                'Rated %s on KASBA item #%d (%s), recorded by %s on %s.',
                (string) $rating['rating'],
                $itemId,
                (string) $rating['kasba_type'],
                (string) $rating['source'],
                (string) $rating['rated_at'],
            );

            $items[] = new RagEvidenceItem(
                evidenceId: 'graph:PersonRating:' . $callerId . ':' . $itemId,
                evidenceType: 'graph_fact',
                productId: self::PRODUCT_ID,
                tenantId: $tenantId,
                sourceType: 'GraphRagRetriever::contextFor',
                sourceId: (string) $itemId,
                graphNodeIds: [(string) $callerId, (string) $itemId],
                graphPath: [
                    'origin' => ['label' => 'Person', 'id' => (string) $callerId],
                    'steps' => [
                        ['step' => 0, 'label' => 'Person', 'id' => (string) $callerId, 'relationship' => null],
                        ['step' => 1, 'label' => 'KasbaItem', 'id' => (string) $itemId, 'relationship' => 'RATED'],
                    ],
                ],
                evidenceContent: $content,
                relevanceScore: 1.0,
                retrievalMethod: 'graph_traversal',
                provenanceMetadata: ['original_id' => (string) $itemId, 'original_type' => 'PersonRating'],
            );
        }

        return $items;
    }

    /**
     * Conservative conflict rule: a conflict requires the same subject
     * identity (provenanceMetadata['subject_key']), the same named dimension
     * (provenanceMetadata['dimension']), no legitimate temporal/version
     * explanation, and genuinely different values
     * (provenanceMetadata['value']). Neither retrieval source above
     * populates these tags today, so this cannot currently produce a live
     * conflict — it exists, and is directly unit-testable, for a future
     * retrieval path that genuinely can.
     *
     * @param  array<int, RagEvidenceItem>  $items
     * @return array<int, RagEvidenceConflict>
     */
    public static function detectConflicts(array $items): array
    {
        $bySubjectAndDimension = [];

        foreach ($items as $item) {
            $subjectKey = $item->provenanceMetadata['subject_key'] ?? null;
            $dimension = $item->provenanceMetadata['dimension'] ?? null;

            if (! is_string($subjectKey) || $subjectKey === '' || ! is_string($dimension) || $dimension === '') {
                continue;
            }

            $bySubjectAndDimension[$subjectKey . '|' . $dimension][] = $item;
        }

        $conflicts = [];

        foreach ($bySubjectAndDimension as $groupKey => $group) {
            if (count($group) < 2) {
                continue;
            }

            for ($i = 0; $i < count($group); $i++) {
                for ($j = $i + 1; $j < count($group); $j++) {
                    $a = $group[$i];
                    $b = $group[$j];

                    if (self::explainedByVersionOrTime($a, $b)) {
                        continue;
                    }

                    $valueA = $a->provenanceMetadata['value'] ?? null;
                    $valueB = $b->provenanceMetadata['value'] ?? null;

                    if ($valueA === $valueB) {
                        continue;
                    }

                    [$subjectKey, $dimension] = explode('|', $groupKey, 2);

                    $conflicts[] = new RagEvidenceConflict(
                        conflictId: (string) Str::uuid(),
                        subjectKey: $subjectKey,
                        conflictingEvidenceIds: [$a->evidenceId, $b->evidenceId],
                        conflictDimension: $dimension,
                        values: [$a->evidenceId => $valueA, $b->evidenceId => $valueB],
                        detectedBy: 'EvidenceOrchestrator::detectConflicts',
                    );
                }
            }
        }

        return $conflicts;
    }

    private static function explainedByVersionOrTime(RagEvidenceItem $a, RagEvidenceItem $b): bool
    {
        if ($a->sourceVersion !== null && $b->sourceVersion !== null && $a->sourceVersion !== $b->sourceVersion) {
            return true;
        }

        if ($a->sourceTimestamp !== null && $b->sourceTimestamp !== null && $a->sourceTimestamp !== $b->sourceTimestamp) {
            return true;
        }

        return false;
    }
}
