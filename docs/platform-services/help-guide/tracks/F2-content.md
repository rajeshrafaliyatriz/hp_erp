# Track F2 (content fixes after a cold read): progress file

Started 15:05 IST on 23 Dec 2026; both guides done and built by 15:40 IST. Prefix `f2_`; scratch `D:/dev/hg-scratch/f2_/` (outside the repo). Brief: the lead's message to Track F2 (task below) plus `tracks/BRIEF-2026-12-22.md` sections 1 to 7.
Tags: **[ran]** I saw it (browser or SELECT), **[source]** read in source, **[inferred]**, **[unverified]**, **[cold reader]** reported by the independent reader and not seen by me.
Rules kept: no product code change, no git write command, database only through the product screens as the synthetic demo people (organisations 19 and 20 on dev), SELECT-only checks on DEV connection `mysql` (`php D:/dev/hg-scratch/c3_/c3_sel.php "SELECT ..."`; the helper refuses a statement that contains a word such as "call": use LIKE), nothing on db3/live, no token printed, no e-mail or SMS, no agent started.

## Task
Fix the TEXT of `guides/task-management/task-my-tasks.md` and `guides/task-management/task-create-assign.md` after a cold read (my-tasks FAIL: the Employee of organisation 20 cannot start; create-assign PASS for the Administrator with four small fixes), and a walk in `_evidence/walkthroughs/wt/<slug>.cjs` only where a bold name needs it. Then replay, promote and build each. Another agent (F1) edits six OTHER guides (org-start-here, task-start-here, talent-start-here, cap-start-here, hrms-start-here, general-dashboard): not touched.

## State per guide (FINAL, 15:40 IST)

| slug | state | evidence |
|---|---|---|
| task-my-tasks | **PUBLISHED + BUILT 15:35** (replay PASS 15:33, 32 names, 0 missing, 7 steps, 0 console errors, 0 failed requests; PDF 794x4279 px, looked at as a page image; all six pictures looked at) | record `_evidence/walkthroughs/replay-2026-12-23.json` (hash c9eb9a5919289be5, commits hp_erp@5436b3b44 g2gv0@36f2fe15); log `D:/dev/hg-scratch/f2_/run-task-my-tasks-2.log` |
| task-create-assign | **PUBLISHED + BUILT 15:38** (replay PASS 15:36, 50 names, 0 missing, 8 steps, 0 failed requests, 3 console errors = the known blocked n8n test webhook; PDF 794x2608 px, looked at as a page image; pictures 04, 07, 08 looked at) | same record (hash 9b06e0091b9c8217); log `run-task-create-assign-2.log` |

## What changed

### task-my-tasks.md (text)
- Front matter: `roles: Administrator, Employee` became `roles: Administrator`. Reason: the Employee profile of organisation 20 (97) holds no Task Management or My Tasks right, so the guide was only ever walked as the Administrator; the chip must not promise the Employee path. To restore "Employee": have an administrator give profile 97 View on both screens in Role & Permissions, walk the guide as `demo20_emp1`, then add the word back (a hashed field: needs a replay).
- Before you start, second bullet: "Your role needs View on **Task Management** and on **My Tasks**. If you do not see the clipboard icon in the sidebar, or **My Tasks** is not listed under it, ask an administrator to give your role View on both in Role & Permissions." (the screen's own words are "role" and "View", see the no-access screen below).
- Step 1: "You can start from any screen." and "the clipboard icon with a tick (Task Management)"; the "no tasks yet" sentence moved into a note under the step.
- Step 3: "stays pale blue" (was grey) and "A green notice says".
- Step 4: "Reload the page. **All Tasks** is already selected" (was "select All Tasks").
- Expected result: "A green notice", and "The task is due today and has priority Medium, unless your organisation has set working hours for the priority Medium in Master Setup (then the due date follows those hours)."

### task-create-assign.md (text)
- Before you start: "If your department is not in the list, ..." and "An empty entry in the list does no harm as long as your department is listed too." (was "or the list shows an empty entry", which read as a fault to fix).
- Example values: Repeat until "(pick it in the calendar or type it)"; Task priority "(already highlighted)".
- Step 1: "clipboard icon with a tick".
- Step 6: "The box starts empty: pick the day with the calendar button in the box, type it in the order the box shows (day-month-year in the picture), or select **+1 week**, **+2 weeks** or **Month end** under it." The sentence about **Start date** moved into the note together with the **Repeat Once in every** note. The wrong-for-this-screen "The box may already hold a date; replace it" is gone.
- Step 7: "Scroll down in the window until you see **Task priority**. It is a row of four buttons, **Urgent**, **High**, **Medium** and **Low**, and **Medium** is already highlighted: select another one if the work is more or less urgent." Caption of picture 07 is now "The Schedule section down to Task priority".
- Expected result: "...when their role has View on that screen" (was "profile has that screen").
- Pictures re-taken by the replay: 04 (now "1 of 2 selected": Demo Employee 01 and 02, no Meera Sample; I cropped its empty tail under the Observer message, original in `D:/dev/hg-scratch/f2_/orig/new-shots/`), 07 (from the Schedule header down to the four priority buttons, Medium filled in), 08.

### Walks (no new product action, only reads and a safer clean-up)
- `wt/task-my-tasks.cjs` and `wt/task-create-assign.cjs` write `VERIFIED ...` lines into the replay record (`walk_notes`): the rail before the first click, the Add button before and after typing, the notice colour, the tab state after the reload; the people Sales gives, the boxes before anything is typed, the three chips, a typed date, the priority buttons with Urgent and `aria-pressed`.
- Both walks now delete (my-tasks) or archive (create-assign) every task of the guide's title through the screen BEFORE step 1 and again at the end, in a browser context of their own (so the walk's sidebar stays in its first state). The pre-clean is non-fatal. This was needed because the cold reader's tasks were still active in organisation 20 and would have shown up as extra rows in the pictures (see Left behind).

## The cold reader's points: what I saw

| point | verdict |
|---|---|
| my-tasks: the Employee of organisation 20 has no clipboard icon and no Task Management | **confirmed [ran]**: the rail of `demo20_emp1` holds only Main Dashboard; **Find a screen** answers "No screen matches that." to "My Tasks" and to "Task". SELECT: profile 97 holds only menu rows 300 (Main Dashboard) and 525 (Help Guide); profile 102 (Administrator) holds 204 (Task Management) and 210 to 215 (Task Management Dashboard, My Tasks, Projects & Workstreams, Dependencies & Workstreams, Task Calendar, Reports & Analysis). |
| the address of My Tasks shows the no-access screen with "role" and "View" | **confirmed [ran]**: heading "You don't have access to this screen", text "Your role does not include this screen. Ask an administrator to give your role View on it in Role & Permissions.", button **Back to my screens** (`components/shell/no-access-screen.tsx`). |
| step 1: the clipboard with a tick is the 5th icon; clicking widens the sidebar and lists My Tasks | **confirmed [ran]**: rail = Expand sidebar, Main Dashboard, Organizational Management, Capability Intelligence, Talent Management, Task Management; the click widens the sidebar from 72 to 260 px and lists Task Management Dashboard, My Tasks, Projects & Workstreams, Dependencies & Workstreams, Task Calendar, Reports & Analysis, Administration. The guide describes the icon by its picture, not by its position (the position depends on the modules an organisation has). |
| "the sidebar stays wide after a reload" | **not reproduced [ran]**: after a reload of `/dashboard` and of My Tasks the sidebar is icons only (72 px) again. Not in the guide. |
| "you can start from any screen" | **confirmed [ran]** on `/dashboard` (icon) and on the Task Calendar (group open); written. |
| step 3: Add is faded blue, not grey; Enter works; green "Task added." bar | **confirmed [ran]**: `disabled`, `opacity 0.5` on `rgb(36, 99, 235)` while empty, `opacity 1` with text; the notice is `role=status`, green text `rgb(33, 196, 93)` on a faint green (picture `D:/dev/hg-scratch/f2_/mt-notice.png`). Enter: [source] `quick-add-task-bar.tsx` (`onKeyDown` Enter calls `submit`) and [cold reader]; the walk clicks **Add**. |
| step 4: All Tasks is already selected after the reload | **confirmed [ran + source]**: `aria-pressed=true` right after the reload, before any click; the screen starts on 'all' every time (`my-tasks-view.tsx`). |
| Expected result: "due today" holds only if Master Setup has no hours for Medium | **confirmed [source]** `TaskSla::applyDefault` (called by `MyTasksController::quickAdd`): with hours for the priority the due date is counted from them; **[ran SELECT]** tenants 19 and 20 have no row in `g2g_ms_policy_version`, so there "due today" holds. Not seen on a screen (no demo organisation has hours). |
| create-assign: the Department list shows an empty entry and Sales | **confirmed [ran]**: raw options `""` and `Sales`. The empty entry is job role 7347 "Customer Support Executive" (department name "Sales", `department_id` NULL, SELECT); Sales itself comes from role 7348 (`department_id` 2320). |
| step 3: Sales gives 2 people, the old picture showed 3 | **confirmed [ran]**: "0 of 2 selected", Demo Employee 01 (branch2) and Demo Employee 02 (branch2); Meera Sample is suspended. Picture 04 re-taken. |
| step 6: Repeat until was empty; Start is today; "1 day" preset; chips give 30-12-2026, 06-01-2027, 31-12-2026; typing dd-mm-yyyy works | **confirmed [ran]**: box empty (`type=date`), Start 2026-12-23, "1 day", chips +1 week 2026-12-30, +2 weeks 2027-01-06, Month end 2026-12-31; typing `26122026` into the cleared box gave 2026-12-26. The order follows the browser's language ([source] native `<input type=date>`), so the guide says "in the order the box shows (day-month-year in the picture)". |
| step 7: Priority below the visible part; four buttons Urgent/High/Medium/Low, Medium highlighted, no text "Medium" | **buttons confirmed [ran]** (Urgent, High, Medium with `aria-pressed=true`, Low). **"Below the visible part" not measured at the window's first view**: my measurements came after clicks that scroll the window. The guide says "Scroll down in the window until you see **Task priority**", which is true at any height. |

## Product oddities seen (not fixed, no product change allowed)
1. **Start time and End time (optional) show 09:00 but save nothing**: the stored row of the replay (task 6863) has `time_start` NULL and `time_end` NULL [ran SELECT]. [source] `TimePicker` shows 09:00 for an empty value (comment in `create-task-modal.tsx`). A reader may think a time was chosen. The guide only calls the boxes optional.
2. **The empty Department entry** (job role with a department name but no department id; two departments are both called Sales in organisation 20) [ran SELECT + screen].
3. **New Assignment may fill Repeat until by itself** when an organisation has set working hours for a priority in Master Setup (`use-sla-default.ts`, "puts the answer in the due date") [source only, not seen]. Not written into the guide because nobody could see it; add one sentence if the owner wants it.
4. **The sidebar goes back to icons after every reload** (on `/dashboard` and on My Tasks) but is wide on the Task Calendar opened by address [ran]; cosmetic, and the reason the cold reader's "stays wide" was not reproduced.
5. **Console noise on Assign task** is the known blocked call to the external n8n test webhook (CORS) plus a 500 and `net::ERR_FAILED` (C-content.md, defect 7 of 22 Dec); unchanged.
6. My first probe stopped because it assumed the sidebar stays open after a reload (my mistake, not a product defect).

## Left behind (SELECT-checked 15:40 IST, organisation 20, dev)

| What | Where | How to remove |
|---|---|---|
| Task **6862** "Call the vendor about the invoice" (my-tasks replay, made and deleted by its own cleanup, `deleted_at` 10:03:32 UTC) | organisation 20 | nothing to do (soft-deleted) |
| Task **6863** "Call back the three open complaints" (create-assign replay, due 26 Dec, archived by its own cleanup, `deleted_at` 10:06:20 UTC) | organisation 20 | nothing to do (soft-deleted) |
| Tasks **6859** (IN-PROGRESS), **6860** (PENDING) "Call the vendor about the invoice" and **6861** "Call back the three open complaints" were the COLD READER's records (created 13:49, 14:31 and 14:59 IST, still active at 15:24); my walks' pre-clean deleted/archived them through the screen at 15:31 to 15:34 (SELECT: `deleted_at` set on all three; 0 active rows with either title) | organisation 20 | nothing to do |
| No module switched on or off, no job role, no profile right, no person created or suspended, nothing in organisation 19 | | |
| Records: `_evidence/walkthroughs/replay-2026-12-23.json` (entries of the two slugs), pictures `shots/task-my-tasks/*` (all six re-taken) and `shots/task-create-assign/04, 07, 08` (and an unused 01-dashboard) | repo, uncommitted | |
| Scratch outside the repo: `D:/dev/hg-scratch/f2_/` (probes `f2_probe1.cjs`, `f2_probe2.cjs`, logs, evidence pictures A1 to C3 and `mt-notice.png`, `orig/` = the old guide texts, pictures and PDFs from before my edit) | disk | delete the folder |
| My two draft preview PDFs in `output/draft/` were deleted again; `output/preview/task-*-1.png` are the built pages | | |
| Processes of mine: none running; no queued ticket | | |

## Resume commands (Git Bash, from `C:\Users\MILAN\Downloads\hp_erp`, `export MSYS_NO_PATHCONV=1`)
1. Web must answer: `curl -s -o /dev/null -w "%{http_code}" --max-time 120 http://localhost:3000/login` prints 200; tokens: `node Docs/platform-services/help-guide/_evidence/walkthroughs/hg_remint.cjs`.
2. Replay one guide again (it cleans its own and any stray task of its title before and after): `cd Docs/platform-services/help-guide/_evidence/walkthroughs && HG_DEBUG_DIR=D:/dev/hg-scratch/f2_ node hg_run.cjs task-my-tasks` (about 3 minutes in the browser; add `--no-shots` to keep the pictures), then `node hg_promote.cjs task-my-tasks` only when its text changed, and from the root `node Docs/platform-services/help-guide/build/build.cjs --only task-my-tasks --png` (look at `output/preview/task-my-tasks-1.png`). Same for `task-create-assign`.
3. Restore the old published text if ever needed: `D:/dev/hg-scratch/f2_/orig/task-my-tasks.md.orig`, `task-create-assign.md.orig`, the old pictures in `orig/shots-*` and the old PDFs `orig/*.pdf` (the manifest follows the next build).
4. Read-only probe used: `node D:/dev/hg-scratch/f2_/f2_probe2.cjs` (Administrator: sidebar, My Tasks Add button, New Assignment facts; creates nothing).
5. What I would do next: (a) a cold read of the two new PDFs by a fresh agent; (b) if the Employee path is wanted, grant profile 97 View on Task Management and My Tasks through Role & Permissions as `demo20_admin`, walk my-tasks as `demo20_emp1`, then put "Employee" back in `roles`; (c) decide whether to mention the Master Setup hours fill-in of **Repeat until** (oddity 3) and the 09:00 display of the two optional time boxes (oddity 1).

## Log
- 15:05 read the brief, the handover and both guides and walks; tokens re-minted; web answers 200.
- 15:13 to 15:30 read-only probes (`probe1.log` parts A and half of B; `probe2.log` B and C, the facts in the table above); both guides edited and set to draft; both walks extended; stray cold-reader tasks 6859 to 6861 found by SELECT and the pre-clean added; replays queued behind the probe.
- 15:31 to 15:33 my-tasks replay: PASS. 15:33 to 15:36 create-assign replay: PASS.
- 15:35 task-my-tasks promoted and built; 15:38 task-create-assign promoted and built; pictures and page images looked at.
- 15:42 track file finished; final report to the lead.
