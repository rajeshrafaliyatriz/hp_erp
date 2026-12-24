<?php

namespace App\Http\Controllers\AI\V1;

use App\Http\Controllers\AI\AiController;
use App\Services\GraphIntelligence\GraphIntelligenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/** `graph.risk_indicators` — GET /api/ai/v1/graph/risk-indicators. findings.retrieve preset to the competency-gap future-risk source. Always PREDICTION. */
class GraphRiskIndicatorsController extends AiController
{
    public function __construct(private readonly GraphIntelligenceService $graphIntelligence)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $data = $request->validate(['person_uid' => ['required', 'string', 'max:255']]);

            $result = $this->graphIntelligence->riskIndicators($data, $this->scope($request));

            return $this->success('ok', $result);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }
}
