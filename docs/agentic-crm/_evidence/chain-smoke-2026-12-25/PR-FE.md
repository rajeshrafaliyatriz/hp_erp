## Chain effort (25 Dec 2026), front end: Convert to order and Send quote, source links, ticket task card, CRM Add task, Agent Run Log links, Repeat / Time tab / templates, one Products & Projects tab, Customer Success removed

Written for: the owner who merges, and the developers who review. **Merge the back-end PR first**: several screens call routes that only exist after it (the ticket task card, the opportunity project link, the quote `salesOrderId`).

### What a user sees
- **Quote page:** buttons **Send quote** and **Convert to order** (or **Open order** once the quote has one). Convert opens the usual Sales Order dialog with two ticks: "Mark quote Accepted" and "Mark opportunity Closed Won" (both on; the second waits until the deal has been read, and is off with a reason when the deal has no organization or is already closed). The order is made first, then the quote and the deal are updated, each by the endpoint that already owns it; a failed follow-up is said in words while the order stands. Send quote opens the e-mail dialog prefilled (no PDF); the quote moves to Sent only when the server says the mail was sent, otherwise the screen says "Email queued. The quote was not marked Sent, because the e-mail has not been sent." Sales Orders > Create from Quote offers only quotes that have no order (every page of them).
- **Lead page:** chips "Open organization / person / opportunity"; **deal page:** "Source lead" and "Source signal".
- **Ticket page:** a Task card (Open task, or "Pick up this ticket"); **Organization page:** a Tickets tab (only for people who hold the Support Tickets menu row) and the "Open tickets" chip of a product opens it filtered; **My Tasks** opens a task from `?task=<id>`.
- **CRM Add task:** on the Schedule tab of an organization, opportunity, contact or ticket and on the lead timeline: "Add task" (a task for you about this record; it shows in My Tasks) next to "Schedule meeting/call"; a row that already has a task says "Task in My Tasks".
- **Agent Run Log:** each step reads in words ("added a task", "added a note", "brief saved", "read N rows") with an Open link only where a page is known.
- **Assign Task:** "Repeat" really repeats (a separate Repeat setting, "Repeat until"); a **Time** tab on the task (Start/Stop, running clock, total, entries); **Use template / Save as template**.
- **One "Products & Projects" tab** on the Organization AND the Opportunity (the old Projects tab is gone; `?tab=projects` still works); projects can be connected and disconnected on the deal; a product's delivery project shows as "Delivery project" without Unlink.
- **Removed:** Customer Success, GTM Monitoring, the GTM Deals page and the Consent placeholder. Their old addresses redirect (`/gtm/customers` to Organizations, `/gtm/deals` to Opportunities, `/gtm/monitoring` to the Command Center, `/module/crm/marketing/consent` to Leads).

### Deploy
After the back-end PR is merged and deployed, merge this one (Vercel builds a preview of it). No environment variable changes (the Vercel variable `COMM_NEXT_SEND_ENABLED` is an owner-only follow-up of the sending work, not needed for this PR).

### Checks (clean checkout; the first figures were taken on `origin/main` of 26 Dec 2026 `2a0f36ba`, before the Talent PR was merged)
- **Tests** (`node --import tsx --test` on the affected folders): **4,240 tests, 4,236 pass, 4 fail.** The 4 failures are in `lib/signals/company-opportunities-screen.test.tsx` (1) and `lib/signals/geo-ingestion.test.tsx` (3); they fail identically on a clean checkout of `origin/main` (I ran both files there: 74 tests, 70 pass, the same 4 fail) and this PR does not touch `lib/signals`.
- **tsc:** 13 errors in 7 files, all identical to `origin/main`. **eslint** on the 92 changed `.ts`/`.tsx` files: 3 errors, all old (`lead-detail-page.tsx` 2, `create-task-modal.tsx` 1; the same errors on the `origin/main` versions).
- **Mutation proofs** (each new rule broken on purpose, the tests had to fail): the Repeat / Time tab / templates screens 70 of 70, the one Products & Projects tab 36 of 36, the earlier parts in `docs/agentic-crm/_evidence/chain-*-2026-12-25/`.
- Merged with the new `origin/main` (`8af10752`: it holds the Talent round 2 of PR #500 and the autopilot button #493): clean. Re-run on that final tree: **5654 tests, 5650 pass, 4 fail** (the same 4 `lib/signals` failures as above); tsc output identical (13 errors in 7 files identical to `origin/main`).

### Seen in a browser (local clone, nothing sent)
Convert to order with Closed Won, Open order, the 422 on a second conversion, Send quote queued, lead chips, source fields, ticket Pick up, Open task, Tickets tab, Add task, the four redirects, the Run log dialog (`SMOKE-1-RESULTS.md`, `SMOKE-2-RESULTS.md`); **Repeat every 2 days ("3 upcoming tasks created", 4 rows), Save as template / Use a template, the Time tab (start, stop, one entry, "1 min"), the one "Products & Projects" tab on the Organization and the Opportunity (link and unlink, read back from the database) and the old `?tab=projects` address (`SMOKE-3-RESULTS.md`)**: all in `docs/agentic-crm/_evidence/chain-smoke-2026-12-25/`.

### Not verified
Phone width; the Customer Products "Open tickets" chip and the "Delivery project" label (the local clone has no customer products table); the per-step result words of the Agent Run Log in a browser (unit-tested); real SMTP/SMS.

🤖 Generated with [Claude Code](https://claude.com/claude-code)
