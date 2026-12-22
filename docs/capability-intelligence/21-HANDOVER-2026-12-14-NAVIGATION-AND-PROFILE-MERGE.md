# Handover, 14 December 2026: Capability Intelligence navigation, one module, and the Employee Profiles / Capability Progress merge

> Written at the end of the day for a fresh Claude Code session. Everything below was checked against Git, the two databases and fresh test runs at the end of 14 Dec 2026 (about 18:10 local). Where something could not be verified it is marked **[unverified]**. Nothing is claimed as deployed unless it says so.
> This is the record of ONE session (the one the owner calls "the capability session"). Several other sessions work in the same two repositories at the same time; see section 11.
> No password, token or secret is in this file. Ask the owner for any password in chat.

> **UPDATE OF 15 DEC 2026:** the open list in section 10 below was done the next day (still uncommitted, nothing deployed, no database change). Read `17-CAPABILITY-LOOP-TEST-2026-12-10.md` section **16** for what each screen is now, what was removed and where its job lives, the decisions the owner may reverse (the Dashboard calendar; HR Executive profiles 48 and 54 and Candidate Assessments) and the list of files to stage. The permission decisions of section 10 were not touched. Sections 4 and 8 of THIS file (the uncommitted batch of 14 Dec) are still true.

## 0. Read these first (in this order)

1. This file.
2. `docs/capability-intelligence/17-CAPABILITY-LOOP-TEST-2026-12-10.md`, sections **13** (14 Dec repair pass, merged), **14** (one module, merged), **15** (folders and the profile merge, **uncommitted**). Section 15.4 is the open list.
3. `docs/capability-intelligence/20-OWNER-DECISION-AUTOMATIC-R1-R5.md` (the owner's rule: most work automatic, no human approval) and `PROGRESS.md` (log table, newest row on top).
4. Memory files (if the session has the memory folder): `g2g-capability-one-module-sidebar.md`, `g2g-capability-loop-live-test-dec10.md`, `g2gv0-browser-test-auth.md`.

## 1. Repositories, branches, who owns what

| | Path | Branch | Remote | State at 18:10 |
|---|---|---|---|---|
| Back end (Laravel) | `C:\Users\MILAN\Downloads\hp_erp` | `Milan-2` | `rajeshrafaliyatriz/hp_erp` | local HEAD `9c9155b6` is 5 commits ahead of `origin/Milan-2`; **those 5 belong to other sessions** (Workflows and Schedules, Communication). My 5 commits are already on origin. |
| Front end (Next.js) | `C:\Users\MILAN\Downloads\g2gv0` | `milan1` | `zeeltank/g2gv0` | HEAD `78cb4bfe` (Roles and Permissions session's commit), in sync with origin. |

Standing rules from the owner: only these two branches (no new branch, no worktree), never force-push, never merge pull requests (the owner merges, back end first), stage by explicit file list, commit and push only when the owner asks, never send e-mail/SMS/messages, DB writes only on local `mysql` and DB3 `live`, live tests only tenant 6 and users 63 and 28, never touch tenant 7, a before-image and one transaction before any live write, no DROP/TRUNCATE/mass delete without the owner's word.

## 2. The session's objectives today

1. Check what the previous (Codex) work looks like live as employee 63 (read-only), then **fix whatever is not proper** and make the capability system "proper and automatic" (owner, 14 Dec).
2. Then: put **every capability screen in one module** (Capability Intelligence), "move them under it, do not change URLs", in proper order, in **DB3 and local**.
3. Then (the last request of the day): **properly categorise the whole navigation** (the "My ..." rows looked like level 3), **investigate duplicate or overlapping screens** (Employee Profiles vs Capability Progress, then every other screen of the module), research and **use real design skills** (and the approved unslop skill), keep the screens compact, professional and understandable for a non-technical person, and **verify through the real screens** without disturbing other sessions.

## 3. What is DONE, committed and MERGED (verified from `git log` and `gh pr view`)

All four pull requests below are **MERGED** (back end first, as the owner merges).

| PR | Merged (UTC) | Commits (mine) | What |
|---|---|---|---|
| hp_erp **#644** | 09:22 | `74f5c3a5` (+ records `a8d9dfe3`, `defdc858`) | Capability repair pass: score matches the engine and ignores test-data ratings (`CapabilityScoreService`), `GET /login` with the password in the URL off by default (`AUTH_LEGACY_GET_LOGIN`), `POST /competency/ai-assessment/author` (hand-written MCQ assessments with no AI), generator refactor onto shared `scopedItems`/`storeDraft`, six stale tests and the route-gate fixture refreshed. |
| g2gv0 **#445** | 09:21 | `3c728541` | "Write an assessment by hand" card; "was 3, now 5" on automatically applied ratings; assignment and My Learning overdue / 0% labels; "Not yet assessed" on Capability Progress. |
| hp_erp **#646** | 10:45 | `a5b326db`, record `3387e9ad` | `php artisan capability:group-sidebar` (first version: one flat list of 15 rows under Capability Intelligence) and the `LmsSidebar::plan()` guard. |
| g2gv0 **#446** | 10:45 | `27329839` | Nine addresses added to `hooks/content-map-m2.ts` (the shell loads a screen from the content map of the module the menu row hangs under). |

## 4. What is DONE but NOT committed (my uncommitted work, verified in `git status` and `git diff`)

Safe copy outside the repositories: `D:\g2g-capability-safecopy\2026-12-14-eod\` (two patches, the two new test files, four before-images, six check scripts). It is a copy for safety only; the working tree is the source.

**hp_erp (4 files, all mine):**
- `app/Console/Commands/CapabilityGroupSidebarCommand.php` (rewritten: version 2, builds four folders, renames six rows, clears three icons, adds folder rights).
- `app/Services/Lms/LmsSidebar.php` (guard now skips a row anywhere under Capability Intelligence, not only a direct child).
- `tests/Feature/CapabilityGroupSidebarCommandTest.php` (10 tests).
- `docs/capability-intelligence/17-CAPABILITY-LOOP-TEST-2026-12-10.md` (section 15 appended; the only hunk).
- This file (new, untracked).

**g2gv0 (4 modified + 2 new, all mine):**
- `components/domain/competency/cm-employee-profiles.tsx` (six tabs, real Progress tab, invented History removed, "Profile info" tab removed, Person picker in the header, `?user=&tab=` deep link, curly apostrophe, `aria-hidden`).
- `components/domain/competency/cm-capability-progress.tsx` (voice follows `data.is_self`; jargon eyebrow removed).
- `components/domain/talent/development/capability-progress-record.tsx` ("Open full profile" for HR/admin, `aria-pressed`, search label, loading status).
- `lib/competency/employee-profile-screen.test.tsx` (modified, 17 tests in the file).
- NEW `lib/competency/capability-progress-roster.test.tsx` (3 tests), NEW `lib/competency/employee-profile-no-fake-history.test.ts` (1 source test).

Nothing in this section is committed, pushed or deployed. **The owner was asked "shall I commit, push and open the PRs for this batch?" and had not answered when he gave the safe-stop instruction, so no commit was made.**

## 5. Database changes (all executed; both databases are in the same final state)

Tool: `php artisan capability:group-sidebar --connection=<mysql|live> --accept-reveals [--apply | --rollback=<file>]`. Dry run by default; `--apply` saves a before-image and works in one transaction, and inside it re-measures every profile with the sidebar's own rule and aborts if any profile lost a screen.

| | Local (`mysql`, 202.47.117.220) | DB3 (`live`, 128.199.17.97) |
|---|---|---|
| Round 1 (flat list, 14 Dec ~09:56 UTC local / ~10:35 DB3) | 10 menu rows moved under root 2; 5 view-only rights added (ids 14633 to 14637) | 10 rows moved; 5 rights added (ids 14356 to 14360) |
| Round 2 (folders, 11:49 UTC) | folders **506 to 509**; 166 view-only rights (ids 15334 to 15499); 14 rows changed | folders **504 to 507**; 222 view-only rights (ids 14418 to 14639); 14 rows changed |
| Blocked profiles | 0 | 0 |
| Real `buildMenuTree` check against the before-image | 86 profiles, none lost a screen | 112 profiles, none lost a screen |
| End-of-day dry run (just now) | "Nothing to do" (97 profiles) | "Nothing to do" (112 profiles) |

Final tree under Capability Intelligence (id 2): 37 Dashboard (s1) | **Capability Model** (s2: 223 Roles, Tasks & Skills, 34 Competencies, 154 Frameworks & Requirements, 43 Role Explorer) | **Assess & Review** (s3: 155 Competency Assessments, 156 Employee Profiles, 303 Capability Progress) | **Gaps & Development** (s4: 475 Gap Inbox, 157 Development & Career Paths, 158 Certifications) | 208 Approvals & Audit Trail (s5) | **My Growth** (s6: 404 My Capability, 301 My Competency Assessment, 401 My Certifications); 332 Platform Services stays hidden (status 0).
Never changed: any `access_link`, any `status`, any row not listed. No migration file was written or run for this work (it is data changed by the command). Before-images (not in Git): `storage/app/capability-sidebar/` in `hp_erp` and the copy in the safe folder. The old values for an undo are in section 15.2 of doc 17.
Also read-only on DB3 earlier today: 14 unprocessed gap-responder events (tenant 6: 10, tenant 7: 4), harmless, nothing written, tenant 7 untouched.
Test tokens: the local token I minted (id 6517) is deleted. On DB3 there are **two tokens for user 28 named "Chrome on Windows 10 or 11" (ids 6749, 6750, created 11:13 and 11:20 UTC today)**; they are the owner's own browser sessions, not mine, and were left alone.

## 6. The decisions

**Approved by the owner (explicit words today):** commit, push and open pull requests for the first two batches; apply the grouping on DB3 as well as local; move screens **under** the module without changing URLs; properly categorise everything; merge screens that really overlap, but "do not merge screens simply because they look similar"; use proper design skills including the approved unslop skill; verify on the real screens; do not disturb other sessions.

**My decisions inside that mandate (the owner has not seen them one by one):**
1. Module keeps the name "Capability Intelligence". Flat list first, then four folders (Capability Model, Assess & Review, Gaps & Development, My Growth) plus two direct screens, based on the two read-only audits.
2. Six renames, display name only: Roles, Tasks & Skills; Competencies; Frameworks & Requirements; Role Explorer; Approvals & Audit Trail; Gap Inbox.
3. `--accept-reveals` was used: two profiles now also see a screen they already held a view right on (tenant-13 Admin sees the library screen; tenant-6 Auditor sees the audit screen, which was then called Audit & Activity Center) because their parent row had never been granted. The rights table says they were meant to see it.
4. **Employee Profiles and Capability Progress are NOT merged into one screen.** Employee Profiles is one person's file; Capability Progress is the organisation roster (also open to executive and auditor). The genuine overlap was the per-person history, so that part was merged: Employee Profiles got the real Progress tab, the invented History and the duplicate "Profile info" tab were removed, and Capability Progress links to the full profile.
5. The old skill matrix stays (read-only, collapsed) on the Ratings tab: no data and no feature of value was removed.

**Pending decisions for the owner:**
- Commit, push and PRs for the section 4 batch (back end first).
- Whether employees should keep their view right on **Capability Progress** (same report as My Capability) and on **Development & Career Paths** (a permission change, not a UI change).
- Whether executive and auditor keep reading the Capability Progress roster once the screens are merged further (today they can; Employee Profiles is admin and HR only).
- Whether to go further and make the Employee Profiles person list the Capability Progress roster (needs a back-end list that includes people without rating history).
- The Direction for the full unslop pass (its rule: show the audit and the direction and wait, unless the owner says "just do it").

## 7. Research and design skills (for the record)

A read-only research agent (14 Dec) ranked, from the sources it could open: **impeccable** (`pbakaus/impeccable`, "Operate" mode for apps and dashboards; use `shape`, `critique`, `audit`; never `bolder` or `overdrive`), the official **shadcn skill** (component code), **unslop** (`heydamir/unslop`, already approved and installed; polish pass; credit CC BY 4.0), **web-design-guidelines** (Vercel; final accessibility gate), **dataviz** for charts. Rejected: taste-skill (marketing-site aesthetics). ui-ux-pro-max only as a lookup. Distilled rules: two navigation levels at most; plain text-first labels; at most five or six short tabs; a person screen is a summary header plus tabs; compact tables; one question per dashboard; empty, loading and error states; single-column forms; neutral surfaces, one accent, 4px spacing.
**Actually used today:** the web-design-guidelines review (run on the touched regions; its findings were fixed or listed in doc 17 section 15.3) and the unslop principles on the touched regions. **Not done:** a full nine-pass unslop run, impeccable `shape` / `critique` on each screen, a design-system-wide polish. Do not claim those.

## 8. Testing (fresh runs at the end of the day)

- Front end, my test files (employee profile screen, no-fake-history source test, roster, module routes, assessment author rules and form, engine-state, assignment due, course card status): **62 pass, 0 fail**. The broader LMS + competency + platform suites passed **1,326 / 0 failed** earlier in the same session, after the last code change. `tsc --noEmit`: 13 errors, all in untouched `lib/intelligence-center` and `lib/signals` files. eslint clean on every file I changed.
- Back end, my tests (`CapabilityGroupSidebarCommandTest` 10, `HandAuthoredAssessmentTest` 9, `CapabilityScoreServiceTest` 3, `LoginSecurityTest` 3, `TestRatingsOnePathTest` 4 and the rest of that filter): **29 pass, 251 assertions**. Two deliberate breakages of the command each made tests fail, then were restored.
- Earlier whole-suite run (chunks, because one PHP process is killed at 300 s): about 9,000 tests, 76 Unit/Feature failures + 8 Security failures + 101 Security errors (a missing test `APP_KEY`), **none in Capability, Competency, Assessment, Evidence, Score or Login**; they are Signals, GTM, CRM-removal, Geo and similar, and the switched-off-user 401s that coincide with the Roles and Permissions session's work. This was not a clean-checkout before/after run.
- Real browser (local app, admin 28, token injected, token deleted afterwards): the sidebar shows the folders, the breadcrumb reads "Capability Intelligence > Assess & Review > Employee Profiles", Competency Assessments opens from its old LMS address, Employee Profiles shows six tabs and the Progress report. The local database has no rating history for tenant 6, so the timeline was empty. **Not done:** a browser check on DB3 data and as employee 63 with the new front end (it is not deployed).

## 9. Deployment status

- Back end of #644 and #646 and front end of #445 and #446 are merged. The owner reported the live site worked after clearing browser cookies (his words; not re-verified by me today).
- **The folders are live on DB3 as data now.** The new Employee Profiles / Capability Progress screens (section 4) are **not committed, not merged, not deployed**; until they are, live shows the new folders with the old Employee Profiles screen, which is safe because every address and content-map entry is unchanged.
- Browsers cache the sidebar until refresh or sign-in (`gtg-sidebar-cache-v3` in session storage).

## 10. Known bugs, limits and the open list

From the two read-only audits (each claim file:line in their notes, tagged read in source; summarised in doc 17 section 15.4):
- Capability Framework: "Add competency" is a second door to Competency Library "Create competency"; "Workflow & review" and Audit "Approvals" are one queue shown twice (and "approval" means four things); Role matrix and "Task competencies" overlap "Role requirements".
- Capability Explorer reads a graph not fed by the requirements the gap engine uses (it can disagree with "What this role needs"); it should read `/competency/role-needs`.
- Competency Assessments: the first tab opens on three test-building forms above a fixed-height list; "View Configuration" is a permanently disabled button although `GET/PUT /assessment-cycles/configuration` exists; recruitment "Candidate Assessments" does not belong there.
- Dashboard: 22 tiles (about 8 would do); counts plan approvals only, not competency approvals; its "Open gaps" figure and the Gap Inbox disagree.
- Jargon and names: KASBA, "Invisible", "Neo4j / graph", taxonomy, calibration, reconciliation; page titles do not match the new menu names (the page still says "Capability" under "Roles, Tasks & Skills").
- Employee Profiles: the tab is read from the address but not written back to it; the "Active" badge is hard-coded; the Capability Progress roster is not virtualised (up to 500 rows) and has no status filter.
- `content-map-m3.ts` and `content-map-m4.ts` still hold nine duplicate entries (kept on purpose so the deploy order did not matter); remove them once nothing depends on them.
- The old `GET /login` bridge is off by default; an unknown old client using it would stop working (`AUTH_LEGACY_GET_LOGIN=true` brings it back).
- A status 0 menu row loses its rights on the next Role & Permissions save: never retire a row that way.

## 11. Dependencies on other sessions, conflicts and risks

Other sessions work in the same two working trees right now. **Do not edit, stage, stash, revert or "clean" their files.** I verified (not assumed) that these are not mine:
- hp_erp: Roles and Permissions (`tblmenumasterG2gController.php`, `MenuRight.php`, `EnforceMenuRights.php`, `MenuRightsEnforcement.php`, `config/menu_rights_enforcement.php`, `routes/user-api.php`, `authController.php`, related tests and docs), Workflows and Schedules (`app/Services/Platform/*`, `routes/platform.php`, migrations 2027_01_12 to 2027_01_15, `tests/Feature/Automation/*`, `docs/platform-services/workflows-schedules/*`), Communication and Audit (`app/Domain/Communication`, `app/Domain/Audit`, `config/communication.php`, `config/audit.php`, `routes/audit.php`), `routes/api.php` (several hunks; **mine is only the `ai-assessment/author` route, already committed**). Tracked-file changes I could not attribute (`.env.example`, `RoleSettingsController.php`, `EmployeeDirectoryController.php`, `TenantSmsGateway.php`, `TenantWhatsappCloud.php`, `MailSender.php`, `EventRecorder.php`) are **[unverified]**, treat as not mine.
- g2gv0: `components/shell/gtg-app-shell.tsx`, `hooks/use-sidebar-navigation.ts`, `hooks/use-role-permissions.ts`, `components/shell/content-gate.tsx`, `no-access-screen.tsx`, `hooks/use-screen-access.ts`, `lib/screen-access*`, `services/navigation/screen-access.ts` (screen-access gating), `lib/automation/*`, `components/domain/automation/*`, `lib/audit/*`, `services/audit/*`, `app/platform-services/*`, `app/api/*/route.ts`, `next-env.d.ts` (rewritten by any `next dev`).
- Running right now and **not mine**: a Next dev server (ports 3000), a PHP server (8000), a phpunit run for `tests/*/Automation` and a node test for `lib/automation`. My own servers and test runs were stopped.
- **Menu-rights enforcement** (Roles and Permissions, in progress, shadow mode): when it enforces routes by menu row, a moved or renamed row keeps its `access_link`, so it should be unaffected, but re-test the capability screens as admin, HR, employee, executive and auditor once it is switched on.
- **Sweep risk:** one session has already committed another session's files by mistake (see `70b20a2c`). My uncommitted files sit in the same trees; if another session runs `git add -A` they could be swept into its commit. The safe copy in section 4 is the protection.
- `sub_institute_id` on menu and rights rows is text, NULL or a list: never scope a grant or revoke on it. `role_key` is NULL on the app host: filter through `RoleKey`.

## 12. Exact next steps, in dependency order

1. **Verify the state before touching anything** (sections 4, 5, 11): `git status` in both repos, `git log --since="2026-12-14"`, `gh pr list`, then `php artisan capability:group-sidebar --connection=mysql --accept-reveals` and `--connection=live` (dry runs, expect "Nothing to do"), and run the test files in section 8. Read what other sessions changed since (their progress docs under `docs/platform-services/*`).
2. **Ask the owner for the go-ahead** to commit, push and open PRs for section 4. If yes: stage by explicit file list (hp_erp 4 files + this handover file; g2gv0 6 files), back end first; never `git add -A`; do not stage `next-env.d.ts`. After the owner merges and the front end deploys:
3. **Verify on the live site** as employee 63 (ask the owner for the password; never write it down) and as admin: the Employee Profiles tabs, the Person picker, the Progress tab with real DB3 rating history, "Open full profile" from Capability Progress, the sidebar after a refresh, and one moved screen opened from its old address. Fix anything found.
4. Align names and titles (front end only, lowest risk): page headings and sub-titles to the new menu names; remove KASBA / "Invisible" / "Neo4j" wording from the screen text.
5. Remove duplicate doors: Framework "Add competency"; unify the approval queue (Audit "Approvals" becomes the one place; keep every `mapping-reviews` endpoint); fold "Task competencies" into "Role requirements".
6. Re-source Role Explorer from `/competency/role-needs`.
7. Competency Assessments: split the tab groups (Review cycles | Tests), open on the list, remove or wire the dead "View Configuration" button, move recruitment "Candidate Assessments" out. Preserve every `/assessment-cycles/*` and `/ai-assessment/*` endpoint.
8. Dashboard: trim to about 8 tiles and add the competency-approvals count; make the "Open gaps" figure and the Gap Inbox agree.
9. Design: run the owner-approved unslop skill properly (audit, show the five-line Direction, get the owner's answer, then the passes), plus impeccable `shape` / `critique` and the shadcn skill for component code, then the web-design-guidelines review as the last gate. Keep screens compact: fewer cards, no duplicate information, short copy.
10. Permissions decisions from section 6 (only with the owner's word); then remove the duplicate map entries in `content-map-m3.ts` and `content-map-m4.ts`.
11. After each step: update doc 17 and `PROGRESS.md`, run the tests, check a real screen in the browser, tag claims verified / read in source / inferred / unverified.

## 13. The precise resume point

Start at **step 1 and 2 above**. The code for the navigation folders and the Employee Profiles / Capability Progress change is **finished and tested but uncommitted**; the databases are already in their final state. Do not rebuild it and do not re-run `--apply` (it is a no-op now). The next new engineering work is step 4.
