<?php

namespace Tests\Feature;

use App\Domain\Graph\Health\GraphChangeGovernanceService;
use App\Domain\Graph\Health\GraphHealthDashboardService;
use App\Domain\Graph\Health\GraphHealthMonitor;
use App\Domain\Graph\Health\GraphQualityScorer;
use App\Domain\Graph\Health\GraphRecommendationEngine;
use App\Domain\Graph\Health\Neo4jGraphHealthReader;
use App\Http\Controllers\AI\GraphHealthController;
use App\Services\Ai\AiRequestScope;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Epic 6 — BEHAVIOUR coverage for the tenant-isolation fix, complementing
 * (not replacing) `GraphHealthGovernanceRoutesAccessControlTest`'s route-
 * middleware-configuration checks. Confirmed gap, fixed this pass:
 * `approve`/`reject`/`apply`/`rollback` called the governance service with
 * no tenant parameter at all — any caller holding this route group's
 * governance permission in ANY tenant could act on a DIFFERENT tenant's
 * proposal simply by knowing its id. No dedicated regression test existed
 * for this before now, in either direction (propose's own tenant capture,
 * which `hpbrain_backend`'s own port got wrong and this repo's port
 * already fixed, or the check on the other four actions, which neither
 * port had).
 */
class GraphHealthGovernanceTenantIsolationTest extends TestCase
{
    private function controller(): GraphHealthController
    {
        return new GraphHealthController(
            new GraphHealthDashboardService(
                new GraphHealthMonitor(),
                new GraphQualityScorer(),
                new GraphRecommendationEngine(),
                new Neo4jGraphHealthReader(null),
            ),
            new GraphChangeGovernanceService(),
        );
    }

    private function scopeFor(int $tenantId): AiRequestScope
    {
        return new AiRequestScope(
            userId: 1,
            role: 'staff',
            selectedInstituteId: $tenantId,
            allowedInstituteIds: [$tenantId],
            userProfileId: null,
            clientId: null,
            isAdmin: false,
            isPlatformOwner: false,
        );
    }

    private function request(string $uri, array $body, AiRequestScope $scope): Request
    {
        $request = Request::create($uri, 'POST', $body);
        $request->attributes->set('ai_scope', $scope);

        return $request;
    }

    public function test_governance_actions_refuse_a_cross_tenant_proposal_like_not_found(): void
    {
        $controller = $this->controller();

        $proposeReq = $this->request('/api/ai/knowledge-graph/health/proposals', [
            'action' => 'revalidate_or_refresh_knowledge',
            'target_ids' => ['eval-node-1'],
        ], $this->scopeFor(1));
        $proposeRes = $controller->propose($proposeReq);
        $proposalId = json_decode($proposeRes->getContent(), true)['data']['proposal_id'];

        self::assertSame(201, $proposeRes->getStatusCode());

        // A caller authenticated for a DIFFERENT tenant (institute 2) must
        // be refused on every lifecycle action — reported like "not found"
        // (422, the existing convention this controller's own catch blocks
        // already use for InvalidArgumentException), never "forbidden", so
        // a cross-tenant caller cannot even confirm the proposal exists.
        foreach (['approve', 'reject', 'apply', 'rollback'] as $action) {
            $req = $this->request(
                "/api/ai/knowledge-graph/health/proposals/{$proposalId}/{$action}",
                [],
                $this->scopeFor(2),
            );

            $res = $controller->{$action}($req, $proposalId);
            $decoded = json_decode($res->getContent(), true);

            self::assertSame(422, $res->getStatusCode(), "{$action}() must refuse a cross-tenant proposal.");
            self::assertFalse($decoded['success']);
            self::assertStringContainsString('not found', $decoded['message']);
        }

        // The SAME tenant that proposed it can still approve it — proves
        // the refusal above is tenant-scoped, not a blanket failure.
        $approveReq = $this->request(
            "/api/ai/knowledge-graph/health/proposals/{$proposalId}/approve",
            [],
            $this->scopeFor(1),
        );
        self::assertSame(200, $controller->approve($approveReq, $proposalId)->getStatusCode());
    }
}
