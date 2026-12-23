<?php

namespace App\Http\Controllers\AI\V1;

use App\Http\Controllers\AI\AiController;
use App\Services\GraphIntelligence\GraphIntelligenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * `graph.search` — GET /api/ai/v1/graph/search.
 *
 * Thin by design: the bound (`GraphModuleBrowser::MAX_SEARCH_LIMIT`), the
 * response shape (`{term, confidence:null, hits:[{node,label,relevance:null,
 * provenance,explanation}], truncated}`), and the "never answer a graph
 * outage as a plain 200" discipline all live in `GraphIntelligenceService` /
 * `GraphModuleBrowser`. This controller only resolves the request scope,
 * forwards input, and wraps the result in this API's own envelope.
 */
class GraphSearchController extends AiController
{
    public function __construct(private readonly GraphIntelligenceService $graphIntelligence)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $result = $this->graphIntelligence->search(
                [
                    'q' => (string) $request->input('q', ''),
                    'labels' => (array) $request->input('labels', []),
                    'limit' => $request->input('limit', 30),
                ],
                $this->scope($request)
            );

            return $this->success('Search results.', $result);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * A graph outage is a service error, not an empty result — same
     * discipline `GraphBrowserController::success()` already enforces for
     * the legacy `/api/ai/knowledge-graph/*` routes this wraps.
     */
    protected function success(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        if (is_array($data) && ! empty($data['unavailable'])) {
            return $this->failure('The knowledge graph is temporarily unavailable. Please try again shortly.', 502);
        }

        return parent::success($message, $data, $status);
    }
}
