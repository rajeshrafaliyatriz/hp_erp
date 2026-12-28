<?php

namespace App\Services\Talent;

use Carbon\CarbonImmutable;

/**
 * THE GUEST'S SESSION: what the page holds after a correct ID and passcode (Talent interviewer programme, wave 3, 26 Dec 2026, slice S5).
 *
 * A short string the server SIGNS and nobody can make: `v1.<participant id>.<fragment of the nonce>.<expires, unix seconds>.<signature>`. The signature is HMAC-SHA256 over the four parts with
 * a key derived from the application key (and another domain than the passcode's, so one can never stand in for the other). There is NO TABLE: whether the session is still good is decided on
 * every call from the guest's row.
 *   - it is BOUND to the participant and to a fragment of the passcode nonce, so "Make new details" (a new nonce) ends every session at once;
 *   - "Switch off" (`access_revoked_at`), an access that ran out, a cancelled interview and a guest taken off the panel end it at once too (InterviewGuestLinks::stillLive checks the row each time);
 *   - it lives about two hours (MINUTES) and is not renewed: after that the page asks for the ID and passcode again (a draft is saved on the server as it is typed).
 *
 * WHERE IT TRAVELS: in the BODY of a POST (field `session`). Never in a URL, never in a header that is logged, never in a cookie, and the controller reads it from the body only (a `?session=` in
 * the address is ignored). The field is NOT called `token`: other middleware reads `token` from the request as a bearer token.
 */
final class InterviewGuestSession
{
    /** About two hours. */
    public const MINUTES = 120;

    private const VERSION = 'v1';

    /**
     * A new session for a guest who has just given the right details.
     *
     * @return array{session: string, expires_at: string}
     */
    public static function issue(object $participant, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('UTC');
        $expires = $now->addMinutes(self::MINUTES);
        $body = self::VERSION . '.' . (int) $participant->id . '.' . self::fragmentOf((string) $participant->passcode_nonce) . '.' . $expires->getTimestamp();

        return ['session' => $body . '.' . self::sign($body), 'expires_at' => $expires->toIso8601String()];
    }

    /**
     * What a session says, if it is ours and has not run out: the participant id and the nonce fragment it was made for. Null for anything else (a wrong shape, a forged or cut signature, an
     * old version, a time that has passed). Whether the guest is STILL allowed in is InterviewGuestLinks::stillLive's question, not this one's.
     *
     * @return array{participant_id: int, fragment: string}|null
     */
    public static function read(mixed $session, ?CarbonImmutable $now = null): ?array
    {
        if (! is_string($session) || strlen($session) > 200) {
            return null;
        }

        $parts = explode('.', $session);

        if (count($parts) !== 5 || $parts[0] !== self::VERSION || ! ctype_digit($parts[1]) || ! ctype_digit($parts[3]) || $parts[2] === '' || strspn($parts[2], '0123456789abcdef') !== strlen($parts[2])) {
            return null;
        }

        $body = implode('.', array_slice($parts, 0, 4));

        try {
            $signature = self::sign($body);
        } catch (\RuntimeException) {
            // no application key on this host: nothing it could have signed is good, and the door answers its one refusal
            return null;
        }

        if (! hash_equals($signature, $parts[4])) {
            return null;
        }

        if ((int) $parts[3] <= ($now ?? CarbonImmutable::now('UTC'))->getTimestamp()) {
            return null;
        }

        return ['participant_id' => (int) $parts[1], 'fragment' => $parts[2]];
    }

    /** The part of the nonce a session carries: enough to notice that the nonce changed, not enough to be worth anything on its own. */
    public static function fragmentOf(string $nonce): string
    {
        return substr(hash('sha256', 'iv-nonce|' . $nonce), 0, 12);
    }

    /** The participant id a session names, WITHOUT checking its signature: only for a throttle key (an attacker who forges one only uses up their own address's allowance). */
    public static function participantHint(mixed $session): ?int
    {
        if (! is_string($session) || strlen($session) > 200) {
            return null;
        }

        $parts = explode('.', $session);

        return count($parts) === 5 && ctype_digit($parts[1]) && strlen($parts[1]) <= 12 ? (int) $parts[1] : null;
    }

    private static function sign(string $body): string
    {
        $key = (string) config('app.key');

        if ($key === '') {
            throw new \RuntimeException('The application key is not set, so guest sessions cannot be signed.');
        }

        $subKey = hash_hmac('sha256', 'iv-guest-session', $key, true);

        return rtrim(strtr(base64_encode(hash_hmac('sha256', $body, $subKey, true)), '+/', '-_'), '=');
    }
}
