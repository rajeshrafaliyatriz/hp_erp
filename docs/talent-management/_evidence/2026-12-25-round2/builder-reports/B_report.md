# B_report: Recruitment > Candidate assessments (Talent round 2, 25 Dec 2026)

Builder B. Both repos. No git write command was run, no `artisan migrate`, no real database, no browser, no agents, nothing sent. `routes/api.php` was NOT touched (no new route), so there are **no `routes/api.php` hunks** and nothing to add to `app/Domain/Audit/Routes/Recruitment.php`.

## Items

| Item | What changed (file:line) | The test | Not done and why | Seen, not fixed |
|---|---|---|---|---|
| **B1 job roles (the bug)** | BE `TalentAssessmentController::jobroles()` :323 now lists the TENANT library `s_user_jobrole` (token tenant, not deleted) as `{id, jobrole, department, competency_count, catalogue_linked, strategy, open_postings, has_template}` + `total`, optional `q` (name + department), no 200 cap. One shared query `app/Services/Competency/TenantJobRoles.php` (`withCompetencyCounts` :31) now also feeds Competency's own picker (`AiAssessmentController::jobroles()` delegates to it, payload unchanged). Route gate unchanged. FE `services/talent/recruitment.ts:479` `getAssessmentJobRoles({q})`; `types/recruitment.ts` `AssessmentJobRoleApi` (all new fields optional); new `assessment-role-picker.tsx` (searchable, grouped by department, "N competencies mapped" / "No competencies mapped", a role that already has a template is shown and not choosable); `cm-candidate-assessments.tsx` `TemplateDialog` (~:1100-1230): load failure shown with Try again, one plain sentence per role (the lead's exact line for "no competencies mapped yet" and the "neither" warning), Escape closes the list not the dialog, focus returns to the opener (`useReturnFocus`). Template cards: `TemplateFacts` :746. | `tests/Feature/Talent/TalentAssessmentRolesTest.php` (9): real routes + real tokens; contract (tenant scope, retired role and organisation 7 never listed, every returned id accepted by `storeBlueprint`, a role with a template answers `duplicate_jobrole` + the id, other tenant / retired / unknown ids refused 422, recruiter 200, employee 403, search, 250 roles uncapped, count identical to Competency's picker and both follow an archived competency). FE `lib/talent/finish-r2-assessment-screen.test.tsx` (15, dialog part: grouping, options, disabled template role, search, guidance, catalogue not blocked, load failure + Try again, older answer) and `finish-r2-assessment-format.test.ts` (12). | none | `applications()` still caps at 200 rows (not in the brief). |
| **B3 hygiene 1: human mark re-decides** | `AssessmentReviewController::scoreAnswer` ~:380-410: attempt now looked up with the response's `subject_type` (it used test + user only); a SUBMITTED candidate sitting is decided again through new `CandidateAssessmentService::redecideForAttempt` :336 (-> `finaliseAndShortlist` + roll-up). Hiring decision rule untouched. | `TalentAssessmentResultTest` (held at submit -> person marks -> graded, qualified, application moved, rows rebuilt, marking twice leaves one result; a mark on an unsubmitted paper does not grade it) | none | `AssessmentScoringService::finalise()` still joins responses by `user_id` without `subject_type` (only matters if an employee is assigned a hiring test). |
| **B3 hygiene 2: re-invite resets** | `CandidateAssessmentService::mint` :69: attempt_id, score, max_score, percent, qualified, **submitted_at, graded_at** (added), fit_percent, strategy reset + that row's competency rows deleted, in one transaction. | `TalentAssessmentResultTest::test_inviting_again_clears...` | none | each invite writes a new `recruitment` test that stays `published` forever (old ones are never archived). |
| **B3 hygiene 3: revive** | `storeBlueprint` ~:250-280: a soft-deleted blueprint of the same tenant + role is revived (`deleted_at` cleared, fields applied, author kept; answer has `data.revived: true`). | `TalentAssessmentRolesTest::test_a_removed_template_is_brought_back...` and `..._a_live_template_still_refuses_a_second_one...` | none | |
| **B3 hygiene 4: hiring papers out of employee tests** | new `app/Support/Competency/EmployeeTestScope.php` (one `where scope_type != 'recruitment'`, skipped on a table without the column): `AiAssessmentController::mine()` :645, `publish()` supersede :579, `AssessmentReviewController::index()` :71. No route, no gate touched. | `TalentAssessmentResultTest` (mine serves the older employee test although the hiring paper is newer; publish supersedes the old employee test and leaves the hiring paper `published`; console list has no hiring paper) | none | |
| **B3 hygiene 5: pager** | The BE already took `page`/`per_page` and returned `pagination.total`; FE only: `cm-candidate-assessments.tsx` :97 `REPORT_PAGE_SIZE`, "Showing 51-100 of 120", Previous / Next, "Page 2 of 3"; the page is kept with the filter signature so a filter change restarts at page 1 WITHOUT touching the filter row markup (wave 2 converts it). | `TalentAssessmentResultTest::test_the_results_list_carries_fit_and_strategy_and_pages_with_a_total` (7 rows, per_page 5: 5 + 2, total 7); FE pager test (page 2 asked, search resets to page 1, no pager for one page / old server) | none | |
| **B2 connection to the competency assessment** | **Strategy at invite time**: `RecruitmentAssessmentGenerator::generateForBlueprint` :115 (`generate()` kept as a wrapper returning the id). Usable KASBA items of the role (`TenantJobRoles::usableItems` :67) -> competency strategy (`generateFromCompetencies` :224: `planSlots` :260 decides one item per question BEFORE the model is asked, mandatory first then higher bar, round-robin, so N competencies and >= N questions leaves none out; prompt carries the plan as JSON; `acceptableCompetency` :365 drops any question citing an item the role does not have; same per-question rules as the catalogue via the extracted `cleanQuestion` :555; marks reconciled to the total; citation frozen on each question; scope stays `recruitment`). Otherwise the catalogue strategy, byte-for-byte the old behaviour. The AI call is one overridable method (`askModel` :204). Strategy recorded on the sitting (`talent_candidate_assessments.strategy`), reported in the invite answer. **Per-competency result**: new `app/Services/Talent/CandidateCompetencyRollup.php` (item % -> level with `CapabilityScale::ratingFor` on the organisation's own bands; competency = weighted mean of measured items, whole level; fit = `min(level/required,1)`, mandatory counts twice, unmeasured left out; idempotent delete+insert in one transaction; called from `finaliseAndShortlist` :236 / :313 after the decision, failure logged and never blocks it). **Candidates are not users**: `AssessmentScoringService::buildProposals` :590 returns 0 for a non-employee attempt (no proposal row, no `current_rating` read by `user_id`); nothing writes `competency_kasba_rating`. **API**: `candidates()` rows gain `fit_percent`, `strategy`; `result()` gains `fit_percent`, `strategy`, `competencies:[{competency_id,name,required_level,level,score_percent,measured_items,is_mandatory}]` (:883); `blueprints()` gains `competency_count`, `strategy_today`, `open_postings`. **FE**: role-map preview `assessment-role-requirements.tsx` (via `roleRequirementsService.list`, link through `roleRequirementsHref` + `useSidebarNavigation`, plain text without the right, "No competencies are mapped to this role yet.", failure + Try again); "Fit" column (header tooltip "How closely the candidate's competency levels match what the role requires", dash when none); `assessment-competency-bars.tsx` in `candidate-assessment-block.tsx` :255 (level words from `useProficiencyNames`, verdict in words, "Not measured yet" never a short bar); template card + Send dialog say which strategy applies today; a catalogue paper says why it has no competency result. Recruitment-side only. | `TalentAssessmentCompetencyPaperTest` (8: citation frozen, plan order, coverage, invented id dropped + marks reconciled, nothing usable saves nothing, catalogue unchanged, neither refused with words, strategy follows the map on the day). `TalentAssessmentResultTest` (roll-up + fit by hand for 4 papers, idempotence, frozen required/mandatory, catalogue = no rows, decision + roll-up together, candidate numbered 57 never proposes a rating for the employee numbered 57, results payload, host without the migration). FE: detail (levels, verdicts, fit, older answer, catalogue paper). | **Not run by anyone yet**: a real model call (no key here; every generator test replaces `askModel`). | `candidate-assessment-block.tsx` already used `text-[11px]` in older lines (not mine, unchanged). FE type said `scored_by: 'human'`, the server writes `'manual'`. |
| **Migration** | `database/migrations/2027_02_03_110000_add_candidate_assessment_competency_scores.php`: NEW `talent_candidate_competency_scores` (ids BIGINT UNSIGNED as the lead asked; UNIQUE `tccs_assessment_competency_uq` (candidate_assessment_id, competency_id); KEY `tccs_tenant_application_idx` (sub_institute_id, application_id)); ADD `talent_candidate_assessments.fit_percent` DECIMAL(5,2) NULL and `.strategy` VARCHAR(20) NULL in ONE ALTER. Raw DDL for mysql/mariadb, Blueprint for sqlite, `RecordSchema` probes (information_schema), re-run is a no-op, `down()` drops what it made, utf8mb4_unicode_ci, no FK / JSON / data. | `TalentAssessmentResultTest::test_the_migration_builds...` (up, second up, unique key, down, up again) on in-memory sqlite; `php -l` | **The raw-DDL mysql path could not be run here**: for the lead's `zz_probe_*` rehearsal it is `CREATE TABLE ... ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci` + `ALTER TABLE talent_candidate_assessments ADD COLUMN fit_percent DECIMAL(5,2) NULL DEFAULT NULL, ADD COLUMN strategy VARCHAR(20) NULL DEFAULT NULL`. Read-only live check beforehand: `SHOW COLUMNS FROM talent_candidate_assessments` (expect neither column, 0 rows). | |

All code tolerates the other side being old or missing: every read of the two new columns / the new table goes through `RecordSchema::hasColumn / hasTable` (memoised per process on MariaDB: reload PHP after the migration), the FE treats every missing field as "not known" and claims nothing (an older server's role list, blueprint list, result and report all still render; tested).

## The lead's live-facts message (handled)
1. New table ids are `BIGINT UNSIGNED`; nothing is migrated or revived (0 rows on live).
2. Catalogue stays the main path and is never blocked: every role is listed with "N competencies mapped" or "No competencies mapped"; the exact line "This role has no competencies mapped yet, so the exam is written from the skills catalogue. Map them in Role Requirements to anchor the exam on them." shows on a role with none; such a role can still be saved (test: Create template is enabled). The warning "neither" only appears when the role has no competencies AND no catalogue link.

## Decisions to check (where I read the brief)
- **`open_postings`** counts non-deleted postings of the tenant carrying the role, whatever their status, because that is what `blueprintFor()` / `applications()` match on (they never read status). The key keeps the brief's name; the visible text says "N postings use this role" (not "open"), because "open" would be false for a closed posting that still matches.
- **Level of a competency is a whole level 1-5** (weighted mean of its measured items, rounded) because the column is a tinyint and the screen says it in words; the fit is computed from that same whole level, so the numbers on the screen add up. Mandatory weight 2 is `CapabilityScoreService`'s rule; the plain mean and the `required_level <= 0` exclusion are `RoleFitScores`'.
- An item is **measured only when every answer the candidate gave to it has a mark**; a question left unanswered counts as zero marks (same as the paper's total); an answer waiting for a person leaves the item (and a competency with no other item) NULL, never 0.
- The required level and "mandatory" are frozen with the sitting (question citation / first roll-up), so a later edit of the role's map never changes what a candidate was measured against.
- `buildProposals` returns 0 for candidates (stronger than guarding only the `current_rating` read).
- Re-invite also clears `submitted_at` and `graded_at` (a row that says "invited" cannot keep a "submitted" date).
- `EmployeeTestScope` skips the `where` on a table with no `scope_type` column: `LegacyAssessmentDataTest` builds such a table.
- The grouped picker is a new component (`SearchableSelect` has no groups and is not my file). The role-map link opens in a new tab so an unsaved template is not lost.

## Files (no file deleted)
### hp_erp (branch Milan-2)
Changed:
- app/Http/Controllers/Api/Talent/TalentAssessmentController.php
- app/Http/Controllers/Api/Competency/AiAssessmentController.php
- app/Http/Controllers/Api/Competency/AssessmentReviewController.php
- app/Services/Talent/CandidateAssessmentService.php
- app/Services/Talent/RecruitmentAssessmentGenerator.php
- app/Services/Competency/AssessmentScoringService.php

Created:
- app/Services/Competency/TenantJobRoles.php
- app/Services/Talent/CandidateCompetencyRollup.php
- app/Support/Competency/EmployeeTestScope.php
- database/migrations/2027_02_03_110000_add_candidate_assessment_competency_scores.php
- tests/Feature/Talent/TalentAssessmentRolesTest.php
- tests/Feature/Talent/TalentAssessmentCompetencyPaperTest.php
- tests/Feature/Talent/TalentAssessmentResultTest.php
- tests/Support/BuildsTalentAssessmentWorld.php

(`app/Http/Controllers/talent/CandidateAssessmentResponseController.php` needed no change: the public submit already calls `finaliseAndShortlist`, which now rolls up.)

### g2gv0 (branch milan1)
Changed (all CRLF, edited with exact-string byte replacement, 0 bare LF after):
- components/domain/competency/cm-candidate-assessments.tsx
- components/domain/talent/recruitment/candidate-assessment-block.tsx
- services/talent/recruitment.ts
- types/recruitment.ts

Created (LF):
- components/domain/talent/recruitment/assessment-format.ts
- components/domain/talent/recruitment/assessment-role-picker.tsx
- components/domain/talent/recruitment/assessment-role-requirements.tsx
- components/domain/talent/recruitment/assessment-competency-bars.tsx
- lib/talent/finish-r2-assessment-format.test.ts
- lib/talent/finish-r2-assessment-screen.test.tsx

Scratch (mine): `...\scratchpad\r2\B\B_*.py` (the byte-edit helper and the edit scripts).

## Commands run and results
Back end (`cd C:/Users/MILAN/Downloads/hp_erp && php vendor/phpunit/phpunit/phpunit <file> --no-coverage`, one at a time):
- tests/Feature/Talent/TalentAssessmentRolesTest.php: OK (9 tests, 73 assertions)
- tests/Feature/Talent/TalentAssessmentCompetencyPaperTest.php: OK (8 tests, 65 assertions)
- tests/Feature/Talent/TalentAssessmentResultTest.php: OK (20 tests, 181 assertions)
- tests/Feature/UsableCompetenciesScreensTest.php: OK (5, 54)
- tests/Feature/Talent/ClosureBe5AssessmentLinkTest.php: OK (6, 80)
- tests/Unit/Audit/AuditChangeFloorTest.php: OK (5, 66)
- tests/Feature/CompetencyRouteGateInventoryTest.php: OK (2, 7)
- tests/Feature/Talent/ClosureBe5OfferValidityTest.php: OK (18, 183); ClosureBe1OfferRulesTest.php: OK (17, 219); tests/Unit/Communication/SendSiteBaselineScanTest.php: OK (3, 18)  (the three that name the classes)
- Files that exercise the competency controllers / scoring I changed: AssessmentAttemptLifecycleTest OK (3, 10); AssessmentResultContractTest OK (1, 11); HandAuthoredAssessmentTest OK (9, 61); LegacyAssessmentDataTest OK (1, 4); AssessmentAutomaticApplicationTest OK (2, 13); tests/Unit/MasterSetup/WiringLedgerCapabilityScaleTest OK (16, 416); AssessmentListReadGuardTest OK (4, 6)
- `php -l` on every changed / created PHP file: no syntax errors.

Front end (`cd C:/Users/MILAN/Downloads/g2gv0 && node --import tsx --test <files>`):
- lib/talent/finish-r2-assessment-format.test.ts: 12 pass
- lib/talent/finish-r2-assessment-screen.test.tsx: 15 pass
- lib/competency/cmB-candidate-assessments-home.test.tsx: 9 pass (pins kept)
- lib/competency/cmB-assessment-workspace.test.tsx + lib/talent/finish-ui-t1-recruitment-default.test.tsx: 22 pass (the Competency workspace still does not import `cm-candidate-assessments`)
- lib/talent/closure-fe2-red-tint.test.ts + finish-ui-t4-words.test.ts + closure-fe1-recruitment-logic.test.ts (source scans of components/domain/talent): 49 pass
- `node node_modules/eslint/bin/eslint.js` on all 4 changed and 6 created FE files (tests included): no output (clean).
- Scoped `tsc`: see the last line of this file.

## What is left / for the lead
- Rehearse the migration's raw-DDL path on `zz_probe_*`, apply to db3 only on the owner's word; reload PHP after (the new-column / table probes are memoised per process on MariaDB).
- Not run by anyone: a real generated competency paper against the model, and a real browser (the Escape-closes-the-list-not-the-dialog guard and keyboard use of the new picker are covered only by what JSDOM can do).
- The detail dialog (opened by a row click) still does not give focus back to the row (older code, outside this brief); the filter row of `cm-candidate-assessments.tsx` is exactly as it was, for wave 2.
- Wave 2 note: the Results filter `onChange` handlers are untouched; the page resets through the filter signature, so converting the row needs nothing from the pager.

## Scoped tsc (last line, as promised above)
`cd C:/Users/MILAN/Downloads/g2gv0 && node node_modules/typescript/bin/tsc --noEmit -p tsconfig.json` (whole project, finished in under 3 minutes): 21 errors, **none in any file I changed or created**. They are in `.next/**/validator.ts` (stale route stubs), `components/domain/help-guides/help-guide-registry.test.tsx`, `components/domain/hrms/hrit/leave-management/.../LeaveTypesTab.tsx`, and `lib/signals/outreach-*` / `signal-parts.test.tsx` (another session's CRM / Signals files). Output kept in `...\scratchpad\r2\B\B_tsc.txt`.
