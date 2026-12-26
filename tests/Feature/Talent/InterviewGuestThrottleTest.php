<?php

namespace Tests\Feature\Talent;

use App\Http\Middleware\ThrottleByGuestLink;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Tests\Support\BuildsGuestInterviewWorld;
use Tests\TestCase;

/**
 * THE LIMITS OF THE OUTSIDE-GUEST DOOR (Talent interviewer programme, wave 3, 26 Dec 2026, slice S5): App\Http\Middleware\ThrottleByGuestLink.
 *
 * The trap it avoids: Laravel's unnamed `throttle:N,M` keys a caller with no login on the address alone, so every unnamed throttle in the application shares ONE bucket per address and the strictest
 * limit refuses unrelated routes (found on the candidate's test routes, 26 Dec 2026). So the proofs are the ones that matter for that trap: a busy guest does not refuse another guest, and
 * neither refuses a candidate's own test page from the same address; ten refusals from one address stop that address only.
 */
class InterviewGuestThrottleTest extends TestCase
{
    use BuildsGuestInterviewWorld;

    private const OFFICE = ['REMOTE_ADDR' => '203.0.113.7'];

    private const HOME = ['REMOTE_ADDR' => '198.51.100.9'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildGuestWorld();
    }

    protected function tearDown(): void
    {
        $this->tearDownGuestWorld();
        parent::tearDown();
    }

    // ---- ten refusals from one address ------------------------------------------------------------------------------------------------------------------------------

    public function test_ten_refused_tries_from_one_address_stop_that_address_with_429_and_a_retry_after_and_nobody_elses(): void
    {
        $guest = $this->gwGuest($this->gwInterview());
        $row = \Illuminate\Support\Facades\DB::table('talent_interview_interviewers')->where('id', $guest->id)->first();
        $right = $this->gwPasscode($row);

        // ten refusals: made-up IDs, so no real ID is locked on the way (the ID's own lock is another test)
        for ($i = 1; $i <= 10; $i++) {
            $this->gwAssertRefused($this->gwOpen('IV-' . str_repeat('ABCDEFGH'[$i % 8], 8), 'AAAA-AAAA', self::OFFICE));
        }

        // the eleventh try from that address is stopped, even with the RIGHT details, and says how long to wait
        $stopped = $this->gwOpen($row->access_id, $right, self::OFFICE)->assertStatus(429);
        $this->assertSame(['status' => false, 'message' => 'You have tried this too many times. Please try again in 10 minutes.'], $stopped->json());
        $this->assertGreaterThan(0, (int) $stopped->headers->get('Retry-After'));
        $this->assertLessThanOrEqual(600, (int) $stopped->headers->get('Retry-After'));
        $this->assertStringContainsString('no-store', (string) $stopped->headers->get('Cache-Control'));

        // another address is not touched, and the same guest opens from there
        $this->gwOpen($row->access_id, $right, self::HOME)->assertOk();

        // ten minutes later the office may try again
        $this->ivFreezeClock('2027-03-10 12:10:01');
        $this->gwOpen($row->access_id, $right, self::OFFICE)->assertOk();
    }

    public function test_the_stop_says_the_same_words_for_an_id_that_exists_and_one_that_does_not(): void
    {
        $guest = $this->gwGuest($this->gwInterview());
        $known = \Illuminate\Support\Facades\DB::table('talent_interview_interviewers')->where('id', $guest->id)->value('access_id');

        for ($i = 0; $i < 10; $i++) {
            $this->gwOpen('IV-ZZZZZZZZ', 'AAAA-AAAA', self::OFFICE);
        }

        $a = $this->gwOpen($known, 'AAAA-AAAA', self::OFFICE)->assertStatus(429);
        $b = $this->gwOpen('IV-ZZZZZZZZ', 'AAAA-AAAA', self::OFFICE)->assertStatus(429);
        $this->assertSame($a->getContent(), $b->getContent());
        $this->assertSame($a->headers->get('Retry-After'), $b->headers->get('Retry-After'));
    }

    public function test_a_right_answer_counts_nothing_against_the_ten_refusals(): void
    {
        $guest = $this->gwGuest($this->gwInterview());
        $row = \Illuminate\Support\Facades\DB::table('talent_interview_interviewers')->where('id', $guest->id)->first();
        $right = $this->gwPasscode($row);

        for ($i = 0; $i < 9; $i++) {
            $this->gwOpen('IV-ZZZZZZZZ', 'AAAA-AAAA', self::OFFICE);
        }

        for ($i = 0; $i < 5; $i++) {
            $this->gwOpen($row->access_id, $right, self::OFFICE)->assertOk();
        }

        // nine refusals and five successes: the tenth refusal is still allowed to be answered as a refusal, the eleventh try is the one that is stopped
        $this->gwAssertRefused($this->gwOpen('IV-ZZZZZZZZ', 'AAAA-AAAA', self::OFFICE));
        $this->gwOpen($row->access_id, $right, self::OFFICE)->assertStatus(429);
    }

    // ---- ordinary calls: generous, and never one guest's against another's ----------------------------------------------------------------------------------------

    public function test_one_guests_busy_minute_cannot_refuse_another_guest_or_a_candidates_test_page_from_the_same_address(): void
    {
        $interview = $this->gwInterview();
        $busy = $this->gwGuest($interview);
        $calm = $this->gwGuest($interview, ['email' => 'calm@outside.example.test']);
        $busySession = $this->gwSession($busy);
        $calmSession = $this->gwSession($calm);

        // the busy guest autosaves 120 times in the minute (the limit), and the 121st is refused
        for ($i = 1; $i <= 120; $i++) {
            $this->gwPost('scorecard', ['session' => $busySession, 'comments' => 'draft ' . $i], self::OFFICE)->assertOk();
        }
        $this->gwPost('scorecard', ['session' => $busySession, 'comments' => 'one too many'], self::OFFICE)->assertStatus(429);

        // the busy guest's own reads and submit have buckets of their own: the draft limit does not close them
        $this->gwPost('brief', ['session' => $busySession], self::OFFICE)->assertOk();

        // another guest on the SAME address is not touched, nor is the same guest from another address
        $this->gwPost('scorecard', ['session' => $calmSession, 'comments' => 'quiet'], self::OFFICE)->assertOk();
        $this->gwPost('scorecard', ['session' => $busySession, 'comments' => 'from home'], self::HOME)->assertOk();

        // a candidate's own test page, and its autosave and submit, from the same address, never meet a 429 from this door
        $token = str_repeat('a', 64);
        // (the candidate's own routes keep their own named limits: 20 page opens and 10 submits a minute; nine of each stay under them)
        foreach (range(1, 9) as $i) {
            $this->assertNotSame(429, $this->withServerVariables(self::OFFICE)->getJson('/api/candidate-assessment/' . $token)->getStatusCode(), 'the candidate page, try ' . $i);
            $this->assertNotSame(429, $this->withServerVariables(self::OFFICE)->postJson('/api/candidate-assessment/' . $token . '/submit', [])->getStatusCode(), 'the candidate submit, try ' . $i);
        }

        // and the guest door does not start counting the candidate's tries: the calm guest still has their whole allowance
        $this->gwPost('scorecard', ['session' => $calmSession, 'comments' => 'still quiet'], self::OFFICE)->assertOk();

        // a minute later the busy guest saves again
        $this->ivFreezeClock('2027-03-10 12:01:01');
        $this->gwPost('scorecard', ['session' => $busySession, 'comments' => 'a minute later'], self::OFFICE)->assertOk();
    }

    public function test_submit_and_attendance_share_ten_in_ten_minutes_and_the_ids_own_open_allowance_is_per_id_and_address(): void
    {
        $guest = $this->gwGuest($this->gwInterview());
        $session = $this->gwSession($guest);

        for ($i = 1; $i <= 10; $i++) {
            $this->assertNotSame(429, $this->gwPost($i % 2 === 0 ? 'attendance' : 'scorecard/submit', ['session' => $session, 'attended' => true], self::OFFICE)->getStatusCode(), 'try ' . $i);
        }

        $this->gwPost('scorecard/submit', ['session' => $session], self::OFFICE)->assertStatus(429);
        $this->gwPost('attendance', ['session' => $session], self::OFFICE)->assertStatus(429);

        // forty opens with the right details in ten minutes are allowed for one ID from one address; the forty-first is not
        $other = $this->gwGuest($this->gwInterview(), ['email' => 'other@outside.example.test']);
        $row = \Illuminate\Support\Facades\DB::table('talent_interview_interviewers')->where('id', $other->id)->first();
        $right = $this->gwPasscode($row);

        for ($i = 1; $i <= 40; $i++) {
            $this->gwOpen($row->access_id, $right, self::HOME)->assertOk();
        }
        $this->gwOpen($row->access_id, $right, self::HOME)->assertStatus(429);
        $this->gwOpen($row->access_id, $right, self::OFFICE)->assertOk();
    }

    public function test_every_answer_including_a_stop_and_an_error_says_no_store(): void
    {
        $this->assertStringContainsString('no-store', (string) $this->gwOpen('IV-ZZZZZZZZ', 'x')->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $this->gwPost('brief', ['session' => 'nope'])->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $this->gwPost('open', [])->headers->get('Cache-Control'));
        $this->assertSame('no-cache', $this->gwPost('open', [])->headers->get('Pragma'));
    }

    // ---- the middleware itself ---------------------------------------------------------------------------------------------------------------------------------------

    public function test_a_mistake_in_the_route_is_found_the_first_time_the_route_is_used(): void
    {
        $middleware = new ThrottleByGuestLink(app(RateLimiter::class));
        $next = fn (Request $request) => response()->json([]);

        foreach ([['', '5', '1'], ['bad name', '5', '1'], ['ok', '0', '1'], ['ok', 'x', '1'], ['ok', '5', '0'], ['ok', '5', 'y'], ['ok', '5', '1', 'z']] as $parameters) {
            try {
                $middleware->handle(Request::create('/x', 'POST'), $next, ...$parameters);
                $this->fail('"' . implode(',', $parameters) . '" should have been refused');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('ThrottleByGuestLink needs', $e->getMessage());
            }
        }

        $this->assertSame(200, $middleware->handle(Request::create('/x', 'POST'), $next, 'fine-name_1.0', '5', '1', '3')->getStatusCode());
    }

    public function test_no_guest_route_uses_the_unnamed_throttle_and_every_one_uses_this_class(): void
    {
        $found = 0;

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/interview-guest/')) {
                continue;
            }

            $found++;
            $middleware = array_map(fn ($one): string => is_string($one) ? $one : get_debug_type($one), $route->gatherMiddleware());
            $this->assertSame(['POST'], array_values(array_diff($route->methods(), ['OPTIONS'])), $route->uri());
            $this->assertCount(1, array_filter($middleware, fn (string $one): bool => str_starts_with($one, ThrottleByGuestLink::class . ':')), $route->uri() . ' has its own named limit');
            $this->assertSame([], array_filter($middleware, fn (string $one): bool => str_starts_with($one, 'throttle')), $route->uri() . ' has no unnamed throttle');
            $this->assertSame([], array_filter($middleware, fn (string $one): bool => in_array($one, ['api.token', 'auth', 'session', 'menu'], true) || str_starts_with($one, 'profile')), $route->uri() . ' is public');
        }

        $this->assertSame(6, $found, 'open, brief, resume-link, scorecard, scorecard/submit and attendance');
    }
}
