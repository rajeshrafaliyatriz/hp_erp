<?php

namespace App\Console\Commands;

use App\Domain\CustomerPortal\Auth\LoginId;
use App\Domain\CustomerPortal\Auth\PortalAccounts;
use App\Domain\CustomerPortal\Auth\PortalPasswords;
use App\Domain\CustomerPortal\Auth\PortalTokens;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * A demonstration login (password "customer") for one contact of an organisation that is listed for demos (PORTAL_DEMO_TENANTS). Such an account works only while
 * the organisation stays listed, so it can never outlive the demonstration on a live system. It sends nothing.
 *
 *   php artisan portal:demo 6 123      (organisation 6, contact 123)
 *
 * A real (not demo) account is never turned into a demo one: that would give a real person a password everybody knows.
 */
class PortalDemo extends Command
{
    protected $signature = 'portal:demo
        {tenant : The organisation (sub_institute_id), listed in PORTAL_DEMO_TENANTS}
        {contact : The contact (crm_contacts id) who gets the demo login}';

    protected $description = 'Give one contact of a demo organisation a Customer Portal login with the password "customer".';

    public function handle(): int
    {
        $tenant = (int) $this->argument('tenant');
        $contactId = (int) $this->argument('contact');

        if (! PortalAccounts::demoTenant($tenant)) {
            return $this->refuse("Organisation {$tenant} is not listed for demo accounts. Add it to PORTAL_DEMO_TENANTS first.");
        }

        $contact = PortalAccounts::contact($tenant, $contactId);
        if (! $contact || ! $contact->organization_id || ! DB::table('crm_organizations')->where('sub_institute_id', $tenant)->where('id', $contact->organization_id)->whereNull('deleted_at')->exists()) {
            return $this->refuse('That contact was not found in this organisation, or has no organisation of their own.');
        }

        $email = LoginId::email($contact->email);
        $mobile = LoginId::mobile($contact->mobile);
        if ($email === null && $mobile === null) {
            return $this->refuse('The contact needs an e-mail address or a mobile number to sign in with.');
        }

        $account = PortalAccounts::forContact($tenant, $contactId);
        if ($account && (int) $account->is_demo !== 1) {
            return $this->refuse('This contact already has a real portal account. Choose another contact for the demonstration.');
        }

        foreach ([LoginId::EMAIL => $email, LoginId::MOBILE => $mobile] as $column => $value) {
            if ($value !== null && DB::table('crm_portal_accounts')->where('sub_institute_id', $tenant)->where($column, $value)->where('contact_id', '!=', $contactId)->exists()) {
                return $this->refuse('Another portal account already uses this contact\'s e-mail or mobile. Choose another contact.');
            }
        }

        $values = [
            'organization_id' => (int) $contact->organization_id,
            'login_email' => $email,
            'login_mobile' => $mobile,
            'password_hash' => PortalPasswords::hash(PortalPasswords::DEMO),
            'status' => PortalAccounts::ACTIVE,
            'status_reason' => null,
            'is_demo' => 1,
            'failed_attempts' => 0,
            'locked_until' => null,
            'activated_at' => now(),
            'password_changed_at' => now(),
            'updated_at' => now(),
        ];

        if ($account) {
            DB::table('crm_portal_accounts')->where('sub_institute_id', $tenant)->where('id', $account->id)->update($values);
            PortalTokens::endSessions($tenant, (int) $account->id);
            PortalTokens::revokeLinks($tenant, (int) $account->id);
        } else {
            DB::table('crm_portal_accounts')->insert($values + ['sub_institute_id' => $tenant, 'contact_id' => $contactId, 'perm_billing' => 1, 'perm_tickets' => 1, 'invited_at' => now(), 'created_at' => now()]);
        }

        $this->info('Demo account ready. Sign in as ' . LoginId::mask($email, $mobile) . ' with the password "' . PortalPasswords::DEMO . '".');

        return self::SUCCESS;
    }

    private function refuse(string $why): int
    {
        $this->error($why);

        return self::FAILURE;
    }
}
