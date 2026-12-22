<?php

namespace App\Http\Controllers\AI;

use App\Domain\KnowledgeGraph\Analytics\CompetencyCentralityService;
use App\Domain\KnowledgeGraph\Analytics\CompetencyRelationshipDiscoveryEngine;
use App\Services\Graph\Neo4jCapabilityProbe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Epic 5 — Intelligent Relationship Discovery & Graph Analytics.
 *
 * Sits beside `GraphBrowserController` in the same `knowledge-graph,view`
 * capability (`routes/ai.php`): browsing the graph and analysing it are the
 * same console's two facets, not two separate capabilities.
 *
 * Every underlying service already returns an honest `['available' => bool, ...]`
 * shape on a Neo4j failure, so this controller never needs its own
 * try/catch — there is nothing left that can throw once each service call
 * returns.
 */
class CompetencyRelationshipAnalyticsController extends AiController
{
    public function __construct(
        private readonly CompetencyRelationshipDiscoveryEngine $discovery,
        private readonly CompetencyCentralityService $centrality,
        private readonly Neo4jCapabilityProbe $capabilityProbe,
    ) {
    }

    private function tenantId(Request $request): ?int
    {
        $scope = $this->scope($request);

        return $scope->isPlatformOwner ? null : $scope->selectedInstituteId;
    }

    /** Indirect (2-hop) and missing-relationship candidates, merged into one reviewable list. */
    public function discover(Request $request): JsonResponse
    {
        $tenantId = $this->tenantId($request);
        $limit = $this->limit($request, 50, 200);

        $indirect = $this->discovery->discoverIndirectCompetencyRequirements($tenantId, $limit);
        $missing = $this->discovery->discoverMissingSuccessionLinks(
            $tenantId,
            max(1, (int) $request->input('min_shared_competencies', 3)),
            $limit
        );

        return $this->success('Competency relationship candidates discovered.', [
            'available' => $indirect['available'] && $missing['available'],
            'indirect_competency_requirements' => $indirect,
            'missing_succession_links' => $missing,
        ]);
    }

    /** Fan-in centrality on `Competency` — the training-investment chokepoint view. */
    public function centrality(Request $request): JsonResponse
    {
        $result = $this->centrality->competencyFanIn($this->tenantId($request), $this->limit($request, 50, 200));

        return $this->success('Competency centrality computed.', $result);
    }

    /** Which future graph-analytics capabilities this Neo4j instance could support. */
    public function capabilities(Request $request): JsonResponse
    {
        return $this->success('Graph analytics capability probe.', [
            'community_detection' => $this->capabilityProbe->communityDetection(),
            'semantic_similarity' => $this->capabilityProbe->semanticSimilarity(),
        ]);
    }
}
