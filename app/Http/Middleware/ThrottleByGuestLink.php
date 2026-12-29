<?php

namespace App\Http\Middleware;

use App\Services\Talent\InterviewGuestLinks;
use App\Services\Talent\InterviewGuestSession;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/**
 * How often an OUTSIDE GUEST INTERVIEWER may use the public door (Talent interviewer programme, wave 3, 26 Dec 2026, slice S5; model: ThrottleByTokenOwner).
 *
 *     Route::post('open', ...)->middleware(\App\Http\Middleware\ThrottleByGuestLink::class . ':guest-open,40,10,10');
 *     Route::post('brief', ...)->middleware(\App\Http\Middleware\ThrottleByGuestLink::class . ':guest-read,60,10');
 *
 * The parameters are the NAME of the limit, how many requests it lets through, over how many minutes (a window that starts at the first request and ends all at once) and, optionally, how many
 * FAILED answers one address may collect in the same window before it is refused outright.
 *
 * ── WHY NOT `throttle:N,M` ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * Laravel's own `throttle` with no name keys a caller who has no login on the address alone, and every unnamed `throttle` in the application then counts in ONE bucket: the three public routes of
 * a candidate's test shared one counter and the strictest limit (submit, 10) refused a candidate at Submit after about ten page loads (found 26 Dec 2026, wave 2). A guest of this door has no
 * login either, so the same trap is here. This class keys on the NAME, the thing asked about and the address, and on nothing that two unrelated callers could share.
 *
 *   - the SUBJECT of a request is the Interview ID the person typed (`open`), or the participant a session names (every later call), or "none". The session's participant is read WITHOUT
 *     checking its signature: somebody who forges one only uses up the allowance of their OWN address (the address is part of every key), never another guest's.
 *   - bucket A (every request): `name + subject + address`. One guest's busy minute cannot use up another guest's allowance, and neither can touch a candidate's test routes (other names).
 *   - bucket B (failures, when the fourth parameter is given): `name + address`. Every answer that is the door's ONE generic refusal (HTTP 403) counts, whichever ID was typed, so a person who
 *     tries many IDs or many passcodes from one address is stopped after the allowance (10 in 10 minutes for `open`), however the tries are spread over IDs. A right answer counts nothing here.
 *
 * Over a limit: 429, `{status: false, message}` (it says how long to wait, in minutes) and a `Retry-After` header in seconds. It reveals nothing about any ID: the same words for an ID that
 * exists and one that does not, because the keys are made from what was TYPED and not from what the database holds.
 *
 * EVERY ANSWER of the door, this one's 429 and an error page included, carries `Cache-Control: no-store, private` (and `Pragma: no-cache`): a brief of a candidate must not be kept by a cache.
 */
class ThrottleByGuestLink
{
    public const NO_STORE = 'no-store, private';

    /** The status the door answers for every refusal (unknown, wrong, expired, switched off, locked): the failures bucket counts exactly this. */
    public const REFUSED = 403;

    public function __construct(private readonly RateLimiter $limiter)
    {
    }

    public function handle(Request $request, Closure $next, string $name, string $max, string $minutes, string $failedMax = '0'): Response
    {
        // A mistake in the route is found the first time the route is used, not after it has quietly limited nothing (or everything).
        if (preg_match('/^[A-Za-z0-9._-]+$/', $name) !== 1 || ! ctype_digit($max) || (int) $max < 1 || ! ctype_digit($minutes) || (int) $minutes < 1 || ! ctype_digit($failedMax)) {
            throw new InvalidArgumentException("ThrottleByGuestLink needs a name, a number of requests and a number of minutes (and, if wanted, a number of failures), such as ':guest-open,40,10,10'; got ':{$name},{$max},{$minutes},{$failedMax}'.");
        }

        $window = (int) $minutes * 60;
        $address = sha1((string) $request->ip());
        $every = 'guest-throttle:' . $name . ':' . $this->subject($request) . ':' . $address;
        $failures = 'guest-failures:' . $name . ':' . $address;
        $countFailures = (int) $failedMax > 0;

        if ($countFailures && $this->limiter->tooManyAttempts($failures, (int) $failedMax)) {
            return $this->tooMany($failures);
        }

        if ($this->limiter->tooManyAttempts($every, (int) $max)) {
            return $this->tooMany($every);
        }

        $this->limiter->hit($every, $window);

        $response = $next($request);

        if ($countFailures && $response->getStatusCode() === self::REFUSED) {
            $this->limiter->hit($failures, $window);
        }

        return $this->noStore($response);
    }

    /** What the request is about: the ID that was typed, the participant a session names, or nothing. Hashed, so a key never holds what a person typed. */
    private function subject(Request $request): string
    {
        $typed = $request->post('access_id');

        if (is_string($typed)) {
            return 'id:' . sha1(InterviewGuestLinks::normaliseAccessId($typed) ?? 'not-an-id');
        }

        $hint = InterviewGuestSession::participantHint($request->post('session'));

        return $hint !== null ? 'p:' . $hint : 'none';
    }

    private function tooMany(string $key): Response
    {
        $seconds = max(1, $this->limiter->availableIn($key));
        $wait = max(1, (int) ceil($seconds / 60));

        return $this->noStore(response()->json([
            'status' => false,
            'message' => 'You have tried this too many times. Please try again in ' . $wait . ($wait === 1 ? ' minute.' : ' minutes.'),
        ], 429, ['Retry-After' => (string) $seconds]));
    }

    private function noStore(Response $response): Response
    {
        $response->headers->set('Cache-Control', self::NO_STORE);
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
