<?php

namespace App\Domain\CustomerPortal\Auth;

use App\Domain\CustomerPortal\PortalMail;
use App\Domain\CustomerPortal\PortalProfile;
use Illuminate\Support\Facades\DB;

/**
 * What an invitation or password-reset link does (docs/customer-portal/CONTRACT.md section 3): it opens one account, once, to choose a password. An invitation
 * link works on an account that is still invited, a reset link on an active one, and either only while the account still belongs to its contact.
 */
final class PortalLinks
{
    public const BAD_LINK = 'This link is not valid or has expired. Ask for a new one.';

    private const MOST_ACCOUNTS = 5;

    /**
     * The account a link may still open, or null (unknown, used, expired, replaced, or the account is not in the state the link was made for).
     *
     * @return array{link: object, account: object, contact: object}|null
     */
    public static function open(string $token): ?array
    {
        $link = PortalTokens::findLink($token);

        if (! $link) {
            return null;
        }

        $account = PortalAccounts::find((int) $link->sub_institute_id, (int) $link->account_id);
        $wanted = $link->kind === PortalTokens::INVITE ? PortalAccounts::INVITED : PortalAccounts::ACTIVE;

        if (! $account || $account->status !== $wanted) {
            return null;
        }

        $contact = PortalAccounts::verify($account);

        if ($contact === null || PortalAccounts::barred($account)) {
            return null;
        }

        return ['link' => $link, 'account' => $account, 'contact' => $contact];
    }

    /**
     * Sets the password chosen through a link. The link is spent only when the password is accepted, so a person who picks a refused one tries again with the same
     * link. Everyone who was signed in to the account is signed out.
     *
     * @param  array{link: object, account: object, contact: object}  $opened  what open() returned
     * @return array{problem: ?string, account: ?object}
     */
    public static function setPassword(array $opened, string $password): array
    {
        ['link' => $link, 'account' => $account, 'contact' => $contact] = $opened;

        $problem = PortalPasswords::problemFor($account, $password, PortalProfile::passwordContext($account, $contact));

        if ($problem !== null) {
            return ['problem' => $problem, 'account' => null];
        }

        $tenant = (int) $account->sub_institute_id;
        $hash = PortalPasswords::hash($password);

        $spent = DB::transaction(function () use ($link, $account, $tenant, $hash) {
            if (! PortalTokens::consume((int) $link->id)) {
                return false;
            }

            DB::table('crm_portal_accounts')->where('sub_institute_id', $tenant)->where('id', $account->id)->update([
                'password_hash' => $hash,
                'status' => PortalAccounts::ACTIVE,
                'status_reason' => null,
                'activated_at' => $account->activated_at ?? now(),
                'password_changed_at' => now(),
                'failed_attempts' => 0,
                'locked_until' => null,
                'updated_at' => now(),
            ]);
            PortalTokens::revokeLinks($tenant, (int) $account->id);
            PortalTokens::endSessions($tenant, (int) $account->id);

            return true;
        });

        if (! $spent) {
            return ['problem' => self::BAD_LINK, 'account' => null];
        }

        // A new password ends a lock on the logins of the account.
        foreach (array_filter([$account->login_email, $account->login_mobile]) as $login) {
            PortalThrottle::clear($login);
        }

        return ['problem' => null, 'account' => PortalAccounts::find($tenant, (int) $account->id)];
    }

    /**
     * "I forgot my password": a one-hour link to the e-mail of every account that uses this login. The caller answers the same whatever happens here, and runs it
     * after the answer has gone out, so neither the words nor the time taken say whether an account exists. Demo accounts and accounts without an e-mail get
     * nothing.
     *
     * @param  array{0: string, 1: string}  $login  LoginId::fromInput() of what was typed
     */
    public static function sendResets(array $login): void
    {
        $accounts = DB::table('crm_portal_accounts')->where($login[0], $login[1])->where('status', PortalAccounts::ACTIVE)->orderBy('id')->limit(self::MOST_ACCOUNTS)->get();

        foreach ($accounts as $account) {
            $tenant = (int) $account->sub_institute_id;

            if ((int) $account->is_demo === 1 || (string) $account->login_email === '' || ! PortalMail::canSend($tenant)) {
                continue;
            }

            $contact = PortalAccounts::verify($account);

            if ($contact === null || PortalAccounts::barred($account)) {
                continue;
            }

            $hours = (int) config('portal.links.reset_hours', 1);
            $link = PortalTokens::issueLink($account, PortalTokens::RESET, $hours);
            $url = rtrim((string) config('portal.url'), '/') . '/portal/activate?token=' . $link['token'];

            PortalMail::reset($tenant, (string) $account->login_email, PortalProfile::personName($contact), PortalProfile::supplierName($tenant), $url, $hours);
        }
    }
}
