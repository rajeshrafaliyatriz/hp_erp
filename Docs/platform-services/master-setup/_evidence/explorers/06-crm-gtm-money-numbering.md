<!-- verbatim final report of a read-only sub-agent, saved 2026-12-21 by the Master Setup session; agent-read until re-checked -->

**ROOT = `C:/Users/MILAN/Downloads/hp_erp`; every path below is relative to it. FE = `C:/Users/MILAN/Downloads/g2gv0`.** Tags: [V] verified in source at the path:line shown, [D] read in a docs file, [I] inferred. I wrote no file, ran no command that changes state, and did not query a database.

## 0. Protected or owned areas (do not design over these)

- **Field Settings** owns the CRM tabs under `?module=crm`: custom fields, picklist values, tax rates, lead scoring and assignment, web-to-lead, SLA policies. It also owns the registry in `config/fields.php`. [D: Docs/platform-services/field-settings/PLAN-APPROVED-2026-12-15.md:144-145, 218]
- **Signals design is frozen.** That covers `components/domain/signals/*` and the Ingestion Engine. Partner Network was removed on 26 Nov. Business logic behind them may change. [D: docs/agentic-crm/00-PROGRESS.md "Standing limits" and the 26 Nov entries]
- **Other sessions own:**
  - `routes/platform.php`, `config/platform_services.php` and the scheduler (Workflows).
  - The Communication Rules and Templates screens.
  - The Audit domain (`app/Domain/Audit/**`, `routes/audit.php`).
  - Process Builder.
  - Roles.
- **Uncommitted edits in the working tree:** `config/platform_services.php` (+8), `config/fields.php` (+291) and `app/Domain/Automation/Approval/ApprovalSteps.php` (+3). Treat them as moving. [V: git diff --stat]
- **Hard limits:** nothing sends, and sending stays off. Agent autonomy already has its own per-organisation table (`g2g_agent_autonomy`, `config/agent_actions.php`). Leave it alone.
- **Rule that affects the design:** no duplicate screens. Master Setup must be a Platform Services entry, not a second CRM settings page. I found no existing "Master Setup" mention in `Docs/` or `docs/`.

## 1. Sales and Marketing Intelligence (CRM/GTM)

Severity: H = real behaviour is wrong or blocked per organisation, M = hardcoded but tolerable, L = cosmetic.

| Process | HARDCODED today | ALREADY configurable | Gap for Master Setup | Stays in module or Field Settings | Sev |
|---|---|---|---|---|---|
| **Opportunity pipeline stages** | The meaning of stages is string literals: `'Closed Won'` / `'Closed Lost'` in OpportunitySweep.php:32, ForecastSnapshots.php:51, OrgAccountPresenter.php:405, DealHealthDetector.php:40, OpportunityWon.php:32, OpportunityRules.php:11, SystemReportSeeds.php:323. GTM deals have a separate fixed list `['discovery','qualification','proposal','negotiation','won','lost']` (GtmDeal.php:22). The GTM-to-CRM map hardcodes `'Proposal/Price Quote'` (OpportunityGtmSyncBridge.php:46), but the seeded picklist value is `'Proposal/Quotation'` (seed migration :55). Win probability by GTM stage is hardcoded 100/0/80/60/40/20 (DealController.php:326-333). [V] | Stage labels, order and colour are a picklist (CrmPicklistController FIELD_KEYS `opportunities.sales_stage`). That table has NO tenant column, so it is the same list for every organisation. [V: migration 2026_11_20_090600:26-36; D: plan :145] | A stage-semantics map per organisation: open / won / lost class, default probability, forecast category, required fields on entry. This would replace the literals. It must also reconcile the CRM and GTM vocabularies. | Labels, colours and ordering stay in Field Settings picklists. | H |
| **Win/loss reasons and stage gates** | Seven loss reasons (price, no_budget, no_decision, competitor, timing, no_response, other), `loss_reason_required=false` and `required_to_enter=[]` all live in `config/crm_sales.php`. Changing them needs a deploy. [V] | The file itself says an administrator may want to change these "without a migration", but there is no screen or table. | Per-organisation loss-reason list, "reason required" switch and stage entry rules. | Enforcement stays in OpportunityRules. | M |
| **Forecast categories and periods** | Periods use `now()->startOfMonth()` and `startOfQuarter()` (ForecastService.php:59, ReportQueryExecutionService.php:278). The server clock is UTC (`config/app.php:86`). The GTM stage probability and category table `gtm_stage_settings` was retired with the Forecast screen. [V: migration 2026_12_27_090200] | The `forecast_category` picklist exists. Opportunities carry a per-deal `probability`. | Fiscal-year and quarter definition, plus stage-to-probability and category defaults (see the stage row). | Snapshot arithmetic stays. | H |
| **Lead scoring and routing** | The allowed scoring fields and operators are code constants (LeadScorer.php ALLOWED_FIELDS). No score bands (hot/warm/cold) exist. [V] | `crm_lead_scoring_rules`, `crm_lead_assignment_settings` and the rotation members are per-organisation (LeadScorer.php, LeadAssigner.php). Field Settings tab. | Score-to-rating bands, qualify and auto-convert thresholds, source or territory routing, first-response target. | The rule CRUD stays in Field Settings. | M |
| **Lead sources, territories, account tiers** | `lead_source` is a picklist. I found no territory or account-tier concept in `app/`, apart from the Geo zones. Region is a fixed six-zone India model (`app/Domain/Geo`). [V by grep] | Picklist (global). Geo spine (owner-decided 1 Dec). | Territory definitions (geo, owner, product) and an account-tier policy. Both are new. | Geo data stays in Domain/Geo. | M |
| **Lead follow-up cadence** | Defaults in LeadAutomationPresets.php:30-37: intervals '2,4,7' days, max 4 attempts, window 09:00-17:00, weekdays only, timezone `config('app.timezone')` (UTC). Meeting slots come from env (`CRM_MEETING_*`, config/crm.php). [V] | Each installed workflow recipe holds its own parameters. | A tenant default for the working window, timezone and cadence. | Per-workflow overrides stay. | M |
| **Quote / order / invoice** | Stage names `'Draft'`, `'Rejected'`, `'Expired'` (QuoteBuilder.php:32,63) and the preset default `'Shipped'` for invoicing (LeadAutomationPresets.php:39). Quote validity has no default and no auto-expiry (only `valid_till` exists). Payment terms default is 30 days, only inside a preset (:36). Overdue is computed on `now()->toDateString()`, which is UTC (InvoiceSweep.php). [V] | Stage picklists (`quote_stage`, `so_stage`, `invoice_stage`). Price books. | Default validity days with auto-expire, payment terms, overdue reminder cadence, and which stage means "ready to invoice". | Line maths stays in the CRM controllers. | M |
| **Document numbering** | Only leads are sequential: `LD-` plus 5 digits, one global counter `lead:all` (LeadNumber.php). Every other number is random: `INV-`/`QT-`/`SO-`/`PO-`/`OPP-`/`ORG-`/`CAM-`/`TT-` plus `Str::upper(Str::random(8))` (CrmInvoiceController.php:174, CrmQuoteController.php:189, CrmSalesOrderController.php:167, CrmPurchaseOrderController.php:168, CrmOpportunityController.php:251, CrmCampaignController.php:160, OnboardingTicket.php:63). [V] | `NumberSequence` is a generic atomic counter (key `<name>:<scope>`, table g2g_number_sequences). It holds no prefix, padding or reset rule. | Series per document type per organisation: prefix, padding, reset (never or yearly), fiscal-year token. Random numbers cannot satisfy invoice-series law in India. [I] | The counter engine stays in Domain/Numbering. | H |
| **Discount approval** | None. Discount percent is only validated 0-100 (CrmQuoteController.php:375). I found no approval hook anywhere in CRM sales. [V by grep] | The approval engine exists but only for 8 non-CRM points (see section 5). | Discount and amount thresholds with an approver ladder for quote, order, PO and invoice. | The engine stays in Automation/Platform. | H |
| **Tax** | Tax is exclusive-only, half-up (TaxCalculator.php docblock). The GST slabs 0/5/12/18/28 are seeded by a command (CrmSeedGstRatesCommand.php:28). | `crm_tax_rates` per organisation (Field Settings tab). | The tax mode (inclusive or exclusive), default tax rate and rounding rule. | The rate list stays in Field Settings. | M |
| **Outreach rules** | The daily cap is env-global: `gtm.outreach.daily_cap`=50 (OutreachMailer.php:49,151) and `crm.email_daily_cap`=50 (CrmOutreachMailer.php:67). Second-approver, batch size and stale minutes are also env-only (config/gtm.php). Gate rules (banned phrases, 150-char subject, 1500-char body, 1 link) are global (config/outreach_gate.php). I found NO per-contact frequency cap and NO quiet hours for CRM or GTM email. [V] | Suppression list per organisation (`gtm_suppressions`). Per-tenant SMTP. The sending switches are env only, and sending is off. | One per-organisation outreach policy: daily cap per channel, per-contact frequency, quiet hours and window, second approver. | The content-safety checks (banned phrases, claims) stay in OutreachGate. | H |
| **Activity health thresholds** | "Quiet after 14 days" exists three times: `gtm.deals.quiet_after_days` (config/gtm.php), `crm.opportunity.inactive_days` (config/crm.php) and `deals_quiet_days` (Intelligence/Support/Thresholds.php). Health bands 70/40, 60 quiet days and a 60-day renewal alert are env-only. | Env only. | One tenant setting with one reader. | Detector logic stays. | M |

## 2. Support and service (inside CRM)

| Process | HARDCODED | ALREADY configurable | Gap | Stays | Sev |
|---|---|---|---|---|---|
| **Ticket SLA** | The due time is wall-clock: `created_at + response_hours` (TicketSlaCalculator.php:35). There is no business-hours or holiday calendar. Only a response target exists, no resolution target. [V] | `crm_sla_policies` per organisation and priority, with `escalate_to_user_id` and `auto_reassign_on_breach` (migration 2026_12_01_080000). Priority and severity are picklists. | Business-hours and holiday-aware SLA clock, resolution targets, a multi-step escalation ladder. | Per-priority hours stay in Field Settings. | H |
| **Messages for support** | `ticket.sla_breached` is hardcoded "mandatory" (MessageTypes.php:22-47). | Per-organisation wording in `g2g_comm_template`. | Policy for which notices are mandatory (the whole mandatory/optional map is hardcoded). | Template wording stays in Communication. | L |

## 3. Communication

| Process | HARDCODED | ALREADY configurable | Gap | Stays | Sev |
|---|---|---|---|---|---|
| **Mode, caps, quiet hours** | Caps cover only email, sms and whatsapp (RulesService.php:25). Quiet hours apply only to sms and whatsapp of optional types (Resolver.php:249-256). Timezone is "read only" (RulesService.php:19). The default zone is `Asia/Kolkata` (When.php:15). [V] | `comm.mode`, `comm.cap.<channel>`, `comm.quiet`, `comm.inherit_from_parent`, `comm.timezone` in `tenant_setting` (Store/Settings.php:20-26); the Rules tab writes them. | `comm.timezone` should come from the shared organisation timezone. Quiet hours for email are a policy question. | The Rules screen, templates and accounts stay in the Communication session. | M |
| **CRM/GTM outreach vs Communication** | I found no reference to the Communication domain in app/Http/Controllers/Api/Crm, app/Domain/Gtm, app/Domain/Crm or app/Services/Crm. [V by grep] The CRM and GTM mailers therefore appear to bypass `comm.cap.*`, quiet hours and mode. [I] | n/a | One outreach policy that both the Communicator and the two mailers obey. | The Communicator stays the sender. | H |

## 4. Cross-cutting: Money, Numbering, calendar, locale

| Item | HARDCODED | ALREADY configurable | Gap | Sev |
|---|---|---|---|---|
| **Currency** | The catalogue is 12 fixed currencies in `config/currencies.php`, and the FE copy `lib/money/currencies.ts` must match it. The default comes from `org.currency` else INR (Currencies.php:69-87). There is no exchange rate; forecasts keep currencies apart. The settings API accepts any 3-letter code, but anything outside the 12 falls back to INR (OrganizationSettingsController.php:140). [V] | `org.currency` in TenantSettings, read only by the product-master default. | Enabled currencies, base currency, optional rate table, one validation list. | M |
| **Timezone** | At least 7 independent sources: `org.timezone` (read only by Automation), `signals.timezone` (config/signals.php:30), `audit.display_timezone` (AuditQuery.php:306), reports (`'Asia/Kolkata'` literal fallback, ReportQueryExecutionService.php:266), `crm.meeting.timezone`, `comm.timezone`, and the UTC app default. [V] | `org.timezone` default `Asia/Kolkata` (TenantSettings.php DEFAULTS). | One organisation timezone that every reader uses. | H |
| **Fiscal year, working days, week start** | Stored but read by nothing. The API itself reports `enforced.calendar=false` ("Nothing reads the working week or the financial year") and `enforced.formats=false` (OrganizationSettingsController.php, the `enforced` block, about lines 83-103). [V] | `org.financial_year_start_month`, `org.working_days` (mask `1111100`), `org.week_start`. Holidays exist only in HRMS (`hrms_holidays`). | A readable calendar service: fiscal periods, working-day test, holiday list, business hours. | H |
| **Date and number format** | Stored (`org.date_format`, `org.number_format`) but the FE hardcodes `'en-IN'` in 83 occurrences across ts/tsx files (50 files under components, lib, app and hooks). [V by grep; the count may include tests] | Settings > Organisation defaults screen exists (`components/settings/sections/organization-defaults-section.tsx`). | A shared formatter that reads the setting. | M |

## 5. Process and Automation approvals

| Process | HARDCODED | ALREADY configurable | Gap | Stays | Sev |
|---|---|---|---|---|---|
| **Approver ladders and thresholds** | Eight registered points only: leave, attendance regularisation, requisition, offer, offboarding, mobility, competency review, task execution (config/platform_services.php:188 onward). Approver types are reporting manager, department head, role, user (:362). Escalation actions are none, remind, escalate, auto_approve, auto_reject; the automatic ones are off unless `G2G_PLATFORM_AUTO_DECIDE` is set (:396-418). No CRM point. [V] | Chains per flow key in the workflows table, each step with role or user, `sla_hours`, `on_breach`. Conditions are `field op value AND ...`, numeric only, fail closed (Services/Platform/WorkflowConditionEvaluator.php). The Workflows screen is the editor. | CRM approval points (discount, quote, PO, invoice) and organisation default ladders. | Chain editing stays in Workflows. The Workflows session owns it. | H |
| **Process Builder assignees** | Assignee kinds are a fixed list in code (AssigneeResolver.php docblock). | Per-process steps. | Probably none for Master Setup. [I] | | L |
| **GTM workflow second-approver** | `gtm.workflows.require_second_approver` is env-global. | None. | Organisation policy (see outreach). | | M |

## 6. Is there a reusable policy or settings abstraction?

| Candidate | Used by | Limits |
|---|---|---|
| **`tenant_setting` plus `TenantSettings`** (best base) | Organisation defaults and security, per-role settings, Communication (`comm.*`), Payroll FlatCapRule, ReportingLineValidator, Money Currencies, Automation timezone, CrmSeedGstRates. [V: grep] | `DEFAULTS` is a closed class constant; `comm.*` and `payroll.*` bypass it by writing the table directly. Values are strings, one per key. Scope is tenant only (no branch, group or module). Validation lives in each controller, not per key. The `enforced` flags are hand-set booleans. Every `get()` is a query (no cache). No effective dating or per-key history in the store. It had 0 rows on dev and db3 in the 14 Dec measurement [D], so there is nothing to migrate. Live is MariaDB 10.1 with no JSON column, so ladders and tables do not fit. |
| **Platform registry plus approval chains** (`config/platform_services.php`, ApprovalEngine) | 8 approval points | It is a catalogue of what can be approved, not a values store. No CRM subjects. Owned by the Workflows session. |
| **Field Settings registry** | Fields and picklists across modules | Fields only, not policies. Owned by another session. |
| **`Intelligence\Support\Thresholds`** | Detectors | Code constants plus `config/intelligence.php`; not per-tenant. |
| **Bespoke tables** (`crm_tax_rates`, `crm_sla_policies`, `crm_lead_scoring_rules`, `crm_lead_assignment_settings`, `crm_lead_capture_settings`, `g2g_agent_autonomy`) | One module each | Each has its own controller and shape; none is reusable. |
| **env-driven `config/*.php`** (`crm.php`, `gtm.php`, `crm_sales.php`, `outreach_gate.php`, `signals.php`) | CRM and GTM | Per deployment, not per organisation. A change needs an env edit or a deploy. |

[I] Recommendation: build Master Setup on `tenant_setting` and `TenantSettings`. Add a typed key registry (type, bounds, default, owner module) in place of the bare `DEFAULTS` map. Keep structured tables (series, stage semantics, ladders) as small dedicated tables beside it.

## 7. Top 10 Master Setup areas, ranked

1. **Pipeline stage semantics:** open/won/lost class, default probability, forecast category, entry rules, loss reasons. It removes about 10 string literals, and the GTM and CRM vocabularies disagree today.
2. **Outreach and message policy:** per-organisation daily cap, per-contact frequency, quiet hours, second approver. Today it is env-global and the CRM and GTM mailers do not appear to obey Communication.
3. **Organisation calendar and timezone:** replaces 7 timezone sources, and gives SLA, follow-ups, sweeps and forecasts one clock.
4. **Document numbering series:** prefix, padding, reset and fiscal token for every document. Today six types are random strings.
5. **Commercial approval policy:** discount and amount thresholds feeding the existing approval-chain engine. CRM has none today.
6. **Currency and tax policy:** enabled currencies, base currency, tax mode, rounding.
7. **Support SLA calendar and escalation:** business-hours-aware clock, resolution targets, ladder.
8. **Lead qualification and routing policy:** score bands, thresholds, territory and source routing, first-response target.
9. **Commercial terms defaults:** quote validity with auto-expire, payment terms, overdue reminder cadence.
10. **Activity-health thresholds:** one value instead of three copies of "14 days", plus health bands and renewal alert days.

## 8. Cross-cutting settings that belong in ONE shared place

- Organisation timezone (replacing the 7 sources in section 4).
- Fiscal-year start month, and the quarter and period definitions derived from it.
- Working-day mask, week start, holiday calendar (HRMS holidays today) and business hours.
- Base currency and enabled currencies, plus rounding and tax mode.
- Date, number and locale formats, enforced by a shared FE formatter.
- Numbering series registry (prefix, padding, reset, fiscal token).
- Outreach and notification quiet hours and window, using the same timezone.
- Approval threshold and ladder defaults, referenced by CRM, HR and Talent.
- A default activity-health threshold set.

## Key files

- `C:/Users/MILAN/Downloads/hp_erp/app/Services/Organization/TenantSettings.php`
- `C:/Users/MILAN/Downloads/hp_erp/app/Http/Controllers/Api/Organization/OrganizationSettingsController.php`
- `C:/Users/MILAN/Downloads/hp_erp/config/crm_sales.php`
- `C:/Users/MILAN/Downloads/hp_erp/config/gtm.php`
- `C:/Users/MILAN/Downloads/hp_erp/config/crm.php`
- `C:/Users/MILAN/Downloads/hp_erp/config/platform_services.php`
- `C:/Users/MILAN/Downloads/hp_erp/app/Domain/Communication/Store/Settings.php`
- `C:/Users/MILAN/Downloads/hp_erp/app/Domain/Numbering/NumberSequence.php`
- `C:/Users/MILAN/Downloads/hp_erp/app/Domain/Crm/Sales/OpportunityGtmSyncBridge.php`
