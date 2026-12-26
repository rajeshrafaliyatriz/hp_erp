<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\Feature\Performance\TeamScopeWorldTestCase;

/**
 * Talent > Administration keeps only the Hiring team and the offer letter Templates (25 Dec 2026; docs/talent-management/ADMINISTRATION-SLIMMED-2026-12-25.md). Its Workflows and Audit tabs
 * are gone because the same things are read centrally (Platform Services > Workflows and the Audit Log): `php artisan route:list --json` holds none of the three routes the tabs called and no
 * route of their controller, the controller file is deleted, and an administrator asking for the old addresses gets a plain 404. What the page still stands on is routed: the offer letter
 * templates, the hiring team, and the Talent Dashboard that the old routes sat beside.
 */
class TalentAdminWorkflowRoutesGoneTest extends TeamScopeWorldTestCase
{
    /** @return list<array{method: string, uri: string, action: string}> */
    private function routes(): array
    {
        $this->assertSame(0, Artisan::call('route:list', ['--json' => true]));
        $routes = json_decode(Artisan::output(), true);
        $this->assertIsArray($routes);
        $this->assertGreaterThan(500, count($routes), 'the whole route list, not an empty one');

        return array_map(fn (array $r) => ['method' => (string) $r['method'], 'uri' => (string) $r['uri'], 'action' => (string) $r['action']], $routes);
    }

    public function test_none_of_the_three_workflow_and_audit_routes_is_left(): void
    {
        $left = array_values(array_filter($this->routes(), fn (array $r) => preg_match('#^api/talent/admin/(workflows|audit-logs)(/|$)#', $r['uri']) === 1));

        $this->assertSame([], array_map(fn (array $r) => $r['method'] . ' ' . $r['uri'], $left));
    }

    public function test_no_route_points_at_the_removed_controller_and_its_file_is_gone(): void
    {
        $left = array_values(array_filter($this->routes(), fn (array $r) => str_contains($r['action'], 'AdminWorkflowController')));

        $this->assertSame([], array_map(fn (array $r) => $r['method'] . ' ' . $r['uri'], $left));
        // The file, not class_exists(): a Composer classmap built before the removal still lists the class and would turn the check into a warning.
        $this->assertFileDoesNotExist(app_path('Http/Controllers/Api/Talent/AdminWorkflowController.php'));
    }

    public function test_an_administrator_asking_for_the_old_addresses_gets_a_plain_not_found(): void
    {
        foreach (['/talent/admin/workflows', '/talent/admin/workflows/wf-12', '/talent/admin/workflows/12', '/talent/admin/audit-logs'] as $path) {
            $response = $this->api($this->adam, 'GET', $path);

            $this->assertSame(404, $response->getStatusCode(), $path . ' ' . $response->getContent());
        }
    }

    public function test_the_offer_templates_the_hiring_team_and_the_talent_dashboard_are_still_routed(): void
    {
        $present = array_map(fn (array $r) => $r['method'] . ' ' . $r['uri'], $this->routes());
        $has = fn (string $verb, string $uri) => count(array_filter($present, fn (string $line) => str_ends_with($line, ' ' . $uri) && in_array($verb, explode('|', explode(' ', $line)[0]), true))) > 0;

        foreach ([
            ['GET', 'api/talent/admin/offer-templates'],
            ['GET', 'api/talent/admin/offer-templates/placeholders'],
            ['GET', 'api/talent/admin/offer-templates/{id}'],
            ['POST', 'api/talent/admin/offer-templates/preview'],
            ['POST', 'api/talent/admin/offer-templates'],
            ['PUT', 'api/talent/admin/offer-templates/{id}'],
            ['POST', 'api/talent/admin/offer-templates/{id}/archive'],
            ['POST', 'api/talent/admin/offer-templates/{id}/restore'],
            ['GET', 'api/talent/hiring-team'],
            ['POST', 'api/talent/hiring-team'],
            ['PUT', 'api/talent/hiring-team/{id}'],
            ['DELETE', 'api/talent/hiring-team/{id}'],
            ['GET', 'api/talent/dashboard'],
            ['GET', 'api/talent/dashboard/filters'],
        ] as [$verb, $uri]) {
            $this->assertTrue($has($verb, $uri), "{$verb} {$uri} stays");
        }
    }
}
