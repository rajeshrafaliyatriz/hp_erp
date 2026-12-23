# Platform Services > Onboarding: progress file

Read this first when you resume. It is the source of truth, not the chat. Updated after every significant step.
Last updated: 2026-12-21 evening: BUILT, VERIFIED ON DEV, COMMITTED (hp_erp 72ea90cb2 on Milan-2, g2gv0 a82722d5 on milan1). MIGRATIONS RUN ON db3 = live on 21 Dec 2026 (owner's go; section 11). Pushing and the pull requests follow (section 11).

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
| 0 | progress file, CONTRACT, git/ports check, skills read, Integrations safety gate | DONE (gate: PASS with conditions, section 9) |
| 1 | Track B backend engine | DONE. Re-opened for the parent-chain rule (issue 6), the `fields` wording, the zero rule, readiness (issue 9), `statusesFor`; 60 of 60 mutations caught |
| 2 | Track C catalogue (61 steps, 8 journeys) | DONE, reviewed by me |
| 3 | Track F frontend | DONE; browser-verified by me; default tab and "Found" line changed after my first look |
| 4 | Absorb NextStepsService (dashboard checklist) | DONE through the engine (Track A + B), parity over 72 real viewers; `/api/organization/setup-status` deliberately left (issue 10) |
| 5 | Delete the Integrations page | DONE (Track I), after the gate |
| 6 | Independent verification | DONE on dev (section 7) |
| 7 | Design ledger, Gujarati report and test script, handover | DONE (`DESIGN-LEDGER.md`, `01-REPORT-GUJARATI.md`, `03-USER-GUIDE-GUJARATI.md`, `HANDOVER-ONBOARDING-2026-12-21.md`) |
| 8 | Commits | hp_erp `72ea90cb2` (249 paths), g2gv0 `a82722d5` (47 paths); the exact tree of g2gv0 was verified in a scratch checkout before the branch moved |
| 9 | Live / db3 migrations | DONE 21 Dec 2026 on the owner's go (section 11) |
| open | a first-time-user test; the owner's decision on the setup wizard; deploying the merged code | not done (owner) |

## 4. Key technical decisions

- Definitions in code (typed catalogue, one file per journey), state in one new table `g2g_onboarding_state`. Progress derived at request time from real rows.
- One visibility rule (CONTRACT section 2): menu row visible to tenant + right held + role in audience. Nothing about hidden steps leaks.
- Org steps are shared (state `user_id = 0`), user steps are per person.
- New API namespace `/api/platform/onboarding/*` (the `/api/onboarding/*` namespace belongs to Talent and next-steps).
- Audit module key `getting_started` (not `onboarding`).
- People tab gated by a hidden row `/platform-services/onboarding`, Administrator only by default.
- Dev DB only. Live / db3 only on the owner's word, rehearsed first (DB-RULES).
- Lead commits via a private index (`feedback-shared-index-private-commit`), stage by exact path; no push; no new branches.

## 5. Files

- hp_erp: `app/Domain/Onboarding/**` (Catalogue, Proof, Visibility, State, Engine, Errors, Viewer, OnboardingService), `app/Http/Controllers/Platform/OnboardingController.php`, `app/Console/Commands/OnboardingVerifyCatalogue.php`, `app/Domain/Audit/Catalogue/GettingStarted.php`, two migrations `2027_01_20_100000_...`, `2027_01_20_100100_...`, `routes/platform.php`, `app/Support/MenuRight.php` (`allowed()`), `config/audit.php` (one line), `app/Services/Onboarding/NextStepsService.php` (adapter), tests in `tests/Unit/Onboarding`, `tests/Feature/Onboarding`, docs and evidence here.
- g2gv0: `app/platform-services/onboarding/page.tsx`, `components/domain/onboarding-guide/*`, `services/onboarding-guide/*`, `lib/onboarding-guide/*`, registry / launcher / icons / access-links, the two shells (return bar), `components/domain/onboarding/next-steps-panel.tsx` (one link), tests.
- **Files of the Integrations removal (to revert by file if ever needed):** hp_erp `IntegrationController.php`, `WebhookIntegrationTester.php`, the `/integrations` block of `routes/platform.php`, the `webhook` provider in `config/platform_services.php`, the guard row in `config/fields.php`, `tests/Feature/PlatformIntegrationsRoutesGoneTest.php`, the re-pointed help texts (`ReportDeliveryService`, `CrmSmsController`, `ReportMobileSender`, `TenantWhatsappCloud`); g2gv0 `app/platform-services/integration/page.tsx`, `lib/platform/integrations.ts`, `app/integration/page.tsx`, the `integration` registry entry and icon, `lib/platform/integrations-removed.test.ts`, the re-pointed help texts.
- Lead tooling (`_evidence/lead/`): `onb_sentinel_seed.php`, `onb_sentinel_cleanup.php` (name-guarded), `onb_oracle.php`, `onb_lifecycle.php`, `onb_browser_lib.cjs`, `onb_pass_2_journeys.cjs`, results `oracle-run*.txt`, `lifecycle-run*.txt`, `browser-*.txt`.
- Dev facts: sidebar oracle endpoint `GET /user/ajax_sidebar_menu_g2g`; `tbluser.user_profile_id` is NOT NULL on dev, so "no role" = profile 0; sentinel organisation ids are auto-assigned (other sessions use the 995xx to 998xx range).

## 6. Issues found and how they were solved

| # | Issue | Status |
|---|---|---|
| 1 | Name "Onboarding" already used by HR hiring tile (registry `platform.onboarding`) | resolved by owner decision |
| 2 | Launcher shows own-route tiles only when `isRealScreen`; for own routes it is false (`use-platform-destination.ts:57-59`) | FIXED: the `onboarding` case returns true |
| 3 | Launcher test fixture is stale (still lists Integrations, does not import the real registry) | FIXED: derived from the real registry |
| 4 | Three help texts still say "Platform Services -> Integrations" | FIXED (five found and re-pointed) |
| 5 | Other sessions use the same sentinel id space: "AU MODULE" seeded tenants 99701/99702 one minute after my first seed and DELETED my organisation A rows (my cleanup would have deleted THEIRS). | Fixed in my tooling: org ids are auto-assigned, cleanup only touches a tenant whose school_setup name still starts "ONB TEST ORG", manifest written at once. Nothing of theirs was touched (my stale deletes affected 0 rows). |
| 6 | **Engine showed steps the product's own sidebar hides**: the gate checked the leaf row but not its ancestors (examples: crm.ticket when the Support root is stamped to tenant 6 only; competency steps for a brand-new org whose default rights give leaves but not the module root; organization.centers + competency.readiness for an HR profile). Found by my sidebar oracle (P1) over real HTTP; the rights-SQL oracle (P2) agreed with the engine because both implemented the same leaf-only reading. | Track B resumed to add the ancestor-chain rule (status 1, tenant-visible, view right on EVERY ancestor; hidden anchors exempt) with tests + mutation. FIXED and re-verified by my oracle (0 failures). |
| 7 | A brand-new organisation's administrator had NO People right (403): the hidden management row was granted only to Administrator profiles that existed when the migration ran. | **FIXED 21 Dec 2026 (pre-merge pass):** `OnboardingProvisionRights` + a three-line hunk in `TenantProvisioner::seedMenuRights`, the same pattern the Field settings and Master Setup streams use; `tests/Feature/Onboarding/OnboardingProvisionRightsTest.php` (6 tests, 3 mutations caught). Organisations created BEFORE the code is deployed but after the live migration (none known on 21 Dec) would still need the grant in Role & Permissions. |
| 8 | `onboarding:verify-catalogue` and the integrity test do not check ancestors | Not done: they check links and columns; the ancestor rule is covered by `MenuChainTest` and the sidebar oracle. Follow-up if wanted |
| 9 | `competency.readiness` could never become done in an organisation with no readiness rows (a nightly job writes them), so the dashboard would nag for nothing. Found by Track A's parity run | FIXED: no rows = done (as the old checklist said) |
| 10 | `/api/organization/setup-status` and the setup wizard are a different concept (one-time actions, `cin` rule, choose modules) | LEFT UNTOUCHED with evidence (`_evidence/a/a_setup_status_parity-output.txt`); owner decision |
| 11 | "Found 0 of 1" under a step that proves filled fields (found in the first real-browser look) | FIXED: no line at zero, a count only before a count, a sentence as written ("Still blank: registered address") |
| 12 | The page opened on My start for an administrator | FIXED: Organisation setup is the first tab for anyone who has it |
| 13 | Another session ("AU MODULE") reused my fixed test ids and deleted my rows | FIXED in my tooling (see 5) |
| 14 | Desktop `PageTabs` tabs are 38 px tall (shared scaffold, another session's uncommitted edits) | OPEN, noted: the 40 px house rule is for a phone and holds at 390 px |
| 15 | For a person with no role the PRODUCT's own menu calls answer 400 / 403 | Not ours; the guide shows its plain sentence |
| 16 | **CI-only failure found after the push.** The pull request's PHPUnit run (GitHub, Linux) showed 5 more errors than the runs before it: `CatalogueIntegrityTest` read its snapshot files through `Docs/...`, but git tracks the onboarding documents under BOTH spellings (`Docs/` for the top-level documents, `docs/` for most evidence) and Linux treats them as two folders. Windows hid it. | FIXED: the test now finds each file under whichever spelling exists (`CatalogueIntegrityTest::docs()`), verified against the paths git tracks. The same PHPUnit run still dies at about 45% of 12,000+ tests on PHP's 300-second limit, as it does on `main` and did on `Milan-2` before my push (25 F / 10 E now, 23 F / 5 E before, 26 F / 5 E on `main`), so CI cannot show the result; my own suites pass locally (860 tests). |
| 17 | The GitHub `Backend` run could never finish (killed at about 45% on `Maximum execution time of 300 seconds exceeded`, on `main` too): `@set_time_limit(300)` in Signals code starts a countdown that no test resets | **FIXED in the shared test base class** (`tests/TestCase.php::setUp` resets the limit before each test). Proved locally with a throwaway probe: before, 12 of 19 tests started with 300; after, all 19 start with 0. |

## 7. Testing and verification results (all on dev; live and db3 untouched)

- **Backend PHPUnit** through the lock script: Onboarding Unit + Feature, Audit, ScreenAccess, the dashboard checklist tests, Communication, Fields, Intelligence/Platform: see `final_phpunit` result in the section below. Earlier: 255 tests / 4217 assertions for the four suites; mutation: 60 of 60 caught, 60 of 60 restored with matching sha256 (`_evidence/b/mutation/RESULTS.md`).
- **Independent oracle over real HTTP** (`_evidence/lead/oracle-run5-final-engine.txt`): 0 failures. Three oracles that do not use the engine's decision code agree for every test person: the product's sidebar endpoint, hand-written rights SQL including the parent chain, and an attack matrix (no token / made-up token 401; People 403 without the right; hidden journeys 404 with no step data; unknown and hidden steps answer alike; a switched-off account 401; another organisation's people never listed).
- **Lifecycle pass** (`lifecycle-run3.txt`): 0 failures. A screen granted alone stays hidden until its parents are open; a real department created and deleted flips the step with nothing stored; a new employee gets exactly their profile's steps and not a colleague's "seen"; skip / reopen shared across two administrators with one audit row each (idempotent); a personal acknowledgement stays personal; People granted through the real Role & Permissions save, then revoked; a module switched on and off through the real endpoint.
- **Real browser** (`browser-run2-full-log.txt`, `browser-rerun-S1/S4/S5.txt`): 8 scenarios, all pass after fixing the script's own mistakes (listed in the log history): both doors for three kinds of person, no Integrations anywhere, pinned vs central agree, click-through and return bar naming the step, skip / reload / reopen, a step flipping when the window is focused again, quiet states, phone width, keyboard only, axe 0 violations.
- **Dashboard checklist parity** (`_evidence/a/final.txt`, `_evidence/b/switch/`): 72 real viewers, identical lists except `readiness` for organisations with no gate rows (intended); 19 queries for an administrator (was 52 before the batched call).
- **Frontend**: 374 tests pass on exactly the committed tree in a scratch checkout; eslint clean; scoped tsc: no error in these files (9 errors in 9 other files, pre-existing: `<style jsx>` types and `LeaveTypesTab`).
- Not done: live / db3; a first-time person; the owner's own click-through (`03-USER-GUIDE-GUJARATI.md`).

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


## 11. The live run (21 Dec 2026, owner's go: "db3 live ... push ... PR without conflict")

`live` and `db3` are two names for the same database (128.199.17.97 / hp_erp, MariaDB 10.1.48, `sql_mode` NO_ENGINE_SUBSTITUTION), so one run covers both. Scripts and outputs: `_evidence/lead/onb_live_preflight.php` (`live-preflight.txt`), `onb_live_rehearsal.php` (`live-probe-show-create-table.txt`), `onb_live_smoke.php` (`live-smoke.txt`).

Order followed (DB-RULES.md "Order for every change" and "Rehearsal"):
1. **Preflight, read-only** (`live-preflight.txt`): my two migrations not recorded; no table; no row; every column the menu migration inserts exists on both tables; 25 Administrator profiles in 17 organisations would be granted; every table the catalogue reads exists on live.
2. **Backup** of the two tables the menu migration writes to, outside the repo: `D:\dev\onb-live-backup-2026-12-21` (`tblmenumaster_g2g` 297 rows, `tblgroupwise_rights_g2g` 7545 rows, sha256 in the rehearsal output).
3. **Rehearsal**: a scratch table `zz_probe_g2g_onboarding_state` with the migration's own DDL was created on live, exercised (insert; a duplicate is refused by the unique key) and dropped; the menu migration's `up()` ran INSIDE a transaction on live (all three tables InnoDB), created row + 25 grants, was repeatable (second run changed nothing) and was ROLLED BACK (counts identical afterwards).
4. **Real run**, one file at a time with `--database=live --path=`: `2027_01_20_100000_create_g2g_onboarding_state` (table created, `SHOW CREATE TABLE` as expected, 0 rows) then `2027_01_20_100100_add_onboarding_menu_row` (row id 518, status 0, parent 1, level 2; 25 grants, exactly the Administrator profiles, each view/add/edit/delete = 1). Menu rows 297 -> 298, rights rows 7545 -> 7570; every pre-existing rights row still there.
5. **After**: `php artisan onboarding:verify-catalogue --connection=live` = 61 steps, 0 problems (6 notes = the intended hidden platform rows). **Read-only engine smoke on live**: 19 real active people (organisations 1, 3, 6, 7, 13; 9 roles): the engine's steps equal the independent raw-SQL rule (parent chain included) for every one, 0 writes (`live-smoke.txt`). Query counts: an administrator's overview plus every journey plus the dashboard call is 100 to 200 queries in my script (one `journey()` per journey), and seconds only because my PC reaches the database over the network; the app server is next to it.
6. Logged in `docs/agentic-crm/DB-CHANGELOG.md`, rows 134 and 135.
7. Not done: nothing in the PRODUCTION app uses this yet. The code reaches production only when the pull requests are merged and deployed; the live tables and the row are in place for it.


## 12. Pre-merge pass (21 Dec 2026, "complete all the work, then I will merge")

- New organisations: the People right is seeded for the Administrator (issue 7).
- CI: the 300-second countdown is reset before every test (issue 17); the GitHub run can now run to the end, which also means it will show the failures of OTHER work streams that the cut-off used to hide. Read its F/E list against `main` before blaming a commit.
- Left on purpose: the setup wizard (owner decision), the 38 px desktop tabs (shared `PageTabs`), the first-time-user test (needs people), deploying the merged code.


## 13. K12 design alignment (23 Dec 2026)

- Owner direction: the Onboarding screen should look like the K12 project's onboarding; everything else stays and onboarding must keep working properly.
- Done: new components `module-cards`, `journey-ribbon`, `journey-finish`, `step-drawer`, `onboarding-ui` in `g2gv0/components/domain/onboarding-guide/`; the journey view, the screen, the People tab and the return bar restyled; the old `step-row`, `step-mark`, `module-list` removed. No backend, API or contract change.
- Verified: lint clean; TypeScript: no error in these files; 29 real-browser checks incl. axe (see DESIGN-LEDGER.md, section "23 Dec 2026"). Unit tests rewritten for the new layout (see the commit).
- The earlier direction (quiet checklist) is superseded for what is drawn; the ledger keeps both.
- Colours: the K12 violet was dropped on the owner's word (23 Dec): the screen uses the product's own blue; the ribbon turns are a deeper navy.
- Seen on the real backend (real login, admin and Employee accounts, dev database): see DESIGN-LEDGER.md. All 8 journeys fit at 1280 and 1024 px with the real sidebar; the return bar and the way back work on the real Centers screen. Skip / Mark as done / Reopen were not pressed on real data.
