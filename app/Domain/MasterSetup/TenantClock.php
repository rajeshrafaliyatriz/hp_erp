<?php

namespace App\Domain\MasterSetup;

use App\Services\Organization\TenantSettings;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * "Today" in the ORGANISATION's own timezone. The application runs in UTC (`config/app.php`), so at 03:00 on 1 April in India it is still 31 March in the database: a policy that is
 * "effective today" and a leave year that "starts today" must both use the organisation's day, not the server's.
 */
final class TenantClock
{
    public const FALLBACK = 'Asia/Kolkata';

    public static function timezone(int $tenant): string
    {
        try {
            $zone = (new TenantSettings())->get($tenant, 'org.timezone');
        } catch (Throwable) {
            $zone = null;
        }
        $zone = $zone !== null && $zone !== '' ? $zone : (string) (TenantSettings::DEFAULTS['org.timezone'] ?? self::FALLBACK);

        return in_array($zone, timezone_identifiers_list(), true) ? $zone : self::FALLBACK;
    }

    public static function today(int $tenant): string
    {
        return CarbonImmutable::now(self::timezone($tenant))->toDateString();
    }
}
