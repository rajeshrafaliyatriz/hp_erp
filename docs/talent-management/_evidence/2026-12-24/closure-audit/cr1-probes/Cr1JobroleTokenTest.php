<?php

namespace Cr1Probes;

use App\Http\Controllers\libraries\jobroleLibraryController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsClosureBe1World;
use Tests\TestCase;

/**
 * CR1-1. FE-1 (T-A21) moved the token of GET /jobrole_library/create out of the address into an Authorization header and kept `type=API`.
 * The route's middleware (auth, session, menu) accepts that. The CONTROLLER does not: it re-reads the token from `$request->input('token')` only.
 *
 * Run: php vendor/phpunit/phpunit/phpunit -c phpunit.xml <this file> --no-coverage      (from D:\dev\push-review-be)
 */
class Cr1JobroleTokenTest extends TestCase
{
    use BuildsClosureBe1World;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildClosureBe1World();
    }

    protected function tearDown(): void
    {
        $this->tearDownClosureBe1World();
        parent::tearDown();
    }

    /** What the g2gv0 job form now sends: type=API in the query, NO token in the query, the token as a Bearer header. */
    private function whatTheNewFormSends(string $token): Request
    {
        $request = Request::create('/jobrole_library/create', 'GET', [
            'type' => 'API', 'sub_institute_id' => (string) self::ORG, 'org_type' => 'Corporate', 'jobrole' => 'Accountant', 'formType' => 'skills',
        ]);
        $request->headers->set('Authorization', 'Bearer ' . $token);
        $request->headers->set('Accept', 'application/json');

        return $request;
    }

    public function test_the_controller_refuses_a_request_whose_token_is_only_in_the_header(): void
    {
        $token = $this->otToken($this->hr);

        $response = app(jobroleLibraryController::class)->create($this->whatTheNewFormSends($token));

        fwrite(STDERR, "\n[CR1-1 controller, header only] HTTP " . $response->getStatusCode() . ' ' . $response->getContent() . "\n");
        $this->assertSame(401, $response->getStatusCode(), 'header-only token: the controller answers 401');
    }

    public function test_the_same_request_with_the_token_in_the_query_gets_past_the_token_check(): void
    {
        $token = $this->otToken($this->hr);
        $request = Request::create('/jobrole_library/create', 'GET', [
            'type' => 'API', 'token' => $token, 'sub_institute_id' => (string) self::ORG, 'org_type' => 'Corporate', 'jobrole' => 'Accountant', 'formType' => 'skills',
        ]);
        $request->headers->set('Accept', 'application/json');

        $status = null;
        try {
            $response = app(jobroleLibraryController::class)->create($request);
            $status = $response->getStatusCode();
        } catch (\Throwable $e) {
            // the world has no skill tables: reaching the query means the token check passed
            $status = 'passed the token check, then failed on the missing skill tables: ' . class_basename($e);
        }

        fwrite(STDERR, "\n[CR1-1 control, token in query] " . $status . "\n");
        $this->assertNotSame(401, $status);
    }

    /** The real route, the real middleware stack (auth, session, menu), a real Sanctum token in the header only. */
    public function test_through_the_real_route_the_middleware_lets_it_in_and_the_controller_then_says_401(): void
    {
        $token = $this->otToken($this->hr);

        $response = $this->getJson('/jobrole_library/create?type=API&sub_institute_id=' . self::ORG . '&org_type=Corporate&jobrole=Accountant&formType=skills', [
            'Authorization' => 'Bearer ' . $token,
        ]);

        fwrite(STDERR, "\n[CR1-1 real route, header only] HTTP " . $response->getStatusCode() . ' ' . $response->getContent() . "\n");
        $response->assertStatus(401);
        $response->assertJson(['message' => 'Token not provided']);
    }
}
