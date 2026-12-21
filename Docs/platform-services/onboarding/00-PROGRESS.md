# Platform Services > Onboarding: progress file

Read this first when you resume. It is the source of truth, not the chat. Updated after every significant step.
Last updated: 2026-12-21 (Phase 0, before any code).

## 1. Original requirements (owner, 21 Dec 2026, summarised without loss)

1. Review K12 onboarding in `C:\Users\MILAN\Downloads\next_lms_erp` and `C:\Users\MILAN\Downloads\lms_k12`; use as a reference, do not copy blindly.
2. Build an organisation + individual-user onboarding system that adapts to organisation, role, assigned modules, permissions, module configuration. Users must never see onboarding for modules/features they cannot access. No unnecessary hardcoded configuration.
3. Centralised: an "Onboarding" menu under Platform Services (nine-grid). Decentralised: module onboarding inside the down-arrow strip. One system, one data set, one permission model, no per-module duplicates. Remove the obsolete "Integrations" entry from the decentralised dropdown without losing useful functionality.
4. Research enterprise SaaS onboarding practice and the best Claude Code design skills; use them; use the owner-approved Unslop skill (github.com/heydamir/unslop); follow the product's own design system.
5. Human-centred design: where to start, what to configure, what is done, what is pending, how to act, what next. Compact, professional, interactive, non-technical; no prototype; production-ready.
6. Independently determine the architecture (frontend, backend, APIs, DB, progress, permissions, module integration). Adapt when: new organisation; new employee; role/permission change; new module assigned; steps already done. Progress reflects actual completed actions. No temporary fixes, no duplicates, no workarounds.
7. Other sessions are working in parallel: check git status, do not overwrite. Test the full experience through the real frontend for different organisations, roles, modules; verify progress saves, permissions are respected, central and decentral stay consistent. Do not claim anything unverified.
8. Finish with a simple Gujarati explanation: how it works, what was built, how the owner can test it through the real screens.
9. Execution rules (11): plan first; consistent quality; a progress document; context preservation; resumable; no hallucination; parallel agents with clear boundaries; efficient targeted testing; no shortcuts; continue until done; final completion report.
10. Owner's template (answered in the plan): 4 questions (what a top professional would add; rawest material; methods and tools; independent validators), then a sharper prompt.

## 2. Owner decisions (21 Dec 2026)

- Name clash: the new feature takes "Onboarding". The HR tile (registry `platform.onboarding`, Talent hiring screen) is **removed from the nine-grid**. The HR screen and its sidebar row stay.
- Integrations: remove the pill **and delete the page**. Safety gate first (Phase 0 step 4). Credentials table and runtime consumers are NOT removed. Own commit.
- Plan file: `C:\Users\MILAN\.claude\plans\pasted-content-id-5352-i-want-replicated-naur.md` (approved).

## 3. Phases and status

| Phase | What | Status |
|---|---|---|
| 0.1 | progress file + CONTRACT.md | done (this file, CONTRACT.md) |
| 0.2 | git/ports/migrations re-check | done: hp_erp Milan-2, g2gv0 milan1, many other-session edits; ports 8070/3070 free; newest migration `2027_01_20_090200_...`; docs folder `Docs/platform-services/onboarding/`. **Sentinel ids 99501-99504 and 99601-99606, 99610 are TAKEN by other sessions on dev; mine are 99701 (org A) and the id the real TenantProvisioner returns for org B (dev's next id follows 99610)** |
| 0.3 | read unslop, impeccable onboard, NextStepsService, MenuRight, platform.php | done |
| 0.4 | Integrations safety gate | done, PASS with conditions (section 9) |
| 1 | Track B backend engine | DONE 21 Dec, my own re-run: 119 tests / 2008 assertions green. **Re-opened 21 Dec 13:30: ancestor-chain rule missing (issue 6), fix in progress** |
| 2 | Track C catalogue | DONE 21 Dec, reviewed by me (copy read, 61 steps in 8 journeys) |
| 3 | Track F frontend | launched 21 Dec (agent running) |
| 3b | Track F frontend | DONE 21 Dec (94 onboarding-guide tests + 103 related green; no browser claim by F). My first real-browser look 21 Dec: page renders, 0 console errors, 0 failed requests; copy issue found ("Found 0 of 1" for a fields proof) -> sent to Track B |
| 4 | Absorb NextStepsService + wizard status (parity gate) | Track A launched 21 Dec ~14:00 IST |
| 5 | Delete Integrations page (after gate) | Track I launched 21 Dec ~14:00 IST |
| 6 | Independent verification (oracles, refusal matrix, mutation, browser, axe) | pending |
| 7 | Design ledger, final report, Gujarati guide + test script | pending |

## 4. Key technical decisions

- Definitions in code (typed catalogue, one file per journey), state in one new table `g2g_onboarding_state`. Progress derived at request time from real rows.
- One visibility rule (CONTRACT section 2): menu row visible to tenant + right held + role in audience. Nothing about hidden steps leaks.
- Org steps are shared (state `user_id = 0`), user steps are per person.
- New API namespace `/api/platform/onboarding/*` (the `/api/onboarding/*` namespace belongs to Talent and next-steps).
- Audit module key `getting_started` (not `onboarding`).
- People tab gated by a hidden row `/platform-services/onboarding`, Administrator only by default.
- Dev DB only. Live / db3 only on the owner's word, rehearsed first (DB-RULES).
- Lead commits via a private index (`feedback-shared-index-private-commit`), stage by exact path; no push; no new branches.

## 5. Files (filled as work lands)

Lead (verification tooling, `Docs/platform-services/onboarding/_evidence/lead/`):
- `lead_probe_dev.php` read-only probe (source profiles, CRM menu rows, taken sentinel ids)
- `onb_sentinel_seed.php` / `onb_sentinel_cleanup.php`: organisation A 99701 (mature: admin, HR, salesperson with CRM rights, employee, no-rights, switched-off, no-role) and organisation B from the REAL `TenantProvisioner` (nine roles, 26 default rights rows, blank profile; plus a new HR manager and employee). **Trial-run 21 Dec: seed OK (10 people, tokens, 482 rights rows copied), cleanup OK (removed exactly those rows: 2 orgs, 14 profiles, 10 users, 482 rights, 34 graph-outbox rows, 1 client); other sessions' sentinel orgs 99501-99504 / 99601-99606 / 99610 untouched [verified].** Finding: `tbluser.user_profile_id` is NOT NULL on dev, so "no role" = profile 0.
- Dev facts: sidebar oracle endpoint = `GET /user/ajax_sidebar_menu_g2g`; best real source profiles for rights copies: administrator 19, hr_manager 2.

Tracks (filled in when each reports): B backend, C catalogue, F frontend.

## 6. Issues found and how they were solved

| # | Issue | Status |
|---|---|---|
| 1 | Name "Onboarding" already used by HR hiring tile (registry `platform.onboarding`) | resolved by owner decision |
| 2 | Launcher shows own-route tiles only when `isRealScreen`; for own routes it is false (`use-platform-destination.ts:57-59`) | to fix in Track F |
| 3 | Launcher test fixture is stale (still lists Integrations, does not import the real registry) | to fix in Track F |
| 4 | Three help texts still say "Platform Services -> Integrations" | Phase 5 |
| 5 | Other sessions use the same sentinel id space: "AU MODULE" seeded tenants 99701/99702 one minute after my first seed and DELETED my organisation A rows (my cleanup would have deleted THEIRS). | Fixed in my tooling: org ids are auto-assigned, cleanup only touches a tenant whose school_setup name still starts "ONB TEST ORG", manifest written at once. Nothing of theirs was touched (my stale deletes affected 0 rows). |
| 6 | **Engine showed steps the product's own sidebar hides**: the gate checked the leaf row but not its ancestors (examples: crm.ticket when the Support root is stamped to tenant 6 only; competency steps for a brand-new org whose default rights give leaves but not the module root; organization.centers + competency.readiness for an HR profile). Found by my sidebar oracle (P1) over real HTTP; the rights-SQL oracle (P2) agreed with the engine because both implemented the same leaf-only reading. | Track B resumed to add the ancestor-chain rule (status 1, tenant-visible, view right on EVERY ancestor; hidden anchors exempt) with tests + mutation. Open. |
| 7 | A brand-new organisation's administrator has NO People right (403): the hidden management row was granted only to Administrator profiles that existed when the migration ran. Same as every other Platform Services row; the admin can grant it in Role & Permissions. | Documented; verified in the lifecycle pass (grant through the real endpoint, then 200). Possible follow-up: seed it for new organisations in TenantProvisioner (not done; DEFAULT_MENU_RIGHTS uses host-specific ids). |
| 8 | `onboarding:verify-catalogue` and the integrity test do not check ancestors | follows issue 6 |

## 7. Testing and verification results

- [verified 21 Dec] `tests/Unit/Onboarding` + `tests/Feature/Onboarding` via the lock script: OK (119 tests, 2008 assertions), my own run, same as Track B's report.
- [verified 21 Dec, real HTTP on my own server 8070, dev DB] `_evidence/lead/oracle-run1.txt` (partial, A's tokens died when another session took over its id): for B-org and for A-org before it died: P2 (rights SQL) exact-set equal for every person; hidden journeys answer 404 with no step data; overview numbers agree with step lists; D (data) 4/4 for org B; attack matrix: no/made-up token 401, People 403 for everyone without the right, bad `seen` body 422, unknown step 404, cross-org names never listed. P1 (sidebar) found issue 6.
- Not yet done: Phase 6 re-run after the fix, lifecycle (grant/revoke/real action/new employee/skip persistence), real-browser pass, axe, 390 px, Gujarati script.

## 9. Integrations safety gate (Phase 0.4, read in source, 21 Dec 2026)

Source of the provider list: `config/platform_services.php` `integrations` (lines ~733-847). Page = `g2gv0/app/platform-services/integration/page.tsx`, API = `IntegrationController` (routes `routes/platform.php:273-276`).

| Connection | What the Integrations page offered | Where it lives otherwise | Lost by deleting the page? |
|---|---|---|---|
| Gemini, n8n, FCM | read-only status of an environment flag (`kind: readonly_env`); nothing to edit | Task Management > Integrations sidebar screen (`hooks/content-map-m6.ts:43`, `/integrations` route with `task.permission`) | no editable function lost [R] |
| Google Calendar | "not configured" stub (`oauth_stub`) | not needed | nothing [R] |
| LMS partners | summary + link (`crud_existing`) to LMS Administration & Governance | that screen has the real create/edit/delete (`/lms/governance/integrations`) | nothing [R] |
| SMTP, SMS gateway, WhatsApp | full credential editor + test (`credential`) | Communication > Accounts: `POST/PUT/DELETE /accounts`, `/accounts/{key}/test` (`routes/communication.php:43-70`); `AccountWriter` writes the same vault and legacy rows as `IntegrationController::upsert` | no [R] (the browser check of Accounts save is Phase 6) |
| Outbound webhook | credential form + signed test POST | none | **editor lost.** No runtime consumer found: the only code that names `'webhook'` as a vault provider is `IntegrationController` and `WebhookIntegrationTester` [R, grep of app/]. Stored rows would stay as orphan data [I] |

Conditions for Phase 5:
- Delete: `IntegrationController` + the four routes, the FE page `app/platform-services/integration`, `lib/platform/integrations.ts`, the redirect `app/integration/page.tsx`, the `integration` registry entry, `WebhookIntegrationTester` (after confirming nothing else uses it), the `webhook` provider entry in config.
- KEEP: the vault table `g2g_integration_credentials`, `SmtpIntegrationTester` / `SmsIntegrationTester` / `WhatsappIntegrationTester` / `IntegrationTester` (shared with `AccountTester` / `AccountWriter`, `DeliveryController`, `CrmSmsController`), `TenantSmsGateway`, `TenantWhatsappCloud`.
- Review before deleting: `tests/Unit/Communication/SendSiteBaselineScanTest.php` and `tests/Feature/ComFixTesterGuardTest.php` (both name `IntegrationController`), `IntegrationStatusDetector` (+ its test, its link to `/platform-services/integration`), `AccountDirectory.php:114-135` "Other connections" line and `accounts-tab.tsx:324-336` (it describes connections that "stay visible" for the Integrations page), `coverage-registry.ts:203`, `domains.ts:268,401`.
- Re-point the three help texts that say "Platform Services -> Integrations": `send-report-dialog.tsx:270,283`, `ReportDeliveryService.php:304`, `CrmSmsController.php:199`.
- **To tell the owner:** the outbound-webhook credential form is the one editor that disappears; nothing in the product sends to it. He can overrule and keep a small editor.

## 10. Environment notes for whoever resumes

- Next 16 allows ONE `next dev` per folder: another session runs it on port 3000 (and restarts it). Do not start another; use `http://localhost:3000` (never 127.0.0.1) with `ONB_WEB=http://localhost:3000`. First compile of a new page can take minutes when RAM is short (free RAM was ~700 MB of 16 GB).
- My API server: `php artisan serve --host=127.0.0.1 --port=8070` (single-threaded; run probes one at a time). The browser lib re-routes requests to 127.0.0.1:8000 to 8070.
- Seed: `php Docs/platform-services/onboarding/_evidence/lead/onb_sentinel_seed.php <session.json outside repo>`; clean: `onb_sentinel_cleanup.php`. Oracle: `onb_oracle.php <session.json> http://127.0.0.1:8070`. Browser: `onb_pass_*.cjs` with ONB_SESSION / ONB_WEB / ONB_API_PORT.
- Commit by exact hunk: registry.ts, gtg-platform-services-launcher.tsx, icons.tsx, access-links.ts (and routes/platform.php, config/audit.php, config/platform_services.php, MenuRight.php) carry OTHER sessions' uncommitted hunks.

## 8. Resume instructions

1. Read this file, then `CONTRACT.md`, then the plan file above.
2. `git status` on both repos; other sessions' edits are not yours.
3. Continue at the first phase not marked done.
