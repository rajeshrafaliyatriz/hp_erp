<?php

namespace Tests\Feature\Talent;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\BuildsMyTalentWorld;
use Tests\TestCase;

/**
 * The six "My Talent" routes, through the real router and its middleware (the other two test classes call the controller directly): they exist, they sit behind `api.token` and
 * nothing else (no role gate: an Employee must reach them), and an unsigned request is refused before any controller code runs.
 */
class MyTalentRoutesTest extends TestCase
{
    use BuildsMyTalentWorld;

    private const ROUTES = [
        ['GET', 'api/me/talent/summary', 'summary'],
        ['GET', 'api/me/talent/onboarding', 'onboarding'],
        ['POST', 'api/me/talent/onboarding/tasks/{id}/complete', 'completeTask'],
        ['GET', 'api/me/talent/exit', 'exit'],
        ['POST', 'api/me/talent/exit/resign', 'resign'],
        ['POST', 'api/me/talent/exit/withdraw', 'withdraw'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMyTalentWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownMyTalentWorld();
        parent::tearDown();
    }

    public function test_the_six_routes_are_registered_to_the_controller_behind_the_token_gate_alone(): void
    {
        foreach (self::ROUTES as [$verb, $uri, $method]) {
            $route = Route::getRoutes()->match(\Illuminate\Http\Request::create('/' . str_replace('{id}', '1', $uri), $verb));

            $this->assertSame(\App\Http\Controllers\Api\Me\MyTalentController::class . '@' . $method, $route->getActionName(), "$verb $uri");
            $this->assertContains('api.token', $route->gatherMiddleware(), "$verb $uri");

            // no role, profile or subject gate: every signed-in person is let in, and the controller scopes the rows to them
            foreach ($route->gatherMiddleware() as $middleware) {
                $this->assertDoesNotMatchRegularExpression('/^(profile|subject|role|can|menu)/', (string) $middleware, "$verb $uri: $middleware");
            }
        }
    }

    public function test_an_unsigned_request_is_refused_by_the_gate_and_a_signed_one_gets_the_envelope(): void
    {
        foreach (self::ROUTES as [$verb, $uri]) {
            $response = $this->json($verb, '/' . str_replace('{id}', '1', $uri));

            $this->assertSame(401, $response->getStatusCode(), "$verb $uri");
            $this->assertSame(0, $response->json('status'), "$verb $uri");
        }

        $person = $this->mtUser(['first_name' => 'Asha', 'last_name' => 'Patel']);
        $this->mtJourney($person, ['position' => 'Accountant']);

        $response = $this->withHeader('Authorization', 'Bearer ' . $this->mtToken($person))->getJson('/api/me/talent/onboarding');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->json('status'));
        $this->assertSame('Accountant', $response->json('data.journey.position'));
        $this->assertSame(1, DB::table('talent_onboarding_journeys')->count());
    }
}
