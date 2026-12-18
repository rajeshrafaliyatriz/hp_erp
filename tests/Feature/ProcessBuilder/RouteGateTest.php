<?php

namespace Tests\Feature\ProcessBuilder;

use App\Domain\Process\Authority\ProcessScopeAuthority;
use App\Http\Middleware\AiAuth;
use App\Http\Middleware\AiContextHydrator;
use App\Http\Middleware\AiRateLimit;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsProcessApiWorld;
use Tests\TestCase;

/**
 * The first door of every Process builder route, route by route (B4 and B5, CONTRACT.md sections 5 and 6).
 *
 * The routes carry ONE right per verb, and the controller asks the right of the process's own place again (ApiAuthorityTest), so the answers of the API do not change if a
 * route's gate is weakened: the second check hides the first. That is why this test reads the route table itself, the way AutomationRouteGateTest does. A route that quietly
 * falls back to `view` is a defence removed, and nothing else would say so. It then walks every kind of person across every verb, because "view-only never writes" has to hold
 * for each of the three rows that open the gate.
 */
class RouteGateTest extends TestCase
{
    use BuildsProcessApiWorld;

    private const GATE = 'platformright:/platform-services/add-process|/platform-services/workflow?module={module}|/module/organizational-management/organization-setup/department-management,';

    /** The sentence the gate itself answers with: how a refusal of the FIRST door is told from one of the second. */
    private const GATE_REFUSAL = 'Your role does not have access to this screen.';

    /** "METHOD uri" (below the prefix) => the verb of its gate, or 'token' for a route that has none. */
    private const ROUTES = [
        'GET catalog' => 'view',
        'GET processes' => 'view',
        'GET processes/{id}' => 'view',
        'POST processes/{id}/validate' => 'view',
        'GET processes/{id}/versions' => 'view',
        'GET groups' => 'view',
        'POST processes' => 'add',
        'POST import-preview' => 'add',
        'POST processes/{id}/duplicate' => 'add',
        'POST groups' => 'add',
        'PUT processes/{id}' => 'edit',
        'PUT processes/{id}/graph' => 'edit',
        'POST processes/{id}/publish' => 'edit',
        'POST processes/{id}/versions/{version}/restore' => 'edit',
        'PUT groups/{id}' => 'edit',
        'DELETE processes/{id}' => 'delete',
        'DELETE groups/{id}' => 'delete',
        'GET startable' => 'token',
        'GET runs' => 'token',
        'GET runs/{id}' => 'token',
        'GET queue' => 'token',
        'POST processes/{id}/runs' => 'token',
        'POST runs/{id}/steps/{node}/complete' => 'token',
        'POST runs/{id}/steps/{node}/claim' => 'token',
        'POST runs/{id}/steps/{node}/skip' => 'token',
        'POST runs/{id}/steps/{node}/reassign' => 'token',
        'POST runs/{id}/cancel' => 'token',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProcessApiWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownProcessApiWorld();
        parent::tearDown();
    }

    /** @return array<string, \Illuminate\Routing\Route> */
    private function routes(): array
    {
        $found = [];
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/platform/process-builder')) {
                continue;
            }
            foreach ($route->methods() as $method) {
                if ($method !== 'HEAD') {
                    $found[$method . ' ' . substr($route->uri(), strlen('api/platform/process-builder/'))] = $route;
                }
            }
        }
        ksort($found);

        return $found;
    }

    private function gateOf(\Illuminate\Routing\Route $route): ?string
    {
        return collect($route->gatherMiddleware())->first(fn ($m) => is_string($m) && str_starts_with($m, 'platformright:'));
    }

    // ─── the route table ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_route_of_the_contract_exists_and_none_more(): void
    {
        $expected = array_keys(self::ROUTES);
        sort($expected);

        $this->assertSame($expected, array_keys($this->routes()), 'a route nobody listed is a route nobody gated');
        $this->assertCount(27, $this->routes());
    }

    public function test_every_route_asks_for_the_right_of_its_own_verb_and_a_token_route_asks_for_none(): void
    {
        foreach ($this->routes() as $name => $route) {
            $gate = $this->gateOf($route);
            $expected = self::ROUTES[$name];

            if ($expected === 'token') {
                $this->assertNull($gate, "{$name} is for the people who do the work: no menu right gates it");

                continue;
            }
            $this->assertSame(self::GATE . $expected, $gate, "{$name}: one verb, and the contract's three alternatives");
        }
    }

    public function test_the_gate_string_is_the_one_the_contract_gives_and_the_one_the_authority_builds(): void
    {
        $this->assertSame(self::GATE . 'view', ProcessScopeAuthority::gate('view'));
        foreach (['view', 'add', 'edit', 'delete'] as $verb) {
            $this->assertSame(self::GATE . $verb, ProcessScopeAuthority::gate($verb));
        }
    }

    public function test_every_route_sits_behind_the_token_the_rate_limit_and_the_scope_of_the_platform_services_stack(): void
    {
        foreach ($this->routes() as $name => $route) {
            $middleware = $route->gatherMiddleware();

            $this->assertContains(AiAuth::class, $middleware, $name);
            $this->assertContains(AiRateLimit::class . ':platform', $middleware, "{$name}: the Platform Services bucket, not the AI console's");
            $this->assertContains(AiContextHydrator::class, $middleware, $name);
        }
    }

    public function test_no_route_is_open_to_somebody_with_no_token(): void
    {
        foreach (array_keys(self::ROUTES) as $name) {
            [$method, $uri] = explode(' ', $name, 2);
            $path = str_replace(['{id}', '{version}', '{node}'], ['1', '1', 'n-a'], $uri);

            $response = $this->json($method, self::BASE . '/' . $path);

            $this->assertSame(401, $response->status(), "{$name} without a token");
        }
    }

    // ─── the people ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Who is asked, and which verbs get through the FIRST door.
     *
     * @return array<string, array{0: array<string, mixed>, 1: list<string>}>
     */
    private function people(): array
    {
        return [
            'an administrator' => [$this->makeAdmin(), ['view', 'add', 'edit', 'delete']],
            'the holder of the Process builder row' => [$this->makePerson('A', 'employee', [self::ADD_PROCESS => self::ALL]), ['view', 'add', 'edit', 'delete']],
            'the holder of a module row' => [$this->makePerson('B', 'employee', [self::HRMS => self::ALL]), ['view', 'add', 'edit', 'delete']],
            'the holder of the Department Management row' => [$this->makePerson('C', 'employee', [self::DEPARTMENT_MANAGEMENT => self::ALL]), ['view', 'add', 'edit', 'delete']],
            'view only, on the Process builder row' => [$this->makePerson('D', 'employee', [self::ADD_PROCESS => ['view']]), ['view']],
            'view only, on a module row' => [$this->makePerson('E', 'employee', [self::LMS => ['view']]), ['view']],
            'view only, on the Department Management row' => [$this->makePerson('F', 'employee', [self::DEPARTMENT_MANAGEMENT => ['view']]), ['view']],
            'add only' => [$this->makePerson('G', 'employee', [self::ADD_PROCESS => ['add']]), ['add']],
            'edit only' => [$this->makePerson('H', 'employee', [self::ADD_PROCESS => ['edit']]), ['edit']],
            'delete only' => [$this->makePerson('I', 'employee', [self::ADD_PROCESS => ['delete']]), ['delete']],
            'the holder of nothing' => [$this->makePerson('J', 'employee'), []],
        ];
    }

    /** One call per verb, each to a route that exists whatever the world holds, so that anything but the gate's own refusal means "let through". */
    private function probe(string $verb, array $as): \Illuminate\Testing\TestResponse
    {
        return match ($verb) {
            'view' => $this->callApi('GET', '/processes', $as),
            'add' => $this->callApi('POST', '/groups', $as, ['label' => 'Probe ' . uniqid()]),
            'edit' => $this->callApi('PUT', '/groups/999999', $as, ['label' => 'x']),
            'delete' => $this->callApi('DELETE', '/groups/999999', $as),
        };
    }

    private function gateRefused(\Illuminate\Testing\TestResponse $response): bool
    {
        return $response->status() === 403 && $response->json('message') === self::GATE_REFUSAL;
    }

    public function test_each_kind_of_person_gets_through_the_first_door_for_exactly_the_verbs_they_hold(): void
    {
        foreach ($this->people() as $who => [$as, $holds]) {
            foreach (['view', 'add', 'edit', 'delete'] as $verb) {
                $response = $this->probe($verb, $as);
                $through = ! $this->gateRefused($response);

                $this->assertSame(in_array($verb, $holds, true), $through, "{$who}, {$verb}: " . ($through ? 'let through' : 'refused') . ' (status ' . $response->status() . ')');
            }
        }
    }

    public function test_view_only_never_writes_on_any_row_that_opens_the_gate(): void
    {
        $viewers = [
            $this->makePerson('V1', 'employee', [self::ADD_PROCESS => ['view']]),
            $this->makePerson('V2', 'employee', [self::HRMS => ['view']]),
            $this->makePerson('V3', 'employee', [self::DEPARTMENT_MANAGEMENT => ['view']]),
        ];
        $writes = array_keys(array_filter(self::ROUTES, fn ($verb) => in_array($verb, ['add', 'edit', 'delete'], true)));

        foreach ($viewers as $i => $viewer) {
            foreach ($writes as $name) {
                [$method, $uri] = explode(' ', $name, 2);
                $path = str_replace(['{id}', '{version}', '{node}'], ['1', '1', 'n-a'], $uri);

                $response = $this->callApi($method, '/' . $path, $viewer, ['label' => 'x', 'name' => 'x', 'source_text' => '1. x', 'scope_type' => 'organization']);

                $this->assertTrue($this->gateRefused($response), "viewer {$i} must be refused at the gate on {$name}, not by what the controller finds (status " . $response->status() . ')');
            }
        }
    }

    public function test_the_gate_reads_the_module_named_in_the_request_when_it_is_one_of_the_seven_keys(): void
    {
        $hr = $this->makePerson('Hari', 'employee', [self::HRMS => ['view']]);
        $builder = $this->makePerson('Bea', 'employee', [self::ADD_PROCESS => ['view']]);

        $this->assertTrue($this->gateRefused($this->callApi('GET', '/processes?module=crm', $hr)), 'the CRM tab is for the CRM row');
        $this->assertFalse($this->gateRefused($this->callApi('GET', '/processes?module=hrms', $hr)));
        $this->assertFalse($this->gateRefused($this->callApi('GET', '/processes?module=crm', $builder)), 'the Process builder row covers every module');
        $this->assertFalse($this->gateRefused($this->callApi('GET', '/processes', $hr)), 'with no module: any one of the seven rows will do');
    }

    public function test_an_account_with_no_organisation_is_refused_by_the_scope_before_the_gate_is_even_asked(): void
    {
        $orphan = $this->makePerson('Orla', 'employee', [self::ADD_PROCESS => self::ALL]);
        DB::table('tbluser')->where('id', $orphan['id'])->update(['sub_institute_id' => null]);

        $this->callApi('GET', '/processes', $orphan)->assertStatus(422)->assertJsonPath('message', 'The request scope could not be resolved.');   // AiContextHydrator, ahead of the gate
    }
}
