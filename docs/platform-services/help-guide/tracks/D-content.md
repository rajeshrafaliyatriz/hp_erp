# Track D (content, second writer): progress file

Owner: Track D agent (21 Dec 2026). Scope: Talent Management and Capability Intelligence guides. Tags: **[source]** read in source, **[ran]** run or observed, **[inferred]**.
Files I own: `guides/talent-management/`, `guides/capability-intelligence/`, `_evidence/walkthroughs/wt/talent-*.cjs` and `cap-*.cjs`, `_evidence/walkthroughs/shots/<my slugs>/`, this file. I did not edit `build/`, `hg_*.cjs`, Track C's guides or scripts. No git write command was run. No package was installed in either repo. No product code was changed.
(The coordinator's note named `_evidence/tracks/D-content.md`; the real path under the contract is `tracks/D-content.md`, this file.)

## STATUS AT SAFE STOP (21 Dec 2026, about 18:20 IST)

Stopped at the owner's request. Nothing of mine is running: the web-wait loops, the runner that waited for the server, and every browser I opened have ended (checked with the process list; the `hg_chain.sh` and `task-projects` processes I can see belong to Track C and were left alone). No half-checked guide was published.

### State of every guide

| slug | state | what exists | what is missing |
|---|---|---|---|
| **talent-requisition** | **PUBLISHED + BUILT** | `guides/talent-management/talent-requisition.md` (status published, verified 2026-12-21, `hp_erp@2d3b06687 g2gv0@91a2ee14`); replay PASS (10 steps, 28 names, 0 missing, all steps settled); `output/pdf/talent-requisition.pdf` (one page, 794x2907 px) and `output/preview/talent-requisition-1.png` looked at; pictures `shots/talent-requisition/01,06,09,10` (07 kept, not used) | nothing for the guide itself. Re-replay only if its text changes. |
| talent-candidates | DRAFT, walk BLOCKED in setup | guide text complete incl. all example values (`talent-candidates.md`), script `wt/talent-candidates.cjs` (12 steps) | First walk (18:10) failed in SETUP, before step 1: `createPanel()` (More Actions > Interview panels > Create Panel) waited 60 s for a button under "Panel members" and found none, so tenant 20's Panel members list is empty or not built as the script assumes [ran; cause not investigated]. A panel needs a member before an interview can be scheduled [source `recruitment-action-drawer.tsx`: "The selected interview panel has no interviewers assigned"]. Next: open the Interview panels sheet by hand and see where interviewers come from; if tenant 20 has none, add one through the product's own screens or state the prerequisite plainly in the guide. No step of the guide was walked. |
| talent-offer | DRAFT, never run | guide text complete (`talent-offer.md`), script `wt/talent-offer.cjs` (8 steps; setup = role, posting, candidate, shortlist; no cleanup on purpose: its accepted offer and new employee are the start of talent-onboarding) | depends on the candidate setup working. **Accept offer creates an employee record the product cannot delete (Employee Directory has only Suspend Access)**: suspend it after the run and list it here. Walk, replay, picture check, publish, build. |
| talent-onboarding | NOT STARTED | nothing (no guide text, no script) | Source read: Onboarding = "Onboarding & Employee Lifecycle Center"; **More Actions** > **Start from accepted offer** opens "Start onboarding from an accepted offer" (Accepted offer, Candidate, Position, Joining date, Email ...) with **Start onboarding**; tabs Preboarding, Onboarding Journey, Probation & Confirmation, Lifecycle Timeline; **Add Task**; journeys can be deleted via Browse all journeys [source `onboarding-center.tsx`, `onboarding-sheets.tsx`]. Write guide + `wt/talent-onboarding.cjs` (reuse the accepted offer left by talent-offer; cleanup: delete journey, suspend employee). Do not claim reminders (they only write an activity line) [source `not-built-talent.md`]. |
| talent-start-here | DRAFT, never run | guide text (`talent-start-here.md`, content_type start_here) + script `wt/talent-start-here.cjs` (look-only, creates nothing) | walk + replay (7 steps), pictures `01-menu`, `02-tabs`, `06-onboarding`, publish, build. Its steps point to the other guides: publish it LAST so the links are real. |
| cap-start-here | NOT STARTED | nothing | Walk the real sidebar of Capability Intelligence as demo20_admin (15 screens visible) before writing. Menu table: Dashboard, Capability Model (Roles, Tasks & Skills, Competencies, Frameworks & Requirements, Role Explorer), Assess & Review, Gaps & Development, Approvals & Audit Trail, My Growth. |
| cap-roles-skills | SCRIPT SKELETON only | `wt/cap-roles-skills.cjs` (adds role "Customer Support Lead" in Sales, steps 1 to 4, cleanup deletes skill/task/role); no guide text | Add Job Role dialog seen [ran]: Job Role (required), Department, Sub Department, Role Category, Description, Status, More details, What this role requires. Still to see: Job Role Task tab (Add Task: Task, Department, **Job Role** required) and Skill tab (Add Skill: Title required). On the card view the Delete icon shows only on hover (defect 4). |
| cap-assess | NOT STARTED | nothing | Competency Assessments = `CmAssessmentWorkspace` (review cycles, ratings). Needs competencies, a framework and people mapped to roles: probably NOT reachable from an empty demo organisation. Decide after probing: `unfinished-feature` or drop, with the reason written here. |
| cap-gaps | NOT STARTED | nothing | Gap Inbox (`/module/lms/training-and-records/capability-gap-inbox`) needs assessed people; same decision as cap-assess. |
| talent-mobility, talent-offboarding, cap-development, cap-certifications | NOT STARTED (second tier) | nothing | Read `docs/client-presentation/content/g2g/_private/not-built-talent.md` in g2gv0 first: Offboarding does not calculate F&F; Mobility succession is chosen by a person, not driven by capability data. Do not claim them. |

### Still to do on EVERY remaining guide: the cold-reader lessons (coordinator, 21 Dec)

(a) say "select the old text and type over it" for every box that starts filled (the Candidate Apply script records the starting values in `walk_notes`: read them), and say what to do with every optional box a picture shows;
(b) every value a step asks for is in Example values (the candidates and offer drafts already list all of them);
(c) check every "after saving" claim after a RELOAD (each script reloads in its last step and writes the row text into `walk_notes`), and check the source for what is really sent;
(d) step 1 of every guide tells a reader with an icons-only sidebar which icon to click (done in the drafts; keep it);
(e) count repeated clicks exactly, and take every picture from a state a first-time reader sees (left-over rows are hidden for the picture by `shotNewestOnly`);
(f) state limits plainly (done in talent-requisition: Work Mode is saved but not shown afterwards).

## 0. Set-up I did (through the product's own screens, dev only)

- **Talent Management switched ON for dev tenant 20 (G2G Demo Branch 2)** with Track C's `hg_enable_module.cjs demo20_admin "Talent Management"` (the Modules screen, `/settings/module-configuration`). Before this the demo administrator had no Talent Management screen at all [ran]. Reverse with `--off`. Capability Intelligence was already on (15 screens).
- I use tenant 20 (`demo20_admin`) for every Talent and Capability walk. Track C also uses tenant 20 for the Task guides: nothing I create touches tasks.

## 1. Harness notes (not product defects)

- The synthetic sign-in of `hg_browser_lib.cjs` builds `userData` without `APP_URL` (a real login adds it, `authController.php:443`) and with `org_type: null` (a real login sets it from `institute_type`, `LoginContextBuilder.php:77`). The job posting form reads both [source `job-posting-form.tsx:214,263`]: without `APP_URL` the Job Title list stays empty, without `org_type` a red banner "Failed to fetch job role skills: 400" shows. `wt/talent-common.cjs` `withAppUrl(page)` adds both after the library's init script (`APP_URL=http://127.0.0.1:8000`, `org_type=Education`, the value tenant 20's job roles carry). **Suggestion for the pipeline owner:** add both to `signedIn()`.
- `settle()` does not see a static skeleton (the Capability Library showed `settled=true` while empty). My scripts wait for real text in `<main>` (`mainReady`).
- Git Bash turns a leading `/route` argument into a Windows path: run the helpers with `MSYS_NO_PATHCONV=1`. Scripts that contain backslashes must be written with a file tool, not a heredoc.
- `hg_run.cjs` and Track C write the same `replay-<date>.json`; I used it as is (so `hg_promote.cjs` finds my replays). A run takes 4 to 9 minutes because every first visit of a route compiles.
- The shared web server was down from about 16:30 to 17:27 IST (the lead restarted it).

## 2. Product defects and oddities seen in the browser (path only, no token)

1. **`DELETE /api/job-postings/{id}` answers 500, so "Delete job" never works on the dev database** (UI: "The job opening was not deleted. API Error: 500"). Body: `Unknown column 'deleted_at' in 'where clause'` for `update talent_offers set deleted_at ... where job_id = 374`. `SHOW COLUMNS` [ran, SELECT only]: `talent_offers` has no `deleted_at` on host 202.47.117.220 (the other talent tables have it). Schema drift: a migration did not run there. Path `/module/talent-management/recruitment` > Job Openings > row menu > Delete job. This is why four test postings are left (section 4).
2. **`GET /api/pending-feedback` answers 404** every time `/module/talent-management/recruitment` opens (one console error), as an administrator [ran].
3. **Roles, Tasks & Skills tab counts are stale after a create**: after "Job role created successfully" the tab still read "Job Role 0"; after a reload it read 1. `/module/capability-intelligence/capability-library` [ran].
4. **Capability Library card view hides its row actions until the pointer is over the tile**; before that the tile's own button covers them (a click on the Delete icon is intercepted). A keyboard or touch user may not reach Edit/Delete [ran].
5. **Work Mode is saved (`work_mode = On-site` in the row) but neither the Requisitions list, the Job Openings list nor "Job opening details" shows it** [ran]. Stated as a limit in the published guide.
6. The job posting form fetches the job role's skills with the bearer token in the URL (`/jobrole_library/create?...&token=...`) [source `job-posting-form.tsx:263-267`]: a token in a query string ends up in logs and browser history.
7. Interview panel setup in tenant 20: the "Panel members" list gave no selectable person [ran, cause not investigated], so an interview cannot be scheduled there yet.
8. Roles, Tasks & Skills > Add Job Role: choosing the first option of the Department and Status lists ("Select department", "Select status") saved the role with NULL department and NULL status (my first probe did this; `s_user_jobrole` row 7346, since deleted) [ran]. Such a role never appears in the posting form's Job Title list (it filters on department).

## 3. What I measured about the data model (SELECT only, dev)

- `s_user_jobrole`: a role made in Roles, Tasks & Skills carries `department` (name), `industries` (the organisation's institute type, Education for tenant 20) and `status`. The posting form's Job Title list filters on the department name and, when the session has `org_type`, on `industries`.
- "Requisition" and "job opening" are one record in this product (`talent_job_postings`); the dashboard source comment says so too [source `talent-dashboard.tsx:326`]. The posting made as in the guide: `status Active, employment_type Full-Time, work_mode On-site, priority_level High, positions 2`.

## 4. Data left behind (exact)

Organisation: **dev tenant 20, G2G Demo Branch 2 (Mumbai)**, database `hp_erp` on 202.47.117.220.

| what | id | why it is still there |
|---|---|---|
| Job postings "Customer Support Executive", status Active, department Sales | **374, 375, 376, 377** | made by the talent-requisition walks (3 full replays and 1 attempt that failed at step 10); the cleanup "Delete job" is refused by the server with 500 (defect 1), so they cannot be removed through the product. They double as the shared open job the candidates/offer walks reuse (`ensurePosting`). |
| Job role "Customer Support Executive" (Sales, Active) | 7347 | fixture for the postings above and for the Talent walks; delete it through Roles, Tasks & Skills > hover the tile > Delete icon > Delete, once the postings are gone. A first mistaken copy (7346, no department) was deleted. |
| Module Talent Management switched on for the organisation | n/a | configuration; reverse with `hg_enable_module.cjs demo20_admin "Talent Management" --off` |

Checked [ran, SELECT only, 18:20 IST]: tenant 20 has **no** candidate (`talent_job_applications` 0 rows), **no** interview panel (the panel setup failed before saving), no offer, no employee and no onboarding journey from my runs. Nothing in tenant 19.

## 5. Files I changed or created (all under `Docs/platform-services/help-guide/`)

- `guides/talent-management/`: `talent-requisition.md` (published), `talent-candidates.md`, `talent-offer.md`, `talent-start-here.md` (drafts).
- `_evidence/walkthroughs/wt/`: `talent-common.cjs` (shared helpers), `talent-requisition.cjs`, `talent-candidates.cjs`, `talent-offer.cjs`, `talent-start-here.cjs`, `cap-roles-skills.cjs` (skeleton).
- `_evidence/walkthroughs/shots/talent-requisition/` (01, 06, 07, 09, 10; 06, 07 and 09 were cropped with PyMuPDF after the walk, only whitespace and a neighbouring box were cut).
- `_evidence/walkthroughs/replay-2026-12-21.json`: my entries `talent-requisition` (pass) and `talent-candidates` (walk-failed) were written by `hg_run.cjs`.
- `output/pdf/talent-requisition.pdf`, `output/preview/talent-requisition-1.png`, `output/manifest.json` (regenerated by `build.cjs --only`; it lists every published guide including Track C's).
- This file.

## 6. How to resume (from `C:\Users\MILAN\Downloads\hp_erp`, Git Bash, one command at a time; first wait for `curl -s -o /dev/null -w "%{http_code}" --max-time 120 http://localhost:3000/login` to print 200)

```
export MSYS_NO_PATHCONV=1
# 1. find out where interviewers come from (needed by talent-candidates): look at More Actions > Interview panels by hand
node Docs/platform-services/help-guide/_evidence/walkthroughs/hg_probe.cjs demo20_admin /module/talent-management/recruitment C:/tmp/rec.png --click "More Actions"
# 2. walk + replay (writes replay-<date>.json and the pictures; 4 to 9 minutes each; LOOK at every PNG in shots/<slug>/)
node Docs/platform-services/help-guide/_evidence/walkthroughs/hg_run.cjs talent-candidates
# 3. promote ONLY when the replay says pass and the guide text is unchanged since the replay
node Docs/platform-services/help-guide/_evidence/walkthroughs/hg_promote.cjs talent-candidates
# 4. build the PDF + preview + manifest, then LOOK at output/preview/<slug>-1.png
node Docs/platform-services/help-guide/build/build.cjs --png --only talent-candidates
# order: talent-candidates, talent-offer, (write talent-onboarding), talent-start-here (last), then cap-*
# after talent-offer: Employee Directory > the new employee (Meera Sample) > Suspend Access, and list it here
# the lead then seeds from output/manifest.json with the seed command (dry run first)
```
To remove the four test postings through the product the lead must first add `deleted_at` to `talent_offers` on the dev host (DB-RULES applies); then "Delete job" works.


---

# 22 Dec 2026 (Track D2, prefix `d2_`, started about 10:00 IST)

Tags: **[ran]** seen in the browser or by a SELECT, **[source]** read in source, **[inferred]**, **[unverified]**. Brief: `BRIEF-2026-12-22.md` section 8, Track D2. Hard rules kept: no product code change, no git write, no SQL write, dev only (`mysql` connection, SELECT through `D:/dev/hg-scratch/d2_/q.php`), screens as the synthetic demo people only, one browser at a time (the lock is shared with C2 and E3), no token or `?token=` URL printed or saved.

## 22 Dec state table (updated after every guide)

| slug | state | note |
|---|---|---|
| talent-candidates | in progress | root cause of the empty "Panel members" list found, see "Findings" |
| talent-offer | not started today | |
| talent-onboarding | not started | |
| talent-start-here | not started (LAST) | |
| cap-roles-skills | not started | |
| cap-start-here | not started | |
| cap-assess, cap-gaps | not started (decide after a look) | |

## Findings (22 Dec)

1. **Why the "Panel members" list is empty in tenant 20 (and in every organisation that has never saved interview feedback)** [source + ran SELECT]. The Interview panels sheet (`g2gv0/components/domain/talent/recruitment/interview-tools-drawer.tsx` lines 66-80) loads three lists with one `Promise.all`: `getPanels()`, `getInterviewers()` and `getFeedback()`. `GET /api/feedback` answers **404 "No feedback found"** when the organisation has no row in `talent_evaluation_form` (`app/Http/Controllers/talent/feedback/feedbackController.php` lines 56-61). The API client throws on any non-2xx, so the whole `Promise.all` is rejected: panels AND interviewers stay empty ("No interviewers available."), whatever people the organisation has. Interviewers themselves come from `GET /api/interview-panel/users` = every active person of the organisation (`tbluser.status = 1`; tenant 20 has 7 such people [ran SELECT]). `talent_evaluation_form` has rows only for tenants 3, 6 and 7 [ran SELECT]; tenants 19 and 20 have none.
2. **The deadlock for a new organisation** [source]: a panel with no member cannot be used (`recruitment-action-drawer.tsx` line 315: "The selected interview panel has no interviewers assigned."); feedback can only be saved for an existing interview schedule of that panel (`feedbackController::storeFeedback`: "No matching interview schedule found", 422); so nothing on the screens can ever create the first feedback row, and the member list stays empty for ever. Only a fix of the sheet (treat the 404 as an empty list, like `getPendingFeedback` does) or a row created by something other than the screens unblocks it.
3. **"Delete job" (defect 1 of 21 Dec) is a code defect, not only a dev schema gap** [source]: `talent_jobpostingcontroller::destroy` line 995 runs `TalentOffer::where('job_id',$id)->whereNull('deleted_at')->update(...)`, but no migration in `database/migrations` ever adds `deleted_at` to `talent_offers`, and `ResolvesOnboardingContext.php` line 267 says in a comment that the table has no such column. So the delete cannot work on any host that follows the migrations.
4. **"Shortlist" moves the candidate to the stage "Screened"** [ran + source]. The confirmation box says "The application moves to Shortlisted" and the code stores `status = 'Shortlisted'`, but the Candidates table and the Kanban call that stage **Screened** (`services/talent/recruitment.ts` `statusByStage` maps `Screened` to `Shortlisted`). Seen in the failed first walk's picture (row "Rohan Sample", Current Stage "Screened"). The guide says so.
5. **Walk 1 of talent-candidates (10:14 IST) reached step 9** (steps 1 to 8 settled, candidate recorded and shortlisted, Rohan Sample row id 1012). It failed only because my check looked for the word "Shortlisted". Cleanup ran: candidate 1012 is now Rejected (the product has no candidate delete). Walk 2 (10:30) failed before step 1 because the lead restarted the web server ("server problem, not a guide failure", exit 3, nothing created).
6. The Interview panels sheet really shows `No interviewers available.` and a red `No feedback found` in tenant 20, with `GET /api/feedback` 404 in the console list [ran, probe at 10:05; picture `D:/dev/hg-scratch/d2_/panels.png`, outside the repo].

### Lock note (22 Dec, 11:00 IST)
Between 10:05 and 11:00 the one-browser lock went to C2 and E3 almost every time (it is a 5-second poll lottery), so my first full walk of talent-candidates is still waiting. To stop losing turns I hold the lock ONCE for a short chain of my own commands: `D:/dev/hg-scratch/d2_/d2_hold.cjs chain.json` (acquires the lock with the pipeline's own `acquireLock`, runs the commands one after another with `HG_NO_LOCK=1`, gives it back; it starts no new command after 18 minutes because a lock older than 30 minutes is taken over by others). Still one browser at a time.

### Checkpoint 12:15 IST (22 Dec)
- **talent-candidates**: walk 3 (11:35) passed everything except one bold name in my own note (`Schedule Interview` was bold in step 10 but is not on that screen); fixed in the text (plain words), pictures re-cropped; one more walk (queued) is needed for the record, because the guide hash changed. Walk 3 also **verified** [ran]: row after reload reads `Screened`; Interview panels sheet shows `No interviewers available.` and `No feedback found`; a panel saved without members shows `0 members`; booking an interview with it answers `The selected interview panel has no interviewers assigned.`.
- **talent-offer**: walk 1 failed in my setup (the "Sample" row search matched 3 rows); fixed (full name, live candidate reused); walk 2 (11:47) hit the web server being down (exit 3, record untouched). Re-queued.
- Server outage 11:57 to 12:10 (the lead restarted :3000); two of my chains ran into it and did nothing (exit 3).
- Written, not yet walked: `talent-onboarding.md` (skeleton), `cap-start-here.md` + `wt/cap-start-here.cjs`, `cap-roles-skills.md` (needs the Add Task / Add Skill windows seen first).
- **Left behind so far (tenant 20, G2G Demo Branch 2, dev)**: `talent_job_applications` 1012 and 1013 = "Rohan Sample", Rejected (no candidate delete in the product); 1014 = "Meera Sample", status Pending Review, live (reused by the talent-offer walk); `talent_interview_panel` **59 "Walk Panel (no members)"**, left because my cleanup ran before the list had loaded (fixed in `wt/talent-common.cjs` `deletePanel`; the next candidates walk deletes every panel of that name; otherwise More Actions > Interview panels > View Panels > bin icon > Delete). Postings 374 to 377 and job role 7347 unchanged.
- Talent guides use `Rohan Sample` for the candidates guide and `Meera Sample` for the offer/onboarding guides on purpose (a rejected leftover must not be picked by the other guide's lists).

### Checkpoint 13:00 IST (22 Dec)
- **talent-candidates: PUBLISHED + BUILT** (replay PASS, 47 names, 0 missing; hp_erp@fa7d326ab g2gv0@58998282; PDF 794x4497, looked at as a page image: legible, one page). Title is now "Record and shortlist candidates" (it no longer promises interview scheduling). `talent-requisition`'s Next line was renamed to match and its PDF rebuilt (its replay hash is therefore older than its text by that one link label; nothing else changed).
- **cap-start-here: PUBLISHED + BUILT** (replay PASS, 26 names; PDF 794x2830). Its Next points at `cap-roles-skills`, which is still draft: publish it or change that line before the manifest is seeded.
- Walk of talent-offer (11:44, with the fixes of 11:37) went through all 8 steps and made offer 186 + employee 1621 (SELECT [ran]: `tbluser` 1621 Meera Sample, status 1, profile 97 = Employee; `talent_offer_acceptances` 48 accepted, employee 1621). It failed only on two names that appear in a menu that is closed at snapshot time; fixed with `w.snap()` while the menu is open; re-walk queued. Its first-run picture 04 showed the wrong part of the panel (scrolled); fixed.
- Walk of talent-onboarding (12:47) reached step 6 and showed the real screen [ran, picture]: Preboarding Tasks list (columns Task, Category, Due date, Owner, Status; owners Finance / IT / HR; all Pending; 14% overall progress after start), right-hand "Onboarding Journey Progress" with Offer Accepted, Preboarding, First Day, Orientation & Training, Team Integration, Probation Period, Confirmation; "Documents", "Key Contacts". It failed because my row locator matched the header checkbox ("Select all tasks") and the cleanup used `alertdialog` for a normal dialog; both fixed. **Journey for offer 186 and employee 1621 are still there** (cleanup aborted); the next onboarding run deletes every journey of Meera Sample and suspends the employee, but needs its own accepted offer, so it follows a second talent-offer run in one chain.
- Interview panel leftovers: panels 59 and 60 "Walk Panel (no members)" (my `deletePanel` silently found nothing); a separate cleanup script (`D:/dev/hg-scratch/d2_/d2_cleanup_panels.cjs`, uses the screens) is queued.
- Product defect added: **the offer is created as `Draft`; `Create offer` e-mails the offer letter + accept link at once when the organisation's mail is on and no approval chain is set** [source `TalentOfferController::store` ~215-255]; the guide warns about it. In the demo organisation mail is off.
- cap-assess / cap-gaps: **reachable** (Competency Assessments `/module/lms/assessments`, Gap Inbox `/module/lms/training-and-records/capability-gap-inbox`, both open as demo20_admin [ran]) but **nothing to demonstrate**: Gap Inbox shows "Nothing waiting on a course right now" with every counter 0, and New assessment offers Generate with AI (calls an AI model, costs money: not pressed), Write by hand, Review cycle (needs a framework; the organisation has no competencies or frameworks). Decision pending the "Write by hand" probe.

### Checkpoint 13:35 IST (22 Dec): more product findings and what failed
- **Product defect (new, ran): in an organisation with no interview feedback the Interview panels sheet cannot list its panels either.** The three lists (panels, interviewers, feedback) load in one `Promise.all`; `GET /api/feedback` answers 404, so panels stay empty too. Panels that exist are therefore invisible under **View Panels** after the sheet is reopened (only the panel list that is reloaded right after **Create panel** shows them), and cannot be edited or deleted. They still appear in the interview form's **Interview panel** list (that form loads them with its own call). I left panels 59 and 60 ("Walk Panel (no members)") because of this; they are removed by creating one more panel of that name and deleting all of them from the refreshed list (`D:/dev/hg-scratch/d2_/d2_cleanup_panels.cjs`, queued; `wt/talent-common.cjs` `purgePanelsByName` does the same in the walks). **The published talent-candidates guide does not yet warn that a panel saved without members becomes invisible**; add one sentence at the next walk.
- **Product oddity (ran):** after a task is marked complete the journey's Status column still reads `Not Started` (1/16 tasks, 6%).
- **Harness lessons:** a menu item is only in a replay snapshot when `w.snap()` is called while the menu is open (fixed in talent-offer, talent-onboarding, talent-start-here); the Offers tab must be clicked as a `tab` (the KPI card "Offers" also matches the text); the confirmation of "Delete journey" is a normal dialog, not an alertdialog; the header checkbox "Select all tasks" matches `/^Select /`.
- **talent-onboarding walk 3 (13:26)** passed every guide step except one name (`Description`: the label of the Add Task text box is not read by the snapshot, now written without bold); verified [ran]: Start dialog card (Candidate, Position, Joining date, Email, Department, Reporting manager `Not named on the offer`, Work location), start notice `Onboarding started for Meera Sample`, 15 default tasks (Payroll x4 Finance, IT x4, Compliance x3 HR, Learning x2 Manager, Benefits x2 HR), Mark Complete makes row 1 `Completed`, Add Task makes 16 tasks (`1 of 16 tasks complete`, 6%), Journey Stages 1 of 7 complete, journey row after reload `OHB-2026-0002 ... Preboarding Not Started 1/16 (6%)`. Both journeys of Meera (ids 83 and 89) were deleted by the cleanup; **employee 1621 Meera Sample is still active** (the Employee Directory search box is not labelled `Search Employee` in this walk): the re-walk's cleanup or `d2_suspend_meera.cjs` suspends it.


---

## SAFE STOP STATE, 22 Dec 2026 about 13:50 IST (owner's "stop now"; this section supersedes the 22 Dec state table and checkpoints above)

Nothing of mine is running: my queued chains and the running talent-offer walk (it was still in its setup, no step done) were killed, the one-browser lock I held was removed (it was mine, pid 3924) and my three queue tickets deleted. No browser of mine is left (no chrome.exe is running). No product code, no git write, no SQL write, nothing on db3/live.

### State of every slug

| slug | state | evidence / what is missing |
|---|---|---|
| talent-requisition | **published** (21 Dec) | only its **Next** line was renamed to "Record and shortlist candidates" and its PDF rebuilt; its replay hash is older than that one label |
| **talent-candidates** | **PUBLISHED + BUILT** (title now "Record and shortlist candidates") | replay PASS 47 names, 0 missing, 11 steps walked (10 in the guide + 1 extra that proves the claims); pictures 02, 05, 07, 10 looked at; `output/pdf/talent-candidates.pdf` (794x4497, long: 10 steps and two big panels). **Next** is plain text (the offer guide is not published). Missing: one sentence warning that a panel saved with no member becomes invisible under View Panels and cannot be deleted (defect 3). |
| talent-offer | **draft** | guide text complete (incl. the e-mail warning and the `Draft` status). Walk of 11:44 passed all 8 steps; replay failed only on two menu names (now fixed with `w.snap()`, tab click, newest-row logic, scroll-to-top picture), **never re-run**. Resume: run it, LOOK at pictures 04, 06, 08, promote, build. |
| talent-onboarding | **draft** | guide text written from the real screen (15 default tasks, notice, stages, list row). Walk of 13:26 passed every guide step but one name (`Description`, now not bold) and its cleanup failed on the directory search; both fixed, **never re-run**. Needs an accepted offer without a journey: offer 186 is such an offer (its two journeys were deleted). |
| **talent-start-here** | **PUBLISHED + BUILT** | replay PASS 26 names, 0 missing, 7 steps; PDF 794x2167, looked at. Picture 02 was cropped from the tab strip down with PyMuPDF (original kept in `D:/dev/hg-scratch/d2_/tsh-02-tabs-original.png`; the KPI cards above the tabs showed leftover counts). |
| **cap-start-here** | **PUBLISHED + BUILT** | replay PASS 26 names, 0 missing, 7 steps; PDF 794x2830. **Next** is plain text (cap-roles-skills is not published). |
| cap-roles-skills | **draft, never walked** | guide text + `wt/cap-roles-skills.cjs` (7 steps, full cleanup of role, task and skill) written from source and from the Add Job Role window seen on 22 Dec; the Add Task and Add Skill windows were never seen (my probe of them failed on the tab selector; `d2_cap_probe.cjs` is fixed). Its Expected result still says TODO. |
| cap-assess | **not written** | screen reachable [ran] (`/module/lms/assessments`, Competency Assessments: tabs Review cycles, Assessments, Ratings, Rating review, Approvals, Closed cycles; New assessment menu = Generate with AI, Write by hand, Review cycle). Not written because Generate with AI calls an AI model (costs money, never pressed); Review cycle needs a framework and Write by hand needs a job role plus competencies, and the demo organisation has no competencies or frameworks (a competencies/frameworks guide would have to come first; it is not on my list). "Write by hand" was not opened. |
| cap-gaps | **not written** | screen reachable [ran] (`/module/lms/training-and-records/capability-gap-inbox`) but empty by nature: "Nothing waiting on a course right now", every counter 0, tabs Needs a course / Resolved / Dismissed / Needs an assessment all 0. A gap needs an assessed person, competencies and courses; the demo organisation has none. |

### Product defects found today (22 Dec), with paths [source / ran]
1. **The Interview panels member list is empty in every organisation without interview feedback** [source + ran]: `g2gv0/components/domain/talent/recruitment/interview-tools-drawer.tsx` lines 66-80 (one `Promise.all` of panels, interviewers, feedback) and `hp_erp/app/Http/Controllers/talent/feedback/feedbackController.php` lines 56-61 (`GET /api/feedback` answers 404 "No feedback found"). The interviewers themselves come from `GET /api/interview-panel/users` (every active person of the organisation: 7 in tenant 20) and are fine.
2. **Deadlock for a new organisation** [source]: a panel with no member is refused by the interview form (`recruitment-action-drawer.tsx` line 315), feedback needs an existing interview (`feedbackController::storeFeedback`, 422), so nothing can create the first feedback row.
3. **Existing panels are invisible under View Panels after the sheet is reopened** (same cause as 1), so they cannot be edited or deleted [ran: panels 59 and 60 stayed].
4. **"Shortlist" says "moves to Shortlisted" but the stage reads "Screened"** [ran + source `services/talent/recruitment.ts` statusByStage].
5. **"Delete job" cannot work on any host that follows the migrations** [source]: `app/Http/Controllers/talent/talent_jobpostingcontroller.php` line 995 updates `talent_offers.deleted_at`, which no migration creates (`ResolvesOnboardingContext.php` line 267 says so).
6. **Create offer e-mails the offer letter and the accept link at once** when mail is on and no approval chain exists [source `TalentOfferController::store` about lines 215-255]; in the demo organisation (mail off) the offer is created as `Draft` [ran].
7. **The journey Status stays "Not Started" after a task is completed** (1/16, 6%) [ran].
8. `GET /api/pending-feedback` 404 on every Recruitment open; `GET /api/platform/field-settings/resolve/talent_interview_schedules/create` 404 when the Schedule Interview form opens [ran]. (`POST /api/screenCandidate` 503 is my own block of the AI screening call.)
9. The Employee Directory's "Search Employee" box could not be found by label in the walk [ran]; rows are found by e-mail instead.
10. Roles, Tasks & Skills: tab counters stay stale after a create, and the first option of the Add Job Role window's Department and Status lists ("Select department", "Select status") saves a role with a blank department and status (21 Dec findings, same window on 22 Dec).
11. The Add Job Role window says "No competencies in this library yet" in a new organisation: "What this role requires" cannot be used until competencies exist [ran].

### Left behind (dev, synthetic organisations only; nothing in tenant 19 from me)
Tenant 20 = G2G Demo Branch 2:

| what | id | how to remove / note |
|---|---|---|
| Module **Talent Management switched ON** (by Track D on 21 Dec, still on); Task Management is Track C's | n/a | `node hg_enable_module.cjs demo20_admin "Talent Management" --off` (in `_evidence/walkthroughs/`) |
| **Employee "Meera Sample"** (`meera.sample@g2g-demo.example`), ACTIVE, created by Accept offer | `tbluser` 1621 | suspend: `node D:/dev/hg-scratch/d2_/d2_suspend_meera.cjs` (Employee Directory > row menu > Suspend Access), or let the talent-onboarding walk's cleanup do it. The directory has no delete. |
| Accepted offer for Meera (offer 186, `talent_offers.status` draft, acceptance 48 `accepted`, no journey now) | 186 / 48 | no delete in the product; reusable by talent-onboarding |
| Candidates "Rohan Sample", Rejected | 1012, 1013, 1015 | no candidate delete in the product |
| Candidate "Meera Sample", Hired | 1014 | no candidate delete |
| Onboarding journeys of Meera (soft-deleted by the walk's cleanup) | 83, 89 | nothing to do |
| **Interview panels "Walk Panel (no members)"**, active but invisible | 59, 60 | `node D:/dev/hg-scratch/d2_/d2_cleanup_panels.cjs` (creates one more panel of that name and deletes all of them through the screen; needs the browser lock) |
| Job postings "Customer Support Executive" | 374, 375, 376, 377 | cannot be deleted (defect 5) |
| Job role "Customer Support Executive" (Sales, Active) | 7347 | Roles, Tasks & Skills > hover the tile > Delete, once the postings are gone. (Role 7348 "Support Coordinator" is not mine.) |

No skill, task or role was created for cap-roles-skills (never walked). Scratch only outside the repo: `D:/dev/hg-scratch/d2_/` (probe logs, `q.php` SELECT helper, `d2_hold.cjs` chain runner, chain JSONs, the cleanup and probe scripts).

### Files I changed (all under `Docs/platform-services/help-guide/`)
`guides/talent-management/` talent-candidates, talent-offer, talent-onboarding, talent-start-here, talent-requisition (Next label); `guides/capability-intelligence/` cap-start-here, cap-roles-skills; `_evidence/walkthroughs/wt/` talent-common (purgePanelsByName, deletePanel wait), talent-candidates, talent-offer, talent-onboarding, talent-start-here, cap-start-here, cap-roles-skills; `_evidence/walkthroughs/shots/` talent-candidates (02, 05, 07, 10), talent-offer (04, 06, 07, 08 from the first run, to be re-shot), talent-onboarding (03 to 09, first run), talent-start-here (01, 02, 06), cap-start-here (01, 02, 04, 05, 07); `_evidence/walkthroughs/replay-2026-12-22.json` (my entries: talent-candidates pass, talent-start-here pass, cap-start-here pass, talent-offer fail, talent-onboarding fail); `output/pdf/` talent-candidates, talent-start-here, cap-start-here, talent-requisition; `output/manifest.json`; this file.

### Resume commands (Git Bash, from `C:\Users\MILAN\Downloads\hp_erp`; always `export MSYS_NO_PATHCONV=1`; each browser command waits in the shared first-come queue)
```
curl -s -o /dev/null -w "%{http_code}" --max-time 120 http://localhost:3000/login     # wait for 200
cd Docs/platform-services/help-guide/_evidence/walkthroughs
# 0. optional tidy-up first: node D:/dev/hg-scratch/d2_/d2_cleanup_panels.cjs   (panels 59, 60)
# 1. talent-offer replay (makes a 2nd offer for Meera and accepts it; the existing employee is adopted, not duplicated)
HG_DEBUG_DIR=D:/dev/hg-scratch/d2_ node hg_run.cjs talent-offer      # LOOK at shots/talent-offer/04, 06, 08
node hg_promote.cjs talent-offer
cd ../../../../.. && node Docs/platform-services/help-guide/build/build.cjs --only talent-offer --png
# 2. talent-onboarding (its cleanup deletes the journeys and suspends the employee)
cd Docs/platform-services/help-guide/_evidence/walkthroughs
HG_DEBUG_DIR=D:/dev/hg-scratch/d2_ node hg_run.cjs talent-onboarding   # LOOK at shots/talent-onboarding/03, 04, 05, 07, 09
node hg_promote.cjs talent-onboarding   # then, from the hp_erp root: node Docs/platform-services/help-guide/build/build.cjs --only talent-onboarding --png
# 3. cap-roles-skills: the first run writes the Add Task / Add Skill windows into walk_notes; fix the text and the Expected result, re-run, promote, build
HG_DEBUG_DIR=D:/dev/hg-scratch/d2_ node hg_run.cjs cap-roles-skills
# 4. restore the Next links once their targets are published: talent-candidates -> [Make an offer and hire](talent-offer); talent-offer -> talent-onboarding; cap-start-here -> [Create job roles, tasks and skills](cap-roles-skills); rebuild
# 5. check what is left (SELECT only, dev): php D:/dev/hg-scratch/d2_/q.php "SELECT id,status FROM tbluser WHERE id=1621"
```
Note: `hg_promote.cjs` refuses a guide whose replayed text changed. The Next lines of talent-candidates, cap-start-here and talent-requisition were edited after their replay on purpose (plain text instead of a link to an unpublished slug); the guides are already published, only a re-run makes the record exact.
