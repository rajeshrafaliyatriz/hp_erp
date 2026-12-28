<?php

namespace App\Http\Controllers\AI;

use App\Domain\Graph\Health\GraphChangeGovernanceService;
use App\Domain\Graph\Health\GraphHealthDashboardService;
use App\Domain\Graph\Health\Neo4jGraphHealthReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Throwable;

/**
 * Epic 6 — Knowledge Graph Health Monitoring & Self-Improvement.
 *
 * New, NOT a port of `hpbrain_backend`'s own `GraphHealthController` (that
 * one is the broken reference this epic is explicitly not repeating).
 *
 * ── IDENTITY: WHY THIS DOES NOT LITERALLY COPY `$request->user()` ──────────
 *
 * The instruction for this controller was to bind `reviewedBy`/`appliedBy`/
 * `actor` the same way `App\Http\Controllers\Api\GraphQuarantineController::approve()`
 * already does — `$request->user()->getAuthIdentifier()` — never from a
 * request-body field. That INTENT (identity from the authenticated layer,
 * never request input) is kept here exactly. The literal call is not,
 * because it would silently be wrong in this specific route group:
 *
 *   - `config/auth.php` has no `sanctum` guard at all; `'defaults.guard'`
 *     is `'web'` (session-based).
 *   - `AiAuth` (this route group's real authenticator, `routes/ai.php`)
 *     never calls `Auth::login()` or `$request->setUserResolver()` — it
 *     resolves the caller purely from the bearer token into the `ai_auth`
 *     request attribute, which `AiContextHydrator` then turns into the
 *     `ai_scope` attribute this class's own `scope()` reads.
 *
 * So `$request->user()` would resolve against the empty session guard and
 * return null on every route in this group — which is presumably also why
 * `GraphQuarantineController` "currently has no registered route": that
 * pattern was written for a controller meant to sit behind `auth:sanctum`
 * directly, not behind `AiAuth`. Binding actor identity to it here would not
 * fail loudly; it would silently stamp every proposal/approval with a null
 * actor. `$this->scope($request)->userId` is the real, bearer-token-resolved
 * caller id THIS route group's own auth layer actually populates — the same
 * source `EvidenceRagController` already uses for its `actor_id` audit
 * field — so every write below is bound to that instead, with the same
 * "never from request input" property GraphQuarantineController's pattern
 * exists to enforce.
 *
 * `propose`/`approve`/`reject`/`apply`/`rollback` are deliberately NOT behind
 * the `knowledge-graph,view` right every read in this group shares — see
 * `routes/ai.php`'s own comment and
 * `2026_12_21_000004_add_knowledge_graph_health_menu_entries.php`.
 */
class GraphHealthController extends AiController
{
    public function __construct(
        private readonly GraphHealthDashboardService $dashboardService,
        private readonly GraphChangeGovernanceService $governance,
    ) {
    }

    private function tenantId(Request $request): ?int
    {
        $scope = $this->scope($request);

        return $scope->isPlatformOwner ? null : $scope->selectedInstituteId;
    }

    /** `GraphChangeGovernanceService` treats this as a generic string key throughout — see that class's own docblock. */
    private function tenantKey(Request $request): string
    {
        $tenantId = $this->tenantId($request);

        return $tenantId !== null ? (string) $tenantId : 'default';
    }

    /** See class docblock: the real, bearer-token-resolved caller id, never request input. */
    private function actor(Request $request): string
    {
        return (string) $this->scope($request)->userId;
    }

    /** `GET /knowledge-graph/health/dashboard` */
    public function dashboard(Request $request): JsonResponse
    {
        try {
            $options = [
                'offset' => max(0, (int) $request->input('offset', 0)),
                'limit' => $this->limit($request, 500, Neo4jGraphHealthReader::MAX_SCAN_LIMIT),
            ];

            if ($request->filled('family')) {
                $options['family'] = (string) $request->input('family');
            }

            $dashboard = $this->dashboardService->buildDashboardForTenant($this->tenantId($request), $options);

            return $this->success('Knowledge graph health dashboard.', $dashboard);
        } catch (InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 422);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** `POST /knowledge-graph/health/proposals` */
    public function propose(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'category' => ['sometimes', 'string', 'max:64'],
                'action' => ['required', 'string', 'max:64'],
                'product' => ['sometimes', 'string', 'max:32'],
                'target_ids' => ['required', 'array', 'min:1'],
                'target_ids.*' => ['string'],
                'proposed_patch' => ['sometimes', 'array'],
                'rationale' => ['sometimes', 'string', 'max:2000'],
            ]);

            $recommendation = $validated + ['tenant_id' => $this->tenantKey($request)];

            $proposal = $this->governance->propose($recommendation, $this->actor($request));

            return $this->success('Correction proposed.', $proposal, 201);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /**
     * `POST /knowledge-graph/health/proposals/{proposalId}/approve`
     *
     * TENANT ISOLATION (confirmed gap, fixed this pass): this and the three
     * actions below called the governance service with no tenant
     * parameter at all — any authenticated caller holding this route
     * group's governance permission in ANY tenant could act on a
     * DIFFERENT tenant's proposal simply by knowing its id. Fixed by
     * passing the exact same `tenantKey()` `propose()` above already uses
     * to tag a new proposal, so the service can refuse a mismatch.
     */
    public function approve(Request $request, string $proposalId): JsonResponse
    {
        try {
            $comment = (string) $request->input('comment', '');
            $proposal = $this->governance->approve($proposalId, $this->tenantKey($request), $this->actor($request), $comment);

            return $this->success('Proposal approved.', $proposal);
        } catch (InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 422);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** `POST /knowledge-graph/health/proposals/{proposalId}/reject` */
    public function reject(Request $request, string $proposalId): JsonResponse
    {
        try {
            $reason = (string) $request->input('reason', '');
            $proposal = $this->governance->reject($proposalId, $this->tenantKey($request), $this->actor($request), $reason);

            return $this->success('Proposal rejected.', $proposal);
        } catch (InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 422);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** `POST /knowledge-graph/health/proposals/{proposalId}/apply` */
    public function apply(Request $request, string $proposalId): JsonResponse
    {
        try {
            $before = (array) $request->input('before_state', []);
            $after = (array) $request->input('after_state', []);
            $result = $this->governance->applyApproved($proposalId, $this->tenantKey($request), $this->actor($request), $before, $after);

            return $this->success('Proposal applied.', $result);
        } catch (InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 422);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }

    /** `POST /knowledge-graph/health/proposals/{proposalId}/rollback` */
    public function rollback(Request $request, string $proposalId): JsonResponse
    {
        try {
            $reason = (string) $request->input('reason', '');
            $result = $this->governance->rollback($proposalId, $this->tenantKey($request), $this->actor($request), $reason);

            return $this->success('Proposal rolled back.', $result);
        } catch (InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 422);
        } catch (Throwable $exception) {
            return $this->handle($exception);
        }
    }
}
