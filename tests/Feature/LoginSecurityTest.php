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
}
