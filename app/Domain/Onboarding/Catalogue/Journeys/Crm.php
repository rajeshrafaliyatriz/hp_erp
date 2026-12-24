<?php

namespace App\Domain\Onboarding\Catalogue\Journeys;

use App\Domain\Onboarding\Catalogue\Gate;
use App\Domain\Onboarding\Catalogue\Journey;
use App\Domain\Onboarding\Catalogue\Step;
use App\Domain\Onboarding\Proof\Proof;

/**
 * SALES AND MARKETING (module key `crm`).
 *
 * READ-ONLY MATERIAL: every proof only COUNTS rows of the CRM / GTM tables (project rule, Docs/agentic-crm/00-PROGRESS.md and DB-RULES.md). No step sends, creates or changes
 * anything, and none points at a screen that sends a message. There is no "sales" role: a salesperson is an `employee` who holds CRM rights, so the personal steps use the
 * audience `['*']` and the gate (the person's own rights on the screen) decides who sees them. CRM tables carry `assigned_to` and `created_by`; the personal steps use
 * `created_by` because that is what the person did, whereas `assigned_to` can be set by somebody else.
 *
 * Some CRM menu rows exist only for some organisations (Support is switched on for one organisation on dev); such a step simply never appears for the others.
 */
final class Crm
{
    private const PORTFOLIO = '/portfolio';

    private const CAMPAIGNS = '/module/crm/marketing/campaigns';

    private const ORGANIZATIONS = '/module/crm/marketing/organizations';

    private const CONTACTS = '/module/crm/marketing/contacts';

    private const LEADS = '/module/crm/marketing/leads';

    private const DEALS = '/module/crm/sales/opportunities';

    private const QUOTES = '/module/crm/sales/quotes';

    private const TICKETS = '/module/crm/support/tickets';

    public static function journey(): Journey
    {
        return new Journey('crm', 'Sales and marketing', 'Products, leads, deals and support', [
            new Step(
                key: 'crm.products',
                kind: 'setup',
                scope: 'org',
                title: 'Add what you sell',
                why: 'Leads, deals and campaigns are linked to the products you sell.',
                doneWhen: 'At least one product is in your portfolio',
                gate: Gate::add(self::PORTFOLIO),
                actionLabel: 'Open product portfolio',
                actionLink: self::PORTFOLIO,
                audience: ['administrator', 'executive'],
                proof: Proof::rows('g2g_product_master', 1, softDelete: null, where: [['status', '=', 'active']], noun: 'product'),
            ),
            new Step(
                key: 'crm.campaign',
                kind: 'setup',
                scope: 'org',
                title: 'Plan a marketing campaign',
                why: 'A campaign groups the leads and results of one marketing push.',
                doneWhen: 'At least one campaign exists',
                gate: Gate::add(self::CAMPAIGNS),
                actionLabel: 'Open campaigns',
                actionLink: self::CAMPAIGNS,
                audience: ['administrator', 'executive'],
                proof: Proof::rows('crm_campaigns', 1, noun: 'campaign'),
                after: ['crm.products'],
                skippable: true,
            ),
            new Step(
                key: 'crm.organization',
                kind: 'use',
                scope: 'user',
                title: 'Add a company you sell to',
                why: 'Contacts, deals and quotes all hang off the company they belong to.',
                doneWhen: 'You have added at least one company',
                gate: Gate::add(self::ORGANIZATIONS),
                actionLabel: 'Open companies',
                actionLink: self::ORGANIZATIONS,
                audience: ['*'],
                proof: Proof::rows('crm_organizations', 1, userColumn: 'created_by', noun: 'company/companies'),
            ),
            new Step(
                key: 'crm.contact',
                kind: 'use',
                scope: 'user',
                title: 'Add a contact at that company',
                why: 'A contact is the person you talk to; quotes and follow-ups are addressed to them.',
                doneWhen: 'You have added at least one contact',
                gate: Gate::add(self::CONTACTS),
                actionLabel: 'Open contacts',
                actionLink: self::CONTACTS,
                audience: ['*'],
                proof: Proof::rows('crm_contacts', 1, userColumn: 'created_by', noun: 'contact'),
                after: ['crm.organization'],
            ),
            new Step(
                key: 'crm.lead',
                kind: 'use',
                scope: 'user',
                title: 'Add your first lead',
                why: 'A lead is somebody who might buy; you follow it up until it becomes a deal.',
                doneWhen: 'You have added at least one lead',
                gate: Gate::add(self::LEADS),
                actionLabel: 'Open leads',
                actionLink: self::LEADS,
                audience: ['*'],
                proof: Proof::rows('crm_leads', 1, userColumn: 'created_by', noun: 'lead'),
            ),
            new Step(
                key: 'crm.deal',
                kind: 'use',
                scope: 'user',
                title: 'Open your first deal',
                why: 'A deal tracks one sale from first talk to won or lost.',
                doneWhen: 'You have opened at least one deal',
                gate: Gate::add(self::DEALS),
                actionLabel: 'Open deals',
                actionLink: self::DEALS,
                audience: ['*'],
                proof: Proof::rows('crm_opportunities', 1, userColumn: 'created_by', noun: 'deal'),
            ),
            new Step(
                key: 'crm.quote',
                kind: 'use',
                scope: 'user',
                title: 'Prepare a quote',
                why: 'A quote puts the price and terms of a deal in writing.',
                doneWhen: 'You have prepared at least one quote',
                gate: Gate::add(self::QUOTES),
                actionLabel: 'Open quotes',
                actionLink: self::QUOTES,
                audience: ['*'],
                proof: Proof::rows('crm_quotes', 1, userColumn: 'created_by', noun: 'quote'),
                after: ['crm.deal'],
                skippable: true,
            ),
            new Step(
                key: 'crm.ticket',
                kind: 'use',
                scope: 'user',
                title: 'Log your first support ticket',
                why: 'A ticket records a customer problem until it is solved.',
                doneWhen: 'You have logged at least one ticket',
                gate: Gate::add(self::TICKETS),
                actionLabel: 'Open tickets',
                actionLink: self::TICKETS,
                audience: ['*'],
                proof: Proof::rows('crm_tickets', 1, userColumn: 'created_by', noun: 'ticket'),
                skippable: true,
            ),
        ]);
    }
}
