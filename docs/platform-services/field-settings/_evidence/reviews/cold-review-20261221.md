# Cold review, 21 Dec 2026 (S16), saved unedited

Reviewer: one read-only agent given only `PROMPT-V2-APPROVED.md` and the code (brief: `briefs/COLD-REVIEW-2026-12-21.md`). Its report, verbatim:

---

COLD REVIEW, Field settings, 21 Dec 2026. Input: PROMPT-V2-APPROVED.md plus code only; no other doc under field-settings/ read; nothing run. hp_erp is Milan-2 and g2gv0 is milan1; both were checked for the committed state, with working-tree edits ignored.
Marks: MET = I saw the code do it. PARTLY. NOT MET. CANNOT TELL.

1. REQUIREMENTS
Opening paragraph
- Define a field once, on a screen: MET. routes/fields.php:35-67 and FieldService.php:43-124 create it. g2gv0 components/domain/fields/editor/field-panel.tsx is the screen.
- Appears, saves, validates where placed: MET for 40-odd registry entities. CustomFieldsGuard.php:50-95 and lib/fields/use-custom-fields.ts:119-133. All 13 CRM create-*-modal.tsx use the hook.
- Filters: PARTLY. Only the Employee Directory calls ListFilter (EmployeeDirectoryController.php:240-255; a grep found no other controller). Number and date filters are equality only (ListFilter.php:268-287).
- Exports: PARTLY. The Directory CSV is built client-side from chunked reads (use-list-fields.ts:98-108) and is formula-safe (directory-csv.ts:13). Reports read values with the organisation predicate (ReportQueryExecutionService.php:452-457). No CRM list export knows custom fields.
- Imports: NOT MET. UserImportController.php has no custom-field code and import-employees-dialog.tsx has no mapping.
- Exactly the organisations it was made for: MET. FieldRepository.php:49-60, FieldResolver.php:187-228, ValueStore.php:295-300.
- No developer or redeploy: PARTLY. Defining a field needs none. A new kind of record needs a config entry, a guard entry and a form (config/fields.php:13-14 admits it).
- A first-time non-technical person does it all from the screen alone: CANNOT TELL for the usability; NOT MET for any organisation created after the migration (gap 1).
Scope
- Engine, Field settings screen, in-context link: MET. manage-fields-link.tsx; can_manage at ValueStore.php:93.
- Employee Add wizard, Edit, Profile, Directory column and filter: MET. add-employee-sheet.tsx, edit-employee/personal-info-tab.tsx, employee-additional-details.tsx, custom-field-filters.tsx.
- Employee export: PARTLY (see above). Employee import mapping: NOT MET.
- Leave: MET. LeavePolicy.php, LeaveApplyDrawer.tsx, hrms_emp_leaves guard (config:447).
- CRM records: PARTLY. Forms and detail pages yes. No list columns, filters or exports.
- Stage B checklist, one row per module: CANNOT TELL. The checklist document is off-limits. FieldChecklistTest.php exists and I did not open it.
- Deferred items (defaults, placeholders, show-when, patterns, per-field import switches) stay out: MET. None found.
Part 1, raw material and evidence: CANNOT TELL (evidence is under docs/, off-limits).
Part 2, what exists and the decisions: CANNOT TELL. The code does honour "offered, each organisation switches on or off" (FieldResolver.php:223) and per-field reach (FieldService.php:571-589).
Part 3, contract
- Entity registry: MET. config/fields.php, EntityRegistry.php:103-139 (problems() flags an entity with no known policy). Served by Catalogue. The census cross-check was not seen. CRM entries have `built_in => []` (config:1127,1135), so "built-in fields" is PARTLY.
- Definitions: MET. Nine types (FieldType.php:45-48). Key, type and scope are immutable (FieldService.php:135-139). Choices keep stable values and a removed choice goes inactive (:785-826). Number bounds, presets, roles, sensitive, up/down, active or hidden are all there.
- "Required per surface": PARTLY. It is one boolean per field. A missing key is an error only on create (GuardValidation.php:61-66).
- One resolver: PARTLY. ValueStore, Catalogue, ReportFields and ListFilter use FieldResolver; import does not.
- Values: PARTLY. Organisation predicate MET. Sort casts to DECIMAL (ListFilter.php:177-187); filter is equality only. Hiding never deletes (FieldService.php:222-236). Renames touch no values. No runtime DDL. "Every legacy reader pinned": CANNOT TELL (FieldSettingsCharacterisationTest not opened).
- One guard: MET for registered routes (CustomFieldsGuard.php:50-95). Gaps 2, 4 and 5 below.
- Rights, own right: MET. Hidden menu row (migration 2027_01_16_094000) and gate (routes/fields.php:32-33). The OR syntax matches RequirePlatformRight.php:91-97. FieldRights asks per entity (FieldRights.php:40-62).
- Rights, tenant: MET. ActorFactory.php:36-71 takes the organisation from the token. Tenant-less accounts are refused (ValueStore.php:269-276). Deleted rows and delegate rows are not records (RecordLocator.php:76-83).
- Rights, record policies: MET. PolicyFactory fails closed on an unknown type.
- Making a field global: PARTLY. Platform owner only, dry-run preview, withdraw while nobody else has answers (FieldService.php:354-426). No cross-organisation preview for hiding an offered field (gap 8).
- Audit and masking: MET for the new API (FieldAudit.php; sensitive answers are `changed_only`). The old definition routes are not audited (gap 3).
- Hierarchy truth table: PARTLY. Parent lookup is the real `school_setup.parent_sub_institute_id`. The vectors run against PHP only. ScopeVectorsTest.php:14 says there is deliberately no TypeScript resolver, which contradicts "PHP and TypeScript".
Part 4, build
- Registry, dictionary, resolver, one hook and component: MET. lib/fields/use-custom-fields.ts and components/domain/fields/custom-fields-section.tsx.
- Old import path kept: MET. edit-employee/custom-fields-section.tsx is a shim.
- Employee thin slice first: CANNOT TELL (needs history).
- Editor: MET in source. Record picker, section preview, four choices plus "More", up/down buttons (field-row.tsx:80-83), scaffolds reused (field-panel.tsx:10-14).
- Unslop, impeccable and design passes at three widths; FS-001 findings repair: CANNOT TELL.
- "Every control calls a real endpoint": CANNOT TELL. lib/platform/fields.ts still exports create, update and delete helpers that nothing imports (dead code).
Part 5, proof
- Tests exist (40 feature files, 10 unit files). FieldRouteMatrixTest.php generates its cells from Route::getRoutes() but covers only the field-settings routes, not the guarded host routes.
- Sentinels A and B are covered; C and the branch were not seen.
- Mutation proof, 100,000-answer scale check, axe, five-person test, byte-identical replies: CANNOT TELL. The skip-when-no-answers path exists (CustomFieldsGuard.php:90-92).
Part 6, limits: new-file discipline looks respected. Migration 090000 is additive, guarded and has a down(). Everything else (pushes, db3, the CRM log): CANNOT TELL.
Part 7, deliverables: CANNOT TELL (off-limits).

2. TOP GAPS, ranked (no cross-organisation break found; I looked hard at the answer read, the write, the filter and the report paths)
1. In-organisation disclosure of field definitions. ValueStore::form (ValueStore.php:77-98) asks the record policy only when a record id is given, and resolve() (:47-70) never asks it except for FILTER. Sensitive fields are masked only on list, export and filter (FieldResolver.php:250). Scenario: an ordinary employee calls GET /api/platform/field-settings/resolve/tbluser/create and gets every label, help line and choice, including a field the admin marked sensitive.
2. The guard speaks before the host's own authorisation. CustomFieldsGuard.php:59-86 runs in the `api` group ahead of route middleware. Scenario: an employee with no HR right POSTs {} to /api/employees-management. They get a 422 naming each required custom field id (`custom_fields.77`) instead of the host's 403.
3. The old definition routes still live (routes/platform.php:235-238) are weaker.
 - FieldConfigController takes the organisation from the hydrated scope (:147,209), not the token. It has no audit call.
 - destroy (:322-327) soft-deletes but leaves live_key set. Scenario: delete "Blood group" through the old DELETE, then create "Blood group" in the editor. The unique key rejects it with "You already have a field called Blood group. Open it", and a removed field can never be opened.
 - Also a delete route, against "deleting data only with my word".
4. Required and validation are bypassed on every unregistered creator. EmployeeDirectoryController.php:537-539 says TalentOfferController::accept creates employees the same way. Neither accept nor the CSV import is guarded. Scenario: HR imports 200 people while "Emergency contact" is required; all are created with no answer and no error.
5. crm_products has `guard => []` (config/fields.php:1135) but the editor still offers "Required" on it. sub-product-page.tsx:260 saves the answers after the host save through the older route. A product row then exists even if the required answer is refused. An uncommitted g2gv0 file, recruitment-action-drawer.tsx:174,450, calls entity `talent_interview_schedules`, which the registry lacks; it would be a dead control if committed.
6. "Required" is skipped for anyone who cannot edit the field. FieldResolver.php:269 sets required = required && editable. Scenario: a field is required with edit_roles = [hr_manager]; an hr_executive creates an employee and no 422 comes.
7. Administrators of organisations created after the migration have no Field settings right, so the whole screen is a 403 for them.
 - Migration 094 grants only existing administrator profiles (:99-125).
 - TenantProvisioner.php:361-366 provisions the Master Setup and Help Guide hidden rows but no Field settings row. The HEAD copy has no mention of Fields.
 - The module rows have add/edit/delete = 0 (migration comment). The "no developer" promise fails for new organisations.
8. Hiding an offered (platform) field affects every organisation at once, with no preview. FieldService::hide (:222-236) works on a platform field for a platform owner. impact() (:472-484) counts only the caller's organisation. Scenario: 12 organisations lose a required field from their forms; no screen says so first.
9. Number and date filters are equality only (ListFilter.php:268-287), so "salary above 50,000" cannot be asked. No other list gets columns, filters or sort.
10. Inferred, unverified: Non-Latin labels. makeKey uses Str::ascii then falls back to 'field' (FieldService.php:897-910,936-941). If a Gujarati or Hindi label does not transliterate, the second such field is refused as a duplicate. Also two minor items:
 - Marking a field sensitive later leaves earlier audit rows with plain values (FieldAudit.php:77 picks the type at write time).
 - A platform field's rename clash check uses organisation 0 (FieldService.php:143).

3. CLAIMS I CHECKED MYSELF (all by opening the code)
1. Tenant read predicate: ValueStore::read (:295-300), ListFilter whereExists (:124-132) and the report read (ReportQueryExecutionService.php:452-457) all carry sub_institute_id.
2. Organisation from the token, never a header: ActorFactory.php:36-71 and CustomFieldValueController.php:15-30 (older route now an adapter over ValueStore).
3. Gate string parses as intended: routes/fields.php:32-33 against RequirePlatformRight.php:91-97 (explode on '|').
4. Per-entity rights re-check: FieldRights.php:54-61 and FieldService::manageable (:494-523).
5. Immutable key, type and scope: FieldService.php:135-139.
6. The guard validates before the host, writes after 2xx, skips untouched replies: CustomFieldsGuard.php:76-94.
7. The guard does not use the record policy before the host: ValueStore.php:195-218 and :47-70.
8. Employee import does not know custom fields: grep of UserImportController.php for "custom" found nothing.
9. Only one list controller uses ListFilter: a grep over app/Http/Controllers found only EmployeeDirectoryController.php.
10. New organisations get no right: TenantProvisioner.php:361-366 at working tree; `git show HEAD:` of the file has no Fields, ProvisionRights or fields-configuration text.
Also verified: all 13 CRM create modals use the hook; hierarchy depth is two (GroupAccess.php docblock), so the single-parent lookup is right; CRM hosts return real 4xx codes (CrmLeadController.php:241-289), so the guard's "2xx only" test is sound for them.

4. NOT JUDGEABLE FROM SOURCE
- Rendering, design quality and the 1440, 1024 and 390 px layouts; the axe result; dead controls in a real browser; whether the wizard, editor and Directory behave as the tests claim.
- The five-people usability test; whether a first-time person can finish the three goal-card tasks.
- Behaviour on MariaDB 10.1 (the tests run on sqlite): the unique live_key, the information_schema guards, the 100,000-answer p95 under 300 ms, EXPLAIN plans.
- db3 and dev state: whether the migrations and fields:backfill-live-key were run, and live row counts. Whether any real organisation has legacy rows with NULL sub_institute_id that the new reads would skip.
- Whether the mutation harness results, the checklist rows and the Gujarati documents say what the code does.
- Whether Str::ascii transliterates Gujarati (gap 10).
