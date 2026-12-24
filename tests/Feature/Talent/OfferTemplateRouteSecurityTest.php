<?php

namespace Tests\Feature\Talent;

use App\Support\SubjectAuthority;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsOfferTemplateWorld;
use Tests\TestCase;

/**
 * Who may reach the offer template endpoints (22 Dec 2026, Offer templates). The controller decides whose rows; the ROUTES decide which roles (routes/api.php):
 *   reads  (list, placeholders, show)                  -> `subject:hr_elevated`   administrator, HR manager, HR executive, executive, auditor
 *   writes (preview, create, update, archive, restore) -> `subject:record_owners` administrator, HR manager, HR executive only
 * An ordinary Employee, a recruiter and a reporting manager reach none of the eight.
 *
 * Two layers are asserted. The router's own middleware list for each of the eight routes (as tests/Feature/TalentAdministrationRouteSecurityTest.php does), and the real
 * request through the real middleware with a real token for each role, so a mistake in the gate is a failing test, not a comment.
 */
class OfferTemplateRouteSecurityTest extends TestCase
{
    use BuildsOfferTemplateWorld;

    private const READS = [
        ['GET', '/api/talent/admin/offer-templates'],
        ['GET', '/api/talent/admin/offer-templates/placeholders'],
        ['GET', '/api/talent/admin/offer-templates/12'],
    ];

    private const WRITES = [
        ['POST', '/api/talent/admin/offer-templates/preview'],
        ['POST', '/api/talent/admin/offer-templates'],
        ['PUT', '/api/talent/admin/offer-templates/12'],
        ['POST', '/api/talent/admin/offer-templates/12/archive'],
        ['POST', '/api/talent/admin/offer-templates/12/restore'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildOfferTemplateWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownOfferTemplateWorld();
        parent::tearDown();
    }

    public function test_the_eight_routes_exist_and_name_the_controller_methods(): void
    {
        $expected = [
            'GET /api/talent/admin/offer-templates' => 'index',
            'GET /api/talent/admin/offer-templates/placeholders' => 'placeholders',
            'GET /api/talent/admin/offer-templates/12' => 'show',
            'POST /api/talent/admin/offer-templates/preview' => 'preview',
            'POST /api/talent/admin/offer-templates' => 'store',
            'PUT /api/talent/admin/offer-templates/12' => 'update',
            'POST /api/talent/admin/offer-templates/12/archive' => 'archive',
            'POST /api/talent/admin/offer-templates/12/restore' => 'restore',
        ];

        foreach ($expected as $call => $method) {
            [$verb, $uri] = explode(' ', $call);
            $route = $this->app['router']->getRoutes()->match(Request::create($uri, $verb));

            $this->assertSame(\App\Http\Controllers\Api\Talent\OfferTemplateController::class . '@' . $method, $route->getActionName(), $call);
        }
    }

    public function test_reads_are_in_the_read_tier_and_writes_in_the_record_owner_tier(): void
    {
        foreach (self::READS as [$verb, $uri]) {
            $middleware = $this->app['router']->getRoutes()->match(Request::create($uri, $verb))->gatherMiddleware();

            $this->assertContains('subject:hr_elevated', $middleware, $uri);
            $this->assertNotContains('subject:record_owners', $middleware, $uri);
        }

        foreach (self::WRITES as [$verb, $uri]) {
            $middleware = $this->app['router']->getRoutes()->match(Request::create($uri, $verb))->gatherMiddleware();

            $this->assertContains('subject:record_owners', $middleware, $verb . ' ' . $uri);
            $this->assertNotContains('subject:hr_elevated', $middleware, $verb . ' ' . $uri);
        }
    }

    public function test_the_tiers_keep_the_employee_the_recruiter_and_the_manager_out_and_the_auditor_read_only(): void
    {
        foreach (['employee', 'recruiter', 'reporting_manager'] as $roleKey) {
            $this->assertNotContains($roleKey, SubjectAuthority::HR_ELEVATED, $roleKey);
            $this->assertNotContains($roleKey, SubjectAuthority::RECORD_OWNERS, $roleKey);
        }

        foreach (['auditor', 'executive'] as $roleKey) {
            $this->assertContains($roleKey, SubjectAuthority::HR_ELEVATED, $roleKey . ' may read');
            $this->assertNotContains($roleKey, SubjectAuthority::RECORD_OWNERS, $roleKey . ' may not write');
        }

        foreach (['administrator', 'hr_manager', 'hr_executive'] as $roleKey) {
            $this->assertContains($roleKey, SubjectAuthority::RECORD_OWNERS, $roleKey);
        }
    }

    /**
     * The real request through the real middleware, with a real token, for each role: a status code per route.
     *
     * @return array<string, array{0: int, 1: bool, 2: bool}> profile id, may it read, may it write
     */
    public static function roles(): array
    {
        return [
            'an Employee'      => [17, false, false],
            'a Recruiter'      => [22, false, false],
            'an Auditor'       => [21, true, false],
            'an HR Manager'    => [19, true, true],
            'an Administrator' => [20, true, true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('roles')]
    public function test_the_real_middleware_answers_each_role_for_every_route(int $profile, bool $mayRead, bool $mayWrite): void
    {
        $person = $this->otPerson('Role' . $profile, $profile);
        $template = $this->otTemplate(['title' => 'Existing']);
        $token = $this->otToken($person);

        foreach (self::READS as [$verb, $uri]) {
            $uri = str_replace('/12', '/' . $template, $uri);
            $response = $this->withHeader('Authorization', 'Bearer ' . $token)->json($verb, $uri);

            $this->assertSame($mayRead ? 200 : 403, $response->getStatusCode(), $verb . ' ' . $uri . ' ' . $response->getContent());
            if (!$mayRead) {
                $this->assertSame(0, $response->json('status'));
            }
        }

        $payload = ['title' => 'Written by ' . $profile, 'body' => 'Dear {candidate_name}'];
        foreach (self::WRITES as [$verb, $uri]) {
            $uri = str_replace('/12', '/' . $template, $uri);
            $response = $this->withHeader('Authorization', 'Bearer ' . $token)->json($verb, $uri, $verb === 'PUT' ? ['body' => 'Changed {position}'] : $payload);

            $mayWrite
                ? $this->assertContains($response->getStatusCode(), [200, 201], $verb . ' ' . $uri . ' ' . $response->getContent())
                : $this->assertSame(403, $response->getStatusCode(), $verb . ' ' . $uri . ' ' . $response->getContent());
        }

        if (!$mayWrite) {
            // refused means refused: nothing was written, archived or renamed
            $this->assertSame(1, DB::table('talent_offer_templates')->count());
            $this->assertSame(['Existing', 1], [DB::table('talent_offer_templates')->value('title'), (int) DB::table('talent_offer_templates')->value('status')]);
        }
    }

    public function test_no_token_is_a_401_on_all_eight(): void
    {
        foreach ([...self::READS, ...self::WRITES] as [$verb, $uri]) {
            $response = $this->json($verb, $uri);

            $this->assertSame(401, $response->getStatusCode(), $verb . ' ' . $uri);
        }
    }
}
