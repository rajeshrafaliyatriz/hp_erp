<?php

namespace App\Domain\SharedContext;

/**
 * G2G's implementation of the shared, cross-product integration contract
 * defined in `next_lms_erp/docs/context-graph/CONTEXT_LAYER_DESIGN.md` §5
 * (and the lifecycle in its §6). A single logical shape, implemented per
 * product as a plain in-process class — no network boundary, no shared
 * package across the three repos (K-12 `next_lms_erp`, Enterprise Brain
 * `hpbrain_backend`, G2G here), exactly as that design document specifies.
 *
 * `App\Domain\SharedContext\ContextAssembler` is G2G's one implementation.
 * It wraps existing, unmodified classes — `App\Services\Ai\AiRequestScope`,
 * `App\Services\Ai\AiScopeResolver`/`App\Http\Middleware\AiContextHydrator`
 * (already resolved by the time a controller calls this contract),
 * `App\Domain\AI\Recommendations\RecommendationRepository::explain()`, and
 * `App\Services\Ai\KgAnchorResolver` — it does not replace or duplicate any
 * of them.
 */
interface ContextAssemblyContract
{
    /**
     * Assembles one bounded, authorized Context Object for the active
     * request, or refuses with a `Rejected` reason — never a partial object
     * (CONTEXT_LAYER_DESIGN.md §5).
     *
     * `$scope` MUST carry `['ai_request_scope' => AiRequestScope]`: the
     * identity `AiContextHydrator` already resolved from the caller's
     * Sanctum token, obtained by the calling controller via its own
     * `AiController::scope($request)`. Tenant, user and role are read
     * EXCLUSIVELY from that object. The remaining, caller-supplied keys this
     * implementation reads —
     * `task_id`, `entity_type`, `entity_id`, `module`, `session_id`,
     * `intent_hint` — are never treated as identity or used to authorize
     * anything; every lookup they drive is independently tenant-checked
     * before any of its data reaches the returned `ContextObject`.
     *
     * @param  array<string, mixed>  $scope
     * @param  array<string, mixed>  $hints  Caller-supplied, descriptive only, never used for authorization.
     */
    public function assemble(array $scope, array $hints = []): ContextObject|Rejected;

    /**
     * Thin pass-through to G2G's own decision-history record — never a
     * second copy of the decision trace, and never business logic of its
     * own (CONTEXT_LAYER_DESIGN.md §6, "Audit retrieval": "a thin pass-
     * through to each product's existing decision-history query").
     *
     * `$tenantId` IS AN EXPLICIT PARAMETER, NOT IMPLICIT — the underlying
     * `ai_audit_logs` table has no tenant column of its own, so this
     * verifies the recommendation belongs to `$tenantId` before reading any
     * audit row, never trusting a caller to have already checked ownership.
     *
     * @return array<int, array<string, mixed>>
     */
    public function historyFor(string $decisionId, int $tenantId): array;
}
