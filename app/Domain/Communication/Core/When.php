<?php

namespace App\Domain\Communication\Core;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Times for people. The ledger stores UTC; a screen must never format an instant in the browser's zone (a person in one office would read another office's
 * hour), so the API sends words already written in the reader's zone: "14 Dec 2026, 6:30 pm".
 */
final class When
{
    public const DEFAULT_ZONE = 'Asia/Kolkata';

    /** `2026-12-14 13:00:00` (UTC) in `$zone`, or null when there is no time. An unreadable zone or time answers null: a wrong hour is worse than none. */
    public static function label(?string $utc, string $zone = self::DEFAULT_ZONE): ?string
    {
        if ($utc === null || trim($utc) === '') {
            return null;
        }

        try {
            $at = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
            $local = $at->setTimezone(new DateTimeZone($zone));
        } catch (Throwable) {
            return null;
        }

        return $local->format('j M Y, g:i a');
    }

    /** "12 seconds ago", "5 minutes ago", "3 hours ago", "2 days ago": how long before `$now` an instant was. Null for no time. */
    public static function ago(?string $utc, ?DateTimeImmutable $now = null): ?string
    {
        if ($utc === null || trim($utc) === '') {
            return null;
        }

        try {
            $at = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }

        $seconds = max(0, ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->getTimestamp() - $at->getTimestamp());

        return match (true) {
            $seconds < 60 => $seconds . ($seconds === 1 ? ' second ago' : ' seconds ago'),
            $seconds < 3600 => intdiv($seconds, 60) . (intdiv($seconds, 60) === 1 ? ' minute ago' : ' minutes ago'),
            $seconds < 86400 => intdiv($seconds, 3600) . (intdiv($seconds, 3600) === 1 ? ' hour ago' : ' hours ago'),
            default => intdiv($seconds, 86400) . (intdiv($seconds, 86400) === 1 ? ' day ago' : ' days ago'),
        };
    }
}
