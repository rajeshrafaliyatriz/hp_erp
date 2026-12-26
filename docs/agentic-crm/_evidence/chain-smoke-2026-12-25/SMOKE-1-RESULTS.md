# Browser smoke 1 of the chain effort (25 Dec 2026, evening): tracks A, B, C1 on the LOCAL clone

**Verdict: 15 of 18 steps passed; 3 failed for reasons of the TEST (not the product); 4 of the "passes" are weak and must be re-run with real waits. Nothing was sent anywhere.**

Set-up (all local, nothing shared): backend = scratch worktree `D:\dev\chain-merge\hp_erp` (the merged chain commits) on `127.0.0.1:8000` with every DB env on the clone (MariaDB 10.4, `127.0.0.1:3307`, db `hp_erp_e2e`; its outbound e-mail gate is CLOSED: `school_setup.outbound_email_enabled = 0` for tenants 3 and 6, `MAIL_MAILER=log`); front end = a private copy of the merged scratch tree on `http://localhost:3080` (Next dev, Turbopack); Chromium driven by Playwright; session of the clone's administrator (user 28, tenant 6) minted with a 3-hour token. Script `D:\dev\chain-merge\smoke\smoke1.cjs`, log `smoke\run1.log`, screenshots `smoke\shots\` (NOT in git: binary files block `git pull` on the server).

| # | Step | Result | What it shows |
|---|---|---|---|
| 1-4 | `/gtm/customers`, `/gtm/deals`, `/gtm/monitoring`, `/module/crm/marketing/consent` | PASS x4 | each lands on Organizations, Opportunities, Command Center, Leads |
| 5 | quote 79 header | PASS | buttons: Download PDF, **Send quote**, **Convert to order**, Edit |
| 6 | Convert dialog | PASS, weak | "Mark quote Accepted" ticked; "Mark opportunity Closed Won" was still **disabled with the hint "Reading the opportunity..."** 1.5 s after opening |
| 7 | Create Sales Order | PASS (database checked) | the order page opened (`/sales-orders/75`); exactly 1 live order; the quote became **Accepted**; the deal stayed at "Negotiation/Review" because the Won tick was still loading when I pressed Create. **MUST BE RE-RUN** (wait until the tick is enabled, then expect the deal to move to the pipeline's won stage) |
| 8 | quote 79 again | PASS | header offers **Open order**, no Convert |
| 9 | API: convert quote 79 again | PASS | `422` "This Quote already has Sales Order SO-RMVO3JAD. Cancel or delete it to make a new one." |
| 10 | quote 78 > Send quote | PASS | dialog prefilled (to = the contact's address, subject "Quote QT-GUJ-0Z43ACGD: ..."); gate closed |
| 11 | press Send | UI PASS, script FAIL | screen says **"Email queued. The quote was not marked Sent, because the e-mail has not been sent."**; quote stays Revised (screenshot `quote78-after-send.png`). The script then crashed on MY query (`verify.php` asked `crm_emails` for a column `to_email` that does not exist) |
| 12 | lead 548 | PASS | chips "Open organization", "Open person", "Open opportunity" are drawn (their `href` is null: they are buttons; clicking was not tried) |
| 13 | opportunity 256 | PASS | "Source lead" and "Source signal" fields are drawn |
| 14 | new unassigned ticket 203, its page | PASS | the new "Task" card says "Nobody has this ticket yet." with **Pick up this ticket** |
| 15 | press Pick up | INCONCLUSIVE | `assigned_to` still null 4 s later (the dev server is single-threaded and slow: 3-8 s per request). Re-run with a real wait; check the answer of `POST .../tickets/203/claim` (the claim needs `LinkedTaskService::enabled()`, which was on) |
| 16 | organization 135 > Tickets tab | INCONCLUSIVE | the tab exists (between Quotes and Account 360) but only skeleton rows were drawn when counted (2 s) |
| 17 | organization 135 > Schedule > Add task | dialog PASS, creation INCONCLUSIVE | dialog (Title, Notes, Private, Due date 25-12-2026, Set a time, Link to a record = this organization) is right; at 4 s it still said "Adding..." and my script then navigated away, aborting the request |
| 18 | after the sweep: row "Task in My Tasks" | FAIL (consequence of 17) | nothing had been created, the Schedule tab said "Nothing scheduled yet" |

## Findings for tomorrow
1. Re-run 7, 15, 16, 17, 18 with waits on CONDITIONS (spinner gone, the row or button present), not fixed sleeps; allow 60 s per request-heavy step.
2. Fix `smoke\verify.php`: `crm_emails` real column names; events table uses `all_day`, not `is_all_day`.
3. A real defect candidate only if, after proper waits, (a) the Won tick stays disabled for ever, or (b) Pick up answers an error that the card does not show.
4. Small text glitch seen in the Add task dialog (existing record picker, not chain code): "Choose a organization...".

## Not covered by smoke 1
Agent Run Log links; the My Tasks `?task=` deep link; the Customer Products chip; Repeat, time tracking, templates (C2); the Products & Projects tab (C3); phone width.
