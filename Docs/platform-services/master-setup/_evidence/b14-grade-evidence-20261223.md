# B14 evidence: designations and grades (read-only, 23 Dec 2026)

> **REMOVED on 31 Dec 2026.** The grade system this file describes was taken out of the back end, the front end and the database at the owner's word ("grade ne kadhi nakh ... dead code ane dead table nai rakhvu"). Kept as history only. What went, why and the proof: `Docs/week-2026-12-28/GRADE-REMOVAL-PLAN-S1.md`.


Owner decision: D29 (`Docs/platform-services/master-setup/02-DECISIONS-GUJARATI.md:128-129`): an organisation list of designations and grades, in order (G1, G2, G3), so probation and notice can later differ by grade, alongside "employee category".

Tags: **R** = read in source with path:line; **D** = read in a project document (I ran no query); **I** = inferred.
Paths: hp_erp unless prefixed `g2gv0:`. A path that starts with `Http/`, `Api/`, `Services/`, `Domain/`, `Console/`, `Models/` or `HRMS/` is under `app/`.
Nothing in either repository was changed, no database was touched, no git write command was run (only `git status --short` with `--no-optional-locks`).

## 1. Where designations and grades live today

Short answer: there is no master list. `org_designation` is free text per person and has one writer. `hrms_job_titles` is a per-organisation list but a dead legacy store. Job roles (`s_user_jobrole`) are a list, but they are competency roles, not titles or grades.

| Store | Shape |
|---|---|
| `org_designation` | per person: `branch`, `level` (a grade, as text), `designation` (text), tenant, soft delete, FKs to tbluser and school_setup. R `database/migrations/2026_05_05_170319_create_org_designation_table.php:15-30`. The code itself calls it "a free-text job TITLE ... It has no id", R `Api/Performance/PerformanceCycleController.php:486-492`. 43 rows on live against 299 people, D `Docs/cross-repo-audit/07-database-audit.md:189,163` |
| `hrms_job_titles` | per-org list: title, description, is_active. R `database/migrations/2025_09_11_053312_hrms_job_titles.php:14-25`. Legacy Blade CRUD only (R `HRMS/HrmsController.php:126-177`, `routes/hrms.php:125-129`), no g2gv0 screen (grep: none). Its title is unique across ALL organisations (R `HrmsController.php:161`). Read only for display (R `Services/Leave/LeaveAnalyticsService.php:314`). Called empty in a code comment, host not named (R `PerformanceCycleController.php:455-458`) and "empty on live, not re-measured" (D `01-REQUIREMENTS-CHECKLIST.md:61`) |
| `tbluser.jobtitle_id` | despite the name a FK to `s_user_jobrole.id`, R `database/migrations/2026_08_22_100000_add_jobtitle_id_foreign_key_to_tbluser.php:6-25,142`. Set on 23 of 98 employees on one host, R `HRMS/EmployeeDirectoryController.php:141-146` |
| `tbluser.occupation` | free text, R `database/migrations/2025_04_30_083830_create_tbluser_table.php:67`; legacy Blade box with a datalist (R `resources/views/user/add_user.blade.php:317-321`); printed as "designation" on the payslip (R `Http/Controllers/Payroll/PayrollController.php:2168`) |
| `s_user_jobrole` | job-role library: `job_level` varchar(191) free text and `sequence_order` int, R `database/migrations/2026_04_07_120000_add_progression_fields_to_s_user_jobrole_table.php:18-22`, `2026_04_08_120002_add_sequence_order_to_s_user_jobrole_table.php:19`; edited in Capability, R `Http/Controllers/libraries/jobroleLibraryController.php:314-315,459-460` |
| `s_level_responsibility` | 7 SFIA capability levels in `tbluser.subject_ids`. NOT an HR grade. R `EmployeeDirectoryController.php:429-436` |
| Mobility | `s_mobility_jobs.grade` varchar(50) NOT NULL; `s_mobility_promotions.current_grade/proposed_grade` (50) and `current_designation/proposed_designation` (191), R `database/migrations/2026_08_01_100000_create_internal_mobility_tables.php:25,85-88` |
| Performance | `s_performance_appraisals.current/proposed_designation` (191) and `current/proposed_grade` (60), R `database/migrations/2026_07_30_100000_create_performance_module_tables.php:176-179` |
| Offer, onboarding | `position` free text, R `Services/Talent/OnboardingJourneyFactory.php:306`, `Services/Talent/OfferLetterRenderer.php:96`. No grade anywhere in `app/Services/Talent` (grep) |

Not HR grades (grep traps): the pay-head NAME `GRADE PAY` (R `PayrollController.php:3023`) and every `grade_id` in the LMS tables, which is a school class (R `database/migrations/2025_06_02_093404_create_standard_table.php:17`).

**Who writes a person's designation or grade**
- Completing a promotion: `org_designation` insert or update, `level` = proposed grade, `designation` = proposed designation, `branch` = 'Main', and `tbluser.allocated_standards` when the title matches a job role. R `Api/Mobility/MobilityPromotionController.php:323-363`. This is the ONLY writer of `org_designation` in `app/` (grep of the whole repo).
- Completing a transfer: department, centre and job role only, never `org_designation`. R `Api/Mobility/MobilityTransferController.php:374-397`.
- Employee add / edit (new screen): writes a job role (`allocated_standards` and `jobtitle_id` from one id), never a designation or grade. R `EmployeeDirectoryController.php:721-725`.
- Onboarding and offer letters: offer acceptance writes the job role only (R `Services/Talent/OfferAcceptanceService.php:96-132`); the journey copies `position` as text.
- Import: the Futurevarsity ingest maps the title to a department and a job role (R `Console/Commands/IngestFuturevarsityStaffCommand.php:204-207`); no other import touches `designation` (grep).
- Mobility jobs and Performance appraisals keep their own typed copies (validation R `Api/Mobility/MobilityJobController.php:160,305`, `Api/Performance/PerformanceAppraisalController.php:103-106`).

**Who reads `org_designation`** (7 readers, all for display; nobody reads `.level`): R `Http/Controllers/user/tbluserController.php:232,239-243`, `Api/Talent/Concerns/ResolvesTalentContext.php:135`, `Api/Onboarding/Concerns/ResolvesOnboardingContext.php:431`, `Api/Offboarding/Concerns/ResolvesOffboardingContext.php:171`, `Api/Mobility/Concerns/ResolvesMobilityContext.php:141`, `Api/Performance/Concerns/ResolvesPerformanceContext.php:535`, `PerformanceCycleController.php:494`; plus the seeder `database/seeders/PerformanceSeeder.php:591`.

**Screens that ask for one (g2gv0)**
- Add and Edit Employee: NO designation or grade box. Only "Job Role" (a drop-down per department) and "Level of Responsibility". R `g2gv0:components/domain/organization/employee-directory-parts/add-employee-sheet.tsx:430-468`.
- Mobility: grade is a drop-down of grades already typed on jobs plus "Add a new grade..." (typed); designation is a job-role drop-down, typed only when the org has no job roles. R `g2gv0:components/domain/talent/mobility-succession/mobility-center.tsx:2534-2541,2673-2680,3079-3109`. The grade list is "distinct values on existing jobs", R `Api/Mobility/MobilityOverviewController.php:235-267`, and g2gv0 says "grades are not a master here", R `g2gv0:.../mobility-fields.tsx:3-18`.
- Performance appraisal: four free-text boxes (current and proposed designation and grade). R `g2gv0:components/domain/talent/performance/performance-tabs.tsx:1129-1153`.
- Onboarding, offboarding, My Talent, directory list: display only.

**Counts.** `designation` in `app/`: 178 hits in 44 files (R grep). 100 hits in 24 HR files: Mobility 40 in 3, Performance 19 in 3, Talent / Onboarding / Offboarding / My Talent / dashboard 19 in 8, leave / payroll / legacy list / ingest 14 in 5, audit and Ask labels 8 in 5. The other 78 hits in 20 files are CRM / Signals contact job titles (not employees; Signals is frozen and was not examined). `org_designation`: 1 writer, 7 readers, 1 seeder, 4 test files, 4 comments in `routes/api.php`. g2gv0 `designation`: 13 employee source files (60 hits), 6 test or fixture files (12), 25 CRM / Signals files (59).

## 2. What reads it today for a decision: nothing

| Decision | What it branches on | Designation or grade? |
|---|---|---|
| Probation length, notice period | Resolver levels employee, department, category, organisation. R `Services/People/ProbationNoticePolicy.php:59-94`, `Domain/MasterSetup/Areas/ProbationNoticeArea.php:53-56`; readers R `Services/Talent/OnboardingJourneyFactory.php:160-165`, `Api/Offboarding/NoticeDefaultController.php:49` | no |
| Leave policy and engine | the same four levels, R `Domain/MasterSetup/Areas/LeavePolicyArea.php:70-72`. Old allocation is per department or employee (R `HRMS/HrmsLeaveController.php:126-154,167-205`); "designation_leave" is only a route and audit name (R `HrmsLeaveController.php:164`, `routes/api.php:494`, `Domain/Audit/Catalogue/Hrms.php:190`). Analytics test `probation_period_to`, a date (R `LeaveAnalyticsService.php:209-232`) | no |
| Approvals, workflows | none of the 44 files that mention designation is an approval or workflow engine, and `app/Domain/Process` and `app/Domain/Automation` have 0 hits for designation, grade or job_level (R grep). I: approvers resolve by role | no |
| Payroll | pay-head names BASIC / GRADE PAY / D.A decide the PF base, R `PayrollController.php:3023` | no (name trap) |
| Reports, AI, audit | labels and display, e.g. R `Domain/Audit/Catalogue/Performance.php:12,56-57`, `Domain/AI/Reports/ModuleDataSourceCatalog.php:674` | no |
| Career path | suggests by the JOB ROLE's `job_level` and `sequence_order`, R `Api/Competency/CareerPathController.php:826-827,862-863` | a suggestion, not a policy |

## 3. The resolver and scopes

**How a person gets a category today.** `DbSubjectFacts::many` reads `tbluser.department_id`; the category is the person's answer (`g2g_custom_field_values`, `record_table = tbluser`) to the Field Settings field `tbluser.employee_category`, the organisation's own or one the platform offers and the org has not switched off. R `Domain/MasterSetup/DbSubjectFacts.php:17,24-55,57-93`. The Resolver walks `[employee, department, category, organisation]` and skips a level when the person has no value. R `Domain/MasterSetup/Resolver.php:93-124`. The picker list is that field's `tblfields_data` rows in id order, not filtered by `is_active` (a small gap), R `ProbationNoticeArea.php:188-193`, `LeavePolicyArea.php:481-486`. Nothing in code creates the field: `employee_category` appears only in `DbSubjectFacts.php:9,17` (R grep); its key is the slug of the label an organisation typed (R `Services/Fields/FieldService.php:896-914`). D2 chose "no new column on the employee table" (R `02-DECISIONS-GUJARATI.md:13-15`).

### (a) A grade as another source for the `category` scope
- Works today with zero code: an org renames the choices of its `employee_category` field to G1, G2, G3 (I).
- But one field gives one answer per person, so a person is G2 OR Permanent, not both, against D29's "alongside employee category". And Field Settings keeps choices in entry order only: `reconcileChoices` re-uses rows by value and only adds or hides (R `FieldService.php:785-826`; R `Services/Fields/FieldRepository.php:194` "the id is the order"), and the choice editor has add and remove but no move (R `g2gv0:components/domain/fields/editor/choices-editor.tsx:80,89`; `moveUp` and `moveDown` are used only for fields, `field-row.tsx:80,83`). "In order" cannot be met.
- Master Setup "feeding" that drop-down would mean writing into tables of another session's module. Not allowed.
- Verdict: a stop-gap an organisation can use now, not the build.

### (b) A new scope type `grade`
| Where | Change |
|---|---|
| `Domain/MasterSetup/Scope.php:13-22,33-44` | constant, add to `NARROW_TO_WIDE`, a `normaliseId` branch (a code, at most 64 characters) |
| `Resolver.php:93-100` (+ docs `:8`, `:90`) | one more level in `walk`, read as `$facts['grade'] ?? null` |
| `SubjectFacts.php:15`, `DbSubjectFacts.php:24-55` | add `grade` to the returned shape (no new interface method); read it only when the org has a list (memo per tenant, like `:22`) |
| `ScopeLabels.php:20-38` | `exists` (the code is in today's list) and `label` ("grade G2") |
| `Impact.php:15,38` | the `RANK` map has no place for grade, and the `?? 4` fallback must move |
| `ProbationNoticeArea.php:55,183-202` | `scopes()` gains `grade`; `pickers()` gains the ordered grades and a flag. Only this area (D29); Leave and Task SLA stay |
| new reader class, new area class, `config/master_setup.php`, `Console/Commands/MasterSetupWiringCommand.php:21-32` | the list itself (section 5) |
| NO change needed | `MasterSetupController.php:399-414` and `PolicyStore.php:48` (generic); the table (`scope_type VARCHAR(16)`, R `database/migrations/2027_01_22_100000_create_g2g_ms_policy_version_table.php:43`, holds "grade"); the three readers in section 2, which already pass the person |
| g2gv0 | `types/master-setup.ts:11,93-99`; `components/domain/master-setup/applies-to.tsx:132-146,148-214` (the Kind type, `exceptionKinds`, the picker); `copy.ts:298-303`; `lib/master-setup/fake-client.ts:98,110-111`. The preview people list is optional (`PersonHit` at `types/master-setup.ts:508-512`, `MasterSetupController.php:357-358`) |

**Precedence I would give: employee > department > grade > category > organisation.** Why (I): (1) `Scope.php:6` says "narrowest wins" and a grade is usually a smaller group than a category; (2) nobody holds a grade rule yet, so every existing answer stays byte-identical; (3) with category above grade, any category rule (say "Permanent") would hide every grade rule under it, so organisations that already use categories could not use grades. Cost: a Contract person who has a grade gets the grade rule; the "why" chain (`considered`, R `Resolver.php:102-123`) shows it. A rule for "grade AND category together" is NOT possible: a level is one key and supplies the policy whole (R `Resolver.php:8`). If the owner means combinations, that is a different and much larger change (Q2).

**Risks, and the tests that pin today's behaviour**
- There are no checksum or golden-master PHPUnit tests in `tests/Unit/MasterSetup` (R grep; the only hit is a column named `checksum_sha256`, `WiringLedgerDocumentNumbersTest.php:564`). The golden master is a hand-run script of leave and payroll-day arithmetic, `_evidence/ms_golden_master.php:3-12` with `_evidence/golden/gm-dev-20261221.json`. I: it reads the pre-engine functions and a new scope does not move it.
- 14 test files hold an anonymous `SubjectFacts` that returns only `department` and `category` (R grep `new class implements SubjectFacts`, e.g. `ResolverTest.php:38`, `ProbationNoticePolicyTest.php:37`, `WiringLedgerProbationNoticeTest.php:52`). They stay green only if the Resolver tolerates a missing `grade`; a new interface method would turn all 14 red.
- Exact scope lists are pinned in 4 tests: `ProbationNoticeAreaTest.php:70`, `tests/Feature/MasterSetup/ProbationNoticeApiTest.php:109`, `TaskPrioritySlaAreaTest.php:118`, `tests/Feature/MasterSetup/TaskSlaApiTest.php:136`. The first two change by design; the Task SLA two stay untouched if only Probation takes grade.
- Truth tables to extend, not edit: `ResolverTest.php:78-195`, `ProbationNoticePolicyTest.php:182-216`, `WiringLedgerProbationNoticeTest.php`, `tests/Feature/Talent/OnboardingProbationDefaultTest.php`, `tests/Feature/MasterSetup/NoticeDefaultEndpointTest.php`. "Unknown scope" tests use 'galaxy' (`PolicyStoreTest.php:95`, `MasterSetupApiTest.php:258`), so a new constant does not trip them.
- Cost: `Resolver::timeline` calls `resolve` per start date (R `Resolver.php:60-77`) and 5 leave-engine places build their own `new DbSubjectFacts()` (R `Services/Leave/Policy/LeaveRequestEngine.php:54`, `LeaveEngineSwitch.php:303`, `LeaveEncashmentEngine.php:59`, `LeaveCycle.php:71`, `LeaveBalance.php:66`): one more query per resolve unless it is skipped when the org has no list. The class takes no arguments, so it must stay dependency-free.
- Data: `org_designation` has no unique index on `user_id`, so a person can hold 2 rows (R `MobilityPromotionController.php:340-343` takes `first()`). The grade is read as it is now for every date (limit LIM-1, R `Resolver.php:55-58`).

## 4. Field settings

- How a drop-down is defined: a `tblcustom_fields` row (`table_name = tbluser`, `field_name` = slug of the label, `field_type = dropdown`, scope org / group / platform); its choices in `tblfields_data(field_id, display_value, display_text, is_active)`; the answers in `g2g_custom_field_values(sub_institute_id, field_id, record_table, record_id, value)`. R `Services/Fields/FieldRepository.php:24-32,157-187,208-215`; a seed example R `Docs/platform-services/master-setup/_evidence/e2e/ms_sentinel_seed_category.php:35-50`. At most 50 choices of 50 characters (R `FieldService.php:724-726`). The Employee record is registered at R `config/fields.php:50-107`, and its custom fields appear on Add and Edit Employee (R `g2gv0:.../add-employee-sheet.tsx:265`, `.../edit-employee/personal-info-tab.tsx:210`).
- No designation or grade picklist exists in product code: presets are phone, email, pincode, pan only (R `Domain/Fields/Presets.php:17-23`) and no migration seeds a field. Whether an organisation made one by hand: unknown (no database access).
- Owner: the Field Settings session. Master Setup must not edit `app/Services/Fields/*` (17 files), `app/Domain/Fields/*` (12), `app/Http/Controllers/Api/Fields/*` (4), `config/fields.php`, `g2gv0:components/domain/fields/*`, `g2gv0:lib/fields/*`. It only reads them (`DbSubjectFacts` already does).

| What D29 needs | Field Settings picklist | Master Setup list |
|---|---|---|
| order G1 < G2 < G3 | entry order only, no move | payload order, as Loss reasons (R `Domain/MasterSetup/Areas/LossReasonsArea.php:23`) |
| dated change, history, audit | none for choices | versions with a start day, history drawer, audit row (R `PolicyStore.php:9-14`, `MasterSetupController.php:215-221`) |
| stable code, editable wording | value slug stable, label editable | a server-made code that never changes (as R `Services/Crm/LossReasons.php:23-25`) |
| a grade with its job title | one drop-down is one list | one ladder with two fields is possible |
| plan of record | MSR-013 (job family, level) = HUB-LINK | MSR-014 (designation, grade) = "OWNS (master list, versioned)", R `01-REQUIREMENTS-CHECKLIST.md:60-61,506` |
| a person's answer | free: it shows on Add and Edit Employee | needs its own select on those forms |

Verdict (I): the LIST belongs in Master Setup (a policy-version payload, no table). WHERE a person's grade is stored is a separate decision (Q3): `org_designation.level` (exists, 43 rows live), a Field Settings answer (no code, but a second list), or a new dated table.

## 5. The smallest whole slice

Both options share one area: key e.g. `org.grades`, module `organization`, `scopes()` = organisation only (like R `LossReasonsArea.php:64-67`), payload `{grades: [{code, label}]}` in order, codes made by the server, an "Example: G1 to G5" preset that is never applied by itself, and no saved list = today's behaviour. I: the `label_list` setting type is exactly this shape but is UNCOMMITTED work of the B11 track (`git status`: `SettingDef.php` modified; `LossReasonsArea.php` and `Services/Crm/LossReasons.php` untracked; brief `briefs/track-16-loss-reasons.md:9,23`). A job title on each step needs a third key beyond `{code, label}`.

Why Mobility as first reader and not Add/Edit Employee or the policy: Mobility already has the seam (`MobilityOverviewController.php:249-267`) and a stated gap (`mobility-fields.tsx:12-14`); Add/Edit Employee has no grade at all and needs the storage decision first (Q3); the policy needs the scope (Option B).

### Option A: the list, first read by Mobility and Promotions. Size: small (one track, the size of Track 16; the Mobility edits are its bigger end) [I]
- First reader: `MobilityOverviewController::filters` (R `:191,249-267`) offers the saved list in order instead of "grades already typed"; with no list it behaves as today. Optional in the same slice: refuse a grade that is not on the list in `MobilityJobController.php:160,305` and `MobilityPromotionController.php:82-83` (I: offer first, enforce later).
- Back end: new area class, new reader service (e.g. `Services/People/DesignationGrades.php`), 1 line each in `config/master_setup.php` and `MasterSetupWiringCommand.php:21-32`, 4 test files (area, reader, wiring flip, API), 1 edit in Mobility. The Mobility files are clean in git now; `config/master_setup.php` and the wiring command are dirty (B11).
- Front end: new `designation-grades-form.tsx` and `lib/master-setup/designation-grades.ts` (+ 2 tests), 1 opener line in `master-setup-console.tsx:37-48`, copy; Mobility hides "Add a new grade..." when the org keeps a list (`mobility-center.tsx:2534-2541,2673-2680,3079-3097`, `mobility-fields.tsx:39-52`). Dirty shared files (B11): `copy.ts`, `types/master-setup.ts`, `master-setup-console.tsx`.
- Migration: none (the payload fits `g2g_ms_policy_version`, 65,535 bytes, R `PolicyStore.php:22`; no JSON). If a table is wanted later: `Docs/agentic-crm/DB-RULES.md` "Always" 1-8 (additive, no foreign key, no JSON, no TIMESTAMP, indexed text under 191 characters, one file run alone, data in a separate dry-run command) and add the file to `tests/Unit/MasterSetup/MasterSetupMariaDb101SafetyTest.php:43-50`.
- Tests that pin today: `tests/Feature/Performance/EmployeeNoDirectoryTest.php:221-228` (filters); g2gv0 `lib/talent/lifecycle-screens.test.ts:189-198` (grade choices and the add entry), `lib/talent/my-mobility-screen.test.tsx:177,192-197,444`.
- Does NOT do: nobody gets a grade and no policy differs by grade.

### Option B: the list + a grade on each person + probation and notice by grade. Size: large (3 tracks) [I]
- B1 = Option A.
- B2, a person's grade: a "Grade" select on Add and Edit Employee that writes `org_designation.level` (R `EmployeeDirectoryController.php:459-474,721-725`; g2gv0 `add-employee-sheet.tsx`, `personal-info-tab.tsx`; tests `lib/fields/add-employee-sheet.test.tsx`, `lib/fields/edit-employee-tab.test.tsx`, `lib/hrms/add-employee-schedule.test.tsx`), plus a dry-run command that maps typed grades to codes (DB-RULES rule 8). Gap: the employee made on offer acceptance has a job role but no grade (R `OfferAcceptanceService.php:96-132`), so probation by grade works only if the grade is known at hire.
- B3, the scope: section 3(b): about 9 back-end files, 4 g2gv0 files, at least 6 new tests; no reader changes; no migration if B2 uses `org_designation`.

### Questions the owner must answer first (5)
1. Should each step be one grade with its job title (G2 = Executive), or two separate lists, one of grades and one of designations?
2. If someone is both Contract and G3 and both have a rule, should the grade rule win, the category rule win, or do you need one rule for "G3 and Contract together"?
3. Who sets a person's grade: HR on Add and Edit Employee (and on the offer for a new joiner), or only when a promotion is completed, as today?
4. Once the list exists, must promotions and internal jobs choose only from it, and may we match grades already typed (like G5) to the list and show the rest as "not on the list"?
5. Should only probation and notice differ by grade first, or leave days and task deadlines too?

## Recommendation
Build Option A now: it is the owner's "first part, small" (D29), has a real reader today, needs no migration and leaves the Resolver that every area shares alone. Hold B2 and B3 until questions 2 and 3 are answered, because the precedence (my default: employee > department > grade > category > organisation) and where a grade is stored decide the Resolver work. Start A after the B11 track commits `SettingDef.php`, `copy.ts`, `types/master-setup.ts`, `master-setup-console.tsx` and `config/master_setup.php`, or edit those by line only.
