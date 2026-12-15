<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\Recommendations\RecommendationRepository;
use App\Services\Ai\KgAnchorResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Context Graph — decision/recommendation evidence provenance.
 *
 * For G2G this means: Signal/Lead/Opportunity → Evidence → Recommendation →
 * Decision, not a K-12-style learner profile (G2G has no learner concept).
 * Assembles 4 real, pre-existing sources into one response — nothing
 * fabricated:
 *
 *   1. `RecommendationRepository::explain()` — recommendation + reasoning + evidence
 *      (unchanged, reused as-is).
 *   2. Decision history — the approve/reject/defer events
 *      `RecommendationController::decide()` already writes via `AiAuditLogger`,
 *      read back here for the first time; nothing new is written.
 *   3. A genuine Neo4j anchor, resolved explicitly via `KgAnchorResolver`
 *      (see that class's `resolveForSignal()`) — never guessed. An
 *      unresolvable anchor returns an honest null with a stated reason, the
 *      same "an empty result is a normal, reportable state, not an error"
 *      ethic `GraphRagRetriever`'s own docblock states.
 *   4. The anchor lookup goes through `GraphModuleBrowser::nodeDetail()`
 *      (inside `KgAnchorResolver`), the same canonical `:G2gNode` engine the
 *      Knowledge Graph screen itself uses — this is what makes the two
 *      screens agree on the same data.
 *
 * The anchor-resolution logic used to be a private method on this class
 * (`resolveKgAnchor()`). It is now `App\Services\Ai\KgAnchorResolver`,
 * extracted unchanged so `App\Domain\SharedContext\ContextAssembler` can
 * reuse the identical rule for a caller-named `entity_type`/`entity_id`,
 * not only for a recommendation's reasoning-step signal. This class's own
 * behavior is unchanged by that move.
 */
class ContextGraphController extends AiController
{
    public function __construct(
        private readonly RecommendationRepository $recommendations,
        private readonly KgAnchorResolver $kgAnchorResolver,
    ) {
    }

    public function show(Request $request, string $recommendation): JsonResponse
    {
        try {
            $scope = $this->scope($request);
            $institute = $scope->selectedInstituteId;

            $chain = $this->recommendations->explain($recommendation, $institute);

            if ($chain['recommendation'] === null) {
                return $this->failure('That recommendation was not found.', 404);
            }

            [$kgContext, $kgContextReason] = $this->kgAnchorResolver->resolveForSignal($chain['reasoning'], $institute);

            return $this->success('Context graph.', [
                'recommendation' => $chain['recommendation'],
                'reasoning' => $chain['reasoning'],
                'evidence' => $chain['evidence'],
                'decisions' => $this->decisionHistory($recommendation),
                'kg_context' => $kgContext,
                'kg_context_reason' => $kgContextReason,
            ]);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * The real approve/reject/defer events already written to `ai_audit_logs`
     * by `RecommendationController::decide()`. The recommendation's own id is
     * a UUID, so `AiAuditLogger::record()` (which only accepts a numeric
     * `subject_id`) stores it inside the JSON `payload` column instead —
     * matched back here via `JSON_UNQUOTE(JSON_EXTRACT(...))` rather than a
     * numeric column lookup.
     */
    private function decisionHistory(string $recommendationId): array
    {
        return DB::table('ai_audit_logs')
            ->where('event_type', 'like', 'ai.recommendation.%')
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.recommendation_id')) = ?", [$recommendationId])
            ->orderBy('created_at')
            ->get(['event_type', 'actor_id', 'message', 'payload', 'created_at'])
            ->map(function ($row) {
                $payload = json_decode((string) $row->payload, true) ?: [];

                return [
                    'decision' => str_replace('ai.recommendation.', '', (string) $row->event_type),
                    'by' => $row->actor_id,
                    'at' => (string) $row->created_at,
                    'message' => $row->message,
                    'from' => $payload['from'] ?? null,
                    'to' => $payload['to'] ?? null,
                    'note' => $payload['note'] ?? null,
                ];
            })
            ->values()
            ->all();
    }
}
