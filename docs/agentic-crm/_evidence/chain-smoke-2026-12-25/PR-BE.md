## Chain effort (25 Dec 2026), back end: quote to order, lead to signal, ticket task card, CRM tasks, task features, Customer Success + Monitoring removed

Written for: the owner who merges, and the developers who review. Plain words first, details below.

### What changes for a user
- **Quote page:** Convert to order and Send quote are supported by the server. A quote gets ONE live sales order: `SalesDocuments::liveOrderFor` is the single definition (not deleted, not cancelled), the quote row is locked first (`lockForUpdate`) so a double click cannot make two orders, and the answer is the contract that main already had (422 + "This Quote already has Sales Order SO-xxx. Cancel or delete it to make a new one.") plus `data.salesOrderId`. Rejected and Expired quotes and quotes without lines are refused (422). The quote answer carries `salesOrderId`; the quote list has `without_order=1`; compose can link a second record (`alsoLinked`).
- **Lead -> Opportunity -> Signal:** the signal of a lead travels to the opportunity (only when no live opportunity already carries it); a converted lead answers its opportunity; the deal's own page answers `sourceSignalId`, `sourceSignalTitle` and `sourceLead` (no schema change).
- **Tickets:** `GET crm/tickets/{id}/task` (the task that stands for a ticket, whether the viewer may open it, whether the ticket can be picked up); the ticket list takes `customer_product_id` and `open=1`.
- **CRM "Add task":** the CRM Schedule list carries `task_id` per event (one query) and no longer lists other people's PRIVATE events.
- **Agent Run Log:** a run carries its `organisation` (id, name, page address), so a result can link to the right organization page.
- **Task features:** Repeat really repeats (`cloneEntryOnto` copies time, KRA/KPA/observation point, skills and attachment columns); time tracking is limited to the task's circle (start/stop only for the assignee or whoever owns the running timer, not on a completed task, tenant on every write, total of all entries); templates: only managers and administrators delete (`data.can_delete` tells the screen).
- **Products & Projects:** three new opportunity routes `GET opportunities/{id}/projects/options`, `POST opportunities/{id}/projects`, `DELETE opportunities/{id}/projects/{projectId}` with audit declarations; a delivery project of a customer product cannot be unlinked (422) from either side.
- **Customer Success and GTM Monitoring are removed** (controllers, services, agent, detectors, workflow catalogue entries, events, report module, config, tests). The old front-end addresses become redirects (front-end PR). `gtm:retire-gtm-screens` removes their menu rows, rights and agent; a drop migration for the two empty tables is included and must NOT be run yet.
- **`php artisan scheduler:preflight`** has a new STEP 7 "Sending readiness" (read-only; `--dns` resolves the SMTP host names; it never connects, logs in or sends) and no longer calls a command "scheduled twice" when only its arguments differ.

### Deploy (owner)
1. Merge this back-end PR first, then the front-end PR.
2. On the server: `git fetch origin && git merge --ff-only origin/main`, `composer dump-autoload` (classes were deleted), `php artisan config:clear && php artisan route:clear`, reload PHP. **Never `migrate`, never `git pull`.**
3. Run `php artisan scheduler:preflight --dns` once and send the output (read-only).

### Database
- Already done on live (db3) with the owner's go on 25 Dec 2026: `gtm:retire-gtm-screens` (menu rows 466 and 469, 30 rights, the Customer Success agent and its 6 error runs). Before-image and proof: `docs/agentic-crm/_evidence/chain-b-2026-12-25/`.
- NOT to be run yet: migration `2027_02_02_090000_drop_gtm_health_snapshots_and_renewals` (drops the two empty tables `gtm_renewals` and `gtm_health_snapshots`). It waits until this back end is deployed and `gtm:tick --daily` is verified; run it alone with `--path`.
- No other migration, no other data step.

### Things to look at in review
- Reconciliation with PR #704 (one live order per quote): see the merge commit message; the quote list filter, the quote answer, the workflow step and `store()` all use the same definition.
- `TaskRecurrenceController::upsert/destroy` now need the right to edit the task (`TaskEditAccess`): before, any employee could make any task of the organisation repeat by id. Revert = delete `editRefusal()` and its two calls.
- `TaskRecurrenceController::destroy` defaults to scope `all` (it soft-deletes every occurrence) while the panel text says past ones stay: seen, not changed, needs a decision.
- Linking a delivery project that is not already on a deal is refused (otherwise it could never be unlinked).

### Tests and checks (isolated clean checkout with its own autoloader; the first figures were taken on `origin/main` of 26 Dec 2026 `f4f1d1e80`, before the Talent PR was merged)
- **Tests**, each file on its own: **69 files OK, 816 tests, 11,970 assertions** (the new and changed tests of every part, the neighbours they touch, the route sweeps and all `tests/Unit/Audit` tests) plus `QuoteSweepTest` (22 tests). `SchedulerHardeningTest` has 3 failures on `origin/main` as well (`kg:ingest-hr-activity` scheduled twice), one deprecation notice in `GtmDealConversionTest` is old: neither is touched here.
- **Mutation proofs** (each new rule broken on purpose, the tests had to fail): everything reachable was killed (the opportunity project routes 36 of 36; the rest in `docs/agentic-crm/_evidence/chain-*-2026-12-25/` with the few documented equivalent or unreachable survivors).
- **Race check** of "one order per quote" on a real InnoDB (two PHP processes released at the same instant): with the row lock 5 of 5 trials one order; with the lock removed on purpose 10 of 10 trials two orders.
- **Browser** (local clone only, nothing sent): Convert to order incl. the Closed Won follow-up and the 422, Send quote queued, ticket Pick up and task card, Tickets tab, CRM Add task to My Tasks, lead chips, Repeat every 2 days (the server made the 4 tasks), the Time tab (one entry, "1 min"), templates, the one Products & Projects tab (link and unlink read back from the database): `docs/agentic-crm/_evidence/chain-smoke-2026-12-25/` (smoke 1, 2, 3).
- **Merged with the new `origin/main` (`09c8ad7d9`, which holds the Talent round 2 of PR #708):** clean (`routes/api.php` merges by itself). The tree of that merge is byte-identical to the tree that was tested as a whole (the 70 test files of this PR plus 14 Talent round 2 and route-security files): **84 of 84 files OK, 979 tests, 13,728 assertions.** The two Talent migrations of #708 are not part of this PR and are not applied anywhere.

### Not verified
- MariaDB 10.1 (live) for the new SQL beyond the retire command that already ran there; the raw-DDL branch of the drop migration has never run on a MariaDB host.
- The real DNS/SMTP result of `scheduler:preflight --dns` (needs the server).
- Phone width; the "Delivery project" label and the Customer Products chip in a browser (the local clone has no `crm_customer_products`).

### Owner-only follow-ups
Tenant 6 `gtm_outreach` SMTP host `smtp.scholarclone.edu.in` does not resolve; no SMS gateway; server flags `CRM_EMAIL_SENDING_ENABLED`, `GTM_OUTREACH_SENDING_ENABLED`, `GTM_OUTREACH_SCHEDULER_ENABLED`; Vercel `COMM_NEXT_SEND_ENABLED`.

🤖 Generated with [Claude Code](https://claude.com/claude-code)
