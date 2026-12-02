<?php

namespace Tests\Feature;

use Tests\Support\BuildsGeoWorld;
use Tests\TestCase;

/**
 * GET /api/geo/zones | states | cities (routes/geo.php) on the tiny fixture catalogue. The token check itself is the platform's own middleware and is switched off here (it has its own tests);
 * the route map test below proves the three routes are registered behind it.
 */
class GeoApiTest extends TestCase
{
    use BuildsGeoWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGeoWorld();
        $this->withoutMiddleware();
    }

    public function test_the_three_routes_are_registered_behind_the_token_middleware(): void
    {
        $routes = [];
        foreach (app('router')->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/geo/')) {
                $routes[$route->uri()] = $route->gatherMiddleware();
            }
        }
        ksort($routes);

        $this->assertSame(['api/geo/cities', 'api/geo/states', 'api/geo/zones'], array_keys($routes));
        foreach ($routes as $uri => $middleware) {
            $this->assertContains('api.token', $middleware, "{$uri} asks for a token");
        }
    }

    public function test_zones_come_in_the_fixed_order(): void
    {
        $r = $this->getJson('/api/geo/zones')->assertOk()->json();

        $this->assertSame(1, $r['status']);
        $this->assertTrue($r['meta']['available']);
        $this->assertSame(['north', 'central', 'east', 'west', 'south', 'north_east'], array_column($r['data'], 'code'));
        $this->assertSame('North-East', $r['data'][5]['name']);
    }

    public function test_states_of_a_country_and_of_one_zone(): void
    {
        $all = $this->getJson('/api/geo/states?country=IN')->assertOk()->json('data');
        $this->assertCount(12, $all);
        $gj = collect($all)->firstWhere('code', 'GJ');
        $this->assertSame(['id' => $this->stateId('GJ'), 'code' => 'GJ', 'name' => 'Gujarat', 'kind' => 'state', 'zone' => 'west', 'zone_name' => 'West'], $gj);

        $west = $this->getJson('/api/geo/states?country=IN&zone=west')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['Gujarat', 'Maharashtra'], array_column($west, 'name'), 'only the west');

        $us = $this->getJson('/api/geo/states?country=US')->assertOk()->json('data');
        $this->assertSame([null], array_unique(array_column($us, 'zone')), 'zones are India only');

        $this->getJson('/api/geo/states?country=India')->assertStatus(422);
    }

    public function test_cities_of_a_state_are_searched_on_the_server_and_bounded(): void
    {
        $gj = $this->stateId('GJ');

        $r = $this->getJson("/api/geo/cities?state_id={$gj}")->assertOk()->json();
        $this->assertSame(['Ahmedabad', 'Surat', 'Vadodara'], array_column($r['data'], 'name'));
        $this->assertSame(3, $r['meta']['total']);
        $this->assertFalse($r['meta']['truncated']);
        $this->assertSame(1001, $r['data'][0]['source_id'], 'the data\'s own id travels with ours');

        $search = $this->getJson("/api/geo/cities?state_id={$gj}&q=sur")->assertOk()->json('data');
        $this->assertSame(['Surat'], array_column($search, 'name'));

        $limited = $this->getJson("/api/geo/cities?state_id={$gj}&limit=2")->assertOk()->json();
        $this->assertCount(2, $limited['data']);
        $this->assertTrue($limited['meta']['truncated']);

        $this->getJson('/api/geo/cities')->assertStatus(422);
        $this->getJson('/api/geo/cities?state_id=abc')->assertStatus(422);
    }

    public function test_without_the_tables_the_answers_are_empty_and_say_not_available(): void
    {
        foreach (['geo_aliases', 'geo_cities', 'geo_states', 'geo_zones'] as $t) {
            \Illuminate\Support\Facades\Schema::drop($t);
        }
        \App\Domain\Geo\GeoCatalog::flush();

        $r = $this->getJson('/api/geo/zones')->assertOk()->json();
        $this->assertSame([], $r['data']);
        $this->assertFalse($r['meta']['available']);
        $this->assertFalse($this->getJson('/api/geo/states')->json('meta.available'));
        $this->assertSame([], $this->getJson('/api/geo/cities?state_id=1')->json('data'));
    }
}
