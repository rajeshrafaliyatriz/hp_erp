<?php

namespace App\Domain\GraphRag;

/**
 * Lightweight role-category gate over already-retrieved evidence — NOT a
 * row-level ACL. config('graph_rag.access.min_role_category') maps a
 * sourceType OR an originating label (provenanceMetadata['original_type'])
 * to the minimum roleCategory (staff|admin|platform_admin) allowed to see
 * it. A key with no declared floor is never denied, regardless of
 * roleCategory.
 *
 * SHIPPED EMPTY BY DESIGN FOR G2G TODAY: `document_library` rows are already
 * tenant/department/visibility-scoped by `DocumentAccess::visibleTo()`
 * before they ever reach this layer, and `EvidenceOrchestrator` only ever
 * asks `GraphRagRetriever` for the CALLING user's own competency context
 * (never another person's — see that class's own docblock), so there is no
 * genuinely identifiable cross-cutting sensitivity in this product's current
 * data model to gate here, unlike the sibling product's ESO-definitions
 * case. This is a scaffold for a future rule, not evidence of one being
 * silently skipped.
 *
 * FAIL CLOSED: a missing roleCategory is ranked as the lowest rank —
 * matching `App\Domain\SharedContext\ContextAssembler`'s own "enforcement
 * point is inside context assembly, not assumed from the caller" discipline,
 * rather than treating an absent caller identity as trusted.
 */
final class EvidenceAccessGate
{
    private const RANK = [
        'staff' => 0,
        'admin' => 1,
        'platform_admin' => 2,
    ];

    /**
     * @param  array<int, RagEvidenceItem>  $items
     * @return array{items: array<int, RagEvidenceItem>, deniedEvidenceIds: array<int, string>}
     */
    public function apply(array $items, ?string $roleCategory): array
    {
        $floors = (array) config('graph_rag.access.min_role_category', []);

        if ($floors === []) {
            return ['items' => $items, 'deniedEvidenceIds' => []];
        }

        $callerRank = self::RANK[$roleCategory] ?? self::RANK['staff'];

        $kept = [];
        $deniedEvidenceIds = [];

        foreach ($items as $item) {
            $requiredRank = $this->requiredRank($item, $floors);

            if ($requiredRank !== null && $callerRank < $requiredRank) {
                $deniedEvidenceIds[] = $item->evidenceId;

                continue;
            }

            $kept[] = $item;
        }

        return ['items' => $kept, 'deniedEvidenceIds' => $deniedEvidenceIds];
    }

    /**
     * The stricter of the two floors that can apply to one item: its
     * sourceType, and (when present) its originating label.
     *
     * @param  array<string, string>  $floors
     */
    private function requiredRank(RagEvidenceItem $item, array $floors): ?int
    {
        $originalType = $item->provenanceMetadata['original_type'] ?? null;

        $candidates = array_filter([
            is_string($floors[$item->sourceType] ?? null) ? self::RANK[$floors[$item->sourceType]] ?? null : null,
            is_string($originalType) && is_string($floors[$originalType] ?? null) ? self::RANK[$floors[$originalType]] ?? null : null,
        ], static fn (?int $rank): bool => $rank !== null);

        return $candidates === [] ? null : max($candidates);
    }
}
