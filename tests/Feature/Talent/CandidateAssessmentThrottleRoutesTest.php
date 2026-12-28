<?php

namespace Tests\Feature\Talent;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * THE THREE PUBLIC ROUTES OF A CANDIDATE'S TEST EACH HAVE THEIR OWN THROTTLE (found 26 Dec 2026, Talent interviewer programme, wave 2).
 *
 * `throttle:N,M` with no name keys a visitor who has no login on the domain and the address alone, so the page load (20 a minute), the autosave (120) and the submit (10) counted in ONE bucket
 * and the strictest limit refused a candidate at Submit after about ten page loads and autosaves in a minute (and a whole lab behind one address would hit it together). The limits are
 * unchanged; each route now carries a name as the third parameter.
 *
 * WAVE 4 (26 Dec 2026, slice S7b): the Start button and the integrity hints are two more public routes of the same page, each with a bucket of its own (`start` 20 a minute, `signal` 60), so five
 * routes, five buckets. They are declared in routes/talent_assessment.php, the other three in routes/api.php.
 */
class CandidateAssessmentThrottleRoutesTest extends TestCase
{
    /** @return array<string, string> the route's last path segment => its `throttle:` middleware string */
    private function throttles(): array
    {
        $found = [];

        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/candidate-assessment/')) {
                continue;
            }

            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && str_starts_with($middleware, 'throttle:')) {
                    $found[$route->methods()[0] . ' ' . $route->uri()] = $middleware;
                }
            }
        }

        return $found;
    }

    public function test_each_public_route_of_a_candidates_test_has_its_own_named_throttle_with_the_same_limits(): void
    {
        $found = $this->throttles();
        ksort($found);   // (the order the routes were registered in is no part of the promise: routes/api.php holds three of them, routes/talent_assessment.php the other two)

        $this->assertSame([
            'GET api/candidate-assessment/{token}' => 'throttle:20,1,candidate-assessment-open',
            'POST api/candidate-assessment/{token}/answer' => 'throttle:120,1,candidate-assessment-answer',
            'POST api/candidate-assessment/{token}/signal' => 'throttle:60,1,candidate-assessment-signal',
            'POST api/candidate-assessment/{token}/start' => 'throttle:20,1,candidate-assessment-start',
            'POST api/candidate-assessment/{token}/submit' => 'throttle:10,1,candidate-assessment-submit',
        ], $found, 'exactly these five routes, each with its own named throttle');
    }

    public function test_no_two_of_them_share_a_bucket(): void
    {
        $names = array_map(static fn (string $middleware): string => explode(',', substr($middleware, strlen('throttle:')))[2] ?? '', $this->throttles());

        $this->assertCount(5, $names);
        $this->assertCount(5, array_unique($names), 'five routes, five buckets');
        $this->assertNotContains('', $names, 'an unnamed throttle shares the one bucket of every other unnamed throttle');
    }
}
