<?php

namespace App\Domain\Communication\Store;

use App\Domain\Communication\Seam\FloorState;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What this server and this organisation have been told about messages (CONTRACT.md sections 3 and 6). Reads only; the Rules screen writes through its own controller.
 *
 * `comm.mode` lives in the existing, empty `tenant_setting` table (organisation, key, value). Anything but `sandbox` or `live` is `observe`: an unreadable or missing
 * value must never be read as "live". Every method fails to the SAFE reading when the database cannot answer.
 */
final class Settings
{
    public const MODES = ['observe', 'sandbox', 'live'];

    /** The organisation's other Communication settings, all in `tenant_setting` (the Rules tab writes them; absent means the default shown here). */
    public const INHERIT_FROM_PARENT = 'comm.inherit_from_parent';   // '1' = use the group's default accounts when this organisation has none; default off

    public const CAP_PREFIX = 'comm.cap.';                           // 'comm.cap.email' = messages allowed per day on that channel; absent = no cap

    public const QUIET = 'comm.quiet';                               // 'HH:MM-HH:MM', hours when no text or WhatsApp message is sent; absent = none

    public const ZONE = 'comm.timezone';                             // an IANA zone name; absent = Asia/Kolkata

    /** One stored setting of an organisation, or null. Never throws: an unreadable setting is "not set". */
    public static function value(int $tenantId, string $key): ?string
    {
        if ($tenantId <= 0) {
            return null;
        }

        try {
            $value = DB::table('tenant_setting')->where('sub_institute_id', $tenantId)->where('setting_key', $key)->value('setting_value');
        } catch (Throwable) {
            return null;
        }

        return $value === null || $value === '' ? null : (string) $value;
    }

    /** @var array<int, string> */
    private static array $modes = [];

    public static function mode(int $tenantId): string
    {
        if ($tenantId <= 0) {
            return 'observe';
        }

        if (isset(self::$modes[$tenantId])) {
            return self::$modes[$tenantId];
        }

        try {
            $value = (string) DB::table('tenant_setting')
                ->where('sub_institute_id', $tenantId)
                ->where('setting_key', 'comm.mode')
                ->value('setting_value');
        } catch (Throwable) {
            $value = '';
        }

        return self::$modes[$tenantId] = in_array($value, ['sandbox', 'live'], true) ? $value : 'observe';
    }

    /** @return array{state: string, why: string} */
    public static function floor(): array
    {
        return FloorState::resolve((string) config('communication.floor', 'auto'), self::requestHost());
    }

    /** @return array{emails: list<string>, phones: list<string>} */
    public static function allowlist(): array
    {
        return [
            'emails' => array_values(array_map('strval', (array) config('communication.allowlist.emails', []))),
            'phones' => array_values(array_map('strval', (array) config('communication.allowlist.phones', []))),
        ];
    }

    /** Tests and long-running workers call this after a mode changes. */
    public static function forget(): void
    {
        self::$modes = [];
    }

    private static function requestHost(): ?string
    {
        if (app()->runningInConsole()) {
            return null;
        }

        try {
            return request()->getHost() ?: null;
        } catch (Throwable) {
            return null;
        }
    }
}
