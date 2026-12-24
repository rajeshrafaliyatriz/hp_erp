<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Tests\TestCase;

/** The employee-facing internal application route must not inherit the HR write gate. */
class MobilityApplicationSelfServiceRouteTest extends TestCase
{
    public function test_internal_application_post_is_available_to_an_authenticated_caller(): void
    {
        $route = $this->app['router']->getRoutes()->match(
            Request::create('/api/mobility/applications', 'POST')
        );

        $middleware = $route->gatherMiddleware();

        $this->assertNotContains('profile:admin,hr', $middleware);
        $this->assertSame(
            'App\\Http\\Controllers\\Api\\Mobility\\MobilityApplicationController@store',
            $route->getActionName()
        );
    }
}
