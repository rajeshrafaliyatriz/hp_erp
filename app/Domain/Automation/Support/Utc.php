<?php

namespace App\Domain\Automation\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Instants as the database stores them: plain UTC literals.
 *
 * THE DATABASE SERVER'S OWN CLOCK IS NOT UTC. Measured on 14 Dec 2026 on both hosts: `NOW()` answered 15:49:50 while `UTC_TIMESTAMP()` answered 10:19:50 (the
 * server runs in IST), and the application and PHP run in UTC. So the engine never asks the database what time it is and never writes `NOW()`: it binds a UTC
 * literal built here. Every column the engine compares against (next_fire_at, not_before, wake_at, lease_expires_at) is a plain DATETIME for the same reason: a
 * TIMESTAMP column would convert between the session zone and UTC and make two correct values compare wrongly.
 */
final class Utc
{
    /** The current instant, in UTC. Honours Carbon::setTestNow(), which is how the tests move the clock. */
    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    /** 'YYYY-MM-DD HH:MM:SS', for the DATETIME columns without fractions. */
    public static function str(CarbonInterface $at): string
    {
        return CarbonImmutable::instance($at)->utc()->format('Y-m-d H:i:s');
    }

    /** 'YYYY-MM-DD HH:MM:SS.mmm', for the DATETIME(3) columns. */
    public static function ms(CarbonInterface $at): string
    {
        return CarbonImmutable::instance($at)->utc()->format('Y-m-d H:i:s.v');
    }

    /** A stored literal read back as a UTC instant. Null stays null. */
    public static function parse(?string $literal): ?CarbonImmutable
    {
        if ($literal === null || $literal === '') {
            return null;
        }

        return CarbonImmutable::parse($literal, 'UTC');
    }
}
