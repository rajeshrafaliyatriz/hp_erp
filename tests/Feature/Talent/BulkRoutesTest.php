<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\talent\BulkApplicationController;
use Illuminate\Http\Request;
use Tests\Support\BuildsBulkRecruitingWorld;
use Tests\TestCase;

/**
 * Who may reach the five bulk-action routes of the Recruitment screen (22 Dec 2026): the recruiting tier (`profile:admin,hr,recruiter`), and the e-mail route is throttled to
 * 6 requests a minute on top.
 *
 * Two layers, as in OfferTemplateRouteSecurityTest: the router's own middleware list for each route, and the REAL request through the REAL middleware with a real token for each
 * role. Nothing here can send mail (see BuildsBulkRecruitingWorld).
 */
class BulkRoutesTest extends TestCase
{
    use BuildsBulkRecruitingWorld;

    private const ROUTES = [
        'recruiters' => ['GET', '/api/talent/recruiters'],
        'tags' => ['GET', '/api/talent/application-tags'],
        'assignRecruiter' => ['POST', '/api/talent/applications/bulk/recruiter'],
        'changeTags' => ['POST', '/api/talent/applications/bulk/tags'],
        'sendEmail' => ['POST', '/api/talent/applications/bulk/email'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBulkRecruitingWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownBulkRecruitingWorld();
        parent::tearDown();
    }

    /** @return array<string, mixed> a valid body for each route that takes one */
    private function body(string $method, int $application): array
    {
        return match ($method) {
            'assignRecruiter' => ['application_ids' => [$application], 'recruiter_id' => null],
            'changeTags' => ['application_ids' => [$application], 'add' => ['Java']],
            'sendEmail' => ['application_ids' => [$application], 'subject' => 'Hello', 'body' => 'A message.'],
            default => [],
        };
    }

    public function test_the_five_routes_exist_and_name_the_controller_methods(): void
    {
        foreach (self::ROUTES as $method => [$verb, $uri]) {
            $route = $this->app['router']->getRoutes()->match(Request::create($uri, $verb));

            $this->assertSame(BulkApplicationController::class . '@' . $method, $route->getActionName(), $verb . ' ' . $uri);
        }
    }

    public function test_every_route_carries_the_recruiting_tier_and_only_the_email_route_is_throttled(): void
    {
        foreach (self::ROUTES as $method => [$verb, $uri]) {
            $middleware = $this->app['router']->getRoutes()->match(Request::create($uri, $verb))->gatherMiddleware();

            $this->assertContains('profile:admin,hr,recruiter', $middleware, $verb . ' ' . $uri);
            $method === 'sendEmail'
                ? $this->assertContains(\App\Http\Middleware\ThrottleByTokenOwner::class . ':bulk-email,6,1', $middleware, 'the e-mail batch is throttled, per person')
                : $this->assertNotContains(\App\Http\Middleware\ThrottleByTokenOwner::class . ':bulk-email,6,1', $middleware, $verb . ' ' . $uri);
        }
    }

    /**
     * @return array<string, array{0: int, 1: bool}> profile id, whether the role is allowed
     */
    public static function roles(): array
    {
        return [
            'an Employee'   => [17, false],
            'a Recruiter'   => [22, true],
            'an HR Manager' => [19, true],
            'an Admin'      => [20, true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('roles')]
    public function test_the_real_middleware_answers_each_role_on_every_route(int $profile, bool $allowed): void
    {
        $person = $this->bwPerson('Role' . $profile, $profile);
        $application = $this->bwApplication();
        $token = $this->bwToken($person);

        foreach (self::ROUTES as $method => [$verb, $uri]) {
            $response = $this->withHeader('Authorization', 'Bearer ' . $token)->json($verb, $uri, $this->body($method, $application));

            $allowed
                ? $this->assertSame(200, $response->getStatusCode(), $verb . ' ' . $uri . ' ' . $response->getContent())
                : $this->assertSame(403, $response->getStatusCode(), $verb . ' ' . $uri . ' ' . $response->getContent());
            if (! $allowed) {
                $this->assertSame(0, $response->json('status'));
            }
        }

        if (! $allowed) {
            // refused means refused: nothing was tagged, assigned, logged or sent
            $this->assertSame(0, $this->bwCount('talent_application_tags'));
            $this->assertSame(0, $this->bwCount('talent_candidate_messages'));
            $this->assertSame([], $this->mail->sent);
        } else {
            $this->assertSame(1, $this->bwCount('talent_application_tags'));
            $this->assertSame(1, $this->bwCount('talent_candidate_messages'), 'the e-mail ran (the gate is closed, so it sent nothing, and logged it)');
            $this->assertSame([], $this->mail->sent);
        }
    }

    public function test_no_token_is_a_401_on_all_five(): void
    {
        $application = $this->bwApplication();

        foreach (self::ROUTES as $method => [$verb, $uri]) {
            $response = $this->json($verb, $uri, $this->body($method, $application));

            $this->assertSame(401, $response->getStatusCode(), $verb . ' ' . $uri);
        }

        $this->assertSame(0, $this->bwCount('talent_application_tags'));
        $this->assertSame(0, $this->bwCount('talent_candidate_messages'));
    }

    public function test_the_seventh_email_batch_in_a_minute_is_refused_with_429_and_other_routes_are_not_throttled_by_it(): void
    {
        $hr = $this->bwPerson('Hema', 19);
        $application = $this->bwApplication();
        $token = $this->bwToken($hr);
        $headers = ['Authorization' => 'Bearer ' . $token];

        // a body that fails validation: cheap, and it still counts against the limit
        for ($i = 1; $i <= 6; $i++) {
            $response = $this->withHeaders($headers)->json('POST', '/api/talent/applications/bulk/email', ['application_ids' => []]);
            $this->assertSame(422, $response->getStatusCode(), "request $i");
        }

        $seventh = $this->withHeaders($headers)->json('POST', '/api/talent/applications/bulk/email', $this->body('sendEmail', $application));
        $this->assertSame(429, $seventh->getStatusCode());
        $this->assertSame(0, $this->bwCount('talent_candidate_messages'), 'the refused batch did not run');

        $this->assertSame(200, $this->withHeaders($headers)->json('GET', '/api/talent/application-tags')->getStatusCode());
    }
}
