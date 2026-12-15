<?php

namespace App\Domain\Communication\Seam;

/**
 * Is the safety floor holding messages on THIS server right now, and why? Pure: the caller supplies the setting and the request's host.
 *
 * WHY NOT APP_ENV, WHY NOT APP_URL. The live site answers `php artisan about` with "Environment local" and Debug ON (the owner's pasted server output, 9 Dec 2026), so
 * APP_ENV cannot say "this is production". APP_URL cannot either: Laravel falls back to http://localhost when it is not set, which on a server nobody configured would turn
 * the floor ON and silently stop the organisations that really send. The one thing that cannot lie in a web request is the host the request actually arrived on.
 *
 * A command-line run (artisan, the scheduler, a queue worker) has no such host, so `auto` stays in `shadow` there: it records what it would hold and refuses nothing.
 * A developer machine therefore sets COMM_FLOOR=enforce once; this PC's .env has it.
 */
final class FloorState
{
    /** @return array{state: string, why: string} state is enforce | shadow | off */
    public static function resolve(?string $setting, ?string $requestHost): array
    {
        $setting = strtolower(trim((string) $setting));

        if (in_array($setting, ['enforce', 'shadow', 'off'], true)) {
            return ['state' => $setting, 'why' => "COMM_FLOOR is set to {$setting} on this server."];
        }

        $host = strtolower(trim((string) $requestHost));

        if ($host === '') {
            return [
                'state' => 'shadow',
                'why' => 'This run has no web address to judge by, so the floor only records what it would hold. Set COMM_FLOOR=enforce on a developer machine.',
            ];
        }

        if (self::isDeveloperHost($host)) {
            return ['state' => 'enforce', 'why' => "This server is being reached as {$host}, a developer address."];
        }

        return ['state' => 'shadow', 'why' => "This server is reached through the public address {$host}, so the floor only records what it would hold."];
    }

    public static function isDeveloperHost(string $host): bool
    {
        $host = strtolower(trim($host));
        $host = trim($host, '[]');

        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.test')) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            // a private or reserved address (127.x, 10.x, 172.16-31.x, 192.168.x, 169.254.x, ::1, fc00::/7 ...) is a machine on somebody's own network
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }

        return false;
    }
}
