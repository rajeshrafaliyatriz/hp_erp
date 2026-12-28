<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Administration and offboarding expose organisation-wide people records.
 * Keep their coarse role boundaries visible at the router, independently of
 * controller-level tenant and subject checks. (Administration keeps the offer letter
 * templates and the hiring team since 25 Dec 2026; its workflows and audit-log reads
 * are gone, see TalentAdminWorkflowRoutesGoneTest.)
 */
class TalentAdministrationRouteSecurityTest extends TestCase
{
    public function test_talent_administration_read_routes_use_the_read_tier_which_includes_the_auditor(): void
    {
        foreach ([
            ['GET', '/api/talent/admin/offer-templates'],
            ['GET', '/api/talent/admin/offer-templates/placeholders'],
            ['GET', '/api/talent/admin/offer-templates/12'],
        ] as [$method, $uri]) {
            $route = $this->app['router']->getRoutes()->match(Request::create($uri, $method));

            $this->assertContains('subject:hr_elevated', $route->gatherMiddleware(), $uri);
            $this->assertNotContains('profile:admin,hr', $route->gatherMiddleware(), $uri);
        }

        // The tier itself: the auditor and executive read, an ordinary employee, a recruiter and a reporting manager do not.
        foreach (['administrator', 'hr_manager', 'hr_executive', 'executive', 'auditor'] as $roleKey) {
            $this->assertContains($roleKey, \App\Support\SubjectAuthority::HR_ELEVATED, $roleKey);
        }
        foreach (['employee', 'recruiter', 'reporting_manager'] as $roleKey) {
            $this->assertNotContains($roleKey, \App\Support\SubjectAuthority::HR_ELEVATED, $roleKey);
        }
    }

    public function test_offboarding_reads_and_writes_have_distinct_role_boundaries(): void
    {
        foreach ([
            ['GET', '/api/offboarding/cases', 'subject:hr_elevated'],
            ['GET', '/api/offboarding/cases/12', 'subject:hr_elevated'],
            ['POST', '/api/offboarding/cases', 'subject:record_owners'],
            ['POST', '/api/offboarding/cases/12/exit-interview', 'subject:record_owners'],
            ['DELETE', '/api/offboarding/cases/12', 'subject:record_owners'],
        ] as [$method, $uri, $middleware]) {
            $route = $this->app['router']->getRoutes()->match(Request::create($uri, $method));

            $this->assertContains($middleware, $route->gatherMiddleware(), $uri);
        }
    }
}
