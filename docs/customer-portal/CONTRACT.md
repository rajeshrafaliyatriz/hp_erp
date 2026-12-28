# Customer Portal: build contract

One source of truth for tables, rules, API shapes and file ownership. If the code must differ, change this file in the same piece of work and say so in your report.

## 0. Rules for everyone working on this

- Work only in your private worktree and only in the files your row in section 8 gives you. Never touch `D:\Vivek Work\laravel\hp_erp` or `D:\Vivek Work\next\g2gv0`.
- Do not run git commands that write (add, commit, stash, reset, checkout, pull, push). The integrator commits.
- Do not connect to any database server. Tests use SQLite in memory and create the tables they need. Never create a `.env` file.
- Send no e-mail, SMS or WhatsApp. Never write secrets or real personal data into any file.
- Read the existing code before using it. If something in this contract does not exist or is wrong, report it; do not invent a replacement silently.
- Back end tests: `APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')" php vendor/bin/phpunit <files>`.
- Keep the repository's style: `DB::table` queries (CRM has no models), `{status, message, data}` JSON, `ResolvesApiIdentity` for staff, comments that say why.

## 1. Words and values

| Thing | Values |
|---|---|
| Customer product status | `not_started` "Not started", `in_progress` "Being set up", `on_hold` "On hold", `live` "Live", `cancelled` "Cancelled" |
| Step / item state | `upcoming`, `in_progress`, `on_hold`, `done`. From a linked task: `COMPLETED` → done, `IN-PROGRESS` → in_progress, `ON HOLD` → on_hold, anything else → upcoming |
| Portal account status | `invited`, `active`, `suspended`, `revoked` |
| Ticket status (existing) | `Open`, `Wait For Response`, `Closed`. Portal labels: "Open", "Waiting for your reply", "Closed" |
| Ticket priority (existing) | `Normal`, `High`, `Urgent` |
| Comment visibility | `internal` (default), `customer` |
| Quote stages a customer sees | `Sent`, `Accepted`, `Rejected`, `Revised`, `Expired` |
| Invoice stages a customer sees | `Sent`, `Paid`, `Credit Invoice` |
| FAQ a customer sees | `status = 'Published'` and `portal_visible = 1`, general or for a product the organisation has |

"Product" always means `g2g_product_master` (column `product_master_id`). `crm_products` is not used for anything new.

## 2. Database

All in `database/migrations/2027_02_01_*` (written; do not edit). New tables: `sub_institute_id` NOT NULL, no foreign keys, no JSON, nullable timestamps.

| Table | Columns that matter |
|---|---|
| `crm_product_projects` | product_master_id, project_id, created_by. No unique key (a product merge must be able to move rows): check before inserting |
| `crm_customer_products` | organization_id, product_master_id, opportunity_id, status, project_id, owner_id, purchased_on, start_date, promised_date, target_date, delay_reason, went_live_on, notes (internal), portal_visible (default 1), created_by, updated_by, deleted_at. Unique (tenant, opportunity_id): one row per deal |
| `crm_implementation_steps` | product_master_id, title, customer_label, offset_days, sort_order, customer_visible, needs_customer, deleted_at (the plan template) |
| `crm_implementation_items` | customer_product_id, kind (`step`, `task`, `action`), title, customer_label, customer_note, customer_visible (default 0), needs_customer, state, task_id, milestone_id, due_date, done_at, sort_order, deleted_at |
| `crm_customer_updates` | organization_id, customer_product_id, kind (`update`, `date_change`), title, body, published_at (null = draft), author_id, deleted_at |
| `crm_task_customers` | task_id, organization_id. Unique (tenant, task_id) |
| `crm_portal_accounts` | contact_id, organization_id, login_email, login_mobile, password_hash, status, status_reason, perm_billing (1), perm_tickets (1), is_demo (0), failed_attempts, locked_until, invited_at, invited_by, activated_at, last_login_at, password_changed_at. Unique (tenant, contact_id), (tenant, login_email), (tenant, login_mobile) |
| `crm_portal_tokens` | account_id, kind (`invite`, `reset`, `session`), token_hash (SHA-256 hex), expires_at, used_at, last_used_at, ip, user_agent |
| `crm_tickets` (added) | customer_product_id, source (`portal` or null), portal_visible (0), last_customer_reply_at |
| `crm_ticket_comments` (added) | visibility (`internal`), contact_id (set = written by the customer; then created_by is null) |
| `crm_ticket_files` | ticket_id, comment_id, contact_id, uploaded_by, file_name, mime_type, size, storage_path, checksum_sha256, visibility, deleted_at |
| `crm_faqs` (added) | product_master_id, portal_visible (0) |

## 3. Rules

**Default deny.** A customer sees a row only when: it belongs to their tenant AND their organisation AND it is published to them (product `portal_visible`, item `customer_visible`, update `published_at`, ticket `portal_visible`, comment/file `visibility = customer`, document stage in the lists above). Anything else is "not found" (404), never 403.

**Identity.** Staff: `ResolvesApiIdentity`, never the request body. Portal: tenant, organisation and contact come only from the portal session token. Never accept them from the client.

**Purchase.** When an opportunity is won (`OpportunityWon::apply`, inside its transaction): if it has a `product_master_id`, ensure one `crm_customer_products` row (status `not_started`, `purchased_on` today, owner = opportunity owner); then fill a NULL `organization_id` on the quotes (by `opportunity_id`), sales orders (by `opportunity_id` or `quote_id`) and their invoices (by `sales_order_id`) of that deal. Idempotent. Must never make the win fail (keep the existing try/catch behaviour).

**Implementation start** (once per customer product; 409 if it already has a project). Creates an ordinary Task Management project: name `"{product} - {organisation}"`, category `implementation`, manager and member = owner, start date, due = start + days (default 20 calendar days), `crm_organization_id`, `crm_opportunity_id`, `client_name`, `syear` = request's or `TenantSyear::for()`; one workstream "Implementation"; per step one milestone and one task (through `TaskPublisher::publish`, due dates spread evenly or by `offset_days`), linked in `task_management_project_tasks`; one item per step. Sets status `in_progress`, `promised_date` = `target_date` = due.
Default steps: Setup, Configuration, Data, Users, Training, Handover (Data and Users `needs_customer`; all `customer_visible`).

**Progress** = done visible items ÷ visible items (percent rounded). Staff also see "all work" = completed ÷ all tasks of the project (not deleted).

**Dates.** `promised_date` is never overwritten after start. Changing `target_date` to a different day writes a published `date_change` update; if it is later than promised, `delay_reason` is required.

**Task → customer** (read, first match): implementation item's task → that organisation; task in a project with `crm_organization_id`; task linked to a ticket (`task_links`, source ticket) → ticket organisation; task linked to a calendar event linked to an organisation, contact, opportunity or ticket; else the manual `crm_task_customers` row. Only the manual value is editable.

**Portal tickets.** New: `status Open`, `source portal`, `portal_visible 1`, `created_by NULL`, `contact_id` = the contact, `organization_id` from the account, `assigned_to` = the customer product's owner if any. A customer reply stores `visibility customer`, `contact_id`; sets `last_customer_reply_at`; if the status is `Wait For Response` or `Closed`, change it to `Open` through `TicketStatusLedger::change(..., actorId 0)`. Notify the assigned person with `NotificationController::notify($tenant, $userId, 'portal_ticket', $title, $body)`.
**Staff replies.** Comment `visibility` defaults to `internal`. A `customer` reply is allowed only when the ticket is `portal_visible` (422 otherwise). SLA `first_response_at`: for `source = portal` only a `customer`-visible staff reply sets it; other tickets keep the old rule (any comment).

**Accounts.** A contact can be invited when it has an organisation and an e-mail or mobile. `login_email` = lower-cased e-mail; `login_mobile` = digits only, leading `00` dropped, a 10-digit number gets the default country code (`config portal.default_country_code`), an 11-digit number starting `0` loses the `0` and gets it. The same function normalises what is typed at login.
- Invite / reset link: 32 random bytes, stored only as SHA-256, single use, 72 hours (self-service reset: 1 hour). A new link replaces older unused ones.
- Password: 8 to 128 characters, no composition rules, refused if in the blocklist (common passwords, "customer", "password", the person's name, e-mail local part, mobile, supplier name).
- Lockout: 10 wrong passwords lock the account 15 minutes. Also rate-limit by login id (5 per minute) with a generous per-IP ceiling (all portal traffic may come from one front-end server).
- Session: 32 random bytes, stored as SHA-256; ends after 72 hours idle or 14 days; logout, password change, disable and suspension revoke.
- On every request the account is checked against its contact: contact deleted, organisation changed, or login e-mail/mobile no longer the contact's → status `suspended` with a reason, sessions revoked.
- Demo accounts (`is_demo`) may use the password `customer`; they can sign in only while their tenant is listed in `portal.demo_tenants`.
- Login answers never reveal whether an account exists. If one login id matches accounts at several suppliers with the same password, return `choices` and a short-lived encrypted `chooseToken`.
- `perm_billing` = 0 hides quotes and invoices (404) and billing figures; `perm_tickets` = 0 hides tickets.

**Files.** Types: `config documents.allowed_extensions`; 10 MB each, 5 per message. The portal screens also keep one message under 4 MB in all (`NEXT_PUBLIC_PORTAL_MAX_UPLOAD_MB`), because uploads pass through the front end's server and Vercel limits a request body to 4.5 MB. Stored with `DocumentStorageService`, never in `document_library`. Download only through an endpoint that re-checks ownership and visibility; send `Content-Disposition: attachment` and `X-Content-Type-Options: nosniff`.

**PDFs.** Same Blade views and data as the staff PDF (`crm.quotes.pdf`, `crm.invoices.pdf`), rendered without writing to the document library.

**Mail.** Only through `app/Domain/CustomerPortal/PortalMail.php`, using `MailSender::mailer($tenant)` and only when `MailGate::allowedForTenant($tenant)` (the employee-invitation path: secret links must not sit in the message ledger). Add that file to the `SendSiteBaselineScanTest` baseline with a comment saying why.

**Config** (`config/portal.php`, written): `url` (PORTAL_URL), `demo_tenants`, `default_country_code` (91), session, invite and password settings.

## 4. Staff API (base `/api/crm`, `api.token`)

Rights: "org" = `platformright:/module/crm/marketing/organizations|/module/crm/support/organizations|/module/crm/support/tickets,view` for reads and the organisations pair `,edit` for writes; "contact" = the two contacts links; "product" = `/module/crm/sales/products`.

### 4.1 Customer products and implementation (routes/customer_products.php)

| Method and path | Body / query | Answer (`data`) |
|---|---|---|
| GET `customer-products` | organizationId, productId, status, search, page, per_page | `{items: CustomerProduct[], pagination}` |
| GET `customer-products/{id}` | | CustomerProductDetail |
| POST `customer-products` | organizationId, productId, purchasedOn?, ownerId? | Detail (201) |
| PATCH `customer-products/{id}` | status?, ownerId?, targetDate?, delayReason?, notes?, portalVisible? | Detail |
| DELETE `customer-products/{id}` | | soft delete |
| POST `customer-products/{id}/start` | startDate, durationDays? (1..730), ownerId, steps? `[{title, customerLabel?, customerVisible, needsCustomer, offsetDays?}]`, syear? | Detail (201) |
| GET `customer-products/{id}/customer-view` | | the CustomerView detail of section 6 (what the customer sees) |
| GET `customer-products/{id}/unlisted-tasks` | | `[{id, title, assigneeName, dueDate, state}]` project tasks not yet an item |
| POST `customer-products/{id}/items` | title, customerLabel?, customerNote?, customerVisible?, needsCustomer?, dueDate?, taskId?, createTask? `{assigneeId, dueDate}` | Detail |
| PATCH `implementation-items/{itemId}` | title?, customerLabel?, customerNote?, customerVisible?, needsCustomer?, state? (only without a task), dueDate?, sortOrder? | Detail |
| DELETE `implementation-items/{itemId}` | | Detail |
| GET, PUT `products/{productId}/implementation-steps` | PUT `{steps: [...]}` (empty = back to default) | `{isDefault, steps}` |
| POST `organizations/{orgId}/customer-updates` | title, body, publish, customerProductId? | update |
| GET `organizations/{orgId}/customer-updates` | | update[] (drafts included) |
| PATCH, DELETE `customer-updates/{id}` | title?, body?, publish? | update |
| GET `product-projects` | productId or projectId | productId: `[{id, projectId, projectName, projectCode, status, progress, startDate, dueDate}]`; projectId: `{products: [{id, productId, productName}], implementation: null or {customerProductId, productName, organizationId, organizationName}}` |
| POST `product-projects`, DELETE `product-projects/{id}` | productId, projectId | link |
| GET, PUT `task-customer` | taskId (PUT also organizationId or null) | `{organizationId, organizationName, source: implementation|project|ticket|calendar|manual|null, editable}`. Both need organisation view (or tickets view). PUT: organisation edit on any task, otherwise the caller's own task only (`task_allocated_to`, `task_allocated` or `created_by`), else 403; GET says `editable: false` for a task the caller may not set |

`CustomerProduct` = `{id, organizationId, organizationName, productId, productName, status, statusLabel, ownerId, ownerName, purchasedOn, startDate, promisedDate, targetDate, delayReason, wentLiveOn, projectId, projectName, projectCode, opportunityId, opportunityName, progress{done,total,percent}, work{done,total,percent}, openTickets, waitingOnCustomer, overdue, portalVisible, notes, createdAt}` (ids are strings, dates `YYYY-MM-DD`).
`CustomerProductDetail` = CustomerProduct + `items[{id, kind, title, customerLabel, customerNote, customerVisible, needsCustomer, state, stateSource: task|manual, taskId, taskTitle, assigneeName, dueDate, doneOn, sortOrder}]`, `updates[{id, kind, title, body, publishedAt, authorName, customerProductId}]`.

Also: `ProjectController` accepts category `implementation`. Command `portal:backfill {--apply} {--tenant=}` (dry run by default) applies the purchase rule to past won opportunities.

### 4.2 Ticket and FAQ changes (existing controllers)

- Ticket resource adds `source`, `portalVisible`, `customerProductId`, `customerProductName`, `lastCustomerReplyAt`; list accepts `source=portal`.
- PATCH `tickets/{id}/portal` `{portalVisible?, customerProductId?}` (ticket edit right).
- POST `tickets/{id}/comments` adds `visibility` and multipart `files[]`. Comment resource adds `visibility`, `authorType` (`staff`, `customer`), `authorName`, `files[{id,name,size,mimeType}]`.
- GET `tickets/{id}/files/{fileId}` downloads.
- FAQ store/update accept `portalVisible`, `productMasterId`; resource returns them and `productMasterName`.

### 4.3 Portal access (routes/portal.php, second group, "contact" rights)

| Method and path | Body | Answer |
|---|---|---|
| GET `organizations/{orgId}/portal-access` | | `{emailAllowed, portalUrlConfigured, contacts: [{contactId, name, email, mobile, isPrimary, canInvite, blockedReason, account: null or {status, reason, invitedAt, activatedAt, lastLoginAt, permBilling, permTickets}}]}` |
| POST `contacts/{contactId}/portal-invite` | send: `link` or `email` | `{activationPath: "/portal/activate?token=...", activationUrl (null without PORTAL_URL), emailed, expiresAt, kind}` |
| POST `organizations/{orgId}/portal-invite-all` | send | `{results: [{contactId, name, ok, reason, activationPath, activationUrl, emailed}]}` (contacts without an active account) |
| PATCH `contacts/{contactId}/portal-access` | permBilling?, permTickets? | account |
| DELETE `contacts/{contactId}/portal-access` | | revokes account and sessions |

`canInvite` is false with `blockedReason` when the contact has no organisation, or no e-mail and mobile, or its login id is used by another account of this tenant.

## 5. Portal API (base `/api/portal`, routes/portal.php, middleware `portal.auth` except auth)

The session token travels as `Authorization: Bearer`. 401 = not signed in (front end goes to login). 423/429 = locked or too many tries.

| Method and path | Body / query | Answer (`data`) |
|---|---|---|
| POST `auth/login` | login, password | `{token, expiresAt, me}` or `{chooseToken, choices: [{key, supplierName, organizationName}]}` |
| POST `auth/choose` | chooseToken, key | `{token, expiresAt, me}` |
| GET `auth/activation` | token | `{valid, kind, firstName, supplierName, loginHint (masked)}` |
| POST `auth/activate` | token, password | `{token, expiresAt, me}` |
| POST `auth/forgot` | login | always the same message |
| POST `auth/logout` | | |
| POST `auth/password` | currentPassword, newPassword | |
| GET `me` | | `me` = `{contact{name, email, mobile}, organization{id, name}, supplier{name}, permissions{billing, tickets}}` |
| GET `dashboard` | | `{products: Summary[], actions: [{type: step|ticket|invoice, title, detail, productId?, ticketId?, invoiceId?, dueDate?}], openTickets, unpaid: null or {count, totals: [{currency, amount}]}, updates: Update[]}` |
| GET `products`, `products/{id}` | | Summary[] / Detail (section 6) |
| GET `updates` | | Update[] |
| GET `tickets` | status (`open`, `closed`, all) | TicketSummary[] |
| POST `tickets` | multipart: subject (≤191), description (≤10000), priority, productId? (customer product id), files[] | TicketDetail (201) |
| GET `tickets/{id}` | | TicketDetail |
| POST `tickets/{id}/replies` | multipart: message (≤10000), files[] | TicketDetail |
| GET `tickets/{id}/files/{fileId}` | | file |
| GET `quotes`, `quotes/{id}`, `quotes/{id}/pdf` | | see below |
| GET `invoices`, `invoices/{id}`, `invoices/{id}/pdf` | | see below |
| GET `faqs` | search, productId? | `[{id, question, answer, category, productName}]` |

`TicketSummary` = `{id, number, subject, status, statusLabel, priority, productName, createdAt, updatedAt, lastReplyAt, needsYou}`. `TicketDetail` = summary + `{description, files[{id,name,size}], messages[{id, from: you|colleague|support, authorName, body, createdAt, files[]}]}`.
Quote = `{id, number, subject, stage, date, validTill, currency, total}`; detail adds `items[{description, quantity, unitPrice, discountPercent, taxName, taxPercent, total}], subtotal, discountAmount, taxTotal, shipping, adjustment, terms`.
Invoice = `{id, number, subject, stage, date, dueDate, currency, total, amountPaid, balanceDue, paymentStatus: Unpaid|Partially Paid|Paid, overdue}`; detail as for quote. An invoice in stage `Paid` is settled (`balanceDue` 0, `paymentStatus` Paid) even with no payment recorded.
Lists are newest first and capped at 200.

## 6. CustomerView (`App\Domain\CustomerPortal\CustomerView`)

The only reader of lifecycle data for customers; staff "View as customer" uses it too.

```php
CustomerView::products(int $tenant, int $organizationId): array            // Summary[]
CustomerView::product(int $tenant, int $organizationId, int $id): ?array   // Detail, null = not theirs or hidden
CustomerView::updates(int $tenant, int $organizationId, ?int $customerProductId = null, int $limit = 20): array // Update[]
```

`Summary` = `{id, productName, status, statusLabel, purchasedOn, startDate, promisedDate, targetDate, wentLiveOn, delayReason, progress{done,total,percent}, nextStep: null or {title, dueDate}, waitingOnYou, latestUpdate: null or {title, date}}`.
`Detail` = Summary + `{steps[{id, title, note, state, startDate, dueDate, doneOn, needsYou}], updates: Update[]}`. `title` is the customer label when set. Nothing internal (notes, owner, task ids, assignee names) appears.
`startDate` is the planned start of the step's task (`task.planned_start_date`), and null when there is none, when it is after the shown date, or when the step has no task: the screen then draws a single date, not a bar.
Starting an implementation sets each task's planned start to the day after the last step due before it, or the implementation's start date; the team can move it in the project's Gantt and the customer sees the move.
`Update` = `{id, kind, title, body, date, productName}`.

## 7. Front end (g2gv0)

**Portal** (`app/portal/**`, public wording, mobile first): `login`, `activate`, Home, `products`, `products/[id]`, `support`, `support/new`, `support/[id]`, `billing`, `billing/quotes/[id]`, `billing/invoices/[id]`, `help`, `updates`, `account`. No internal providers, menus or analytics from the employee app. Browser talks only to `app/api/portal/[...path]` (a server proxy), which keeps the token in an httpOnly, SameSite=Lax, Secure-in-production cookie `portal_session`, strips tokens from responses, checks `Origin` on writes and streams downloads. `proxy.ts` sends a visitor without the cookie from `/portal/*` to `/portal/login` (except login and activate).

**G2G screens** (employee app): organisation "Products" tab; People tab portal access; product page (linked projects, implementation steps, customers); Support "Customer Products" (`/module/crm/support/customer-products`); ticket page (reply type, files, show to customer, portal badge); FAQ "show in portal"; task form optional "Customer"; project header product chip; quote and invoice "visible to customer" note.

## 8. File ownership

| Who | Owns |
|---|---|
| Integrator | migrations, `config/portal.php`, `config/audit.php`, `bootstrap/app.php`, pointer registries, docs, git, database |
| A: lifecycle back end | `app/Domain/CustomerPortal/{CustomerView,CustomerProducts,Implementation,TaskCustomers,ProductProjects,CustomerUpdates,TicketConversation}.php`, `app/Http/Controllers/Api/Crm/{CustomerProduct,ImplementationItem,CustomerUpdate,ProductProject,TaskCustomer}Controller.php`, `routes/customer_products.php`, `app/Console/Commands/PortalBackfill.php`, edits to `OpportunityWon`, `CrmTicketController`, `CrmFaqController`, `ProjectController`, `tests/Feature/CustomerPortal/Lifecycle*Test.php` |
| B: portal auth and API | `app/Domain/CustomerPortal/{Portal*,DocumentPdf}.php`, `app/Domain/CustomerPortal/Auth/**`, `app/Http/Controllers/Api/Portal/**`, `app/Http/Controllers/Api/Crm/PortalAccessController.php`, `app/Http/Middleware/PortalAuth.php`, `routes/portal.php`, `app/Console/Commands/PortalDemo.php`, `tests/Unit/Communication/SendSiteBaselineScanTest.php` (one baseline line), `tests/Feature/CustomerPortal/Portal*Test.php` |
| C: portal screens | g2gv0: `app/portal/**`, `app/api/portal/**`, `components/portal/**`, `lib/portal/**`, `proxy.ts`, the minimum in `app/layout.tsx` |
| D: G2G screens | g2gv0: employee-app components and pages listed in section 7 |

A's ticket files logic used by both sides lives in `TicketConversation` (A owns it): `TicketConversation::storeFiles(int $tenant, int $ticketId, ?int $commentId, array $uploadedFiles, string $visibility, ?int $contactId, ?int $userId): array` and `TicketConversation::filesFor(int $tenant, int $ticketId, bool $customerOnly): array`. B calls these.

## 9. As built (25 December): where the code differs from the sections above

- The staff ticket routes `GET tickets/{id}/files/{fileId}` and `PATCH tickets/{id}/portal` are in `routes/customer_products.php`.
- Rights: customer-product reads need organisation view and writes organisation edit; implementation steps and product links need product view/edit; ticket files and portal settings need ticket view/edit. A user without organisation or ticket view rights gets 403 on `task-customer`; one with view only sets it on their own tasks.
- Staff ticket answers carry the portal fields only on a host that has run `090500`; a single ticket also lists its own `files[]`.
- Moving a ticket to another organisation hides it from the portal and unlinks the product.
- `waitingOnYou` and `waitingOnCustomer` are counts. `delayReason` is sent only while the expected date is later than the promised one. A `date_change` update is written only when there was an earlier expected date.
- Winning a CRM deal also marks the organisation's GTM account `customer` (what Customer Success reviews), as winning a GTM deal does.
- Invitations: a login held by an account that no longer works is taken over; a mobile held by a working account is left out (that person signs in by e-mail). "Invite all" skips working accounts, reports revoked ones, and does not e-mail contacts who opted out.
- Changing a password ends the current session too. A wrong current password is 422.
- Portal passwords are passed through HMAC-SHA384 before bcrypt (bcrypt reads 72 bytes). Only `PortalPasswords::hash()` may create one.
- What customers do is not written to the audit log: it records staff identities only.
