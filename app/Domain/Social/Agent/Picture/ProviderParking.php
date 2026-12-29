<?php

namespace App\Domain\Social\Agent\Picture;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Remembers which picture sources are resting. A source that said its credit is finished (or refused our key) is not asked again for a while,
 * so a daily agent does not knock on a closed door every morning. Stored in the default cache under "social_agent:park:{name}".
 */
final class ProviderParking
{
    private const PREFIX = 'social_agent:park:';

    public function isParked(string $source): bool
    {
        return Cache::get(self::PREFIX.$source) !== null;
    }

    /** Why it is resting: credit | busy | rejected (null when it is not). */
    public function reason(string $source): ?string
    {
        $value = Cache::get(self::PREFIX.$source);

        return is_string($value) ? $value : null;
    }

    public function parkForMinutes(string $source, int $minutes, string $reason = 'credit'): void
    {
        Cache::put(self::PREFIX.$source, $reason, Carbon::now()->addMinutes(max(1, $minutes)));
    }

    /** For a daily allowance (Cloudflare): the source wakes at the next 00:00 UTC. */
    public function parkUntilUtcMidnight(string $source, string $reason = 'credit'): void
    {
        Cache::put(self::PREFIX.$source, $reason, Carbon::now('UTC')->addDay()->startOfDay());
    }

    public function release(string $source): void
    {
        Cache::forget(self::PREFIX.$source);
    }
}
