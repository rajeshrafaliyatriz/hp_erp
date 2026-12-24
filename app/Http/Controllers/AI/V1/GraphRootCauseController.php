<?php

namespace App\Http\Controllers\AI\V1;

use App\Http\Controllers\AI\AiController;
use App\Services\GraphIntelligence\GraphIntelligenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/** `graph.root_cause` — GET /api/ai/v1/graph/root-cause. findings.retrieve preset to the competency-gap root-cause source. Always HYPOTHESIS. */
class GraphRootCauseController extends AiController
{
    public function __construct(private readonly GraphIntelligenceService $graphIntelligence)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $data = $request->validate(['person_uid' => ['required', 'string', 'max:255']]);

            $result = $this->graphIntelligence->rootCause($data, $this->scope($request));

            return $this->success('ok', $result);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }
}
