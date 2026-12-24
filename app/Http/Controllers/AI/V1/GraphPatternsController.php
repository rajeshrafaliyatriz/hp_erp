<?php

namespace App\Http\Controllers\AI\V1;

use App\Http\Controllers\AI\AiController;
use App\Services\GraphIntelligence\GraphIntelligenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/** `graph.patterns` — GET /api/ai/v1/graph/patterns. findings.retrieve preset to role-wide competency-gap concentration. */
class GraphPatternsController extends AiController
{
    public function __construct(private readonly GraphIntelligenceService $graphIntelligence)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $result = $this->graphIntelligence->patterns(['limit' => $request->input('limit', 50)], $this->scope($request));

            return $this->success('ok', $result);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }
}
