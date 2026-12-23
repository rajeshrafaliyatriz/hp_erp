<?php

namespace Tests\Feature\Talent;

use App\Http\Controllers\Api\Me\MyTalentController;
use App\Http\Controllers\Api\TalentDashboardController;
use App\Http\Middleware\ThrottleByTokenOwner;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\BuildsMyTalentWorld;
use Tests\TestCase;

/**
 * A limit per person and per thing, not per address (23 Dec 2026, cold review): `ThrottleByTokenOwner`.
 *
 * An Employee could resign and withdraw in a loop without limit (`/api/me/talent/exit/*` had no throttle at all), each pass writing a case on the HR centre's books; and the one
 * throttle the bulk e-mail route has (`throttle:6,1`) counts by address and shares one bucket with every other unnamed throttle in the application.
 *
 * The routes of this class are defined INSIDE the tests, on the array cache, so nothing here depends on routes/api.php: the last two tests use the real MyTalentController behind
 * the very middleware strings the lead puts on the real routes. Time is the frozen clock of the My Talent world; "later" is the clock moved on.
 */
class ThrottleByTokenOwnerTest extends TestCase
{
    use BuildsMyTalentWorld;

    private int $asha;

    private int $ravi;

    private int $ran = 0;

    /** @var array<int, string> */
    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildMyTalentWorld();
        $this->assertSame('array', config('cache.default'), 'the limit is counted in memory here');

        $this->asha = $this->mtUser(['first_name' => 'Asha', 'last_name' => 'Patel', 'department_id' => 11]);
        $this->ravi = $this->mtUser(['first_name' => 'Ravi', 'last_name' => 'Shah', 'department_id' => 12]);

        $handler = function () {
            $this->ran++;

            return response()->json(['status' => 1]);
        };

        // three requests a minute, under two different names, an hour-long one, and Laravel's own unnamed throttle for comparison
        Route::post('/_beb/a', $handler)->middleware(ThrottleByTokenOwner::class . ':beb-a,3,1');
        Route::post('/_beb/b', $handler)->middleware(ThrottleByTokenOwner::class . ':beb-b,3,1');
        Route::post('/_beb/hour', $handler)->middleware(ThrottleByTokenOwner::class . ':beb-hour,3,60');
        Route::post('/_beb/laravel', $handler)->middleware('throttle:3,1');
    }

    protected function tearDown(): void
    {
        $this->tearDownMyTalentWorld();
        parent::tearDown();
    }

    /** One POST as a person (one token per person, made once), from an address; with $person null, no token at all. */
    private function hit(string $uri, ?int $person, string $address = '10.0.0.1', ?string $token = null)
    {
        if ($person !== null) {
            $this->tokens[$person] ??= $this->mtToken($person);
        }

        $bearer = $token ?? ($person === null ? null : $this->tokens[$person]);

        return $this->withHeaders($bearer === null ? [] : ['Authorization' => 'Bearer ' . $bearer])
            ->withServerVariables(['REMOTE_ADDR' => $address])
            ->postJson($uri);
    }

    /** @return list<int> the status of $times requests in a row */
    private function statuses(string $uri, ?int $person, int $times, string $address = '10.0.0.1'): array
    {
        $statuses = [];
        for ($i = 0; $i < $times; $i++) {
            $statuses[] = $this->hit($uri, $person, $address)->getStatusCode();
        }

        return $statuses;
    }

    private function later(int $seconds): void
    {
        Carbon::setTestNow(Carbon::parse(self::NOW, 'UTC')->addSeconds($seconds));
    }

    /* ------------------------------------------------------------------ *
     * The limit
     * ------------------------------------------------------------------ */

    public function test_requests_under_the_limit_pass_and_the_next_one_is_a_429_the_controller_never_sees(): void
    {
        $this->assertSame([200, 200, 200, 429], $this->statuses('/_beb/a', $this->asha, 4));
        $this->assertSame(3, $this->ran, 'the refused request did not run');
    }

    public function test_the_refusal_is_the_json_envelope_with_the_wait_in_minutes_and_a_retry_after_in_seconds(): void
    {
        $this->statuses('/_beb/a', $this->asha, 3);

        $refused = $this->hit('/_beb/a', $this->asha);

        $this->assertSame(429, $refused->getStatusCode());
        $this->assertSame(0, $refused->json('status'));
        $this->assertSame('You have tried this too many times. Please try again in 1 minute.', $refused->json('message'));
        $this->assertSame('60', $refused->headers->get('Retry-After'));
    }

    public function test_the_wait_in_the_message_is_rounded_up_to_whole_minutes(): void
    {
        $this->statuses('/_beb/hour', $this->asha, 3);

        $this->assertSame('You have tried this too many times. Please try again in 60 minutes.', $this->hit('/_beb/hour', $this->asha)->json('message'));

        $this->later(90);
        $refused = $this->hit('/_beb/hour', $this->asha);
        $this->assertSame('You have tried this too many times. Please try again in 59 minutes.', $refused->json('message'), '3510 seconds left');
        $this->assertSame('3510', $refused->headers->get('Retry-After'));
    }

    public function test_a_refused_request_does_not_stretch_the_window(): void
    {
        $this->statuses('/_beb/a', $this->asha, 3);
        $this->later(50);
        $this->assertSame(429, $this->hit('/_beb/a', $this->asha)->getStatusCode());

        $this->later(61);

        $this->assertSame(200, $this->hit('/_beb/a', $this->asha)->getStatusCode(), 'the window ended 61 seconds after the FIRST request, whatever was refused in between');
    }

    public function test_the_window_ends_all_at_once_and_a_new_one_starts(): void
    {
        $this->statuses('/_beb/a', $this->asha, 3);

        $this->later(59);
        $this->assertSame(429, $this->hit('/_beb/a', $this->asha)->getStatusCode(), 'one second early');

        $this->later(61);
        $this->assertSame([200, 200, 200, 429], $this->statuses('/_beb/a', $this->asha, 4), 'a fresh allowance of three');
    }

    /* ------------------------------------------------------------------ *
     * Whose bucket
     * ------------------------------------------------------------------ */

    public function test_a_second_person_has_their_own_bucket(): void
    {
        $this->statuses('/_beb/a', $this->asha, 4);

        $this->assertSame([200, 200, 200, 429], $this->statuses('/_beb/a', $this->ravi, 4));
        $this->assertSame(429, $this->hit('/_beb/a', $this->asha)->getStatusCode(), 'and Asha is still stopped');
    }

    public function test_the_same_person_on_another_name_has_their_own_bucket(): void
    {
        $this->statuses('/_beb/a', $this->asha, 4);

        $this->assertSame([200, 200, 200, 429], $this->statuses('/_beb/b', $this->asha, 4));
    }

    public function test_two_tokens_of_one_person_share_one_bucket(): void
    {
        $laptop = $this->mtToken($this->asha);
        $phone = $this->mtToken($this->asha);
        $this->assertNotSame($laptop, $phone);

        $statuses = [
            $this->hit('/_beb/a', null, '10.0.0.1', $laptop)->getStatusCode(),
            $this->hit('/_beb/a', null, '10.0.0.2', $phone)->getStatusCode(),
            $this->hit('/_beb/a', null, '10.0.0.1', $laptop)->getStatusCode(),
            $this->hit('/_beb/a', null, '10.0.0.2', $phone)->getStatusCode(),
        ];

        $this->assertSame([200, 200, 200, 429], $statuses, 'the owner of the token is what is counted');
    }

    public function test_the_address_is_not_part_of_the_key(): void
    {
        $statuses = [
            $this->hit('/_beb/a', $this->asha, '10.0.0.1')->getStatusCode(),
            $this->hit('/_beb/a', $this->asha, '10.0.0.2')->getStatusCode(),
            $this->hit('/_beb/a', $this->asha, '10.0.0.3')->getStatusCode(),
            $this->hit('/_beb/a', $this->asha, '10.0.0.4')->getStatusCode(),
        ];
        $this->assertSame([200, 200, 200, 429], $statuses, 'one person on four addresses is one person');

        $this->assertSame([200, 200, 200, 429], $this->statuses('/_beb/a', $this->ravi, 4, '10.0.0.1'), 'a colleague at an address Asha used is not counted with her');
    }

    public function test_laravels_own_unnamed_throttle_is_a_different_bucket(): void
    {
        $this->assertSame([200, 200, 200, 429], $this->statuses('/_beb/laravel', $this->asha, 4));
        $this->assertSame([200, 200, 200, 429], $this->statuses('/_beb/a', $this->asha, 4), 'the shared bucket of the unnamed throttle does not use up this one');
    }

    /* ------------------------------------------------------------------ *
     * No owner, no count
     * ------------------------------------------------------------------ */

    public function test_a_request_with_no_usable_token_is_a_401_and_is_counted_against_nobody(): void
    {
        $none = $this->hit('/_beb/a', null);
        $this->assertSame(401, $none->getStatusCode());
        $this->assertSame(['status' => 0, 'message' => 'Token not provided'], $none->json());

        $bad = $this->hit('/_beb/a', null, '10.0.0.1', '999|not-a-real-token');
        $this->assertSame(401, $bad->getStatusCode());
        $this->assertSame(['status' => 0, 'message' => 'Invalid token'], $bad->json());

        $this->assertSame(0, $this->ran);
        $this->assertSame([200, 200, 200, 429], $this->statuses('/_beb/a', $this->asha, 4), 'the refused ones used up nobody\'s allowance');
    }

    public function test_the_token_may_also_be_sent_in_the_request_like_the_gate_in_front_of_it_accepts(): void
    {
        $token = $this->mtToken($this->asha);

        foreach ([200, 200, 200, 429] as $expected) {
            $this->assertSame($expected, $this->postJson('/_beb/a', ['token' => $token])->getStatusCode());
        }
    }

    public function test_a_mistyped_limit_is_found_at_once_and_not_after_it_has_limited_nothing(): void
    {
        $middleware = app(ThrottleByTokenOwner::class);
        $request = Request::create('/_beb/a', 'POST');
        $request->headers->set('Authorization', 'Bearer ' . $this->mtToken($this->asha));

        foreach ([['beb', '0', '1'], ['beb', '3', '0'], ['beb', 'three', '1'], ['beb', '3', ''], ['', '3', '1'], ['b e b', '3', '1']] as [$name, $max, $minutes]) {
            try {
                $middleware->handle($request, fn () => response('ran'), $name, $max, $minutes);
                $this->fail("':$name,$max,$minutes' was accepted");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('ThrottleByTokenOwner needs a name', $e->getMessage());
            }
        }

        $this->assertSame('ran', $middleware->handle($request, fn () => response('ran'), 'beb', '3', '1')->getContent());
    }

    /* ------------------------------------------------------------------ *
     * The real controller behind the real middleware strings (the lines the lead puts on routes/api.php)
     * ------------------------------------------------------------------ */

    private function exitRoutes(): void
    {
        Route::middleware('api.token')->prefix('_beb/me/talent')->group(function () {
            Route::post('/exit/resign', [MyTalentController::class, 'resign'])->middleware(ThrottleByTokenOwner::class . ':exit-resign,5,60');
            Route::post('/exit/withdraw', [MyTalentController::class, 'withdraw'])->middleware(ThrottleByTokenOwner::class . ':exit-withdraw,5,60');
        });
    }

    private function resign(?int $person)
    {
        if ($person !== null) {
            $this->tokens[$person] ??= $this->mtToken($person);
        }

        return $this->withHeaders($person === null ? [] : ['Authorization' => 'Bearer ' . $this->tokens[$person]])
            ->postJson('/_beb/me/talent/exit/resign', ['last_working_day' => '2027-01-31', 'exit_reason' => 'Better Opportunity']);
    }

    private function withdraw(int $person)
    {
        $this->tokens[$person] ??= $this->mtToken($person);

        return $this->withHeaders(['Authorization' => 'Bearer ' . $this->tokens[$person]])->postJson('/_beb/me/talent/exit/withdraw');
    }

    public function test_a_resign_and_withdraw_loop_is_stopped_after_five_rounds_and_the_dashboard_stays_at_zero(): void
    {
        $this->exitRoutes();

        for ($round = 1; $round <= 5; $round++) {
            $this->assertSame([201, 200], [$this->resign($this->asha)->getStatusCode(), $this->withdraw($this->asha)->getStatusCode()], "round $round");
        }

        $sixth = $this->resign($this->asha);
        $this->assertSame(429, $sixth->getStatusCode());
        $this->assertSame(0, $sixth->json('status'));
        $this->assertSame(429, $this->withdraw($this->asha)->getStatusCode(), 'withdrawing has its own limit, and it is used up too');

        $this->assertSame(5, DB::table('talent_offboarding_cases')->where('employee_id', $this->asha)->count(), 'the sixth resignation was never written');
        $this->assertSame(['cancelled'], DB::table('talent_offboarding_cases')->where('employee_id', $this->asha)->distinct()->pluck('status')->all());

        $controller = app(TalentDashboardController::class);
        $tile = (new \ReflectionMethod($controller, 'pendingClearances'))->invoke($controller, self::ORG);
        $this->assertSame(0, $tile, 'five withdrawn resignations leave nothing pending on HR\'s dashboard');
    }

    public function test_one_persons_loop_does_not_stop_a_colleague_from_resigning(): void
    {
        $this->exitRoutes();
        for ($i = 0; $i < 6; $i++) {
            $this->resign($this->asha);
            $this->withdraw($this->asha);
        }

        $this->assertSame(429, $this->resign($this->asha)->getStatusCode());
        $this->assertSame(201, $this->resign($this->ravi)->getStatusCode(), 'Ravi\'s own resignation goes through');
        $this->assertSame(1, DB::table('talent_offboarding_cases')->where('employee_id', $this->ravi)->count());
    }

    public function test_the_gate_in_front_of_it_still_refuses_an_unsigned_caller_first(): void
    {
        $this->exitRoutes();

        $response = $this->resign(null);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(0, DB::table('talent_offboarding_cases')->count());
    }
}
