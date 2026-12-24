# Organisation Management: progress

**Read this file first after any compaction or new session.** Then, in this order: `PROMPT-V2-APPROVED.md` (the rules this build follows), `_original/TASK-AS-PASTED.md` (the owner's 14 points, word for word), `CONTRACT.md` (what every track builds), `02-CROSSWALK.md` (one owner per thing), `01-EVIDENCE.md`, `DESIGN-LEDGER.md`, then the newest line of the log at the bottom. `PLAN-APPROVED-2026-12-23.md` holds the first plan (some of its premises were corrected by the evidence).

Update this file after every step. A point is DONE only with its proof beside it.

## Where things are (23 Dec 2026)

| | hp_erp (backend, Laravel 12) | g2gv0 (frontend, Next.js 16) |
|---|---|---|
| Folder | `d:\Vivek Work\laravel\hp_erp` | `d:\Vivek Work\next\g2gv0` |
| Branch to commit and push | `Milan-2` | `milan1` (created locally from `origin/milan1`; `origin/main` merged: `e17a082c`; Milan's Releases commit merged: `1d8b5549`) |
| PR target | `main` | `main` |
| Compare link | https://github.com/rajeshrafaliyatriz/hp_erp/compare/main...Milan-2 | https://github.com/zeeltank/g2gv0/compare/main...milan1 |
| Start of this build | `255c63a9` | `e17a082c` |
| Commits of this build | `7b6b5b66` local (docs). Milan pushed two docs commits to `origin/Milan-2` since (`59e7e58b`, `dc3b7ba0`): merge them before the push | none yet |

Never merge a PR, never deploy, never force-push. Milan also pushes to both branches: `git fetch` before every commit and push. Commit only through `docs/talent-management/_evidence/e2e/commit_private.py` with explicit paths.

## The 14 points

Status words: NOT STARTED, IN PROGRESS, BUILT (code written, not yet checked), DONE (checked, proof in the last column). Track letters are in `CONTRACT.md` section 1.

| # | Point | Track | Status | Proof (command and file in `_evidence/`) |
|---|---|---|---|---|
| 1 | Address tab: searchable Country, State, City, PIN, reusing Sales geography | A, B | BUILT | B front end written (GeoPlacePicker, country list, typed PIN) and re-run by me; A's `country_code` migration written; no render and no real save read-back yet. All code written by tracks A to D; integrator re-ran: BE 420+122 tests, MariaDb101Safety 43, route diff 16 new / 0 removed, FE tsc = baseline, eslint 0, 445 node tests, contract check 0 missing (`_evidence/integrator/`). NOT rendered in a browser, NOT run against real data. Owner tests it. |
| 2 | Employee Details drawer: full-size, every tab and sub-tab reviewed | B, D | BUILT | B shell done (7 tabs, full size, one scroll); D's two tabs built; not rendered. All code written by tracks A to D; integrator re-ran: BE 420+122 tests, MariaDb101Safety 43, route diff 16 new / 0 removed, FE tsc = baseline, eslint 0, 445 node tests, contract check 0 missing (`_evidence/integrator/`). NOT rendered in a browser, NOT run against real data. Owner tests it. |
| 3 | Attendance: one section (sub-tab and tab merged), from HRIT | B | BUILT | B built. All code written by tracks A to D; integrator re-ran: BE 420+122 tests, MariaDb101Safety 43, route diff 16 new / 0 removed, FE tsc = baseline, eslint 0, 445 node tests, contract check 0 missing (`_evidence/integrator/`). NOT rendered in a browser, NOT run against real data. Owner tests it. |
| 4 | Upload Documents: Document Library, no second store | A, B | BUILT | B built the Documents tab; A's typed-title patch is in. All code written by tracks A to D; integrator re-ran: BE 420+122 tests, MariaDb101Safety 43, route diff 16 new / 0 removed, FE tsc = baseline, eslint 0, 445 node tests, contract check 0 missing (`_evidence/integrator/`). NOT rendered in a browser, NOT run against real data. Owner tests it. |
| 5 | "Job Role Skill" becomes "Skills"; old KABA structure out; competency and KASBA mappings kept | D | BUILT | Track D built it. All code written by tracks A to D; integrator re-ran: BE 420+122 tests, MariaDb101Safety 43, route diff 16 new / 0 removed, FE tsc = baseline, eslint 0, 445 node tests, contract check 0 missing (`_evidence/integrator/`). NOT rendered in a browser, NOT run against real data. Owner tests it. |
| 6 | Job Role Tasks: Job Role, Critical Work Function, Responsibility, Task, shown as a hierarchy | D | BUILT | Track D built it (D13: responsibilities at role level). All code written by tracks A to D; integrator re-ran: BE 420+122 tests, MariaDb101Safety 43, route diff 16 new / 0 removed, FE tsc = baseline, eslint 0, 445 node tests, contract check 0 missing (`_evidence/integrator/`). NOT rendered in a browser, NOT run against real data. Owner tests it. |
| 7 | Level of Responsibility: investigated, redesigned, add/edit/delete for authorised users | A, D | BUILT | A's routes and table written; D's tab built. All code written by tracks A to D; integrator re-ran: BE 420+122 tests, MariaDb101Safety 43, route diff 16 new / 0 removed, FE tsc = baseline, eslint 0, 445 node tests, contract check 0 missing (`_evidence/integrator/`). NOT rendered in a browser, NOT run against real data. Owner tests it. |
| 8 | Competencies and Capability Progress: one section | D | BUILT | Track D built it (D12). All code written by tracks A to D; integrator re-ran: BE 420+122 tests, MariaDb101Safety 43, route diff 16 new / 0 removed, FE tsc = baseline, eslint 0, 445 node tests, contract check 0 missing (`_evidence/integrator/`). NOT rendered in a browser, NOT run against real data. Owner tests it. |
| 9 | Certificates: root cause, Document Library and certification system | A, B | BUILT | B built the tab (bearer-header download; I confirmed `RequireApiToken` and `ResolvesApiIdentity` read the bearer token); A's reader is in. All code written by tracks A to D; integrator re-ran: BE 420+122 tests, MariaDb101Safety 43, route diff 16 new / 0 removed, FE tsc = baseline, eslint 0, 445 node tests, contract check 0 missing (`_evidence/integrator/`). NOT rendered in a browser, NOT run against real data. Owner tests it. |
| 10 | Transfer History and History: one list from the Audit Log and business records | A, B | BUILT | B built the History tab; A's reader is in. All code written by tracks A to D; integrator re-ran: BE 420+122 tests, MariaDb101Safety 43, route diff 16 new / 0 removed, FE tsc = baseline, eslint 0, 445 node tests, contract check 0 missing (`_evidence/integrator/`). NOT rendered in a browser, NOT run against real data. Owner tests it. |
| 11 | Reporting Method (dropdown) and Reporting Manager wired in | A, B | BUILT | B built the Reporting part; A's reader is in. All code written by tracks A to D; integrator re-ran: BE 420+122 tests, MariaDb101Safety 43, route diff 16 new / 0 removed, FE tsc = baseline, eslint 0, 445 node tests, contract check 0 missing (`_evidence/integrator/`). NOT rendered in a browser, NOT run against real data. Owner tests it. |
| 12 | Emergency contacts (name, relationship, country code and number; add, edit, remove) and the label and spelling review | A, B | BUILT | A's table, routes and tests written; B's list, dialog and rules written. All code written by tracks A to D; integrator re-ran: BE 420+122 tests, MariaDb101Safety 43, route diff 16 new / 0 removed, FE tsc = baseline, eslint 0, 445 node tests, contract check 0 missing (`_evidence/integrator/`). NOT rendered in a browser, NOT run against real data. Owner tests it. |
| 13 | Sister companies: edit and delete | C | BUILT | C's controller, service and tests written; front end written. All code written by tracks A to D; integrator re-ran: BE 420+122 tests, MariaDb101Safety 43, route diff 16 new / 0 removed, FE tsc = baseline, eslint 0, 445 node tests, contract check 0 missing (`_evidence/integrator/`). NOT rendered in a browser, NOT run against real data. Owner tests it. |
| 14 | Structure Preview removed from Organisation Profile | C | BUILT | C rewrote `organization-information.tsx`. All code written by tracks A to D; integrator re-ran: BE 420+122 tests, MariaDb101Safety 43, route diff 16 new / 0 removed, FE tsc = baseline, eslint 0, 445 node tests, contract check 0 missing (`_evidence/integrator/`). NOT rendered in a browser, NOT run against real data. Owner tests it. |
| W | Word notes outside the 14: Guided Setup (done by Milan, 22 Dec), one-page set-up (done), sidebar order (owner: organise Organisation Management in the right order, `tblmenumaster_g2g`) | C | BUILT | C wrote the migration `2027_01_27_110000` (not applied anywhere) and its rehearsal. All code written by tracks A to D; integrator re-ran: BE 420+122 tests, MariaDb101Safety 43, route diff 16 new / 0 removed, FE tsc = baseline, eslint 0, 445 node tests, contract check 0 missing (`_evidence/integrator/`). NOT rendered in a browser, NOT run against real data. Owner tests it. |

## Decisions made by the owner (23 Dec 2026)

1. Guided Setup and the one-page Organisation set-up are already done. Only confirm nothing of them still shows.
2. Sidebar: put Organisation Management in the order the build judges best, in `tblmenumaster_g2g`, the same sub-menu look as Sales.
3. Migrations and menu rows may be applied to dev and live, with safeguards, one file at a time, each only after the owner names it in chat. **Nothing has been applied.**
4. Push both branches and give the two compare links. Never merge, never deploy.
5. Three agents at most at once.

## Decisions made by the build, with a default (owner can change any of them; nothing is hard to undo)

The session had no way to ask the owner mid-run, so each open question got the recommended default below. Each is listed again in the PR text and in the Gujarati summary as "your decision".

| # | Question | Default used | Why | Cost to change |
|---|---|---|---|---|
| D1 | PIN dropdown: there is no PIN master anywhere | Typed field with a check (6 digits for India). **No PIN data added** | The prompt says ask before adding PIN data | One import job and one picker later |
| D2 | What is "multiple responsibilities" (note 3, point 7)? | Several responsibility statements per person, each with a level 1 to 7; plus the person's one main level | The reviewer's note sits on the Level of Responsibility tab; the legacy multi-select was never used on live | One table (`employee_responsibilities`), removable |
| D3 | Who edits the level definitions (`s_level_responsibility`)? | Nobody in this build; they are platform reference data shared by every organisation. People set a person's level and add responsibilities | Editing a global table from one organisation's screen would change all organisations | A platform-owner screen later |
| D4 | What does Reporting method change? | Nothing yet. It becomes a list (Direct, Matrix); an old stored value is shown, never blanked | No code reads it; inventing an approval rule would be a guess | A rule once the owner names it |
| D5 | Which pair does the reviewer's "Job role skill + Competency" mean? | One top tab "Skills and competencies" with inner tabs Competencies (which now includes Capability Progress) and Skills | Satisfies points 5 and 8 and note 4 together | Split the tab again |
| D6 | Emergency-contact relationships: where do they live? | A fixed list served by one endpoint (`GET api/employee-record/options`) | Master Setup holds policies, not lists (E2) | Move to a table later |
| D7 | Direct Deposit sub-section | Removed from the drawer | The server drops 4 of its 6 fields; "Direct Deposit" is a US term; bank name and branch stay in the database | Re-add with a real, masked bank record |
| D8 | Spelling: Organisation or Organization, Centre or Center | Keep the product's existing entity names (the Centers page, menu rows come from the database); fix real typos and inconsistencies on one screen | Changing only the drawer would put two spellings side by side | Owner decides, then one search and replace |
| D9 | Responsibility level in Job Role Tasks | No new Responsibility table. The role's responsibilities text is shown at role level; functions and tasks below | Nothing stores responsibilities per function | A table and an editor in the Capability Library |
| D10 | "Show me before merging any pair" | Screenshots of the merged tabs go in the PR text. The owner merges the PRs himself | The owner reviews on the live frontend before merging | Split the tab |
| D11 | Dev database login | Not received. All row counts, live sidebar rows and the no-op save diff against real data are marked **unverified** | The first message asked once; no answer | Provide a read-only login |
| D12 | Two numbers for one thing: Competency (levels 1 to 5, from the gap report) and Capability Progress (0 to 100 score, "gap reduced") | In the merged drawer section the headline and every status come from the gap report only; Capability Progress contributes the history ("How it changed") and nothing else. The 0 to 100 score stays on the Capability Progress roster page | The server's own comment says the two can disagree (`CapabilityProgressController.php:165-168`); the owner asked for one section | Show the score again as a labelled second figure |
| D13 | Where responsibilities appear in the Job role hierarchy (point 6) | Job role, its responsibilities as a short list at role level, then critical work function, then tasks. No link from a responsibility to a function is invented | Same as D9 | Same as D9 |

## Owner questions still open

- A read-only dev database login, only through the environment of one command (asked in the first message; no answer yet). Without it, everything that needs real rows stays unverified.

## Findings (OM-nnn: cause, fix, proof). Status OPEN until the proof is in `_evidence/`

| ID | Finding | Source | Track | Status |
|---|---|---|---|---|
| OM-001 | The legacy edit read crashes for an employee with no job role (`tbluserController.php:1346`; `show` `:1859`) | E2, re-read by me | A | OPEN |
| OM-002 | Typing is lost whenever the shell re-renders: `mergedEmployee` is a new object each render and the form resets on `[employee]` (`employee-directory-sheets.tsx:748-776`, `personal-info-tab.tsx:99-141`) | E1, re-read by me | B | OPEN |
| OM-003 | The form sends every field on every save, so a stored job role from another department, or an empty profile role, refuses every save with a 422 | E1 4.1 | B | OPEN |
| OM-004 | The server drops unknown keys with HTTP 200 (`writableFrom`) | E2, re-read by me | A | OPEN |
| OM-005 | Direct Deposit: four of six fields are dropped by the server | E1 4.6 | B | OPEN |
| OM-006 | `show()` is token-only and unredacted (address, bank text, reporting method of anyone in the tenant) | E2 | A | OPEN |
| OM-007 | The manager picker offers inactive people and the person themselves; the server refuses them | E1 4.3 | B | OPEN |
| OM-008 | A manager change made in the directory emits no `employee_reporting_line.changed` | E2 | A | OPEN |
| OM-009 | The Audit log does not record address, state, city, PIN, reporting method, bank text or the level | E1, E2 | A | OPEN |
| OM-010 | `transfer()` bypasses `EmployeeChanges`, so a transfer is absent from History | E2 | A | OPEN |
| OM-011 | Every Organisation Profile save wipes sister-company logos and gives the rows new ids | E2, re-read by me | C | OPEN |
| OM-012 | Registered address is split by position, so a blank line shifts City, State, Postal code, Country by one (screenshot: City "Adajan Patiya", State "Surat", Postal code "Gujarat") | E2, source read | C | OPEN |
| OM-013 | Certificates tab reads only `lms_certificates`, drops NULL-tenant rows, silently shows the viewer's own certificates for a non-HR viewer, never reads competency credentials; the download puts the token in the URL | E1 12, E2 7 | A, B | OPEN |
| OM-014 | Documents: the typed title is ignored; the list shows index copies of certificates; the legacy upload still writes the frozen `staff_document` table (not changed here; reported) | E2 6 | A | OPEN |
| OM-015 | Level picker never re-synced with the saved level; the stored value is a row id, the screen thinks in levels; `canEdit` is hard-coded true | E1 9 | A, D | OPEN |
| OM-016 | Skills tab: a Yes/No control and a green tick that save nothing; the K/A/B/A boxes are the obsolete structure | E1 7 | D | OPEN |
| OM-017 | Job Role Tasks shows no Responsibility; the role's `responsibilities` text is sent by the server and read by no front-end file | E1 8, re-read by me | D | OPEN |
| OM-018 | Three tabs have no scroll box inside an `overflow-hidden` body, so they clip (Attendance, Capability Progress, Certificates) | E1 2.4 | B, D | OPEN |
| OM-019 | The header and the Attendance sub-section can show different shift hours | E1 4.5 | B | OPEN |
| OM-020 | The legacy edit takes the tenant from the request in API mode (read from code, not run) | E2 | A | OPEN |
| OM-021 | `AJAXController::getSupervisor` answers on the `web` group with the tenant from the query string (outside the 14 points; reported, not changed) | E2 | none | OPEN |
| OM-022 | Gender: a person with none recorded is shown as Male and saved as Male; "Other" cannot be chosen though the server accepts it | E1 4.1 | B | OPEN |
| OM-023 | Competency: the narrative card sits below the fold; the colour chips have no legend | E1 10 | D | OPEN |
| OM-024 | Two Attendance implementations (sub-section and tab) | E1 5 | B | OPEN |
| OM-025 | The typed client put the token and the organisation number in the address of every call (found by Track B in my file) | B report | integrator | FIXED 23 Dec: `baseParams` now sends nothing; ESLint clean, 62 drawer tests still pass |
| OM-026 | The manager list has no department, so the picker shows name and number only | B report | A | ACCEPTED: `referenceData.managers` is already active people only (`EmployeeDirectoryController` `:438-443`); the department shows in the reporting line below the picker |
| OM-027 | Links inside the drawer ("Open in Library" and Track D's links) leave the page without the unsaved-changes question; only closing the drawer is guarded | B report | B | OPEN, accepted limitation (a click guard in the shell would cover every tab) |
| OM-028 | The shared `DatePicker` prints "December 23rd, 2026" and `ScheduleSummary` prints "Since 2026-12-23": two other date styles beside "23 Dec 2026" | B report | shared | OPEN, left: `components/ui/*` is not edited |
| OM-029 | The Attendance tab asks the month endpoint once first to be able to say the 403 and 404 sentences (one extra request per open) | B report | B | OPEN, accepted |
| OM-030 | `useCustomFields` has no "mark saved"; the draft switches it off and on after a save | B report | B | OPEN, works and is tested |
| OM-031 | `DirectoryEmployeeDetail` has no `country_code` type; read through a local type | B report | B | OPEN, cosmetic |
| OM-032 | The old job role and competency tab files are still in the folder, no longer imported | B report | D | with Track D (it deletes them once its replacements pass) |
| OM-033 | Pinned test `organization-information-custom-fields.test.tsx` failed ("Save Draft is drawn") after Track C's edit-panel change | B report | C | C told 23 Dec; the test file is already modified in the working tree: re-run at integration |

## Files changed by this build (the declared list; grows)

Docs created in `docs/organization-management/` (this folder). Code created by the integrator: `app/Providers/EmployeeRecordServiceProvider.php`, `app/Providers/OrgProfileServiceProvider.php`, `bootstrap/providers.php` (two lines), g2gv0 `services/organization/employee-record.ts`, stubs `edit-employee/job-role-tab.tsx` and `edit-employee/skills-competencies-tab.tsx`. Track lists: `CONTRACT.md` section 1.

## Agents

| Name | Task | State |
|---|---|---|
| a65404b83b621186f | Design skills install and check | finished, verified |
| a151d35f1ad8d2315 | E2 back-end crosswalk | finished, 3 claims re-checked by me |
| aa44c8b98d76b0a08 | E1 drawer and front-end inventory | finished: sections 0 to 19 (Organisation Profile, sidebar rendering, label review and pinned tests included) |
| aab6bcd17e8d77b32 | Track A: employee record back end (`briefs/TRACK-A.md`) | finished (24 Dec 2026; report in `_evidence/reports/`) |
| a724765d712d16266 | Track B: drawer shell and people sections (`briefs/TRACK-B.md`) | **finished** 23 Dec; report `_evidence/reports/TRACK-B-REPORT.md`; I re-ran ESLint, tsc and its tests (see log) |
| acae5d420edd122cc | Track C: Organisation Profile, sister companies, sidebar (`briefs/TRACK-C.md`) | finished (24 Dec 2026; report in `_evidence/reports/`) |
| a7c60a8017116d1c8 | Track D: Job role, Level of responsibility, Skills and competencies (`briefs/TRACK-D.md`) | finished (24 Dec 2026; report in `_evidence/reports/`) |

## Baselines and tools on this PC (23 Dec 2026)

| What | Value |
|---|---|
| g2gv0 `npx tsc --noEmit` | 14 errors, all outside the Organisation files (`_evidence/baseline-tsc-2026-12-23.txt`). Still 14 after the typed client and the two stubs. The build must add none. |
| g2gv0 `node scripts/dead-controls.mjs` | 2 dead controls in 2 unrelated Competency files (`cm-assessment-workspace.tsx:622`, `cm-candidate-assessments.tsx:512`), 139 files scanned. The build must add none. |
| `scripts/check-api-contract.mjs` | Checks only three Signals/Portfolio service files and expects the backend in `../g2gb` (or `G2G_BACKEND_DIR`). It does not cover the employee drawer. This build writes its own checker (`_evidence/check_om_contract.mjs`). |
| Backend route table before any change | 3,151 routes (`php artisan route:list --json` works with throwaway environment variables on the command line only). Saved in the scratch folder; the final route diff is computed against it. |
| Local database | MariaDB 10.11.19 on 127.0.0.1:3399, database `hp_erp_om`, **empty**, started by this session as background task `b08o5wbyk` (stop it at the end). Strict mode like dev. Nothing from dev or live is in it. |
| Browser | Playwright (`playwright-core` 1.66) with the installed Chrome, in `…\scratchpad\browser-tools`; run with `NODE_PATH=…\browser-tools\node_modules node x.cjs`. `axe-core` 4.14 beside it. |
| `.env` | absent in both repos (gitignored). |
| Dial codes | `_evidence/dial-codes.json` (243 countries) built from `libphonenumber-js` 1.13.19; provenance beside it. |
| Integrator checks (written 23 Dec, run after the tracks report) | `_evidence/verify_backend.sh` (php -l, Pint on new files, targeted PHPUnit, `MariaDb101SafetyTest`, route diff), `_evidence/verify_frontend.sh` (tsc against the baseline, ESLint, the pinned node tests, dead controls, contract check, banned words), `_evidence/check_om_contract.mjs`, `_evidence/route_diff.py` with `_evidence/expected-new-routes.txt` (the 16 routes the build may add). Outputs go to `_evidence/integrator/`. |
| Rendering plan | No `.next` folder and no dev server exist yet. Session is `localStorage.userData` plus a `gtg-session` cookie (`proxy.ts`); with `NEXT_PUBLIC_API_URL` unset the API base is `/api` on the same origin; the sidebar is `GET /user/ajax_sidebar_menu_g2g`. Plan: `next dev` on a spare port after the tracks finish, Playwright `page.route` answers every `/api/*` and `/user/*` call from a mock table and logs the calls it does not know. |

## Log (newest first)

- **24 Dec 2026, owner: "dev per pn chalavi de". All five migrations applied on dev (202.47.117.220, MariaDB 10.11.9)**, one file at a time with `--path` (pretend first): `100000`, `100100`, `100200`, `100300` (read-back `_evidence/dev-apply-2026-12-24.txt`: tables and columns exist, row counts unchanged 580 / 25) and the sidebar `110000` (dry run first: 11 rows, nobody loses or newly sees an entry; run: moved 11 rows, 344 role and organisation pairs checked; VERIFY PASS; a second plan changes 0 rows; evidence in `_evidence/sidebar/dev/`). The first sidebar attempt on dev refused to run and changed nothing, because the db3 before-image was still in `storage/app/organisation-sidebar/`: I renamed it (`...before-image.db3-20261224.json`, local only; a copy is in `_evidence/sidebar/live/`) and ran again. Undo on dev: `php artisan migrate:rollback --path=<file>`; the sidebar one restores `storage/app/organisation-sidebar/organisation-sidebar-before-image.json`. Both hosts now have all five migrations.
- **24 Dec 2026, front end live; sidebar migration applied on db3.** Owner: "frontend is live now, complete your pending work". `2027_01_27_110000_reorder_organisation_sidebar_rows` run on db3 with `--database=db3 --force --path`: moved 11 Organization rows, checked 270 role and organisation pairs, no entry lost. The read-only dry run on db3 first (`_evidence/sidebar/live/db3-dry-2026-12-24.txt`) said nobody loses and nobody newly sees an entry, so `ORG_SIDEBAR_ACCEPT_REVEALS` was not needed. Verify against the saved before-image: VERIFY PASS (touched rows as planned, status/address/name unchanged, every other row and every right identical); a second plan says 0 rows change. Evidence and the before-image (menu rows only, no credentials) in `_evidence/sidebar/live/`. Undo: `php artisan migrate:rollback --database=db3 --path=<file>` (restores the before-image). People may need to sign in again to see the new order (the sidebar is cached in the browser session). All five migrations are now applied on db3; dev (202.47.117.220) has none of them.
- **24 Dec 2026, owner said "run migration on the db3".** On db3 (live, MariaDB 10.1.48) I applied four migrations one file at a time with `--database=db3 --path`: `2027_01_27_100000`, `100100`, `100200`, `100300` (pretend first; scratch probe tables `zz_probe_*` rehearsed the DDL on 10.1.48 and were dropped; read-back in `_evidence/db3-apply-2026-12-24.txt`: tables exist, `tbluser.country_code` char(2) all NULL, `org_details` has the 6 new columns, row counts unchanged 591 / 25, a repeat pretend does nothing). **Held back on purpose: `2027_01_27_110000_reorder_organisation_sidebar_rows`**: it must run only after the front end (with the emptied-folder fold) is deployed, and needs `ORG_SIDEBAR_ACCEPT_REVEALS=1` after the owner reads its dry run. Dev (202.47.117.220) was not touched. Undo per file: `php artisan migrate:rollback --database=db3 --path=<file>`.
- **24 Dec 2026, all four tracks finished.** A (back end, 13 routes, 3 migrations, shared patches), B (drawer shell and 6 tabs), C (organisation profile, sister companies, sidebar migration), D (job role, level, skills, competencies tabs) delivered reports in `_evidence/reports/`. Integrator fixed OM-034 (folded emptied sidebar folders in `hooks/use-sidebar-navigation.ts` via `lib/navigation-emptied-folders.ts`, 3 tests) and added `Api\\EmployeeRecord => hrms` to `config/audit.php` (Audit tests: 296 pass). Re-ran every check (see the table). Next: commit, merge Milan's new commits (hp_erp: 21 new on `origin/Milan-2`; g2gv0: 8 on `origin/milan1`), push, PR notes. No migration or menu row has been applied anywhere.

| When | Done | Next |
|---|---|---|
| 23 Dec 2026 19:28 | **Track B finished.** I re-ran its checks: ESLint on its code exit 0; 191 node tests pass (its 13 files plus the pinned scaffolds); whole-project `tsc` has the same 14 errors as the baseline by file and code (that run also included C's and D's work in progress). I read the shell, the profile model and draft hook, the address and reporting parts, the emergency-contact rules and the certificates tab line by line: they match CONTRACT 3, 4.2, 4.4, 4.5 and 7. Found and fixed OM-025 (my typed client). Confirmed by reading that `RequireApiToken` and `ResolvesApiIdentity` accept `Authorization: Bearer`, so the bearer-only downloads and calls work. Track D launched; C was told about the failing pinned test. **Percent done, as I told the owner twice: about 35 percent at 18:40; 0 of 14 points DONE.** | A and C report soon; review each diff; then D. |
| 23 Dec 2026 18:25 | Committed `ff4d871a` on `Milan-2` (briefs, finished E1, contract, ledger; local only). `Track D` brief written. Defaults D12 (one headline source in the merged competency section) and D13 added. Wrote `_evidence/check_om_contract.mjs` (every front-end `apiClient` call must match a route in `route:list --json`; on the pre-build route table it flags exactly the 16 new routes as missing and matches the 15 existing ones). **Trial merges done early in scratch worktrees (removed afterwards): `origin/main` into `Milan-2` (10 new commits, Darshna's AI work and Milan's PRs #678/#679) is clean; `origin/main` into `milan1` (1 new commit, Milan's PR #474) is clean.** Two memory notes saved. Tracks A, B and C running; their working trees are still untouched (they are reading). | Wait for A, B, C; launch D when one reports; then re-read every diff. |
| 23 Dec 2026 18:10 | The owner asked how much is done: answered about 30 percent of the whole job by my own estimate, 0 of 14 points finished (a point is DONE only with its proof). E1 finished; its Organisation Profile findings (adding a sister erases the others' GSTIN, PAN, phone, e-mail, website and logo; "+91 +91" cause; exact Structure Preview ranges) folded into `CONTRACT.md` and `briefs/TRACK-A|B|C.md`. Track C launched. | Write `briefs/TRACK-D.md`, commit the briefs, the progress file and the finished E1 (fetch first), launch D when A, B or C reports. |
| 23 Dec 2026 18:05 | Evidence finished except E1's last sections. Wrote `02-CROSSWALK.md`, `DESIGN-LEDGER.md`, `CONTRACT.md`; the typed client `services/organization/employee-record.ts` and two stub tabs (type-check still at the 14-error baseline); two stub providers and two lines in `bootstrap/providers.php`. g2gv0 `milan1` merged with Milan's new commit. | Commit the docs and these files (merge `origin/Milan-2` first), launch Tracks A, B, C with the briefs, then D when a slot frees. |
| 23 Dec 2026 17:20 | Phase 0 finished except the design-skills install (agent running). 12 screenshots read; `01-NOTE-TO-POINT-MATRIX.md` written. First local commit `7b6b5b66` on `Milan-2` (docs only, not pushed). Baselines taken. Three agents running: design skills, drawer inventory (E1), back-end crosswalk (E2). First message with the dev-login question sent. | Read E1 and E2, write the evidence and the crosswalk, then the contract. |
| 23 Dec 2026 | Phase 0 started. Paste, approved prompt and approved plan saved in this folder. `Milan-2` fast-forwarded to `255c63a9`. `milan1` created in g2gv0 and merged with `origin/main` cleanly. | Design skills, screenshots, first message, Phase 1. |
