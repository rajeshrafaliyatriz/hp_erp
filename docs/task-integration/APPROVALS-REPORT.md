# Approvals tab: employee and department filters, a calmer ledger, approve without a reload (9 Dec 2026)

Owner's request ("4. Task Approval Tab - Missing Filters and Page Refresh Issue"): filter by employee and by department; redesign the tab; Approve must not refresh the page; filters and page must survive an approval. Plan: `APPROVALS-CONTRACT.md` (wire and module contract) and the approved plan file. Tracks: `tracks/AP-BE-report.md`, `tracks/AP-LOGIC-report.md`. Tags: **verified** = ran it, **read** = read in source, **unverified** = not run.

## What was wrong (read in source)

Approve was not a browser reload. `decide()` bumped a `reload` counter that re-ran the dashboard fetch and was also the refresh key of the Approvals list, whose effect switched to a spinner. Every card unmounted, the page collapsed, scroll and focus were lost, a green banner at the top never cleared, the buttons stayed live while the request ran, and a page emptied by approvals was not clamped. The sub-tab, page and filters were local state. There was no department filter in the API (a row's department is `COALESCE(department.id, dept_only.id)`), and the tab badge and the list could disagree.

## What changed

**Back end (hp_erp, no migration, no DB change, nothing sent)** - `WorkspaceController.php`, one line in `routes/api.php`:
- `department_id` filter and `with=approvals` on `GET /task-management/workspace`; `summary.approvals` = the three sub-tab counts under the same employee, department and search filters (each equals that sub-tab's `pagination.total`); `data.viewer.can_approve`; row fields `approved_by`, `approved_by_name`, `approval.can_decide`.
- `PATCH .../{id}/approval` now answers with `data.outcome` (`approved` / `sent_back` / `step_recorded` / `already_approved`) and `data.task` (the row re-read after the write). Same codes and messages as before. Approving a task that is already approved (and not under an open chain step) writes nothing: it used to rewrite who approved it and when.
- `POST /task-management/workspace/bulk/approve` (approve only, 1 to 50 ids, middleware `task.permission:task.approve`): one answer per id, one failing id never stops the others.

**Front end (g2gv0)**:
- `lib/task/approvals.ts` (pure rules: URL filters `a_view a_emp a_dept a_q a_page`, count adjustment, row patching, focus target, selection, bulk outcome, picker options, the summary sentence) and `components/domain/task/approvals/` (the view, the row, the filter bar, the bulk bar, the shared send-back dialog, the row words).
- `task-workspace.tsx`: the inline queue is gone. `decideTask` is the one path for a row, the task panel and the send-back dialog; it never reloads a list, patches the Tasks list row, moves the review numbers, and does one quiet summary refresh about 800 ms later.
- Behaviour: the row is patched where it stands and stays (settled rows are sticky until the page, a filter or the sub-tab changes, or "Refresh list"); counts move by what changed in the row; the cursor moves to the next undecided row's Approve; a polite live region says what happened; errors appear on the row (a 409 offers "Refresh list") or inside the send-back dialog; a fetch that started before a decision never un-settles a row.
- Design: ledger rows (one filled Approve per row, the signed line "Approved by <name>, <date>" as the signature), three sub-tabs with counts, a one-sentence summary built by a tested function, container-query layout (stacked under 672 px, text left and buttons right from 672 px, real columns from 1152 px). Direction: Impeccable's Operate mode (its reference files were read directly; its launcher is not installed on this PC, so its `context`, `shot` and `detect` commands did not run) combined with unslop's audit, five-line direction and nine passes (credit: Damir Sokolovsky, @heydamir, CC BY 4.0), and a final `web-design-guidelines` check (fixes applied: checkbox hit area, search input name and autocomplete, curly quotes, touch-action, scroll margin under the sticky bar).

## Verification

- **verified** PHPUnit, one run of the six related files: `WorkspaceApprovalsTest` (new, 23 tests) + `TaskDashboardQuickFiltersTest` + `WorkspaceOngoingAndVisibilityTest` + `TaskEvidenceHooksTest` + `SupportQueueAndProjectLinkTest` + `TaskManagementTimesOnTheWireTest`: **92 tests, 601 assertions, OK**. `SupportQueueAndProjectLinkTest` builds its own `task` table and needed the new `approved_by` column (one fixture line added). `GroupXSourceGuardTest` 26 OK, `GroupXTaskManagementTest` 77 OK. `php -l` clean.
- **verified** node tests: `lib/task/approvals.test.ts` 96 + `approval-text.test.ts` 13 = **109 pass**; `lib/task/*.test.ts` 260 pass (agent run). eslint on every changed front-end file: clean. `tsc`: the same 13 old errors in `lib/signals` and `lib/intelligence-center`, none new.
- **verified** real browser (Chromium, my own servers on 8001 and 3000, dev DB tenant 6, 37 seeded `ZZ-AP` tasks), final code: **39 of 39** behaviour checks (3 of the 39 only needed their expected text updated for the curly quotes, and their output showed the intended text) and **26 of 26** on read-only, accessibility, mobile and dark mode:
  - employee filter and department filter narrow the rows, appear in the URL, and are named in the sentence and the empty state; clearing restores the queue;
  - Approve on a row: the same DOM node, no spinner or skeleton, no navigation, scroll position kept, URL unchanged, all 25 rows still there, summary 32 to 31, tab counts moved, focus on the next row's Approve, live-region text, no list request sent;
  - page 2 stays page 2 after an approval; bulk (3 ticked, confirm, 3 settled in place, bar gone, counts moved); send back (empty reason refused, an injected 500 shows its error inside the open dialog, then success shows the reason on the row and moves the counts); an injected 409 shows the server sentence and "Refresh list" on the row; approve from the task panel patches the row behind it; a marker set at the start survived the whole run (the document was never reloaded);
  - Employee 35 (not an approver): no buttons, no tick boxes, one line saying why; a direct approve call and a direct bulk call both answer 403;
  - axe (WCAG 2 A and AA) on the Approvals region in list, bulk bar, send-back dialog, Sent back tab, Approved tab, empty state, error state, dark mode and at 390 px: no serious or critical findings; no sideways scroll at 1440 or 390; Approve is 32 px tall on desktop and 40 px on a phone.
- Dev data: the `ZZ-AP` rows, the 7 audit events (`g2g_event`) my decisions wrote about them and my two test tokens were deleted; tenant 6 is back to 960 awaiting (same as before). No other table references those task ids (checked by column name). **Live was never touched.**

## Not verified / not done

- No jsdom component test was written (the behaviour was verified in the real browser instead); the pure rules have 109 tests. No mutation proofs were run (owner: keep testing light).
- The approval **chain** (several steps) was only tested with the existing mocked engine in PHPUnit, not against a real configured chain in the browser.
- No real iPhone or Android; "mobile" is Chromium at 390 px. Firefox and Safari were not run (container queries and `:has` are supported in current versions).
- The Impeccable `detect` scan did not run (launcher missing).

## Decisions and limits (so nobody is surprised)

- Settled rows stay on screen until the page, a filter or the sub-tab changes, or "Refresh list" is pressed. That is deliberate: the buttons never move under the cursor while a batch is worked through.
- The filters and page live in the URL and survive an approval and a reload. Leaving the Approvals tab drops them (keeping them across tabs would mean lifting the state into the dashboard; not asked).
- Bulk is approve only. Sending back needs a reason for each task, so it stays one by one.
- The three sub-tab counts can overlap by design: a task sent back and finished again is in Awaiting and in Sent back, as the server counts it.
- The dashboard's own "Pending Review" card and the Approvals tab badge still come from the existing summary (scope only, no filters); the sentence and sub-tab counts inside the tab follow the filters.
- An older back end still works with the new screen (every new field is optional; a missing `data.task` is replaced by reading the one row). Deploy order is still back end first.
- The word "Rejected / Rework" is now **Sent back** everywhere on the tab; the API decision is still `reject`. The column "Submitted" is now **Updated** (it always showed `updated_at`).
- Not added (not asked): a priority or project filter, per-page choice, export.

## Owner steps

Merge hp_erp then g2gv0 (back end first). No migration, no env change, no switch to turn. After deploy, open Task Management, Approvals, and try an employee filter and one Approve.
