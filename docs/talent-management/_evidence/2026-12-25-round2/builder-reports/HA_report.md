# HA report: Talent > Administration slimmed to Hiring team + Templates (25 Dec 2026, builder H-A)

Time used: about 32 minutes of the 45. No git write command, no migrate, no browser, no agent started. None of the other session's uncommitted files was opened for edit. The only shared file I touched is `routes/api.php` (three exact-string hunks, below).

## What changed (file:line)

### Front end (`C:\Users\MILAN\Downloads\g2gv0`)
- `components/domain/talent/administration/admin-center.tsx` rewritten (883 lines to 75, CRLF, 0 bare LF checked with Python bytes). Heading "Administration" (:44-47), description "Manage who is on the hiring team and the offer letter templates.", the shared `PageTabs` (`role="tablist"`, `aria-selected`, arrow keys, Home and End, roving tabindex; the same strip as Recruitment, `idPrefix="adm"`), one `role="tabpanel"` named by the open tab, body `activeTab === 'templates' ? ( <OfferTemplatesPanel /> ) : ( <HiringTeamPanel /> )` (:63-68). `?tab=hiring-team|templates` is read ONCE as the initial state (`readTab`; an unknown or missing value gives `hiring-team`); choosing a tab sets the state and calls `router.replace(..., { scroll: false })` with `writeTab` (the default tab takes `?tab=` out of the address, other query parts are kept). Opening a link writes nothing to the address. No page-level refusal, no summary strip, no Audit Logs button, no Sheet.
- Deleted: `components/domain/talent/administration/admin-data.ts`, `services/talent/admin-service.ts` (grep first: only `admin-center.tsx` imported them; `services/talent/index.ts` does not re-export them; the "admin-services" hits in docs are the K12 `lms_k12/app/admin-services` paths).
- Kept untouched: `hiring-team-panel.tsx`, all `offer-templates-*` files, `services/talent/hiring-team.ts`, `index.ts`, `hooks/content-map-m3.ts`.
- `lib/talent/offer-templates-source.test.ts:87-90`: the two "not available yet" assertions are now `doesNotMatch`; the two `OfferTemplatesPanel` assertions (:82-83) are unchanged and still pass.
- NEW `lib/talent/finish-r2-admin-center.test.tsx` (12 tests): one `h1` "Administration" and the description; exactly two tabs, Hiring team selected; one tab list named "Administration sections"; the panel is named by the open tab; `?tab=hiring-team` and `?tab=templates` (the roster is not requested on Templates and the templates are not requested on Hiring team; opening a link writes nothing); eight unknown addresses (`tab=workflows`, `audit`, `integrations`, `configuration`, `Templates`, `tab=`, `tab`, `other=1`) fall back to Hiring team; choosing Templates writes `?tab=templates` (plus a source pin on `{ scroll: false }`, because the stand-in router drops the options); choosing Hiring team takes `?tab=` out and keeps `view=compact`; ArrowRight, ArrowLeft, Home and End move selection and focus; none of Workflows, Integrations, Configuration, Audit, Governance, "Active workflows", "User roles", "not available yet" appears on either tab, and there is no Audit or Workflow button or dialog; no call to `/talent/admin/workflows` or `/talent/admin/audit-logs` from either tab; the two dead files are gone and the two shared files stay; a 403 on the templates or on the roster keeps the heading and both tabs (and the other tab still opens).
- Docs (front end repo): `docs/client-presentation/content/g2g/part-talent.json` (the `talent-administration` sheet rewritten for the two tabs, `data: live`, all evidence paths exist, owner notes rewritten); `_private/claims-talent.md` (the `talent-administration` rows summary to data, and the roles row); `_private/not-built-talent.md` section B rewritten (the Templates tab IS built now, Integrations and Configuration are gone); `tour-talent.json` (CRLF kept): the tour card tagline (:191) now "Hiring team and offer letter templates.", plus three stale presenter lines the brief did not list but that said the same thing (:266 "Administration tabs Templates, Integrations and Configuration (not built)", :277 "Held out: Administration tabs ...", :279 "... and the audit trail are readable by any signed-in user"); `docs/client-presentation/g2g-atlas-notes.json`, `lib/client-presentation/generated/g2g/atlas.json` (:1778 sheet, :2057 tour card) and `atlas-presenter.json` REGENERATED (see "Atlas generation" below).

### Back end (`C:\Users\MILAN\Downloads\hp_erp`)
- Deleted `app/Http/Controllers/Api/Talent/AdminWorkflowController.php`. Re-grep before deleting (app, config, database, routes, tests, bootstrap, resources, plus docs and the front end services): only `routes/api.php` and `tests/Feature/TalentAdministrationRouteSecurityTest.php` used it; `tests/Unit/Audit/AuditScopeTest.php:194` names `Api\Talent\AdminWorkflowController@store` as a plain STRING for a module-classification check (no class needed; that test still passes); the rest are history docs and evidence JSON (left).
- `routes/api.php`: import removed (:66), stale note rewritten (:3159-3164), the three `subject:hr_elevated` GET routes with their comment blocks removed (:3166 on), the offer-templates comment reworded so it stays true. Exact OLD and NEW text below. I did not touch the offer-templates routes or the hiring-team routes.
- `app/Http/Controllers/Api/Talent/Concerns/ResolvesTalentContext.php`: dropped `talentPaging`, `talentEmployeeDirectory`, `talentInitialsOf`, `talentDateLabel` (grep over app, tests and routes shows no other caller; the trait keeps its three other users OfferTemplateController, TalentAssessmentController, TalentDashboardController; the `DB` and `Request` imports are still used).
- `tests/Feature/TalentAdministrationRouteSecurityTest.php` (CRLF kept): the block that matched the three removed routes (`match()` would throw) is repointed at the three remaining Administration READ routes (`GET /api/talent/admin/offer-templates`, `/placeholders`, `/12`), so its `subject:hr_elevated` and tier-membership assertions still run; class docblock updated. The offboarding test (:37-50 in the old file; the brief called it "the offer-templates part") is unchanged.
- NEW `tests/Feature/TalentAdminWorkflowRoutesGoneTest.php` (4 tests; pattern `CrmAutomationRulesRoutesGoneTest`, real tokens through `TeamScopeWorldTestCase`): `route:list --json` holds none of `api/talent/admin/workflows*` and `api/talent/admin/audit-logs`; no route points at `AdminWorkflowController` and its file is gone; an ADMINISTRATOR token gets 404 on `/talent/admin/workflows`, `/workflows/wf-12`, `/workflows/12`, `/audit-logs`; the offer-templates (8), hiring-team (4) and talent dashboard (2) routes are still routed.
- `app/Domain/AI/Examples/Sources/TalentSources.php:584`: purpose now "Manage who is on the hiring team and the offer letter templates." (the source `talent.admin_audit_log` is left; a grep of tests for the old sentence found no pin).
- `app/Domain/Onboarding/Catalogue/Journeys/Talent.php`: `talent.hiring_team` actionLink is `self::ADMINISTRATION . '?tab=hiring-team'` (:40), `talent.offer_template` actionLink is `self::ADMINISTRATION . '?tab=templates'` (:67); both gates keep the bare menu link (`CatalogueIntegrityTest` strips the query from the action link before comparing).
- Docs: `Docs/platform-services/master-setup/PLAN-APPROVED-2026-12-21.md` MS-030 and `01-REQUIREMENTS-CHECKLIST.md` MSR-067 (:127) marked "Retired 25 Dec 2026: Administration keeps only Hiring team and Templates; configuration lives in Master Setup" (plus MSR-052 :112 now says Hiring team instead of Permissions, and MSR-065 :125 notes the controller is removed); `docs/talent-management/AUTO-SCREENING-FUTURE.md:14` now points the future switch at Master Setup; NEW `docs/talent-management/ADMINISTRATION-SLIMMED-2026-12-25.md` (what was removed, where each thing lives now, what stays, the behaviour changes). History docs, the audit-log docs and the `au_*` oracle scripts left alone.

## Behaviour changes (also in the note)
1. Executives and auditors lose the Talent-only audit tab; the central Audit Log needs the Audit right.
2. A browser tab left open on the old page gets 404 from the removed endpoints until it is reloaded.
3. Deploy the front end first, then the back end.

No database change, no migration, no row deleted. Menu row 178, its rights and the `hiring-team` rule are untouched; LMS row 85 untouched.

## routes/api.php hunks

Each OLD block occurs exactly once in HEAD's version and in the pre-wave-1 copy (checked by script), each NEW exactly once in the current file, and each OLD is gone from the current file. The long line inside hunk 3 is the file's own double-encoded box-drawing line (a UTF-8 copy of the cp1252 reading of the original box characters: bytes `C3 A2 E2 80 9D E2 82 AC` repeated, 2 units, then ` WHY THERE IS NO whereNumber HERE `, then 40 units). To rebuild the commit copy it from HEAD, do not retype it. H-B1's concurrent hunks (hiring-team and hiring-roles routes near :398-430) were present and intact after mine (I diffed the whole file against the pre-wave-1 copy: only my three hunks and theirs differ).

### Hunk 1 (the import)

OLD:

```php
use App\Http\Controllers\Api\TalentDashboardController;
use App\Http\Controllers\Api\Talent\AdminWorkflowController;
// Talent Management -> Onboarding & Employee Lifecycle Center (route block at the
```

NEW:

```php
use App\Http\Controllers\Api\TalentDashboardController;
// Talent Management -> Onboarding & Employee Lifecycle Center (route block at the
```

### Hunk 2 (the stale note)

OLD:

```php
 * The two blocks either side of this note are LIVE and deliberately kept:
 * /talent/dashboard* above, /talent/admin/workflows* below.
 */
```

NEW:

```php
 * The block above is LIVE and deliberately kept: /talent/dashboard* (the Talent
 * Dashboard). The /talent/admin/workflows* and /talent/admin/audit-logs routes
 * that used to follow this note were removed on 25 Dec 2026: Administration keeps
 * only the Hiring team and the offer letter Templates (below), and workflows and
 * the audit trail are read in Platform Services > Workflows and the central Audit Log.
 */
```

### Hunk 3 (the three routes with their comment blocks; the OLD block also holds the offer-templates comment, reworded in NEW)

OLD:

```php
// Administration & Governance: Workflows
/*
| The Administration screen's Audit Logs tab, reading the event store directly.
| No new table: g2g_event is already the append-only record, written in the same
| transaction as the change it describes, with no UPDATE or DELETE path.
*/
// Read-only governance views, so the READ tier (SubjectAuthority::HR_ELEVATED = administrator, hr_manager, hr_executive, executive, auditor) - the same tier
// Offboarding reads use in this module. AdminWorkflowController::auditLogs scopes what each of them sees through Visibility::scope. profile:admin,hr alone
// locked the auditor out while the menu still showed them the tab.
Route::middleware('subject:hr_elevated')->group(function () {
    Route::get('/talent/admin/audit-logs', [AdminWorkflowController::class, 'auditLogs']);
    Route::get('/talent/admin/workflows', [AdminWorkflowController::class, 'index']);
/*
| The detail route was never registered, so opening a workflow in Administration
| & Governance 404'd. The controller method has existed all along.
|
| â”€â”€ WHY THERE IS NO whereNumber HERE â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
|
| It had one, and that reintroduced the very 404 the line above says was fixed.
| index() hands the list PREFIXED ids - AdminWorkflowController@index builds
| 'wf-' . $w->id - so the screen requests /talent/admin/workflows/wf-12, which a
| numeric constraint refuses at the router. show() already strips the prefix
| itself, and was simply never reached. Constrained to the shape the client
| actually sends instead: wf-12 or 12, nothing else.
*/
    Route::get('/talent/admin/workflows/{id}', [AdminWorkflowController::class, 'show'])
        ->where('id', '(wf-)?[0-9]+');
});

// Administration > Templates: the offer letter templates of the organisation (build order item 2, 22 Dec 2026). Reading is the same tier as the other Administration reads
// (HR_ELEVATED: auditors and executives may look); changing a template changes what candidates receive, so writing is the record owners' (administrator, HR) only.
```

NEW:

```php
// Administration > Templates: the offer letter templates of the organisation (build order item 2, 22 Dec 2026). Reading is HR_ELEVATED (administrator, HR, executive, auditor:
// auditors and executives may look); changing a template changes what candidates receive, so writing is the record owners' (administrator, HR) only.
```

## Atlas generation (the documented generator, one deviation)
- Generator: `node scripts/client-presentation/build-atlas.mjs --deck g2g` (writes `lib/client-presentation/generated/g2g/atlas.json`, `atlas-plan.json`, `atlas-presenter.json` and `docs/client-presentation/g2g-atlas-notes.json`).
- The STOCK script exits 1 on this tree BEFORE and AFTER my change, on 15 evidence-path failures that are not Talent: `sales-customer-success` and `sales.tour.intelligence` (files the other session deleted: `gtm/customers-*.tsx`, `CustomerController.php`, `CustomerHealth.php`, `CustomerSuccessAgent.php`, `CustomerRenewalDetector.php`) and `people-guided-setup`, `people-readiness-gates`, `people.tour.intelligence` (organization setup and readiness files that are not in the tree). `--check-only` baseline: 15 failures; after my edits: the same 15, none in `talent-administration`.
- So I ran a PATCHED COPY from the scratch folder (`HA_build-atlas.patched.mjs`: absolute repo root, the `process.exit(1)` on failures disabled, outputs written to `HA\atlas-out\`). Proof that it is faithful: run on the untouched sources it reproduced all four committed generated files BYTE FOR BYTE; run after my source edits, the only differences were the Administration sheet, the Administration tour card tagline, the Talent presenter line and the Talent notes (diff reviewed). I copied the three changed outputs into the repo (`atlas.json`, `atlas-presenter.json`, `g2g-atlas-notes.json`); `atlas-plan.json` is identical and was not copied.
- Whoever fixes those 15 failures (the other session's CRM/GTM removal, the people sheets) can re-run the stock generator; it will reproduce my output for Talent.

## Commands run and results (one test process at a time)
Front end, in `C:/Users/MILAN/Downloads/g2gv0`:
- `node --import tsx --test lib/talent/finish-r2-admin-center.test.tsx` : 12 of 12 pass (the first run had one failing assertion of mine, "a refusal has no Retry": the existing OfferTemplatesPanel keeps a Retry on a refusal, pinned by its own test; I fixed my test, not the panel).
- `node --import tsx --test lib/talent/offer-templates-*.test.*` (6 files): 150 of 150.
- `node --import tsx --test lib/talent/hiring-team-custom-fields.test.tsx lib/talent/focus-return.test.tsx lib/talent/phone-layout.test.tsx` : 19 of 19.
- `node --import tsx --test lib/platform/module-scope.test.ts lib/platform/registry-onboarding.test.tsx` : 38 of 38. The brief's `lib/automation/module-scope.test.ts` does not exist; the file is `lib/platform/module-scope.test.ts`, and its pins at :186 and :226-237 still hold. `registry-onboarding.test.tsx` was read only, not edited.
- `node --import tsx --test lib/client-presentation/atlas.test.ts lib/client-presentation/decks.test.ts lib/client-presentation/public-deck.test.ts lib/client-presentation/tour.test.ts` : 42 of 42 (the tests that read the generated atlas).
- Final state: `node --import tsx --test lib/talent/finish-r2-admin-center.test.tsx lib/talent/offer-templates-source.test.ts lib/talent/hiring-team-custom-fields.test.tsx` : 26 of 26.
- `node node_modules/eslint/bin/eslint.js components/domain/talent/administration/admin-center.tsx lib/talent/finish-r2-admin-center.test.tsx lib/talent/offer-templates-source.test.ts` : clean.
- Scoped `tsc` (26 s): `node node_modules/typescript/bin/tsc -p <scratch>/HA/HA_tsconfig.scoped.json` over `admin-center.tsx`, the two test files and `hooks/content-map-m3.ts` : 0 errors. The lead's full `tsc` still has to run.

Back end, in `C:/Users/MILAN/Downloads/hp_erp`:
- `php -l` on `ResolvesTalentContext.php`, `TalentAdministrationRouteSecurityTest.php`, `TalentAdminWorkflowRoutesGoneTest.php`, `TalentSources.php`, `Journeys/Talent.php`, `routes/api.php` : no syntax errors.
- `php vendor/phpunit/phpunit/phpunit tests/Feature/TalentAdministrationRouteSecurityTest.php --no-coverage` : 2 tests, 19 assertions, OK.
- `php vendor/phpunit/phpunit/phpunit tests/Feature/TalentAdminWorkflowRoutesGoneTest.php --no-coverage` : 4 tests, 38 assertions, OK.
- `php vendor/phpunit/phpunit/phpunit tests/Unit/Onboarding/CatalogueIntegrityTest.php --no-coverage` (the real path) : 15 tests, 1144 assertions, OK.
- `php vendor/phpunit/phpunit/phpunit tests/Unit/Audit/AuditRouteDeclarationTest.php --no-coverage` : 25 tests, 100 assertions, OK.
- `php vendor/phpunit/phpunit/phpunit tests/Feature/MenuRightsEnforcementRulesTest.php --no-coverage` (the real path) : 7 tests, 275 assertions, OK.
- Extra, because the trait and the deleted class are shared: `tests/Unit/Audit/AuditScopeTest.php` 15 tests, 272 assertions OK; `tests/Feature/Talent/OfferTemplateRouteSecurityTest.php` 9 tests, 115 assertions OK.

## Not done, deviations and things to decide
1. Refusal wording and Retry on Templates: the contract (rule "Hiring team page refusal") says each panel shows "You do not have access to this." without a Retry button. `OfferTemplatesPanel` (kept untouched, as the brief says) says "You do not have access to offer letter templates. Ask an administrator for the permission." and KEEPS a Retry button; `lib/talent/offer-templates-panel.test.tsx:133-140` pins exactly that. If the lead wants the contract wording, that panel and its test have to change (not my files to touch).
2. The brief said to keep "the offer-templates part (~:37-50)" of `TalentAdministrationRouteSecurityTest`; that range is the OFFBOARDING test. I kept it, and repointed the first test at the offer-templates read routes instead of deleting it.
3. Trait helpers: dropped as asked, with no other caller at 17:57. Builder B's Results pager could still reach for `talentPaging`: re-run `grep -rn "talentPaging\|talentDateLabel\|talentInitialsOf\|talentEmployeeDirectory" app tests routes` before committing, and if B uses one, restore it from HEAD.
4. The `part-talent.json` owner note on roles describes the role-based gates of the hiring-team routes ("administrator, hr_manager, hr_executive and recruiter read; administrator, hr_manager, hr_executive change"). H-B1's `anyaccess:` gates add "or any role holding the Administration right in Roles & Permissions"; the note stays true but is incomplete once H-B1 lands: touch it up then and re-run the generator.
5. Case of the docs paths: git tracks `docs/talent-management/` in LOWERCASE (513 files) and `Docs/platform-services/master-setup/` in UPPERCASE (205 files). My new note is at `docs/talent-management/ADMINISTRATION-SLIMMED-2026-12-25.md` (the brief wrote `Docs/talent-management/...`); stage it under the lowercase name.
6. Seen and not fixed: the 15 pre-existing generator failures above; `tests/Unit/Audit/AuditScopeTest.php:194` still names the deleted controller as a string (harmless); `scripts/dead-controls.fixtures/known-positives.tsx.txt:80` mentions admin-center in a comment (a fixture, harmless); history docs (`Docs/cross-repo-audit`, `Docs/phase3`, the audit-log docs) still describe the old endpoints (history, left).

## Files created / changed / deleted
g2gv0, changed:
- components/domain/talent/administration/admin-center.tsx
- lib/talent/offer-templates-source.test.ts
- docs/client-presentation/content/g2g/part-talent.json
- docs/client-presentation/content/g2g/_private/claims-talent.md
- docs/client-presentation/content/g2g/_private/not-built-talent.md
- docs/client-presentation/content/g2g/tour-talent.json
- docs/client-presentation/g2g-atlas-notes.json (regenerated)
- lib/client-presentation/generated/g2g/atlas.json (regenerated)
- lib/client-presentation/generated/g2g/atlas-presenter.json (regenerated)

g2gv0, created:
- lib/talent/finish-r2-admin-center.test.tsx

g2gv0, deleted:
- components/domain/talent/administration/admin-data.ts
- services/talent/admin-service.ts

hp_erp, changed:
- routes/api.php (three hunks above)
- app/Http/Controllers/Api/Talent/Concerns/ResolvesTalentContext.php
- tests/Feature/TalentAdministrationRouteSecurityTest.php
- app/Domain/AI/Examples/Sources/TalentSources.php
- app/Domain/Onboarding/Catalogue/Journeys/Talent.php
- Docs/platform-services/master-setup/PLAN-APPROVED-2026-12-21.md
- Docs/platform-services/master-setup/01-REQUIREMENTS-CHECKLIST.md
- docs/talent-management/AUTO-SCREENING-FUTURE.md

hp_erp, created:
- tests/Feature/TalentAdminWorkflowRoutesGoneTest.php
- docs/talent-management/ADMINISTRATION-SLIMMED-2026-12-25.md

hp_erp, deleted:
- app/Http/Controllers/Api/Talent/AdminWorkflowController.php

Scratch only (not in a repo), folder `C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\a7b0d76c-1334-4a45-9b3a-938e9587fe71\scratchpad\r2\HA\`: HA_admin-center.new.tsx, HA_build-atlas.patched.mjs, HA_tsconfig.scoped.json, HA_routes_hunks.md, HA_report_part1.md, HA_report_part3.md, atlas-out\.
