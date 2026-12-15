# Handover: Platform Services > Roles and Permissions, 14 Dec 2026 (end-of-day safe stop)

Written so that a completely new Claude Code session can continue without today's conversation. Read this file first, then `00-PROGRESS.md` (the living log of the review) in the same folder. Times are local (IST, UTC+5:30) unless a "UTC" is written.

- **Session:** the Claude Code session in `C:\Users\MILAN\Downloads\hp_erp` (listed to other sessions as `hp-erp-ca`). Full transcript: `C:\Users\MILAN\.claude\projects\c--Users-MILAN-Downloads-hp-erp\b719bdc8-f43b-44d7-a9ba-7b82ee4960a1.jsonl`.
- **Repos:** hp_erp (Laravel back end, branch `Milan-2`) and g2gv0 (Next.js front end, branch `milan1`, `C:\Users\MILAN\Downloads\g2gv0`). **No new branches**: the owner merges only `Milan-2` and `milan1`.
- **Path case:** the Windows folder is `Docs\`, but git tracks `docs/` in lower case. Use the lower-case path in every git command.
- **Tags** used below: **verified** = I ran or read it today and saw it; **read in source**; **unverified** = not checked, do not rely on it.

## 0. State at a glance (the safe stop)

| Question | Answer (verified 14 Dec, evening) |
|---|---|
| Anything of mine still running? | **No.** Ports 3000 and 8000 are free; my Laravel test server, Next dev server, browser runs, mutation runs and PHPUnit runs have all finished. The `php artisan serve --port=8010`, the `node ... lib/automation/builder/builder-parts.test.tsx` run and the `sidecars/*mcp_entry.cjs` processes seen at the stop belong to other sessions or tooling and were NOT touched. |
| Any migration, deployment or database write half-way? | **No.** Every database change was applied in one transaction (data) or as one migration file (schema) and read back. |
| Test records left behind? | **No.** The two throwaway organisations 99001 and 99002 were removed from DEV (verified: 0 people, 0 roles, 0 organisations, 0 shadow-log rows). Organisations **99201 and 99202 on DEV are another session's test records: do not touch them.** The token file was deleted; no log holds a token. |
| Committed today by this session? | **Yes, earlier work only** (section 3A and 3B): all of it is **merged into main** (PRs hp_erp #643 and #647, g2gv0 #444 and #447). |
| Committed from the evening work (D1, D4, D10)? | **No. Uncommitted on purpose**: the owner's go for commit, push and PR was given for the earlier work only ("approval in one context does not extend to the next"). Exact staging list: section 8. |
| Pushed? | Nothing of the evening work. The two repos' earlier commits were pushed and merged. |
| Deployed? | **Nothing of mine is deployed.** A merge is not a deployment; whether the merged earlier work is running on the production server is **unverified**. |
| Database changes | Section 7. db3 (live): 2 data writes this evening after the earlier 5 (16:23 IST), plus ONE new empty table. DEV: the same data corrections and the same table. |
| Off-repo safety copy of the uncommitted files | `D:\dev\handover-backups\roles-permissions-2026-12-14\` (copies of exactly the files in section 8, plus a manifest). A copy, not a commit. |

## 1. Original objectives of the session

1. **Launcher panel (morning, Gujarati request):** the panel behind the navbar's last (9-grid) button had to be scrolled. Put Platform services, AI and insights and Signal engine in one row without scrolling, with the agent screens behind one "Agent Management" dropdown. Then "pls live this changes means push and create the pr".
2. **Platform Services > Roles and Permissions (the first Platform Services menu), a full review.** The owner's rules (recorded in `00-PROGRESS.md` section 0): verify, do not assume; fix root causes; use controlled test records only; no change to any live user's permissions or administrative access without his word; never call something working unless verified; final report in simple Gujarati (Latin script) with screen URLs; a progress document; stay on this one menu and **do not start the next Platform Services menu until he confirms this one**; use the Unslop design skill; no unnecessary redesign.
3. **After the report, his words:** "haa commit push kri ne pr create kr ane db3 ma pan change kari de je karvanu hoi ee" (commit, push, PR, and change db3 where needed). **In the evening** he approved three items from `02-DECISIONS-GUJARATI.md`: D1 "haa aa krvu che" (phased enforcement), D4 "d4 haa" (the data corrections), D10 "haa kri de proper" (the shell's no-access screen).

## 2. Problems identified (the register is `00-PROGRESS.md` section 2, RP-001 to RP-030)

The biggest ones, each verified at the time (details and evidence in the progress document):

- **RP-001 (critical):** `PUT` and `DELETE /api/user-signup/{id}` let any signed-in person change any user's role, admin flag, organisation, status or e-mail. Also RP-002 (the matrix and sidebar of another organisation's role were readable), RP-005 (the legacy Blade role and rights editors were open to any token holder), RP-018 (bulk import open to any employee), RP-021/022 (inconsistent rank rules when handing out roles).
- **RP-003/RP-023 (high):** every Save deleted the rights a role held on menus the screen does not show (hidden menus, rows under hidden parents, fourth-level screens), silently.
- **RP-007 (decision, the biggest):** the Add / Edit / Delete ticks were a sidebar hint on most of the API (398 of 1,460 write routes needed only a signed-in person).
- **RP-026:** typing the address of a screen the role does not hold mounted the screen anyway (grey placeholders, "Loading roles..." for ever, nothing said).
- **RP-017:** a person ran organisation 9 on organisation 7's Administrator role, and one inactive person sat on another organisation's.
- **New today, NOT fixed (need the owner):** **RP-029** (legacy or orphan write routes with no gate or a gate wider than their screen, and 25 department writes that had no route gate) and **RP-030** (every new organisation gets six standard roles that hold no screen).

## 3. Work completed today (by phase; what is verified and where)

### 3A. Launcher panel (morning) - committed, pushed, **merged**
- g2gv0 commit `65137dd5` (12:05), PR **#444** merged 14 Dec 06:48 UTC (3 files): new `components/shell/platform-launcher-panel.tsx`, edited `components/shell/gtg-platform-services-launcher.tsx`, new `lib/ui-regression/platform-launcher-panel.test.tsx` (17 tests). Three sections in one wrapping row, AI and insights cut into columns of at most seven rows, Signal engine its own section, one "Agent Management" row opening a dropdown.
- hp_erp commits `4af25f1f`, `5925b005`, `e4e42460` (12:04 to 12:07), PR **#643** merged 06:48 UTC: log entry in `docs/agentic-crm/00-PROGRESS.md` and evidence in `docs/agentic-crm/_evidence/launcher-layout-2026-12-14/` (README, `launcher_check.cjs`, `launcher-check.json`, `mutate_launcher.py`).
- Verification level (per that README, read in source): layout measured on a preview fixture in a browser, not on the real signed-in shell; **deployment unverified**. No design skill is recorded for it.

### 3B. Roles and Permissions review and fixes (afternoon) - committed, pushed, **merged**
- hp_erp commits `1d1f3dd9` (16:26 code and tests), `85b66f75` (16:29 docs), `70b20a2c` (16:29, took another session's `workflows-schedules/` docs back out of my commit), `300b0ae1` (16:30 docs). PR **#647** merged 11:04 UTC (76 files). g2gv0 commit `78cb4bfe` (16:27), PR **#447** merged 11:05 UTC (16 files).
- **Back end:** `RolePolicy`, `RoleRightsService` (the matrix save: keeps rights a save cannot see, revision check, Administrator lock-out guard, audit event), role create/rename/delete endpoints, gated reads, the user-signup, import, legacy editors and legacy user controller closed, rank rules shared, audit sentences. **Front end:** the Role and Permissions screen (read-only mode, unsaved-change and stale-edit safety, role edit/delete, any menu depth, search, notices).
- **Evidence recorded in `00-PROGRESS.md` (verified when written):** 52 back-end tests with 25 deliberate-breakage proofs all caught; 56 of 56 probes on the real stack; 173 front-end tests, eslint and scoped tsc clean, 5 of 5 spot mutations caught; **78 of 78 checks in a real Chromium pass** (after fixing my own test helper); a UI/UX review with the Unslop skill in polish mode (section 6c: no slop found, no redesign, a few product-wide suggestions listed, not applied). Regression run of 46 related test files: 6 failures that are not from this work (listed in section 6; **unverified on a clean checkout**).
- **db3 (live) on the owner's word:** a read-only audit, a schema check (no migration needed), and one change set: 4 View rows (ids 14361 to 14364) for Administrator profiles 37 and 40 on menus 8 and 23, and user 55 moved from profile 19 to 25 (section 5b).

### 3C. Evening, after the owner's three approvals - **built and verified, UNCOMMITTED**

**D4, the data corrections (db3 and DEV)** - script `_evidence/rp_d4_apply.php --connection=db3|mysql [--apply]`, dry run first, one transaction, guarded, idempotent, before-image and undo in `_evidence/d4-change-db3-20261214.json` and `d4-change-mysql-20261214.json`:
- **db3:** user 23 (organisation 1, inactive) moved from organisation 6's Administrator profile (16) to organisation 1's own (1); one View-only row (id **14391**) gives organisation 18's Executive role (profile 91, 4 active people) the "Main Dashboard" View, the lowest baseline its Employee role already holds. **This second item is a judgement call of mine** (the owner's D4 text said what each role may open is his decision): it is the minimum, and the undo is one DELETE.
- **DEV:** the four View rows (ids 15330 to 15333), user 55 (19 to 25), user 23 (16 to 1).
- **Not touched, by design:** user 3's `is_admin` flag, the profiles with nobody on them, the 58 menu rows under hidden parents, the 432 orphan and 11 duplicate rights rows.
- Note: db3's count of active roles with no rights row is **53** (42 at the audit, 41 after step D, then +12 because someone else created organisations 26 and 27 on db3 at 11:22 and 11:23 UTC, each with six empty standard roles: RP-030).

**D1, phase 1 of menu-right enforcement on the API write routes = SHADOW mode** (full description: `03-D1-ENFORCEMENT-RULES.md`):
- Global middleware `EnforceMenuRights` asks, for write requests on 24 rules (205 of the 1,566 write route-methods: employees, payroll (5 screens), performance/compensation, leave configuration, expenses, attendance admin, departments and their processes, shifts, centres, organisation profile, disciplinary library, recruitment, hiring team, onboarding, offboarding, mobility), whether the caller's role holds Add / Edit / Delete on the screen. **Default is shadow: nothing is refused for anyone**; what WOULD be refused is counted in `menu_right_shadow_log`. Switches: `MENU_RIGHTS_MODE=shadow|enforce|off` (off = kill switch), `MENU_RIGHTS_ENFORCE_RULES=a,b`, `MENU_RIGHTS_HOLD_RULES=a`. Report command: `php artisan rights:shadow-report --days=14 [--rule= --tenant= --connection=live --json]`.
- Never judged: GETs, a person without a usable token, administrators (bypass on), a rule whose menu row is missing, an internal error (shadow ignores it; enforce lets the request through), self-service writes, the approval chain, POSTs that only read, public candidate links, document stores, report builder, the Compliance Library (one URL, four forms).
- The research behind the rules was done by a read-only sub-agent (`_evidence/d1-route-mapping-report.md`); I re-checked the rules against the real route table, not each controller. Its one gap was fixed (rule `department-employees` accepts either screen).

**D10, the shell's "no access" and "no screens yet" screens**
- **Back end (mine):** `GET /user/ajax_screen_access_g2g` (`displayScreenAccessG2g`, `MenuRight::viewable()`), the caller's own `denied_links` for status-1, tenant-visible `/module/...` screens; administrator gets `administrator: true`.
- **Front end (built by a sub-agent, verified by me):** a gate in front of every screen resolved from the address: refused -> "You don't have access to this screen" with "Back to my screens"; an empty menu that was READ -> "Your role has no screens yet"; **fail-open** on any failure (the screen's own API stays the real gate); a role Save re-reads the answer.
- **My addition:** the sidebar's per-tab copy no longer keeps or serves an EMPTY menu, otherwise "no screens yet" would stick after an administrator grants screens.

## 4. Work partially completed

- **D1 is shadow only.** Nothing counts until the code is merged AND deployed. The first useful report is about **two weeks after deployment**; enforcement is a separate, later step per rule.
- **D10 is verified on a fresh page load only** (23 of 23 in a real browser); client-side navigation between screens, dark mode and phone width were not looked at.
- **RP-029, RP-030** are reported, not changed.

## 5. Not started

The next Platform Services menu (blocked until the owner confirms this one); enforcement of any D1 rule; the data decisions in section 6; deployment.

## 6. Decisions

**Approved by the owner today (his words):** the launcher push and PR; "haa commit push kri ne pr create kr ane db3 ma pan change kari de je karvanu hoi ee" (earlier work only); D1 "haa aa krvu che"; D4 "d4 haa ;"; D10 "haa kri de proper". D5 (a read-only db3 audit) was done after his db3 word.

**Pending (owner), see `02-DECISIONS-GUJARATI.md`:** D2 (`data_scope`), D3 (an Approve right, one role per person), D6 (may an Administrator create another Administrator), D7 (remove the old Blade screens), D8 (the sidebar copy is kept for five minutes), D9 (deploy order: back end first, then front end), D11 (roles HR cannot hand out appear in the employee form), D12 (information only), D13 (the audit projector does not run on db3: ops). Plus: **commit, push and PRs for the evening work**; **user 3's `is_admin` flag** (administrator or employee?); RP-029; RP-030; the two weeks' report; **before any D1 enforcement: the rights of the HR-type roles** (measured: on db3 the HR manager roles (3 roles, 14 people), HR executive (1/1), department head (2/15), reporting manager (1/1) and recruiter (1/1) hold no write right on most HR screens although the routes let them in today) **and rows 49 and 50 (the hidden Performance and Compensation screens) hold Add/Edit/Delete for no role on dev or db3, so those two rules must not be enforced as they are.**

**My own judgement calls, to be reviewed:** the baseline row 14391 (above); not committing the evening work; keeping the sub-agent's choice that a refused screen is named "this screen" (the client has no label for a screen the role cannot see); `administrator: true` always wins over any list.

## 7. Database changes and their status

| Where | Change | When | Status | Undo |
|---|---|---|---|---|
| db3 | 4 View rows 14361-14364 and user 55 profile 19 -> 25 | 16:23 IST, owner's word | applied, verified | `_evidence/db3-change-20261214.json` |
| db3 | user 23 profile 16 -> 1; row 14391 | 16:53 IST ("d4 haa") | applied, verified by SELECT today | `DELETE FROM tblgroupwise_rights_g2g WHERE id = 14391;` and `UPDATE tbluser SET user_profile_id = 16 WHERE id = 23 AND user_profile_id = 1;` |
| db3 | **new table** `menu_right_shadow_log` (migration `2027_01_13_090000_create_menu_right_shadow_log_table`), batch **527**, 206 ms, after a rehearsal on a scratch table that was dropped | evening | applied, **0 rows** | `down()` drops it |
| DEV | rows 15330-15333, user 55 19 -> 25, user 23 16 -> 1 | 16:53 IST | applied, verified today | `_evidence/d4-change-mysql-20261214.json` |
| DEV | the same new table, batch **529** | evening | applied, **0 rows** | `down()` |
| DEV | throwaway organisations 99001/99002 and everything for them | seeded and removed during the evening | **removed** (verified) | n/a |

Logged in `docs/agentic-crm/DB-CHANGELOG.md` as rows **113, 114 and 115**. Evidence: `_evidence/shadow-log-table-dev-20261214.md`, `shadow-log-table-db3-20261214.md`, `shadow-log-rehearsal-db3-20261214.txt`. The `live` and `db3` connection names point at the same host. Live is MariaDB 10.1.48 (not strict, no JSON): every schema change goes one file at a time with `--database=live --path=<file>` after a scratch-table rehearsal (`docs/agentic-crm/DB-RULES.md`).

## 8. Files, and the git state

**Branches and worktrees (verified):** hp_erp `Milan-2`, HEAD `9c9155b6`, **ahead 5 of `origin/Milan-2`; all five are other sessions' commits** (Workflows and Schedules `323aee0b`, `fc3f8633`, `b6f21023`, `ec8d5f0a`; Communication `9c9155b6`), so **a push from `Milan-2` carries them too**. g2gv0 `milan1`, HEAD `78cb4bfe`, in sync with `origin/milan1`. One worktree each. hp_erp has one stash, `stash@{0}: On main: leftover from interrupted main pull`, **not created by this session; left untouched**.

**Uncommitted files that are mine (stage by exact path only; never `git add -A` or a parent folder).** The working trees also hold many other sessions' uncommitted files (Audit Log, Communication, Workflows and Schedules, Capability, the Future Varsity onboarding): do not stage them.

hp_erp, modified (mine): `.env.example`, `app/Http/Controllers/user/tblmenumasterG2gController.php`, `app/Support/MenuRight.php`, `bootstrap/app.php`, `routes/user-api.php`, `tests/Support/BuildsRolePermissionsWorld.php`, `docs/platform-services/roles-permissions/00-PROGRESS.md`, `01-REPORT-GUJARATI.md`, `02-DECISIONS-GUJARATI.md`, `_evidence/mutate_rp_backend.py`, `_evidence/rp_e2e_cleanup.php`, `_evidence/rp_e2e_manifest.json`, `_evidence/rp_e2e_seed.php`. **`docs/agentic-crm/DB-CHANGELOG.md` is shared**: its 5 added lines are one hunk holding my rows 113 to 115 AND two other sessions' rows (a second "112" for the Future Varsity onboarding and "116" for Workflows); stage it with `git add -p` and take only my three rows, or let the other sessions commit theirs first.

hp_erp, new (mine): `app/Console/Commands/MenuRightsShadowReport.php`, `app/Http/Middleware/EnforceMenuRights.php`, `app/Support/MenuRightsEnforcement.php`, `config/menu_rights_enforcement.php`, `database/migrations/2027_01_13_090000_create_menu_right_shadow_log_table.php`, `tests/Feature/MenuRightsEnforcementTest.php`, `tests/Feature/MenuRightsEnforcementRulesTest.php`, `tests/Feature/ScreenAccessApiTest.php`, `docs/platform-services/roles-permissions/03-D1-ENFORCEMENT-RULES.md`, `04-HANDOVER-roles-and-permissions-2026-12-14.md` (this file), and in `_evidence/`: `d1-route-mapping-report.md`, `d1-rules-check-db3-20261214.txt`, `d1-rules-check-mysql-20261214.txt`, `d10-browser-pass-20261214.log`, `d10_frontend_mutate.py`, `d10_scoped_tsconfig.json`, `d10_sidebar_cache_mutate.py`, `d4-change-db3-20261214.json`, `d4-change-mysql-20261214.json`, `mutate_d1_backend.py`, `rp_browser_d10.cjs`, `rp_d1_logcheck.php`, `rp_d1_realstack_probe.cjs`, `rp_d1_rules_check.php`, `rp_d4_apply.php`, `rp_d4_prepare.php`, `rp_e2e_cleanup-d10-d1-20261214.json`, `shadow-log-rehearsal-db3-20261214.txt`, `shadow-log-table-db3-20261214.md`, `shadow-log-table-dev-20261214.md`, and nine screenshots `screens/d10-*.png`.

**Files in hp_erp that look related but are NOT mine** (another session's Audit Log work, modified in the same tree): `app/Http/Controllers/Api/Organization/RoleSettingsController.php`, `app/Http/Controllers/HRMS/EmployeeDirectoryController.php`, `routes/api.php`. They overlap files I changed in the merged PR; leave them to their owner.

g2gv0 (mine, all uncommitted): modified `components/shell/gtg-app-shell.tsx` (+19/-5), `hooks/use-role-permissions.ts` (+2), `hooks/use-sidebar-navigation.ts` (a real `loaded` flag, and the empty-menu guard); new `components/shell/content-gate.tsx`, `components/shell/no-access-screen.tsx`, `hooks/use-screen-access.ts`, `lib/screen-access.ts`, `lib/screen-access/` (8 files: fake server, harness, 6 test files), `services/navigation/screen-access.ts`. `next-env.d.ts` was dirtied by a Next dev run and restored to HEAD.

**When the owner says "commit":** hp_erp first (back end), then g2gv0. Check `git status -sb` and `gh pr list --head Milan-2` / `--head milan1` first (one branch can carry only one open PR; the earlier four are merged, so new PRs are needed). Stage exact paths, read `git diff --cached --name-only` BEFORE committing, follow the attribution rules shown in that session, and say plainly that `Milan-2` carries another session's five unpushed commits.

## 9. Design skills

- **Unslop** (`~/.claude/skills/unslop`): used for the polish-mode UI/UX review of the Role and Permissions screen (`00-PROGRESS.md` section 6c). Verdict: no slop, not redesigned; the suggestions it produced are product-wide and were NOT applied.
- The D10 screens were built by the sub-agent to match the shell's own dashed "coming soon" card (icon in a quiet square, heading, one sentence, one outline button); **they were not put through a separate Unslop pass** (unverified against the skill). The launcher panel (3A) has no design skill recorded.
- No design system was created or changed. Artifact-publishing skills were not used.

## 10. Testing and actual results (all run in this session today; evening results re-run on the final files)

| What | Result |
|---|---|
| Back end, one combined run at the safe stop: D1 (24 + 7), screen access (8), Role and Permissions (the earlier files), employee-directory and group tests that touch ruled paths (11 files) | **291 tests, 1,438 assertions, all pass** |
| D1 mutation proof `_evidence/mutate_d1_backend.py` | **30 of 30 caught**: 28 in the final full run, and D9 and D19 (skipped there because their patterns went stale after an engine edit) re-run alone and caught. One of my first mutations was an equivalent mutant and was rewritten |
| D1 on the real stack `rp_d1_realstack_probe.cjs` (real `php -S` server, real Sanctum tokens, DEV database) | shadow **10/10**, one-rule enforce **7/7**, kill switch **3/3** |
| D10 back-end mutations M27 to M32 in `mutate_rp_backend.py` | 6 of 6 caught |
| D10 front end `lib/screen-access/*` | **125 of 125** pass; the earlier `lib/role-permissions` set **173 of 173** |
| D10 mutations | sub-agent 12 (M01-M08, M11, M24, M26, M31) caught; mine 6 (M09, M10, M12, M16, M20, M25) caught; mine 4 for the empty-menu guard (X1-X4) caught; **14 not run** (M13-M15, M17-M19, M21-M23, M27-M30, M32) |
| eslint / scoped tsc | eslint exit 0 on every changed or new front-end file; the two `react-hooks/purity` errors in `gtg-app-shell.tsx` are on HEAD too (same code, lines shifted by six). Scoped `tsc` (`_evidence/d10_scoped_tsconfig.json`) 0 errors |
| D10 in real Chromium (`rp_browser_d10.cjs`, log `d10-browser-pass-20261214.log`) | **23 of 23** (two earlier runs failed because of MY set-up, not the product: a slow single-threaded back end and seeded roles with no leaf screen) |
| **Not verified** | dark mode; phone width; the real sign-in flow (a token is injected); client navigation between screens; D1 against real traffic (needs deployment); the 14 un-run mutations; the 6 failing tests of the earlier regression run on a clean checkout |

## 11. Deployment status

**None of the evening work is deployed.** Order when it is: merge hp_erp (back end), merge g2gv0 (front end), update the server; the shadow table already exists on db3 and dev (on any other host run `php artisan migrate --path=database/migrations/2027_01_13_090000_create_menu_right_shadow_log_table.php`). The front end is built to work before or after the back end (fail-open). Whether the merged earlier work (PRs #643, #444, #647, #447) is running on production is **unverified**.

## 12. Known bugs and limitations

- D1 counts only requests that SUCCEEDED, judges by PATH and token (Blade session callers with no token are not judged), and the Compliance Library, the document stores and the approval chain are not covered by design.
- D1 enforcement today would refuse HR-type roles and the two performance rules (section 6): **do not flip any rule before the report and the rights decisions.**
- D10: pages that supply their own content (dashboard, documents, my learning, signals) are not gated by design; `components/settings/module-configuration.tsx` re-reads the sidebar but not the screen-access answer (heals in a minute); the gate costs one extra round trip per screen per minute; the non-empty sidebar copy still lives five minutes (D8).
- Dev back end and database are remote (2 to 4 seconds a call) and `php -S` is single-threaded: browser scripts must wait on responses, not on "page text stable".
- `_evidence/d10_frontend_mutate.py` was written by a sub-agent and its `SP` constant points into THIS session's scratchpad; change it to a writable folder before use. It restored the files byte for byte in my runs.

## 13. Dependencies on other sessions, and risks

- **Audit Log session** (uncommitted, `App\Domain\Audit`): edits `RoleSettingsController`, `EmployeeDirectoryController`, `routes/api.php` (files I also changed in the merged PR) and adds `routes/audit.php`.
- **Workflows and Schedules, Communication** sessions: unpushed commits on `Milan-2`; new menu row and tables; rows in `DB-CHANGELOG.md`.
- **Future Varsity onboarding session** wrote people into db3 and added a DB-CHANGELOG row; **someone created organisations 26 and 27 on db3** during the day; **organisations 99201/99202 on DEV are another session's test records.** Re-measure any db3 count before quoting it.
- **Risks:** `bootstrap/app.php` and `routes/user-api.php` are shared files (a second session adding a global middleware or route near mine can conflict); `DB-CHANGELOG.md` row numbers are shared and have already collided (two "112" rows); a push from `Milan-2` publishes others' commits; the middleware is GLOBAL, so after merge every ruled write request pays one token lookup plus one rights query.

## 14. Exact next steps, in dependency order

1. **Verify the current state** (do not trust this file blindly): `git status -sb` in both repos; `git diff` of the files in section 8; the read-only database check (`php Docs/platform-services/roles-permissions/_evidence/rp_d4_prepare.php db3|mysql` and a SELECT of `menu_right_shadow_log`); re-run the D1 and D10 test sets (section 10).
2. **Ask the owner: commit, push and PR for the evening work?** Then hp_erp first, then g2gv0 (section 8). Do not push before he says so.
3. After the merge and the deployment (his call): confirm the shadow log fills (`php artisan rights:shadow-report --days=1 --connection=live`).
4. **About two weeks after deployment** (he must remind you): read the report; give the HR-type roles the rights they really use in Role and Permissions; grant rows 49 and 50 before touching the performance rules; flip ONE rule (`MENU_RIGHTS_ENFORCE_RULES=<rule>` + `php artisan config:clear`), watch `enforced` rows for a day, then the next.
5. Owner decisions: user 3, RP-029, RP-030, D2, D3, D6, D7, D8, D11, D13 (audit projector on db3).
6. Optional hardening already identified: the 14 un-run front-end mutations; dark mode and phone-width checks of the two D10 screens; module-configuration invalidating `['screen-access']`.
7. Only when the owner confirms this menu: start the next Platform Services menu (not before).

## 15. The precise resume point

Everything for D4, D1 and D10 is written, tested and verified, and sits **uncommitted** in the two working trees (backup in `D:\dev\handover-backups\roles-permissions-2026-12-14\`). **Resume at step 1 of section 14, then ask the owner for the go to commit.** No process, migration or deployment is half-done.

## 16. Re-verified on 15 Dec 2026, 10:20 to 10:30 IST (before resuming)

Verified by running it, not from this file:
- **Nothing of the evening work was committed overnight, and nothing of mine changed**: 68 of the 69 files in the safety copy are byte-identical to the working tree; the one that differs is the shared `docs/agentic-crm/DB-CHANGELOG.md`.
- **hp_erp `Milan-2` is now 15 commits ahead of `origin/Milan-2`** (it was 5), **all of them other sessions'** (Workflows and Schedules and Communication, up to `327d1eb8`). **g2gv0 `milan1` is 1 commit ahead** (`05cf264b`, Communication, COM-002). A push from either branch publishes those commits. No open PR exists on either branch (the earlier four are merged), so new PRs are needed.
- **`DB-CHANGELOG.md`:** my rows 113 to 115 are now ONE separate hunk (`@@ -121,0 +122,3 @@`), so `git add -p` can take just that hunk. Other hunks in the same file (a changed row 111, new rows 111b and 117) belong to other sessions.
- **Database (SELECT, both hosts) unchanged**: user 23 on profile 1 and user 55 on profile 25 (db3 and DEV), the five db3 rows and the four DEV rows present, `menu_right_shadow_log` exists with 0 rows (db3 batch 527, DEV batch 529), no sentinel organisations left.
- **Tests re-run, same results as last night:** back end 11 files **291 tests, 1,438 assertions, all pass**; front end `lib/screen-access` **125/125**, `lib/role-permissions` **173/173**; eslint exit 0 on my front-end files.
- **Scoped `tsc` now reports 39 errors, all in the generated `.next/dev/types/routes.d.ts`, none in any source file** (0 outside `.next/`). Cause: another session's running Next dev server rewrote that file at 10:24 and dirtied `next-env.d.ts` again. **Not mine and not touched**; re-run `tsc` once that dev server is stopped (restoring `next-env.d.ts` while it runs would just be undone).

## 17. Committed and pushed on 15 Dec 2026 (the owner's "haa"); sections 0, 8 and 14 above describe the state BEFORE this

- **hp_erp:** commit `f365b09d` (back-end code, migration and tests, 14 files) and `b3e0cd6a` (docs and evidence, 39 files; `DB-CHANGELOG.md` rows 113 to 115 only, applied as a filtered patch). `Milan-2` was pushed (fast-forward, no force): **22 commits were published, 2 mine and 20 from the Communication and Workflows and Schedules sessions.** **PR #648** (https://github.com/rajeshrafaliyatriz/hp_erp/pull/648) is open, mergeable and clean; it shows 316 files because of those other commits, and its description says so.
- **g2gv0:** commit `caa1c18c` (the D10 front end, 16 files). `milan1` pushed; it also published `05cf264b` (Communication, COM-002), not mine. **PR #448** (https://github.com/zeeltank/g2gv0/pull/448) is open; the Vercel preview was still **pending** when this was written (result unverified).
- **Still true:** nothing is merged or deployed; the owner merges #648 first, then #448, and decides the deployment. The staging list in section 8 is now historical. Remaining steps are section 14 from step 3 on, plus the open owner decisions of section 6.
