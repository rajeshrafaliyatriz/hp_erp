# S1 report: the candidate pack, the shortlist decision and the HR candidate report (wave 1, 26 Dec 2026)

Builder S1. No git write, no migrate, no real database, no e-mail or SMS, no other agent started, no browser, no `next dev`, no mutants. Everything ran on in-memory sqlite and the fake browser.
All ten items of BRIEF_S1.md are built and tested. The pack API doc for S2 is `C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\a7b0d76c-1334-4a45-9b3a-938e9587fe71\scratchpad\w1\S1\S1_pack_api.md`
(the class was usable by 13:20; S2's `InterviewBrief` already calls it).

## 1. Items: item | what changed (file:line) | the test | not done and why | seen and not fixed

| # | Item | What changed | The test | Not done / why |
|---|---|---|---|---|
| 1 | Pack | `app/Services/Talent/CandidatePack.php` (new): `for()` L154, `INTERVIEWER_ALLOW` L75 (the ONE allow-list, copied by named keys only through `project()`), `currentRound()` L201, band L660, probes L760, `needs_decision` L986, history L1201. Container-resolved, constructor argument optional. | `tests/Feature/Talent/CandidatePackTest.php` | `composite` is S7. `application.reference` has no column in the source, so the key is left out, not invented. |
| 2 | Verdict | migration `database/migrations/2027_02_04_090000_add_shortlist_verdict_to_talent_job_applications.php` (new, NEVER applied); `app/Services/Talent/ShortlistVerdict.php` (new): `decide()` L99, `available()` L78 | `ShortlistVerdictTest.php`, `ShortlistVerdictMigrationTest.php` | A real PREPARE on MariaDB 10.1: no MariaDB here. The DDL text is asserted instead (section 5 has it for the lead's `zz_probe_` rehearsal). |
| 3 | Routes + controller | `routes/talent_assessment.php` L24 (GET report) and L27 (POST shortlist), both `profile:admin,hr,recruiter` (no `api.token`, like the neighbouring recruiter routes of routes/api.php, which carry only `profile:`); `app/Http/Controllers/Api/Talent/CandidateReportController.php` (new) L34 / L56 | `CandidateReportRoutesTest.php` | Nothing added to routes/api.php. |
| 4 | Audit + rights | `app/Domain/Audit/Routes/Recruitment.php` L39 (declaration), `app/Domain/Audit/Catalogue/Recruitment.php` L109 (`recruitment.shortlist_decided`, the reason is `changed_only`), `config/menu_rights_enforcement.php` L201 + L207 (path + `edit`, under the `recruitment` rule) | `tests/Unit/Audit/AuditTalentRoundsRoutesTest.php`, the whole `tests/Unit/Audit` folder, `MenuRightsEnforcementRulesTest` | No count pinned by an audit test needed an update (129 tests pass). |
| 5 | Leak fix | `TalentAssessmentController::result()` L808: the summary comes from `CandidatePack::currentRound()`, the answers are read by the sitting's own engine user (the attempt's `user_id`, which is what the marking and the roll-up read). Shape unchanged. | `TalentAssessmentSharedPaperTest.php` (two candidates, one paper; the old read returned 8 answers for 4 questions), `TalentAssessmentResultTest` (20, untouched, green) | - |
| 6 | BE tests | see section 3 | | |
| 7 | FE report | `components/domain/talent/recruitment/candidate-assessment-block.tsx` L349 (new wrapper: the report section above, today's block under it, renamed `CandidateAssessmentCard` L38, otherwise untouched); new `candidate-report-section.tsx`, `candidate-verdict-control.tsx`, `candidate-report-print.tsx`, `candidate-report-format.ts` | `lib/talent/candidate-report.test.tsx` (22), `lib/talent/candidate-report-format.test.ts` (11) | - |
| 8 | Row action "Report" | `recruitment-center.tsx` L1202 (menu item right after "View application"), L409-417 (`reportFor`, `openReport`), L1240 (`initialTab`); `candidate-detail-panel.tsx` L63/L86/L88 (`initialTab` prop, default as before) | `lib/talent/candidate-report-row-action.test.tsx` (3: opens on the Screening tab, a plain click still opens the first tab even right after a Report, no new tab) | The board CARD has no menu, by a standing comment of `candidate-kanban.tsx`; clicking it opens the same drawer and the Screening tab holds the report. |
| 9 | Service + types | `services/talent/recruitment.ts` L73 `isCandidateReportUnavailable`, L400 `getCandidateReport` (404 / 409 / 403 -> `null`), L417 `setShortlistDecision`; `types/recruitment.ts` (appended: `ShortlistDecision`, `ReportBand`, `CandidateReportApi`, round / competency / verdict / interview types, HR keys optional) | covered by the three FE files | - |
| 10 | FE tests | see section 3 | | |

### What the HR screen does (for the lead's browser check)
Recruitment > Candidates > row menu > Report (or click a row > Screening tab): the drawer shows "Hiring rounds" (one card per test: "Test 1 of N", the name, a band chip with its WORD and a status icon: Strong / Meets the bar / Borderline / Below the bar / Not marked yet; Score, Pass mark, Result Passed / Not passed / Waiting for marks, date Marked / Handed in / Sent; the competency bars against the required level by the unchanged `AssessmentCompetencyBars`; "N answers still need marking" when so), a Print link, then "Shortlist decision" (current decision with who and when and the reason; "A decision is needed. ..." when a test was not passed; three choices with the sentence under "Move to interview" and under "Do not move forward"; reason box with the 500-character count; Save decision; Clear decision only when one is saved). Then today's block, unchanged.
Print: puts one print copy into `document.body` for the moment of printing (a drawer cannot be printed: it is one screen tall), `window.print()`, removed on `afterprint`. One `@media print` block hides every other child of `body`; on screen the copy is `display: none`. The copy has no contact details, no pay, no offer, no notes. NOT checked in a real browser (none allowed): the lead should print once.

## 2. Files created / changed / deleted (nothing deleted)

hp_erp (branch Milan-2), created:
- app/Services/Talent/CandidatePack.php
- app/Services/Talent/ShortlistVerdict.php
- app/Http/Controllers/Api/Talent/CandidateReportController.php
- database/migrations/2027_02_04_090000_add_shortlist_verdict_to_talent_job_applications.php
- tests/Support/BuildsCandidatePackWorld.php (new trait; no existing kit edited)
- tests/Feature/Talent/CandidatePackTest.php
- tests/Feature/Talent/ShortlistVerdictTest.php
- tests/Feature/Talent/ShortlistVerdictMigrationTest.php
- tests/Feature/Talent/CandidateReportRoutesTest.php
- tests/Feature/Talent/TalentAssessmentSharedPaperTest.php
- tests/Unit/Audit/AuditTalentRoundsRoutesTest.php

hp_erp, changed:
- routes/talent_assessment.php (the lead's file: the two routes and the import)
- app/Http/Controllers/Api/Talent/TalentAssessmentController.php (`result()` + one import swapped; nothing else)
- app/Domain/Audit/Routes/Recruitment.php (one declaration)
- app/Domain/Audit/Catalogue/Recruitment.php (one type)
- config/menu_rights_enforcement.php (one path, one action)

g2gv0 (branch milan1), created:
- components/domain/talent/recruitment/candidate-report-section.tsx
- components/domain/talent/recruitment/candidate-verdict-control.tsx
- components/domain/talent/recruitment/candidate-report-print.tsx
- components/domain/talent/recruitment/candidate-report-format.ts
- lib/talent/candidate-report.test.tsx
- lib/talent/candidate-report-row-action.test.tsx
- lib/talent/candidate-report-format.test.ts

g2gv0, changed (all five are CRLF files: edited with byte-exact Python scripts, 0 bare LF before and after, checked):
- components/domain/talent/recruitment/candidate-assessment-block.tsx
- components/domain/talent/recruitment/candidate-detail-panel.tsx
- components/domain/talent/recruitment/recruitment-center.tsx
- services/talent/recruitment.ts
- types/recruitment.ts

Scratch (not in a repo): `C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\a7b0d76c-1334-4a45-9b3a-938e9587fe71\scratchpad\w1\S1\S1_*` (pack API doc, the edit scripts, a scoped tsconfig, the lib/talent run output).

## 3. Test commands and pass counts (all green)

Back end, `cd C:/Users/MILAN/Downloads/hp_erp`, one process at a time, `php vendor/phpunit/phpunit/phpunit <file> --no-coverage --colors=never`:
- tests/Feature/Talent/CandidatePackTest.php: OK 37 tests, 583 assertions
- tests/Feature/Talent/ShortlistVerdictTest.php: OK 17 tests, 220 assertions
- tests/Feature/Talent/ShortlistVerdictMigrationTest.php: OK 7 tests, 109 assertions
- tests/Feature/Talent/CandidateReportRoutesTest.php: OK 12 tests, 119 assertions
- tests/Feature/Talent/TalentAssessmentSharedPaperTest.php: OK 3 tests, 33 assertions
- tests/Unit/Audit/AuditTalentRoundsRoutesTest.php: OK 6 tests, 65 assertions
- tests/Feature/Talent/TalentAssessmentResultTest.php (existing): OK 20 tests, 181 assertions
- tests/Feature/MenuRightsEnforcementRulesTest.php (existing): OK 7 tests, 276 assertions
- tests/Unit/Audit (whole folder): OK 129 tests, 2645 assertions
- tests/Unit/Communication/SendSiteBaselineScanTest.php (it names TalentAssessmentController): OK 3 tests
- `php -l` on every PHP file above: no syntax errors.

Front end, `cd C:/Users/MILAN/Downloads/g2gv0`:
- `node --import tsx --test lib/talent/candidate-report.test.tsx lib/talent/candidate-report-row-action.test.tsx lib/talent/candidate-report-format.test.ts lib/competency/cmB-candidate-assessments-home.test.tsx lib/talent/closure-fe2-red-tint.test.ts`: 55 tests, 55 pass
- `node --import tsx --test lib/talent/finish-r2-assessment-screen.test.tsx lib/talent/finish-r2-assessment-format.test.ts lib/competency/cmB-candidate-assessments-home.test.tsx lib/talent/closure-fe2-red-tint.test.ts`: 46 tests, 46 pass
- the whole folder once: `node --import tsx --test lib/talent/*.test.ts lib/talent/*.test.tsx`: 1493 tests, 1493 pass, 0 fail, 204 s (output: scratch `S1_lib_talent_run.txt`; one cosmetic edit of the print CSS landed while it ran, so my own three files were run again afterwards: 55 / 55 green, together with cmB and the red-tint pin)
- `node node_modules/eslint/bin/eslint.js --max-warnings 0 <the 12 files I created or changed under components, services, types and lib>`: exit 0
- scoped `tsc` (my files plus everything they import, 385 files, 18 s) with `S1_tsconfig.json`: no error. A full `tsc` is the lead's.

## 4. Where the plan and the source differ, and decisions you may want to change

1. **`application.reference` (Appendix A)**: no such column exists on `talent_job_applications`; the key is not sent.
2. **`history` (HR only) is empty for HR and recruiter readers.** It goes through the audit layer's own `AuditQuery` + `AuditViewer`, and that layer lets only an administrator or an auditor read the history of a record that is not a person (`AuditViewer::canViewHistoryOf`). I did not widen it. If the owner wants HR to see it, that is a rule change in `AuditViewer`, not in the pack.
3. **The decision event is written by `ShortlistVerdict::decide()` itself, inside the same transaction**, as the brief asks, AND the route is declared (the brief asks for that too). The floor stays silent for a request that wrote its own line (proved: one line, no `http.change`); and a test proves the floor WOULD write the same typed line from the record if the service wrote none. The reason text never reaches the log (`changed_only`).
4. **Column absent**: the report answers 200 with `verdict: null` (the rounds are real and still shown); the decision card is not drawn and the POST answers 409 `{status:0, message:"This needs a database update that has not been applied yet.", data:null}` (the wording of `BulkRecruitingSchema::NOT_READY_MESSAGE`, which I reuse). Only a 404 / 409 / 403 on the REPORT hides the whole section.
5. **`rounds_total`** is the larger of the sittings and the tests planned for the posting's job role (templates of that role: 0 or 1 today), so a candidate who was never sent the test reads "0 of 1" not "0 of 0". `complete` = every test of the plan is sat and decided.
6. **`needs_decision`**: no decision yet AND (a current sitting not passed, OR every planned test sat and passed and the application still in Assessment). A pass with a test still to come wants nobody.
7. **`stage`** is the organisation's own word for the board stage (`HiringStages`), HR also gets the stored `status` and the fixed `stage_key`.
8. **The bar** (wave 1) is the template's pass mark in marks over the sitting's own `max_score`; once a sitting carries a frozen `pass_percent` (S3) that is the bar (a test proves it). Band edges: bar + 15 strong, at the bar meets, down to bar - 10 borderline, further below, pending when not graded or an answer waits or no bar is known.
9. **Probes**: authored level descriptions from the required level down to the first level the candidate has not shown (max 3, cut at 240 characters), else the labels of the items the candidate lost marks on (most marks lost first). No padding of one source with the other. A competency not measured yet gets none.
10. **`is_mine` uses the pack's own private parser** (ints, strings, JSON, "12,15"; 12 never matches 112), as the brief says. S2's `InterviewRoster::parse()` now exists: swapping the pack to call it is a later, one-line change (not done in wave 1 by the contract).
11. **The sitting's engine user** (answers and probes) is the attempt's `user_id`, else the sitting's `candidate_id`: one private place (`roundOf()`), where S3's `engineKey()` will plug in.

## 5. For the lead

- **Migration to rehearse** (nothing applied by me; `RecordSchema` probes first so a re-run is a no-op; one ALTER, so a host never has some of the five):
  `ALTER TABLE `talent_job_applications` ADD COLUMN `shortlist_verdict` VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL, ADD COLUMN `shortlist_source` VARCHAR(8) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL, ADD COLUMN `shortlist_by` BIGINT UNSIGNED NULL DEFAULT NULL, ADD COLUMN `shortlist_at` DATETIME NULL DEFAULT NULL, ADD COLUMN `shortlist_reason` VARCHAR(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL`
  and the down: `ALTER TABLE `talent_job_applications` DROP COLUMN `shortlist_verdict`, DROP COLUMN `shortlist_source`, DROP COLUMN `shortlist_by`, DROP COLUMN `shortlist_at`, DROP COLUMN `shortlist_reason``. Before applying: `SHOW COLUMNS FROM talent_job_applications` (none of the five may be there; they are skipped if present). The model's `$fillable` is untouched, so nothing can mass-assign them.
- **Deploy order**: either. FE first is safe (404 / 409 / 403 on the report hides the section). BE first is safe (the new routes answer 409 for a decision until the migration runs; the report works without it).
- **Gate**: my new tests are in `tests/Feature/Talent/` and `tests/Unit/Audit/`, so the lead's folder runs pick them up; `BuildsCandidatePackWorld` is a NEW trait under `tests/Support` (commit it with them).
- **Shared files I edited**: `routes/talent_assessment.php` (S3 and S7 add their routes in the same group), the two Audit Recruitment files (one block each, delimited by their own comment), `config/menu_rights_enforcement.php`.
- **S2 must know**: `verdict.reason` is IN the interviewer pack (the contract says the brief withholds it); `verdict` is `null` on a host without the columns; `interviews[]` has no interview id on purpose; `stage` is the organisation's word.

## 6. Seen and not fixed
- `candidate-kanban.tsx`: a board card has no menu on purpose; "Report" is only on the table row menu.
- `candidate-detail-panel.tsx` used to show the assessment block ONLY when the AI screening result existed (a candidate with none saw just "No screening result found" and could not even be invited to a test). The block, and with it the report, now also shows then. It is the one behaviour change outside the brief; it is pinned by `candidate-report.test.tsx` ("shows the report for a candidate who has no AI screening result"). Revert that hunk if the owner wants the old behaviour.
- `RecruitmentEvents::applicationStageChanged` takes the actor from the current request: in an HTTP request that is the person who pressed the button; in a console it is "System". `advanceTo()` has no actor parameter, so `decide()` cannot pass one (its OWN line carries the person).
- The interview `feedback_count` (HR only) can only follow how feedback attaches today: a scorecard has no interview of its own, `storeFeedback` settles the LATEST interview of the same job, candidate and panel, so the count goes to that one and earlier interviews of the same panel show 0. S4 changes this.
- `time_taken_s` (HR only) runs from the attempt's `started_at`, which is the first SAVED answer, not the moment the link was opened (an old, known clock problem, S7's).
