<?php

namespace Tests\Feature;

use Tests\TestCase;

class LoginSecurityTest extends TestCase
{
    public function test_login_requires_post_when_no_legacy_credentials_are_present(): void
    {
        $response = $this->getJson('/login');

        $response->assertStatus(405)
            ->assertHeader('Allow', 'POST')
            ->assertJsonPath('message', 'Login requires POST /login with a request body.');
    }

    public function test_get_login_with_credentials_in_the_url_is_refused_by_default(): void
    {
        $response = $this->getJson('/login?email=someone%40example.com&password=not-a-real-password&type=API');

        $response->assertStatus(405)
            ->assertHeader('Allow', 'POST')
            ->assertJsonPath('status', false);
        $this->assertFalse(config('auth.legacy_get_login'));
    }

    public function test_the_emergency_switch_lets_an_old_client_through_but_marks_it_deprecated_and_never_logs_the_password(): void
    {
        config(['auth.legacy_get_login' => true]);
        // The real login controller needs the user tables; this test is about the route's gate, so a stub stands in for it.
        $this->app->instance(\App\Http\Controllers\auth\authController::class, new class {
            public function index($request)
            {
                return response()->json(['status' => 0, 'message' => 'stub']);
            }
        });
        \Illuminate\Support\Facades\Log::spy();

        $response = $this->getJson('/login?email=someone%40example.com&password=not-a-real-password&type=API');

        $response->assertHeader('Deprecation', 'true');
        $this->assertNotSame(405, $response->getStatusCode());
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context) => str_contains($message, 'Legacy GET /login') && ($context['email'] ?? null) === 'someone@example.com' && ! in_array('not-a-real-password', $context, true))
            ->once();
    }
}
