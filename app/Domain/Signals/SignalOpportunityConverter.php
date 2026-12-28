<?php

namespace App\Domain\Signals;

use App\Domain\Crm\Geo\CrmPlace;
use App\Domain\Crm\Leads\ConversionRecords;
use App\Domain\Crm\Leads\LeadConversionOptions;
use App\Domain\Crm\Leads\LeadLinks;
use App\Domain\Crm\Sales\OpportunityEvents;
use App\Domain\Signals\Outreach\OutreachReach;
use App\Domain\Signals\Opportunities\CompanyOpportunity;
use App\Domain\Signals\Review\SignalReviewService;
use App\Support\ColumnExists;
use Illuminate\Support\Facades\DB;

/**
 * Convert a SIGNAL straight into an Opportunity (S20), with the same choices as the Convert Lead pop-up: an Organization (made, named and in an industry the signal's
 * company prefills, or an existing one), an OPTIONAL Person (an existing one, or a new one) with the star and the role, and the Opportunity (name, amount, currency,
 * close date, stage) for an owner.
 *
 * It writes the records through Crm\Leads\ConversionRecords, the class Convert Lead (LeadConverter) writes them through, so the two never drift. The opportunity is
 * linked back to the signal (`crm_opportunities.source_company_opportunity_id`), which is what makes it idempotent (ONE opportunity per signal, under the signal's row lock)
 * and what lets the signal say "Opportunity: <name>". In the same transaction the signal's history says "Converted to opportunity". No GTM account is made or moved.
 * A signal whose LEAD was already converted has its opportunity too (Convert Lead carries the signal onto the deal it makes, and an older conversion is found through the lead): that one is
 * answered, `created: false`, never a second.
 */
final class SignalOpportunityConverter
{
    /** Does this host have the link column yet? (The code reaches a server before its migration does.) */
    public static function ready(): bool
    {
        return in_array('source_company_opportunity_id', ColumnExists::all('crm_opportunities'), true);
    }

    /**
     * Whether this conversion makes (or names) an organization. Absent means yes, as it always did; `createOrganization: false` is the new lifecycle's default (27 Nov 2026): the
     * opportunity has no organization until it is won, and OpportunityWon makes the customer's. A chosen existing organization always counts.
     *
     * @param  array<string, mixed>  $input
     */
    public static function wantsOrganization(array $input): bool
    {
        return ! array_key_exists('createOrganization', $input) || filter_var($input['createOrganization'], FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @param  array<string, mixed>  $input  the request's input, already shape-checked
     * @return array{http: int, body: array<string, mixed>}
     */
    public static function convert(CompanyOpportunity $signal, int $tenant, int $actorId, array $input): array
    {
        if (! self::ready()) {
            return self::refuse(503, 'Converting a signal to an opportunity needs a database update that has not been run on this server yet.', 'not_ready');
        }
        $company = $signal->company;
        $companyName = trim((string) ($company->name ?? ''));
        $options = LeadConversionOptions::fromInput($input);

        $assignedTo = isset($input['assignedTo']) && $input['assignedTo'] !== '' ? (int) $input['assignedTo'] : $actorId;
        if (! DB::table('tbluser')->where('id', $assignedTo)->where('sub_institute_id', $tenant)->where('status', 1)->exists()) {
            return self::refuse(422, 'Choose a user of this organisation to own the opportunity.');
        }

        $existingContactId = ($input['existingContactId'] ?? null) !== null && $input['existingContactId'] !== '' ? (int) $input['existingContactId'] : null;
        if ($existingContactId !== null && ! DB::table('crm_contacts')->where('id', $existingContactId)->where('sub_institute_id', $tenant)->whereNull('deleted_at')->exists()) {
            return self::refuse(422, 'That existing Contact was not found.');
        }
        $person = self::personFrom($input);
        if ($existingContactId !== null && $person !== null) {
            return self::refuse(422, 'Choose an existing person or add a new one, not both.');
        }
        if ($person !== null && ($person['last_name'] ?? '') === '') {
            return self::refuse(422, 'A new person needs a last name.');
        }

        // A new person picked from those found at the company keeps what they said about being contacted: an opt-out must not be lost.
        if ($person !== null && ! empty($input['signalContactId'])) {
            $person += self::consentOf($tenant, (int) ($signal->company_id ?? 0), (int) $input['signalContactId']);
        }

        // No organization (the new lifecycle): nothing is named or made, and a chosen existing one still wins.
        $withOrganization = self::wantsOrganization($input) || $options['existing_organization_id'] !== null;
        $organizationName = $options['organization_name'] ?? ($companyName !== '' ? $companyName : null);
        if ($withOrganization && $options['existing_organization_id'] === null && $organizationName === null) {
            return self::refuse(422, 'Name the organization.');
        }

        $productId = LeadLinks::productForSignal($tenant, $signal);
        $lead = (object) ['company' => $organizationName, 'product_master_id' => $productId];
        if (($problem = LeadConversionOptions::problem($options, $lead, $tenant, $withOrganization && $options['existing_organization_id'] === null, $existingContactId !== null || $person !== null, $existingContactId, true)) !== null) {
            return ['http' => 422, 'body' => $problem];
        }

        return DB::transaction(function () use ($signal, $tenant, $actorId, $assignedTo, $options, $existingContactId, $person, $organizationName, $companyName, $productId, $company, $withOrganization) {
            // One opportunity per signal, however many times (or at once) this is pressed: the signal's row is locked for the check-and-create.
            $locked = \App\Domain\Signals\Opportunities\CompanyOpportunity::where('sub_institute_id', $tenant)->whereKey($signal->id)->lockForUpdate()->first();
            if (! $locked) {
                return self::refuse(404, 'Opportunity not found');
            }
            $existing = DB::table('crm_opportunities')->where('sub_institute_id', $tenant)->where('source_company_opportunity_id', $signal->id)->whereNull('deleted_at')->orderBy('id')->first(['id', 'name', 'organization_id']);
            // A live lead made from this signal that was already converted has its opportunity, and that IS the signal's opportunity (a conversion made before leads carried the signal on their
            // opportunity has no signal id on it): answer that one instead of making a second.
            $existing ??= DB::table('crm_leads as l')->join('crm_opportunities as o', 'o.id', '=', 'l.converted_opportunity_id')
                ->where('l.sub_institute_id', $tenant)->where('l.source_company_opportunity_id', $signal->id)->whereNull('l.deleted_at')
                ->where('o.sub_institute_id', $tenant)->whereNull('o.deleted_at')->orderBy('o.id')->first(['o.id', 'o.name', 'o.organization_id']);
            if ($existing) {
                return ['http' => 200, 'body' => ['status' => 1, 'data' => ['opportunity_id' => (int) $existing->id, 'opportunity_name' => $existing->name, 'organization_id' => $existing->organization_id ? (int) $existing->organization_id : null, 'created' => false]]];
            }

            // Where the signal is (Region > State > City): the ids of the signal's own row, else its company's (a signal made before the place was recorded on it has only the company's).
            // They go to the organisation (when one is made), to a NEW person (a person found at the company works where the company is) and to the opportunity.
            $place = CrmPlace::firstOf([['signal', $signal->getAttributes()], ['company', $company?->getAttributes()]]);

            $organizationFresh = false;
            $organizationId = null;
            if ($options['existing_organization_id'] !== null) {
                $organizationId = (int) $options['existing_organization_id'];
            } elseif ($withOrganization) {
                $facts = [
                    'industry' => $options['industry'] ?? ($company->industry ?? null),
                    'website' => ($company->website ?? null) ? mb_substr((string) $company->website, 0, 191) : null,
                ];
                $made = ConversionRecords::organization($tenant, $actorId, $assignedTo, (string) $organizationName, $facts + CrmPlace::copyPlace($place, 'organization', $facts));
                $organizationId = $made['id'];
                $organizationFresh = $made['fresh'];
            }

            $contactId = $existingContactId;
            $contactFresh = false;
            if ($contactId === null && $person !== null) {
                $contactFresh = true;
                $fresh = $person + ['lead_source' => 'Signals'];
                $contactId = ConversionRecords::contact($tenant, $actorId, $assignedTo, $organizationId, $fresh + CrmPlace::copyPlace($place, 'contact', $fresh));
            }
            // The star and role are a person's place at a COMPANY: with no organization yet there is none to give.
            $primarySet = $organizationId !== null ? ConversionRecords::personAtCompany($tenant, $contactId, $organizationId, $contactFresh, (bool) $options['make_primary'], $options['contact_role']) : false;

            $title = trim((string) $signal->title);
            $defaultName = mb_substr($companyName !== '' ? ($title !== '' ? "{$companyName} - {$title}" : "{$companyName} - Opportunity") : ($title !== '' ? $title : 'Opportunity'), 0, 191);
            $opportunityId = ConversionRecords::opportunity(
                $tenant, $actorId, $assignedTo, $defaultName, $organizationId, 'Signals', $options['opportunity'],
                ['product_master_id' => $productId, 'source_company_opportunity_id' => (int) $signal->id], $contactId, CrmPlace::copyPlace($place, 'opportunity'),
            );
            $name = (string) DB::table('crm_opportunities')->where('id', $opportunityId)->value('name');

            app(SignalReviewService::class)->recordConvertedToOpportunity($tenant, (int) $signal->id, $actorId, $opportunityId);
            OpportunityEvents::created($tenant, $opportunityId, $actorId, $organizationId, false);
            // Started already won: the customer follows at once (never fails the conversion).
            \App\Domain\Crm\Sales\OpportunityWon::afterChange($tenant, $opportunityId, null, (string) DB::table('crm_opportunities')->where('id', $opportunityId)->value('sales_stage'), $actorId);

            return ['http' => 201, 'body' => ['status' => 1, 'data' => [
                'opportunity_id' => $opportunityId, 'opportunity_name' => $name, 'organization_id' => $organizationId, 'organization_created' => $organizationFresh,
                'contact_id' => $contactId, 'primary_set' => $primarySet, 'created' => true,
            ]]];
        });
    }

    /**
     * The new person asked for, as crm_contacts columns, or null when none was asked for. A person is "asked for" when any of the five fields is filled in.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, ?string>|null
     */
    private static function personFrom(array $input): ?array
    {
        $p = is_array($input['person'] ?? null) ? $input['person'] : [];
        $clean = fn (string $key): ?string => isset($p[$key]) && is_scalar($p[$key]) && trim((string) $p[$key]) !== '' ? trim((string) $p[$key]) : null;
        $row = ['first_name' => $clean('firstName'), 'last_name' => $clean('lastName'), 'email' => $clean('email'), 'phone' => $clean('phone'), 'title' => $clean('title')];

        return count(array_filter($row, fn ($v) => $v !== null)) === 0 ? null : ['first_name' => $row['first_name'], 'last_name' => $row['last_name'] ?? '', 'email' => $row['email'], 'phone' => $row['phone'], 'title' => $row['title']];
    }

    /** @return array<string, mixed> the crm_contacts consent columns of a person found at this company; only columns this host has */
    private static function consentOf(int $tenant, int $companyId, int $signalContactId): array
    {
        $p = DB::table('g2g_signal_contacts')->where('sub_institute_id', $tenant)->where('company_id', $companyId)->where('id', $signalContactId)->first();
        if (! $p) {
            return [];
        }
        $blocked = ! empty($p->email_opt_out) || in_array((string) ($p->consent_status ?? ''), OutreachReach::CONSENT_BLOCKING, true);
        $columns = [
            'email_opt_out' => $blocked ? 1 : 0, 'consent_status' => ($p->consent_status ?? null) ?: 'unknown',
            'suppressed_at' => $p->suppressed_at ?? null, 'suppressed_reason' => $p->suppressed_reason ?? null,
        ];

        return array_intersect_key($columns, array_flip(ColumnExists::all('crm_contacts')));
    }

    /** @return array{http: int, body: array<string, mixed>} */
    private static function refuse(int $http, string $message, ?string $code = null): array
    {
        return ['http' => $http, 'body' => array_filter(['status' => 0, 'code' => $code, 'message' => $message], fn ($v) => $v !== null)];
    }
}
