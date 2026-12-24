<?php

/*
 * THE REGISTRY OF CRM RECORDS THAT, WHEN GIVEN TO A PERSON, GIVE THAT PERSON A TASK.
 *
 * Owner decision, 8 Dec 2026: "wherever the CRM has an 'assigned to' option, assigning someone must show up as a task for them". One entry here is one kind of record.
 * Nothing in the mirror (App\Services\TaskManagement\CrmMirror\CrmAssignmentMirror) names a table: it reads this file. To add a record type, add an entry and a test row.
 * Docs/task-integration/CONTRACT.md C3, C9, C10.5.
 *
 * PLAIN STRINGS AND ARRAYS ONLY: no closures, so the file survives `php artisan config:cache`. The first key of each entry is the TYPE written to `task_links.source_type`
 * (lowercase, singular); LinkedTaskService::describeLink() reads `label` and `url` from here to tell a task screen where the task came from.
 *
 *   label        what a person calls the record ("Lead")
 *   table        the CRM table (every table below was read on the dev AND live databases on 8 Dec 2026: the column sets are identical on both)
 *   id           its primary key (default `id`)
 *   tenant       its organisation column (default `sub_institute_id`)
 *   assignee     the column that holds the person it was given to (`assigned_to`; `owner_user_id` on GTM records; `owner_id` on a calendar event)
 *   deleted      its soft-delete column, or null when the table has none (`crm_emails`)
 *   created_by   the column whose user becomes the task's giver (`task_allocated`) when that user is an ACTIVE person of the same organisation; otherwise the assignee does
 *   scope        an extra SQL predicate every row of this type must satisfy (the calendar event is only a CRM follow-up when it is linked to one)
 *   nature       `ongoing` for a responsibility (no due date, never completed by the person, moves with the owner, ends when there is no owner: CONTRACT C9); anything else = an
 *                action. Read by LinkedTaskService::nature(); only the organization owner is ongoing.
 *   owner        (ongoing only) the `extra` alias that holds a second, stronger owner: when it is > 0 it wins over `assignee`. The Organization 360 owner outranks the CRM "Assigned to".
 *   ends_when    (ongoing only) the `extra` alias that is 1 when the responsibility is over whoever owns it (the 360 account is archived)
 *   changed_via  (ongoing only) another table whose change also changes this entry's answer, so the sweep looks at the record when THAT row changed: [table, key (its column that
 *                holds this record's id), updated_at]
 *   replaces     (ongoing only) an OLDER source type that now means this one: legacy type => [table, column (its column that holds this record's id)]. Its links are re-pointed
 *                to this type, so one customer never holds two responsibilities (Track C2, `org_account`).
 *   open         SQL: what "not finished" means for this record. A task is only ever created for an OPEN record; a linked task is finished when the record is not. Plain
 *                SQL that runs on MariaDB 10.1 and SQLite: columns, literals, IS NULL, IN, CASE, EXISTS. No JSON functions, no CONCAT.
 *   mode         `close` (default): the record closing completes its task, and the record reopening reopens the task only if the mirror was the one that completed it
 *                (a person who finished their task while the record is still open is never overruled). `follow`: the task and the record share one status, kept equal both ways
 *                through each side's own writer (support tickets and calendar events).
 *   kind         `record` (default), `ticket` (title/description/priority/status come from LinkedTaskService::ticketFields) or `event` (a calendar event: date and times)
 *   title        the task title: a template. {column} is a column of the row; {a+b} joins columns with a space; {a|b} is the first that is not empty; [ ... ] is dropped when
 *                anything inside it is empty (so a missing value leaves no dangling "()" or "Phone:")
 *   description  the task description, the same template language (a "\n" inside [ ] makes one line that disappears when its value is empty). LEAN (CONTRACT C10.5): what the
 *                record is, its stage or status, its date, and who it is for by NAME. Never an e-mail address, a phone number, an amount, a body or an excerpt: the record is one
 *                click away. CrmAssignmentMirrorLeanTest fails when a description reads a column of that kind.
 *   due          columns that hold a REAL due date of the record, first one that is set wins; absent = the task gets the assignment day and the TASK owns the date
 *   priority     ['column' => ..., 'map' => [record value => task priority]] when the record has one; absent = the task keeps 'Medium' and the person may change it
 *   visibility   the column that says the record is PRIVATE; a PRIVATE record gives a PRIVATE task, and a record that stops being private makes its task public again
 *   create_window  ['column' => ..., 'days' => N]: a task is only made for a record whose date in that column is at most N days away (or already past and still open); a record
 *                further out gets its task when it comes into the window, which a second selection of the sweep finds without the record having to change (a daily series
 *                of follow-ups must not make ninety tasks at once)
 *   extra        extra SQL values for the templates: alias => expression
 *   lookups      names read from another table of the same organisation for the templates: alias => [table, this row's foreign key column, name column or columns]
 *   url          where the record opens in the front end; {id} is the record's id. Each address below was checked against app/module/crm, app/signals and hooks/content-map-crm.ts
 *                in the front end (see the note on each entry that has no page of its own)
 */

return [

    // ── Leads, contacts, organisations: the people work is done with ────────────────────────────────────────────────────────────────────────────────────────

    // "If a lead is created and given to someone, somebody has to contact and manage it." Closed = lost, junk or converted (a converted lead lives on as an organisation, contact and opportunity).
    'lead' => [
        'label' => 'Lead',
        'table' => 'crm_leads',
        'assignee' => 'assigned_to',
        'deleted' => 'deleted_at',
        'created_by' => 'created_by',
        'open' => "converted = 0 AND (lead_status IS NULL OR lead_status NOT IN ('Lost Lead', 'Junk Lead'))",
        'title' => 'Follow up lead: {first_name+last_name|company|lead_no}',
        'description' => "[Status: {lead_status}\n][Company: {company}\n][Source: {lead_source}\n][Next action: {next_action}\n]",
        'due' => ['follow_up_due_date'],
        'priority' => ['column' => 'rating', 'map' => ['Hot' => 'High', 'Warm' => 'Medium', 'Cold' => 'Low']],
        'url' => '/module/crm/marketing/leads/{id}',
    ],

    // A person has no status of their own: open until they cannot be contacted any more. Their address /module/crm/marketing/contacts/{id} is a redirect page that opens the company's People tab (S18).
    'contact' => [
        'label' => 'Contact',
        'table' => 'crm_contacts',
        'assignee' => 'assigned_to',
        'deleted' => 'deleted_at',
        'created_by' => 'created_by',
        'open' => "suppressed_at IS NULL AND (consent_status IS NULL OR consent_status NOT IN ('opted_out', 'suppressed')) AND NOT (COALESCE(email_opt_out, 0) = 1 AND COALESCE(do_not_call, 0) = 1)",
        'title' => '[Follow up with {first_name+last_name|organization_name}][ ({organization_name})]',
        'description' => "[Organization: {organization_name}\n][Role: {title}\n]",
        'lookups' => ['organization_name' => ['crm_organizations', 'organization_id', 'name']],
        'url' => '/module/crm/marketing/contacts/{id}',
    ],

    // THE ONE RESPONSIBILITY PER CUSTOMER (owner decision, 8 Dec 2026, CONTRACT C9). The organization is the converted customer and the support team looks after it; "look after ABC
    // Industries" is not a task that gets finished. It has NO due date, a person cannot complete it, it moves to the new owner when the owner changes, and it ends only when
    // nobody owns the organization. Two screens set an owner for the same customer: the CRM organization's "Assigned to" and the Organization 360 "Owner"
    // (g2g_org_accounts.owner_user_id, PATCH /api/org-accounts/{id}). They are ONE responsibility: one task per CRM organization, held by the 360 owner when there is one, else by
    // the CRM "Assigned to"; a change to either moves the SAME task; clearing both ends it, and an owner appearing again reopens it. The `org_account` entry of the first version of
    // this file is folded in here (`replaces`). A 360 account with no CRM organization is not a customer yet and has no responsibility.
    // The wording changes with the account's lifecycle, and the same task is renamed when the lifecycle changes. A soft-deleted 360 account is treated as not there.
    'organization' => [
        'label' => 'Organization',
        'table' => 'crm_organizations',
        'assignee' => 'assigned_to',
        'deleted' => 'deleted_at',
        'created_by' => 'created_by',
        'nature' => 'ongoing',
        'owner' => 'owner360',
        'ends_when' => 'archived360',
        'changed_via' => ['table' => 'g2g_org_accounts', 'key' => 'crm_organization_id', 'updated_at' => 'updated_at'],
        'replaces' => ['org_account' => ['table' => 'g2g_org_accounts', 'column' => 'crm_organization_id']],
        'open' => '1 = 1',
        'extra' => [
            'owner360' => '(SELECT oa.owner_user_id FROM g2g_org_accounts oa WHERE oa.sub_institute_id = crm_organizations.sub_institute_id AND oa.crm_organization_id = crm_organizations.id AND oa.deleted_at IS NULL AND oa.owner_user_id > 0 ORDER BY oa.id LIMIT 1)',
            'archived360' => "CASE WHEN EXISTS (SELECT 1 FROM g2g_org_accounts oa WHERE oa.sub_institute_id = crm_organizations.sub_institute_id AND oa.crm_organization_id = crm_organizations.id AND oa.deleted_at IS NULL AND oa.lifecycle = 'archived') THEN 1 ELSE 0 END",
            'lifecycle' => '(SELECT oa.lifecycle FROM g2g_org_accounts oa WHERE oa.sub_institute_id = crm_organizations.sub_institute_id AND oa.crm_organization_id = crm_organizations.id AND oa.deleted_at IS NULL ORDER BY oa.id LIMIT 1)',
            'verb' => "CASE WHEN EXISTS (SELECT 1 FROM g2g_org_accounts oa WHERE oa.sub_institute_id = crm_organizations.sub_institute_id AND oa.crm_organization_id = crm_organizations.id AND oa.deleted_at IS NULL AND oa.lifecycle = 'customer') THEN 'Look after customer' ELSE 'Look after organization' END",
        ],
        'title' => '{verb}: {name}',
        'description' => "[Type: {account_type}\n][Industry: {industry}\n][Lifecycle: {lifecycle}\n]Ongoing responsibility: it stays with the owner of this organization and moves when the owner changes.",
        'priority' => ['column' => 'rating', 'map' => ['Hot' => 'High', 'Warm' => 'Medium', 'Cold' => 'Low']],
        'url' => '/module/crm/marketing/organizations/{id}',
    ],

    // ── Sales ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    // The opportunity's own closing date is the task's due date.
    'opportunity' => [
        'label' => 'Opportunity',
        'table' => 'crm_opportunities',
        'assignee' => 'assigned_to',
        'deleted' => 'deleted_at',
        'created_by' => 'created_by',
        // The default: an organisation that chose its own won and lost stages (Master Setup > Won and lost stages) is judged by those two at run time (DealOutcomes::taskLinkOpenSql); this text stays the answer for every other.
        'open' => "sales_stage IS NULL OR sales_stage NOT IN ('Closed Won', 'Closed Lost')",
        'title' => 'Work opportunity: {name}[ ({organization_name})]',
        'description' => "[Stage: {sales_stage}\n][Organization: {organization_name}\n][Next step: {next_step}\n][Expected close: {closing_date}\n]",
        'due' => ['closing_date'],
        'lookups' => ['organization_name' => ['crm_organizations', 'organization_id', 'name']],
        'url' => '/module/crm/sales/opportunities/{id}',
    ],

    // Valid-till is the quote's due date. Accepted, rejected and expired quotes are finished; a Revised one is still being worked.
    'quote' => [
        'label' => 'Quote',
        'table' => 'crm_quotes',
        'assignee' => 'assigned_to',
        'deleted' => 'deleted_at',
        'created_by' => 'created_by',
        'open' => "quote_stage IS NULL OR quote_stage NOT IN ('Accepted', 'Rejected', 'Expired')",
        'title' => 'Follow up quote {quote_no}: {subject}',
        'description' => "[Stage: {quote_stage}\n][Organization: {organization_name}\n][Valid till: {valid_till}\n]",
        'due' => ['valid_till'],
        'lookups' => ['organization_name' => ['crm_organizations', 'organization_id', 'name']],
        'url' => '/module/crm/sales/quotes/{id}',
    ],

    'sales_order' => [
        'label' => 'Sales order',
        'table' => 'crm_sales_orders',
        'assignee' => 'assigned_to',
        'deleted' => 'deleted_at',
        'created_by' => 'created_by',
        'open' => "so_stage IS NULL OR so_stage NOT IN ('Completed', 'Cancelled')",
        'title' => 'Fulfil sales order {so_no}: {subject}',
        'description' => "[Stage: {so_stage}\n][Organization: {organization_name}\n][Due: {due_date}\n]",
        'due' => ['due_date'],
        'lookups' => ['organization_name' => ['crm_organizations', 'organization_id', 'name']],
        'url' => '/module/crm/sales/sales-orders/{id}',
    ],

    'invoice' => [
        'label' => 'Invoice',
        'table' => 'crm_invoices',
        'assignee' => 'assigned_to',
        'deleted' => 'deleted_at',
        'created_by' => 'created_by',
        'open' => "invoice_stage IS NULL OR invoice_stage NOT IN ('Paid', 'Credit Invoice', 'Cancelled')",
        'title' => 'Collect invoice {invoice_no}: {subject}',
        'description' => "[Stage: {invoice_stage}\n][Organization: {organization_name}\n][Due: {due_date}\n]",
        'due' => ['due_date'],
        'lookups' => ['organization_name' => ['crm_organizations', 'organization_id', 'name']],
        'url' => '/module/crm/sales/invoices/{id}',
    ],

    // ── Marketing ───────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    // Completed, cancelled and inactive campaigns need nobody. The campaign's closing date is its due date.
    'campaign' => [
        'label' => 'Campaign',
        'table' => 'crm_campaigns',
        'assignee' => 'assigned_to',
        'deleted' => 'deleted_at',
        'created_by' => 'created_by',
        'open' => "campaign_status IS NULL OR campaign_status NOT IN ('Completed', 'Cancelled', 'Inactive')",
        'title' => 'Run campaign: {name}',
        'description' => "[Status: {campaign_status}\n][Type: {campaign_type}\n][Audience: {target_audience}\n][Closes: {closing_date}\n]",
        'due' => ['closing_date'],
        'url' => '/module/crm/marketing/campaigns/{id}',
    ],

    // An email row: a Draft is "review and send this draft" (the task NEVER sends it), a Received message nobody has answered is "reply to this". Queued and Sent mail is the send engine's, not a person's.
    // The addresses and the body stay in the e-mail: the task names the subject and the status only.
    // NO PAGE OF ITS OWN: an email opens on its record's Emails tab, and the row names that record in crm_email_links, which a config template cannot follow, so `url` is null here and
    // LinkedTaskService::describeLink() resolves an email through crm_email_links to the record it is attached to (a lead's page).
    'email' => [
        'label' => 'Email',
        'table' => 'crm_emails',
        'assignee' => 'assigned_to',
        'deleted' => null,
        'created_by' => 'created_by',
        'open' => "(direction = 'outbound' AND status = 'Draft') OR (direction = 'inbound' AND status = 'Received' AND NOT EXISTS (SELECT 1 FROM crm_emails r WHERE r.in_reply_to_inbound_id = crm_emails.id AND r.sub_institute_id = crm_emails.sub_institute_id))",
        'title' => '{verb}: {subject}',
        'description' => "[Status: {status}\n]",
        'extra' => [
            'verb' => "CASE WHEN direction = 'inbound' THEN 'Reply to email' ELSE 'Review and send draft' END",
        ],
        'url' => null,
        'url_note' => 'An email has no detail page: describeLink() resolves it through crm_email_links to the record it is attached to.',
    ],

    // ── Support ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    // The ticket and its task keep one status between them, both ways (LinkedTaskService maps them). Title and priority come from LinkedTaskService::ticketFields(); the mirror
    // leaves the ticket's own free text out of the description (CONTRACT C10.5) and keeps the details (number, organization, contact name, product, severity, category).
    'ticket' => [
        'label' => 'Support ticket',
        'table' => 'crm_tickets',
        'assignee' => 'assigned_to',
        'deleted' => 'deleted_at',
        'created_by' => 'created_by',
        'kind' => 'ticket',
        'grace_days' => 0, // urgent: due the day it is picked up or assigned (the other record types get task_links.grace_days)
        'mode' => 'follow',
        'open' => "status IS NULL OR status <> 'Closed'",
        'lookups' => [
            'organization_name' => ['crm_organizations', 'organization_id', 'name'],
            'contact_name' => ['crm_contacts', 'contact_id', ['first_name', 'last_name']],
            'product_name' => ['crm_products', 'product_id', 'name'],
        ],
        'url' => '/module/crm/support/tickets/{id}',
    ],

    // A Draft answer needs writing or reviewing; once Published or Obsolete nobody has to do anything.
    'faq' => [
        'label' => 'FAQ',
        'table' => 'crm_faqs',
        'assignee' => 'assigned_to',
        'deleted' => 'deleted_at',
        'created_by' => 'created_by',
        'open' => "status IS NULL OR status = 'Draft'",
        'title' => 'Write FAQ: {question}',
        'description' => "[Category: {category}\n][Status: {status}\n]",
        'url' => '/module/crm/support/faq/{id}',
    ],

    // The contract's due date is the task's due date, and its priority (Low / Normal / High) is the task's.
    'service_contract' => [
        'label' => 'Service contract',
        'table' => 'crm_service_contracts',
        'assignee' => 'assigned_to',
        'deleted' => 'deleted_at',
        'created_by' => 'created_by',
        'open' => "contract_status IS NULL OR contract_status NOT IN ('Complete', 'Archived')",
        'title' => 'Service contract {contract_no}: {subject}',
        'description' => "[Status: {contract_status}\n][Organization: {organization_name}\n][Type: {contract_type}\n][Due: {due_date|end_date}\n]",
        'due' => ['due_date', 'end_date'],
        'priority' => ['column' => 'priority', 'map' => ['Low' => 'Low', 'Normal' => 'Medium', 'High' => 'High']],
        'lookups' => ['organization_name' => ['crm_organizations', 'organization_id', 'name']],
        'url' => '/module/crm/support/service-contracts/{id}',
    ],

    // An asset is a thing the customer owns, not work, EXCEPT while it is Under Repair (the one status that asks somebody to do something). In Service, In Stock, Retired and Lost give no task.
    'asset' => [
        'label' => 'Asset',
        'table' => 'crm_assets',
        'assignee' => 'assigned_to',
        'deleted' => 'deleted_at',
        'created_by' => 'created_by',
        'open' => "status = 'Under Repair'",
        'title' => 'Repair asset: {asset_name}[ ({serial_number})]',
        'description' => "[Asset no: {asset_no}\n][Organization: {organization_name}\n][Status: {status}\n]",
        'lookups' => ['organization_name' => ['crm_organizations', 'organization_id', 'name']],
        'url' => '/module/crm/support/assets/{id}',
    ],

    // ── Market Signals and Outreach ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    // The signal inbox. NO PAGE OF ITS OWN: it is one list inside Market Signals, so the task opens that list. The signal's text and link stay in the inbox.
    'signal_inbox' => [
        'label' => 'Market signal',
        'table' => 'crm_signal_inbox',
        'assignee' => 'assigned_to',
        'deleted' => 'deleted_at',
        'created_by' => null,
        'open' => "status IN ('pending', 'accepted')",
        'title' => 'Review market signal: {title}',
        'description' => "[Source: {source_name}\n][Status: {status}\n]",
        'url' => '/module/crm/marketing/signal-inbox',
        'url_note' => 'The signal inbox is one list inside Market Signals (no query opens a single signal), so the task opens that list.',
    ],

    // Outreach: a person found (or added) at a company. Open until a lead was made from them, or they cannot be contacted. Opens in the Outreach tab's All people drawer (?person=).
    'signal_contact' => [
        'label' => 'Outreach person',
        'table' => 'g2g_signal_contacts',
        'assignee' => 'assigned_to',
        'deleted' => 'deleted_at',
        'created_by' => 'created_by',
        'open' => "lead_id IS NULL AND suppressed_at IS NULL AND (consent_status IS NULL OR consent_status NOT IN ('opted_out', 'suppressed')) AND NOT (COALESCE(email_opt_out, 0) = 1 AND COALESCE(do_not_call, 0) = 1)",
        'title' => '[Reach out to {full_name|company_name}][ ({company_name})]',
        'description' => "[Company: {company_name}\n][Role: {designation}\n]",
        'lookups' => ['company_name' => ['g2g_companies', 'company_id', 'name']],
        'url' => '/signals/outreach?view=people&person={id}',
    ],

    // Outreach: a company that signals found. Open until it was turned into a lead.
    'signal_company' => [
        'label' => 'Outreach company',
        'table' => 'g2g_companies',
        'assignee' => 'assigned_to',
        'deleted' => 'deleted_at',
        'created_by' => 'created_by',
        'open' => 'lead_id IS NULL',
        'title' => 'Work outreach company: {name}',
        'description' => "[Type: {type}\n][Industry: {industry}\n][Location: {location}\n]",
        'url' => '/signals/outreach/{id}',
    ],

    // ── GTM ─────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    // The deal's own next-step date, else its expected close date. NO DETAIL PAGE: deals are one list (/gtm/deals), so the task opens that list.
    'gtm_deal' => [
        'label' => 'GTM deal',
        'table' => 'gtm_deals',
        'assignee' => 'owner_user_id',
        'deleted' => 'deleted_at',
        'created_by' => 'created_by',
        'open' => "closed_at IS NULL AND stage NOT IN ('won', 'lost')",
        'title' => 'Work deal: {name}',
        'description' => "[Stage: {stage}\n][Next step: {next_step}\n][Expected close: {expected_close_date}\n]",
        'due' => ['next_step_due', 'expected_close_date'],
        'url' => '/gtm/deals',
        'url_note' => 'Deals are one list with no address per deal (checked: components/domain/gtm/deals-view.tsx reads no query), so the task opens that list.',
    ],

    // The renewal date is the task's due date. NO DETAIL PAGE: renewals are the Renewals tab of /gtm/customers.
    'gtm_renewal' => [
        'label' => 'GTM renewal',
        'table' => 'gtm_renewals',
        'assignee' => 'owner_user_id',
        'deleted' => 'deleted_at',
        'created_by' => 'created_by',
        'open' => "closed_at IS NULL AND status IN ('upcoming', 'in_progress')",
        'title' => 'Renewal: {name}',
        'description' => "[Status: {status}\n][Renewal date: {renewal_date}\n]",
        'due' => ['renewal_date'],
        'url' => '/gtm/customers',
        'url_note' => 'Renewals are a tab of Customers with no address per renewal (checked: customers-view.tsx reads no query), so the task opens that screen.',
    ],

    // A GTM campaign (Revenue Campaigns). NO ADDRESS PER CAMPAIGN: it opens inside /gtm/campaigns.
    'gtm_campaign' => [
        'label' => 'GTM campaign',
        'table' => 'gtm_campaigns',
        'assignee' => 'owner_user_id',
        'deleted' => 'deleted_at',
        'created_by' => 'created_by',
        'open' => "status IN ('draft', 'active', 'paused')",
        'title' => 'Run campaign: {name}',
        'description' => "[Status: {status}\n][Kind: {kind}\n][Goal: {goal}\n]",
        'due' => ['ends_on'],
        'url' => '/gtm/campaigns',
        'url_note' => 'A GTM campaign opens inside the Campaigns screen with no address per campaign (checked: campaigns-view.tsx reads no query), so the task opens that screen.',
    ],

    // ── Calendar ────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────────

    // A CRM follow-up, meeting or call on a lead, contact, organisation, opportunity or ticket, for its owner. Written in three places (CalendarEventWriter, CalendarRecurrenceService,
    // CalendarIcsService), which is why a sweep and not a hook does the mirroring. The source owns title, description, date, times and status (Planned = open, Held = completed;
    // a Cancelled or deleted event has nothing left to do, so its open task is completed, marked as ended by the record). `url` is null on purpose:
    // LinkedTaskService::describeLink() opens an event task on the RECORD the event is linked to.
    // A recurring follow-up keeps its link on every occurrence, so a daily series can hold ninety future events: only the ones in the next 7 days get a task (`create_window`).
    'calendar_event' => [
        'label' => 'Calendar event',
        'table' => 'task_management_calendar_events',
        'assignee' => 'owner_id',
        'deleted' => 'deleted_at',
        'created_by' => 'created_by',
        'kind' => 'event',
        'mode' => 'follow',
        'scope' => "linked_type IN ('LEAD', 'CONTACT', 'ORGANIZATION', 'OPPORTUNITY', 'TICKET')",
        'open' => "status = 'Planned'",
        'visibility' => 'visibility',
        'create_window' => ['column' => 'start_at', 'days' => 7],
        'title' => '{title}',
        'description' => "[{description}\n][Location: {location}]",
        'url' => null,
        'url_note' => 'Resolved by LinkedTaskService::describeLink() from the record the event is linked to.',
    ],
];
