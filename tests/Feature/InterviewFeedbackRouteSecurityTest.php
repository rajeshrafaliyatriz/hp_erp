<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Tests\TestCase;

/** Interview feedback must be authenticated before the panel-member check runs. */
class InterviewFeedbackRouteSecurityTest extends TestCase
{
    public function test_feedback_submission_requires_an_api_token(): void
    {
        $route = $this->app['router']->getRoutes()->match(
            Request::create('/api/evaluation', 'POST')
        );

        $this->assertContains('api.token', $route->gatherMiddleware());
        $this->assertSame(
            'App\\Http\\Controllers\\talent\\feedback\\feedbackController@storeFeedback',
            $route->getActionName()
        );
    }
}
