<?php

namespace App\Http\Controllers\AI;

use App\Domain\AI\Recommendations\RecommendationRepository;
use App\Domain\KnowledgeGraph\GraphModuleBrowser;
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
 *   3. A genuine Neo4j anchor, resolved explicitly (see resolveKgAnchor()) —
 *      never guessed. An unresolvable anchor returns an honest null with a
 *      stated reason, the same "an empty result is a normal, reportable
 *      state, not an error" ethic `GraphRagRetriever`'s own docblock states.
 *   4. The anchor lookup goes through `GraphModuleBrowser::nodeDetail()`, the
 *      same canonical `:G2gNode` engine the Knowledge Graph screen itself
 *      uses — this is what makes the two screens agree on the same data.
 */
class ContextGraphController extends AiController
{
    public function __construct(
        private readonly RecommendationRepository $recommendations,
        private readonly GraphModuleBrowser $browser,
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

            [$kgContext, $kgContextReason] = $this->resolveKgAnchor($chain['reasoning'], $institute);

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

    /**
     * Resolves a real, auditable Neo4j anchor for this recommendation's
     * reasoning — never a guess.
     *
     * Path (verified live, not assumed): `hpbrain_reasoning_steps.signal_id`
     * is a UUID referencing `hpbrain_signals.id` — a different id-space from
     * `crm_signal_inbox` entirely (an earlier draft of this method assumed
     * they were the same; they are not, confirmed by testing against a real
     * reasoning step whose `signal_id` had no numeric form). `hpbrain_signals`
     * carries its own `related_entity_type`/`related_entity_id` pair, which
     * — checked live — only ever takes the values `Person` or `Department`,
     * both real `GraphSchema` labels. That pair is the genuine anchor: it is
     * verified against `GraphSchema::knowsLabel()` before use, and the
     * signal's own `tenant_id` is required to match the caller's resolved
     * institute before any lookup runs, so a signal belonging to a different
     * organisation can never leak through here.
     */
    private function resolveKgAnchor(?array $reasoning, int $institute): array
    {
        $signalId = $reasoning['signal_id'] ?? null;

        if ($signalId === null) {
            return [null, "This recommendation's reasoning step does not reference a signal."];
        }

        $signal = DB::table('hpbrain_signals')->where('id', $signalId)->first(['tenant_id', 'related_entity_type', 'related_entity_id']);

        if ($signal === null) {
            return [null, "Signal {$signalId} referenced by this reasoning step was not found."];
        }

        if ((int) $signal->tenant_id !== $institute) {
            return [null, 'The referenced signal does not belong to this organisation.'];
        }

        $label = (string) $signal->related_entity_type;
        $entityId = $signal->related_entity_id;

        if ($label === '' || $entityId === null || ! \App\Services\Graph\GraphSchema::knowsLabel($label)) {
            return [null, "The referenced signal's related entity type ('{$label}') has no knowledge graph presence."];
        }

        $uid = "g2g:{$label}:{$institute}:{$entityId}";
        $detail = $this->browser->nodeDetail($label, $uid, $institute, 20);

        if ($detail['node'] === null) {
            return [null, "The referenced {$label} (#{$entityId}) exists in SQL but has not yet synced to the knowledge graph."];
        }

        return [
            [
                'anchor_label' => $label,
                'node' => $detail['node'],
                'relationships' => $detail['edges'],
                'nodes' => $detail['nodes'],
            ],
            null,
        ];
    }
}
