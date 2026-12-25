<?php

namespace App\Domain\CustomerPortal\Auth;

use Illuminate\Support\Facades\DB;

/**
 * A portal account belongs to ONE contact of ONE organisation and is only worth what that contact still is (docs/customer-portal/CONTRACT.md section 3): on every
 * use it is checked against the contact, and a contact that was removed, moved to another organisation or given another e-mail or mobile suspends it.
 */
final class PortalAccounts
{
    public const INVITED = 'invited';

    public const ACTIVE = 'active';

    public const SUSPENDED = 'suspended';

    public const REVOKED = 'revoked';

    private const TABLE = 'crm_portal_accounts';

    public static function find(int $tenant, int $accountId): ?object
    {
        return DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('id', $accountId)->first();
    }

    public static function forContact(int $tenant, int $contactId): ?object
    {
        return DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('contact_id', $contactId)->first();
    }

    /** The live contact, or null (removed, or another tenant's). */
    public static function contact(int $tenant, int $contactId): ?object
    {
        return DB::table('crm_contacts')->where('sub_institute_id', $tenant)->where('id', $contactId)->whereNull('deleted_at')->first();
    }

    /** Why the account no longer belongs to its contact, or null when it still does. Reads only. */
    public static function mismatch(object $account, ?object $contact): ?string
    {
        if ($contact === null) {
            return 'The contact was removed.';
        }

        if ((int) $contact->organization_id !== (int) $account->organization_id) {
            return 'The contact moved to another organisation.';
        }

        if ((string) $account->login_email !== '' && LoginId::email($contact->email) !== $account->login_email) {
            return 'The contact\'s e-mail address changed.';
        }

        if ((string) $account->login_mobile !== '' && LoginId::mobile($contact->mobile) !== $account->login_mobile) {
            return 'The contact\'s mobile number changed.';
        }

        return null;
    }

    /** The check the contract asks for on every use. Returns the contact when the account still stands for it; otherwise suspends the account and answers null. */
    public static function verify(object $account): ?object
    {
        $contact = self::contact((int) $account->sub_institute_id, (int) $account->contact_id);
        $why = self::mismatch($account, $contact);

        if ($why === null) {
            return $contact;
        }

        if (in_array($account->status, [self::INVITED, self::ACTIVE], true)) {
            self::suspend($account, $why);
        }

        return null;
    }

    /**
     * Reasons an otherwise good account may not be used right now. Nothing is written: taking the organisation out of the recycle bin, or listing the tenant for demo
     * accounts again, lets the person back in.
     */
    public static function barred(object $account): bool
    {
        if ((int) $account->is_demo === 1 && ! self::demoTenant((int) $account->sub_institute_id)) {
            return true;
        }

        return ! DB::table('crm_organizations')->where('sub_institute_id', $account->sub_institute_id)->where('id', $account->organization_id)->whereNull('deleted_at')->exists();
    }

    public static function demoTenant(int $tenant): bool
    {
        return in_array($tenant, (array) config('portal.demo_tenants', []), true);
    }

    /** The account stops working, and everyone signed in with it is signed out. */
    public static function suspend(object $account, string $reason): void
    {
        DB::table(self::TABLE)->where('sub_institute_id', $account->sub_institute_id)->where('id', $account->id)->update([
            'status' => self::SUSPENDED,
            'status_reason' => mb_substr($reason, 0, 191),
            'updated_at' => now(),
        ]);
        PortalTokens::endSessions((int) $account->sub_institute_id, (int) $account->id);
        PortalTokens::revokeLinks((int) $account->sub_institute_id, (int) $account->id);
    }

    /** Staff take the access away: the password is destroyed, every session and unused link ends. */
    public static function revoke(object $account, string $reason): void
    {
        DB::table(self::TABLE)->where('sub_institute_id', $account->sub_institute_id)->where('id', $account->id)->update([
            'status' => self::REVOKED,
            'status_reason' => mb_substr($reason, 0, 191),
            'password_hash' => null,
            'failed_attempts' => 0,
            'locked_until' => null,
            'updated_at' => now(),
        ]);
        PortalTokens::endSessions((int) $account->sub_institute_id, (int) $account->id);
        PortalTokens::revokeLinks((int) $account->sub_institute_id, (int) $account->id);
    }
}
