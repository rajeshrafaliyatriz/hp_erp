<?php

namespace App\Http\Controllers\AI\V1;

use App\Http\Controllers\AI\AiController;
use App\Services\GraphIntelligence\GraphIntelligenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * `recommend` — GET /api/ai/v1/recommendations.
 *
 * Delegates to the same `RecommendationRepository` resolver
 * `App\Http\Controllers\AI\RecommendationController` already reads from, via
 * `GraphIntelligenceService::recommend()`, which adds a deterministic
 * `explanation` to each row without changing anything that resolver already
 * computes — including the REAL `confidence` value it returns per row.
 *
 * Deliberately a different class from the existing `RecommendationController`
 * (which also owns `approve`/`reject`/`defer` — a decision workflow outside
 * this contract's scope): this is a read-only adapter onto the shared
 * five-capability contract, nothing more.
 */
class RecommendController extends AiController
{
    public function __construct(private readonly GraphIntelligenceService $graphIntelligence)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $result = $this->graphIntelligence->recommend(
                [
                    'status' => $request->input('status'),
                    'limit' => $request->input('limit', 50),
                ],
                $this->scope($request)
            );

            return $this->success('Recommendations resolved.', $result);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }
}
