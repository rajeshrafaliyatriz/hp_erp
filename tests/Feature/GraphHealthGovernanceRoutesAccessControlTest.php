<?php

namespace Tests\Feature;

use App\Http\Middleware\RequirePlatformRight;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Epic 6 — proves the write-tier gate on
 * `propose`/`approve`/`reject`/`apply`/`rollback` without touching the real
 * database: this asserts against the REGISTERED ROUTE's own middleware
 * configuration (`Route::getRoutes()`), and separately proves
 * `RequirePlatformRight` denies a caller with no credential at all — which
 * needs no seeded profile/rights row, since an absent bearer token is
 * refused by that middleware's very first check, before any DB query runs.
 *
 * Deliberately NOT a live-DB feature test: dispatching a real authenticated
 * request through the full stack would need a seeded `tbluserprofilemaster`/
 * `tblgroupwise_rights_g2g` row, which this sandboxed test run (sqlite
 * `:memory:` per `phpunit.xml`, no migrations run against it here) does not
 * have — and per this epic's own constraint, nothing here may write to the
 * real, currently-incident-affected MySQL host either.
 */
class GraphHealthGovernanceRoutesAccessControlTest extends TestCase
{
    private function prefix(): string
    {
        return trim((string) config('ai.route_prefix', 'api/ai'), '/');
    }

    private function findRoute(string $method, string $uri): ?RoutingRoute
    {
        foreach (Route::getRoutes() as $route) {
            if (in_array($method, $route->methods(), true) && $route->uri() === $uri) {
                return $route;
            }
        }

        return null;
    }

    public function test_propose_is_registered_behind_the_new_add_tier_right_only(): void
    {
        $route = $this->findRoute('POST', $this->prefix() . '/knowledge-graph/health/proposals');

        $this->assertNotNull($route, 'the propose route must be registered');

        $middleware = $route->gatherMiddleware();

        $this->assertContains('platformright:/ai/knowledge-graph-health,add', $middleware);
        $this->assertNotContains('platformright:/ai/knowledge-graph,view', $middleware, 'propose must not be reachable on the read-only view right alone');
    }

    public function test_approve_reject_apply_rollback_are_registered_behind_the_new_edit_tier_right_only(): void
    {
        foreach (['approve', 'reject', 'apply', 'rollback'] as $action) {
            $route = $this->findRoute('POST', $this->prefix() . "/knowledge-graph/health/proposals/{proposalId}/{$action}");

            $this->assertNotNull($route, "the {$action} route must be registered");

            $middleware = $route->gatherMiddleware();

            $this->assertContains('platformright:/ai/knowledge-graph-health,edit', $middleware, "{$action} must require the edit tier");
            $this->assertNotContains('platformright:/ai/knowledge-graph,view', $middleware, "{$action} must not be reachable on the read-only view right alone");
        }
    }

    public function test_dashboard_stays_on_the_existing_view_tier_right(): void
    {
        $route = $this->findRoute('GET', $this->prefix() . '/knowledge-graph/health/dashboard');

        $this->assertNotNull($route, 'the dashboard route must be registered');

        $middleware = $route->gatherMiddleware();

        $this->assertContains('platformright:/ai/knowledge-graph,view', $middleware, 'the read-only dashboard keeps the existing view-tier right');
        $this->assertNotContains('platformright:/ai/knowledge-graph-health,edit', $middleware);
        $this->assertNotContains('platformright:/ai/knowledge-graph-health,add', $middleware);
    }

    public function test_an_unauthenticated_caller_is_denied_by_the_new_right_before_any_database_lookup(): void
    {
        $middleware = app(RequirePlatformRight::class);

        $request = Request::create('/' . $this->prefix() . '/knowledge-graph/health/proposals', 'POST');

        $response = $middleware->handle($request, fn () => response()->noContent(), '/ai/knowledge-graph-health', 'add');

        // RequirePlatformRight::handle()'s first check is "is a bearer token even
        // present" — refused with 401 before PersonalAccessTokenResolver or
        // MenuRight ever touch the database, so this proves the gate without
        // needing a seeded profile/rights row.
        $this->assertSame(401, $response->getStatusCode());
    }
}
