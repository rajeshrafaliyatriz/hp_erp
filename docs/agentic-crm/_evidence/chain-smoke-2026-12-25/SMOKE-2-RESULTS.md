# Browser smoke 2 of the chain effort (26 Dec 2026, morning): tracks A, B, C1 on the LOCAL clone, with waits on conditions

**Verdict: every flow of tracks A, B and C1 that smoke 1 could not decide now passed in a real browser. Nothing was sent anywhere.**

Same set-up as smoke 1 (see `SMOKE-1-RESULTS.md`): backend = the scratch worktree `D:\dev\chain-merge\hp_erp` on `127.0.0.1:8000` (TASK_LINKS_ENABLED on, MAIL_MAILER=log) against the local clone (MariaDB 10.4, `127.0.0.1:3307`, e-mail gate closed for tenants 3 and 6); front end = the private copy of the merged scratch front end on `http://localhost:3080`; session of the clone's administrator (user 28, tenant 6, 3-hour token, deleted afterwards). Scripts `D:\dev\chain-merge\smoke\smoke2a.cjs`, `smoke2b.cjs` (logs `run2a.log`, `run2b.log`; screenshots in `smoke\shots2a`, `shots2b`, NOT in git). A page counts as ready when no `/api/` request is in flight, no skeleton is drawn outside the shell and no "Loading" words are left, for 2 seconds in a row.

| Step | Result | What it shows |
|---|---|---|
| S1 Convert to order, with the Closed Won follow-up (fresh quote copy 97) | PASS | the "Mark opportunity Closed Won" tick is disabled while it says "Reading the opportunity..." (113 s on this slow dev server) and becomes enabled and ON together with "Mark quote Accepted"; Create Sales Order opens the order page (`/sales-orders/76`); **database afterwards: 1 live order, quote Accepted, deal 284 "Closed Won"** (this was the open question of smoke 1: it was my test pressing Create too early) |
| S2 Pick up this ticket (ticket 203, the REAL button) | PASS | `assigned_to` = 28 and a task link appear; the card then shows the task "[TT-ZSOHYQVO] Smoke ticket (chain effort), Status: Pending, Priority: Medium, Due Dec 26, 2026, With Scholar Clone", the green words "Ticket picked up. It is now in your tasks." and the Open task link. (Smoke 1 and the first run of smoke 2a "failed" because my script clicked the wrapper `[data-ticket-pick-up]`, which is a div, not the button inside it.) |
| S2c Open task | PASS | the link is `/module/task-management/my-tasks?task=6846`; My Tasks opens with that task on screen and the `?task=` part is taken out of the address afterwards |
| S3 organization 135 > Tickets tab | PASS | the tab is between Quotes and Account 360; it lists 2 tickets (rows drawn) |
| S4 Add task on the organization's Schedule tab | PASS | the dialog closes; the event exists (`task_management_calendar_events` id 13, linked ORGANIZATION 135, owner 28, all day today); after `tasks:sync-crm-assignments --apply` the row says **Task in My Tasks** (a link), which opens My Tasks |
| S5 Run log (Agentic AI > Run log > Sales & Marketing agents) > Trace | PASS (opens) | the dialog shows the run, its brief and "Based on" links to the opportunity, the organization and the signal review page; the per-step result words of W10 (`added a task`, `brief saved`, `read N rows`) were not looked at: they are covered by `lib/agent/run-result-links.test.tsx` only |
| S6 lead 548 > Open opportunity | PASS | goes to `/module/crm/sales/opportunities/256` |
| S7 Send quote | PASS (smoke 1) | "Email queued. The quote was not marked Sent, because the e-mail has not been sent."; `crm_emails` row 519 status **Queued**; the quote stayed Revised |

Together with smoke 1 (redirects of the four retired addresses, the Convert dialog, Open order after conversion, the 422 on a second conversion, the Send quote dialog, the lead chips, Source lead / Source signal on the deal) the flows of tracks A, B and C1 are now seen working in a browser.

Not covered: the Customer Products "Open tickets" chip (the clone has no `customer_product_id` on tickets), phone width, C2 and C3 screens (smoke 3), MariaDB 10.1.
