<?php

namespace App\Http\Controllers\AI\V1;

use App\Http\Controllers\AI\AiController;
use App\Services\GraphIntelligence\GraphIntelligenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * `entity.resolve` — POST /api/ai/v1/entities/resolve.
 *
 * Proxies to Enterprise Brain's real cross-product identity resolver via
 * `GraphIntelligenceService::resolveEntity()` / the new `EbGraphQueryClient`.
 * No extra `platformright` gate beyond the base `AiAuth` stack — EB gates its
 * own side (see this route's own comment in
 * `routes/ai_graph_intelligence_v1.php`).
 */
class EntityResolveController extends AiController
{
    public function __construct(private readonly GraphIntelligenceService $graphIntelligence)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $result = $this->graphIntelligence->resolveEntity(
                [
                    'label' => (string) $request->input('label', ''),
                    'candidate' => (array) $request->input('candidate', []),
                ],
                $this->scope($request)
            );

            return $this->success('Entity resolution result.', $result);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }
}
