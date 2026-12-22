<?php

namespace App\Support\Auth;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * HOW OFTEN ONE PHONE NUMBER MAY ASK FOR A LOGIN CODE, AND HOW OFTEN A CODE MAY BE TRIED (COM-008).
 *
 * `authController::user_login` sends a six-digit code by SMS and `user_check_otp` checks it. Neither had any limit, so anyone who knew a number could make the
 * platform send an unlimited number of priced SMS messages to it (to harass a person, or to spend the organisation's SMS credit), and could try codes without end
 * (a million possibilities, reachable in a day at ordinary HTTP speed). The code itself is still stored in `tbluser.otp` as plain text; that is a separate finding and is
 * NOT changed here.
 *
 * THE LIMITS (ten-minute windows, counted in the application cache like the two-step-verification limiter next to it in authController):
 *  - code requests: 5 per phone number, from anywhere. Keyed on the number because the number is what is being harassed or guessed, and a crowd of addresses must not
 *    be able to flood one phone.
 *  - code requests: MAX_REQUESTS_PER_IP per address. Higher than the number's limit ON PURPOSE: an address is shared (a school's connection, a mobile carrier's
 *    shared address) and authController's own two-step limiter already records why a per-address limit of five would lock ordinary people out of each other's logins.
 *    The ceiling only stops one address from spraying codes at thousands of different numbers.
 *  - code checks: 5 per phone number. Every check counts, a right code included: five tries in ten minutes is the whole allowance, and it lets the controller make ONE
 *    call before it looks at the code instead of three around it.
 *
 * A refused request is not counted again, so asking more does not push the end of the wait further away. The number is reduced to its digits first ("+91 98765-43210"
 * and "919876543210" are one number) and hashed, so nothing a stranger types becomes part of a cache key.
 *
 * THE ANSWER keeps authController's own shape (`status` "0" and a `message`) with HTTP 429 and a Retry-After header, so a client that reads the message shows how
 * long to wait and a client that only looks at the status still sees a refusal.
 */
final class OtpThrottle
{
    public const WINDOW_SECONDS = 600;

    public const MAX_REQUESTS_PER_MOBILE = 5;

    public const MAX_REQUESTS_PER_IP = 30;

    public const MAX_CHECKS_PER_MOBILE = 5;

    /** Count this code request, or answer with the refusal to return as it is. Null means go ahead. */
    public static function refuseCodeRequest(Request $request): ?JsonResponse
    {
        return self::pass([
            ['otp:request:mobile:' . self::mobileKey($request), self::MAX_REQUESTS_PER_MOBILE, 'Too many codes were requested for this number.'],
            ['otp:request:ip:' . hash('sha256', (string) $request->ip()), self::MAX_REQUESTS_PER_IP, 'Too many codes were requested from this connection.'],
        ]);
    }

    /** Count this attempt to check a code, or answer with the refusal to return as it is. Null means go ahead. */
    public static function refuseCodeCheck(Request $request): ?JsonResponse
    {
        return self::pass([
            ['otp:check:mobile:' . self::mobileKey($request), self::MAX_CHECKS_PER_MOBILE, 'Too many attempts were made to check a code for this number.'],
        ]);
    }

    /**
     * @param  list<array{0: string, 1: int, 2: string}>  $limits  cache key, the most hits allowed in the window, and the sentence that says which limit was hit
     */
    private static function pass(array $limits): ?JsonResponse
    {
        foreach ($limits as [$key, $max, $sentence]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return self::refusal($sentence, RateLimiter::availableIn($key));
            }
        }

        foreach ($limits as [$key]) {
            RateLimiter::hit($key, self::WINDOW_SECONDS);
        }

        return null;
    }

    private static function refusal(string $what, int $seconds): JsonResponse
    {
        $seconds = max(1, $seconds);
        $minutes = (int) ceil($seconds / 60);

        return response()->json([
            'status' => '0',
            'message' => $what . ' Wait about ' . ($minutes <= 1 ? 'a minute' : $minutes . ' minutes') . ' and try again.',
        ], 429)->header('Retry-After', (string) $seconds);
    }

    private static function mobileKey(Request $request): string
    {
        $raw = (string) $request->input('mobile', '');
        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        return hash('sha256', $digits !== '' ? $digits : $raw);
    }
}
