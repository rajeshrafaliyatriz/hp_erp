<?php

namespace Tests\Unit;

use App\Support\Auth\OtpThrottle;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * COM-008 (High): the login-by-SMS-code actions (`user_login` sends the code, `user_check_otp` checks it) had no limit at all. Anyone could make the platform send an
 * unlimited number of priced SMS messages to one phone, and could try six-digit codes without end.
 *
 * Time is moved with Carbon::setTestNow; the limiter's own cache is the `array` store, so nothing outlives the test. No SMS is built or sent here: OtpThrottle only
 * counts and answers, and the last test shows the controller asks it BEFORE it builds or sends anything.
 */
class ComFixOtpThrottleTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-14 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function request(string $mobile, string $ip = '198.51.100.7'): Request
    {
        return Request::create('/user_login', 'POST', ['mobile' => $mobile], [], [], ['REMOTE_ADDR' => $ip]);
    }

    public function test_the_sixth_code_request_for_one_number_in_ten_minutes_is_refused_with_how_long_to_wait_and_the_window_then_ends(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->assertNull(OtpThrottle::refuseCodeRequest($this->request('9876543210')), "request {$i} of 5 must pass");
        }

        $refused = OtpThrottle::refuseCodeRequest($this->request('9876543210'));
        $this->assertNotNull($refused, 'the sixth request inside the window must be refused');
        $this->assertSame(429, $refused->getStatusCode());
        $this->assertSame('0', $refused->getData(true)['status'], 'the controller\'s own answer shape: status "0" and a message');
        $this->assertMatchesRegularExpression('~wait about (a minute|\d+ minutes)~i', $refused->getData(true)['message']);
        $retryAfter = (int) $refused->headers->get('Retry-After');
        $this->assertGreaterThan(0, $retryAfter);
        $this->assertLessThanOrEqual(600, $retryAfter);

        // a different number is untouched, from the same address
        $this->assertNull(OtpThrottle::refuseCodeRequest($this->request('9123456780')), 'another number is unaffected');

        // eleven minutes later the number is let through again
        Carbon::setTestNow(Carbon::now()->addMinutes(11));
        $this->assertNull(OtpThrottle::refuseCodeRequest($this->request('9876543210')), 'the window has ended');
    }

    public function test_the_fifth_check_is_the_last_and_the_sixth_is_refused_per_number_and_apart_from_code_requests(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->assertNull(OtpThrottle::refuseCodeCheck($this->request('9876543210')), "check {$i} of 5 must pass");
        }

        $refused = OtpThrottle::refuseCodeCheck($this->request('9876543210'));
        $this->assertNotNull($refused, 'the sixth check inside the window must be refused');
        $this->assertSame(429, $refused->getStatusCode());
        $this->assertMatchesRegularExpression('~wait about (a minute|\d+ minutes)~i', $refused->getData(true)['message']);

        // the check allowance of one number does not touch another number, or that number's own code requests
        $this->assertNull(OtpThrottle::refuseCodeCheck($this->request('9123456780')));
        $this->assertNull(OtpThrottle::refuseCodeRequest($this->request('9876543210')), 'asking for a code is counted apart from checking one');

        // and a refused check from a different address is refused too: the guesses are counted per number, not per address
        $this->assertNotNull(OtpThrottle::refuseCodeCheck($this->request('9876543210', '203.0.113.50')));

        Carbon::setTestNow(Carbon::now()->addMinutes(11));
        $this->assertNull(OtpThrottle::refuseCodeCheck($this->request('9876543210')), 'the window has ended');
    }

    public function test_requests_are_counted_per_number_whatever_address_they_come_from_and_a_whole_address_has_a_higher_ceiling(): void
    {
        // many addresses asking for ONE number: still five, so a phone cannot be flooded from a crowd of addresses
        for ($i = 1; $i <= 5; $i++) {
            $this->assertNull(OtpThrottle::refuseCodeRequest($this->request('9876543210', "198.51.100.{$i}")));
        }
        $this->assertNotNull(OtpThrottle::refuseCodeRequest($this->request('9876543210', '198.51.100.99')));

        // ONE address asking for many numbers (a school behind one connection): a higher ceiling, so ordinary use is never refused, but not unlimited
        for ($i = 1; $i <= OtpThrottle::MAX_REQUESTS_PER_IP; $i++) {
            $this->assertNull(OtpThrottle::refuseCodeRequest($this->request('90000' . str_pad((string) $i, 5, '0', STR_PAD_LEFT), '192.0.2.200')), "number {$i} from one address");
        }
        $this->assertNotNull(OtpThrottle::refuseCodeRequest($this->request('9111111111', '192.0.2.200')), 'one address cannot ask for codes without end');
        $this->assertNull(OtpThrottle::refuseCodeRequest($this->request('9111111111', '192.0.2.201')), 'another address is unaffected');
    }

    public function test_one_number_written_two_ways_is_one_number(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->assertNull(OtpThrottle::refuseCodeRequest($this->request($i % 2 ? '919876543210' : '+91 98765-43210')));
        }

        $this->assertNotNull(OtpThrottle::refuseCodeRequest($this->request('+919876543210')), 'spelling the number differently must not buy more requests');
    }

    public function test_the_controller_asks_the_throttle_before_it_builds_or_sends_anything(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Http/Controllers/auth/authController.php');

        $login = $this->methodBody($source, 'user_login');
        $throttle = strpos($login, 'OtpThrottle::refuseCodeRequest(');
        $this->assertNotFalse($throttle, 'user_login never asks the throttle');
        $this->assertSame(1, substr_count($login, 'OtpThrottle::'), 'one call, in one place');
        foreach (['random_int(', '$this->sendSMS(', "DB::table(\"tbluser\")", 'tbluserModel::with('] as $step) {
            $at = strpos($login, $step);
            $this->assertNotFalse($at, "{$step} not found in user_login");
            $this->assertLessThan($at, $throttle, "the throttle must come before {$step}");
        }

        $check = $this->methodBody($source, 'user_check_otp');
        $throttle = strpos($check, 'OtpThrottle::refuseCodeCheck(');
        $this->assertNotFalse($throttle, 'user_check_otp never asks the throttle');
        $this->assertSame(1, substr_count($check, 'OtpThrottle::'), 'one call, in one place');
        foreach (["DB::table('tbluser as u')", "->where('u.otp'"] as $step) {
            $at = strpos($check, $step);
            $this->assertNotFalse($at, "{$step} not found in user_check_otp");
            $this->assertLessThan($at, $throttle, "the throttle must come before {$step}");
        }
    }

    private function methodBody(string $source, string $method): string
    {
        $start = strpos($source, "public function {$method}(");
        $this->assertNotFalse($start, "{$method} not found");
        $next = strpos($source, "\n    public function ", $start + 10);

        return substr($source, $start, ($next === false ? strlen($source) : $next) - $start);
    }
}
