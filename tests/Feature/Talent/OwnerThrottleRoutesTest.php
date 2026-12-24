<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\Api\Me\MyTalentController;
use App\Http\Controllers\talent\BulkApplicationController;
use App\Http\Middleware\ThrottleByTokenOwner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * THE REAL ROUTES of the per-person limits (23 Dec 2026, cold review): copy this file to tests/Feature/Talent/ AFTER routes/api.php carries the four lines of the BE-B report.
 * It reads the route table only, so it needs no database: the behaviour of the middleware and of the controllers is in ThrottleByTokenOwnerTest and BulkEmailBatchTest, and the
 * existing BulkRoutesTest / MyTalentRoutesTest already send real requests through these routes.
 */
class OwnerThrottleRoutesTest extends TestCase
{
    private function route(string $verb, string $uri)
    {
        return Route::getRoutes()->match(Request::create($uri, $verb));
    }

    public function test_resigning_and_withdrawing_each_have_a_limit_of_five_an_hour_per_person_behind_the_token_gate(): void
    {
        foreach (['resign' => 'exit-resign', 'withdraw' => 'exit-withdraw'] as $method => $name) {
            $route = $this->route('POST', '/api/me/talent/exit/' . $method);

            $this->assertSame(MyTalentController::class . '@' . $method, $route->getActionName());
            $this->assertContains('api.token', $route->gatherMiddleware(), $method);
            $this->assertContains(ThrottleByTokenOwner::class . ':' . $name . ',5,60', $route->gatherMiddleware(), $method);
        }
    }

    public function test_the_other_my_talent_routes_are_not_limited(): void
    {
        foreach ([['GET', '/api/me/talent/exit'], ['GET', '/api/me/talent/summary'], ['GET', '/api/me/talent/onboarding']] as [$verb, $uri]) {
            foreach ($this->route($verb, $uri)->gatherMiddleware() as $middleware) {
                $this->assertStringNotContainsString('ThrottleByTokenOwner', (string) $middleware, "$verb $uri");
            }
        }
    }

    public function test_the_bulk_email_route_is_limited_per_person_and_no_longer_by_the_shared_unnamed_throttle(): void
    {
        $middleware = $this->route('POST', '/api/talent/applications/bulk/email')->gatherMiddleware();

        $this->assertContains(ThrottleByTokenOwner::class . ':bulk-email,6,1', $middleware);
        $this->assertContains('profile:admin,hr,recruiter', $middleware);
        $this->assertNotContains('throttle:6,1', $middleware, 'one shared bucket per address for every unnamed throttle in the application');
    }

    public function test_the_check_route_is_behind_the_recruiting_tier_and_takes_only_a_uuid(): void
    {
        $route = $this->route('GET', '/api/talent/applications/bulk/email/3f2b8c1e-5d4a-4f6b-9a7c-1e2d3c4b5a69');

        $this->assertSame(BulkApplicationController::class . '@emailBatch', $route->getActionName());
        $this->assertContains('profile:admin,hr,recruiter', $route->gatherMiddleware());

        $this->expectException(NotFoundHttpException::class);
        $this->route('GET', '/api/talent/applications/bulk/email/not-a-uuid');
    }
}
