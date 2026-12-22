# Onboarding catalogue: every journey, step and proof

Written 21 Dec 2026 by Track C. Code: `app/Domain/Onboarding/Catalogue/Journeys/{Organization,Hrms,Talent,Lms,Competency,Task,Crm,Platform}.php`. Checked by `tests/Unit/Onboarding/CatalogueIntegrityTest.php` and by `php artisan onboarding:verify-catalogue`. Evidence: `Docs/platform-services/onboarding/_evidence/c/` (queries, snapshots, oracle runs, `PROGRESS-C.md`).

Tags: **[V]** verified on dev (202.47.117.220, default connection, read-only) by a command whose output is saved in `_evidence/c/`; **[R]** read in source; **[I]** inferred; **[U]** unverified.

**61 steps in 8 journeys:** organization 6, hrms 9, talent 9, lms 8, competency 9, task 6, crm 8, platform 6.

## How to read the tables

- **Who**: the audience (role keys from `App\Support\RoleKey`). `everyone` = `['*']`: anybody who passes the gate. The audience only avoids showing "approve leave" to people who merely may view a screen; the gate (the viewer's own right on the menu row) is the safety check. A salesperson is an `employee` who holds CRM rights: there is no sales role.
- **Kind / scope**: `setup` is configuration shared by the whole organisation (`org`). `use` is a first real action; it is `user` (this person's own rows) except the hiring steps of Talent, which happen to the organisation as a whole (`use` + `org`).
- **Gate**: the `access_link` of a `tblmenumaster_g2g` row, copied from dev (`_evidence/c/menu-rows-active.txt`, `links-snapshot.json`), and the right needed on it.
- **Proof**: how "done" is decided. Every proof filters by organisation, leaves soft-deleted rows out, and a personal proof reads only the asking person's rows.
- **Why we trust it**: the check that was done. `oracle` = the proof was run for 6 real dev organisations (14 a one-person organisation, 3, 6, 7, 1 and 999999 which does not exist) and compared with a hand-written SQL count: 494 evaluations, 0 mismatches (`_evidence/c/oracle-final.txt`).

## 1. Organization (`organization`): Company details, departments and people

| Step | Who | Kind / scope | Gate | Proof in words | Why we trust it |
|---|---|---|---|---|---|
| `organization.profile` | administrator, hr_manager | setup / org | `/module/organizational-management/organization-setup/organization-profile` edit | The organisation's profile row has legal name, registered address and industry all filled in | Provisioning seeds name, industry, email and mobile but NOT the address ([R] TenantProvisioner), so a seeded row alone is never "done"; oracle on tenant 14 = not done, tenant 3 = done |
| `organization.centers` | administrator, hr_manager, hr_executive | setup / org, skippable | `.../organization-setup/centers` add | At least one centre that is not deleted | Table has tenant + `deleted_at` [V]; skippable because a single-site organisation has none; oracle |
| `organization.departments` | administrator, hr_manager, hr_executive | setup / org | `.../organization-setup/department-management` add | At least one department not deleted | Provisioning creates none [R]. Limit: legacy organisations carry bulk-loaded departments with no creator (dev tenants 9, 10, 14 hold 76 to 185); they count as done, exactly as the old dashboard checklist counted them |
| `organization.people` | administrator, hr_manager, hr_executive | setup / org | `.../user-management/employee-directory` add | At least 2 people: status 1, not deleted, group delegates left out | `tbluser.status` is 1/0 [V]; the creator is person one, so 2 [R]; oracle on tenant 14 (one person) = not done, tenant 3 (108 people) = done |
| `organization.reporting_line` | administrator, hr_manager | setup / org | same directory, edit | At least one such person has a reporting manager above 0 | after `organization.people`; oracle |
| `organization.roles` | administrator | setup / org | `.../user-management/role-and-permissions` view | All nine standard role keys exist among the organisation's roles (Track B's `StandardRolesProof`) | Carried over from the old `standard_roles`. A NEW organisation already passes it (provisioning seeds all nine); only older ones lack some (dev tenants 14 and 1 hold 3 of 9) [V] |

## 2. HRMS (`hrms`): Leave, attendance, payroll and expenses

The leave screen is one page with tabs; the buttons open the right tab with `?tab=` (the page reads `tab` [R] g2gv0 `leave-configuration/page.tsx`).

| Step | Who | Kind / scope | Gate | Proof in words | Why we trust it |
|---|---|---|---|---|---|
| `hrms.leave_types` | administrator, hr_manager, hr_executive | setup / org | `/module/hrit-solutions/leave-management/leave-configuration` add | At least one leave type with status 1, not deleted | `hrms_leave_types.status` int, all 28 dev rows are 1 [V]; oracle |
| `hrms.holidays` | same | setup / org | same page, add | At least one holiday | Holiday Master (row 167) is a hidden row; the holiday calendar tab of the leave page is the real screen [R]; oracle |
| `hrms.entitlements` | same | setup / org | same page, edit | At least one yearly entitlement row | Written by the Entitlements tab (F-96 comment in the page) [R]; after `hrms.leave_types`; oracle |
| `hrms.shifts` | same | setup / org, skippable | `.../attendance-management/manage-employee-attendance` add | At least one shift | `hrms_shifts` has tenant + `deleted_at` [V]; skippable (not every organisation runs shifts) |
| `hrms.payroll_types` | administrator, hr_manager | setup / org, skippable | `.../payroll-management/payroll-type` add | At least one pay component | Dev samples are BASIC, HRA, GRADE [V] |
| `hrms.salary_structure` | administrator, hr_manager | setup / org, skippable | `.../payroll-management/salary-structure` edit | At least one saved salary structure | `employee_salary_structures` has tenant + `deleted_at` [V]; after `hrms.payroll_types`; oracle |
| `hrms.apply_leave` | everyone | use / user | `.../leave-management/leave-requests` add | The person has at least one leave request of their own | `hrms_emp_leaves.user_id` is a user of the same organisation for 45 of 45 rows [V]; after `hrms.leave_types`; oracle per person |
| `hrms.attendance` | everyone | use / user | `.../attendance-management/attendance-tracking` view | The person has at least one attendance (punch) row | `hrms_attendances.user_id` real user in 4333 of 4334 rows [V]; "My office hours" is only the expected schedule, the punch is on Attendance Tracking [R] |
| `hrms.expense_claim` | everyone | use / user, skippable | `.../expense-management/my-expenses` add | The person has a claim that is not a draft | `hrms_expense_claims.employee_id` real user 18 of 18 [V]; statuses seen: draft, submitted, approved, paid, rejected, cancelled [V] |

## 3. Talent (`talent`): Hiring, joining and internal moves

The hiring steps are `use` + `org`: the first application, interview and offer happen to the organisation, not to one person. Other sessions are editing the Talent controllers right now (uncommitted): re-run the oracle and the verify command after they land.

| Step | Who | Kind / scope | Gate | Proof in words | Why we trust it |
|---|---|---|---|---|---|
| `talent.hiring_team` | administrator, hr_manager | setup / org | `/module/talent-management/administration` edit | At least one active hiring-team member | Table `talent_team_members` is written by `HiringTeamController`, the roster of who recruits, screens and interviews [R]; `active` column [V] |
| `talent.interview_panel` | administrator, hr_manager, hr_executive, recruiter | setup / org, skippable | `/module/talent-management/recruitment` add | At least one interview panel | `talent_interview_schedules.panel_id` points at it [V] |
| `talent.offer_template` | administrator, hr_manager, recruiter | setup / org | `/module/talent-management/administration` edit | At least one offer letter template | `talent_offer_templates` has tenant, NO `deleted_at` (proof passes no soft-delete column) [V]; `talent_offers.template_id` [V] |
| `talent.open_role` | administrator, hr_manager, hr_executive, recruiter | setup / org | recruitment add | At least one job posting with status Active | Old `open_roles` meaning; `status` enum includes Active [V]; oracle (tenant 3 = 1, tenant 6 = 7) |
| `talent.first_application` | same | use / org | recruitment view | At least one job application | after `talent.open_role`; oracle |
| `talent.interview` | same | use / org | recruitment add | At least one interview schedule | after `talent.first_application`; oracle |
| `talent.offer` | same | use / org | recruitment add | At least one offer | `talent_offers` has no `deleted_at` [V]; after `talent.interview`; oracle |
| `talent.joiner_onboarding` | administrator, hr_manager, hr_executive | use / org | `/module/talent-management/onboarding` add | At least one joining plan (onboarding journey) not deleted | Table written by the Talent onboarding journey factory [R]; oracle |
| `talent.internal_job` | everyone | use / user, skippable | `/module/talent-management/mobility-and-succession` view | The person has at least one internal job application | `s_mobility_applications.user_id` exists [V] BUT dev holds 0 rows, so a positive case is [U] |

## 4. LMS (`lms`): Courses, assignments and learning

A course is a row of `sub_std_map` (the LMS course controller inserts it; `status` 1 means published) [R] `LmsCourseController`.

| Step | Who | Kind / scope | Gate | Proof in words | Why we trust it |
|---|---|---|---|---|---|
| `lms.course` | administrator, hr_manager, hr_executive | setup / org | `/module/lms/administration/course-builder` add | At least one course | `sub_std_map` tenant + `deleted_at`; dev tenant 3 holds 69 [V]; oracle |
| `lms.publish` | same | setup / org | course builder, edit | At least one course with status 1 | The publish call refuses a course with no lessons (`goLiveRefusal`) [R]; after `lms.course`; oracle |
| `lms.assign` | same | setup / org | `/module/lms/training-and-records/assignments` add | At least one assignment | `lms_assignments` tenant + `deleted_at` [V]; after `lms.publish`; oracle |
| `lms.session` | same | setup / org, skippable | `.../training-and-records/sessions-and-calendar` add | At least one session (virtual classroom) | `lms_virtual_classroom` has `seats_total`, `event_date` [V]; skippable (online-only organisations) |
| `lms.start_learning` | everyone | use / user | `/module/lms/learning/my-learning` view | The person has progress on at least one lesson | `lms_content_progress.user_id` real user 14 of 14 [V]; oracle per person |
| `lms.finish_course` | everyone | use / user | my learning, view | The person has an enrolment with status completed | Old `my_learning` (it showed OPEN courses; the new step asks for the first FINISHED one); `lms_course_enroll.status` enum includes completed [V]; after `lms.start_learning` |
| `lms.certificate` | everyone | use / user, skippable | `.../training-and-records/certifications-and-records` view | The person has a certificate | `lms_certificates.user_id` 3 of 3 [V]; after `lms.finish_course`; skippable (a course may issue none) |
| `lms.simulation` | everyone | use / user, skippable | `/module/lms/simulation-learning` view | The person has started a simulation | `g2g_simulation_progress.user_id` 9 of 9, no `deleted_at` [V]; only tenants granted the row see it |

## 5. Capability (`competency`): Competencies, ratings and development

| Step | Who | Kind / scope | Gate | Proof in words | Why we trust it |
|---|---|---|---|---|---|
| `competency.competencies` | administrator, hr_manager | setup / org | `/module/capability-intelligence/competency-library` add | At least one competency | `competency` tenant + `deleted_at` [V]; oracle |
| `competency.good_looks_like` | administrator, hr_manager | setup / org | competency library, edit | At least one item to rate (`competency_kasba_item`) | Old `capability_framework`; the table has tenant but NO `deleted_at` [V]; after `competency.competencies` |
| `competency.framework` | administrator, hr_manager | setup / org | `/module/capability-intelligence/competency-framework` add | At least one framework | `s_competency_frameworks` [V]; after `competency.competencies`; oracle |
| `competency.assessment_round` | administrator, hr_manager, hr_executive | setup / org | `/module/lms/assessments` add | At least one assessment round (cycle) | The Competency Assessments screen lives in the LMS tree, link copied from row 155 [V]; after `competency.framework` |
| `competency.measure` | administrator, hr_manager, hr_executive, department_head | setup / org | `/module/talent-management/capability-progress` view | At least one rating that is not marked as test data (`UsableRatingsProof`) | Old `measure_capability`; reads `competency_kasba_rating.is_test_data` where it exists; after `organization.people` and `competency.good_looks_like` |
| `competency.development_plan` | administrator, hr_manager, hr_executive, department_head | setup / org | `/module/talent-management/development-and-career-paths` add | At least one development plan | `s_competency_development_plans` [V]; after `competency.measure`; oracle |
| `competency.readiness` | administrator, hr_manager | setup / org | `/module/organizational-management/readiness-gates` view | No capability gate is blocked (`ReadinessGatesProof`) | Old `readiness`; custom proof; after `competency.measure`. **Changed 21 Dec 2026 (Track B, found by Track A's parity run):** an organisation with NO gate rows yet is DONE (nothing is held back, as the old checklist said): the rows are written only by the nightly `readiness:recompute` job, so no person could ever have completed the step and the dashboard would have nagged for nothing. A held-back gate is still not done |
| `competency.my_ratings` | everyone | use / user | `/module/talent-management/my-capability` view | The person has a usable rating (`MyUsableRatingsProof`) | Old `my_capability` |
| `competency.my_certifications` | everyone | use / user, skippable | `/module/talent-management/my-certifications` view | The person has at least one certification | `s_competency_certifications.user_id` 468 of 468 real users; people add their own [V] |

## 6. Tasks (`task`): Projects, tasks and the calendar

| Step | Who | Kind / scope | Gate | Proof in words | Why we trust it |
|---|---|---|---|---|---|
| `task.statuses` | administrator | setup / org, skippable | `/module/task-management/task-status` add | At least one active status of the organisation's own | The standard statuses are constants in code, the table holds only the organisation's additions [R] `TaskOptionSetService`, so it is skippable; table has 0 rows on dev |
| `task.project` | administrator, hr_manager, department_head, reporting_manager | setup / org | `/module/task-management/projects-and-workstreams` add | At least one project that is not archived | `ProjectController::store` inserts it [R]; no `deleted_at`, `archived_at` instead [V]. Known limit below |
| `task.dependency` | same | setup / org, skippable | `/module/task-management/dependencies-and-workstreams` add | At least one dependency between tasks | `task_management_dependencies` tenant, no `deleted_at` [V]; after `task.project` |
| `task.first_task` | everyone | use / user | `/module/task-management/my-tasks` add | The person created at least one task | `task.created_by` is a same-organisation user for 4337 of 4376 non-null [V] |
| `task.finish_task` | everyone | use / user | my tasks, view | The person has a task assigned to them with status COMPLETED | `task_allocated_to` same-organisation user 4524 of 4525 [V]; status values PENDING, COMPLETED, IN-PROGRESS, ON HOLD [V] |
| `task.calendar` | everyone | use / user, skippable | `/module/task-management/task-calendar` add | The person owns at least one calendar event | `owner_id` 3 of 3 real users [V] |

## 7. Sales and marketing (`crm`): Products, leads, deals and support

Read-only: no proof writes anything and no step opens a screen that sends a message (project rule; `Docs/agentic-crm/00-PROGRESS.md`, `DB-RULES.md` read first). Personal steps use `created_by` (what the person did), never `assigned_to` (which somebody else can set). `crm_picklist_values`, `crm_quote_line_items` and the other child tables have no organisation column and are not used.

| Step | Who | Kind / scope | Gate | Proof in words | Why we trust it |
|---|---|---|---|---|---|
| `crm.products` | administrator, executive | setup / org | `/portfolio` add | At least one product line with status active in the portfolio | `g2g_product_master` (the Product Master of S1); rows only for tenants 1 and 6 [V]; the old Products screen (row 449) was merged into the portfolio (S15) [R] |
| `crm.campaign` | administrator, executive | setup / org, skippable | `/module/crm/marketing/campaigns` add | At least one campaign | `crm_campaigns` tenant + `deleted_at` [V]; after `crm.products` |
| `crm.organization` | everyone | use / user | `/module/crm/marketing/organizations` add | The person added at least one company | `crm_organizations.created_by` 37 of 37 real users [V] |
| `crm.contact` | everyone | use / user | `/module/crm/marketing/contacts` add | The person added at least one contact | 109 of 109 [V]; after `crm.organization` |
| `crm.lead` | everyone | use / user | `/module/crm/marketing/leads` add | The person added at least one lead | 99 of 99 [V] |
| `crm.deal` | everyone | use / user | `/module/crm/sales/opportunities` add | The person opened at least one deal | 20 of 20 [V] |
| `crm.quote` | everyone | use / user, skippable | `/module/crm/sales/quotes` add | The person prepared at least one quote | 11 of 11 [V]; after `crm.deal` |
| `crm.ticket` | everyone | use / user, skippable | `/module/crm/support/tickets` add | The person logged at least one ticket | 41 of 41 [V]. The Support root (row 456) is stamped for organisation 6 only on dev, so other organisations never see this step |

## 8. Platform (`platform`): Email, workflows, forms, documents and audit

Central page only. **Contract conflict, see "Open questions" below: all six gates are hidden rights rows (`status = 0`).**

| Step | Who | Kind / scope | Gate (row) | Proof in words | Why we trust it |
|---|---|---|---|---|---|
| `platform.email_account` | administrator | setup / org | `/platform-services/communication` edit | An email account row with address and password both filled | The Communication screen reads four sources; `smtp_details` is the email one [R] `AccountDirectory::smtpRows`; oracle |
| `platform.workflow` | administrator | setup / org, skippable | `/platform-services/my-workflows` add (page `/platform-services/workflow`) | At least one workflow | `g2g_automation` is the Workflows and Schedules rebuild's table [R]; oracle |
| `platform.field` | administrator | setup / org, skippable | `/platform-services/fields-configuration` add | At least one question of the organisation's own | A custom field is the row in `g2g_field_meta` whose `origin_sub_institute_id` names the organisation [R] `FieldService`; this table has NO `sub_institute_id`, so that column is the organisation filter |
| `platform.process` | administrator | setup / org, skippable | `/platform-services/add-process` add | At least one process | `g2g_process` tenant, no `deleted_at` [V] |
| `platform.document` | everyone | use / user | `/documents` view | The person uploaded at least one document | `document_library.owner_id` is NOT always a person (66 of 166 are users of the organisation) but `created_by` is (145 of 146) [V] |
| `platform.audit` | administrator, auditor | use / user | `/settings?s=audit` view (page `/platform-services/audit-log`) | Acknowledged by hand | Looking at a page leaves no trace in data; the only manual step of the catalogue |

## Old dashboard checklist: where each step went

`App\Services\Onboarding\NextStepsService` has 13 steps. The test `test_every_old_dashboard_step_has_a_new_home_or_a_written_reason` reads that file and fails if a key is added or removed without this table being updated.

| Old key | New step | Change in meaning |
|---|---|---|
| `enable_modules` | none (rejected) | see "Rejected" |
| `org_profile` | `organization.profile` | same proof (legal name, address, industry) |
| `standard_roles` | `organization.roles` | same proof (nine role keys) |
| `centers` | `organization.centers` | same proof; now also shown to HR executive; skippable |
| `departments` | `organization.departments` | same proof |
| `people` | `organization.people` | same proof (more than one person) |
| `reporting_line` | `organization.reporting_line` | same proof; the old "not applicable for one person" is now "waiting on people" |
| `capability_framework` | `competency.good_looks_like` | same proof (`competency_kasba_item`), now after the competency step |
| `measure_capability` | `competency.measure` | same proof (usable ratings of the organisation); administrator added to the audience |
| `readiness` | `competency.readiness` | same proof (no blocked gate); now waits for the first ratings |
| `open_roles` | `talent.open_role` | same proof (Active posting); old audience recruiter only, now also administrator and HR |
| `my_capability` | `competency.my_ratings` | old "rate yourself" for employee, reporting manager, department head; now for everyone who may open the screen |
| `my_learning` | `lms.finish_course` | CHANGED, decided at the parity gate (21 Dec 2026, Track A): the dashboard shows the engine's own step "Finish your first course" while it is to do, so the words match what is measured. Evidence on dev: the 4 employees who were enrolled but had never opened a lesson lose the old "you have an open course" nudge; the guide shows them "Open your first lesson" on its own page. Mapping to `lms.start_learning` as well was rejected (it would prompt every employee with the LMS right) |

## Rejected (and why)

| Candidate | Why it is not a step |
|---|---|
| `enable_modules` (old) | It fires only when the person can open no screen at all. A step is tied to a menu row the person can open, so it can never be shown to that person. It needs an engine answer (a notice such as `no_role`), not a catalogue step. [R] |
| Organisation: Guided Setup wizard (`/organization/setup`, row 306) | It is the same checklist in another screen; the lead absorbs it in Phase 4. |
| Organisation: compliance and disciplinary libraries, My Department Documents | No stored action that proves "set up"; they are reading screens. |
| HRMS: leave approval workflow | The default approval chain applies while no settings row exists, so an absent row is not "undone" [R] `LeaveApprovalWorkflow`. |
| HRMS: expense categories, travel visits, payroll run, salary certificates | Expense categories were left out to keep nine steps (a good later addition: `hrms_expense_categories`, tenant + `deleted_at`, gate `.../expense-management/expense-categories` add). Travel visits, payroll runs and certificates are events; dev holds no payroll run to prove against. |
| Talent: offboarding, succession plans, mobility jobs, candidate assessments, performance | An exit is an event, not a setup. Succession plans and mobility jobs hold 0 rows on dev (nothing to prove against). Performance rows (49, 50) are hidden. |
| LMS: quiz attempt, team learning, assessments library, career explorer | Not every course has a quiz; team learning is a manager's view with nothing to do; the library and explorer rows are hidden. |
| Capability: my assessment, my growth plan, career paths, certification requirements | `competency_assessment_attempt` holds 0 rows on dev and needs a published test first; a growth plan is created FOR a person, it is not their own action; career paths and requirements are optional. |
| Task: priorities, workstreams, project members, milestones, time entries, templates | Priorities mirror statuses (one step is enough); `task_management_workstreams` and `task_management_project_members` have NO organisation column and cannot be counted; milestones, time entries and templates have no verified screen action and hold 0 rows on dev. |
| CRM: signals, playbooks, outreach, SMS notifier, customer success, agent runs, reports | Project rule: nothing may send or create a message. Playbooks are global (`gtm_playbooks.sub_institute_id` is NULL for the 17 system rows). Signals are written by the system, not by a person. Sales orders and invoices were left out to keep eight steps. |
| Platform: AI providers and models, event bus, my approvals, what's coming | Outside the scope list of the contract (communication, workflows, field settings, process builder, document library, audit). |
| Event proofs (`g2g_event`) | 145 event types exist on dev, almost all on one organisation; old organisations have rows and no events. Table proofs are used everywhere. |

## Known limits

1. A Support project also counts as a project for `task.project`: `project_kind` came with Support Projects and may not be on every host, so the proof does not filter on it.
2. Legacy organisations (dev tenants 9, 10, 14) hold 76 to 185 bulk-loaded departments: `organization.departments` is done for them, as in the old checklist.
3. Every table and column was verified on dev only. The newest tables, and so the ones most likely to be missing on another host, are `org_locations` (migration 2027_01_10), `g2g_automation` (2027_01_12), `g2g_field_meta.origin_sub_institute_id` (2027_01_16), `g2g_product_master` (2026_12_07), `g2g_simulation_progress` (2026_12_03), `hrms_shifts` (2026_11_18) and the `hrms_expense_*` tables (2026_11_19). Run `php artisan onboarding:verify-catalogue --connection=<host>` on the owner's word before the catalogue ships there.
4. On dev the HR roles, recruiter, department head and reporting manager hold almost none of the add or edit rights the setup steps need (`_evidence/c/audience-check.txt`: for example `hrms.leave_types` needs add on row 165, held by 10 of 31 administrator profiles and by no HR profile). The audience still lists them, because an administrator can grant the right in Role and Permissions and the step then appears; until then only the administrators who hold the right see it.

## Open questions for the lead

1. **Platform gates are hidden rows.** CONTRACT sections 2 and 9 say a gate must be a `status = 1` menu row; every platform row (`/platform-services/communication`, `/my-workflows`, `/fields-configuration`, `/add-process`, `/event-bus`, `/documents`, `/settings?s=audit`) is `status = 0` on dev, by design (they anchor rights; `platformright:` and `displayPlatformServicesRightsG2g` read them by link and right only). Under the stated rule the whole `platform` journey would never be shown. Proposal: the engine accepts a hidden row (`status` 0 or 1) as a gate for steps of the `platform` journey. `onboarding:verify-catalogue` and the integrity test already treat it that way and say so.
2. `organization.roles` is done on arrival for every new organisation (the nine roles are seeded). Keep it for old organisations only, or drop it?
3. `lms.finish_course` changes the meaning of `my_learning` (see the mapping table).
4. `hrms_weekdays` is named as a global table in CONTRACT section 0 but has a `sub_institute_id` column on dev [V]. Not used here.
