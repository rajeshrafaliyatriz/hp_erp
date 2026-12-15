<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * COM-009 (High): POST /api/send-otp and /api/verify-otp are public (no token). They mail a four-digit code to any address a stranger types, behind only the global
 * mail switch, and they are dead today only because `App\Models\SignupOtp` does not exist (so both answered 500) and no front end calls them. A fix that merely made the
 * model exist would have made the public mail relay work, so both are shut instead: HTTP 410, as the first thing each action does.
 *
 * Mail is faked and the `signup_otp` table is created here so "nothing was written" can be counted rather than assumed.
 */
class ComFixSignupOtpShutTest extends TestCase
{
    private const SHUT = ['status' => false, 'message' => 'Signing up with an e-mailed code has been switched off.'];

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        Schema::create('signup_otp', function ($t) {
            $t->id();
            $t->string('email');
            $t->string('otp');
            $t->timestamp('expires_at')->nullable();
            $t->boolean('is_verified')->default(false);
            $t->timestamps();
        });
    }

    public function test_both_actions_answer_410_before_they_validate_touch_the_table_or_mail_anything(): void
    {
        $this->assertSame(0, DB::table('signup_otp')->count());

        // a perfectly valid request, and then requests that would fail validation (no e-mail, a bad e-mail, no code): 410 for every one, never 422 or 500
        $this->postJson('/api/send-otp', ['email' => 'someone@example.test'])->assertStatus(410)->assertExactJson(self::SHUT);
        $this->postJson('/api/send-otp', [])->assertStatus(410)->assertExactJson(self::SHUT);
        $this->postJson('/api/send-otp', ['email' => 'not-an-address'])->assertStatus(410)->assertExactJson(self::SHUT);

        $this->postJson('/api/verify-otp', ['email' => 'someone@example.test', 'otp' => '1234'])->assertStatus(410)->assertExactJson(self::SHUT);
        $this->postJson('/api/verify-otp', [])->assertStatus(410)->assertExactJson(self::SHUT);

        Mail::assertNothingOutgoing();
        $this->assertSame(0, DB::table('signup_otp')->count(), 'no code was stored');
    }

    public function test_the_shut_answer_is_the_first_statement_of_each_action(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Http/Controllers/signupOtpController.php');

        foreach (['sendOtp', 'verifyOtp'] as $method) {
            $start = strpos($source, "public function {$method}(Request \$request)");
            $this->assertNotFalse($start, "{$method} not found");
            $body = substr($source, (int) strpos($source, '{', $start) + 1, 400);
            $first = trim(preg_replace('~//[^\n]*|/\*.*?\*/~s', '', $body) ?? $body);

            $this->assertStringStartsWith('return response()->json(', $first, "{$method}: the first statement must be the 410 answer");
            $this->assertStringContainsString('410', substr($first, 0, 200));
        }
    }
}
