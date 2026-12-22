<!-- Copied from the approved plan of 2026-12-02. This file is the source of truth for the Organization Structure upgrade. -->

# Organization Structure upgrade — Organization → Institutes → Centers → Departments → Employees

> Written for: Milan (owner) **and for Antigravity** (the coding agent that will run the steps one by one).
> Tags: **verified** = measured on the real database or run; **read** = read in source; **inferred** = reasoning, not tested.
> Facts below were checked on 2026-12-02 on dev (202.47.117.220) and db3 (live, 128.199.17.97), read-only.

---

## 0. How to use this plan (read this first)

1. Do **one step at a time, in order**. Each step is small and leaves the product working (every change is additive).
2. Each step has: **Goal · Files · Do · Don't · 2-minute check · Done when**. Run **only** the 2-minute check. Do **not** run the whole test suite. Do **not** write long tests.
3. Commit after every step: hp_erp on branch `Milan-2`, g2gv0 on branch `milan1`. No new branches. Message: `org-structure step N: <title>`.
4. If a file or line number does not match what the step says: search for the quoted code. If still not found, **STOP and report**. Do not guess.
5. **Never touch db3 (live)** in steps 1–13. Step 14 is the only live step and needs the owner's "go".
6. Repo trap: this repo tracks **`docs/` in lowercase**. Create `docs/organization-structure/…`, never `Docs/`.

**Standing rules (apply to every step):**
- **DB rules** (`docs/agentic-crm/DB-RULES.md`): additive only; one migration file per change; new tables get `sub_institute_id BIGINT UNSIGNED NOT NULL`; **no foreign keys, no JSON** (live is MariaDB 10.1); guarded and repeatable; explicit `utf8mb4_unicode_ci`; name new files after the newest migration (`2027_01_01_170000…`) → use `2027_01_10_09xxxx_…`.
- **Tenant comes from the token, never from the request.** Use `$this->resolveApiIdentity($request)` (trait `ResolvesApiIdentity`) exactly like `app/Http/Controllers/HRMS/ShiftController.php`.
- **Guard every new read of a new column** with `OrgLocations::ready()` (step 1). Reason: live is migrated by hand; a deploy that lands before the migration must not return a 500. (Same idea as `GroupDelegates::markerColumnExists()`.)
- **Copy existing patterns. Do not refactor.** No new libraries. Do not rewrite big files (`organization-information.tsx` is 997 lines, `department-list.tsx` is 1562 lines): add small new components and mount them.
- Group admin helper accounts ("delegates", `tbluser.group_home_user_id` not null, `status` 0) never need a center and are never counted.

**Words used in this plan (keep them identical in code and UI):**

| Word | Meaning | In code |
|---|---|---|
| Organization | the parent institute, e.g. **Scholar Clone** | `school_setup` row that has children (`parent_sub_institute_id`) |
| Institute (branch) | a city branch, e.g. **Surat**, **Amreli**. It is a tenant | `school_setup` row, `sub_institute_id` |
| **Center** | a place inside ONE institute, e.g. **Adajan**, **Pal**, **Savarkundla**. **Not** a tenant | new table `org_locations`, column `location_id` |
| Department | a team, e.g. **Sales**. Linked to one center (or "institute-wide") | `hrms_departments` + `location_id` |
| Employee | a person | `tbluser` + `location_id` + `department_id` |

UI says **Center**. Code says `location` (the word "center" would clash with nothing, but `location_id` is the column name everywhere).

---

## 1. Goal (plain words)

An institute admin (for example Surat's admin) can:
1. Create their **centers** (Adajan, Pal) — no separate institute needed.
2. Create **departments inside a center** (Sales for Adajan, Sales for Pal), or an institute-wide department.
3. **Add an employee** by choosing the center first, then the department of that center.
4. **Transfer** an employee to another center and/or department, with a date and a reason, and see the **history**.
5. See the whole structure as a **tree** with counts, and filter people and the HR dashboard **by center**.

The group admin (Scholar Clone) sees all institutes, their centers and counts, and enters any institute with the existing switcher.

**Out of scope now (Phase 2, later):** moving an employee between institutes (changes the employee's tenant, rights and records); group overview by center; a department shared by many centers; approval chain for transfers (an existing one exists in Talent → Mobility); center filter on attendance / leave / payroll.

---

## 2. The hierarchy

```
 ORGANIZATION  Scholar Clone                    school_setup (parent)            ← exists (built 30 Nov)
 ├── INSTITUTE  Surat branch                    school_setup (child, tenant)     ← exists
 │    ├── CENTER  Adajan                        org_locations                    ← NEW
 │    │     ├── DEPARTMENT  Sales               hrms_departments.location_id     ← NEW column
 │    │     │     └── EMPLOYEE  Asha            tbluser.department_id + .location_id
 │    │     └── DEPARTMENT  Accounts
 │    ├── CENTER  Pal
 │    │     └── DEPARTMENT  Sales  (a different row from Sales@Adajan)
 │    └── (institute-wide) DEPARTMENT  HR       location_id = NULL
 └── INSTITUTE  Amreli branch
      └── CENTER  Savarkundla
            └── DEPARTMENT  Sales
```

Why a center is **not** an institute: an institute is a tenant (own login, rights, academic year, 224+ controllers read it). A center is only a place inside one tenant, so there is no new login, no new rights, and nothing existing changes.

---

## 3. What exists today (checked)

| Fact | Tag |
|---|---|
| `school_setup.parent_sub_institute_id` links branch → parent; `GroupAccess::children()`, `GroupOverviewService`, switcher, `/group` page exist | read (hp_erp `docs/multi-institute-hierarchy/00-PROGRESS.md`) |
| `hrms_departments` has `parent_id` (tree), `head_user_id`, `code`, `description`, `sort_order`, `status`. **No location column.** 1,255 rows dev / 1,248 live. No unique index; uniqueness is only in PHP (`DepartmentManagementController.php:221-226`, `:322-328`) | verified + read |
| `tbluser`: `department_id` yes; **no location/center column** (`branch_name` is a *bank* branch). Dev: 312 of 345 active employees have a department, live 290 of 323. **0** orphans, **0** cross-tenant links → safe to add a center link | verified |
| Existing transfer history `s_mobility_transfers` (same on dev and live, 103/105 rows): from/to department id+name, `effective_date`, `status`, `remarks`. **We extend it** with center columns instead of a new history table | verified |
| ~30 tables carry `department_id` (`DepartmentMergeService::DEPARTMENT_ID_TABLES`). Big one: `s_user_jobrole` = 5,105 rows over 595 departments. SOPs 21, policies 18, rules 4, projects 12, frameworks 26, job postings 134 | verified |
| `departments:dedupe` command merges departments with the same name under the same parent → **would merge Sales@Adajan with Sales@Pal** unless made center-aware | read |
| Free-text "location" exists in Talent (`s_user_jobrole.location`, `talent_mobility_requests.from_location`) — different meaning (job posting place). **Leave untouched.** `g2g_locations` / `hpbrain_locations` are Signals/other modules. **New table must be `org_locations`.** | verified |
| `org_details` (1 row per tenant, legal profile) and `org_sister_details` (external sister companies, 4–6 rows) are the Organization Profile data. Profile UI = `organization-information.tsx` (sections: Logo, Company Details, Contact, Address, Sister Companies, Structure Preview) | read |

---

## 4. Decisions (settled with the owner on 2026-12-02)

| # | Decision | Why |
|---|---|---|
| D1 | **One department row per center.** Sales@Adajan and Sales@Pal are two rows. Optional institute-wide department = `location_id NULL`. | Zero change to the ~1,300 existing places that use `department_id`. |
| D2 | Existing employees/departments stay **unassigned** (`location_id NULL`) until the admin assigns them. Center is **required only for NEW employees** once the institute has ≥ 1 active center. | Nothing breaks. No forced data move. |
| D3 | Transfer = **inside one institute** (center and/or department). Cross-institute = Phase 2. | Cross-institute changes tenant, rights, history. |
| D4 | Transfer history = existing `s_mobility_transfers` + 4 new nullable columns. | Reuse. The employee edit already writes this table on department change. |
| D5 | Because D1 duplicates what a department owns, **"Duplicate to other centers"** copies the department **and** (checkbox, default ON) its **job roles, SOPs, policies, rules**. | `Sales@Pal` must not start empty. Job roles must belong to the employee's exact department row (`EmployeeDirectoryController.php:1319-1325`). |
| D6 | Organization Profile is **not rewritten**. It gets tabs: **Profile** (existing component untouched) · **Institutes** · **Centers** · **Structure**. | The 997-line file is risky for a weak agent. |
| D7 | One new sidebar row only: **Centers** (under Organization Setup, after Shift Master). Everything else extends existing screens (owner rule: no duplicate screens). | Owner rule. |

---

## 5. Business rules (the contract — enforce in the backend, mirror in the UI)

| # | Rule | Enforced in |
|---|---|---|
| R1 | A center belongs to exactly one institute. Name is unique per institute (case-insensitive, ignore soft-deleted). | step 2 |
| R2 | A department has 0 or 1 center. `NULL` = institute-wide. | step 3 |
| R3 | Duplicate department check: conflict when same parent **and** same name **and** (either center is NULL **or** both centers are equal). So Sales@Adajan + Sales@Pal is allowed; Sales(institute-wide) + Sales@Adajan is a conflict. Ignore soft-deleted. | step 3 |
| R4 | A child department has the **same center as its parent** when the parent has one. Parent institute-wide → child may be any center or NULL. | step 3 |
| R5 | A department's center can change only if it has **no employees and no child departments**. Otherwise 409 "Transfer the employees first". | step 3 |
| R6 | Merging departments: source and target must have the **same center** (a centered source into a NULL target is allowed; a NULL source into a centered target is refused). | step 3 |
| R7 | Employee: if the department has a center, `employee.location_id` **must equal it** (auto-set when omitted). If the department is institute-wide, the center is free (any active center of the institute) or NULL. | step 4 |
| R8 | When the institute has ≥ 1 active center, **adding a new employee requires a center** (422 "Choose a center."). Enforce in `EmployeeDirectoryController::store` **only** — never in `EmployeeFactory` (the Talent offer-accept path uses it with no center). | step 4 |
| R9 | A center cannot be deleted while any department or employee points to it (409 with counts). It can be **deactivated** (hidden from pickers, links stay). | step 2 |
| R10 | Transfer inside one institute only; effective date today or past; reason required; writes history; takes effect immediately. If only the center changes and the employee's current department belongs to the old center, a department of the new center is required. | step 5 |
| R11 | `location_id` is **never** writable through the legacy user/import controllers (they copy any request key that is a `tbluser` column). Only the new validated paths set it. | step 4 |
| R12 | Delegates (group helper accounts) are ignored everywhere; they never need a center. | all |

---

## 6. Database design

### 6.1 Diagram (Mermaid; ASCII version in §2)

```mermaid
erDiagram
  school_setup ||--o{ school_setup : "parent_sub_institute_id (organization to institute)"
  school_setup ||--o{ org_locations : "sub_institute_id"
  org_locations ||--o{ hrms_departments : "location_id (nullable)"
  hrms_departments ||--o{ hrms_departments : "parent_id"
  hrms_departments ||--o{ tbluser : "department_id"
  org_locations ||--o{ tbluser : "location_id (nullable)"
  tbluser ||--o{ s_mobility_transfers : "user_id"
  org_locations ||--o{ s_mobility_transfers : "from/to_location_id"
```

### 6.2 New table `org_locations`
```
id                BIGINT UNSIGNED  AUTO_INCREMENT  PRIMARY KEY
sub_institute_id  BIGINT UNSIGNED  NOT NULL           -- the institute (tenant) this center belongs to
name              VARCHAR(191)     NOT NULL           -- "Adajan"
code              VARCHAR(50)      NULL               -- "SRT-ADJ"
address           VARCHAR(500)     NULL
city              VARCHAR(100)     NULL
state             VARCHAR(100)     NULL
pincode           VARCHAR(20)      NULL
phone             VARCHAR(30)      NULL
email             VARCHAR(191)     NULL
head_user_id      BIGINT UNSIGNED  NULL               -- center manager (a tbluser of the same tenant)
status            TINYINT(1)       NOT NULL DEFAULT 1 -- 1 active, 0 inactive
sort_order        INT              NOT NULL DEFAULT 0
created_by, updated_by, deleted_by  BIGINT UNSIGNED NULL
created_at, updated_at, deleted_at  TIMESTAMP NULL    -- nullable on purpose (live has explicit_defaults_for_timestamp OFF)
KEY org_locations_tenant_status_idx (sub_institute_id, status)
KEY org_locations_tenant_name_idx   (sub_institute_id, name)      -- NOT unique: soft deletes + uniqueness is in code
ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
```

### 6.3 Changes to existing tables (all nullable, additive)
| Table | Change |
|---|---|
| `hrms_departments` | `ADD COLUMN location_id BIGINT UNSIGNED NULL, ADD KEY hrms_departments_location_idx (sub_institute_id, location_id)` |
| `tbluser` | `ADD COLUMN location_id BIGINT UNSIGNED NULL, ADD KEY tbluser_location_idx (sub_institute_id, location_id)` |
| `s_mobility_transfers` | `ADD COLUMN from_location_id BIGINT UNSIGNED NULL, to_location_id BIGINT UNSIGNED NULL, from_location VARCHAR(191) NULL, to_location VARCHAR(191) NULL` (names are stored like the existing `from_department`/`to_department`) |

### 6.4 Migration files (one change each; copy the style of `2026_12_31_090200_create_group_admins_table.php` and `2026_12_31_090000_add_parent_sub_institute_to_school_setup.php`: guarded by `information_schema`, raw DDL for mysql/mariadb, Blueprint for sqlite, `down()` removes only what `up()` added)
1. `2027_01_10_090000_create_org_locations_table`
2. `2027_01_10_090100_add_location_id_to_hrms_departments`
3. `2027_01_10_090200_add_location_id_to_tbluser`
4. `2027_01_10_090300_add_location_columns_to_s_mobility_transfers`
5. `2027_01_10_090400_add_centers_menu_row` (step 2; copies `2026_11_18_100100_add_shift_master_menu.php`)

### 6.5 Helper `app/Support/OrgLocations.php`
- `ready(): bool` — memoized per app instance (`app()->instance(...)` like `GroupDelegates::markerColumnExists`): true only if table `org_locations` and the columns `hrms_departments.location_id`, `tbluser.location_id` exist.
- `tenantHasCenters(int $sid): bool` — active center count > 0 (returns false when not ready).

---

## 7. Backend design

### 7.1 Where things live
```
routes/api.php  ──►  Controllers  ──►  (small helper OrgLocations)  ──►  DB
  /org-locations         HRMS/OrgLocationController            (NEW)
  /departments-management HRMS/DepartmentManagementController   (edit)
  /employees-management   HRMS/EmployeeDirectoryController      (edit)
  /organization/structure Api/Organization/OrgStructureController (NEW)
  dashboard filter        Services/Dashboard/WorkforceMetricsService + HrDashboardService (edit)
```

### 7.2 API contract (JSON). All need `api.token`; writes are `profile:admin,hr`. Tenant = the token owner's.

**Centers** `Route::prefix('org-locations')` placed next to `Route::prefix('shifts')` (`routes/api.php:1713`)
- `GET /org-locations?status=1|0|all&q=` → `{status:1,data:[{id,name,code,address,city,state,pincode,phone,email,head_user_id,head_name,status,sort_order,departments_count,employees_count}]}`
- `GET /org-locations/{id}` → same item.
- `POST /org-locations` body `{name*,code,address,city,state,pincode,phone,email,head_user_id,status,sort_order}` → `201 {status:1,data:{…}}`; `409` duplicate name (R1); `422` validation (`head_user_id` must be a `tbluser` of the same tenant).
- `PUT /org-locations/{id}` same body.
- `DELETE /org-locations/{id}` → `409 {status:0,message:"This center still has 3 departments and 12 employees. Move them first, or deactivate the center."}` else soft delete (R9).

**Departments** (`DepartmentManagementController`)
- `index/show` add `location_id`, `location_name`; `index` accepts `?location_id=<id>|none`.
- `store/update` accept `location_id` (nullable, active center of the tenant) + rules R2–R5.
- NEW `POST /departments-management/{id}/duplicate` body `{location_ids:[3,4], copy_roles:true, copy_documents:true}` → `{status:1,data:{created:[{location_id,department_id,roles_copied,documents_copied}],skipped:[{location_id,reason}]}}`. Rules: same `department` name and `code`; `parent_id` kept only if the parent is institute-wide, else NULL; children are **not** copied; skip a center where R3 would conflict; all inside one transaction per center.
  - Copy tables: `s_user_jobrole` (when `copy_roles`), `department_sops`, `department_policies`, `department_rules` (when `copy_documents`). Build the column list from `SHOW COLUMNS` minus `id, department_id, created_*, updated_*, deleted_*`, filter `deleted_at IS NULL`, so it never drifts.
- `merge` add R6. `applyEmployeeAssignment` (`:925-1109`): set the employee's `location_id` from the target department's center or skip the row with reason "Department is in another center" (the same skip pattern already at `:1010` and `:1026`).

**Employees** (`EmployeeDirectoryController`)
- `GET reference-data` adds `locations:[{id,name,code}]` (active only), `centers_required:boolean`, and every department row gets `location_id`.
- `POST /employees-management` and `PUT /{id}` accept `location_id` (R7, R8). Error text: 422 `{errors:{location_id:["Choose a center."]}}` / `"This department belongs to center Adajan."`.
- On `update`, history is written when **department OR center** changes (today only department: `:625-656`), now including from/to location id+name and department names.
- NEW `POST /employees-management/{id}/transfer` body `{to_location_id?, to_department_id?, effective_date?, reason*}` (R10) → `{status:1,data:{id,location_id,department_id,history_id}}`. Writes `tbluser`, one `s_mobility_transfers` row (`status Completed`), and emits `employee.role_assigned` like `update()` does. When the department changes, the job role is cleared (same as the existing assignment code).
- NEW `GET /employees-management/{id}/transfers` → `{status:1,data:[{id,effective_date,from_department,to_department,from_location,to_location,remarks,created_by_name,created_at}]}` newest first.
- NEW `POST /employees-management/bulk-center` body `{user_ids:[…≤200], location_id|null}` → `{status:1,data:{updated:12,skipped:[{id,reason}]}}`. Skips employees whose department is centered elsewhere. First assignment from NULL writes **no** history row.
- Legacy writers: add `location_id` to `NEVER_WRITABLE` in `app/Http/Controllers/user/tbluserController.php` (`:106`) and the same guard in `UserImportController` (`:76`) — they copy any request key that is a column (R11). `MobilityTransferController::completeTransferInProfile` (`:371-374`) derives `location_id` from the target department.

**Structure** NEW `GET /api/organization/structure` (any admin/hr token)
```
{status:1,data:{
  organization:{id,name},                         // parent if the caller's institute has one, else itself
  institutes:[{id,name,short_code,is_current,
     centers:[{id,name,status,departments_count,employees_count}],
     institute_wide:{departments_count,employees_count},
     unassigned_employees:N }] }}
```
Group admin (`GroupAccess::resolve`) → all branches (loop `GroupAccess::children` and call the same builder per id, like `GroupOverviewService`). Anyone else → own institute only. Employee counts: `status=1`, `deleted_at` null, `group_home_user_id` null.

**HR dashboard filter** (add; do **not** reuse the existing `location` key — it carries job-role strings for the competency widgets)
- `WorkforceMetricsService::activeEmployeeQuery` (`:55-75`) gets `?int $locationId` → `where('tbluser.location_id', …)`. Forward it in `headcount` (`:82`) and `departmentDistribution` (`:161`).
- **Trap:** `attendanceToday` (`:117-118`) applies its sub-select only `if ($departmentId !== null)` → make the condition `|| $locationId !== null`, or the attendance tile ignores the filter.
- `HrDashboardService::summary` (`:94-99,115`) reads `$filters['location_id']`; `filters()` (`:44-85`) returns new keys `centers` + `centers_available`; `ResolvesDashboardContext::dashboardFilters` (`:66-73`) adds `'location_id' => $this->activeFilter($request->input('location_id'))`.
- Employees with `location_id NULL` disappear when a center is picked → return an `unassigned` count so the UI can say "12 people have no center".

**Make existing tools center-aware:** `departments:dedupe` (`app/Console/Commands/DepartmentsDedupe.php`) and `DepartmentMergeService` group key must include `location_id` (never merge across centers).

### 7.3 Integrity command (read-only) `php artisan org:check [--connection=live]`
Lists: employees whose center ≠ their department's center; departments pointing at a missing/other-tenant/inactive center; child departments whose center ≠ parent's; employees with a center of another tenant. Prints counts + first 20 ids. Changes nothing. (DB-RULES rule 5: "a read-only integrity check".)

---

## 8. Frontend design (g2gv0)

### 8.1 Screens
```
Organization Setup (sidebar)
 ├── Organization Profile  ─ tabs: [Profile] [Institutes] [Centers] [Structure]
 ├── Department Management ─ + Center column, Center filter, Center in create/edit, "Duplicate to centers"
 ├── Shift Master
 └── Centers  (NEW)        ─ list + create/edit dialog (copy of Shift Master)
Employee Directory         ─ + Center column/filter, Center→Department fields, Transfer, History, bulk "Assign center"
HR Dashboard               ─ + Center filter (replaces the disabled "All Locations — n/a" select)
```
Wireframes:
```
CENTERS                                              [+ Add center]
 Name       Code     City    Manager    Depts  People  Status   ⋮
 Adajan     SRT-ADJ  Surat   R. Shah      4      18    Active   Edit · Deactivate · Delete
 Pal        SRT-PAL  Surat   —            3       9    Active

ADD EMPLOYEE (step 1 of the sheet)
 Center *     [ Adajan            ▾ ]      ← shown when the institute has centers; auto-picked when only one
 Department * [ Sales (Adajan)    ▾ ]      ← only departments of that center + institute-wide ones
 Job role     [ filtered by department ▾ ]

TRANSFER EMPLOYEE  (button in the employee drawer and row menu)
 From:  Adajan · Sales
 To center *     [ Pal ▾ ]    To department * [ Sales (Pal) ▾ ]
 Effective date  [ today ]    Reason *        [ ______________ ]      [Cancel] [Transfer]

STRUCTURE tab
 ▾ Scholar Clone (Organization)
   ▾ Surat branch                       27 people · 3 not assigned to a center
       ▾ Adajan                          18 people
            Sales 8 · Accounts 10
       ▸ Pal                              9 people
   ▸ Amreli branch                      12 people
```

### 8.2 Files (patterns to copy are named; open them first)
- **Centers screen:** copy `components/domain/organization/shift-master.tsx` → `center-master.tsx`; service copy of `services/organization/shifts.ts` → `centers.ts`; add `CENTERS_ACCESS_LINK = '/module/organizational-management/organization-setup/centers'` in `lib/gtg-navigation.ts` (near `:46`); import + `createLazyComponent` + a row in `hooks/content-map-m1.ts` (`:2-12`, `:14-22`, `M1_CONTENT :27-36`). No `app/` route file is needed. Screens mount with **no props**.
- **Shared fields:** new `components/domain/organization/center-department-fields.tsx` = Center `Select` then Department `Select` (options `!d.location_id || d.location_id === center`; clears the department when it no longer matches; hidden when the institute has no centers). Used by the add form (`employee-directory-parts/add-employee-sheet.tsx` `FormState :38-61`, `EMPTY_FORM :63`, `FIELD_STEP :82`, department Select `:306-319`) **and** the edit tab (`edit-employee/personal-info-tab.tsx` department Select `:255-261`). The edit tab's departments come from the legacy web route (`employee-profile-service.ts:34`, raw rows → `location_id` comes free; add `locations` to that response too).
- **Types/service:** `services/organization/employee-directory.ts` (`ReferenceData :97-107`, `listParams :185`, `EmployeeFilters :151`), `types/employee.ts`, `employee-directory.tsx` (`toEmployee :67`, `filters :195-238`).
- **Department UI:** `services/organization/index.ts` (`LaravelDepartment :123-138`, `createDepartment :698-706`, `updateDepartment :723` — bodies are built field by field, add `location_id`); `department-list.tsx` (`mapDepartments :131-160`, columns `:908-914`, filters `:289-311`); `department-create-wizard.tsx` (state `:89-90`, payload `:124-128`, Basics parent select `:264`); `edit-department-dialog.tsx` (`:50-64`, `:142-153`, `:172-177`); new `duplicate-department-dialog.tsx`.
- **Directory extras:** `bulk-actions-bar.tsx` ("Assign center"), new `employee-transfer-dialog.tsx`, history list inside `employee-directory-sheets.tsx` drawer.
- **Organization Profile tabs:** new `organization-profile-tabs.tsx` wraps the **unchanged** `organization-information.tsx` in the "Profile" tab; mount it at `content-map-m1.ts:28`. New small components: `institutes-tab.tsx` (uses `groupService.institutes()` + `/organization/structure`; visible only if `groupService.me().is_group_admin`; "Open" button reuses the switcher's `groupService.switchTo` + `applySwitchedSession`), `centers-summary.tsx`, `organization-structure-tree.tsx` (replaces the old "Structure Preview" card `:904`).
- **HR dashboard:** `services/dashboard/hr-dashboard.ts:49-53`, `hooks/use-hr-dashboard.ts:40` (add `locationId` to the query key), `components/domain/main-dashboard/hr/hr-dashboard.tsx:340-344`, `types/hr-dashboard.ts:87-89`.

---

## 9. System architecture

```
┌───────────────────────────── Browser (Next.js g2gv0) ─────────────────────────────┐
│ Screens: Centers · Department Mgmt · Employee Directory/Add/Transfer ·            │
│          Organization Profile (tabs) · HR Dashboard filter                         │
│ services/organization/{centers,index,employee-directory}.ts  ← apiClient + token   │
└───────────────────────────────────────┬───────────────────────────────────────────┘
                                        │ HTTPS  (Bearer token = who + which institute)
┌───────────────────────────────────────▼───────────────────────────────────────────┐
│ Laravel API (hp_erp)   routes/api.php  →  api.token + profile:admin,hr            │
│  OrgLocationController ─ DepartmentManagementController ─ EmployeeDirectoryController│
│  OrgStructureController ─ WorkforceMetricsService/HrDashboardService               │
│  Support\OrgLocations (ready()/tenantHasCenters())   GroupAccess (parent→branches)  │
└───────────────────────────────────────┬───────────────────────────────────────────┘
                                        │ every query: WHERE sub_institute_id = (token owner's institute)
┌───────────────────────────────────────▼───────────────────────────────────────────┐
│ MariaDB: school_setup(parent) · org_locations ★ · hrms_departments(+location_id ★)  │
│          tbluser(+location_id ★) · s_mobility_transfers(+4 cols ★)      ★ = new     │
└───────────────────────────────────────────────────────────────────────────────────┘
```
**Add employee flow:** pick Center → UI filters Departments → pick Department → (job roles filter by department) → `POST /employees-management` → backend checks tenant, center exists & active, department center = employee center (R7), center required if institute has centers (R8) → insert `tbluser` + arrival row in `s_mobility_transfers`.

**Transfer flow:** open employee → Transfer → `POST …/{id}/transfer` → backend checks R7/R10 → one transaction: update `tbluser` (`location_id`, `department_id`, clear job role if department changed) + insert history row → emit event → UI shows the new place and the history.

**Duplicate department flow:** row menu → choose centers (+ checkboxes) → `POST …/{id}/duplicate` → for each center: R3 check → insert department → copy job roles/SOPs/policies/rules → result list (created/skipped with reason).

---

## 10. The steps

Sizes: **S** = under 45 minutes, **M** = 45–90 minutes. Order matters (each step needs the earlier ones). Suggested split: **Claude does steps 1–6 and 14** (database, rules, authorization — where a mistake costs most); **Antigravity does 0 and 7–13** (copy-and-adapt screens). If Claude's limit ends early, Antigravity continues from the next unchecked step; every step is written to stand alone.

### PHASE A — Database and backend core (hp_erp)

#### STEP 0 (S) — Put this plan in the repo
- **Files:** create `docs/organization-structure/PLAN.md` (this file, sections 0–9), `docs/organization-structure/STEP-01.md … STEP-14.md` (one per step, copied from below), `docs/organization-structure/PROGRESS.md` (table: step, status, date, commit).
- **Don't:** use capital `Docs/`.
- **Check (1 min):** `git diff --cached --name-only | grep -c '^Docs/'` prints `0`.
- **Done when:** the files exist and PROGRESS.md lists 14 steps unchecked.

#### STEP 1 (M) — Database: 4 migrations + helper (DEV only)
- **Files (new):** the 4 migrations in §6.4 (1–4), `app/Support/OrgLocations.php`.
- **Do:** (1) open `2026_12_31_090200_create_group_admins_table.php` and `2026_12_31_090000_add_parent_sub_institute_to_school_setup.php`, copy their structure. (2) write the 4 migrations with the exact columns in §6.2–6.3. (3) write `OrgLocations` (§6.5). (4) run each on dev, one file per command: `php artisan migrate --path=database/migrations/<file>.php`.
- **Don't:** run on live; add a foreign key; use JSON; edit any old migration; use `->change()`.
- **Check (2 min):** `php artisan tinker --execute="echo json_encode([Schema::hasTable('org_locations'),Schema::hasColumn('hrms_departments','location_id'),Schema::hasColumn('tbluser','location_id'),Schema::hasColumn('s_mobility_transfers','to_location')]);"` → `[true,true,true,true]`. Optional 30 s: `migrate:rollback --step=4` then migrate again.
- **Done when:** the 4 changes exist on dev and `OrgLocations::ready()` is true.

#### STEP 2 (M) — Centers API + menu row + rights
- **Files:** new `app/Http/Controllers/HRMS/OrgLocationController.php` (**open `ShiftController.php` first and copy its shape**: `resolveApiIdentity`, `Validator::make`, tenant from the token); routes in `routes/api.php` next to `Route::prefix('shifts')` (`:1713`); new migration `2027_01_10_090400_add_centers_menu_row.php` (copy `2026_11_18_100100_add_shift_master_menu.php`: LINK `/module/organizational-management/organization-setup/centers`, `AFTER_LINK` = the shift-master link, name `Centers`, keep `status` 1, same grants as that migration).
- **Do:** implement the 5 endpoints of §7.2 with rules R1, R9. Counts come from `hrms_departments` and `tbluser` (`status=1`, not deleted, not delegate). Guard with `OrgLocations::ready()`.
- **Don't:** accept `sub_institute_id` from the request; hard-delete; touch other controllers.
- **Check (3 min), as any institute admin on dev:** create "Adajan" → 201; create "adajan" again → 409; list → shows it with counts 0; delete → 200.
- **Done when:** the Centers menu row exists on dev and the 4 calls behave.

#### STEP 3 (M, high care) — Departments backend
- **Files:** `app/Http/Controllers/HRMS/DepartmentManagementController.php` (edit), `app/Services/Org/DepartmentMergeService.php`, `app/Console/Commands/DepartmentsDedupe.php`.
- **Do:** (1) `store` (validation `:196-201`, insert `:240-258`): accept `location_id`; R2, R4 (rule goes after `:216`), R3 — replace the duplicate check at `:221-226` with the R3 rule; do the same in `update` (`:322-328`; note it only runs when `department` is in the request — also run it when `location_id` or `parent_id` changes). (2) `update`: R5. (3) `validateParentChange` (`:1228-1253`) and `setParent` (`:678-701`, which has no duplicate check today): R4 + R3. (4) `index/show` share `departmentSelect` (`:1166-1180`): add `d.location_id` and a left join for `location_name`; guard with `OrgLocations::ready()` (old fixtures lack the column). `index` accepts `?location_id=`. (5) `merge` (`:475-540`) + `DepartmentMergeService`: R6. (6) new `duplicate` action + route (§7.2). (7) `DepartmentsDedupe`: add `location_id` to the group key.
- **Don't:** add a unique DB index; change the existing response fields; touch the LMS foreign keys; copy child departments.
- **Check (3 min):** create Sales@center A → 201; Sales@center B → 201; Sales@A again → 409; institute-wide Sales → 409; duplicate A→C with `copy_roles` → 201 and `roles_copied` > 0; merge A into B → 422.
- **Done when:** the 6 calls behave as written.

#### STEP 4 (M, high care) — Employees backend
- **Files:** `app/Http/Controllers/HRMS/EmployeeDirectoryController.php`, `app/Http/Controllers/user/tbluserController.php`, `app/Http/Controllers/Api/UserImportController.php` (find with grep), `app/Http/Controllers/HRMS/DepartmentManagementController.php` (`applyEmployeeAssignment`), `app/Http/Controllers/Api/Mobility/MobilityTransferController.php` (`completeTransferInProfile`).
- **Do:** (1) `WRITABLE` (`:97-101`) + `rules()` (`:1145-1188`): `location_id` nullable integer. (2) `checkReferences` (`:1197-1225`): center must exist, be active and be in this tenant; add the R7 check beside the job-role check (`:1305-1326`); R8 only in `store` (`:442-478`). Auto-set `location_id` from a centered department when omitted. (3) `referenceData` (`:364-369`): add `location_id` to departments, `locations`, `centers_required`. (4) `update` (`:625-656`): write history when department **or** center changes, with names. (5) `NEVER_WRITABLE` in `tbluserController.php:106` + import guard (R11). (6) `applyEmployeeAssignment` (`:1074-1102`) and `completeTransferInProfile` (`:371-374`): derive `location_id` from the target department.
- **Don't:** enforce R8 in `EmployeeFactory`; make `location_id` required for existing employees; change `WRITABLE` fields that exist.
- **Check (3 min):** add employee in a centered department with a different center → 422; with the matching (or omitted) center → 200 and `tbluser.location_id` set; in an institute that has centers and no center sent, institute-wide department → 422 "Choose a center."
- **Done when:** the 3 calls behave and `php -l` is clean on all edited files.

#### STEP 5 (M) — Transfer, history, bulk assign
- **Files:** `EmployeeDirectoryController.php` (3 new actions), `routes/api.php`.
- **Do:** implement `transfer`, `transfers`, `bulk-center` exactly as §7.2 (R10). Reuse the history insert code in `update()`; emit `employee.role_assigned` as `update()` does.
- **Don't:** allow a future effective date; allow another institute's center/department; write a history row for a first assignment from NULL.
- **Check (3 min):** transfer an employee Adajan→Pal (+ department in Pal) → 200; `GET …/transfers` shows 1 row with both center names; transfer to a department of another center without the matching center → 422.
- **Done when:** the history row shows both departments and both centers.

#### STEP 6 (M) — Structure endpoint, dashboard filter, `org:check`
- **Files:** new `app/Http/Controllers/Api/Organization/OrgStructureController.php` + `app/Services/Org/OrgStructureService.php`, `WorkforceMetricsService.php`, `HrDashboardService.php`, `ResolvesDashboardContext.php`, new `app/Console/Commands/OrgCheckCommand.php`, `routes/api.php`.
- **Do:** §7.2 Structure, HR dashboard filter (including the `attendanceToday` trap), §7.3.
- **Don't:** reuse the `location` filter key; count delegates; let a non-group-admin see other institutes.
- **Check (3 min):** `GET /api/organization/structure` as an institute admin → one institute with its centers; as the group admin → all branches; `php artisan org:check` → prints 0 problems on a clean dev; the HR summary with `location_id=<center>` returns a smaller headcount.
- **Done when:** the three checks pass.

### PHASE B — Frontend core (g2gv0)

#### STEP 7 (M) — Centers screen
- **Files:** §8.2 "Centers screen" (all new except the 2 edits). Open `shift-master.tsx` and `services/organization/shifts.ts` first.
- **Do:** copy → rename → fields name, code, address, city, state, pincode, phone, email, manager (employee picker like other screens), status; table columns as the wireframe; delete shows the 409 message from the server.
- **Don't:** add a Next.js route file; add props to the screen; invent new UI primitives (use `DataTable`, `Dialog`, `ConfirmDialog`, `SearchableSelect`).
- **Check (2 min):** open the Centers menu → create Adajan → it appears → edit → delete is refused when it has people.
- **Done when:** create / edit / deactivate / delete work and errors show.

#### STEP 8 (M) — Add / Edit employee with Center → Department
- **Files:** §8.2 "Shared fields" + "Types/service".
- **Do:** build `center-department-fields.tsx`; use it in the add sheet and the edit tab; send `location_id`; map server 422 on `location_id` to the field (`FIELD_STEP`); show Center in the employee detail.
- **Don't:** change the other fields or steps; call a new endpoint for the edit tab (use the reference data / legacy response).
- **Check (2 min):** add an employee: choose Adajan → only Adajan + institute-wide departments appear; save; the directory row shows the center.
- **Done when:** both forms offer Center first and filter departments.

#### STEP 9 (M) — Department Management UI
- **Files:** §8.2 "Department UI".
- **Do:** Center column + Center filter; Center select in the wizard Basics step and the edit dialog (locked and shown read-only when employees or children exist, with the server's R5 message); parent select limited to the same center or institute-wide parents; group the left tree by center headers ("Adajan (4)", "Pal (3)", "Institute-wide (2)"); row-menu **Duplicate to centers** → new dialog with center checkboxes + "Copy job roles" + "Copy SOPs, policies and rules" (both on) → shows the created/skipped list.
- **Don't:** rewrite `department-list.tsx`; add fields to the six wizard steps other than Basics.
- **Check (3 min):** create Sales in Adajan; duplicate it to Pal; both rows show the right center; creating a second Sales in Adajan shows the 409 message.
- **Done when:** the 3 actions work.

#### STEP 10 (M) — Employee Directory: center column/filter, Transfer, History, bulk assign
- **Files:** §8.2 "Directory extras" + `employee-directory.tsx`.
- **Do:** Center column + filter (with "No center" option); **Assign center** in the bulk bar (shows the skipped list); **Transfer** dialog (wireframe) from the drawer and row menu; **History** tab calling `…/transfers`.
- **Don't:** use the Talent mobility approval flow (v1 is immediate); allow moving to another institute.
- **Check (3 min):** bulk-assign 3 people to Adajan; transfer one to Pal; History shows it.
- **Done when:** the 3 features work.

### PHASE C — Organization module upgrade

#### STEP 11 (M) — Organization Profile tabs + Structure tree
- **Files:** §8.2 "Organization Profile tabs". **Do not edit** `organization-information.tsx`.
- **Do:** tabs wrapper (Profile = existing component); **Institutes** tab (group admin only: cards with centers / departments / people and an **Open** button using the existing switcher calls); **Centers** tab (summary + "Manage centers" link to the Centers screen); **Structure** tab (tree from `/organization/structure`, expand/collapse, "No center: N people" row).
- **Don't:** change the profile save flow; add a sidebar row.
- **Check (2 min):** as an institute admin: 4 tabs, Institutes tab hidden; as the group admin: all branches listed and Open works.
- **Done when:** the tabs show correct counts.

#### STEP 12 (S) — HR dashboard Center filter
- **Files:** §8.2 "HR dashboard".
- **Do:** replace the disabled "All Locations — n/a" select with **All centers**; pass `location_id`; add `locationId` to the React Query key; show "N people have no center" when the server says so.
- **Don't:** change other filters.
- **Check (2 min):** pick Adajan → the headcount tile drops.
- **Done when:** headcount, attendance and the department split follow the filter.

### PHASE D — Finish and roll out

#### STEP 13 (S) — Setup checklist card + demo data
- **Files:** `app/Services/Onboarding/NextStepsService.php` (open the existing `departments` step as the example, `:183-196`; menu ids differ per host, so resolve the Centers menu by `access_link` as the other steps do), new command `app/Console/Commands/OrgDemoCentersCommand.php` (dry run by default; `--apply`; `--confirm-live` required for live; copy the safety style of `GroupDemoSeedCommand`).
- **Do:** NextSteps card "Add your centers" (outstanding when the institute has 0 centers, roles administrator + hr_manager). Demo command: for a given institute create centers, one Sales department per center, and move a few demo employees; defaults create Adajan + Pal + Savarkundla on the demo group's branches.
- **Don't:** run on live here.
- **Check (2 min):** `php artisan org:demo-centers` (dry run) lists what it would create; `--apply` on dev, then `org:check` shows 0 problems.
- **Done when:** the card shows for an institute with no centers and the demo runs on dev.

#### STEP 14 (M) — Roll out to db3 + PRs (needs the owner's "go")
- **Do (in this order, DB-RULES):** read-only preflight (schema diff dev vs live of the 3 altered tables, `migrations` table, before-image of row counts, backup of `hrms_departments`, `s_mobility_transfers` to a file outside the repo) → rehearse each migration's exact DDL on `zz_probe_*` scratch tables (`CREATE TABLE … LIKE`, run, `SHOW CREATE TABLE`, drop) → run the 5 migrations one file at a time: `php artisan migrate --database=live --path=<file>` → verify (counts unchanged, columns present) → add rows to `docs/agentic-crm/DB-CHANGELOG.md` → push both branches → open PRs (hp_erp first, then g2gv0) → owner deploys backend, then frontend.
- **Don't:** run any migration unscoped (`--path` always); touch data (this feature changes no data); store any password in the repo.
- **Check (3 min):** `org:check --connection=live` prints 0 problems; the Centers screen works on live after deploy.
- **Done when:** PRs open and DB-CHANGELOG updated.

---

## 11. Verification — the 5-minute demo (after step 12)
1. Institute admin: Centers → add Adajan and Pal.
2. Department Management → Sales in Adajan → **Duplicate** to Pal (job roles copied).
3. Add employee → Adajan → Sales → save. Directory shows the center.
4. Transfer that employee to Pal / Sales (Pal) with a reason → History shows both places.
5. Organization Profile → Structure shows Adajan 0, Pal 1, with the right counts; HR dashboard Center filter changes the headcount.
6. Group admin: Institutes tab lists all branches; Open enters one.
7. `php artisan org:check` → 0 problems.

## 12. Risks and what is deliberately not solved
- **Duplicates carry cost (D1):** each center's department has its own job roles/SOPs. Duplicate copies them once; later edits are not synced. Accepted by the owner.
- **Legacy edit path:** the old edit tab saves through `tbluserController` which copies any column key. R11 blocks `location_id` there; verify in step 8 which endpoint the edit tab really saves to, and make center changes go through the validated path.
- **Employees with no center** vanish from a center-filtered view → "No center" count is shown.
- **`departments:dedupe`** history: it once found 562 duplicate groups; it is now center-aware (step 3), and any future unique index must include `location_id`.
- **Not in v1:** cross-institute transfer, group overview by center, shared departments across centers, transfer approvals, attendance/leave/payroll center filters, geo pickers for state/city (global tables `geo_states`, `geo_cities` exist for a later improvement).

## 13. Prompt to give Antigravity for any step
> You are implementing **STEP N** of `docs/organization-structure/PLAN.md`. Read sections 0, 5 and only STEP N. Do exactly the numbered tasks. Do not refactor or edit other files. Do not run the full test suite; run only the step's 2-minute check. Never run anything on db3/live. If a quoted file or line is missing, search for the quoted code; if still missing, stop and report. Commit on the current branch with message `org-structure step N: <title>` and tick the step in `docs/organization-structure/PROGRESS.md`.
