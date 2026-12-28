<?php

namespace App\Domain\CustomerPortal\Auth;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Every secret the portal hands out: invitation links, password-reset links and sessions (crm_portal_tokens). 32 random bytes each, and only the SHA-256 of
 * them is stored, so reading the table gives nobody a way in. A link works once and a new one replaces the unused ones; a session ends after a while of not
 * being used and at the latest after its absolute life (docs/customer-portal/CONTRACT.md section 3).
 *
 * These are NOT Sanctum tokens on purpose: many places in this application accept any Sanctum token, whoever owns it.
 */
final class PortalTokens
{
    public const INVITE = 'invite';

    public const RESET = 'reset';

    public const SESSION = 'session';

    private const TABLE = 'crm_portal_tokens';

    public static function generate(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /** Whether it has the shape of a token this class makes: anything else (a Sanctum token "12|abc", a JWT) is not even looked up. */
    public static function wellFormed(string $plain): bool
    {
        return preg_match('/\A[0-9a-f]{64}\z/', $plain) === 1;
    }

    // ── invitation and reset links ──────────────────────────────────────────

    /**
     * A new link for one account. The unused links made before it stop working.
     *
     * @return array{token: string, expiresAt: Carbon}
     */
    public static function issueLink(object $account, string $kind, int $hours, ?int $createdBy = null): array
    {
        self::revokeLinks((int) $account->sub_institute_id, (int) $account->id);

        $plain = self::generate();
        $expires = now()->addHours($hours);

        self::insert($account, $kind, $plain, $expires, ['created_by' => $createdBy]);

        return ['token' => $plain, 'expiresAt' => $expires];
    }

    /** The unused, unexpired link this token names, or null. */
    public static function findLink(string $plain): ?object
    {
        if (! self::wellFormed($plain)) {
            return null;
        }

        return DB::table(self::TABLE)
            ->where('token_hash', self::hash($plain))
            ->whereIn('kind', [self::INVITE, self::RESET])
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->first();
    }

    /** Spends a link. The update names "not used yet", so two requests with the same link cannot both pass. */
    public static function consume(int $id): bool
    {
        return DB::table(self::TABLE)->where('id', $id)->whereNull('used_at')->where('expires_at', '>', now())
            ->update(['used_at' => now(), 'updated_at' => now()]) === 1;
    }

    // ── sessions ────────────────────────────────────────────────────────────

    /** @return array{token: string, expiresAt: Carbon} */
    public static function startSession(object $account, ?string $ip, ?string $userAgent): array
    {
        // Housekeeping: a person who signs in often must not leave dead rows behind for ever.
        DB::table(self::TABLE)->where('sub_institute_id', $account->sub_institute_id)->where('account_id', $account->id)->where('expires_at', '<', now())->delete();

        $plain = self::generate();
        $expires = now()->addHours((int) config('portal.session.absolute_hours', 336));

        self::insert($account, self::SESSION, $plain, $expires, [
            'last_used_at' => now(),
            'ip' => $ip === null ? null : mb_substr($ip, 0, 45),
            'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 191),
        ]);

        return ['token' => $plain, 'expiresAt' => $expires];
    }

    /** The live session this bearer token names, or null: unknown, ended, past its absolute life, or not used for too long (then it is removed). */
    public static function findSession(string $plain): ?object
    {
        if (! self::wellFormed($plain)) {
            return null;
        }

        $row = DB::table(self::TABLE)
            ->where('token_hash', self::hash($plain))
            ->where('kind', self::SESSION)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->first();

        if (! $row) {
            return null;
        }

        $lastUse = Carbon::parse($row->last_used_at ?? $row->created_at);

        if ($lastUse->addHours((int) config('portal.session.idle_hours', 72))->isPast()) {
            self::endSession((int) $row->sub_institute_id, (int) $row->id);

            return null;
        }

        return $row;
    }

    /** Remember that the session is in use. Written at most once a minute. */
    public static function touch(object $session): void
    {
        if ($session->last_used_at !== null && Carbon::parse($session->last_used_at)->gt(now()->subMinute())) {
            return;
        }

        DB::table(self::TABLE)->where('id', $session->id)->update(['last_used_at' => now(), 'updated_at' => now()]);
    }

    public static function endSession(int $tenant, int $tokenId): void
    {
        DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('id', $tokenId)->where('kind', self::SESSION)->delete();
    }

    /** Signs the person out everywhere, except (optionally) the session they are using right now. */
    public static function endSessions(int $tenant, int $accountId, ?int $keepTokenId = null): void
    {
        DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('account_id', $accountId)->where('kind', self::SESSION)
            ->when($keepTokenId !== null, fn ($q) => $q->where('id', '!=', $keepTokenId))
            ->delete();
    }

    /** Unused invitation and reset links stop working. Used ones stay as the record of what happened. */
    public static function revokeLinks(int $tenant, int $accountId): void
    {
        DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('account_id', $accountId)
            ->whereIn('kind', [self::INVITE, self::RESET])->whereNull('used_at')->delete();
    }

    private static function insert(object $account, string $kind, string $plain, Carbon $expires, array $more = []): void
    {
        DB::table(self::TABLE)->insert($more + [
            'sub_institute_id' => (int) $account->sub_institute_id,
            'account_id' => (int) $account->id,
            'kind' => $kind,
            'token_hash' => self::hash($plain),
            'expires_at' => $expires,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
