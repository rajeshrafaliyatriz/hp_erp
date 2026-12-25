# Module flow map: Sales & Marketing Intelligence + Support + Task Management (25 Dec 2026)

Read-only study. No code edited, no database write, nothing sent. Three read-only agents read both repos
(hp_erp backend, g2gv0 front end); the live database (host 128.199.17.97, db hp_erp, connection `live`) was read
with SELECT only. Tags: [live] = SELECT on live, [source] = read in code, [inferred].

## Live facts ([live], 25 Dec 2026)
- Menu roots: Sales & Marketing Intelligence 199, Task Management 204, Support 456 (row scoped `sub_institute_id = 6`, so tenant 6 only).
- Live menu rows with status 0 (not in the sidebar): GTM Campaigns, GTM Agents, GTM Workflows, GTM Monitoring, GTM Deals, Outreach Approvals, Signal Inbox. Market Signals (/signals, /portfolio), Command Center, Playbooks, Sales Kit rows are status 1 (the Dec migrations that set /signals, /ingestion, /portfolio to status 0 have NOT run on live).
- No `/module/crm/support/customer-products` menu row on live.
- Signals: `g2g_company_opportunities` 246, `g2g_companies` 1,862, `g2g_research_runs` 192 (latest 24 Dec). (`g2g_signals` is 0 and is NOT the signals table.)
- CRM tenant 6: leads 100 (+2 tenant 1), of which from a signal 5, converted to an opportunity 9, converted to an organization 22; opportunities 20 (0 without organization, 0 with a signal id, 4 from a GTM deal; 3 are Closed Won); quotes 9, sales orders 5, invoices 5; organizations 28; contacts 105.
- GTM: `gtm_accounts` 126, ALL stage `target`, 0 `customer` (7 linked to a CRM organization, 9 to a signal company). Customer Success lists only stage `customer`, so it is empty on live although 3 opportunities are Closed Won.
- Tickets: 3 (tenant 6), all 3 have a task in `task_links` (source_type `ticket`); ticket Closed = task COMPLETED, Wait For Response = task ON HOLD (so the bridge works on live).
- `task_links`: organization 6, ticket 3, process_step 5 (one tenant). No lead / opportunity / quote / invoice links on live although the code registry lists them.
- `crm_task_customers` 0. CRM-linked calendar events: LEAD 1, ORGANIZATION 2 (the CRM "Schedule / Add task" is barely used).
- `task` 4,526 rows (tenant 6: 2,285; 7: 1,023; 3: 945). `task_management_project_tasks` (306) is a link table project <-> task, `task_management_projects` 14.

## Chain with the button at each hop [source]
Signal card (Convert to lead / Convert to opportunity) or Outreach company (Convert to lead) -> Lead -> Lead page "Convert" -> Opportunity (board drag) -> Quotes tab "New Quote" -> (no button on the quote) Sales Orders list "Create from Quote" -> Sales Order "Create Invoice" -> Invoice "Record payment". Opportunity stage Closed Won -> Organization + customer.

## Breaks (ranked)
1. Quote page has no "Send quote" / "Convert to order"; "Create from Quote" lists every quote, checks no stage, makes no quote Accepted, does not move the opportunity to Won.
2. A win does not reach Customer Success on live (0 `customer` accounts, 3 Closed Won).
3. Lead -> Opportunity drops the signal id; lead page after Convert shows text only (no links); the opportunity does not show its lead/signal; signal card keeps offering Convert.
4. Ticket <-> Task is one-way in the UI: task shows "From support ticket" chip, ticket page shows no task and has no Create task button; Organization page has no Tickets tab.
5. CRM "Add task / Schedule" = calendar event, not a My Tasks task; the calendar-event drawer shows "TICKET #12" as plain text.
6. Sending is off by default: Send now (GTM_OUTREACH_SENDING_ENABLED + 5 other conditions), scheduled send (GTM_OUTREACH_SCHEDULER_ENABLED), Outreach "Send message" menu and Leads bulk send (503 unless COMM_NEXT_SEND_ENABLED), single email / campaign send only queue (CRM_EMAIL_SENDING_ENABLED=false). Live values of these switches NOT read.
7. Orphans / hidden: GTM Deals, Agents, Monitoring have no sidebar row; Recycle Bin and Consent have none; Support is tenant 6 only; Customer Products row missing on live; Sales Kit shows to nobody until `crm:grant-sales-kit-rights --apply`.
8. Rights: Write message is administrator-only; "New Project" is shown to everyone but needs a privileged right; Task Administration screens are privileged.
9. No link from a signal card to its Outreach company page.
10. Task Management back end without a button: time tracking, templates, global search, capacity; "Repeat every N days" on Assign Task does nothing.
11. Agents: run log shows "wrote task_management_calendar_events:ID" as text only, no link.
12. Opportunity "Projects" tab is read-only (no front-end form sets crm_opportunity_id).

## Not verified
Nothing was run in a browser. Live values of TASK_LINKS_ENABLED, GTM_*, COMM_NEXT_SEND_ENABLED, CRM_EMAIL_SENDING_ENABLED were not read.
