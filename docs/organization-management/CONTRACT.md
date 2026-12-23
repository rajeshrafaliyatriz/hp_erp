# CONTRACT: Organisation Management build (23 Dec 2026)

This file is the only agreement between the tracks. A track reads it first, builds to it, and reports where reality forced a change. A change to this file is made by the integrator (the main session) only.

Evidence behind each decision: `01-EVIDENCE.md`, `02-CROSSWALK.md`, `_evidence/E1-drawer-inventory.md` (front end), `_evidence/E2-backend-crosswalk.md` (back end). Design rules: `DESIGN-LEDGER.md`. The owner's 14 points word for word: `_original/TASK-AS-PASTED.md`.

## 0. Ground rules for every track

1. **Repos and branches.** Back end `d:\Vivek Work\laravel\hp_erp`, branch `Milan-2`. Front end `d:\Vivek Work\next\g2gv0`, branch `milan1`. Same working tree, no worktrees, no other branches. **Never run `git add`, `git commit`, `git push`, `git checkout`, `git stash` or `git reset`.** The integrator commits. Do not touch a file that is not on your list; if you need one, say so in your report.
2. **Never write a password, token or real e-mail address** in a file, a test or a report. Tests use sentinel tenant ids such as 91001 and invented names.
3. **Database.** Nothing is applied to dev or live. You write migration files and prove them on the local scratch database (below) or in-memory sqlite. No `php artisan migrate` without `--path` and `--pretend`/`--database` pointing at the scratch database.
4. **Migrations** follow `docs/agentic-crm/DB-RULES.md`: additive and nullable; no foreign keys; tenant column `sub_institute_id` BIGINT UNSIGNED NOT NULL; guarded and repeatable with `information_schema` (not `Schema::hasTable` on live, not the bound `SHOW COLUMNS LIKE ?` form); no JSON column type (live is MariaDB 10.1: use TEXT); index keys under 767 bytes; names sort after `2027_01_26_090000_create_release_tables.php`; one change set per file; a working `down()` for schema files.
5. **Every route** has its own tenant rule: the tenant comes from the token, never from the request. A person from another tenant answers 404. A person in the tenant the viewer may not see answers 403. Soft deletes where the table has `deleted_at`.
6. **Every write leaves one audit entry** through the Audit catalogue (add; do not restructure). Personal data is never put in an audit entry: the entry says what kind of thing changed, not its value (section 9).
7. **No control without a working effect.** A button, a field, a tab that saves nothing is removed.
8. **Tests are targeted** (the owner asked for small proofs): PHPUnit for your own new classes; for the front end `npm run typecheck`, ESLint on changed files, and the node tests of the files you touch. Do not run the whole suite.
9. **Report format.** At the end: files changed (path and one line), commands run with their outcome, what you could not verify, findings (OM-numbers continue from `00-PROGRESS.md`), and every place you departed from this contract and why.
10. **Local scratch database (optional).** MariaDB 10.11 on 127.0.0.1 port 3399, database `hp_erp_om`, user `root`, no password, strict mode, empty (the integrator runs it; it has nothing from dev or live). Tables the repo does not create (`tbluser`, `tblmenumaster_g2g`, …) must be stubbed by your own test code.
11. **Response envelope** for every new route: success `{ "status": 1, "message": "…", "data": … }`; refusal `{ "status": 0, "message": "<one plain sentence>" }` with the HTTP code in section 3. Messages are for people: no table names, no ids, no stack words.

## 1. Tracks and file ownership

| Track | Owns | Never touches |
|---|---|---|
| **A. Employee record back end** (hp_erp) | `app/Providers/EmployeeRecordServiceProvider.php`; `app/Domain/EmployeeRecord/**`; `app/Http/Controllers/Api/EmployeeRecord/**`; `routes/employee_record.php`; migrations `2027_01_27_100000`, `…100100`, `…100200`; `resources/data/locations/dial-codes.json`; `app/Domain/Audit/Catalogue/EmployeeRecord.php`; `tests/Feature/EmployeeRecord/**`. **Shared patches, made last, once, small:** `EmployeeDirectoryController.php`, `DocumentLibraryController.php`, `tbluserController.php`, `app/Domain/Audit/Catalogue/People.php`, the Audit catalogue index file, `app/Domain/Audit/Routes/Hrms.php` | everything under `app/Domain/OrgProfile`, `OrganizationProfileController`, `routes/org_profile.php`, any front-end file, `bootstrap/providers.php` (integrator) |
| **B. Drawer shell and people sections** (g2gv0) | `components/domain/organization/employee-directory-sheets.tsx`; `components/shared/scaffolds/record-drawer.tsx` and its test; `edit-employee/personal-info-tab.tsx` and a new `edit-employee/profile/**`; new `edit-employee/attendance-tab.tsx`; `documents-tab.tsx` (replaces `upload-doc-tab.tsx`); `certificates-tab.tsx`; new `history-tab.tsx`; `employee-transfer-dialog.tsx`; `employee-transfer-history.tsx` (delete when unused); `lib/fields/edit-employee-tab.test.tsx`; `lib/fields/unslop-design.test.ts`; tests for what it adds | `job-role-tab.tsx`, `skills-competencies-tab.tsx` and everything under `edit-employee/job-role/**`, `edit-employee/competencies/**`, `skills-tab.tsx`; `services/organization/employee-profile-service.ts` |
| **C. Organisation Profile and sidebar** (both) | g2gv0: `organization-information.tsx`, `organization-profile-tabs.tsx` and the files only they use; hp_erp: `app/Providers/OrgProfileServiceProvider.php`; `app/Domain/OrgProfile/**`; `app/Http/Controllers/Api/Organization/SisterCompanyController.php`; `routes/org_profile.php`; migration `2027_01_27_100300`; the sidebar migration `2027_01_27_110000_reorder_organisation_sidebar_rows.php` and its helper under `docs/organization-management/_evidence/sidebar/`; `tests/Feature/OrgProfile/**`. **Shared patches, last:** `OrganizationProfileController.php` (`save`, `show` only), `app/Domain/Audit/Catalogue/Organization.php` | the drawer; Track A and B files |
| **D. Job role and capability sections** (g2gv0; starts when a slot frees) | new `edit-employee/job-role-tab.tsx` and `edit-employee/job-role/**`; new `edit-employee/skills-competencies-tab.tsx`, `edit-employee/competencies/**`, `skills-tab.tsx`; `services/organization/employee-profile-service.ts`; tests for them; deletes `jobrole-tasks-tab.tsx`, `lor-tab.tsx`, `jobrole-skill-tab.tsx`, `competency-assessment-tab.tsx` (and the two unused orphans) only after its replacements pass | the shell and the files of B |
| **Integrator** (main session) | `bootstrap/providers.php` (two lines); `services/organization/employee-record.ts` (the typed client, section 8); the stub tab files D replaces; every commit; every push; the trial merge; the final report | |

At most three tracks run at once. B and D meet at one place only: the shell imports `JobRoleTab` and `SkillsCompetenciesTab` with the props in section 7.

## 2. Tables and columns (all additive, all nullable or defaulted, all guarded)

### 2.1 `employee_emergency_contacts` (migration `2027_01_27_100000_create_employee_emergency_contacts_table.php`)

| Column | Type | Rule |
|---|---|---|
| id | BIGINT UNSIGNED, auto | |
| sub_institute_id | BIGINT UNSIGNED NOT NULL | tenant |
| user_id | BIGINT UNSIGNED NOT NULL | the employee (`tbluser.id`) |
| full_name | VARCHAR(150) NOT NULL | |
| relationship | VARCHAR(30) NOT NULL | a code from Options (2.5) |
| relationship_other | VARCHAR(60) NULL | required when relationship is `other` |
| phone_country_code | VARCHAR(6) NOT NULL | e.g. `+91` |
| phone_number | VARCHAR(20) NOT NULL | digits only |
| alt_phone_country_code | VARCHAR(6) NULL | |
| alt_phone_number | VARCHAR(20) NULL | digits only |
| email | VARCHAR(191) NULL | |
| is_primary | TINYINT(1) NOT NULL DEFAULT 0 | at most one per person, kept by the service inside a transaction |
| sort_order | SMALLINT UNSIGNED NOT NULL DEFAULT 0 | |
| created_by, updated_by, deleted_by | BIGINT UNSIGNED NULL | |
| created_at, updated_at, deleted_at | TIMESTAMP NULL | soft delete |

Index `(sub_institute_id, user_id, deleted_at)`. No foreign keys. Up to **5** live contacts per person.

### 2.2 `employee_responsibilities` (migration `…100100_create_employee_responsibilities_table.php`)

`id`, `sub_institute_id` (NOT NULL), `user_id` (NOT NULL), `level` TINYINT UNSIGNED NOT NULL (1 to 7), `title` VARCHAR(150) NOT NULL, `details` VARCHAR(500) NULL, `sort_order` SMALLINT UNSIGNED DEFAULT 0, `created_by`, `updated_by`, `deleted_by`, `created_at`, `updated_at`, `deleted_at`. Index `(sub_institute_id, user_id, deleted_at)`. Up to **20** per person.

### 2.3 `tbluser.country_code` (migration `…100200_add_country_code_to_tbluser.php`)

`country_code` CHAR(2) NULL, placed after `pincode`. Existing rows stay NULL. Nothing back-fills it. The migration checks `information_schema` for the column before adding, and `down()` drops it only if present.

### 2.4 `org_details` structured registered address (Track C, migration `…100300_add_structured_registered_address_to_org_details.php`)

Six nullable columns: `registered_address_line1` VARCHAR(191), `registered_address_line2` VARCHAR(191), `registered_city` VARCHAR(100), `registered_state` VARCHAR(100), `registered_postal_code` VARCHAR(20), `registered_country_code` CHAR(2). The old `registered_address` TEXT stays and is still written (the joined string) because Onboarding proof, Talent offers, the AI source and the legacy settings page read it.

### 2.5 Fixed lists in code (`app/Domain/EmployeeRecord/Options.php`)

- Relationships (code, label): `mother` Mother, `father` Father, `spouse` Spouse, `brother` Brother, `sister` Sister, `son` Son, `daughter` Daughter, `guardian` Guardian, `friend` Friend, `relative` Other relative, `other` Other.
- Reporting methods (stored text, label): `Direct` Direct, `Matrix` Matrix. A stored value outside the list (for example `Indirect`, `Email`, free text) is returned as `other_value` and shown, never blanked.
- Dial codes: `resources/data/locations/dial-codes.json` (ISO 2 letters to calling code; copied byte for byte from `docs/organization-management/_evidence/dial-codes.json`, provenance beside it). Country names come from `resources/data/locations/countries.json`.

## 3. Rights and error codes (all new routes)

- **Read** (a person's record): the person themselves, or `SubjectAuthority::HR_ELEVATED`, or the person's `PEOPLE_MANAGERS` (use the same helpers `AuditViewer::canViewHistoryOf` uses; do not copy them).
- **Write**: profile `admin` or `hr` (route middleware `profile:admin,hr`), plus, for emergency contacts only, the person themselves.
- **Refusals:** no token 401; wrong profile on a write route 403 (the middleware's own answer); a person who is not in the viewer's tenant 404 `The person was not found.`; same tenant but no right to read 403 `You do not have access to this person's record.`; validation 422 with the first error as `message` and `errors` as the field map; over a limit 409 `You can keep up to 5 emergency contacts.` (5 or 20 as the case is).

## 4. New routes (Track A), file `routes/employee_record.php`, prefix `api/employee-record`, middleware `['api', 'api.token']` and, on writes, `profile:admin,hr` (emergency-contact writes: no profile middleware; the controller allows self or admin/hr)

### 4.1 `GET api/employee-record/options`

Any signed-in person. `data`:
```
{ "relationships":[{"code":"mother","label":"Mother"}, …],
  "dial_codes":[{"country_code":"IN","dial_code":"+91","name":"India"}, …],   // India first, then A to Z by name
  "reporting_methods":[{"value":"Direct","label":"Direct"},{"value":"Matrix","label":"Matrix"}],
  "limits":{"emergency_contacts":5,"responsibilities":20} }
```

### 4.2 Emergency contacts

- `GET api/employee-record/{id}/emergency-contacts` -> `data:{ "items":[{id, full_name, relationship, relationship_label, relationship_other, phone_country_code, phone_number, alt_phone_country_code, alt_phone_number, email, is_primary}], "can_edit":bool, "max":5 }`. Primary first, then oldest.
- `POST …/emergency-contacts` body `{full_name, relationship, relationship_other?, phone_country_code, phone_number, alt_phone_country_code?, alt_phone_number?, email?, is_primary?}` -> 201 `data:{item}`.
- `PUT …/emergency-contacts/{contactId}` same body, every key optional -> 200 `data:{item}`.
- `DELETE …/emergency-contacts/{contactId}` -> 200. If the primary is removed the oldest remaining becomes primary.
- Validation: `full_name` 2 to 150 characters; `relationship` in the list; `relationship_other` required only for `other`, at most 60; `phone_country_code` one of the dial codes; `phone_number` after removing spaces, hyphens, brackets and a leading zero must be digits only, 4 to 14 long; for `+91` exactly 10 digits starting 6 to 9; the first contact becomes primary; setting `is_primary` clears it on the others; `email` valid at most 191.
- A contact id that is not this person's, or is deleted, is 404.

### 4.3 Level of responsibility and responsibilities

- `GET api/employee-record/{id}/responsibility` -> `data:{ "level": {"number":3,"name":"Apply","essence":"…"} | null, "levels":[{"number":1,"name":"Follow"}, … 7], "items":[{id, level, level_name, title, details, created_at}], "can_edit":bool, "max":20 }`. `level` is worked out from `tbluser.subject_ids`: the value may be one row id or a comma list; take the first id that exists in `s_level_responsibility`; return its `level`; `name` is its `guiding_phrase`. A stored value that matches no row returns `level:null` (never an error).
- `PUT api/employee-record/{id}/level` body `{ "level": 1..7 | null }` (admin, hr) -> 200 `data:{level}`. Writes `tbluser.subject_ids` = the **lowest row id of that level** (the same value `referenceData` hands out today); `null` clears it. Leaves one audit entry (`employee.level_changed`) with the level names before and after.
- `POST api/employee-record/{id}/responsibilities` body `{level, title, details?}` -> 201; `PUT …/responsibilities/{rid}`; `DELETE …/responsibilities/{rid}`. `title` 3 to 150, `details` at most 500, `level` 1 to 7.
- The levels' descriptive text (attributes, business skills) is not repeated here: the screen reads `GET api/competency/library/levels-of-responsibility` (exists) for it.

### 4.4 Reporting

`GET api/employee-record/{id}/reporting` -> `data:{ "manager":{id,name,employee_no,department}|null, "method":{"value":"Direct","label":"Direct","is_listed":true,"other_value":null}|null, "chain":[{id,name,employee_no,department}] (the manager's managers, at most 5, stops at a loop), "direct_reports":[{id,name,employee_no,department}] (at most 50, active people), "direct_report_count":int, "manager_receives":["leave","expense claims","advances","travel"] }`. The last key states what the manager is asked to approve for this person today, read from the approval code on 23 Dec (E2 section 4); it is a constant in `ReportingReader` with a comment naming those files.

### 4.5 Certificates

`GET api/employee-record/{id}/certificates` -> `data:{ "items":[ … ], "counts":{"total":n,"valid":n,"expiring":n,"expired":n} }`. Each item:
```
{ "id":"lms:12" | "credential:7" | "upload:55",
  "source":"lms" | "credential" | "upload",
  "title":"…", "issuer":"…"|null, "number":"…"|null,
  "issued_on":"YYYY-MM-DD"|null, "expires_on":"YYYY-MM-DD"|null,
  "state":"valid"|"expiring"|"expired"|"pending"|"superseded"|"revoked",
  "days_to_expiry":int|null,
  "library_document_id":int|null,
  "download":{"path":"/lms/learning/certificates/12/download"} | {"path":"/account/documents/55/download"} | null }
```
Sources: `lms_certificates` where `user_id` = the person and (`sub_institute_id` = tenant **or NULL**), not deleted, newest first; `s_competency_certifications` where `user_id` = the person and tenant, not deleted; Library documents of `document_type = 'certificate'` owned by the person. Library rows that are only index copies of the first two (`document_type` `lms_certificate`, `competency_certificate`) are **not** listed again; they give `library_document_id` to the item they copy (match on `source_system`, `source_table`, `source_id`). `expiring` = expires within 60 days. A viewer without the right gets 403, never somebody else's data. The front end downloads through the `download.path` with the bearer header, never with a token in a URL.

### 4.6 History

`GET api/employee-record/{id}/history?cursor=&group=` -> `data:{ "items":[ … ], "next_cursor":string|null, "recorded_since":{"profile":"ISO"|null,"address":…,"job":…,"reporting":…,"status":…,"schedule":…,"transfer":…,"emergency":…,"responsibility":…} }`. Page size 30. Newest first. Each item:
```
{ "id":"audit:123" | "transfer:77" | "designation:9",
  "group":"profile"|"address"|"job"|"reporting"|"status"|"schedule"|"transfer"|"emergency"|"responsibility",
  "occurred_at":"ISO 8601 with offset",
  "title":"Department changed",
  "changes":[{"label":"Department","from":"Sales"|null,"to":"Finance"|null,"hidden":false}],
  "note":"…"|null,
  "actor":{"id":12,"name":"Asha Mehta"}|null }
```
Rules: names, never ids (department, centre, job role, person, profile role, shift, status words); `hidden:true` and no values for personal fields (address lines, PIN, bank, emergency contact name, number, email); the transfer `note` (the reason) only for `HR_ELEVATED`; a department move written by `update()` and by `s_mobility_transfers` within two minutes is one item (prefer the transfer record); `recorded_since[group]` is the earliest time an entry of that group exists for this tenant (cached ten minutes), `null` if none; nothing is back-filled; entries older than that are simply absent and the screen says so. Sources: the audit store (`employee.updated`, `employee.role_assigned`, `employee.role_changed`, `employee.level_changed`, `employee_reporting_line.changed`, `hrms.employee_status_changed`, shift events, the new emergency and responsibility events), `s_mobility_transfers`, `org_designation`/`mobility.promotion`. Read gate as section 3.

## 5. Shared patches by Track A (last, once, as small diffs; the integrator re-reads every line)

1. `EmployeeDirectoryController`: `WRITABLE` + `country_code`; `rules` + `'country_code' => 'nullable|string|size:2|exists_in_countries_list'` (a closure against `countries.json`); `findForTenant` select + `country_code`; `subject_ids` must name an existing `s_level_responsibility.id`; `update` response carries `data.ignored: [keys]` for keys sent but not writable (still 200); `show()` returns the record through `ProfileVisibility::redact` and drops `bank_name`/`branch_name` unless the viewer is self, `HR_ELEVATED` or a `PEOPLE_MANAGER` of that person; when `reporting_manager_id` changes, emit `employee_reporting_line.changed` exactly as `ReportingLineController::applyOne` does (same payload shape); `transfer()` writes through `EmployeeChanges` (department and centre); the stale comment at `:111-129` ("written by nothing") is corrected.
2. `DocumentLibraryController`: `storeForEmployee`/`fileDocument` keep the typed `title` (trimmed, 3 to 191) and set `title_source = 'user'`; `forEmployee` accepts `kind` = `files` (hides `lms_certificate` and `competency_certificate`), `certificates` (only those and `certificate`), `all` (default, today's behaviour).
3. `tbluserController`: guard the null job role at `edit` `:1346` and at `show` `:1859`/`:1870` (return empty components, never an exception); for API calls the tenant must equal the token's tenant (else 403); if that needs more than a few lines, stop and report instead.
4. Audit `Catalogue/People.php`: declare `address`, `address_2`, `pincode`, `bank_name`, `branch_name` with `'class' => 'changed_only'`; `city`, `state`, `country_code`, `reporting_method` plain; `subject_ids` as "Level of responsibility"; the label "Centre" at `People.php:34` becomes "Center" (the product says Center everywhere else; decision D8). `Routes/Hrms.php`: adopt the transfer and bulk-centre routes if the pattern allows it.
5. New catalogue file `Catalogue/EmployeeRecord.php` registered where the others are: `employee.emergency_contact_added|changed|removed` (details: relationship and is_primary only), `employee.responsibility_added|changed|removed` (details: level and title), `employee.level_changed` (before and after as names).

## 6. Track C back end (hp_erp)

- Provider `OrgProfileServiceProvider` loads `routes/org_profile.php`, prefix `api/organization`, middleware `['api','api.token','profile:admin,hr']`:
  - `POST api/organization/sister-companies` (multipart allowed) -> 201 `data:{item}`; `POST api/organization/sister-companies/{id}` update, keys optional, `remove_logo` flag, logo file optional (the stored logo is kept unless a new file or `remove_logo` arrives) -> 200; `DELETE api/organization/sister-companies/{id}` -> 200. Fields and rules are the ones `OrganizationProfileController::save` already validates for a sister (`legal_name` required). Tenant: the row's `sub_institute_id` must equal the token's; else 404.
  - Delete safety: `SisterCompanies::dependencies($id)` returns the list of things that refer to the row (empty today, E2 section 10); delete is refused with 409 and the names of the things when the list is not empty; otherwise a hard delete (the table has no soft delete). The stored logo file is left on disk.
  - Audit entries `organization.sister_company_added|changed|removed` (legal name only).
- `OrganizationProfileController::save`: accepts the six structured address keys (2.4), writes them and still writes the joined `registered_address`; when `sister_companies` arrives from an old client (it sends six fields per sister and no logo, so today it erases GSTIN, PAN, phone, e-mail, website and logo of every existing sister: E1 15.1), a row whose `legal_name` matches an existing row (case-insensitive) keeps every stored column that the payload does not carry (`gstin`, `pan`, `mobile_no`, `country_code`, `email`, `website`, `logo`). `show` returns `registered_address_parts:{line1,line2,city,state,postal_code,country_code,parsed}` (`parsed:true` when built by parsing the old string against the geo master, `false` when read from the columns); when the parse is not confident `line1` holds the whole string and the other parts are null.
- Sidebar migration (written, not applied): matches rows by `access_link`; changes only `sort_order`, `parent_id`, `level`, `icon`; never `status = 0` on a row that holds rights; stores a before-image before changing (file under `_evidence/sidebar/`), has a working `down()` that restores from that image, and a dry-run helper that prints the tree before and after for a given host. Target order is in section 10.

## 7. Front-end contract between B and D (the shell and the two tabs D writes)

The shell (B) renders at most seven tabs, in this order, ids and labels: `profile` Profile; `attendance` Attendance; `documents` Documents; `job-role` Job role; `skills` Skills and competencies; `certificates` Certificates; `history` History. Each tab body is lazy-loaded and mounted only when active, scrolls inside the drawer's one body region, and keeps its unsaved edits when the shell re-renders (the shell builds `employee` once with `useMemo`; the profile form resets only when `employee.id` changes or after a save).

```ts
// edit-employee/job-role-tab.tsx   (Track D; the integrator creates a stub first)
export type JobRoleTabProps = {
  employee: Employee                       // merged list row + detail, memoised by the shell
  profileData: EmployeeProfileFullResponse | null   // the legacy edit payload, as today
  referenceData: ReferenceData | null
  canEdit: boolean                         // HR (admin or hr): isHrAdmin(role)
  onNotice: (message: string) => void
  onProfileChanged: () => Promise<void>    // the shell reloads profileData and the list row
}
export function JobRoleTab(props: JobRoleTabProps): JSX.Element

// edit-employee/skills-competencies-tab.tsx   (Track D)
export type SkillsCompetenciesTabProps = {
  employee: Employee
  profileData: EmployeeProfileFullResponse | null
  canEdit: boolean
  canEditDefinition: boolean               // isHrAdmin(role): links to the Library editors
  onNotice: (message: string) => void
  onProfileChanged: () => Promise<void>
}
export function SkillsCompetenciesTab(props: SkillsCompetenciesTabProps): JSX.Element
```
Both tabs load their own extra data (readiness, gap, kasba items, capability progress, responsibility) and own their loading, empty and error states. The shell passes nothing else and keeps no handler for them (the old handlers in the shell are deleted by B; D copies the logic it needs from the version in git HEAD).

`canEdit` is not a hard-coded attribute anywhere: it is `isHrAdmin(user?.role)` from the shell, and each tab also copes with a server 403 by showing one plain sentence.

## 8. The typed client the integrator provides

`services/organization/employee-record.ts` exports `employeeRecordService` with: `options`, `emergencyContacts.{list,add,update,remove}`, `responsibility.{get,setLevel}`, `responsibilities.{add,update,remove}`, `reporting`, `certificates`, `history`, `sisterCompanies.{add,update,remove}`, and the TypeScript types for every response in section 4. Tracks import it and do not edit it.

## 9. Personal data rules

- Address, PIN, bank text, emergency contact name, number and e-mail are personal data. Readable by the person, their managers and HR, enforced on the server; not in URLs; not in logs; not in audit values (the audit says the field changed, `hidden:true` in History).
- `show()` stops handing address and bank text to every signed-in person in the tenant (5.1).
- Certificate downloads and document downloads carry the bearer header, never a token in the query string.

## 10. Sidebar target (Track C; `tblmenumaster_g2g` rows matched by `access_link`)

Same look as the Sales rows: second-level rows are flat leaves under the module root with no icon. Order, top to bottom, under `/module/organizational-management`:

| Order | Row | access_link (as it exists today) |
|---|---|---|
| 10 | Organization Profile | `…/organization-setup/organization-profile` |
| 20 | Department Management | `…/organization-setup/department-management` |
| 30 | Centers | `…/organization-setup/centers` |
| 40 | My Department Documents | `…/organization-setup/my-department-documents` |
| 50 | Employee Directory | `…/user-management/employee-directory` |
| 60 | Role and Permissions | `…/user-management/role-and-permissions` |
| 70 | Compliance Library | `…/compliance-and-discipline/compliance-library` |
| 80 | Disciplinary Library | `…/compliance-and-discipline/disciplinary-library` |

The three group rows ("Organization Setup", "User Management", "Compliance and Discipline") are kept only if the integrator's read of dev and db3 shows they hold rights that a flat list would lose; the default is to move the leaves up under the module root and leave the empty groups in place (the tree hides a group with no visible child) rather than delete or hide them. Readiness Gates, Guided Setup and Shift Master were retired on 22 Dec: the migration only checks they are gone and does nothing to them. The exact current rows and ids on each host are read first (read-only); the migration never uses an id. The shell draws an icon only for a row directly under the module (`gtg-sidebar.tsx:116-124`), so every leaf moved up gets `icon = NULL`, as the Sales cleanup did.

## 11. Deploy order and safety

- Either order works. The screens call new routes; on an old backend a route answers 404 and the tab shows one plain sentence ("This part is not available yet on this server") instead of failing. The new back end alone changes nothing a user sees except the fixes in section 5.
- Migrations are applied by the owner's word only, one file at a time, with `--path` (commands in each PR). The code works while a table or column is absent: readers return an empty answer, writers answer 409 "This feature is not ready on this server yet." (Track A `Schema` guards through one helper that uses `information_schema`.)
- The sidebar migration is the last file and is applied only after the owner names it.
