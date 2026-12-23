<?php

namespace App\Http\Controllers\AI\V1;

use App\Http\Controllers\AI\AiController;
use App\Services\GraphIntelligence\GraphIntelligenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * `evidence.retrieve` — GET /api/ai/v1/evidence.
 *
 * Reads `competency_evidence` directly via `GraphIntelligenceService::retrieveEvidence()`
 * (there is no reader class yet — `EvidenceRecorder` is write-only). Always
 * `confidence: null` — the table has no native confidence column; the real
 * `verification` value is surfaced in each item's `explanation` instead.
 */
class EvidenceRetrieveController extends AiController
{
    public function __construct(private readonly GraphIntelligenceService $graphIntelligence)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $result = $this->graphIntelligence->retrieveEvidence(
                [
                    'user_id' => $request->input('user_id'),
                    'competency_id' => $request->input('competency_id'),
                    'kind' => $request->input('kind'),
                    'limit' => $request->input('limit', 50),
                ],
                $this->scope($request)
            );

            return $this->success('Evidence retrieved.', $result);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }
}
