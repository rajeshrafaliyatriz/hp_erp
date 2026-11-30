# Multi-institute hierarchy (Institute → branches) — progress log

Read this first in any new session. Approved plan: `C:\Users\MILAN\.claude\plans\pasted-content-id-6dc6-i-want-witty-nest.md` (decisions copied below so this file stands alone).
Branch: `Milan-2` (hp_erp), `milan1` (g2gv0). No new branches. Owner merges and deploys (backend first). **Never send mail/SMS.** db3 = the `live` connection = production 128.199.17.97 (MariaDB 10.1.48, non-strict, no JSON). **db3 was changed on 2026-11-30 on the owner's explicit go (see "db3 rollout" below). Committed and pushed on the owner's request the same day; PRs hp_erp + g2gv0 open for the owner to merge (backend first).**

Tags: **verified** (measured/run) · **read** (source) · **inferred**.

## Decisions (approved 2026-11-30)
- Parent = a real tenant (`school_setup` row); branches carry `school_setup.parent_sub_institute_id` (nullable, no FK, depth 2 enforced in `GroupAccess::attach`). `tblclient` is NOT reused.
- Authority = explicit `group_admins` grant (like `platform_owners`), valid only while the holder LIVES in the parent it names.
- Switch = token exchange to a per-(group admin, branch) **delegate user**: `tbluser` in the branch, branch's administrator profile (resolved through `RoleKey`), `status=0`, `group_home_user_id` marker, `@delegates.invalid` email, random password. Tokens named `group-delegate`, 8 h, never slid, deleted on revoke.
- Group admin has FULL administrator rights inside a branch (owner's answer). Group overview = composition of existing per-branch services (owner wants HR headcount+attendance, leave+payroll, LMS, CRM, plus org mgmt / tasks / capability / talent as later tiles).
- Demo: test group with credentials on dev, then db3 only after dev proof + the owner's "go" with the exact write list. Passwords printed once, never stored.

## Status

| Phase | State |
|---|---|
| 0 — experiment + read-only db3 probe | **DONE**, gate passed (`_evidence/phase0-2026-11-30/`) |
| 1 backend — migrations, LoginContextBuilder, authority, delegates, endpoints, gates, hooks, commands | **DONE on dev, 47 new tests (23 switch + 9 gates + 5 login golden + 10 phase-0), mutation-checked, real-DB e2e passed** |
| 1 frontend (g2gv0) — service, switcher, banner, session apply | **DONE on dev.** I re-ran tsc / eslint / the agent's tests myself (64 pass, eslint 0, tsc = the same 2 pre-existing errors in `lib/intelligence-center/*.test.tsx` that import a file missing from the repo) and read the session-apply code against the backend |
| 2 — group overview | **DONE** backend (`GET /api/group/overview`, 8 tests, 5 mutations caught, real-DB oracle passed) and page `/group` in g2gv0 (64 frontend tests); seen working in real Chrome |
| 3 — extra tiles | organization / competency (capability) / talent / LMS / leave / tasks figures **DONE** via `HrDashboardService::moduleSummary()` (zero changes to existing queries). **NOT possible without new work: payroll** (the service itself says the schema has no payroll run entity) **and CRM pipeline** (CRM controllers read the tenant inside the controller; needs a controller->service extraction first) |
| 4 — demo on dev | **DONE** (ids in `_evidence/demo-seed/dev-2026-11-30.json`; e2e in `e2e-dev-2026-11-30.txt`) |
| G8 real Chrome | **24/24 PASS** (run 4 of 4; runs 1-3 failed for TEST-SCRIPT reasons, kept in `_evidence/g8-browser-2026-11-30/run*/` with a README each) |
| 4 — demo on db3 (production) | **DONE 2026-11-30** (owner's go: "push it and go for the db3 also"). Tenants 17-20 on live. **Inert until the backend is deployed to hp.triz.co.in and then the frontend on Vercel** |

## What exists (hp_erp)
- Migrations `2026_12_31_090000…090400` (school_setup.parent_sub_institute_id, tbluser.group_home_user_id, group_admins, group_delegates, group_switch_audit). Dev: applied, `down()` tested, `SHOW CREATE TABLE` saved. db3: NOT applied.
- `app/Services/Auth/LoginContextBuilder.php` + `LoginContext.php`: the org/year/profile half of sign-in, moved out of `authController::index` unchanged. Pinned by `tests/Feature/LoginResponseCharacterizationTest.php` + `tests/Feature/Golden/login/*.json` (recorded BEFORE the move; 5/5 still green).
- `app/Services/Group/{GroupAccess,GroupActor,GroupDelegates}.php`, `app/Http/Middleware/RequireGroupAdmin.php` (alias `group.admin`), `app/Http/Controllers/Api/Group/GroupController.php`.
- Routes: `GET /api/group/me`, `/api/group/institutes`, `/api/group/visits`; web `POST /group/switch`, `/group/return` (web because they replace the server session; CSRF passes with a live token + `type=API`).
- Marker exemptions: `PersonalAccessTokenResolver` (status check), `IntelligenceIdentity`, `RequireTwoFactorEnrolment` (asks about the HOME user), `TouchTokenActivity` (no sliding). Directory: `EmployeeDirectoryController` list + `findForTenant` hide delegates (guarded by `GroupDelegates::markerColumnExists()` so a deploy before the migration cannot 500).
- Revocation hooks: authController::logout, AccountController changePassword/endSessions/logout, EmployeeDirectoryController::setStatus; `group:reap` hourly in routes/console.php.
- Commands: `group:admin list|grant|revoke`, `group:link list|link|unlink`, `group:reap`, `group:demo-seed [--apply|--remove --apply] [--confirm-live]`. `TenantProvisioner` + `POST /api/platform/organizations` accept `parent_sub_institute_id`.
- Tests: `tests/Feature/GroupSwitchTest.php` (23), `GroupDelegateGatesTest.php` (9), `LoginResponseCharacterizationTest.php` (5), `tests/Security/GroupDelegateCurrentBehaviourTest.php` (10), world in `tests/Support/BuildsGroupWorld.php`. Mutation scripts caught every deliberate break (M1-M5 switch, M1-M4 gates).

## Verified end to end (dev, real routes, real database, 2026-11-30)
Group admin sign-in → `/group/me` → `/group/institutes` (3 branches, all `term_open`) → enter Branch 1 (home token dead, delegate token scoped to Branch 1, role administrator) → real directory lists 7 people and NOT the delegate → GET/PATCH status/invite on the delegate = 404 (also for the branch's own admin) → branch admin gets 404 on group endpoints → hop to Branch 2 kills the Branch 1 token → return restores the parent and kills the Branch 2 token. `_evidence/demo-seed/e2e-dev-2026-11-30.txt`.

## Findings that are NOT caused by this work (reported, not fixed — outside the approved scope)
1. **`PersonalAccessTokenResolver::findToken` returns on its happy path (line 94) BEFORE its own status check (line 128)**, so a token owned by a `status=0` / suspended account is accepted today. `tests/Feature/UserOrganizationTest::test_a_disabled_or_deleted_account_cannot_use_a_protected_api_with_a_token_it_still_holds` FAILS on the untouched baseline for exactly this reason (verified by stashing my controller change). Fixing it is a behaviour change for existing suspended users; the delegate exemption is already in place so the fix will not break delegates.
2. **A sign-in refused with "Academic Term Date Expired" still leaves `user_id` in the web session** (golden files `non_admin_expired.json`, `admin_expired.json`); `authMiddleware::hasSession()` passes on that key alone. Same family as the 2FA-before-session comment in authController.
3. `sessionData.syear` / `year_title` come from `tbluser->yearData`, an Eloquent `belongsTo` on `sub_institute_id` that resolves to the LAST `academic_year` row of the tenant, not the row whose dates contain today.
4. Administrators (`is_admin` 1/2) always get EMPTY `academicTerms` / `academicYears` in the login response; `is_admin == 2` branches use hard-coded ids and no such user exists on dev or live (measured).
5. ~26 legacy controllers still trust a client-sent `sub_institute_id` (FIX-PLAN-v2). A delegate adds no new hole there, but the group boundary cannot be promised on those routes.

## Phase 2 notes
- `app/Services/Group/GroupOverviewService.php`: adapters `workforce`, `learning`, `modules`; metric kinds `count` (sum), `ratio` (sum/sum, never an average of percentages), `percent` (not summable, total null). A failing institute degrades its own cells to "could not be measured". Each institute is asked with ITS id and ITS own syear (`GroupAccess::currentSyear`). Aggregates only, never rows of people.
- Dev oracle (real services, real DB, group admin over HTTP): group totals equal the sum of direct per-institute calls for employees 22, overdue 9, blocked 3, attendance 14/21 = 66.7 %, course completion 5/9 = 55.6 % (an average of percentages would be 61.1), plus 14 module figures. Only 5 of the 14 module totals are non-zero on the demo data; the rest compare 0 with 0 (the unit test with distinct fake numbers covers their arithmetic).
- `group:demo-seed --activity` (off by default) seeds attendance for today, tasks (overdue / on hold / done), a catalogue course and enrolments per branch, atomically; applied on dev only.

## G8: real Chrome, real login form, real backend + database (dev) — 24/24
`_evidence/g8-browser-2026-11-30/` (7 screenshots, `g8-log.txt`, `g8-results.json`). Frontend on **localhost:3001** because 3000 belongs to the user's other project (`restaurant_management`) — not touched. Covered: sign-in as the group admin through the form; switcher visible only to a group admin; dropdown lists the parent + exactly the 3 branches; `/group` shows totals + every institute + em dash for the unsummable compliance total; phone width 390 px has no page-level sideways scroll; enter Branch 1 (tenant 19, administrator, new token, banner); hop to Branch 2 (tenant 20); return (tenant 18, banner gone); **94 browser requests ordered and checked: after each of the 3 switch/return POSTs not one request carries a token used before it, and every request that names a tenant names the current one**; all three earlier tokens answer 401 on the server. Visual check: Branch 1's OWN dashboard reads 7 employees / 71.4 % attendance, identical to Branch 1's row in the group overview.
- Runs 1-3 failed, each for a reason in the SCRIPT, found by reading the evidence not by retrying: (1) phase boundary drawn at the dropdown click instead of the switch POST; (2) `waitForURL` cannot see a hard reload of the same URL; (3) filled the email before React hydrated, which wiped the controlled input. Not product bugs.

## Full regression (default Unit+Feature suites, 6,134 tests, 2026-11-30)
67 tests fail (65 failures + 2 errors), **all in Signals / Product / ICP / Outreach / Sales Kit and the one UserOrganizationTest baseline failure**. Proven NOT mine: the same 39 test files run with my tracked changes stashed give the identical 614 tests / 65 failures / 2 errors, and the set difference is empty in both directions (`_evidence/phase1-backend-2026-11-30/failing-*.txt`). The `tests/Security` suite (1,150) is fully green. A final full re-run after the last edits is in `_evidence/final-regression-2026-11-30/`.

## A leak the browser run found that no test had
Branch 1's "What to do next" card said "None of your **8** people have a manager" (7 people). `NextStepsService` counted `tbluser` rows with no status/deleted filter, so the delegate counted. Worse case: a BRAND-NEW branch has 1 real person; the delegate made it 2, marking "Add your people" done. Fixed (4 count queries via one guarded helper `NextStepsService::people()`), `tests/Feature/GroupDelegateNextStepsTest.php` (4 tests; 3 fail without the fix), and re-checked over HTTP: delegate and the branch's own admin now get the identical 4 steps and "None of your 7 people". **Not fixed and not known:** the critic estimated ~295 `tbluser` readers across the app have no status predicate; I audited only the dashboard + onboarding services behind the screens the demo shows. Any other people-COUNTING reader without a status filter will count a delegate. Look for them when a number is off by one inside a branch a group admin has visited.

## Cosmetic, not fixed
In the header of a delegate session the name reads "Group Admin (Demo) (Group)" (the `(Group)` suffix is appended to the home user's last name so the branch's audit/author fields say who it is) and wraps over two lines with the role label slightly overlapping at 1366 px. Shorten the suffix or truncate in the user menu if it bothers anyone.

## Next actions
1. (done) frontend review, G8, Phase 2.
2. Owner decisions: commit/push (nothing is committed; hp_erp on `Milan-2`, g2gv0 on `milan1`; `docs/client-presentation/19-g2g-sales-kit-placement.md` in g2gv0 is someone else's uncommitted change, do not include it); and the db3 go.
3. Ask for the db3 go with the exact write list (below), then: schema diff, `migrations` table check, `zz_probe_` rehearsal, one migration file at a time with `--path`, `group:demo-seed --database=live --confirm-live --apply`, DB-CHANGELOG rows. The owner deploys backend first, then frontend; run the db3 migrations BEFORE the backend deploy.

## db3 rollout (production 128.199.17.97, MariaDB 10.1.48) — DONE 2026-11-30, evidence `_evidence/db3-rollout-2026-11-30/`
Followed `Docs/agentic-crm/DB-RULES.md` in order: (1) read-only preflight: schema diff dev vs live of the two altered tables (the ONLY difference was my two new columns), `migrations` table (none of the five recorded; newest 2026_12_30_100000), collisions (0), before-image of every table the seeder writes, local backup of `school_setup` (outside the repo), menu-id check (all 13 default-grant ids active on both hosts and **mean the same thing** on both); (2) rehearsal on `zz_probe_*` scratch tables with the EXACT DDL captured by `migrate --pretend` (26 checks passed, all scratch tables dropped, no production table touched); (3) five migrations one file at a time with `--database=live --path` (662 -> 667 recorded; every other table's row count and max id unchanged); (4) `group:demo-seed --database=live --confirm-live --apply --activity`: tenants **17** (group parent), **18, 19, 20** (branches), admin users 585/586/593/600; (5) 25 read-only verification checks passed (row deltas = the announced list; the 14 pre-existing `school_setup` rows identical to the backup; dev untouched); (6) the NEW CODE's read paths run against live in a READ ONLY session: authority, login context, and the overview (22 people, 14/21 = 66.7 %, 9 overdue, 3 blocked, 12 tasks, identical to dev). DB-CHANGELOG rows 90-95.
- **Passwords** were generated at run time and handed to the owner in chat; they are stored nowhere.
- **Rollback:** each migration's `down()`; the demo with `group:demo-seed --database=live --confirm-live --remove --apply` (soft-delete; leaves the activity rows under tenant ids 17-20, see DB-CHANGELOG row 95).
- **Deploy order (owner):** the db3 migrations are already in, so the backend can go to hp.triz.co.in now (`fetch` + `merge --ff-only`; a push is not a deploy), then the frontend on Vercel (backend first). Until both deploy, the demo rows on db3 are inert and the production site behaves exactly as before. Old code ignores the new columns and tables.
- **Not verified on db3:** a real sign-in through the deployed site (that needs the deploy). Everything up to and including the code paths was exercised read-only.
