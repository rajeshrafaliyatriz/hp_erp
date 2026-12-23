<?php

namespace App\Http\Controllers\AI\V1;

use App\Http\Controllers\AI\AiController;
use App\Services\GraphIntelligence\GraphIntelligenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * `graph.traverse` — GET /api/ai/v1/graph/traverse.
 *
 * Delegates to `GraphModuleBrowser::findPath()`/`findTemplatedPath()` via
 * `GraphIntelligenceService::traverse()` — same `max_depth` bound
 * (`GraphModuleBrowser::MAX_PATH_DEPTH`) `GraphBrowserController::path()`
 * already clamps to, except this layer REJECTS an over-the-cap request
 * (422) rather than silently clamping it, per this feature's own contract.
 */
class GraphTraverseController extends AiController
{
    public function __construct(private readonly GraphIntelligenceService $graphIntelligence)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $result = $this->graphIntelligence->traverse(
                [
                    'from_label' => (string) $request->input('from_label', ''),
                    'from_uid' => (string) $request->input('from_uid', ''),
                    'to_label' => (string) $request->input('to_label', ''),
                    'to_uid' => (string) $request->input('to_uid', ''),
                    'max_depth' => $request->input('max_depth'),
                    'relationship_types' => (array) $request->input('relationship_types', []),
                    'templated' => $request->boolean('templated'),
                ],
                $this->scope($request)
            );

            return $this->success('Traversal result.', $result);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** Same "unavailable is a service error" discipline as GraphSearchController::success(). */
    protected function success(string $message, mixed $data = null, int $status = 200): JsonResponse
    {
        if (is_array($data) && ! empty($data['unavailable'])) {
            return $this->failure('The knowledge graph is temporarily unavailable. Please try again shortly.', 502);
        }

        return parent::success($message, $data, $status);
    }
}
