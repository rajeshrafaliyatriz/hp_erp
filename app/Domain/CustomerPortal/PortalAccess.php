<?php

namespace App\Domain\CustomerPortal;

use App\Domain\CustomerPortal\Auth\LoginId;
use App\Domain\CustomerPortal\Auth\PortalAccounts;
use App\Domain\CustomerPortal\Auth\PortalTokens;
use App\Support\MailGate;
use App\Support\TaskManagement\ApiTime;
use Illuminate\Support\Facades\DB;

/**
 * The staff side of portal access (docs/customer-portal/CONTRACT.md sections 3 and 4.3): who of an organisation's contacts may sign in, the invitation links, and
 * taking access away. One account per contact; a login e-mail or mobile belongs to one account of a tenant at a time.
 */
final class PortalAccess
{
    private const TABLE = 'crm_portal_accounts';

    private const USABLE = [PortalAccounts::INVITED, PortalAccounts::ACTIVE];

    /** @return array{emailAllowed: bool, portalUrlConfigured: bool, contacts: list<array<string, mixed>>} */
    public static function overview(int $tenant, int $organizationId): array
    {
        $contacts = self::contactsOf($tenant, $organizationId);
        $accounts = DB::table(self::TABLE)->where('sub_institute_id', $tenant)->whereIn('contact_id', $contacts->pluck('id')->all())->get()->keyBy('contact_id');

        return [
            'emailAllowed' => MailGate::allowedForTenant($tenant),
            'portalUrlConfigured' => config('portal.url') !== null,
            'contacts' => $contacts->map(function (object $contact) use ($tenant, $accounts) {
                $account = $accounts->get($contact->id);
                $why = self::blockedReason($tenant, $contact);

                return [
                    'contactId' => (string) $contact->id,
                    'name' => PortalProfile::personName($contact),
                    'email' => $contact->email,
                    'mobile' => $contact->mobile,
                    'isPrimary' => (int) $contact->is_primary === 1,
                    'canInvite' => $why === null,
                    'blockedReason' => $why,
                    'account' => $account ? self::resource($account, $contact) : null,
                ];
            })->all(),
        ];
    }

    /**
     * An invitation (or, for someone who already signs in, a new password link) for one contact.
     *
     * @return array{ok: bool, message: string, data?: array<string, mixed>}
     */
    public static function invite(int $tenant, object $contact, bool $byEmail, int $staffId): array
    {
        if (($why = self::blockedReason($tenant, $contact)) !== null) {
            return ['ok' => false, 'message' => $why];
        }

        [$account, $kind, $mobileHeld] = DB::transaction(fn () => self::prepare($tenant, $contact, $staffId));

        $hours = (int) config('portal.links.invite_hours', 72);
        $link = PortalTokens::issueLink($account, $kind, $hours, $staffId);
        $path = '/portal/activate?token=' . $link['token'];
        $url = config('portal.url') === null ? null : rtrim((string) config('portal.url'), '/') . $path;

        $emailed = false;
        $problem = null;
        if ($byEmail) {
            $to = (string) ($account->login_email ?: LoginId::email($contact->email));
            $problem = match (true) {
                $to === '' => 'the contact has no e-mail address',
                $url === null => 'the portal has no web address yet (PORTAL_URL)',
                ! MailGate::allowedForTenant($tenant) => 'outbound e-mail is switched off for this organisation',
                default => null,
            };
            if ($problem === null) {
                $emailed = PortalMail::invite($tenant, $to, PortalProfile::personName($contact), PortalProfile::supplierName($tenant), $url, $hours, $kind);
                $problem = $emailed ? null : 'the mail server did not accept it';
            }
        }

        $message = match (true) {
            $emailed => $kind === PortalTokens::RESET ? 'A password link was e-mailed.' : 'The invitation was e-mailed.',
            $byEmail => "The link was created but not e-mailed: {$problem}. Copy it to the customer.",
            default => 'The link was created. Copy it to the customer.',
        };
        if ($mobileHeld) {
            $message .= ' They sign in with their e-mail: the mobile number is used by another account.';
        }

        return ['ok' => true, 'message' => $message, 'data' => [
            'activationPath' => $path,
            'activationUrl' => $url,
            'emailed' => $emailed,
            'expiresAt' => ApiTime::iso($link['expiresAt']),
            'kind' => $kind,
        ]];
    }

    /**
     * Invitations for every contact of an organisation that does not sign in yet. A contact whose access was taken away is left out (invite them on their own to
     * give it back), and one who opted out of e-mail gets a link to copy, never a bulk e-mail.
     *
     * @return list<array<string, mixed>>
     */
    public static function inviteAll(int $tenant, int $organizationId, bool $byEmail, int $staffId): array
    {
        $results = [];

        foreach (self::contactsOf($tenant, $organizationId) as $contact) {
            $account = PortalAccounts::forContact($tenant, (int) $contact->id);

            // Everyone with an active account already has access, a demonstration login included (invite one of those on their own to replace it).
            if ($account && $account->status === PortalAccounts::ACTIVE && PortalAccounts::mismatch($account, $contact) === null) {
                continue;
            }

            $result = ['contactId' => (string) $contact->id, 'name' => PortalProfile::personName($contact), 'ok' => false, 'reason' => null,
                'activationPath' => null, 'activationUrl' => null, 'emailed' => false];

            if ($account && $account->status === PortalAccounts::REVOKED) {
                $results[] = ['reason' => 'Access was removed for this contact. Invite them on their own to give it back.'] + $result;

                continue;
            }

            $optedOut = $byEmail && (int) ($contact->email_opt_out ?? 0) === 1;
            $sent = self::invite($tenant, $contact, $byEmail && ! $optedOut, $staffId);

            $results[] = $sent['ok']
                ? ['ok' => true, 'reason' => $optedOut ? 'The contact opted out of e-mail: copy the link to them.' : ($byEmail && ! $sent['data']['emailed'] ? $sent['message'] : null),
                    'activationPath' => $sent['data']['activationPath'], 'activationUrl' => $sent['data']['activationUrl'], 'emailed' => $sent['data']['emailed']] + $result
                : ['reason' => $sent['message']] + $result;
        }

        return $results;
    }

    /** @param array{perm_billing?: int, perm_tickets?: int} $changes @return array<string, mixed>|null null when the contact has no account */
    public static function permissions(int $tenant, object $contact, array $changes): ?array
    {
        $account = PortalAccounts::forContact($tenant, (int) $contact->id);

        if (! $account) {
            return null;
        }

        DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('id', $account->id)->update($changes + ['updated_at' => now()]);

        return self::resource(PortalAccounts::find($tenant, (int) $account->id), $contact);
    }

    /** Takes the access of a contact away (also of one that was removed since). False when the contact never had an account. */
    public static function revoke(int $tenant, int $contactId): bool
    {
        $account = PortalAccounts::forContact($tenant, $contactId);

        if (! $account) {
            return false;
        }

        PortalAccounts::revoke($account, 'Access removed by the team.');

        return true;
    }

    /** Why this contact cannot be invited, or null when it can. */
    public static function blockedReason(int $tenant, object $contact): ?string
    {
        if (! $contact->organization_id || ! DB::table('crm_organizations')->where('sub_institute_id', $tenant)->where('id', $contact->organization_id)->whereNull('deleted_at')->exists()) {
            return 'Link the contact to an organisation first.';
        }

        $email = LoginId::email($contact->email);
        $mobile = LoginId::mobile($contact->mobile);

        if ($email === null && $mobile === null) {
            return 'Add an e-mail address or a mobile number to the contact first.';
        }

        if ($email !== null) {
            return self::heldByAnother($tenant, LoginId::EMAIL, $email, (int) $contact->id) ? 'Another portal account already signs in with this e-mail address.' : null;
        }

        return self::heldByAnother($tenant, LoginId::MOBILE, $mobile, (int) $contact->id) ? 'Another portal account already signs in with this mobile number.' : null;
    }

    /**
     * Makes (or refreshes) the account the link is for. Someone who already signs in keeps their password and gets a reset link; everyone else starts again at
     * "invited" with no password, whatever happened to the account before (suspended, removed, moved, or a demo account).
     *
     * @return array{0: object, 1: string, 2: bool} the account, the kind of link, and whether the mobile number had to be left out
     */
    private static function prepare(int $tenant, object $contact, int $staffId): array
    {
        $contactId = (int) $contact->id;
        $email = LoginId::email($contact->email);
        $mobile = LoginId::mobile($contact->mobile);
        $mobileHeld = $mobile !== null && $email !== null && self::heldByAnother($tenant, LoginId::MOBILE, $mobile, $contactId);
        if ($mobileHeld) {
            $mobile = null;
        }

        if ($email !== null) {
            self::release($tenant, LoginId::EMAIL, $email, $contactId);
        }
        if ($mobile !== null) {
            self::release($tenant, LoginId::MOBILE, $mobile, $contactId);
        }

        $account = PortalAccounts::forContact($tenant, $contactId);
        $values = [
            'organization_id' => (int) $contact->organization_id,
            'login_email' => $email,
            'login_mobile' => $mobile,
            'invited_at' => now(),
            'invited_by' => $staffId,
            'updated_at' => now(),
        ];

        if ($account && self::signsIn($account, $contact)) {
            DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('id', $account->id)->update($values);

            return [PortalAccounts::find($tenant, (int) $account->id), PortalTokens::RESET, $mobileHeld];
        }

        $fresh = $values + ['status' => PortalAccounts::INVITED, 'status_reason' => null, 'password_hash' => null, 'is_demo' => 0, 'failed_attempts' => 0, 'locked_until' => null];

        if ($account) {
            DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('id', $account->id)->update($fresh);
            PortalTokens::endSessions($tenant, (int) $account->id);
            $id = (int) $account->id;
        } else {
            $id = DB::table(self::TABLE)->insertGetId($fresh + ['sub_institute_id' => $tenant, 'contact_id' => $contactId, 'perm_billing' => 1, 'perm_tickets' => 1, 'created_at' => now()]);
        }

        return [PortalAccounts::find($tenant, $id), PortalTokens::INVITE, $mobileHeld];
    }

    /** Whether this account lets this person in today (a demo account is not theirs to keep: an invitation replaces it). */
    private static function signsIn(object $account, object $contact): bool
    {
        return $account->status === PortalAccounts::ACTIVE && (int) $account->is_demo === 0 && PortalAccounts::mismatch($account, $contact) === null;
    }

    /** Is another account that still works signing in with this login? */
    private static function heldByAnother(int $tenant, string $column, string $value, int $contactId): bool
    {
        return DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where($column, $value)->where('contact_id', '!=', $contactId)->whereIn('status', self::USABLE)->get()
            ->contains(fn (object $account) => PortalAccounts::mismatch($account, PortalAccounts::contact($tenant, (int) $account->contact_id)) === null);
    }

    /** Takes a login back from accounts that no longer work (removed, suspended, or their contact changed), so that it can be given to this contact. */
    private static function release(int $tenant, string $column, string $value, int $contactId): void
    {
        $holders = DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where($column, $value)->where('contact_id', '!=', $contactId)->get();

        foreach ($holders as $holder) {
            if (in_array($holder->status, self::USABLE, true)) {
                PortalAccounts::suspend($holder, 'Its login is now used by another contact.');
            }
            DB::table(self::TABLE)->where('sub_institute_id', $tenant)->where('id', $holder->id)->update([$column => null, 'updated_at' => now()]);
        }
    }

    private static function contactsOf(int $tenant, int $organizationId)
    {
        return DB::table('crm_contacts')->where('sub_institute_id', $tenant)->where('organization_id', $organizationId)->whereNull('deleted_at')
            ->orderByDesc('is_primary')->orderBy('first_name')->orderBy('last_name')->orderBy('id')->get();
    }

    /** The `account` of the contract. An account whose contact changed reads as suspended even before anything tried to use it (nothing is written by reading). */
    private static function resource(object $account, ?object $contact): array
    {
        $status = (string) $account->status;
        $reason = $account->status_reason;

        if (in_array($status, self::USABLE, true) && ($why = PortalAccounts::mismatch($account, $contact)) !== null) {
            $status = PortalAccounts::SUSPENDED;
            $reason = $why;
        }

        return [
            'status' => $status,
            'reason' => $reason,
            'invitedAt' => ApiTime::iso($account->invited_at),
            'activatedAt' => ApiTime::iso($account->activated_at),
            'lastLoginAt' => ApiTime::iso($account->last_login_at),
            'permBilling' => (int) $account->perm_billing === 1,
            'permTickets' => (int) $account->perm_tickets === 1,
        ];
    }
}
