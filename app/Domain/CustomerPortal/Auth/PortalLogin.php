<?php

namespace App\Domain\CustomerPortal\Auth;

use App\Domain\CustomerPortal\PortalProfile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Signing in with a login and a password (docs/customer-portal/CONTRACT.md sections 3 and 5). One login may belong to accounts at several suppliers (the same
 * person is a customer of two of them): the password is tried against each, and when it opens more than one the person is asked which.
 *
 * Nothing here says whether an account exists. A login with no account costs one hashing of the same kind as a wrong password, the answers are the same, and the
 * lock works on what was typed.
 */
final class PortalLogin
{
    public const OK = 'ok';

    public const CHOOSE = 'choose';

    public const FAILED = 'failed';

    public const LOCKED = 'locked';

    private const CHOOSE_PURPOSE = 'portal-choose';

    private const CHOOSE_MINUTES = 5;

    /** A login never belongs to more accounts than this; a bound so that one request cannot be made to hash without end. */
    private const MOST_ACCOUNTS = 5;

    /**
     * @param  array{0: string, 1: string}|null  $login  LoginId::fromInput() of what was typed
     * @return array{result: string, account?: object, contact?: object, chooseToken?: string, choices?: list<array<string, mixed>>}
     */
    public static function attempt(?array $login, string $password, string $typed): array
    {
        $accounts = $login === null ? collect() : DB::table('crm_portal_accounts')->where($login[0], $login[1])->orderBy('id')->limit(self::MOST_ACCOUNTS)->get();

        $matches = [];
        $wrong = [];

        foreach ($accounts as $account) {
            // Hashed even while the account is locked, and answered like any other wrong password: a locked account that answered faster, or with its own words,
            // would tell a stranger that the login belongs to someone. "Locked" is said only about what was typed (PortalThrottle), account or not.
            $right = PortalPasswords::check($password, $account->status === PortalAccounts::ACTIVE ? $account->password_hash : null);

            if (self::isLocked($account)) {
                continue;
            }

            if (! $right) {
                $wrong[] = $account;

                continue;
            }

            $contact = PortalAccounts::verify($account);

            if ($contact !== null && ! PortalAccounts::barred($account)) {
                $matches[] = ['account' => $account, 'contact' => $contact];
            }
        }

        if ($accounts->isEmpty()) {
            PortalPasswords::check($password, null);
        }

        if ($matches === []) {
            PortalThrottle::wrong($typed);
            foreach ($wrong as $account) {
                self::countWrong($account);
            }

            return ['result' => PortalThrottle::locked($typed) ? self::LOCKED : self::FAILED];
        }

        PortalThrottle::clear($typed);

        if (count($matches) === 1) {
            return ['result' => self::OK] + $matches[0];
        }

        return ['result' => self::CHOOSE] + self::offer($matches);
    }

    /**
     * The account the person picked from the choices of attempt(), or null when the offer is not ours, is old, was used already or no longer stands. The offer
     * is encrypted and carries the account ids and a fingerprint of each password, so it cannot be altered and a changed password ends it.
     */
    public static function choose(string $chooseToken, string $key): ?array
    {
        try {
            $offer = json_decode(Crypt::decryptString($chooseToken), true, 8, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        if (! is_array($offer) || ($offer['p'] ?? null) !== self::CHOOSE_PURPOSE || (int) ($offer['exp'] ?? 0) < now()->getTimestamp()) {
            return null;
        }

        $pick = $offer['a'][$key] ?? null;

        if (! is_array($pick) || ! isset($pick['id'], $pick['f'], $offer['n']) || ! Cache::add('portal:choose:' . $offer['n'], true, self::CHOOSE_MINUTES * 60)) {
            return null;
        }

        $account = DB::table('crm_portal_accounts')->where('id', (int) $pick['id'])->first();

        if (! $account || $account->status !== PortalAccounts::ACTIVE || ! hash_equals((string) $pick['f'], self::fingerprint($account)) || self::isLocked($account)) {
            return null;
        }

        $contact = PortalAccounts::verify($account);

        if ($contact === null || PortalAccounts::barred($account)) {
            return null;
        }

        return ['account' => $account, 'contact' => $contact];
    }

    /** A fresh session for an account whose holder has just proved who they are: the counters start again. */
    public static function signIn(object $account, object $contact, ?string $ip, ?string $userAgent): array
    {
        DB::table('crm_portal_accounts')->where('sub_institute_id', $account->sub_institute_id)->where('id', $account->id)
            ->update(['failed_attempts' => 0, 'locked_until' => null, 'last_login_at' => now(), 'updated_at' => now()]);

        $session = PortalTokens::startSession($account, $ip, $userAgent);

        return [
            'token' => $session['token'],
            'expiresAt' => $session['expiresAt']->toIso8601String(),
            'me' => PortalProfile::describe($account, $contact),
        ];
    }

    public static function isLocked(object $account): bool
    {
        return $account->locked_until !== null && Carbon::parse($account->locked_until)->isFuture();
    }

    /** One wrong password against this account: after the configured number of them it is locked for the configured minutes, whichever login was typed. */
    public static function countWrong(object $account): void
    {
        $query = DB::table('crm_portal_accounts')->where('sub_institute_id', $account->sub_institute_id)->where('id', $account->id);
        (clone $query)->update(['failed_attempts' => DB::raw('failed_attempts + 1'), 'updated_at' => now()]);

        if ((int) (clone $query)->value('failed_attempts') >= (int) config('portal.lockout.attempts', 10)) {
            $query->update(['failed_attempts' => 0, 'locked_until' => now()->addMinutes((int) config('portal.lockout.minutes', 15))]);
        }
    }

    /** @param list<array{account: object, contact: object}> $matches */
    private static function offer(array $matches): array
    {
        $entries = [];
        $choices = [];

        foreach ($matches as $i => $match) {
            $key = (string) ($i + 1);
            $account = $match['account'];
            $entries[$key] = ['id' => (int) $account->id, 'f' => self::fingerprint($account)];
            $choices[] = [
                'key' => $key,
                'supplierName' => PortalProfile::supplierName((int) $account->sub_institute_id),
                'organizationName' => PortalProfile::organizationName((int) $account->sub_institute_id, (int) $account->organization_id),
            ];
        }

        return [
            'chooseToken' => Crypt::encryptString(json_encode([
                'p' => self::CHOOSE_PURPOSE,
                'n' => Str::random(32),
                'exp' => now()->addMinutes(self::CHOOSE_MINUTES)->getTimestamp(),
                'a' => $entries,
            ], JSON_THROW_ON_ERROR)),
            'choices' => $choices,
        ];
    }

    private static function fingerprint(object $account): string
    {
        return hash('sha256', (string) $account->password_hash);
    }
}
