<?php

namespace App\Http\Middleware;

use App\Support\PersonalAccessTokenResolver;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * How often ONE PERSON may do ONE thing (23 Dec 2026, cold review of the Employee screens).
 *
 *     Route::post('me/talent/exit/resign', ...)->middleware(\App\Http\Middleware\ThrottleByTokenOwner::class . ':exit-resign,5,60');
 *
 * The three parameters are the NAME of the limit, how many requests it lets through, and over how many minutes (a window that starts at the first request and ends all at once).
 *
 * ── WHY NOT `throttle:6,1` ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Laravel's own throttle is keyed on the caller's address (and domain) and, when it has no name, on nothing else. These routes are authenticated by a bearer token and not by a
 * session guard, so `throttle:6,1` counted every person behind one office address together, and counted every unnamed `throttle` in the application in the same bucket: one
 * person's busy afternoon on one screen used up the allowance of everybody else on every other screen, while a person with a second connection (a phone) had a second allowance.
 *
 * The key here is the NAME and the OWNER OF THE TOKEN (`tokenable_id`, resolved by PersonalAccessTokenResolver like every other gate in front of these routes). Never the address.
 * Two tokens of one person (a laptop and a phone) share one bucket; two people have two; one person on two names has two.
 *
 * Put it AFTER the gate that refuses an unsigned caller (`api.token`, `profile:...`). Used alone it still refuses a request with no usable token (401, the gate's own words),
 * because a request nobody owns cannot be counted against anybody.
 *
 * Over the limit: 429, `{status: 0, message}` (the message says how long to wait, in minutes) and a `Retry-After` header in seconds. Every request counts, including one that
 * the controller then refuses as invalid: a loop of bad requests is a loop.
 */
class ThrottleByTokenOwner
{
    public function __construct(private readonly RateLimiter $limiter)
    {
    }

    public function handle(Request $request, Closure $next, string $name, string $max, string $minutes): Response
    {
        // A mistake in the route is found the first time the route is used, not after it has quietly limited nothing (or everything).
        if (preg_match('/^[A-Za-z0-9._-]+$/', $name) !== 1 || ! ctype_digit($max) || (int) $max < 1 || ! ctype_digit($minutes) || (int) $minutes < 1) {
            throw new InvalidArgumentException("ThrottleByTokenOwner needs a name, a number of requests and a number of minutes, such as ':exit-resign,5,60'; got ':{$name},{$max},{$minutes}'.");
        }

        $token = trim((string) ($request->bearerToken() ?: $request->input('token')));

        if ($token === '') {
            return response()->json(['status' => 0, 'message' => 'Token not provided'], 401);
        }

        $owner = PersonalAccessTokenResolver::findToken($token)?->tokenable_id;

        if (! $owner) {
            return response()->json(['status' => 0, 'message' => 'Invalid token'], 401);
        }

        $key = 'owner-throttle:' . $name . ':' . (int) $owner;

        if ($this->limiter->tooManyAttempts($key, (int) $max)) {
            $seconds = $this->limiter->availableIn($key);
            $wait = max(1, (int) ceil($seconds / 60));

            return response()->json([
                'status'  => 0,
                'message' => 'You have tried this too many times. Please try again in ' . $wait . ($wait === 1 ? ' minute.' : ' minutes.'),
            ], 429, ['Retry-After' => (string) $seconds]);
        }

        $this->limiter->hit($key, (int) $minutes * 60);

        return $next($request);
    }
}
