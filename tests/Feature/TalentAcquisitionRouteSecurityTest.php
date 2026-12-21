<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Acquisition aggregates contain candidate-pipeline data and are part of the
 * recruiting surface. Keep their role boundary explicit at the router so a
 * controller's internal token check cannot accidentally become the only gate.
 */
class TalentAcquisitionRouteSecurityTest extends TestCase
{
    public function test_acquisition_aggregates_are_restricted_to_recruiting_roles(): void
    {
        foreach (['kpis', 'dropoff', 'funnel', 'requisitions'] as $endpoint) {
            $route = $this->app['router']->getRoutes()->match(
                Request::create('/api/talent-acquisition/' . $endpoint, 'POST')
            );

            $this->assertContains(
                'profile:admin,hr,recruiter',
                $route->gatherMiddleware(),
                $endpoint . ' must retain the Talent acquisition role gate'
            );
        }
    }

    public function test_the_shortlisted_candidate_list_is_restricted_to_recruiting_roles(): void
    {
        // GET /api/interviewers returns shortlisted candidates' name, e-mail and mobile. An Employee token could read it (found with a real login, 21 Dec 2026).
        $route = $this->app['router']->getRoutes()->match(Request::create('/api/interviewers', 'GET'));

        $this->assertContains('profile:admin,hr,recruiter', $route->gatherMiddleware());
    }

    public function test_job_posting_reads_need_the_recruitment_right_like_the_writes_do(): void
    {
        // The list (every status, with the salary band) was open to any signed-in token. Reads now carry the gate the writes already had.
        foreach (['GET /api/job-postings', 'GET /api/job-postings/12'] as $call) {
            [$method, $uri] = explode(' ', $call);
            $route = $this->app['router']->getRoutes()->match(Request::create($uri, $method));

            $this->assertContains('anyaccess:admin+hr,/module/talent-management/recruitment@view', $route->gatherMiddleware(), $call);
        }
    }

    public function test_the_organisation_wide_talent_dashboard_is_not_for_ordinary_employees(): void
    {
        // An Employee login received every pipeline number, the offer acceptance rate and the HR quick links (21 Dec 2026).
        foreach (['/api/talent/dashboard', '/api/talent/dashboard/filters', '/api/talent/team-overview'] as $uri) {
            $route = $this->app['router']->getRoutes()->match(Request::create($uri, 'GET'));

            $this->assertContains('profile:admin,hr,recruiter,executive,auditor', $route->gatherMiddleware(), $uri);
        }
    }
}
