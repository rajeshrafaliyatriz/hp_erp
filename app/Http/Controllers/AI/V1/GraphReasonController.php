<?php

namespace App\Http\Controllers\AI\V1;

use App\Domain\Intelligence\Access\IntelligenceDenied;
use App\Http\Controllers\AI\AiController;
use App\Services\GraphIntelligence\GraphIntelligenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * `graph.reason` — GET /api/ai/v1/graph/reason.
 *
 * Thin by design: the detector sweep, the authorize-first/small-group-suppress
 * discipline and the response shape all live in GraphReasoningService (via
 * GraphIntelligenceService), the same seam every other capability in this
 * directory uses. This controller only resolves the request scope, forwards
 * the filters, and wraps the result in this API's own envelope.
 *
 * G2G's InsightService is tenant/caller-wide — there is no subject id to pass,
 * unlike K-12's graph.reason. `IntelligenceDenied` (no organisation of their
 * own, or not an active employee) is caught here explicitly, the same way
 * App\Http\Middleware\IntelligenceIdentity handles it for the dedicated
 * /api/intelligence/* surface, since AiController::handle() does not already
 * know this exception type.
 */
class GraphReasonController extends AiController
{
    public function __construct(private readonly GraphIntelligenceService $graphIntelligence)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        try {
            $result = $this->graphIntelligence->reason(
                [
                    'domain' => $request->input('domain'),
                    'severity' => $request->input('severity'),
                    'category' => $request->input('category'),
                    'surface' => $request->input('surface'),
                    'detector' => $request->input('detector'),
                ],
                $this->scope($request)
            );

            return $this->success('Reasoning complete.', $result);
        } catch (IntelligenceDenied $exception) {
            return $this->failure($exception->getMessage(), 403);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }
}
