<?php

namespace Tests\Feature\Organisation;

use App\Services\Organization\StandardRoles;
use App\Services\Readiness\ReadinessGateEnforcer;
use App\Services\Readiness\ReadinessGateRecomputer;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Guided Setup and the Readiness Gates admin screen are gone (owner, 22 Dec 2026): their four API routes must not be registered again by a merge or a copy-paste.
 *
 * Just as important is what must NOT go: the readiness engine that other modules read (Competency Gap and My Capability ask the enforcer whether a feature is on),
 * and the standard-roles service that new organisations are created with.
 */
final class RetiredGuidedSetupAndReadinessRoutesTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function retiredRoutes(): array
    {
        return [
            'guided setup status'       => ['GET',  'api/organization/setup-status'],
            'guided setup create roles' => ['POST', 'api/organization/setup/roles'],
            'readiness gates list'      => ['GET',  'api/readiness/gates'],
            'readiness gates ack'       => ['POST', 'api/readiness/gates/acknowledge'],
        ];
    }

    #[DataProvider('retiredRoutes')]
    public function test_a_retired_route_is_not_registered(string $method, string $uri): void
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->uri() === $uri && in_array($method, $route->methods(), true)) {
                $this->fail("{$method} {$uri} is registered again; Guided Setup / Readiness Gates were removed on 22 Dec 2026.");
            }
        }

        $this->assertTrue(true);
    }

    public function test_the_readiness_engine_and_the_standard_roles_service_are_still_there(): void
    {
        $this->assertTrue(class_exists(ReadinessGateRecomputer::class));
        $this->assertTrue(class_exists(ReadinessGateEnforcer::class));
        $this->assertTrue(method_exists(StandardRoles::class, 'ensureFor'));
    }
}
