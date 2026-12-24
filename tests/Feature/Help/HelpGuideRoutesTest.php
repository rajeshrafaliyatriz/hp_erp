<?php

namespace Tests\Feature\Help;

use App\Support\MenuRightsEnforcement;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The routes of Help Guide / Support and the places they touch the rest of the platform.
 *
 * EXPECTED, written before the assertions (the gate of each route is `platformright:/platform-services/help-guide,<right>`):
 *
 *   GET    api/platform/help-guides                  view      the list and the search
 *   GET    api/platform/help-guides/{entry}          view
 *   GET    api/platform/help-guides/{entry}/file     view      the PDF
 *   POST   api/platform/help-guides/events           view      a reader's open / useful / search that found nothing
 *   GET    api/platform/help-guides/insights         edit      an author's reading
 *   POST   api/platform/help-guides/entries          add
 *   PUT    api/platform/help-guides/entries/{entry}  edit
 *   DELETE api/platform/help-guides/entries/{entry}  delete
 *   eight routes and no more; each behind the token, the throttle and the scope; none takes a document id (the only parameter is `entry`).
 *
 *   The D1 enforcement rules (config/menu_rights_enforcement.php) judge writes whose route has no gate of its own and name `/module/...` rows only; these write routes carry their own
 *   gate, so NO rule may judge them (a second judge would be a second, unrelated opinion), and the rules file stays as it was.
 *
 *   The launcher's question (`/user/ajax_platform_services_rights_g2g`) answers `help_guide`: true for a role that holds VIEW on the Help row, false for one that holds anything else on it
 *   or nothing; the key is always there.
 */
class HelpGuideRoutesTest extends TestCase
{
    use BuildsHelpGuideWorld;

    private const EXPECTED = [
        'GET api/platform/help-guides' => 'view',
        'GET api/platform/help-guides/{entry}' => 'view',
        'GET api/platform/help-guides/{entry}/file' => 'view',
        'POST api/platform/help-guides/events' => 'view',
        'GET api/platform/help-guides/insights' => 'edit',
        'POST api/platform/help-guides/entries' => 'add',
        'PUT api/platform/help-guides/entries/{entry}' => 'edit',
        'DELETE api/platform/help-guides/entries/{entry}' => 'delete',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildHelpGuideWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownHelpGuideWorld();
        parent::tearDown();
    }

    /** @return array<string, LaravelRoute> "METHOD uri" => the route */
    private function helpRoutes(): array
    {
        $found = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/platform/help-guides')) {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $found["{$method} {$route->uri()}"] = $route;
            }
        }

        return $found;
    }

    public function test_there_are_exactly_these_routes_each_with_its_own_per_verb_gate_and_the_whole_stack(): void
    {
        $routes = $this->helpRoutes();
        $this->assertEqualsCanonicalizing(array_keys(self::EXPECTED), array_keys($routes));

        foreach ($routes as $name => $route) {
            $middleware = $route->gatherMiddleware();
            $this->assertContains('platformright:/platform-services/help-guide,' . self::EXPECTED[$name], $middleware, "{$name}: its gate");
            $this->assertSame(1, count(array_filter($middleware, fn ($m) => is_string($m) && str_starts_with($m, 'platformright:'))), "{$name}: one gate, not two");

            foreach ([\App\Http\Middleware\AiAuth::class, \App\Http\Middleware\AiRateLimit::class . ':platform', \App\Http\Middleware\AiContextHydrator::class] as $required) {
                $this->assertContains($required, $middleware, "{$name}: {$required}");
            }
            $this->assertSame([], array_diff($route->parameterNames(), ['entry']), "{$name}: no parameter but the placement's own id");
            $this->assertStringNotContainsString('document', $route->uri(), "{$name}: nothing names a document");
        }
    }

    public function test_no_document_id_reaches_a_help_endpoint(): void
    {
        $as = $this->person(self::ORG_A, 'administrator', ['view', 'add', 'edit', 'delete']);

        foreach (['/documents/1', '/documents/1/file', '/file/1', '/1/document'] as $path) {
            foreach (['GET', 'DELETE'] as $method) {
                $this->help($method, $path, $as)->assertNotFound();
            }
        }
    }

    public function test_the_help_write_routes_are_not_judged_by_the_d1_enforcement_rules(): void
    {
        $judged = [];

        foreach ($this->helpRoutes() as $name => $route) {
            [$method] = explode(' ', $name);
            if (! in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                continue;
            }
            $request = Request::create('/' . preg_replace('/\{[^}]+\}/', '1', $route->uri()), $method);

            foreach (MenuRightsEnforcement::rules() as $rule => $config) {
                if (MenuRightsEnforcement::matchesAny($request, (array) ($config['paths'] ?? [])) && ! MenuRightsEnforcement::matchesAny($request, (array) ($config['except'] ?? []))) {
                    $judged[] = "{$name} by {$rule}";
                }
            }
        }

        $this->assertSame([], $judged);
        $this->assertSame([], array_filter(array_keys(MenuRightsEnforcement::rules()), fn ($rule) => str_contains((string) $rule, 'help')), 'no rule of the D1 file is about Help');
    }

    public function test_the_launcher_is_told_whether_the_person_holds_the_help_screen(): void
    {
        $answer = fn (array $as) => $this->withHeaders($as['h'])->getJson('/user/ajax_platform_services_rights_g2g')->assertOk()->json('data');

        $viewer = $this->person(self::ORG_A, 'employee', ['view']);
        $writer = $this->person(self::ORG_A, 'employee', ['add', 'edit', 'delete']);   // everything but view
        $nobody = $this->person(self::ORG_A, 'employee', []);
        $moduleOnly = $this->person(self::ORG_A, 'employee', [], [self::PAYROLL]);

        $this->assertTrue($answer($viewer)['help_guide']);
        $this->assertFalse($answer($writer)['help_guide'], 'the tile leads to a screen that needs VIEW');
        $this->assertFalse($answer($nobody)['help_guide']);
        $this->assertFalse($answer($moduleOnly)['help_guide'], 'a right on another screen is not this one');

        foreach ([$viewer, $writer, $nobody] as $as) {
            $this->assertArrayHasKey('help_guide', $answer($as), 'the key is always in the answer, true or false');
            $this->assertArrayHasKey('document_library', $answer($as), 'and the neighbouring answers are still there');
            $this->assertArrayHasKey('modules', $answer($as));
        }
    }
}
