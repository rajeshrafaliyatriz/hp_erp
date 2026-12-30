<?php

namespace Tests\Feature;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

/**
 * DOORS ONLY CLOSE (S1, 30 Dec 2026).
 *
 * The audit named six routes that were open to anyone; the framework's own route table (`php artisan route:list --json`) showed more. This test reads that same table and lists every route whose
 * middleware holds NO login or role gate (not `api.token`, not `auth`, not `profile:`, `subject:`, `menuright`, `platformright`, `anyaccess`, `capgate`, `hrit.role`, `task.permission`,
 * `group.admin`, `platform.owner`, the Ai / portal / intelligence gates). The list is frozen in tests/Fixtures/open_routes.txt, names only.
 *
 *   - A NEW route with no gate fails here: put a gate on it, or add it to the file in the same pull request, so opening a door is a visible, reviewed decision.
 *   - A route that was locked (or removed) and is still on the file fails too: the file must tell the truth, so a door that is later re-opened cannot hide behind an old line.
 *
 * "No gate marker" is only the FIRST test of a door: many of these routes check the caller inside their controller (`resolveApiIdentity`). It is deliberately the cheap, mechanical test: a
 * route that has neither is exactly what this file keeps from growing. To regenerate after a deliberate change:  OPEN_ROUTES_WRITE=1 php vendor/phpunit/phpunit/phpunit tests/Feature/OpenRoutesRatchetTest.php
 */
class OpenRoutesRatchetTest extends TestCase
{
    private const FIXTURE = 'tests/Fixtures/open_routes.txt';

    /** Any middleware name or class that is a login or role gate. */
    private const GATE = '/(api\.token|RequireApiToken|AiAuth|ai\.auth|authMiddleware|Authenticate|^auth($|:)|auth:sanctum|RequireProfile|^profile:|RequireSubjectAuthority|^subject:|'
        . 'RequireMenuRight|^menuright|RequirePlatformRight|^platformright|RequireAnyAccess|^anyaccess|RequireMatrixGate|^capgate|RequireHritRole|^hrit\.role|'
        . 'TaskPermissionMiddleware|^task\.permission|RequireGroupAdmin|^group\.admin|RequirePlatformOwner|^platform\.owner|PortalAuth|^portal\.auth|IntelligenceIdentity)/i';

    /** The six routes closed by S1 must keep their gate, named, even if the frozen list were ever regenerated carelessly. */
    private const MUST_BE_GATED = [
        'AICourseGeneration', 'AIassignTask', 'DeepSeekChat', 'gammaContent', 'gemini_chat', 'getSupervisor', 'ckeditor', 'ckeditor/create',
        'import-data', 'marks-import', 'custom_import_parse', 'import_parse', 'import_parse_fields', 'import_process',
    ];

    /**
     * Every route of the framework's own table, as `route:list --json` lists it (method, uri, the middleware the route carries). Read from the router directly and not through the
     * `route:list` command: that command reflects on every controller class, so a route whose controller another pull request has not added yet would stop this test for everybody.
     *
     * @return list<array{method: string, uri: string, middleware: list<string>}>
     */
    private function routeTable(): array
    {
        $rows = [];
        /** @var Route $route */
        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            try {
                $middleware = $route->gatherMiddleware();          // the route's own, its group's and its controller's
            } catch (\Throwable) {
                $middleware = $route->middleware();                // a controller that cannot be loaded: what the route declares
            }
            $rows[] = [
                'method' => implode('|', $route->methods()),
                'uri' => $route->uri(),
                'middleware' => array_map(static fn ($m): string => \is_string($m) ? $m : 'Closure', array_values((array) $middleware)),
            ];
        }
        $this->assertGreaterThan(1000, count($rows), 'the whole table was read');

        return $rows;
    }

    private function isGated(array $route): bool
    {
        foreach ((array) ($route['middleware'] ?? []) as $middleware) {
            if (preg_match(self::GATE, (string) $middleware) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> "METHOD uri" of every route with no gate, sorted */
    private function openRoutes(): array
    {
        $open = [];
        foreach ($this->routeTable() as $route) {
            if (! $this->isGated($route)) {
                $open[] = $route['method'] . ' ' . $route['uri'];
            }
        }
        $open = array_values(array_unique($open));
        sort($open, SORT_STRING);

        return $open;
    }

    public function test_the_list_of_routes_with_no_login_gate_only_ever_shrinks_and_tells_the_truth(): void
    {
        $open = $this->openRoutes();
        $path = base_path(self::FIXTURE);

        if (getenv('OPEN_ROUTES_WRITE') === '1') {
            file_put_contents($path, implode("\n", $open) . "\n");
            $this->markTestSkipped('tests/Fixtures/open_routes.txt was rewritten (' . count($open) . ' routes). Review the diff, then run the test again without OPEN_ROUTES_WRITE.');
        }

        $frozen = array_values(array_filter(array_map('trim', file($path) ?: []), static fn (string $line): bool => $line !== ''));

        $new = array_values(array_diff($open, $frozen));
        $this->assertSame([], $new, "These routes have NO login or role gate and are not on tests/Fixtures/open_routes.txt. Put `api.token` (or the right gate) on them, or, if the door is meant to be open, add the line in this pull request and say why:\n" . implode("\n", $new));

        $gone = array_values(array_diff($frozen, $open));
        $this->assertSame([], $gone, "These routes are on tests/Fixtures/open_routes.txt but are locked or gone now. Remove the lines (the list must only shrink and must tell the truth):\n" . implode("\n", $gone));
    }

    public function test_the_doors_closed_in_s1_carry_a_gate_by_name(): void
    {
        $byUri = [];
        foreach ($this->routeTable() as $route) {
            $byUri[$route['uri']][] = $route;
        }

        foreach (self::MUST_BE_GATED as $uri) {
            $this->assertArrayHasKey($uri, $byUri, $uri);
            foreach ($byUri[$uri] as $route) {
                $this->assertTrue($this->isGated($route), "{$route['method']} {$uri} must carry a login gate");
            }
        }
    }
}
