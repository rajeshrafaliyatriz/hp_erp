<!-- verbatim final report of a read-only sub-agent, saved 2026-12-21 by the Master Setup session; agent-read until re-checked -->

"Master Setup" in these two projects is a navigation category over per-screen master tables. It is not a unified settings store, and no single typed settings model exists. The leave/HRMS configuration is the most relevant slice for your HR product, and it has several stored-but-unenforced settings.

## 1. Where Master Setup lives in the UI

- **Per-module "Master Setup" category.** Each module gets a category tab. Fees and Teach/Learn have their own pages at `lms_k12/app/fees/master-setup/page.tsx:10` and `lms_k12/app/teach-learn/master-setup/page.tsx:10`. All other modules are served by the generic route `/modules/<slug>/<categoryKey>` [verified in source: lms_k12/app/modules/_components/module-category-page.tsx:13-51; next_lms_erp/database/migrations/2026_09_17_100001_seed_all_module_menu_categories.php:80-95].
- **Where the tab sits.** It is rendered in a "tool strip" with Onboarding, Process Builder, Help, Workflow, Audit Trail, Knowledge Graph and Recommendation. A tool with child screens opens a dropdown [verified in source: lms_k12/app/components/ModuleToolStrip.tsx:30-39, 66-74].
- **Legacy "blue Master" flyout.** It still exists and is fed by `GET /api/master-menu-rights`. It is hidden in category-bar modules via `hideMaster` [verified in source: lms_k12/app/_lib/use-module-level3-nav.ts:55-58; lms_k12/app/components/DashboardShell.tsx:94, 536-606; next_lms_erp/app/Http/Controllers/api/MenuRightsController.php:306].
- **Fixed category set per module.** The same ten keys are seeded for every module: onboarding, process-builder, master-setup, operations, reports, intelligence, help-guide-support, sop-task, communication, ai-stack [verified in source: seed_all_module_menu_categories.php:41-52]. Later migrations add workflow, scheduler, audit-trail, knowledge-graph and recommendation.
- **What the sections contain.** The sections are not a fixed list. They are whatever `tblmenumaster` rows are typed `menu_type='MASTER'`.
  - Fees seeds 10: Fees Late Master, Update Fees BreakOff, Bank Master, Other Fees Title, Fees Circular Master, Additional Fees Mapping, New Fees Title, Fees BreakOff, Fees Config Master, Fees Receipt Book Master [verified in source: 2026_09_05_110000_create_fees_menu_category_tables.php:55-66].
  - Teach/Learn has 2: LMS Global Mapping and Leader Board Master [verified in source: 2026_09_10_150003_seed_teach_learn_master_items.php:15-18].
  - Inventory masters are master-setups, item-categories, item-sub-categories, items, taxes and vendors [verified in source: lms_k12/AUDIT/01_COMPLETE_MODULE_INVENTORY.md:243].
  - HRMS masters seen in the legacy onboarding map are Payroll Type, Leave Type Master, Designation, Import Leave and Bio Matrix [verified in source: next_lms_erp/resources/views/setup_institute_details.blade.php:320].
  - Per-tenant membership for the other modules is DB data I could not read [inferred].

## 2. Data model

- **The category tables are shared and global.** `fees_menu_categories` and `fees_menu_category_items` hold category key, label, route, sort order and status. A `module_name` column was added later, so they now serve every module [verified in source: 2026_09_05_110000:101-128; AbstractMenuCategoryApiController.php:18-22]. They carry no tenant column.
- **Tenant scoping and visibility are applied at read time.** An item is shown only if `tblmenumaster.status=1`, `FIND_IN_SET(tenant, m.sub_institute_id)` matches, and the user has a group or individual rights row [verified in source: AbstractMenuCategoryApiController.php:429-438, 681-700].
- **Role-level hiding.** `module_category_rights` hides a tab for a profile at a tenant. No row means visible [verified in source: 2026_11_16_100000_create_module_category_rights_table.php; AbstractMenuCategoryApiController.php:211-230].
- **Auto-discovery.** Menus not in the mapping table are appended automatically. They are categorised by `menu_type` and name keywords such as "master", "setting" and "mapping" [verified in source: AbstractMenuCategoryApiController.php:539-652].
- **The actual settings are one table per setting, with no generic key/value store.** Examples:
  - `fees_config_master`: a wide row of late fee, SMS flag, templates, NACH charges and PAN, scoped by tenant and year.
  - `inventory_master_setup`: GST/CST numbers, PO prefix, and `ITEM_SETTING_FOR_REQUISITION`, scoped by tenant and year.
  - `fees_late_master`, `grade_master_data`, `result_master_confrigration`.
- **Closest to typed key/value.** `master_setup_select` holds one row per option: `type, fieldname, fieldvalue, sub_institute_id`. It backs editable dropdown lists such as the inventory item unit [verified in source: 2024_07_16_140316_create_master_setup_select_table.php:16-24; InventoryApiController.php:132].
- **Template plus tenant override.** `master_fields` is the global template for form-field config (label, type, mandatory, visible, validation). `master_fields_institute` is the per-tenant copy [verified in source: 2025_02_14_113042 and 2025_02_15_114457 migrations].
  - It is a copy-on-first-write snapshot, not live inheritance. The tenant falls back to global only while it has no rows [verified in source: configurationController.php:447-450, 530-557].
- **Effective dating, versioning, history.**
  - Year scoping (`syear`) is the only real "effective" dimension.
  - There are no effective-from/to rows and no versioned settings.
  - A generic append-only `system_audit_logs` exists, with old and new values, actor and IP. `AuditLog::record` is called in about 320 places [verified in source: app/Models/AuditLog.php:10-40]. The master controllers I read pass `new_values` only.
- **Overrides.** Leave allocation is the only precedence ladder: department, then employee (see section 6). Otherwise there are none.

## 3. How modules consume it

There is no central resolver. Controllers query their own tables, and a few global helpers exist.

- **Fees config.** `fees_config_master` is queried directly in at least 10 places. Examples: `Helper.php:2553`, `AJAXController.php:1805, 1953, 2257`, `feesCancelController.php:55, 198`, `feesRefundController.php:36, 272`, `feesCircularController.php:526`.
- **Fees late fee (weak coupling).** The `fees_late_master` lookups in collection are commented out at `fees_collect_controller.php:3068, 3131`. A note at `:1173-1176` says the master "only stores the fine trigger date/fine_type" and that a stopgap caps the client-posted fine at the title's due amount. The master row is not authoritative for the calculation.
- **Grading.** `grade_master` → `grade_master_data` (title, breakoff, gp, comment, per year) → `result_std_grd_maping` (standard to scale).
  - `getGradeScale()` resolves the scale and `getGrade()` picks the first row whose breakoff is at or below the rounded percentage [verified in source: Helper.php:2298-2315, 2346-2380]. It is used widely across the result controllers.
  - Hardcoded fallbacks: `"-"` when there is no grade or total is 0.
- **Inventory (mode switch).** `ITEM_SETTING_FOR_REQUISITION` selects `items_with_chain` or `items_without_chain`. If no row exists for the tenant and year, the requisition API refuses with "Please add Master setup" [verified in source: InventoryApiController.php:193-203, 795; lms_k12/app/Inventory/requisition_form/RequisitionFormPage.tsx:105].
  - The DB default is `items_without_chain`.
  - The direct-purchase path ignores `syear` and takes the latest row.
- **Onboarding derives "master setup done"** from a proof table (a row exists for the tenant).
  - HRMS uses `hrms_departments` as its master proof and `hrms_leave_types` as its config proof [verified in source: docs/onboarding/02-implementation.md:173-209; OnboardingJourneySeeder.php:185-191].
  - Weakness: one stray row marks the step done, and the check is not year-aware [verified in source: docs/onboarding/01-project-map.md:388-392].

## 4. Decentralised vs central

- **Yes, every module owns its slice** through its own tool-strip Master Setup tab and `/modules/<slug>/master-setup`. This is tenant-wide rather than a single global page.
- **How the page renders screens.**
  - Fees and Teach/Learn embed the master screens inline as tabs through a route-to-component registry (`fees-screen-registry.tsx:43-52`; `teach-learn-screen-registry.tsx:32-34`).
  - The other 62 modules only link out to the screen's existing route, because no registry exists for them [verified in source: module-category-page.tsx:31-51].
- **Per-role control.** Roles & Access can hide the tab per profile (`module_category_rights`).
- **Onboarding hand-off.** Onboarding step 2 deep-links to `/fees/master-setup`, but only Fees is hardcoded [verified in source: StepDrawer.tsx:158-165].

## 5. Quality

**Worth borrowing**
- Navigation held as data (category and membership rows), with membership referencing existing menu ids and never copying screens [verified in source: 2026_09_05_110000 header comment].
- Visibility rules applied once at read time on the server.
- Auto-discovery of unmapped menus, with explicit rows overriding it and `status=0` hiding.
- A per-role tab hide that defaults to visible.
- The onboarding "proof table" idea, to derive completion rather than store it.
- Global template plus tenant override for field config, if you add live inheritance.
- A generic audit log with old and new values.

**Clumsy or buggy**
- Settings are scattered over per-screen tables with duplicated lookups. Wide rows are keyed as `fees_config_master` by tenant and year.
- Master data and history are not versioned, and there are no effective dates.
- A master row can be ignored by the calculation (the Fees late fee above).
- The category bar is heuristic-seeded: "expect to move a handful of rows by hand" [verified in source: seed_all_module_menu_categories.php header].
- Fees and Teach/Learn page sets are duplicated, and `/teach-learn/master-setup` is flagged ORPHAN [verified in source: lms_k12/AUDIT/08_MODULE_FUNCTIONAL_AUDIT.md:410; parts/part09-data-frontend-routes.md:650].
- `add_vendor_master_setup` points at a non-existent controller [verified in source: lms_k12/AUDIT/01_COMPLETE_MODULE_INVENTORY.md:243].
- Hardcoded numeric menu ids and string-munged route maps in legacy onboarding. The rights filter is computed but never applied there [verified in source: docs/onboarding/01-project-map.md:402-414, 458].
- `/api/master-menu-rights` had no auth per the journey doc [verified in source: lms_k12/docs/admin-user-journey.md:1894].
- `tblmenumaster.database_table` has no migration [verified in source: docs/onboarding/01-project-map.md:390].
- 188 of 827 tables have no tenant column, including leave tables [verified in source: lms_k12/AUDIT/14_MASTER_ISSUE_REGISTER.md:221]. Keys and dates are stored as text (`hrms_leave_allocation.employee_id`, `leave_type_id` and `year` are `text(15)`) [verified in source: 2024_01_10_173555 migration; register line 401].

The only file in either project that matches "master setup" and is not a menu or route reference is the audit trail. The AUDIT documents contain no findings specific to the Master Setup category beyond the items above.

## 6. HRMS and leave configuration

This is where the leave policy is configured today.

**Tables**
- `hrms_leave_types`: `leave_type_id` is a code such as `LTY001`, plus `leave_type`, `sort_order`, `status`, `sub_institute_id`, `carry_forward` and soft deletes.
- `hrms_leave_allocation`: `department_id`, `employee_id`, `leave_type_id`, `year`, `value`, tenant. A null employee means a department-level grant.
- `hrms_emp_leaves`: status enum `approved, pending, rejected, cancelled, approved_lwp, sent_back`.
- `hrms_leave_workflow_settings` and `hrms_leave_role_permissions`: one row per tenant.
- `hrms_holidays`, `hrms_weekdays` (institute-wide, no tenant).

**Where it is configured.** The UI has four tabs: Leave Types, Approval Workflow, Holiday Calendar and Roles & Access, restricted to profiles whose name contains "admin" or "hr" [verified in source: lms_k12/app/hrit/leave-management/leave-configuration/page.tsx:18-36]. Annual quota is edited on the leave type and written into the department allocation rows [verified in source: LeaveTypeApiController.php:14-18, 154-161, 265-307].

**How it is computed**
- **Leave year.** It comes from `academic_year`, else April to March [verified in source: Concerns/ResolvesLeaveContext.php:71-83].
- **Entitlement** (`LeaveAnalyticsService.php:137-212`):
  - Entitlement starts from the department allocation.
  - `LTY009` (earned): employee value replaces the department value during probation and tops it up afterwards.
  - `LTY001` (casual): employee value overrides during probation.
  - Entitlement is capped at 180 (`MAX_OPENING_LEAVE`).
- **Used days.** Statuses `approved` and `pending` count against the type. `approved_lwp` goes to a "Leave Without Pay" bucket.
- **Remaining.** Remaining is total minus used. LWP has no entitlement.
- **Day counting.** `countDays` counts calendar days. It does not consult holidays or weekly-offs [verified in source: Helper.php:2850-2880].

**Not enforced or absent**
- **`carry_forward` is a dead flag.** It is read and written only in `LeaveTypeApiController.php:61, 99, 133`.
- **There is no accrual.** The platform job registry says "there is no monthly accrual rule or stored balance" [verified in source: ScheduledJobsFinance.php:20-23].
- **Approval workflow and role permissions are stored but never consumed.** The only readers are `LeaveWorkflowApiController` and the models [verified by grep over app/].
- **Apply has no balance or overlap check.** `store()` inserts `pending` directly [verified in source: LeaveRequestApiController.php:146-227]. Audit items LMS-AUDIT-163 and -068 also flag no role or self-approval check, and leave-day counting that ignores weekends and holidays [verified in source: AUDIT/14_MASTER_ISSUE_REGISTER.md:204, 109].

**Encashment and payroll link**
- **Encashment (legacy).**
  - It uses a hardcoded April fiscal year, `LTY001` special-casing and gross heads `BASIC, GRADE PAY, D.A, HRA, OTHER ALLOW`.
  - Per-day is gross divided by 31, and only employees with pending days of 5 or more are listed (`leaveEncashmentController.php:194-210, 272, 285, 293, 305`).
  - `store()` writes nothing; its body is commented out (`:321-357`).
  - A leave query uses `user_id <=` where `=` is intended (`:224`).
- **Payroll link.**
  - Payroll heads live in `payroll_types` (allowance or deduction, amount type, percentage). A salary-structure JSON is keyed by head id.
  - Monthly pro-rating is amount divided by 30 times `total_day` (`PayrollController.php:1264-1274`).
  - `approved_lwp` days feed `leave_without_pay`, which is recomputed as month days minus attendance days when attendance exists (`:1417-1446`).
  - `LTY004` is hardcoded as on-duty (`:2460`).
  - Statutory deductions are hardcoded, which the audit flags as LMS-AUDIT-341 [verified in source: register line 382].

**Recommendation for the enterprise product.** Adopt the data-driven category and navigation pattern, the audit log and the derived-completion idea. Do not copy the per-screen config tables. Build one typed, tenant-scoped, effective-dated policy resolver. Make accrual, carry-forward and encashment first-class rules, so that each stored setting has an enforcing consumer.
