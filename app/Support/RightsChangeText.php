<?php

namespace App\Support;

/**
 * THE AUDIT SCREEN'S "DETAIL" FOR A `rights.changed` EVENT, IN WORDS (RP-004, 14 Dec 2026).
 *
 * The event carries a JSON payload (what kind of change, which role, how many screens were granted and removed, up to 40 of their names). Settings > Audit printed that
 * string as it is, clipped to two lines, so an administrator who wanted to know who changed a role read `{"kind":"matrix_saved","profile_id":123,"profile_name":"HR","actor_name":...`
 * and never got to the part that matters. This turns the payload into one sentence. Nothing stored changes: the audit table still holds the exact payload, only what the
 * endpoint hands the screen is a sentence, and anything it does not recognise is returned exactly as it was stored.
 */
final class RightsChangeText
{
    /** How many screen names a sentence spells out before it says "and N more". */
    private const SHOWN = 5;

    public static function describe(?string $stored): ?string
    {
        $payload = is_string($stored) ? json_decode($stored, true) : null;

        if (! is_array($payload) || ! isset($payload['kind']) || ! is_string($payload['kind'])) {
            return $stored;
        }

        $role = '"' . trim((string) ($payload['profile_name'] ?? '')) . '"';

        switch ($payload['kind']) {
            case 'matrix_saved':
                $parts = array_values(array_filter([
                    self::part('granted', (int) ($payload['granted_count'] ?? 0), (array) ($payload['granted'] ?? [])),
                    self::part('removed', (int) ($payload['revoked_count'] ?? 0), (array) ($payload['revoked'] ?? [])),
                    ((int) ($payload['modified_count'] ?? 0)) > 0 ? self::modified((int) $payload['modified_count']) : null,
                ]));

                return 'Saved the permissions of ' . $role . ': ' . ($parts === [] ? 'no change' : implode('; ', $parts)) . '.';

            case 'role_created':
                return 'Created the role ' . $role . '.';

            case 'role_updated':
                if (isset($payload['old_name'], $payload['new_name'])) {
                    return 'Renamed the role "' . $payload['old_name'] . '" to "' . $payload['new_name'] . '".';
                }

                return 'Changed the description of the role ' . $role . '.';

            case 'role_deleted':
                return 'Deleted the role ' . $role . '.';

            default:
                return $stored;
        }
    }

    /** "granted 2 screens (A, B)" - the count is exact, the names are the first few the event kept. */
    private static function part(string $verb, int $count, array $names): ?string
    {
        if ($count <= 0) {
            return null;
        }

        $names = array_values(array_filter(array_map('strval', $names), fn ($name) => $name !== ''));
        $shown = array_slice($names, 0, self::SHOWN);
        $more = $count - count($shown);

        $list = $shown === [] ? '' : ' (' . implode(', ', $shown) . ($more > 0 ? ' and ' . $more . ' more' : '') . ')';

        return $verb . ' ' . $count . ' ' . ($count === 1 ? 'screen' : 'screens') . $list;
    }

    private static function modified(int $count): string
    {
        return 'changed what it may do on ' . $count . ' ' . ($count === 1 ? 'screen' : 'screens');
    }
}
