# G2G Customer Portal and customer implementation: plan (25 Dec 2026)

## Tamara mate tunk ma (approve karta pehla aa vaancho)

Tame puchhyu ke shu best rahe. Maro nirnay:

1. **Alag "Support Project" pachho nahi.** Dar customer na dar product mate Task Management ma ek **sadu project** banse ("Product A – ABC Company"), category **"Customer implementation"** (filter mate). Product nu development project alag j rahe ane product sathe link thay.
2. **Customer ne sirf e j dekhay je team "Show to customer" kare.** Standard steps pehlethi ticked; pachhi umerelo koi pan task (development ke bija department no) default ma andar j rahe.
3. **Task → customer automatic:** implementation plan na task ma customer jate aave; ticket ke meeting/follow-up mathi banela task ma pan (jo "linked tasks" setting on hoy). Sidho "Create task" karo to ek **optional "Customer" box**. Department na naam par kai nirbhar nahi: kaam vyakti ne apay che.
4. **Support team** mate Support ma **"Customer Products"** list: kone shu kharidyu, ketlu thayu, due date, owner, open tickets, customer taraf thi shu baki. Aa project screen nathi; kholo to e j sadu project ane Gantt khule.
5. **Tickets ane FAQ aaj na j.** Navi ticket/FAQ/invoice system nahi.
6. **Portal:** alag login ane alag screens (Home, Products, Support, Billing, Help). Contact ne invitation link thi account male ane potano password set kare. `customer` password sirf demo account mate. Badha contacts quotations/invoices joshe.

## Context

G2G users' customers have no G2G login. They need to see what they bought, how far implementation is, raise and follow tickets, and get quotes and invoices. Today nothing records "this customer owns this product", nothing is marked customer-visible, and contacts cannot log in. The goal is one chain: Product → Project → Lead → Opportunity → Customer → Purchased product → Implementation → Portal → Support.

## The prompt I will execute (your task, deeper, same scope)

> Build the Customer Portal and implementation tracking in my original task (saved word for word as `docs/customer-portal/_original/TASK-AS-PASTED.md`). Add nothing to its scope and drop nothing.
>
> 1. **Start from raw material:** live rows and column shapes (read-only, counts only, no personal data in files), the code on each hop from lead to support, my recorded decisions in the repo, and primary standards (NIST SP 800-63B-4, OWASP ASVS 5.0 and API Top 10, WCAG 2.2, NN/g status-tracker research). Summaries, migration files and agent reports are leads to check.
> 2. **Do what a senior team does unasked:** name the event that makes a customer own a product and record it once; hide everything from customers until published; keep the promised date beside the current one, with the reason and "waiting on you"; write abuse cases before screens; handle contact changes, leavers and merges; fix the defects the portal would expose.
> 3. **Use named methods:** one source of truth per fact; API contract before parallel work; abuse cases as tests; migrations rehearsed on the live database's version; design with `impeccable` and Anthropic `frontend-design`, review with `web-design-guidelines` and `dataviz` (never Unslop).
> 4. **Prove it with something other than you or me:** the database engine, the repo's guard tests, the compilers, pass/fail isolation tests, portal numbers reconciled with independent SQL, an accessibility scanner. Another agent's review does not count. Say what still needs a real customer.
> 5. **My decisions:** no separate Support Project; no dependence on department names; existing tickets and FAQ; all of a customer's contacts see quotes and invoices; additive migrations may go to db3 (dry run, one file at a time, no data writes, no menu rows); push to `Milan-2` / `milan1`; no merge, no deploy, no messages to real people.
> 6. **Work rules:** keep `docs/customer-portal/00-PROGRESS.md` current and resume from it; at most 3 agents at once, one owner per file; minimal testing beyond item 4; never claim production verification. Finish with a short Gujarati (Latin letters) report on my eleven items, your checks separate from my testing.

## Verified facts that shape the design

| Fact (checked 24–25 Dec) | Consequence |
|---|---|
| No record of "customer owns product". [OpportunityWon.php](app/Domain/Crm/Sales/OpportunityWon.php) is called from all six Closed Won paths | Record it there |
| Live: all `crm_products` rows are soft-deleted; leads and opportunities use `product_master_id` | "Product" = `g2g_product_master` |
| Live, not deleted: 3 Closed Won, 105 contacts (all with email and mobile, no duplicates), 3 tickets (none has a product); 1 of 13 projects has a customer | Small backfill; email or mobile login works |
| A quote made while the deal has no organisation stays blank; its order and invoice copy the blank | Fill it on win, or customers miss documents |
| Ticket comments have no internal/customer flag; the first comment counts as SLA response | Default internal; only staff replies count |
| 51 files look up Sanctum tokens directly, which returns a token owned by any model | Portal gets its own token table, never Sanctum |
| 22 Dec: "Support Projects" deleted on owner's instruction ([addendum](docs/project-management-merge/CONTRACT-ADDENDUM-2.md)) | No `project_kind`, no tickets tab on projects |
| Live is MariaDB 10.1; dev is 10.11 and its disk is full | Rehearse on a local 10.1 |
| Calendar events already link to Lead, Contact, Organisation, Opportunity or Ticket; tickets and meetings become tasks only when `TASK_LINKS_ENABLED` is on (off by default) | Derive the customer from links; do not flip the flag, report its live value if readable |

## Security fix first (separate commit, deployable alone)

`GET /table_data` ([web.php:242](routes/web.php#L242), [AJAXController.php:200](app/Http/Controllers/AJAXController.php#L200)) answers without login, and `password_reset_tokens` holds plaintext tokens that nothing there treats as sensitive. That allows account takeover where there is no 2FA. Deny `password_reset_tokens`, `personal_access_tokens`, `sessions` and `crm_portal_*` to every caller, after checking no screen reads them. The wider anonymous read (for example `crm_contacts` by tenant number) is reported, not changed.

## Database (approval covers these files on db3)

All additive; `sub_institute_id` NOT NULL; no foreign keys; no JSON; raw DDL for MariaDB, Blueprint for tests.

| Migration `2027_02_01_…` | Adds |
|---|---|
| `090000_create_crm_product_projects` | product ↔ project links |
| `090100_create_crm_customer_products` | organisation, product, source deal, status, project, owner, start, promised and current date |
| `090200_create_crm_implementation_tables` | `crm_implementation_steps` (per product), `crm_implementation_items` (visible, customer wording, customer action), `crm_customer_updates` |
| `090300_create_crm_task_customers` | the optional customer on a task |
| `090400_create_crm_portal_tables` | `crm_portal_accounts`, `crm_portal_tokens` (hashed) |
| `090500_add_portal_columns_to_crm_tickets` | product, source, contact, visibility; `crm_ticket_files` |
| `090600_add_portal_columns_to_crm_faqs` | product, show in portal |
| `090700_add_customer_products_menu` | menu row: **written, not applied to db3** (your deploy step) |

New pointer columns are registered in [ProductPointers.php](app/Domain/ProductMaster/ProductPointers.php), [OrganisationReferences.php](app/Domain/OrgAccounts/OrganisationReferences.php) and the contact registry.

## How it works

- **Purchase:** Closed Won → one `crm_customer_products` row (safe to repeat) → fill blank organisation on that deal's quotes, orders and invoices → raise the linked Customer Success account using its existing writer. Manual "Add product" on the organisation; `portal:backfill` (dry run by default) for past deals.
- **Product ↔ project:** link from the product page or project header; the project shows a product chip.
- **Start implementation:** start date, days (default 20, calendar), owner, steps from the product (else Setup, Configuration, Data, Users, Training, Handover). Creates an ordinary project, workstreams, milestones and real tasks through [TaskPublisher.php](app/Services/Tasks/TaskPublisher.php), so My Tasks, Calendar and Gantt work unchanged.
- **Customer progress:** completed visible steps ÷ visible steps ("6 of 10"). Staff see that beside the all-work figure, plus "View as customer" built by the same server code.
- **Accounts:** invite from the People tab (one or all; copy link, or email only if the organisation's outbound mail is on). Link is hashed, single use, 72 hours. Password 8+ with a blocklist and lockout (NIST asks 15 for password-only; 8 is the ASVS floor). Changed email or mobile, or a removed contact, ends access.
- **Tickets:** portal tickets land in existing Support; staff choose "Reply to customer" or "Internal note" (default). Older tickets stay hidden until staff show them. Files are private and served only after a permission check.
- **Billing:** quotes at Sent, Accepted, Rejected, Revised, Expired; invoices at Sent, Paid, Credit Invoice. Draft, Cancelled and blank are hidden, and G2G says why. PDFs reuse the existing templates without writing to the document library.

## Code

- **Backend (hp_erp):** `app/Domain/CustomerPortal/`, `routes/portal.php` with its own `portal.auth` (tenant and organisation come only from the token), staff endpoints under `/api/crm`; edits to `OpportunityWon`, `CrmTicketController`, quote/invoice PDF, FAQ.
- **Portal (g2gv0):** `app/portal/**` without the internal providers in [layout.tsx](../../next/g2gv0/app/layout.tsx), server proxy `app/api/portal/**` keeping the session in an httpOnly cookie, guard in [proxy.ts](../../next/g2gv0/proxy.ts). Mobile first. Timeline: phases and milestones; read-only Gantt on desktop if it runs cleanly outside the internal app.
- **G2G screens:** organisation "Products" tab, [People tab](../../next/g2gv0/components/domain/crm/people/people-tab.tsx) access column, product page (projects, steps, customers), Support "Customer Products", [ticket page](../../next/g2gv0/components/domain/crm/ticket-detail-page.tsx), FAQ toggle, [task form](../../next/g2gv0/components/domain/task/create-task-modal.tsx) customer field.

## Order of work

1. Fetch (both remotes moved since I read them), private worktrees, re-check the facts above, record baseline test failures, save prompt, progress and contract.
2. Security commit.
3. Migrations, proved up/down/up on a local **MariaDB 10.1.48** (official zip from archive.mariadb.org, throwaway folder) loaded with live's structure only and invented demo rows.
4. Three agents in parallel: lifecycle back end; portal auth and API; portal screens.
5. One agent for G2G screens; I integrate.
6. Proof run, then db3: `--pretend`, apply `090000`–`090600` one `--path` at a time, verify, log in `DB-CHANGELOG.md`; stop on first error.
7. Rebase, re-check, fast-forward push to `Milan-2` / `milan1`, compare links, Gujarati report.

## Verification

- [ ] Migrations apply and roll back on MariaDB 10.1.48
- [ ] Guard tests in `tests/Unit` (product, organisation, contact pointers; audit routes; send sites) show no new failure
- [ ] Isolation tests: another company, another tenant, employee token on portal, portal token on G2G, `/table_data`
- [ ] `tsc --noEmit` and `next build`
- [ ] One 1–2 minute browser pass on local data: invite → log in → progress → ticket with file → staff reply → invoice PDF, with axe at 360 px and desktop
- [ ] Portal totals equal direct SQL on the same rows

**Not claimed:** full testing, live verification, or usability. For usability, ask one real contact to find the ready date, raise a ticket and download an invoice without help.

## Limits and your deploy steps

- You: merge and deploy, run `090700`, run `portal:backfill` (dry run, then `--apply`), set `PORTAL_URL`, and `PORTAL_DEMO_TENANTS` with `portal:demo` for a demo login. A separate portal hostname is recommended.
- Automatic customer tagging from a ticket or meeting needs linked tasks switched on; implementation-plan tasks and the "Customer" box work without it.
- No SMS or WhatsApp sending and no virus scan on uploads (type and size limits only).
- Project screens filter by school year, so an implementation crossing the year switch can drop from them; the portal and Customer Products will still show it.
