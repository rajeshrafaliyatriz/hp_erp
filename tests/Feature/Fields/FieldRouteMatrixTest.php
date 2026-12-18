<?php

namespace Tests\Feature\Fields;

use App\Http\Middleware\AiAuth;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The Field settings API as a MATRIX, generated from the real route list, so a route that is added later cannot be added without somebody deciding who may call it (plan Part 7, item 4).
 *
 * Three things are pinned:
 *
 *   1. THE INVENTORY. Every route under `api/platform/field-settings`, with the verb of the right it is gated by (definition routes) or the fact that it has none (answer routes, whose record
 *      policy decides). A new route, a removed route or a changed gate fails this test until the table below is changed ON PURPOSE.
 *   2. THE CELLS. Every route called by an anonymous caller (401), by a signed-in person with no right to Field settings (403 on the editor's routes), and, for every route that names a field or
 *      a record, by an administrator of ANOTHER organisation (a refusal that reveals nothing, and the row unchanged afterwards).
 *   3. THE ROW. After every cell, the field and answer tables are exactly what they were: a refusal changed nothing.
 */
class FieldRouteMatrixTest extends TestCase
{
    use BuildsFieldsWorld;

    /** `METHOD uri` => the verb of the right that gates it, or null for an answer route (no Platform Services right: the record's own policy decides). */
    private const INVENTORY = [
        'GET api/platform/field-settings/catalogue' => 'view',
        'GET api/platform/field-settings/forms/{entity}' => 'view',
        'GET api/platform/field-settings/fields/{id}/impact' => 'view',
        'POST api/platform/field-settings/fields' => 'add',
        'PUT api/platform/field-settings/fields/{id}' => 'edit',
        'POST api/platform/field-settings/fields/{id}/hide' => 'edit',
        'POST api/platform/field-settings/fields/{id}/show' => 'edit',
        'POST api/platform/field-settings/fields/{id}/move' => 'edit',
        'POST api/platform/field-settings/fields/{id}/offer' => 'edit',
        'POST api/platform/field-settings/fields/{id}/withdraw' => 'edit',
        'POST api/platform/field-settings/fields/{id}/org-state' => 'edit',
        'GET api/platform/field-settings/resolve/{entity}/{surface}' => null,
        'GET api/platform/field-settings/values/{entity}' => null,
        'GET api/platform/field-settings/values/{entity}/{id}' => null,
        'POST api/platform/field-settings/values/{entity}/{id}' => null,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildFieldsWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownFieldsWorld();
        parent::tearDown();
    }

    /** @return array<string, LaravelRoute> `METHOD uri` => route, for every route of the API (HEAD left out) */
    private function routes(): array
    {
        $found = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/platform/field-settings')) {
                continue;
            }

            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $found["{$method} {$route->uri()}"] = $route;
            }
        }

        return $found;
    }

    private function gateOf(LaravelRoute $route): ?string
    {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'platformright:')) {
                $this->assertMatchesRegularExpression('/,(view|add|edit|delete)$/', $middleware, 'the gate names a verb: ' . $middleware);

                return substr($middleware, strrpos($middleware, ',') + 1);
            }
        }

        return null;
    }

    /** The address of a route with its placeholders filled in. @param array{entity?: string, id?: int, surface?: string} $with */
    private function address(string $uri, array $with = []): string
    {
        return '/' . str_replace(['{entity}', '{id}', '{surface}'], [$with['entity'] ?? 'tbluser', (string) ($with['id'] ?? 1), $with['surface'] ?? 'list'], $uri);
    }

    /** A checksum of the two tables a refusal must never touch. */
    private function tablesState(): string
    {
        return md5(json_encode([
            DB::table('tblcustom_fields')->orderBy('id')->get()->all(),
            DB::table('tblfields_data')->orderBy('id')->get()->all(),
            DB::table('g2g_field_meta')->orderBy('id')->get()->all(),
            DB::table('g2g_field_org_state')->orderBy('id')->get()->all(),
            DB::table('g2g_custom_field_values')->orderBy('id')->get()->all(),
        ]));
    }

    public function test_the_inventory_of_routes_is_exactly_the_one_decided_here_and_every_route_needs_a_signed_in_person(): void
    {
        $routes = $this->routes();
        $this->assertSame(array_keys(self::INVENTORY), array_keys($routes), 'a route was added, removed or renamed: decide who may call it, then change the table above');

        foreach ($routes as $key => $route) {
            $this->assertContains(AiAuth::class, $route->gatherMiddleware(), "{$key} must be behind the token check");
            $this->assertSame(self::INVENTORY[$key], $this->gateOf($route), "{$key}: the right that gates it changed");
        }

        // Every write is gated by a verb on the Field settings rows (definitions) or answered by the record policy (answers): nothing else writes.
        foreach ($routes as $key => $route) {
            if (in_array(explode(' ', $key)[0], ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                $this->assertTrue(str_contains($key, '/values/') || $this->gateOf($route) !== null, "{$key} writes and has no right on it");
            }
        }
    }

    public function test_an_anonymous_caller_is_refused_everywhere_and_nothing_changes(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin);
        $employee = $this->employee(self::A);
        $before = $this->tablesState();
        $this->flushHeaders();   // the calls above sent the administrator's token, and a test request keeps the headers it was last given: this caller is nobody

        foreach (array_keys($this->routes()) as $key) {
            [$method, $uri] = explode(' ', $key, 2);
            $response = $this->json($method, $this->address($uri, ['id' => $field]), ['label' => 'x', 'entity' => 'tbluser', 'type' => 'text', 'values' => [(string) $field => 'x'], 'direction' => 'up', 'enabled' => true]);
            $this->assertSame(401, $response->getStatusCode(), "{$key} answered {$response->getStatusCode()} to nobody");
        }

        $this->assertSame($before, $this->tablesState());
        $this->assertNotNull($employee);
    }

    public function test_a_person_with_no_right_to_field_settings_is_refused_the_editor_routes_and_nothing_changes(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $field = $this->makeField($admin);
        $nobody = $this->person('employee', [], self::A);
        $before = $this->tablesState();

        foreach ($this->routes() as $key => $route) {
            if ($this->gateOf($route) === null) {
                continue;   // an answer route: the record's own policy decides (FieldValuesApiTest)
            }

            [$method, $uri] = explode(' ', $key, 2);
            $response = $this->withHeaders($nobody['h'])->json($method, $this->address($uri, ['id' => $field]), ['label' => 'x', 'entity' => 'tbluser', 'type' => 'text', 'direction' => 'up', 'enabled' => false]);
            $this->assertSame(403, $response->getStatusCode(), "{$key} answered {$response->getStatusCode()} to a person with no right");
        }

        $this->assertSame($before, $this->tablesState(), 'a refusal changed nothing');
    }

    public function test_an_administrator_of_another_organisation_can_neither_see_nor_change_a_field_or_an_answer_that_is_not_theirs(): void
    {
        $adminA = $this->fieldsAdmin(self::A);
        $adminB = $this->fieldsAdmin(self::B);
        $field = $this->makeField($adminA);
        $employee = $this->employee(self::A);
        $this->fapi('POST', "/values/tbluser/{$employee}", $adminA, ['values' => [(string) $field => '+91 98200 11111']])->assertOk();
        $before = $this->tablesState();

        foreach ($this->routes() as $key => $route) {
            if (! str_contains($route->uri(), '{id}')) {
                continue;
            }

            [$method, $uri] = explode(' ', $key, 2);
            $isRecord = str_contains($uri, '/values/');
            $target = $isRecord ? $employee : $field;
            $response = $this->withHeaders($adminB['h'])->json($method, $this->address($uri, ['id' => $target]), ['label' => 'Mine now', 'direction' => 'up', 'enabled' => true, 'values' => [(string) $field => 'taken']]);

            // Not found (it does not exist for them) or not allowed (offering and withdrawing are a platform owner's): never 200, never a 422 that confirms the id exists, never A's data.
            $this->assertContains($response->getStatusCode(), [403, 404], "{$key} answered {$response->getStatusCode()} to another organisation: " . substr($response->getContent(), 0, 160));
            $this->assertStringNotContainsString('98200', (string) $response->getContent(), "{$key} leaked an answer");
            $this->assertStringNotContainsString('Emergency contact number', (string) $response->getContent(), "{$key} leaked a field of another organisation");
        }

        $this->assertSame($before, $this->tablesState(), 'nothing of A changed');
    }

    public function test_a_hidden_field_takes_no_answer_and_offers_no_form_and_a_removed_record_answers_nothing(): void
    {
        $admin = $this->fieldsAdmin(self::A);
        $hr = $this->person('hr_manager', [], self::A);
        $field = $this->makeField($admin);
        $employee = $this->employee(self::A);
        $gone = $this->employee(self::A, ['deleted_at' => now()]);
        $this->fapi('POST', "/fields/{$field}/hide", $admin)->assertOk();
        $before = $this->tablesState();

        $this->assertSame([], $this->fapi('GET', '/resolve/tbluser/edit', $hr)->assertOk()->json('data.fields'), 'a hidden field is on no form');
        $saved = $this->fapi('POST', "/values/tbluser/{$employee}", $hr, ['values' => [(string) $field => '+91 98200 11111']]);
        $this->assertSame(422, $saved->getStatusCode(), 'the only answer was for a field that is not on the form: refused, never "saved"');
        $this->assertSame(0, DB::table('g2g_custom_field_values')->count());
        $this->fapi('GET', "/values/tbluser/{$gone}", $hr)->assertStatus(404);
        $this->fapi('POST', "/values/tbluser/{$gone}", $hr, ['values' => [(string) $field => 'x']])->assertStatus(404);

        $this->assertSame($before, $this->tablesState());
    }
}
