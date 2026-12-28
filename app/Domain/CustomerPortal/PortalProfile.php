<?php

namespace App\Domain\CustomerPortal;

use App\Domain\CustomerPortal\Auth\PortalSession;
use Illuminate\Support\Facades\DB;

/** The words about who is who: the signed-in contact, their organisation and the supplier whose portal this is. */
final class PortalProfile
{
    /** The supplier's name: what Organisation Profile holds, else the organisation's registered name. */
    public static function supplierName(int $tenant): string
    {
        try {
            $name = trim((string) DB::table('institute_detail')->where('sub_institute_id', $tenant)->value('organization_name'));
        } catch (\Illuminate\Database\QueryException) {
            // A host without the Organisation Profile table still has a name below (App\Domain\AI\Templates\OrganisationBranding reads it the same way).
            $name = '';
        }

        if ($name === '') {
            $name = trim((string) DB::table('school_setup')->where('id', $tenant)->value('SchoolName'));
        }

        return $name !== '' ? $name : 'your supplier';
    }

    public static function organizationName(int $tenant, int $organizationId): ?string
    {
        return DB::table('crm_organizations')->where('sub_institute_id', $tenant)->where('id', $organizationId)->whereNull('deleted_at')->value('name');
    }

    public static function personName(object $contact): string
    {
        return trim(trim((string) ($contact->first_name ?? '')) . ' ' . trim((string) ($contact->last_name ?? '')));
    }

    /** The `me` shape of the contract (section 5). */
    public static function me(PortalSession $session): array
    {
        return self::describe($session->account, $session->contact);
    }

    public static function describe(object $account, object $contact): array
    {
        $tenant = (int) $account->sub_institute_id;

        return [
            'contact' => [
                'name' => self::personName($contact),
                'email' => $contact->email,
                'mobile' => $contact->mobile,
            ],
            'organization' => [
                'id' => (string) $account->organization_id,
                'name' => self::organizationName($tenant, (int) $account->organization_id),
            ],
            'supplier' => ['name' => self::supplierName($tenant)],
            'permissions' => [
                'billing' => (int) $account->perm_billing === 1,
                'tickets' => (int) $account->perm_tickets === 1,
            ],
        ];
    }

    /** What a password may not be: the person's name, e-mail, mobile and their supplier's name (section 3). */
    public static function passwordContext(object $account, object $contact): array
    {
        $first = trim((string) ($contact->first_name ?? ''));
        $last = trim((string) ($contact->last_name ?? ''));
        $email = (string) ($account->login_email ?: $contact->email);
        $mobile = preg_replace('/\D+/', '', (string) ($account->login_mobile ?: $contact->mobile)) ?? '';

        return [
            $first,
            $last,
            $first . $last,
            $last . $first,
            $email,
            explode('@', $email)[0],
            $mobile,
            substr($mobile, -10),
            self::supplierName((int) $account->sub_institute_id),
        ];
    }
}
