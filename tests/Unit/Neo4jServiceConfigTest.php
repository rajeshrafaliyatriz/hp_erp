<?php

namespace Tests\Unit;

use App\Services\Neo4jService;
use RuntimeException;
use Tests\TestCase;

/**
 * Neo4jService used to call env('NEO4J_URI'/...) directly instead of
 * config('neo4j.*') — which config/neo4j.php's own header warned breaks under
 * `php artisan config:cache`, and which also meant the forbidden-port guard
 * (Neo4jTargetGuardTest) could never actually run, since nothing wired it in.
 * This confirms the constructor now reads config() and is actually gated by
 * the guard, for every current and future caller — not just that the guard
 * function is correct in isolation.
 */
class Neo4jServiceConfigTest extends TestCase
{
    public function test_construction_refuses_a_config_pointed_at_the_k12_port(): void
    {
        config(['neo4j.uri' => 'bolt://dev.triz.co.in:7688']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/forbidden port/');

        new Neo4jService();
    }

    public function test_construction_refuses_a_config_pointed_at_an_unexpected_port(): void
    {
        config(['neo4j.uri' => 'bolt://dev.triz.co.in:9999']);

        $this->expectException(RuntimeException::class);

        new Neo4jService();
    }
}
