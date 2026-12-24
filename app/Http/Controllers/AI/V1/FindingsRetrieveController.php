<?php

namespace App\Http\Controllers\AI\V1;

use App\Http\Controllers\AI\AiController;
use App\Services\GraphIntelligence\GraphIntelligenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * `findings.retrieve` — GET /api/ai/v1/findings/retrieve.
 *
 * The Finding contract's general-purpose read: every registered
 * FindingSource (g2g_competency_relationship_candidates,
 * graph_health_proposals), each finding classified
 * VALIDATED_FACT/HYPOTHESIS/PREDICTION. Sits behind the same
 * `platformright:/ai/knowledge-graph,view` gate as graph.search/traverse —
 * this reads knowledge-graph candidate/health data, unlike the ungated
 * `graph.reason` (which wraps the unrelated HR/Commercial InsightService).
 */
class FindingsRetrieveController extends AiController
{
    public function __construct(private readonly GraphIntelligenceService $graphIntelligence)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $result = $this->graphIntelligence->retrieveFindings(
                [
                    'sources' => (array) $request->input('sources', []),
                    'status' => $request->input('status'),
                    'limit' => $request->input('limit', 50),
                ],
                $this->scope($request)
            );

            return $this->success('Findings retrieved.', $result);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }
}
