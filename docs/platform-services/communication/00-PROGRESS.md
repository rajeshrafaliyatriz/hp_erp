# Platform Services - Communication: review, redesign, build and proof

Living log. **Read this file first in any new session, then `_original/TASK-AS-PASTED.md` (the owner's exact words) and `PLAN-APPROVED-2026-12-14.md` (the approved plan, which contains the rewritten prompt that replaces the task text; the owner's 11 execution rules still apply unchanged).** After any context compaction, re-read all three before doing anything else. Do not rely on a chat summary. One Platform Services menu at a time: the other menus belong to other sessions; do not start the next menu until the owner confirms this one.

**LATEST STATE: `HANDOVER-COMMUNICATION-2026-12-14.md` (end of 14 Dec 2026, safe stop). Read it right after this paragraph; it is newer than the tables below and carries the exact resume point.**

**Started:** 14 Dec 2026. **Repos:** hp_erp (Laravel back end, branch `Milan-2`) and g2gv0 (Next.js front end, branch `milan1`).
**Approved plan (original):** `C:\Users\MILAN\.claude\plans\pasted-content-id-d0f3-i-want-distributed-duckling.md`; repo copy (recipients replaced by placeholders): `PLAN-APPROVED-2026-12-14.md`. Where the plan and this log disagree, this log wins.

## 0. Rules for this work

- **Tags on every claim:** `verified` (I ran it and saw it), `read in source`, `inferred`, `unverified`, `web` (a search snippet; the primary page is still to be read). A sub-agent's report is `agent-read` until I check at least two of its claims (`Docs/agentic-crm/SESSION-RULES.md` step 3).
- **Owner's answers, 14 Dec 2026** (during planning):
  1. **Real test delivery only to two recipients** (`<TEST_EMAIL>`, `<TEST_PHONE>`; real values only in the local `.env` of hp_erp, keys `COMM_TEST_ALLOWLIST_EMAIL` and `COMM_TEST_ALLOWLIST_PHONE`, written 14 Dec; the file is git-ignored). **This is the owner's one dated exception to the "nothing sends e-mail, SMS or any message" rule** of `Docs/agentic-crm/SESSION-RULES.md` and `CLAUDE.local.md`. It covers nothing else: no other recipient, no other organisation's people, ever.
  2. **Database and commits = the same as Workflows and Schedules:** dev **and** live (db3) with safeguards (dry run, scratch-table probe `zz_probe_<change>`, before-image, tested undo, one migration file at a time with `--path=`, verify by SELECT, one row in `Docs/agentic-crm/DB-CHANGELOG.md` per change). Commits = my own files by explicit path on `Milan-2` / `milan1`; never push; no new branches or worktrees. **Not covered:** deleting data, dropping tables, deploying, pushing. Live (`128.199.17.97`, MariaDB 10.1.48) has no JSON, no SKIP LOCKED, no CTE or window functions, non-strict mode; `db3` and `live` are one connection.
  3. **Personal Gmail = Google sign-in, send-only scope.** Built and contract-tested, hidden and documented as blocked until the owner supplies a Google Cloud OAuth client.
- **Safety floor (design decision, plan 3.4 item 9):** on every host that is not production the allowlist applies to every channel and every organisation. Nobody presses Test or Send on an existing screen (Integrations, Communication, Settings > Delivery) during evidence work: the Delivery test mail, the SMS tester and the WhatsApp test send to any typed target, and the Communication console sends for real to three invented contacts.
- **Other sessions are working in the same two repos right now.** Snapshot taken 14 Dec 2026 at the end of Phase 0 (`git status`); re-derive from `git status` before every commit, this list is a hint:
  - hp_erp, modified: `app/Console/Commands/CapabilityGroupSidebarCommand.php`, `app/Http/Controllers/user/tblmenumasterG2gController.php`, `app/Services/Lms/LmsSidebar.php`, `app/Support/MenuRight.php` (a new `viewable()` method), **`bootstrap/app.php`** (the Roles session appended `EnforceMenuRights` to the global middleware: a hunk next to the place where I will add one route-file line), `routes/user-api.php`, `tests/Feature/CapabilityGroupSidebarCommandTest.php`, `tests/Support/BuildsRolePermissionsWorld.php`, and the docs of the two sessions. Untracked: `app/Console/Commands/MenuRightsShadowReport.php`, `app/Http/Middleware/EnforceMenuRights.php`, `app/Support/MenuRightsEnforcement.php`, `config/menu_rights_enforcement.php`, `database/migrations/2027_01_13_090000_create_menu_right_shadow_log_table.php`, `tests/Feature/MenuRightsEnforcement*Test.php`, `tests/Feature/ScreenAccessApiTest.php`, the Workflows briefs and mutation evidence.
  - g2gv0, modified: `components/shell/gtg-app-shell.tsx`, `hooks/use-role-permissions.ts`, `hooks/use-sidebar-navigation.ts`, `lib/competency/employee-profile-screen.test.tsx`. Untracked: `components/domain/automation/`, `components/shell/content-gate.tsx`, `components/shell/no-access-screen.tsx`, `hooks/use-screen-access.ts`, `lib/screen-access*`, `lib/platform/automations*`, `services/navigation/screen-access.ts`, `lib/competency/employee-profile-no-fake-history.test.ts`.
  - **Already committed by the Workflows session** (so no longer uncommitted hunks): `routes/console.php`, `config/platform_services.php`, `tests/Feature/SchedulerHardeningTest.php`, `tests/Unit/MariaDb101SafetyTest.php`, `app/Domain/Automation/**`, `config/automation.php`, migration `2027_01_12_140000_*`; its six tables are on live (db3). It may still edit them: re-read before touching.
  - **Files that session's contract forbids anyone to edit:** `ReactEvents.php`, `EventCatalogue.php`, `AuditLogProjector.php`, `RequirePlatformRight.php`.
  - **My tracked-file edits are limited to** (hp_erp): `bootstrap/app.php` (ONE route-file line, staged as a patch so the Roles session's hunk is never mine), `routes/console.php` + the task catalogue in `config/platform_services.php` + the expiry map in `tests/Feature/SchedulerHardeningTest.php` (the dispatcher's registration, after re-reading), `.env.example` (two blank keys), the existing controllers named in the Phase 1 brief; (g2gv0): `packages/platform-services-core/src/registry.ts`, the launcher's `case 'communication'`, `lib/settings-sections.ts`, `components/settings/sections/notifications-section.tsx`, `app/api/crm/bulk-message/route.ts` and the two proxies. Everything else I add is a NEW file.
- **Ports, ids, names:** back end **8020**, front end **3020** (checked free on 14 Dec; the other sessions used 8000, 3000, 8010, 3010 earlier), capture SMTP **2525**. Sentinel organisations **99301 / 99302**. Scratch prefix `com_`. Finding ids `COM-nnn` (other sessions use `RP-nnn`, `WS-nnn`, `F-nnn`, `CRA-nnn`). Migration slot: **after `2027_01_13_090000`** (the Roles session's shadow-log table); mine are `2027_01_14_10nnnn_*`.
- **Docs and git:** `core.ignorecase` is true in both repos and the repo tracks its docs folder as lowercase `docs/`. Stage **explicit file paths in lowercase** (`git add docs/platform-services/communication/...`) and run `git diff --cached --name-only` before every commit (the Roles session once swept 17 foreign files into a commit with a directory add: `85b66f75`, `70b20a2c`).
- **CRM / GTM files:** `CLAUDE.local.md` says any change that touches a CRM or GTM file also gets a line in `Docs/agentic-crm/00-PROGRESS.md`. `SESSION-RULES.md` was re-read on 14 Dec: "No duplicate screens" (extend the existing screen, do not add a twin), "at most three big agents, written brief, disjoint files, no commits by agents", "no agent worktrees", "live changes need an explicit owner go" (given for this work, see 2 above).
- **Test budget (owner, 14 Dec, mid-session: "reduce the testing, you can waste time on test only 3 4 minutes").** Each verification round runs about 4 minutes of tests, never the whole suite. What a round contains: (1) the new tests of the code touched, one run; (2) the safety floor: the baseline scan test plus one refusal test per send entry point that exists; (3) duplicate sends: ONE 4-process race on the dispatcher and one kill-mid-send run; (4) THREE mutations in total (floor check removed, UNIQUE key ignored, mandatory-type bypass flipped); (5) one small rights matrix on the new API (own org, other org, no right, no token); (6) one short real-browser run on a sentinel organisation at 1440 px plus one 390 px shot, `dead-controls.mjs` and the repo's axe helper on my files. **Never cut:** the floor and the allowlist, tenant and rights checks on anything gated, the duplicate-send check, the post-then-read echo test for any form, live database safeguards. The report says in one sentence which checks ran and which were skipped for time; anything skipped is "not verified".
- **No new branches, no worktrees, never push.** Agents never commit, never touch servers, tokens or the database, never start agents, and run PHPUnit only through `D:\g2g-wpa1-work\phpunit-lock.sh`.
- Evidence lives in `_evidence/`. Scripts there are SELECT-only unless their header says otherwise.

## 1. Folder map

| Path | What |
|---|---|
| `_original/TASK-AS-PASTED.md` | the owner's exact words (instruction, 11 rules, the 17-section task) and his three answers |
| `PLAN-APPROVED-2026-12-14.md` | the approved plan (four answers, the rewritten prompt, evidence, build, verification, findings, open items) |
| `00-PROGRESS.md` | this log |
| `01-REPORT-GUJARATI.md`, `02-DECISIONS-GUJARATI.md`, `03-USER-GUIDE-GUJARATI.md` | deliverables (Phase 2 and Phase 7); simple Gujarati in English letters, like the Roles and Permissions report |
| `CONTRACT.md` | the architecture contract (Phase 2) |
| `briefs/` | one brief per agent track (`COMMON-RULES.md` plus one file per track) |
| `_evidence/dev-measure/` | the SELECT-only measurement script and its outputs for dev and live (Phase 1) |
| `_evidence/web-reports/` | primary-source reading, `agent-read` until two claims are checked |
| `_evidence/screens/` | browser screenshots, before and after |

## 2. The 17 requirement sections: status

| # | Requirement (short) | Status |
|---|---|---|
| 1 | Rename and merge Integration + Communication; classify the non-communication tiles first | first pass in the plan (9 tiles, 4 communication, 5 not); Phase 1 classification table pending; nothing moved |
| 2 | Review the entire platform; full inventory | explorer pass done (3 reports, 17 claims re-checked); measured inventory (tables, rows, last success) pending |
| 3 | Industry research and design skills; use Unslop | web snippets only; primary sources and the skills' repositories pending (Phase 1) |
| 4 | One reusable architecture, provider-based | architecture designed in the plan (3.4); `CONTRACT.md` pending (Phase 2) |
| 5 | Central management in Platform Services > Communication | designed (four tabs); pending (Phase 4) |
| 6 | Decentralised management in modules | designed (module panel + send dialog); pending (Phase 4-5) |
| 7 | My Profile unification | premise corrected (no email setup in My Profile today); pending (Phase 4-5) |
| 8 | Configuration inheritance, which scopes are needed | one resolver designed; department/team/role deferred until a real row needs one; pending (Phase 2-3) |
| 9 | Templates and automation; Workflows boundary | designed; the Workflows session's engine now exists in code (read in Phase 2); pending |
| 10 | Frontend and UX redesign | pending (Phase 4) |
| 11 | Real delivery and monitoring | contract designed; clock unproven on every host; pending (Phase 3, 6) |
| 12 | Security, privacy, permissions | 4 critical/high holes found and seeded (COM-001..COM-011, COM-018); fixes pending (Phase 1) |
| 13 | Numbered findings checklist | register started (section 5) |
| 14 | Migration and data preservation | strategy in the plan (expand/contract, legacy tables stay readable); pending (Phase 3, 7) |
| 15 | Parallel sessions | ownership map done (section 0); shared-file hunks planned |
| 16 | End-to-end testing | plan in the plan, Part 5; pending (Phase 6) |
| 17 | Gujarati report and user guide | pending (Phase 7) |

## 3. Plan and phase status

| Phase | Work | Status |
|---|---|---|
| 0 | Progress doc, original task saved, plan copy, ownership map, ports and ids, local env keys, rules re-read, memory | **done 14 Dec** (tools check and memory entry: see section 10) |
| 1 | Evidence (SELECT-only measurement dev + live, browser pass looking only, primary sources, classification) + the holes (T3) | **holes closed and committed (15 Dec, `2b97aee6`, reviewed, mutation-proved)**; measurement dev + live done (section 4); W1 report saved (agent-read); T3b committed (`05cf264b`, g2gv0). **Pending:** classification table, look-only browser pass |
| 2 | `CONTRACT.md`, Gujarati architecture memo and decisions | **contract done** (14 Dec, request bodies in 9a); Gujarati memo and decisions pending |
| 3 | Spine, tests first (T1: pure domain) | **backend spine built and committed (15 Dec): ledger + seam + floor, templates, resolver, account directory, Communicator, drivers, dispatcher + clock (registered), WhatsApp report hook, Workflows provider.** Pending: the API (T4 running), rights decision D15, `.env.example` keys, Google driver (hidden) |
| 4 | Front end (T2) and shared edits | **T2 launched again 15 Dec** (writes files this time); registry, launcher and settings-link edits are the lead's, last |
| 5 | Integrations: templates for the 24 notices, three new message types, Google driver (hidden), Workflows interface request | pending |
| 6 | Verification (plan Part 5) | pending |
| 7 | Live rollout per DB-RULES with safeguards; Gujarati report, decisions, user guide; check against the 17 sections; stop and wait | pending |

## 4. What was measured (raw material)

**Phase 0 reconnaissance, 14 Dec 2026 (all `verified` by me unless marked):**
- Ports 3000, 3010, 3020, 3412, 8000, 8010, 8020, 8025, 1025: none listening at the time of the check.
- Newest migrations by name: `2027_01_10_100300_add_course_version_to_lms_certificates`, `2027_01_12_140000_create_g2g_automation_core_tables` (Workflows), `2027_01_13_090000_create_menu_right_shadow_log_table` (Roles, untracked).
- `bootstrap/app.php` loads one route file per domain with `Route::group([], base_path('routes/<file>.php'))` inside `then:` (`outreach_gate.php`, `facts.php`, `agent_gateway.php` ...): my `routes/communication.php` follows that pattern. It carries the Roles session's uncommitted hunk (`EnforceMenuRights` appended to the global middleware).
- `.env` is ignored by git; it had no `COMM_` keys; the two allowlist keys were appended (count of lines 2, names only checked, values never printed).
- `swaks` is absent; `openssl` is present (`/mingw64/bin/openssl`).
- The RP session's D1 enforcement (`config/menu_rights_enforcement.php`) judges only the API write paths its rules name, with `administrator_bypass` true and mode `shadow` by default; none of my new `api/platform/communication/*` paths is in a rule. `platformright:` routes do **not** have that bypass (`MenuRight::can` has none, read in source).

**Agent reports and my re-checks (planning pass):** explorer A (back end): 7 claims re-checked, all held; explorer B (front end): 4, all held; explorer C (call sites and coordination): 6, all held; the cold reviewer's report: 9 claims re-checked in source, all held (listed in the plan, Part 2). One apparent miss was my own query matching a gateway-refusal regex.

**Phase 1 measurements, 14 Dec 2026 (all `verified`: SELECT and SHOW only, session set read-only, script `_evidence/dev-measure/com_measure.php`, outputs `com_measure-<host>-20261214.json` and `schema-<host>-20261214.sql`; counts, booleans, hosts and ids only, no address, number, key, body or OTP is in them).** Dev = 202.47.117.220, MariaDB 10.11.9, strict. Live (db3) = 128.199.17.97, MariaDB 10.1.48, `sql_mode` NO_ENGINE_SUBSTITUTION. The `host_config` block of each file describes THIS PC's app settings, not the server's `.env`: ignore it for live.

| Measure | Dev | Live (db3) |
|---|---|---|
| Organisations (`school_setup`: `id` = the `sub_institute_id` every other table carries; `client_id`, `parent_sub_institute_id`) | 24 (21 clients, 3 with a parent) | 25 (17 clients, 8 with a parent) |
| Open for e-mail (`outbound_email_enabled = 1`) | 6, 15 | 6, 15 |
| SMTP profiles (`smtp_details`; host and port only) | 1: org 6 default, smtp.gmail.com:587, a Gmail login | 4: org 1 default smtp.gmail.com:465; org 6 default smtp.gmail.com:587; org 6 `gtm_outreach` smtp.scholarclone.edu.in:587; org 15 default smtp.gmail.com:465 (3 Gmail logins) |
| Integrations vault (`g2g_integration_credentials`) | 0 rows | 2 rows, both org 6: `smtp` "configured", tested 28 Sep, message "Connected. No credentials were given, so authentication was not attempted."; `webhook` "Received a 200 response." |
| SMS gateways (`sms_api_details`) | 4, all active: orgs 1 and 6 login.smsforyou.biz (`pram` carries `apikey=`); orgs 3 and 15 alerts.prioritysms.com (credential-like words in `pram`) | 2, active: orgs 3 and 15 alerts.prioritysms.com (credential-like words in `pram`, no `apikey=`) |
| WhatsApp (`whatapp_user_details`) | 2: orgs 1 and 6, each with token, phone-number id and number, active | **table does not exist** |
| Organisations that Settings > Delivery would hand ANOTHER organisation's SMS gateway (no row of their own) | **20 of 24**; source = org 1's row (`apikey=` in `pram`) | **23 of 25**; source = org 15's row |
| ... WhatsApp | 22 of 24; source = org 1 | n/a (no table) |
| `crm_emails` | org 6: Sent 8 (last 1 Dec), Received 3, Queued 1, Draft 1 | org 1: Queued 1 (19 Oct); nothing Sent |
| `crm_sms_log` | org 6: sent 17 (19 Nov to 1 Dec), failed 4 (19 Nov); 12 rows are WhatsApp-marked | org 1 failed 1, org 6 failed 2; **no sent row** |
| `gtm_outreach_messages` / `_attempts` | org 6: pending_approval 3, sent 3 / attempts sent 27, refused 15, retry 15, failed 12 (all 10 Oct) | org 6: draft 1, failed 1, pending_approval 2 / attempts failed 1 (1 Dec) |
| `ai_report_deliveries`, `crm_inbound_events` | 1 sent (16 Oct), 3 processed | none, none |
| `g2g_notification` (the bell) | 7 rows (org 1: 5 in-app; org 6: 1 in-app, 1 e-mail) | 1 row (org 3, in-app, 31 Aug) |
| `g2g_notification_template` | 24 in-app types, 13 e-mail types, all active | same |
| `crm_email_templates`, saved notify preferences (`user_preferences`), `tenant_setting`, `report_schedules` | 0, 0, 0, 0 | 0, 0, 0, 0 |
| Queue `jobs` | 8 waiting on `documents`, oldest 6 Oct, never attempted | the same 8 |
| `failed_jobs` | 2 on `signals`, MaxAttemptsExceeded, 10 Oct | 0 |
| Scheduler ledger `g2g_platform_task_runs` | 235 rows, last start 9 Dec 11:19, 0 in the last 24 h | 4 rows, last start 9 Dec 11:32, 0 in the last 24 h |
| Workflows heartbeat (`g2g_automation_heartbeat`) | empty | empty |
| `signup_otp` rows | 0 | 3, last created 25 Jun |
| Login OTP held in plain text (`tbluser.otp` non-empty) | 1 | 1 |
| `password_reset_tokens` (invites and resets) | 15, last 2 Dec | 98, last 30 Sep |
| Administrator profiles that hold add, edit AND delete on the six module rows `/platform-services/workflow?module=<organization|hrms|talent|lms|competency|task>` (view: all) | **2 of 18** | **0 of 14** |
| Same, CRM row 441 / Event Bus 402 / What's Coming 406 | CRM: all four for all 18; the other two: view only | CRM: all four for all 14; the other two: view only |
| Menu rows that look communication-related | 16, none named "Decentralise": hidden legacy "Communication Tools" (9) and its leaves 27 to 31 (Send SMS / Notification / Email / Email Other / WhatsApp, status 0); hidden "Communication Report" (117) whose five report leaves 126 to 130 are status 1; the task module's "Integration" (220); CRM "SMS Notifier" (451, 461) and "Email Templates" (470) | the same 16 |

Also verified: `Schema::hasTable` and `hasColumn` work on live (MariaDB 10.1), so Settings > Delivery can load there; the model file `app/Models/signupOtp.php` was added on 19 Mar 2026 (`99d8d901`) and deleted on 19 Jun 2026 by the bulk sync commit `f4c600d8` ("LIVE_HP: by Vivek"), while `signupOtpController` still imports `App\Models\SignupOtp`; `school_setup` is the organisation table and `smtp_details.sub_institute_id` has a foreign key to it on dev.

**Readings (not overclaimed):** nothing in any recorded history on live is a "sent" row, but password resets and invites keep no history, so this is not proof that nothing was ever sent; on dev, 17 SMS and 8 e-mails were recorded as sent between 19 Nov and 1 Dec by organisation 6 (the owner's own test organisation, recipients not read). The measurement did not read any `pram`, URL path, login, address or number: "apikey" and "credential-like" are yes/no tests done inside the script.

## 5. Findings register (COM-nnn)

Severity: Critical / High / Medium / Low / Decision. Tag = how sure I am today. Status: open / fixed / needs decision. `S` read in source by me, `A` agent-read (re-check before building on it), `W` web snippet.

| Id | Sev | Finding | Tag | Status |
|---|---|---|---|---|
| COM-001 | Critical | `DeliveryController::index` returns another organisation's SMS gateway (URL, `pram`, parameter names) and WhatsApp number / phone-id when the caller's organisation has none, preferring organisations 1 and 6. **Measured:** dev 20 of 24 and live 23 of 25 organisations have no SMS row of their own; the row handed over is dev org 1's (its `pram` carries `apikey=`) and live org 15's (credential-like parameters). WhatsApp: dev 22 of 24. A working SMS credential is exposed to the administrators and HR users of those organisations (owner should rotate; the values were never read) | S + verified (measured) | open |
| COM-002 | Critical | `/api/crm/bulk-message` and its proxies `send-sms`, `send-whatsapp` send with no gate, consent, suppression or cap; TLS verification off; the e-mail path borrows another tenant's default mailbox | S (route) + A (callers, proxies) | open |
| COM-003 | High | The Communication console sends for real to 3 invented contacts; log is browser storage + sample rows; registry copy claims "real-time delivery logs"; not in the launcher | S + A | open |
| COM-004 | High | Integration save, test and delete need only a `view` right; module rows seed `can_add/edit/delete = 0` and `MenuRight::can` has no administrator bypass. **Measured:** administrator profiles holding the write flags on the six module rows: dev 2 of 18, live 0 of 14 (the CRM row has them for all), so tightening to `edit` locks out almost every administrator until a guarded, administrator-only top-up with before-image. The Workflows session's new routes ask for the same flags on the same rows, so the top-up is shared | S + verified (measured) | open |
| COM-005 | High | Integration SMTP and webhook tiles are read by no sender; SMS / WhatsApp have three credential stores; Activate / Deactivate is read by no sender. **Measured:** the vault is empty on dev and holds 2 rows on live (org 6 `smtp` and `webhook`, tested 28 Sep) while the mailboxes senders actually use sit in `smtp_details` (live: 4 rows, 3 organisations) | S + A + verified (measured) | open |
| COM-006 | High | No worker or clock proven; 8 queued jobs idle since 6 Oct; first `gtm:tick` would send 24 mails to one person in the first hour | S + Workflows session | open |
| COM-007 | High | "Sent" means "accepted" everywhere; `bulkSend` counts refusals as sent; report SMS / WhatsApp results unstored; WhatsApp status webhook updates only `ai_report_deliveries` | A | open |
| COM-008 | High | `/newsletter/send` (any signed-in user, any recipients, platform account) and unthrottled public `/send-otp`, `/verify-otp` | S | open |
| COM-009 | High | Signup-OTP is a public mail relay behind only the global mail flag, dead only because `App\Models\SignupOtp` does not exist (the file `signupOtp.php` was deleted on 19 Jun 2026 by commit `f4c600d8`, the controller was not updated) and g2gv0 never calls it; live holds 3 `signup_otp` rows up to 25 Jun, so a client outside g2gv0 may have used it: shut it (410), never create the model | S + verified (git, rows) | open |
| COM-010 | High | Connection testers reach tenant-supplied hosts and URLs with no private-range guard; the Delivery test mail, SMS tester and WhatsApp test send to any typed target | S (testers) + A (SSRF) | open |
| COM-011 | High | Plaintext credential copies (`sms_api_details`, WhatsApp token in `whatapp_user_details`, login OTP in `tbluser.otp`); secrets hard-coded in three code files (values not reproduced; owner should rotate) | A | open |
| COM-012 | Medium | No DLT fields, no WhatsApp template store, no consent check before SMS / WhatsApp | S + A | open |
| COM-013 | Medium | Six placeholder / template stores; event templates have no organisation column and no edit screen; preferences read only by `NotificationSender`; role-level `notify_email` has no reader | A | open |
| COM-014 | Medium | Two in-app inboxes today, a third writer arriving (`Automation/Engine/Notices.php`) | S | open |
| COM-015 | Medium | Push sender reads a service-account file that is absent here; the Integration tile reads a different key | A | open |
| COM-016 | Medium | Toast helper dispatches an event nobody listens to; Integration shows "not configured" as "Coming soon" and "error" as "In progress" | A | open |
| COM-017 | Medium | My Profile has no e-mail configuration and no SMS / WhatsApp / push preference; 3 leave events cannot e-mail | A | open |
| COM-018 | High | No safety floor: organisations 6 and 15 are open for e-mail on dev and live (verified 14 Dec) and this developer PC runs `MAIL_MAILER=smtp` through smtp.gmail.com with `GTM_OUTREACH_SENDING_ENABLED=true`; the dev database holds a Gmail SMTP profile for org 6 and 3 outreach messages waiting for approval, so an existing path can mail real people from a developer PC | S + verified (measured) | open |
| COM-019 | Medium | Legacy communication menu rows: hidden "Communication Tools" (9) with five "Send ..." leaves (27 to 31, status 0, about 203 inert grants on live per the 8 Sep migration comment); hidden "Communication Report" (117) whose five report leaves (126 to 130: Email, Send SMS, Register User, Notification, WhatsApp) are still status 1; a separate task-module "Integration" row (220). The Activity tab is their natural replacement; no row is touched in Stage A | verified (rows) + A (203 grants) | open |
| COM-020 | Medium | `whatapp_user_details` does not exist on live: WhatsApp is not set up there at all, and any code that reads it must tolerate the absence (`Schema::hasTable` works on 10.1: verified) | verified | open |
| COM-021 | Medium | The Integrations SMTP test reports "Connected" and the vault stores "configured" for a profile whose test said "No credentials were given, so authentication was not attempted" (live vault row, 28 Sep): a green status for something never authenticated | verified (row) + S | open |
| COM-023 | High | The live site reported `Environment local` and `Debug Mode ENABLED` on 9 Dec (the owner's pasted server output, quoted in the LMS runbook): a debug error page can print environment values, so it undermines every promise about secrets. Not re-checked today; owner action | A (docs) | needs owner |
| COM-022 | Medium | No "sent" row exists in any recorded history on live (e-mail, SMS, outreach, reports), and password resets and invites keep no history at all (98 reset tokens up to 30 Sep): "e-mail works on live" has no evidence either way | verified | open |

## 6. Decisions

Defaults I proceed on unless the owner says otherwise (all reversible; full Gujarati text goes to `02-DECISIONS-GUJARATI.md`): D1 Stage B out of this build (other call sites, legacy tables, the two in-app inboxes, department / team scopes, reply handling, task deadline mail); D2 the 5 non-communication Integration tiles stay visible in a small "Other connections" strip, nothing moved or deleted; D3 no department / team / role scope in v1; D4 modes: `observe` on production, forced `sandbox` on every other host; D5 first activation never back-fills (7-day age cutoff, per-run cap); D6 an administrator sees a personal account's state and counts only, personal bodies are not stored; D7 Gujarati in English letters; D8 the three Next send routes refuse to send until a server-side switch is on; D9 signup-OTP shut (410), login OTP plain text and hard-coded secrets reported only; D10 "Decentralise" read as the module-scoped copies of the Platform Services consoles; D11 rights: top-up of write flags for administrators only if the Phase 1 SELECT shows they are missing, no new menu rows; D12 the SMS gateway key held by organisations 1 and 6 is treated as exposed (owner to rotate).

### 6a. Corrections to the approved plan, found by evidence after approval (this log wins over the plan)

1. **"Every host that is not production" cannot be detected from `APP_ENV`.** The 9 Dec runbook (`docs/lms-audit/07-SCHEDULER-RUNBOOK.md` line 43, the owner's pasted server output) says `php artisan about` on the live site printed `Environment local` and `Debug Mode ENABLED`. So the safety floor does not key on `APP_ENV`. **D13:** a key `COMM_FLOOR` = `enforce` | `shadow` | `off`, default `auto`: `enforce` when the host a WEB REQUEST arrived on is loopback, private, `.local` or `.test`, otherwise `shadow` (record what WOULD be held, refuse nothing, so a production host keeps working exactly as today); **a command-line run has no host, so under `auto` it is `shadow`** (corrected on 14 Dec evening: this item first said "the `APP_URL` host"; `APP_URL` falls back to `http://localhost` when unset, which would switch the floor on by accident; the committed code is `Seam/FloorState.php`). This PC's `.env` has `COMM_FLOOR=enforce` explicitly, which is what protects console runs here; `phpunit.xml` sets `shadow` for tests. Sentinel and `sandbox` organisations are enforced per organisation on every host, whatever the key says. The Rules tab and the strip show the floor's state and why. Not verified: what the live server's `APP_URL` is.
2. **Migration slot:** mine are `2027_01_14_10nnnn_*` (after the Roles session's `2027_01_13_090000`).
3. **The rights top-up is certain, not "if":** administrators hold the write flags on the six module rows for 2 of 18 profiles on dev and 0 of 14 on live (section 4). The Workflows session's routes ask for the same flags on the same rows. One guarded, administrator-only top-up command with before-image serves both sessions; it must be coordinated, not built twice.
4. **A parent organisation is a real row, not a hypothesis:** `school_setup.parent_sub_institute_id` is set for 3 of 24 organisations on dev and 8 of 25 on live. **D14:** the resolver's organisation step may fall back to the PARENT organisation's default account, controlled by one switch per organisation ("Use my group's mailbox when this organisation has none"), **off by default**, and `explain()` names it when used. Department, team and role levels stay out (no row, no caller).
5. **Live debug is on (COM-023).** Not a Communication defect, but every promise about not exposing secrets in logs and pages is weaker while a debug page can print the environment. Owner action, not mine: `APP_DEBUG=false` and `APP_ENV=production` on the live server.
6. **The listeners need no shared file:** Laravel 12 discovers `handle` methods under `app/Listeners/**` by default (`Application::configure()` calls `withEvents()`; no `withEvents` override in `bootstrap/app.php`), so `app/Listeners/Communication/*` registers itself. A test must assert exactly one ledger row per mail (the existing `RecordScheduledTaskRun` is registered by hand AND discoverable, so double registration is a real trap).
7. **The Workflows provider hook is one class:** `AutomationModuleProvider { module(); triggers(); actions() }`, listed in `config/automation.php` ("a module joins by adding ONE class here"). Its docblock says an action "must never send e-mail, SMS or any message outside the product"; `communication.send` needs that sentence amended by them, and one line in their config list. `ActionContext` gives me `tenantId`, `idempotencyKey` (sha1 of tenant, automation, run, step: stable across retries), `runAsUserId`, `people($to)`. An action with `affects: 'targets'` is allowed in every scope.

8. **Corrections from the provider and legal report (W1, agent-read, `_evidence/web-reports/01-provider-and-legal-primary-sources.md`):** WhatsApp **business-scoped user ids (BSUIDs) in webhooks have been live since April 2026** (the plan said November); **WhatsApp accounts must be on INR billing before 31 Dec 2026** (from 1 Jan 2027 non-INR accounts stop delivering): the owner should check the account's billing currency; WhatsApp error 131030 means "recipient not in the test allowlist"; webhooks carry `X-Hub-Signature-256` (HMAC over the raw body) and can be retried for up to 7 days, duplicated and out of order. `gmail.send` is a Sensitive scope; with the app in Testing and External, a refresh token lasts 7 days; an unverified app is capped at 100 users. The DPDP Rules' consent-manager rule is in force from about 13/14 Nov 2026 and the other duties from about 13/14 May 2027.

## 7. Code changes

**Handover of 14 Dec 2026 evening: `HANDOVER-COMMUNICATION-2026-12-14.md` has the full, current state (read it first).** In short: committed on `Milan-2` `9c9155b6` (docs and evidence) and `6078702c` (the seam: `app/Domain/Communication/{Core,Seam,Store}`, `app/Listeners/Communication`, `config/communication.php`, the two migrations, edits to `MailSender`, `TenantSmsGateway`, `TenantWhatsappCloud`, three test files, one `phpunit.xml` line); committed on `milan1` `05cf264b` (the three Next send routes refuse to send). **Uncommitted, on disk:** T3a's seven hole fixes with tests (agent-written, green in my run, not reviewed line by line), T1's four finished pure-domain classes with tests and the DTOs, my untested account directory and templates group. Nothing pushed, nothing deployed.

## 8. Database changes

Dev (`mysql` connection, database `hp_erp`): the two migrations `2027_01_14_100000_*` and `2027_01_14_100100_*` ran on 14 Dec (batches 531 and 532); six new tables, all empty [verified by a read-only query that evening: `_evidence/db/state-check-dev-20261214.txt`]. Changelog row **117** in `docs/agentic-crm/DB-CHANGELOG.md` (uncommitted). **Live (db3): nothing applied.** No data row was written anywhere (no `tenant_setting`, no menu row, no rights row, no sentinel organisation).

## 9. Test log

14 Dec evening, one combined run of 20 files through the lock script: **OK, 192 tests, 986 assertions** (`_evidence/tests/phpunit-combined-AFTER-phpunit-xml-fix-20261214.txt`); before the one-line `phpunit.xml` fix the same set gave 150 tests and 9 failures, all in the existing `SmsWhatsappDeliveryTest` ("Held by the safety floor"), a regression my SMS and WhatsApp wrappers caused on this PC (`.env` has `COMM_FLOOR=enforce`). `MailSeamTest` alone: OK (8 tests, 37 assertions). Front end: `lib/crm/send-switch.test.ts` 35 pass, eslint clean. **Known red:** `tests/Unit/Communication/Domain/ResolverTest.php` (11 errors until `Resolver.php` exists). **Not run:** any mutation proof, race or kill-mid-send, rights matrix, browser, `tsc` on g2gv0, `MariaDb101SafetyTest`, the migrations' `down()`, any real delivery.

## 10. Next

See `HANDOVER-COMMUNICATION-2026-12-14.md` section 16 (the steps in dependency order and the exact resume point): verify the real state; re-run the 192-test baseline; review and commit T3a's and T1's work; fix the WhatsApp `{{1}}` defect in `Templates::problems()`; write `Resolver.php` against `ResolverTest.php`; test and commit the account directory; then `World` builder, `Communicator`, drivers, the dispatcher, the API, T2's screens, verification, live rollout, the Gujarati documents. Still open from Phase 1: the classification table and the look-only browser pass.

## 11. Log, 15 Dec 2026 (the second day; the handover of 14 Dec is `HANDOVER-COMMUNICATION-2026-12-14.md`)

Every line is `verified` by a run of mine unless it says otherwise. Commits are on `Milan-2` (hp_erp) and `milan1` (g2gv0); **nothing is pushed or deployed; live (db3) is untouched.**

- **Step 0 (state check):** hp_erp and g2gv0 were exactly as the handover said; only the Workflows session had committed (docs); dev database: six empty tables, migration batches 531 and 532 (`com_state_check.php`). The 20-file baseline reproduced: OK, 192 tests, 986 assertions.
- **T3a reviewed and committed (`2b97aee6`):** every diff read; the two deliberate breakages T3a never ran were run while holding the PHPUnit lock: H1 (fall back to any organisation's SMS row) turned the tenant-isolation test red, H3 (guard not asked) turned both tester-guard tests red; files restored byte for byte. `authController.php`: only my two hunks are in the commit; the other session's audit-log hunks stay in the working file.
- **T1's finished classes committed (`e7010f7f`); templates group fixed and committed (`25ffa077`):** the WhatsApp `{{1}}` defect is fixed (WhatsApp bodies are checked by `WhatsappParams`, not by the placeholder rules), first `TemplatesTest` (5 tests).
- **Resolver written and committed (`50912440`):** T1's `ResolverTest` passed 11 tests / 287 assertions on the first run, none of its expectations changed.
- **Account directory committed (`a1fcd8f8`)**, 5 tests; **a real design defect found by the send-path test and fixed (`4727b3e1`):** one failed send marked the account "needs attention", the resolver then refused every later message (even the retry) as "not ready", so nothing could ever succeed to clear it. The resolver now sees the saved configuration's state; a failed attempt changes only the words.
- **Communicator, three drivers, delivery clock (`4727b3e1`):** exactly-once by the UNIQUE key, claim by compare-and-set, re-check at send time, accepted never "delivered", retry 2 / 10 / 60 minutes for at most four tries, a timeout after the request is `unknown` and never retried, sweep of expired and orphaned rows, heartbeat. `SendContext` makes the seam stand back from recording (no second row) while it still enforces the floor. `SmtpDriver` added to the send-site baseline on purpose.
- **WhatsApp status hook (`e9ee9c61`)**; **delivery clock registered (`416d2dbe`)** in `routes/console.php`, `config/platform_services.php` (only my block: another session's `auto_decisions_enabled` block stays uncommitted) and `SchedulerHardeningTest`; **Workflows provider (`df704a15`)** with `REQUEST-TO-WORKFLOWS-SESSION.md` for the two changes only that session can make.
- **Proof:** one run of 259 tests / 1773 assertions OK (Communication, scheduler, the existing mail, SMS and WhatsApp tests). Mutation proof, each RED and each file restored byte for byte, run while holding the lock: floor never holds, required-type bypass, sandbox sends to anybody, WhatsApp defect, MailSeam floor, ledger duplicate catch; send-time re-check skipped, permanent refusal retried, seam records inside a Communicator send, mail valve ignored, one failure locks the account, expiry sweep inverted, SMS stand-back removed.
- **Contract:** `CONTRACT.md` 9b answers T2's fourteen questions (the clock sentence, `state_label`, caps and quiet shapes, template compliance fields, envelopes, 409 for a mandatory type, per-recipient explain).
- **Agents:** T4 (API controllers and routes, brief `briefs/T4-api.md`) and T2 (front end, brief updated) launched; their reports are `agent-read` until I check two claims each.
- **Not done / open:** two PHP processes racing for one message on a real database (needs the dev MariaDB); the API and screens; D15 (rights row) awaits the owner; `.env.example` keys; Google send driver; classification table and look-only browser pass; live rollout of the migrations; Gujarati documents. **Defect to remember:** no registered message type offers SMS or WhatsApp yet, so those channels cannot be configured on any type until the owner supplies gateway details and approved templates.
