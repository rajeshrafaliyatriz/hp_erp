<?php

namespace App\Domain\CustomerPortal\Auth;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Limits on guessing (docs/customer-portal/CONTRACT.md section 3): so many tries a minute per login and a generous ceiling per address (all portal traffic may come
 * from one front-end server), and a lock after too many wrong passwords. The lock is kept by the login TYPED, so it behaves the same whether or not an account
 * exists for it: an answer that says "locked" only for real accounts would tell a stranger which e-mail addresses are customers. (The account itself counts its own
 * wrong passwords too, in crm_portal_accounts, whatever login was typed.)
 *
 * Nothing typed is kept as it is: the cache keys are hashes.
 */
final class PortalThrottle
{
    /** Counts one try and answers whether this one is over the limit. */
    public static function over(string $name, string $key, int $max, int $seconds): bool
    {
        $bucket = 'portal:' . $name . ':' . hash('sha256', $key);

        if (RateLimiter::tooManyAttempts($bucket, $max)) {
            return true;
        }

        RateLimiter::hit($bucket, $seconds);

        return false;
    }

    public static function locked(string $login): bool
    {
        return Cache::has(self::lockKey($login));
    }

    /** One wrong password for this login: after the configured number of them it is locked for the configured minutes. */
    public static function wrong(string $login): void
    {
        $minutes = (int) config('portal.lockout.minutes', 15);
        $failures = (int) Cache::get(self::failKey($login), 0) + 1;

        if ($failures >= (int) config('portal.lockout.attempts', 10)) {
            Cache::put(self::lockKey($login), true, now()->addMinutes($minutes));
            Cache::forget(self::failKey($login));

            return;
        }

        Cache::put(self::failKey($login), $failures, now()->addMinutes($minutes));
    }

    public static function clear(string $login): void
    {
        Cache::forget(self::failKey($login));
        Cache::forget(self::lockKey($login));
    }

    private static function failKey(string $login): string
    {
        return 'portal:wrong:' . hash('sha256', $login);
    }

    private static function lockKey(string $login): string
    {
        return 'portal:locked:' . hash('sha256', $login);
    }
}
