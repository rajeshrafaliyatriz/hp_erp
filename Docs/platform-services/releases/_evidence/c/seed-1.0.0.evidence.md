# Evidence for seed-1.0.0.json (release 1.0.0)

Track C, written 23 Dec 2026. One block per line of the seed, in the order of the file. Check each line (title, detail, administrator action) against the quote and the files under it. Tags: **[R]** read in the PR text or its files, **[I]** inferred, **[U]** not verified. Every quote below is [R]; nothing here was run in a browser by Track C.

## How this was made

- Lists: `gh pr list --repo rajeshrafaliyatriz/hp_erp --state merged --limit 300 --json number,title,mergedAt,createdAt,baseRefName,headRefName,additions,deletions,changedFiles,url` and the same for `zeeltank/g2gv0`. Merged since 2026-11-23T00:00:00Z: **100** in hp_erp and **97** in g2gv0, all into `main` (gh output; one of them, hp_erp#579, was merged into the branch `Milan-2` and is a stacked pull request of #578).
- Text and files of every one of the 197 pull requests: `gh pr view <n> --repo <repo> --json number,title,body,files,mergedAt,baseRefName,author,mergeCommit,labels`. `gh pr view` caps `files` at 100, so for the 30 pull requests with more files the full list was read with `gh api repos/<repo>/pulls/<n>/files --paginate` (GET only). Nothing was changed on GitHub.
- Dates are the `mergedAt` values gh returned (UTC, to the second), copied by a script, never typed from memory.
- A **Quote** is cut by a script out of the pull request title or body (markdown emphasis marks `**` and backticks removed, line breaks turned into spaces) and the script fails if the text is not there. An **Also** quote supports a detail the main quote does not. A quote marked "file text" is cut from a file of the pull request, read with `git show <merge commit>:<path>`.
- Every number in a title, detail or administrator action was checked by the same script against the text of the cited pull requests.
- "The PR's own checking" says what the pull request itself reports about how it was tested; Track C did not re-run any of it.

## What the 30 lines do not claim

- Which of these changes are deployed on the live server is not known to Track C. The lines say what the merged pull requests describe.
- hp_erp#660 is a shared branch: its title and body describe Field settings and Center Master, its file list (1,221 files) holds the Onboarding engine, and g2gv0#460 names it as the Onboarding back end. hp_erp#655 and hp_erp#632 are shared branches too; only the parts named in each block are claimed.
- Where a pull request says "not verified in a browser", the block says so.

## The 30 lines

### 1. Onboarding page with a step-by-step setup checklist

- **Line**: kind `new`, module link `/platform-services`, refs `hp_erp#660 g2gv0#460`
- **Title** (51 characters): Onboarding page with a step-by-step setup checklist
- **Detail** (294 characters): Tabs for Organisation setup, My start and, for people who manage onboarding, People. Each step shows its status in words, and the next step opens with a plain reason, when it is done and one button that opens the real screen. The same page opens from the Onboarding pill in each module's strip.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#660, merged 2026-12-22T09:28:38Z: "Adopt org_locations custom fields in Center Master"
  - g2gv0#460, merged 2026-12-21T12:50:38Z: "Platform Services > Onboarding screen: nine-grid tile and module-strip pill, one page for both; Integrations page removed"
- **Quote** (g2gv0#460):
  > A step is a checkbox, a title and its status as a word. The next step is open with a plain reason, "Done when ...", what the system found, and one primary button that opens the real screen
- **Also** (g2gv0#460):
  > Tabs: Organisation setup (opens first for anyone who has it), My start, People (only when the server says the person may manage)
- **Also** (g2gv0#460):
  > One page, two doors: the nine-grid Onboarding tile (central) and the Onboarding pill in each module's down-arrow strip (the same page pinned to that module with ?module=)
- **Files** that show the change:
  - g2gv0#460 (233 files in the PR): `app/platform-services/onboarding/page.tsx`, `components/domain/onboarding-guide/onboarding-guide-screen.tsx`, `components/domain/onboarding-guide/step-row.tsx`
  - hp_erp#660 (1221 files in the PR): `app/Domain/Onboarding/Catalogue/CatalogueRegistry.php`, `app/Domain/Onboarding/Catalogue/Journeys/Organization.php`
- **The PR's own checking**: g2gv0#460 says: 374 front-end tests pass, and a real Chromium run of 8 scenarios passes. hp_erp#660 is a shared branch: its title and body describe Field settings, and g2gv0#460 names it as the Onboarding back end; its full file list holds the app/Domain/Onboarding code.

### 2. Communication page for accounts, message wording, activity and rules

- **Line**: kind `new`, module link `/platform-services`, refs `hp_erp#649 g2gv0#449`
- **Title** (68 characters): Communication page for accounts, message wording, activity and rules
- **Detail** (372 characters): One page with four tabs: Accounts, Messages (wording per message type and channel), Activity (a record of every message, with filters) and Rules (mode, daily limits, quiet hours). It covers email, SMS and WhatsApp, and every organisation starts in Watching only mode. Communication replaces Integrations, and My Profile > Notifications gets a grid of channel and category.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#649, merged 2026-12-15T07:28:33Z: "Platform Services > Communication (menu 2): one ledger, one door, honest states, a safety floor"
  - g2gv0#449, merged 2026-12-15T07:28:53Z: "Platform Services > Communication (menu 2): the screens"
- **Quote** (g2gv0#449):
  > One page, four tabs (/platform-services/communication): Accounts (add, test, edit, remove; "Other connections"), Messages (wording per message type and channel, variable chips, preview, "Send a test to me"), Activity (the ledger: filters, a drawer with the timeline, "why this account"), Rules (mode, safety floor, daily limits, quiet hours, test recipients)
- **Also** (hp_erp#649):
  > No organisation is live: every organisation starts in Watching only.
- **Also** (g2gv0#449):
  > Launcher / registry: Communication replaces Integrations;
- **Also** (g2gv0#449):
  > My Profile > Notifications: a channel x category grid under the existing list; locked rows say why.
- **Files** that show the change:
  - g2gv0#449 (37 files in the PR): `app/platform-services/communication/page.tsx`, `components/domain/communication/accounts-tab.tsx`, `components/domain/communication/activity-tab.tsx`
  - hp_erp#649 (169 files in the PR): `routes/communication.php`, `app/Domain/Communication/Api/OverviewService.php`, `app/Domain/Communication/Api/RulesService.php`
- **The PR's own checking**: g2gv0#449 says: 64 unit tests pass; a Chromium run at 1440, 1024 and 390 px with axe found 0 violations. hp_erp#649 says: 266 tests pass.

### 3. Audit log shows each change as a plain sentence

- **Line**: kind `new`, module link `/platform-services`, refs `hp_erp#650 g2gv0#450`
- **Title** (47 characters): Audit log shows each change as a plain sentence
- **Detail** (325 characters): Changes are listed day by day with filters for module, dates, action, person and outcome. A row opens a before and after table, and the list can be exported to CSV. A My activity tab shows your own entries, and the employee drawer and the Roles and permissions screen get a History view for people who may read the audit log.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#650, merged 2026-12-15T07:46:16Z: "Audit Log: one unified, readable audit system (store, /api/audit, coverage floor, wave-1 events, legacy trails)"
  - g2gv0#450, merged 2026-12-15T07:45:52Z: "Audit Log screen: own route, filters, before/after drawer, My activity, History timeline"
- **Quote** (g2gv0#450):
  > A day-grouped table whose sentences read in words (no ids); filters (module, dates, action, person, done by, outcome, search, reset) with active chips; a row drawer with a typed before/after table; "Technical details" for the administrator and the auditor; CSV export; a health strip; phone layout.
- **Also** (g2gv0#450):
  > New route /platform-services/audit-log with tabs Audit log, My activity, Pipeline
- **Also** (g2gv0#450):
  > Reusable AuditTimeline: a History tab in the employee drawer and a History drawer in Roles and Permissions (full tier only).
- **Files** that show the change:
  - g2gv0#450 (31 files in the PR): `app/platform-services/audit-log/page.tsx`, `components/domain/audit/audit-list.tsx`, `components/domain/audit/audit-detail.tsx`, `components/domain/audit/audit-timeline.tsx`
  - hp_erp#650 (239 files in the PR): `app/Domain/Audit/Audit.php`, `app/Http/Controllers/Api/Audit/AuditController.php`
- **The PR's own checking**: g2gv0#450 says: a real browser pass (auditor, administrator, employee; 1440 and 390 px) with 0 console errors and 0 axe violations in the audit parts.

### 4. Process builder: step-by-step processes that become tasks

- **Line**: kind `new`, module link `/platform-services`, refs `hp_erp#657 g2gv0#454`
- **Title** (57 characters): Process builder: step-by-step processes that become tasks
- **Detail** (333 characters): A process can belong to the whole organisation, one module or one department. A hub lists them (the first visit offers starter templates) and each process has Steps, Map, Runs and History. When a process runs, each step becomes an ordinary task for its person once the step before it is done. It is open to Administrators by default.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#657, merged 2026-12-16T08:55:13Z: "Process Builder: complete backend, migration, evidence and Gujarati docs"
  - g2gv0#454, merged 2026-12-16T08:55:25Z: "Process Builder: complete frontend workspace and live registry status"
- **Quote** (g2gv0#454):
  > Complete the verified Process Builder hub, workspace, run screens, and live registry status.
- **Also** (hp_erp#657, file docs/platform-services/process-builder/COMPLETION-REPORT.md at the merge commit):
  > the hub at /platform-services/add-process (a table with where, group, step rail, running, status; the first visit offers three starter templates), the workspace at /platform-services/add-process/{id} (Steps, Map, Runs, History), the run page at /platform-services/add-process/runs/{id}; the Department tab and the module tabs are the same workspace pre-filtered. The step list is the one editor; the Map is a read-only picture of the same steps.
- **Also** (hp_erp#657, file docs/platform-services/process-builder/COMPLETION-REPORT.md at the merge commit):
  > The task is the step. A human step's task is an ordinary row of the task table with a process_step link (task_links); finishing it in Task Management (My Tasks, the Task Calendar, any task screen) finishes the step and moves the run on
- **Also** (hp_erp#657, file docs/platform-services/process-builder/COMPLETION-REPORT.md at the merge commit):
  > One hidden menu row "Process builder" (Administrators only by default, shown in Roles and Permissions) with View / Add / Edit / Delete;
- **Files** that show the change:
  - g2gv0#454 (87 files in the PR): `app/platform-services/add-process/page.tsx`, `app/platform-services/add-process/[id]/page.tsx`, `components/domain/process/workspace/map-tab.tsx`
  - hp_erp#657 (278 files in the PR): `docs/platform-services/process-builder/COMPLETION-REPORT.md`, `app/Domain/Process/Engine/ProcessRunEngine.php`, `routes/process.php`
- **The PR's own checking**: g2gv0#454 says: a browser journey of 17 of 17 steps with no console, page or request errors. The PR bodies are one sentence each; the description comes from COMPLETION-REPORT.md in hp_erp#657 (file text at the merge commit).

### 5. Master setup: probation, task deadlines, scoring scales and credential reminders

- **Line**: kind `new`, module link `/platform-services`, refs `hp_erp#672 g2gv0#468`
- **Title** (80 characters): Master setup: probation, task deadlines, scoring scales and credential reminders
- **Detail** (276 characters): An authorised person can now set Probation and notice, Task priorities and deadlines, Capability scale and scoring, Performance rating scale and Credential reminders for the organisation, and the modules follow them. An organisation that saved nothing keeps today's behaviour.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#672, merged 2026-12-22T12:33:58Z: "Platform Services > Master Setup: five more areas (back end), no migration"
  - g2gv0#468, merged 2026-12-22T12:33:37Z: "Platform Services > Master Setup: the screens of five more areas (front end)"
- **Quote** (hp_erp#672):
  > One screen where an authorised person sets how the organisation works, and the real modules then obey it (no developer, no redeploy).
- **Also** (hp_erp#672):
  > Nothing changes for an organisation that saved nothing: every default equals today's behaviour.
- **Also** (g2gv0#468):
  > The screens of Probation and notice (and the exit form that fills the last working day), Task priorities and deadlines (the Create Task priority choice, My Tasks filter, backlog and board read the organisation's own list with Urgent first; picking a priority suggests the due date from GET /api/task-management/sla-default, never over a date the person typed), Capability scale and scoring, Performance rating scale (rating boxes stop at the cycle's own scale) and Credential reminders
- **Files** that show the change:
  - g2gv0#468 (68 files in the PR): `components/domain/master-setup/probation-notice-form.tsx`, `components/domain/master-setup/capability-scale-form.tsx`, `components/domain/master-setup/rating-scale-form.tsx`, `components/domain/master-setup/credential-reminders-form.tsx`
  - hp_erp#672 (176 files in the PR): `app/Domain/MasterSetup/Areas/ProbationNoticeArea.php`, `app/Domain/MasterSetup/Areas/TaskPrioritySlaArea.php`, `app/Domain/MasterSetup/Areas/CapabilityScaleArea.php`, `app/Domain/MasterSetup/Areas/RatingScaleArea.php`, `app/Domain/MasterSetup/Areas/CredentialRemindersArea.php`
- **The PR's own checking**: g2gv0#468 says: 1,311 front-end tests pass and each screen was seen in a real browser; the rating and credential screens were not seen at 390 px. hp_erp#672 says: 1,927 tests pass; not run on MariaDB 10.1.

### 6. My approvals lists everything waiting for your decision

- **Line**: kind `new`, module link `/platform-services`, refs `hp_erp#655 g2gv0#453`
- **Title** (55 characters): My approvals lists everything waiting for your decision
- **Detail** (311 characters): A workflow's questions can be answered on the page with Approve or Reject and a reason. Requests that wait in the older approval flows (leave, offers, requisitions, attendance corrections, exit, transfers, mapping reviews and task approvals) are listed read only, each with a link to the screen that decides it.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#655, merged 2026-12-16T06:02:09Z: "Workflows and Schedules, Stage B: approvals inbox with the older engines, the Talent onboarding step, a per-offer lock (shared branch: includes Field..."
  - g2gv0#453, merged 2026-12-16T06:02:37Z: "Workflows and Schedules, Stage B: My approvals screen and the approval step's picker (shared branch: includes Field Settings commits)"
- **Quote** (hp_erp#655):
  > My approvals is one list: a workflow's questions (answered on the page) and, read only, what waits in the older engines (leave, offers, requisitions, attendance corrections, exit, transfers, mapping reviews, task approvals), each with a link to the screen that decides it.
- **Also** (g2gv0#453):
  > the questions a workflow put to the person (Approve and Reject, with a reason)
- **Files** that show the change:
  - g2gv0#453 (93 files in the PR): `app/platform-services/my-approvals/page.tsx`
  - hp_erp#655 (499 files in the PR): `app/Domain/Automation/Approval/ApprovalInbox.php`, `app/Domain/Automation/Approval/ApprovalSteps.php`, `app/Http/Controllers/Platform/AutomationApprovalController.php`
- **The PR's own checking**: g2gv0#453 says: 1,023 automation front-end tests pass and a real Chromium run at 1440 and 390 px shows no console or request errors. Both PRs sit on a shared branch (they also carry Field settings commits).

### 7. Project Management gains a Gantt timeline and permanent project delete

- **Line**: kind `new`, module link `/module/task-management`, refs `hp_erp#658 hp_erp#668 g2gv0#455 g2gv0#462 g2gv0#465`
- **Title** (70 characters): Project Management gains a Gantt timeline and permanent project delete
- **Detail** (330 characters): Every project has a Timeline tab with an interactive Gantt chart, and the project list has a Projects | Timeline switch with filters for project, workstream, person, type, status and dates. Dates changed in the chart show in My Tasks and the Task Calendar. A project can be deleted permanently from its menu after typing its name.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#658, merged 2026-12-16T11:03:22Z: "Complete Support Projects backend and interactive Gantt API"
  - hp_erp#668, merged 2026-12-22T10:43:02Z: "Remove the Backend (PHPUnit) GitHub Actions workflow"
  - g2gv0#455, merged 2026-12-16T11:03:53Z: "Complete Support Projects screens and interactive Gantt"
  - g2gv0#462, merged 2026-12-22T09:28:54Z: "Support Projects into Project Management, release 1 (front end): one Gantt with filters inside Project Management"
  - g2gv0#465, merged 2026-12-22T10:43:42Z: "Support Projects removed from Project Management (front end): the Gantt uses the whole screen, a project can be deleted permanently"
- **Quote** (g2gv0#462):
  > Every project's Timeline tab is the interactive Gantt. The project list has a Projects | Timeline switch: the same Gantt across every project the person may see, with one Filters button (Project, Workstream, Person, Type, Status, date range), removable chips, and the filters kept in the address.
- **Also** (g2gv0#462):
  > Every change goes through the one schedule route, so My Tasks, the Task Calendar and the dashboard read the same dates.
- **Also** (g2gv0#465):
  > Permanent delete: "Delete permanently…" in the project page menu and on the list card menu. The dialog names the project, says it cannot be undone, says how many tasks stay in My Tasks without a project, and enables the red button only when the project name is typed.
- **Files** that show the change:
  - g2gv0#462 (153 files in the PR): `components/domain/gantt/gantt-chart.tsx`, `components/domain/gantt/gantt-filters-popover.tsx`, `components/domain/gantt/portfolio-timeline.tsx`, `components/domain/gantt/project-timeline.tsx`
  - g2gv0#455 (109 files in the PR): `components/domain/gantt/gantt-view.tsx`
  - g2gv0#465 (65 files in the PR): `components/domain/task/delete-project-dialog.tsx`
  - hp_erp#658 (78 files in the PR): `app/Http/Controllers/Api/TaskManagement/GanttController.php`, `app/Services/TaskManagement/GanttFeedService.php`
  - hp_erp#668 (72 files in the PR): `app/Http/Controllers/Api/TaskManagement/ProjectController.php`
- **The PR's own checking**: g2gv0#462 and g2gv0#465 both say: nothing was looked at in a browser; the owner reviews the live screens. g2gv0#455 says: a real browser proof of the Gantt on 16 Dec. #462 first added Customer implementations and #465 removed them again, so only what #465 leaves is claimed. hp_erp#668 is titled as the removal of a CI workflow; g2gv0#465 names it as the back end of the permanent delete (a commit inside it), and its file list holds ProjectController.php.

### 8. Centers inside an institute, with Center then Department in employee forms

- **Line**: kind `new`, module link `/module/organizational-management`, refs `hp_erp#623 g2gv0#425`
- **Title** (74 characters): Centers inside an institute, with Center then Department in employee forms
- **Detail** (312 characters): A Centers screen under Organization Setup lists each center with its place, manager and department and people counts, and lets you add, edit, activate or deactivate it. Add Employee and the employee drawer ask for a Center first, then a Department, and once an institute has centers a new employee must have one.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#623, merged 2026-12-02T12:46:32Z: "feat(org): Centers inside an institute - departments, employees, transfer, structure, dashboard filter (backend)"
  - g2gv0#425, merged 2026-12-02T12:44:44Z: "feat(org): Centers screen and Center-then-Department in the employee forms (front end)"
- **Quote** (g2gv0#425):
  > Centers screen under Organization Setup (a copy of the Shift Master pattern): list with place, manager, department and people counts; add/edit dialog; one-click activate/deactivate;
- **Also** (g2gv0#425):
  > Center, then Department in the Add Employee sheet and in the employee drawer's Personal Details tab, through one shared component
- **Also** (g2gv0#425):
  > and a NEW employee must have a center once the institute has centers
- **Files** that show the change:
  - g2gv0#425 (31 files in the PR): `components/domain/organization/center-master.tsx`, `components/domain/organization/center-department-fields.tsx`, `services/organization/centers.ts`
  - hp_erp#623 (62 files in the PR): `app/Services/Org/OrgStructureService.php`, `app/Services/Org/EmployeeCenterRules.php`, `database/migrations/2027_01_10_090000_create_org_locations_table.php`
- **The PR's own checking**: g2gv0#425 says: real Chrome as a branch administrator, 13 of 13 checks for the Centers screen and 9 of 9 that could run for the employee forms. The Centers menu row already exists on live.

### 9. Group administrators enter any branch with one sign-in

- **Line**: kind `new`, module link `null`, refs `hp_erp#619 g2gv0#415`
- **Title** (54 characters): Group administrators enter any branch with one sign-in
- **Detail** (244 characters): A group administrator signs in once and switches to any branch from a dropdown in the header, with a banner that says which branch is open and a way back to the group. A Group overview page shows every institute side by side with a Group total.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#619, merged 2026-11-30T10:57:11Z: "feat(group): parent institute with branches; a group admin enters a branch with no second login"
  - g2gv0#415, merged 2026-11-30T10:57:32Z: "feat(group): institute switcher, group banner and Group overview page"
- **Quote** (g2gv0#415):
  > A group admin signs in once and can enter any branch from a header dropdown with no second login, see a "Viewing <branch> as group admin" banner, return, and open a Group overview of every institute side by side.
- **Also** (g2gv0#415):
  > One section per module, institutes as rows (parent labelled "Group HQ"), a "Group total" row.
- **Files** that show the change:
  - g2gv0#415 (22 files in the PR): `app/group/page.tsx`, `components/shell/tenant-switcher.tsx`, `components/shell/group-banner.tsx`, `components/domain/group/group-overview.tsx`
  - hp_erp#619 (101 files in the PR): `app/Services/Group/GroupAccess.php`, `app/Services/Group/GroupOverviewService.php`, `app/Http/Controllers/Api/Group/GroupController.php`, `app/Http/Middleware/RequireGroupAdmin.php`
- **The PR's own checking**: hp_erp#619 and g2gv0#415 say the database changes were already applied on db3 (live).

### 10. Outreach tab in Market Signals brings Outreach and SMS Notifier together

- **Line**: kind `new`, module link `/module/crm`, refs `hp_erp#610 g2gv0#404 g2gv0#408`
- **Title** (72 characters): Outreach tab in Market Signals brings Outreach and SMS Notifier together
- **Detail** (289 characters): Companies, All people and Messages views list the companies and people that signals found, with a Reach chip such as Email and phone, Phone only or Do not contact, and filters for Product, Sub-product, ICP and Region. Write message saves one draft per person; nothing is sent from the tab.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#610, merged 2026-11-27T08:40:29Z: "Outreach tab of Market Signals (backend): drafts only, convert to lead, Organization made on Closed Won"
  - g2gv0#404, merged 2026-11-27T08:40:10Z: "Outreach tab of Market Signals: Outreach and SMS Notifier merged, Organizations layout, drafts only (front end)"
  - g2gv0#408, merged 2026-11-27T13:20:45Z: "feat(outreach): Product, Sub-product, ICP and Region filters on Compa…"
- **Quote** (g2gv0#404):
  > Write message saves one draft per person and offers Submit for approval. Nothing sends from the tab (no send, approve or schedule control exists in those files; a source-scan test pins it). People who cannot be reached are listed as skipped with the reason. SMS is shown but off.
- **Also** (g2gv0#404):
  > Companies | All people | Messages. Companies and people come from the signals' research (found contacts, marked unverified) plus ones added by hand, with the CRM contact's fields, a plain Reach chip (Email and phone / Email only / Phone only / Needs details / Do not contact)
- **Also** (g2gv0#408):
  > One shared bar of four searchable selects (All ..., options with live counts, Not recorded, Clear filters) on the three Outreach screens.
- **Files** that show the change:
  - g2gv0#404 (156 files in the PR): `app/signals/outreach/page.tsx`, `components/domain/signals/outreach/add-company-dialog.tsx`, `components/domain/signals/convert-signal-dialog.tsx`
  - g2gv0#408 (21 files in the PR): `components/domain/signals/outreach/outreach-filter-bar.tsx`, `components/domain/signals/outreach/use-outreach-filters.ts`
  - hp_erp#610 (32 files in the PR): `app/Domain/Signals/Outreach/OutreachDirectory.php`, `app/Domain/Signals/Outreach/OutreachReach.php`, `app/Domain/Signals/Outreach/OutreachWriter.php`
- **The PR's own checking**: g2gv0#404 says: the whole suite ran with only 3 known failures. hp_erp#610 says: nothing here sends a message.

### 11. Prices carry a currency and tax, and a Product shows its total

- **Line**: kind `new`, module link `/module/crm`, refs `hp_erp#593 g2gv0#387`
- **Title** (62 characters): Prices carry a currency and tax, and a Product shows its total
- **Detail** (284 characters): A Sub-product price has a currency (12 to choose from, INR by default) and a tax rate that matches it, and the form shows price plus tax as a total. A Product shows one total per currency from its Sub-products. Quotes, sales orders and invoices warn when line currencies do not match.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#593, merged 2026-11-25T08:39:49Z: "S16 pricing: currency, tax by currency, Product total from Sub-product prices; Price Book removed (backend)"
  - g2gv0#387, merged 2026-11-25T08:39:14Z: "S16 pricing front end: currency badge, price + tax card, Product total; Price Book removed"
- **Quote** (g2gv0#387):
  > currency badge and select (12 currencies, default INR), a live price + tax card on the Sub-product form and Details tab ("Price 1,000.00 + GST 18% 180.00 = Total 1,180.00"), tax rates filtered by currency, a per-currency total on the Product page and in the list,
- **Also** (g2gv0#387):
  > CRM hookups: a currency_mismatch sentence on the quote, sales order, invoice and purchase order line tables;
- **Also** (hp_erp#593):
  > Product total: a Product's price is computed from its Sub-products, one total per currency, in one grouped query
- **Files** that show the change:
  - g2gv0#387 (101 files in the PR): `lib/money/currencies.ts`, `lib/money/tax.ts`, `components/domain/portfolio/currency-select.tsx`, `components/domain/portfolio/currency-badge.tsx`
  - hp_erp#593 (56 files in the PR): `app/Domain/Money/Currencies.php`, `app/Domain/Money/TaxCalculator.php`, `config/currencies.php`
- **The PR's own checking**: g2gv0#387 and hp_erp#593 say: not verified in a real browser (the shared dev front-end server was blank); the suites pass.

### 12. Write a competency assessment by hand, with no AI

- **Line**: kind `new`, module link `/module/capability-intelligence`, refs `hp_erp#644 g2gv0#445`
- **Title** (49 characters): Write a competency assessment by hand, with no AI
- **Detail** (282 characters): A new card in the Assessment Studio lets HR or an administrator write multiple-choice questions one by one. The rules (2 to 6 options, no duplicates, a marked correct answer, at least 2 questions per tested item) are checked as you type, and Save stays off until the draft is valid.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#644, merged 2026-12-14T09:22:24Z: "Capability: assessments written by hand, score matches the engine, GET /login off by default"
  - g2gv0#445, merged 2026-12-14T09:21:31Z: "Capability: write an assessment by hand, and four labels that said the wrong thing"
- **Quote** (g2gv0#445):
  > New - "Write an assessment by hand" card under the generator in the Assessment Studio. HR/Admin write multiple-choice questions item by item, with no AI call and no cost.
- **Also** (g2gv0#445):
  > the rules (2-6 options, no duplicate options, a marked correct answer, at least 2 questions for every tested item) are checked as they type by lib/competency/assessment-author.ts, which mirrors the server - Save stays off until the draft is valid;
- **Files** that show the change:
  - g2gv0#445 (18 files in the PR): `components/domain/competency/cm-assessment-author.tsx`, `lib/competency/assessment-author.ts`
  - hp_erp#644 (15 files in the PR): `app/Http/Controllers/Api/Competency/AiAssessmentController.php`, `routes/api.php`
- **The PR's own checking**: g2gv0#445 says: not driven in a real browser; covered by jsdom tests against a mocked service.

### 13. Shifts, attendance and schedules on one screen under HRIT

- **Line**: kind `improved`, module link `/module/hrit-solutions`, refs `hp_erp#666 g2gv0#464`
- **Title** (57 characters): Shifts, attendance and schedules on one screen under HRIT
- **Detail** (265 characters): Manage Employee Attendance now has four tabs: Attendance, Shifts, Schedules and History. A shift is a weekly pattern, so a half-day Saturday can be set, and a new hire gets the shift from the offer or else the department default. Payroll calculations are unchanged.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#666, merged 2026-12-22T10:36:35Z: "Shift / Attendance / Schedule: one system under HRIT (back end)"
  - g2gv0#464, merged 2026-12-22T10:00:32Z: "Shift / Attendance / Schedule: one desk under HRIT (front end)"
- **Quote** (g2gv0#464):
  > One desk: Manage Employee Attendance (menu 433, same URL) is a tab shell: Attendance | Shifts | Schedules | History (?tab=; the old ?tab=hours opens Schedules).
- **Also** (hp_erp#666):
  > A shift is a weekly pattern (hrms_shift_days, so a half-day Saturday is real) with a category;
- **Also** (hp_erp#666):
  > Hire: the offer's hours, else the department default, else "not set".
- **Also** (hp_erp#666):
  > Pay-neutral by construction PayrollController is untouched (identical blob)
- **Files** that show the change:
  - g2gv0#464 (51 files in the PR): `components/domain/hrms/hrit/attendance-management/manage-employee-attendance/attendance-tab.tsx`, `components/domain/hrms/hrit/attendance-management/manage-employee-attendance/shifts-tab.tsx`, `components/domain/hrms/hrit/attendance-management/manage-employee-attendance/schedules-tab.tsx`, `components/domain/hrms/hrit/attendance-management/manage-employee-attendance/history-tab.tsx`
  - hp_erp#666 (227 files in the PR): `app/Services/Attendance/RosterWriter.php`, `database/migrations/2027_01_23_100100_create_hrms_shift_days.php`
- **The PR's own checking**: g2gv0#464 says: 132 tests pass, axe found 0 violations in 12 contexts, and a real-browser walk passed 16 of 16 steps at two widths; some actions were not proved in a browser. hp_erp#666 says: 287 tests pass.

### 14. A clear message when a role cannot open a screen

- **Line**: kind `improved`, module link `null`, refs `hp_erp#648 g2gv0#448`
- **Title** (48 characters): A clear message when a role cannot open a screen
- **Detail** (250 characters): A screen the role may not open now says "You don't have access to this screen" with a way back to your screens, instead of showing grey placeholders. A role with no screens at all sees "Your role has no screens yet". Administrators are never refused.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#648, merged 2026-12-15T05:19:34Z: "Roles and Permissions: menu rights in shadow mode (D1), screen-access answer for the shell (D10), D4 data record (back end)"
  - g2gv0#448, merged 2026-12-15T05:19:48Z: "Shell: no-access screen and no-screens-yet screen for roles (D10, front end)"
- **Quote** (g2gv0#448):
  > A refused screen shows "You don't have access to this screen" with "Back to my screens" instead of mounting the screen and leaving grey placeholders.
- **Also** (g2gv0#448):
  > A role whose sidebar was read and is empty sees "Your role has no screens yet" instead of grey blocks for ever.
- **Also** (g2gv0#448):
  > An administrator is never refused.
- **Files** that show the change:
  - g2gv0#448 (21 files in the PR): `components/shell/no-access-screen.tsx`, `components/shell/content-gate.tsx`, `hooks/use-screen-access.ts`
  - hp_erp#648 (316 files in the PR): `app/Http/Controllers/user/tblmenumasterG2gController.php`
- **The PR's own checking**: g2gv0#448 says: 23 of 23 checks in a real Chromium against the real back end; not checked in dark mode or at phone width. The screen only holds back as advice: any failure opens the screen as before.

### 15. Capability dashboard with key figures, charts and a real calendar

- **Line**: kind `improved`, module link `/module/capability-intelligence`, refs `hp_erp#631 hp_erp#632 g2gv0#434 g2gv0#436`
- **Title** (65 characters): Capability dashboard with key figures, charts and a real calendar
- **Detail** (282 characters): The dashboard opens with one plain sentence, six key figures (Requirements met, People fully ready, Checked by someone else, Open gaps, Needs attention, Ratings this month) and charts. A month calendar marks what falls due, and a numbered Do these next list shows what waits on you.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#631, merged 2026-12-08T07:27:42Z: "Capability dashboard: a real calendar feed (back end) - merge FIRST"
  - hp_erp#632, merged 2026-12-08T12:59:48Z: "Capability dashboard figures + Task Management: linked tasks and ongoing responsibility (back end) - merge first"
  - g2gv0#434, merged 2026-12-08T07:28:03Z: "Capability dashboard: full redesign and a shared dashboard kit (front end) - merge SECOND"
  - g2gv0#436, merged 2026-12-08T12:58:57Z: "Capability dashboard key figures and charts + Task Management: Ongoing display (front end) - merge second"
- **Quote** (g2gv0#436):
  > then six key figures: Requirements met, People fully ready, Checked by someone else (with a slim bar: solid is checked, striped is self-rated), Open gaps, Needs attention, Ratings this month.
- **Also** (g2gv0#434):
  > Do these next: the first three things that wait on a person, numbered; the rest listed quietly beneath, never hidden.
- **Also** (g2gv0#434):
  > a real calendar (month grid with a dot on days that have something, and a list: overdue plus the next 14 days, or the chosen day)
- **Also** (hp_erp#631):
  > Six kinds of dated thing, one row per day and kind with a count and a ready-worded label: assessment due, credential expires, development plan due, learning assignment due, assessment cycle starts, assessment cycle ends.
- **Files** that show the change:
  - g2gv0#436 (67 files in the PR): `components/shared/dashboard/donut-chart.tsx`, `components/shared/dashboard/column-chart.tsx`
  - g2gv0#434 (32 files in the PR): `components/domain/competency/cm-command-center-view.tsx`
  - hp_erp#631 (13 files in the PR): `app/Services/Competency/CommandCenterCalendar.php`
  - hp_erp#632 (234 files in the PR): `app/Services/Competency/CommandCenterAnalytics.php`
- **The PR's own checking**: g2gv0#434 says: 63 of 63 checks in a real browser at 1280, 768 and 390 px. g2gv0#436 says: not seen with real data for the By center and Coming due charts. g2gv0#436 and hp_erp#632 also carry Task Management work that is not claimed here.

### 16. Capability Intelligence screens grouped into four folders with plain titles

- **Line**: kind `improved`, module link `/module/capability-intelligence`, refs `hp_erp#646 hp_erp#652 g2gv0#446 g2gv0#451`
- **Title** (75 characters): Capability Intelligence screens grouped into four folders with plain titles
- **Detail** (243 characters): Capability Model, Assess & Review, Gaps & Development and My Growth now hold the capability screens, including nine that moved in from Talent Management and the LMS. Every screen is titled like its menu entry, and the old addresses still open.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#646, merged 2026-12-14T10:45:37Z: "Capability: one module - every capability screen under Capability Intelligence, in working order"
  - hp_erp#652, merged 2026-12-15T08:45:29Z: "Capability: four folders under Capability Intelligence, and the Recruitment view for the HR Executive profiles"
  - g2gv0#446, merged 2026-12-14T10:45:58Z: "Capability Intelligence: open the nine screens that move into the module"
  - g2gv0#451, merged 2026-12-15T08:45:46Z: "Capability Intelligence: every screen titled like its menu entry, plain words, fewer duplicate doors, Calendar kept, Recruitment tidied"
- **Quote** (hp_erp#652):
  > Capability Intelligence > Dashboard | Capability Model (Roles, Tasks & Skills, Competencies, Frameworks & Requirements, Role Explorer) | Assess & Review (Competency Assessments, Employee Profiles, Capability Progress) | Gaps & Development (Gap Inbox, Development & Career Paths, Certifications) | Approvals & Audit Trail | My Growth (My Capability, My Competency Assessment, My Certifications).
- **Also** (hp_erp#646):
  > Nine of them come from Talent Management and the LMS
- **Also** (g2gv0#451):
  > all fifteen screens are titled like their menu entry
- **Also** (g2gv0#446):
  > Their addresses (URLs) do not change; only the module the sidebar files them under does.
- **Files** that show the change:
  - hp_erp#652 (60 files in the PR): `app/Console/Commands/CapabilityGroupSidebarCommand.php`
  - hp_erp#646 (4 files in the PR): `app/Console/Commands/CapabilityGroupSidebarCommand.php`
  - g2gv0#446 (2 files in the PR): `hooks/content-map-m2.ts`
  - g2gv0#451 (219 files in the PR): `components/domain/competency/cm-command-center-view.tsx`, `components/domain/competency/cm-candidate-assessments.tsx`
- **The PR's own checking**: hp_erp#646 and hp_erp#652 say the menu move was already applied on dev and db3. g2gv0#451 says: real browser, all fifteen screens open with title equal to the menu name; employee 63, db3 data and mobile width were not checked.

### 17. Course versions, with a change note and an optional refresher

- **Line**: kind `improved`, module link `/module/lms`, refs `hp_erp#636 g2gv0#439`
- **Title** (61 characters): Course versions, with a change note and an optional refresher
- **Detail** (324 characters): Publishing a change to a course asks for a change note and what it means for people who already completed it: leave them, offer a refresher or re-open the course. My Learning shows a banner when a new version is available, and Course Builder keeps a version history. A course with no lesson cannot be published or activated.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#636, merged 2026-12-09T10:40:08Z: "LMS: security fixes, one completion door, course versions + publish gate, Team Learning (back end)"
  - g2gv0#439, merged 2026-12-09T10:40:23Z: "LMS: Team Learning and trainer screens, course versions, assignment reasons (front end)"
- **Quote** (g2gv0#439):
  > Course Builder: Publish goes through the new publish route. A dialog asks for a change note and what the change means for people who already completed (leave them / offer a refresher / re-open the course). Version history in the rail.
- **Also** (g2gv0#439):
  > My Learning: a banner when a new version is available (Take the refresher / Not now), "Completed on version N".
- **Also** (hp_erp#636):
  > A course with no lesson cannot be published or activated (422 "A course needs at least one lesson before it is published")
- **Files** that show the change:
  - g2gv0#439 (61 files in the PR): `components/domain/lms/course-builder/course-version-panel.tsx`, `components/domain/lms/catalog/course-details-sheet.tsx`
  - hp_erp#636 (173 files in the PR): `app/Services/Lms/CourseLifecycle.php`, `app/Http/Controllers/Api/LmsCourseVersionController.php`
- **The PR's own checking**: g2gv0#439 says: 219 of 219 LMS tests pass and no browser run was available, so the publish dialog and the My Learning banner were not seen in a real browser.

### 18. Product Portfolio is one list of Products with their Sub-products

- **Line**: kind `improved`, module link `/module/crm`, refs `hp_erp#578 hp_erp#581 g2gv0#376 g2gv0#378 g2gv0#382 g2gv0#410`
- **Title** (65 characters): Product Portfolio is one list of Products with their Sub-products
- **Detail** (328 characters): One list replaces the separate Products and Services screens, with filters for Product, Type, Sold in CRM, Readiness and Status and one Add and Edit form. It opens as a tab of Market Signals, and the old Products and Services addresses still open it. The Product page lists active Sub-products only, with a Show archived button.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#578, merged 2026-11-23T07:30:01Z: "feat(products, auth): one Product Portfolio backend, read API and pair review; fix: any bearer string was a signed-in caller (S15)"
  - hp_erp#581, merged 2026-11-23T11:05:39Z: "Product Portfolio backend: one door for a Product, archive by section, readers that speak Product / Sub-product"
  - g2gv0#376, merged 2026-11-23T07:25:45Z: "feat(signals, portfolio): Signal Review inside Company Opportunities, and the Product Portfolio form and pages (S15)"
  - g2gv0#378, merged 2026-11-23T11:05:13Z: "Product Portfolio: one list instead of Products and Services"
  - g2gv0#382, merged 2026-11-24T05:07:33Z: "No Product Portfolio entry in the sidebar: the list is the Market Signals tab"
  - g2gv0#410, merged 2026-11-27T13:54:02Z: "Fix: the product page lists only the active sub-products (22 shown against 6); archived ones open on request"
- **Quote** (g2gv0#378):
  > /portfolio is the one product screen: Products with their Sub-products under them, three header actions (More, Add product, Add sub-product), filters in one row kept in the address (Product, Type, Sold in CRM, Readiness, Status)
- **Also** (g2gv0#382):
  > /portfolio (the list address), the old /module/crm/sales/products and /services addresses, and the "All products" / Back links of the Product page send a visitor to the tab (/signals/portfolio), keeping the query.
- **Also** (g2gv0#410):
  > The Sub-products tab and the Signals & ICP tab list only the active sub-products, like the list and the header. The tab count and the header say the same number. - A Show N archived button under the list opens the archived ones (and Hide archived
- **Files** that show the change:
  - g2gv0#378 (150 files in the PR): `app/portfolio/page.tsx`, `components/domain/portfolio/portfolio-list.tsx`, `components/domain/portfolio/portfolio-list-toolbar.tsx`
  - g2gv0#382 (13 files in the PR): `lib/portfolio-redirect.ts`, `app/portfolio/page.tsx`
  - g2gv0#410 (4 files in the PR): `components/domain/portfolio/product-sub-products.tsx`
  - g2gv0#376 (147 files in the PR): `components/domain/portfolio/product-form-drawer.tsx`, `app/portfolio/products/[id]/page.tsx`
  - hp_erp#578 (205 files in the PR): `app/Domain/ProductMaster/ProductWriter.php`
  - hp_erp#581 (136 files in the PR): `app/Domain/ProductMaster/ProductWriter.php`, `app/Domain/ProductMaster/ProductListQuery.php`
- **The PR's own checking**: g2gv0#378 says: 36 of 37 checks twice in a real browser (the one failure is the shared shell at 390 px). g2gv0#410 says: not opened in a real browser against the live database; checked with the app's own list code and screen tests.

### 19. Contacts are now People on the company page

- **Line**: kind `improved`, module link `/module/crm`, refs `hp_erp#595 g2gv0#390`
- **Title** (43 characters): Contacts are now People on the company page
- **Detail** (328 characters): Organizations has a People tab with a panel for each person, a primary contact star and actions such as Email, SMS, WhatsApp, Call, Make primary and Transfer. An All people view lists everyone, and a Company only | Everyone switch widens a company's emails, schedule and documents. The old Contacts addresses open Organizations.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#595, merged 2026-11-25T10:26:31Z: "S18: Contacts merged into Organizations (backend): primary and role, company-wide activity, merge that moves every linked record"
  - g2gv0#390, merged 2026-11-25T10:25:59Z: "S18: People on the company page; All people view; Contacts folded into Organizations (front end)"
- **Quote** (g2gv0#390):
  > Company page: a People tab after Details: list of people (primary star, consent dot, search, All / Primary / Mine / Do not call), the person panel (Overview, Deals, Schedule, Notes, Files, Emails, History, Custom), actions Email, SMS, WhatsApp, Call, Edit, Make primary, Transfer, Delete; a read-only "Also found in GTM" strip; a Company only | Everyone switch with a Who chip on the company's Emails, Schedule, Documents, Comments, History and Quotes tabs; the primary contact in the header.
- **Also** (g2gv0#390):
  > Old addresses: /module/crm/{marketing,support}/contacts and /contacts/{id} redirect into Organizations;
- **Files** that show the change:
  - g2gv0#390 (93 files in the PR): `components/domain/crm/people-table.tsx`, `components/domain/crm/organization-detail-page.tsx`
  - hp_erp#595 (37 files in the PR): `app/Domain/Crm/Contacts/CompanyPeople.php`, `app/Domain/Crm/Contacts/ContactPrimary.php`
- **The PR's own checking**: g2gv0#390 says: real browser on dev for People, the All people scope and the old Contacts redirect; the Add and Edit dialog, the Deals and Emails tabs and the 390 px layout were not verified in a browser.

### 20. Convert Lead lets you decide what to create, reuse and move

- **Line**: kind `improved`, module link `/module/crm`, refs `hp_erp#599 hp_erp#610 g2gv0#391 g2gv0#404`
- **Title** (59 characters): Convert Lead lets you decide what to create, reuse and move
- **Detail** (322 characters): One dialog covers the person, the opportunity (name, amount with currency, close date and stage), who it is assigned to, and where related records move. By default the organisation is made when the opportunity is won; a switch attaches an existing organisation or makes one now. The result says what was created and moved.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#599, merged 2026-11-25T12:14:36Z: "S19: Convert Lead lets the user decide (organization, person with primary/role, opportunity details, transfer of related records) - backend"
  - hp_erp#610, merged 2026-11-27T08:40:29Z: "Outreach tab of Market Signals (backend): drafts only, convert to lead, Organization made on Closed Won"
  - g2gv0#391, merged 2026-11-25T12:13:23Z: "S19: Convert Lead pop-up lets the user decide what to create, reuse and move - front end"
  - g2gv0#404, merged 2026-11-27T08:40:10Z: "Outreach tab of Market Signals: Outreach and SMS Notifier merged, Organizations layout, drafts only (front end)"
- **Quote** (g2gv0#391):
  > the Convert Lead pop-up is rebuilt so the user decides, in one dialog: Organization (editable name and industry, or "use an existing organization instead" with a searchable picker), Person (create or attach to an existing one; "Primary contact of this company" and a Role), Opportunity (name, amount with currency, expected close date, stage), Assigned To, and Transfer related records to Organization | Person | Opportunity | do not move them (only the targets that will exist are offered; Person is the default). The result message says what was created and moved.
- **Also** (g2gv0#404):
  > Convert Lead and Convert to opportunity (signal) start with a person and an opportunity and no organization; a note says the Organization is created when the opportunity is won. An opportunity alone is a valid choice; a switch still attaches an existing organization or makes one now.
- **Files** that show the change:
  - g2gv0#391 (22 files in the PR): `components/domain/crm/convert-lead-dialog.tsx`, `lib/leads/convert-model.ts`
  - g2gv0#404 (156 files in the PR): `components/domain/signals/convert-signal-dialog.tsx`
  - hp_erp#599 (8 files in the PR): `app/Domain/Crm/Leads/LeadConverter.php`, `app/Domain/Crm/Leads/LeadRelatedTransfer.php`
  - hp_erp#610 (32 files in the PR): `app/Domain/Crm/Sales/OpportunityWon.php`
- **The PR's own checking**: g2gv0#391 says: 40 new tests and a screenshot of the dialog on a dev lead; a conversion was not exercised through the browser.

### 21. One Workflows page for Sales & Marketing: Automations, Approvals and Runs

- **Line**: kind `improved`, module link `/module/crm`, refs `hp_erp#606 g2gv0#400`
- **Title** (73 characters): One Workflows page for Sales & Marketing: Automations, Approvals and Runs
- **Detail** (313 characters): Each automation reads as one plain sentence with an On/Off switch and its last outcome, and 24 ready-made automations can be installed as drafts. Try it shows what an automation would do for a real record without changing anything, and Runs has a Waiting for you inbox. The old Automation Rules screen is retired.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#606, merged 2026-11-26T12:24:36Z: "Remove Purchase Orders and Vendors; one Workflows page backend (recipes, health, plain sentences) and retire Automation Rules"
  - g2gv0#400, merged 2026-11-26T12:27:00Z: "Remove Purchase Orders and Vendors screens; Sales & Marketing Platform Services bar; one Workflows page (Automations, Approvals, Runs)"
- **Quote** (g2gv0#400):
  > Automations (the real GTM engine): each automation reads as one plain sentence with a single On/Off switch, a status word, a "Needs approval" badge and its last outcome; the empty state and "New automation" offer the 24 ready-made automations as drafts; a drawer builds one as When / and these details match / then do these steps; Try it shows what it would do for a real record and changes nothing;
- **Also** (g2gv0#400):
  > Runs: a timeline with a "Waiting for you" inbox, Approve and Reject, Retry and Cancel.
- **Also** (g2gv0#400):
  > Retired: the Automation Rules screen (it saved rows nothing executed) and the old GTM Workflows screen.
- **Files** that show the change:
  - g2gv0#400 (148 files in the PR): `app/platform-services/workflow/_components/WorkflowTabs.tsx`, `app/platform-services/workflow/_components/automations/automations-tab.tsx`
  - hp_erp#606 (84 files in the PR): `app/Domain/Gtm/Workflows/WorkflowSentence.php`, `app/Domain/Gtm/Workflows/WorkflowHealth.php`, `app/Domain/Crm/Automation/WorkflowRecipes.php`
- **The PR's own checking**: hp_erp#606 says: 62 new tests; the draft-only install was proved by mutation. The PR mixes this with the Purchase Orders and Vendors removal (see the removed line).

### 22. Task Approvals: filters, and approve without the page reloading

- **Line**: kind `improved`, module link `/module/task-management`, refs `hp_erp#635 g2gv0#438`
- **Title** (63 characters): Task Approvals: filters, and approve without the page reloading
- **Detail** (283 characters): Employee and Department filters, search and the sub-tab stay in the address. Approve updates the row where it stands, so scroll and focus are kept, and several tasks can be approved together after a confirmation. Three sub-tabs show counts: Awaiting approval, Approved and Sent back.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#635, merged 2026-12-09T06:15:29Z: "Task Approvals tab: employee and department filters, approve answers with the row, small bulk approve (back end)"
  - g2gv0#438, merged 2026-12-09T06:14:51Z: "Task Approvals tab: employee and department filters, a ledger redesign, and Approve without a reload (front end)"
- **Quote** (g2gv0#438):
  > No more full refresh. The old screen answered Approve by re-running the whole fetch behind a spinner, so every card unmounted and scroll, focus and the page were lost. Now the answer carries the row; it is patched where it stands,
- **Also** (g2gv0#438):
  > Filters kept. Employee, Department, Search, sub-tab and page are in the URL (a_* keys) and survive an approval and a reload.
- **Also** (g2gv0#438):
  > Small bulk approve (approve only, confirm first, failures stay ticked with their reasons)
- **Files** that show the change:
  - g2gv0#438 (13 files in the PR): `components/domain/task/approvals/approvals-view.tsx`, `components/domain/task/approvals/approval-filters.tsx`, `components/domain/task/approvals/approvals-bulk-bar.tsx`
  - hp_erp#635 (9 files in the PR): `app/Http/Controllers/Api/TaskManagement/WorkspaceController.php`
- **The PR's own checking**: g2gv0#438 says: 39 of 39 behaviour checks and 26 of 26 read-only checks in a real browser (1440 and 390 px, light and dark), and axe found no serious or critical findings.

### 23. Roles and permissions: saving no longer deletes rights the screen did not show

- **Line**: kind `fixed`, module link `/platform-services`, refs `hp_erp#647 g2gv0#447`
- **Title** (78 characters): Roles and permissions: saving no longer deletes rights the screen did not show
- **Detail** (374 characters): Every save used to delete rights on screens the page never drew, including Market Signals, Ingestion Engine, Product Portfolio and Sales Kit, four levels deep. A save now changes only the rows it shows, and every screen at any depth can be granted. The page also has a read-only mode, asks before discarding unsaved changes, and tells you when someone else changed the role.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#647, merged 2026-12-14T11:04:49Z: "Roles and Permissions: close account/role holes, keep rights a save cannot see, record every change (back end)"
  - g2gv0#447, merged 2026-12-14T11:05:08Z: "Role & Permissions screen: read-only mode, unsaved/stale-edit safety, role edit/delete, any menu depth (front end)"
- **Quote** (hp_erp#647):
  > Every save deleted rights the screen never showed: 388 rows on 41 roles on hidden menus, 58 rows that have no place in the tree (parent hidden), and four screens one level deeper than the matrix drew (Market Signals, Ingestion Engine, Product Portfolio, Sales Kit). One role read "170", "157 of 157" and "176" screens on three screens.
- **Also** (g2gv0#447):
  > Any menu depth. CRM > GTM > Market Signals > {Market Signals, Ingestion Engine, Product Portfolio, Sales Kit} is four levels deep; the old model drew three, so it never showed or sent those rows and every Save deleted a role's rights on them, and they could not be granted.
- **Also** (g2gv0#447):
  > Read-only mode. Somebody who may only read gets no Save, Add, Edit or Delete, every checkbox and Select All disabled, and one line saying why
- **Also** (g2gv0#447):
  > Two people editing one role: the revision read with the role is sent with the save; a 409 shows "Someone else changed this role ... Reload this role".
- **Files** that show the change:
  - g2gv0#447 (16 files in the PR): `components/domain/organization/role-permissions-view.tsx`, `components/domain/organization/role-permissions-matrix.tsx`, `lib/role-permissions.ts`
  - hp_erp#647 (76 files in the PR): `app/Services/Rbac/RoleRightsService.php`
- **The PR's own checking**: g2gv0#447 says: 173 tests pass and 33 deliberate breakages were caught. hp_erp#647 says each defect was shown with a failing test first.

### 24. Six hidden roles now show in Roles and permissions for two organisations

- **Line**: kind `fixed`, module link `/platform-services`, refs `hp_erp#677`
- **Title** (72 characters): Six hidden roles now show in Roles and permissions for two organisations
- **Detail** (220 characters): Reporting Manager, Department Head, HR Executive, Executive, Auditor and Recruiter existed and carried rights, but the list showed only Admin, Employee and HR. They now appear, and an administrator can edit their rights.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#677, merged 2026-12-23T05:58:21Z: "Role & Permissions: the six extra roles of organisations 6 and 7 become visible (already applied on dev and live)"
- **Quote** (hp_erp#677):
  > Organisations 6 and 7 already hold all nine standard roles, but their six extra roles (Reporting Manager, Department Head, HR Executive, Executive, Auditor, Recruiter) were created with status NULL. The Role & Permissions sidebar lists only status = 1, so an administrator of 6 or 7 saw just Admin, Employee, HR
- **Also** (hp_erp#677):
  > In organisations 6 and 7 the six roles now appear in Role & Permissions, and an administrator can edit their rights there. Until now nobody could.
- **Files** that show the change:
  - hp_erp#677 (20 files in the PR): `database/migrations/2027_01_24_100000_activate_standard_roles_of_tenants_6_and_7.php`
- **The PR's own checking**: hp_erp#677 says: already applied on dev and on live (db3); the verify script passes on both; the undo was rehearsed on dev. The ten other organisations that are short of roles were deliberately not repaired.

### 25. Monthly Payroll no longer reloads itself over and over

- **Line**: kind `fixed`, module link `/module/hrit-solutions`, refs `g2gv0#472`
- **Title** (54 characters): Monthly Payroll no longer reloads itself over and over
- **Detail** (187 characters): The register kept reloading, so the table flickered between the loading skeleton and the rows and could not be used. It now loads once and refreshes only after you lock or reopen a month.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - g2gv0#472, merged 2026-12-23T07:24:13Z: "Monthly Payroll: stop the page refreshing itself forever (+ Talent 23 Dec commit already on milan1)"
- **Quote** (g2gv0#472):
  > the Monthly Payroll register reloaded continuously, so the table flickered between the skeleton and the rows and could not be used.
- **Also** (g2gv0#472):
  > The register refreshes from the new onToggled, which fires only after a real Lock or Reopen click, never on load.
- **Files** that show the change:
  - g2gv0#472 (28 files in the PR): `components/domain/hrms/hrit/payroll-management/monthly-payroll/components/month-lock-card.tsx`, `components/domain/hrms/hrit/payroll-management/monthly-payroll/page.tsx`
- **The PR's own checking**: g2gv0#472 says: shown in jsdom with the old and the patched card; not run in a browser against the real back end ("Please open Monthly Payroll once after deploy").

### 26. The Remarks box in the task status menu takes typing again

- **Line**: kind `fixed`, module link `/module/task-management`, refs `g2gv0#392`
- **Title** (58 characters): The Remarks box in the task status menu takes typing again
- **Detail** (189 characters): In the task panel's status menu you could click the Remarks box but not type in it, and a space closed the menu. Asking for more time is now also in the status menu and beside the due date.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - g2gv0#392, merged 2026-11-25T12:27:45Z: "fix(task): status menu Remarks box takes typing; ask for more time is in the status menu and beside the due date"
- **Quote** (g2gv0#392):
  > The Remarks box in the task panel's status menu could not be typed in. Click it: no cursor. Type: nothing, and a space closed the menu.
- **Also** (g2gv0#392):
  > the header has an Ask for more time button beside the due date
- **Files** that show the change:
  - g2gv0#392 (5 files in the PR): `components/domain/task/task-detail/status-control.tsx`, `components/domain/task/task-detail/extension-request-form.tsx`
- **The PR's own checking**: g2gv0#392 says: reproduced and fixed in a real browser (Chromium 1366x768): the same script on the unmodified code failed at the typing step.

### 27. An account with no organisation cannot sign in

- **Line**: kind `improved`, module link `null`, refs `hp_erp#579 hp_erp#580`
- **Title** (46 characters): An account with no organisation cannot sign in
- **Detail** (108 characters): A person whose account has no organisation is refused at sign-in with a message to contact an administrator.
- **Action for administrators**: Check that every active account has an organisation; an account without one is refused until you assign one.
- **Pull requests** (merge time from gh):
  - hp_erp#579, merged 2026-11-23T07:30:22Z: "fix(auth): an account with no organisation is refused with 400, never given the first organisation (stacked on #578)"
  - hp_erp#580, merged 2026-11-23T07:37:15Z: "fix(auth, products): an account with no organisation is refused with 400; a Product with Sub-products is not deleted"
- **Quote** (hp_erp#579):
  > An account that has no organisation (null, 0, blank, an id that is not an organisation, or a deleted organisation) is refused with HTTP 400
- **Also** (hp_erp#579):
  > You do not have any organization assigned. Please contact your administrator.
- **Also** (hp_erp#580):
  > Measure on live before deploying: every active account with no organisation, or whose organisation id matches no school_setup row, will get 400 until one is assigned.
- **Files** that show the change:
  - hp_erp#579 (11 files in the PR): `app/Support/UserOrganization.php`, `app/Http/Middleware/RequireApiToken.php`
  - hp_erp#580 (15 files in the PR): `app/Http/Controllers/Api/Concerns/ResolvesApiIdentity.php`, `app/Http/Controllers/auth/authController.php`
- **The PR's own checking**: hp_erp#580 says: dev has 0 accounts without an organisation; live was to be measured before deploying (not measured in these PRs).
- **Lead note (23 Dec 2026)**: the first draft of this line also described the weaknesses these PRs closed (a sign-in key that was never issued was accepted; a password in the web address). The lead withheld that part: it tells every reader what used to be possible, and nobody has confirmed the live server already has the fix. The owner can add a Security line later.

### 28. Creating or editing a course needs Add or Edit on Course Builder

- **Line**: kind `improved`, module link `/module/lms`, refs `hp_erp#636`
- **Title** (64 characters): Creating or editing a course needs Add or Edit on Course Builder
- **Detail** (124 characters): Viewing courses is unchanged. Creating or editing a course now needs the Add or Edit right on Course Builder, not only View.
- **Action for administrators**: Give Add and Edit on Course Builder in Roles and permissions to the roles that create or edit courses.
- **Pull requests** (merge time from gh):
  - hp_erp#636, merged 2026-12-09T10:40:08Z: "LMS: security fixes, one completion door, course versions + publish gate, Team Learning (back end)"
- **Quote** (hp_erp#636):
  > Course create/update need the ADD / EDIT right on Course Builder (not VIEW).
- **Files** that show the change:
  - hp_erp#636 (173 files in the PR): `app/Http/Controllers/Api/LmsCourseController.php`
- **The PR's own checking**: hp_erp#636 says every guard was broken on purpose, its test went red, and the guard was restored.
- **Lead note (23 Dec 2026)**: the first draft of this line also listed the account, role and audit-data weaknesses closed by hp_erp#647 and hp_erp#650. The lead withheld that part for the same reason as line 27. Only the behaviour change an administrator must act on is kept.

### 29. Prospecting, Forecast, Purchase Orders, Vendors, Price Book and Partner Network removed

- **Line**: kind `removed`, module link `/module/crm`, refs `hp_erp#593 hp_erp#603 hp_erp#606 hp_erp#607 g2gv0#387 g2gv0#396 g2gv0#400 g2gv0#401`
- **Title** (87 characters): Prospecting, Forecast, Purchase Orders, Vendors, Price Book and Partner Network removed
- **Detail** (357 characters): Market Signals does the prospecting work, so Prospecting and Forecast are gone from GTM, and signal cards keep Convert to lead and Convert to opportunity. The Purchase Orders and Vendors screens are removed, the Price Book is removed because price, currency and tax now live in the Product Portfolio, and the Partner Network tab is gone from Market Signals.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#593, merged 2026-11-25T08:39:49Z: "S16 pricing: currency, tax by currency, Product total from Sub-product prices; Price Book removed (backend)"
  - hp_erp#603, merged 2026-11-26T08:57:04Z: "Remove Prospecting and Forecast from GTM; Convert to opportunity on a signal (S20 backend)"
  - hp_erp#606, merged 2026-11-26T12:24:36Z: "Remove Purchase Orders and Vendors; one Workflows page backend (recipes, health, plain sentences) and retire Automation Rules"
  - hp_erp#607, merged 2026-11-26T13:31:04Z: "Market Signals: remove the Partner Network (backend, menu command, held table drop)"
  - g2gv0#387, merged 2026-11-25T08:39:14Z: "S16 pricing front end: currency badge, price + tax card, Product total; Price Book removed"
  - g2gv0#396, merged 2026-11-26T08:57:24Z: "Remove the Prospecting and Forecast screens from GTM (front end)"
  - g2gv0#400, merged 2026-11-26T12:27:00Z: "Remove Purchase Orders and Vendors screens; Sales & Marketing Platform Services bar; one Workflows page (Automations, Approvals, Runs)"
  - g2gv0#401, merged 2026-11-26T13:31:22Z: "Market Signals: tab renamed, Web search filter, Partner Network removed (front end)"
- **Quote** (g2gv0#396):
  > Market Signals does the prospecting work, so the GTM Prospecting and Forecast screens are removed.
- **Also** (g2gv0#400):
  > Purchase Orders and Vendors screens removed The vendors and purchase-orders pages, their list, detail, create and line-item components, vendor-options.ts, the two content-map entries, the service and type pieces, and the recycle-bin and picklist entries.
- **Also** (g2gv0#401):
  > Deleted: the Partner Network screen (partners-view), its entry in the portfolio menu, its tab in the Market Signals tab bar,
- **Also** (g2gv0#387):
  > Price Book removed: its screens, content-map entries, services, types, picker rule and the quote Price Book dropdown and line override. /module/crm/sales/price-books (and /{id}) redirect to /signals/portfolio;
- **Files** that show the change:
  - g2gv0#396 (40 files in the PR): `app/gtm/forecast/page.tsx`, `app/gtm/prospecting/page.tsx`
  - g2gv0#400 (148 files in the PR): `app/module/crm/sales/purchase-orders/page.tsx`, `app/module/crm/sales/vendors/page.tsx`
  - g2gv0#401 (76 files in the PR): `components/domain/portfolio/partners-view.tsx`, `app/partners/page.tsx`
  - g2gv0#387 (101 files in the PR): `app/module/crm/sales/price-books/page.tsx`
  - hp_erp#603 (68 files in the PR): `app/Console/Commands/GtmRetireProspectingForecastCommand.php`
  - hp_erp#606 (84 files in the PR): `app/Console/Commands/CrmRetirePurchaseOrdersVendorsCommand.php`
  - hp_erp#607 (44 files in the PR): `app/Console/Commands/SignalsMarketSignalsMenuCommand.php`
  - hp_erp#593 (56 files in the PR): `app/Http/Controllers/Api/Crm/CrmPriceBookController.php`, `app/Console/Commands/CrmRetirePriceBooksMenuCommand.php`
- **The PR's own checking**: g2gv0#396 says: a search of the code for the removed addresses finds nothing; not done: a browser walk of the GTM sidebar. The matching menu rows were removed on dev and db3 by commands (hp_erp#603, #606, #607).

### 30. Guided Setup, Shift Master, Readiness Gates and Knowledge Graph (Enterprise Brain) rows removed

- **Line**: kind `removed`, module link `/module/organizational-management`, refs `hp_erp#673 hp_erp#674 g2gv0#466 g2gv0#469`
- **Title** (95 characters): Guided Setup, Shift Master, Readiness Gates and Knowledge Graph (Enterprise Brain) rows removed
- **Detail** (269 characters): Four rows are gone from the Organization sidebar and from Find a screen. Shift management now runs from HRIT > Attendance Management > Manage Employee Attendance > Shifts, and the Guided Setup and Readiness Gates screens can no longer be opened by typing their address.
- **Action for administrators**: none
- **Pull requests** (merge time from gh):
  - hp_erp#673, merged 2026-12-22T12:52:12Z: "Knowledge Graph - Enterprise Brain menu row removed from the database (dev and db3)"
  - hp_erp#674, merged 2026-12-22T13:12:46Z: "Guided Setup and Readiness Gates: admin routes and controllers removed"
  - g2gv0#466, merged 2026-12-22T11:34:36Z: "Organisation sidebar: remove Guided Setup, Shift Master, Readiness Gates and Knowledge Graph - Enterprise Brain"
  - g2gv0#469, merged 2026-12-23T04:39:48Z: "Guided Setup and Readiness Gates: the two screens removed"
- **Quote** (g2gv0#466):
  > Takes four rows out of the Organisation sidebar, as asked by the owner on 22 Dec 2026: - Guided Setup - Shift Master - Readiness Gates - Knowledge Graph — Enterprise Brain
- **Also** (g2gv0#466):
  > Shift management now runs only from HRIT > Attendance Management > Manage Employee Attendance > Shifts (merged in #464 / hp_erp #666
- **Also** (g2gv0#469):
  > Until now they could still be opened by typing the address.
- **Files** that show the change:
  - g2gv0#466 (24 files in the PR): `lib/sidebar-hidden-screens.ts`, `hooks/use-sidebar-navigation.ts`
  - g2gv0#469 (10 files in the PR): `app/organization/setup/page.tsx`, `app/organization/readiness/page.tsx`
  - hp_erp#674 (9 files in the PR): `routes/api.php`
  - hp_erp#673 (10 files in the PR): `database/migrations/2027_01_23_110100_retire_enterprise_brain_menu_row.php`
- **The PR's own checking**: g2gv0#466 says: 155 related tests pass; g2gv0#469 says: 2,004 of 2,005 pass (the one failing file fails on the base branch too).

## Where every one of the 197 pull requests went

| Category | Count | Meaning |
|---|---|---|
| used | 71 | cited by at least one line (34 in hp_erp, 37 in g2gv0) |
| B | 9 | documents or evidence only (no change a person can see) |
| C | 37 | developer-only: tests, refactors, data fixtures, internal engines (Knowledge Graph, AI orchestration), data cleanup commands, configuration |
| D | 37 | no usable PR text: empty body and a bare or cut-off title, so no line can be worded without guessing |
| E | 10 | superseded or reversed by a later PR, or its net effect is not clear from the PR text |
| F | 26 | visible to people, supportable from the PR text, but left out to stay within the 30 lines (candidate for 1.0.1 notes) |
| G | 6 | sales presentation material (decks, film), not a product screen |
| H | 1 | depends on a switch or command whose state on live is not confirmed by the PR text |
| total | 197 | 100 + 97 |

### hp_erp

| PR | Merged (gh) | Title | Where it went |
|---|---|---|---|
| #578 | 2026-11-23T07:30:01Z | feat(products, auth): one Product Portfolio backend, read API and pair review; fix:... | lines 18, 27 |
| #579 | 2026-11-23T07:30:22Z | fix(auth): an account with no organisation is refused with 400, never given the fir... | line 27 |
| #580 | 2026-11-23T07:37:15Z | fix(auth, products): an account with no organisation is refused with 400; a Product... | line 27 |
| #581 | 2026-11-23T11:05:39Z | Product Portfolio backend: one door for a Product, archive by section, readers that... | line 18 |
| #582 | 2026-11-23T11:59:58Z | Docs: evidence of the Product Portfolio design pass (23 Nov) | B: docs only: evidence of a design pass or sidebar change |
| #583 | 2026-11-23T12:39:16Z | Docs: evidence of the Market Signals tab change (23 Nov) | B: docs only: evidence of a design pass or sidebar change |
| #584 | 2026-11-24T05:07:20Z | Docs: evidence of the sidebar change (24 Nov) | B: docs only: evidence of a design pass or sidebar change |
| #585 | 2026-11-24T10:34:31Z | Milan 2 | D: empty body; title is a person name or cut off |
| #586 | 2026-11-24T11:08:32Z | Harshit | D: empty body; title is a person name or cut off |
| #587 | 2026-11-24T12:14:02Z | feat: add g2g partner acquisition signals data fixture | C: signals data fixture or import of records |
| #588 | 2026-11-24T12:20:23Z | feat(migration): add import functionality for G2G partner acquisition… | C: signals data fixture or import of records |
| #589 | 2026-11-24T12:57:22Z | feat(data): add new records for VIBGYOR, DPS Diamond City, and Cambri… | C: signals data fixture or import of records |
| #590 | 2026-11-24T13:19:56Z | refactor(OpportunityResearcher): update notes on source interpretatio… | C: signals engine internals (contact research, search queries, extractor, migration columns, job heartbeat); no body or developer-only text |
| #591 | 2026-11-24T16:59:50Z | Products: batch the removal preview (74 s -> one pass), runbook deploy order for th... | F: Product delete preview made fast (74 s to one pass); a fix people could meet |
| #592 | 2026-11-25T05:03:25Z | docs(db): db3 change log and evidence for the 25 Nov migrations (extension requests... | B: docs only: db3 change log |
| #593 | 2026-11-25T08:39:49Z | S16 pricing: currency, tax by currency, Product total from Sub-product prices; Pric... | lines 11, 29 |
| #594 | 2026-11-25T09:29:08Z | Harshit | D: empty body; title is a person name or cut off |
| #595 | 2026-11-25T10:26:31Z | S18: Contacts merged into Organizations (backend): primary and role, company-wide a... | line 19 |
| #596 | 2026-11-25T10:55:37Z | feat(crm): crm:group-sidebar groups the CRM sidebar into GTM, Marketi… | F: Sales & Marketing sidebar grouped into GTM, Marketing and Sales |
| #597 | 2026-11-25T11:04:10Z | fix(crm): merged or removed screens are not part of any sidebar group (correction o... | F: Sales & Marketing sidebar grouped into GTM, Marketing and Sales |
| #598 | 2026-11-25T11:48:41Z | fix(job): improve heartbeat logic to handle MySQL/MariaDB row update … | C: signals engine internals (contact research, search queries, extractor, migration columns, job heartbeat); no body or developer-only text |
| #600 | 2026-11-25T12:13:35Z | feat(signals): expand YouTube search queries for better content coverage | C: signals engine internals (contact research, search queries, extractor, migration columns, job heartbeat); no body or developer-only text |
| #599 | 2026-11-25T12:14:36Z | S19: Convert Lead lets the user decide (organization, person with primary/role, opp... | line 20 |
| #601 | 2026-11-25T12:51:42Z | feat(contact): add SignalContact class for managing signal-related co… | C: signals engine internals (contact research, search queries, extractor, migration columns, job heartbeat); no body or developer-only text |
| #602 | 2026-11-25T13:13:04Z | feat(signals): enhance SignalContact to extract contact details from … | C: signals engine internals (contact research, search queries, extractor, migration columns, job heartbeat); no body or developer-only text |
| #603 | 2026-11-26T08:57:04Z | Remove Prospecting and Forecast from GTM; Convert to opportunity on a signal (S20 b... | line 29 |
| #604 | 2026-11-26T09:02:48Z | Harshit | D: empty body; title is a person name or cut off |
| #605 | 2026-11-26T09:58:05Z | Enhance contact research functionality by refining decision-maker rol… | C: signals engine internals (contact research, search queries, extractor, migration columns, job heartbeat); no body or developer-only text |
| #606 | 2026-11-26T12:24:36Z | Remove Purchase Orders and Vendors; one Workflows page backend (recipes, health, pl... | lines 21, 29 |
| #607 | 2026-11-26T13:31:04Z | Market Signals: remove the Partner Network (backend, menu command, held table drop) | line 29 |
| #608 | 2026-11-26T14:18:24Z | Master Fields into Field settings, Agent Run History into the Run Log (backend, men... | F: Master Fields into Field settings, Agent Run History into the Run Log (back end of g2gv0#402) |
| #609 | 2026-11-27T07:41:02Z | Harshit | D: empty body; title is a person name or cut off |
| #610 | 2026-11-27T08:40:29Z | Outreach tab of Market Signals (backend): drafts only, convert to lead, Organizatio... | lines 10, 20 |
| #611 | 2026-11-27T11:05:40Z | Milan 2 | D: empty body; title is a person name or cut off |
| #612 | 2026-11-27T12:20:51Z | Sales Kit: public share link, Document Library folders, Organizations after the dea... | F: Sales Kit public share link and Document Library folders (back end of g2gv0#406) |
| #613 | 2026-11-27T13:21:20Z | Milan 2 | D: empty body; title is a person name or cut off |
| #614 | 2026-11-27T13:27:49Z | feat: implement contact handling for AI-delivered signals, including … | C: signals engine internals (contact research, search queries, extractor, migration columns, job heartbeat); no body or developer-only text |
| #615 | 2026-11-27T13:44:35Z | feat: enhance ICP type handling in signals with explicit model suppor… | C: signals engine internals (contact research, search queries, extractor, migration columns, job heartbeat); no body or developer-only text |
| #616 | 2026-11-30T05:44:26Z | feat: add agentic CRM progress log | B: docs only: progress log |
| #617 | 2026-11-30T06:33:58Z | Add tests for ingestion reliability and contact roles verification | C: tests only (ingestion reliability, contact roles) |
| #618 | 2026-11-30T08:56:38Z | feat: implement configuration for related news searches and adjust au… | C: signals engine internals (contact research, search queries, extractor, migration columns, job heartbeat); no body or developer-only text |
| #619 | 2026-11-30T10:57:11Z | feat(group): parent institute with branches; a group admin enters a branch with no... | line 9 |
| #620 | 2026-12-01T09:20:00Z | feat: add OutreachDirectory domain logic and API controller for GTM o… | D: title cut off, no body (Outreach directory logic) |
| #621 | 2026-12-02T06:26:04Z | feat(migration): add source identity and context audit columns to com… | C: signals engine internals (contact research, search queries, extractor, migration columns, job heartbeat); no body or developer-only text |
| #622 | 2026-12-02T07:47:29Z | Region (zone) > State > City across signals, outreach, ingestion and the CRM pipeli... | F: Region > State > City across signals and the CRM (back end of g2gv0#423) |
| #623 | 2026-12-02T12:46:32Z | feat(org): Centers inside an institute - departments, employees, transfer, structur... | line 8 |
| #624 | 2026-12-03T04:39:54Z | feat: enhance DocumentExtractor to support additional file formats an… | C: signals engine internals (contact research, search queries, extractor, migration columns, job heartbeat); no body or developer-only text |
| #625 | 2026-12-03T05:47:40Z | feat: enhance filtering logic in OpportunityController and add end-to… | C: signals engine internals (contact research, search queries, extractor, migration columns, job heartbeat); no body or developer-only text |
| #626 | 2026-12-03T12:00:31Z | Add graph-safe organization employee endpoint | C: endpoint feeding the organisation graph; no text a person sees |
| #627 | 2026-12-05T14:08:05Z | Harshit | D: empty body; title is a person name or cut off |
| #629 | 2026-12-07T09:03:25Z | Sonika hp | D: empty body; title is a person name or cut off |
| #628 | 2026-12-08T04:32:42Z | Capability Intelligence: back end (matrix locks, truthful engine and approval gate... | F: Capability Intelligence back end (credentials, plans, employee card); the dashboard line cites the later redesign instead |
| #630 | 2026-12-08T04:55:11Z | Capability Intelligence: the plan, decisions, findings, test log and … | B: docs only: Capability Intelligence plan and reports |
| #631 | 2026-12-08T07:27:42Z | Capability dashboard: a real calendar feed (back end) - merge FIRST | line 15 |
| #633 | 2026-12-08T11:48:04Z | Master KG, Context Graph & RAG Audit and Implementation | D: empty body; title is a person name or cut off |
| #632 | 2026-12-08T12:59:48Z | Capability dashboard figures + Task Management: linked tasks and ongoing responsibi... | line 15 |
| #634 | 2026-12-09T04:47:53Z | Task Management: 3-day grace for CRM tasks with no real due date (merge this, then... | H: linked CRM tasks run only when TASK_LINKS_ENABLED is on; the PR does not say it is on |
| #635 | 2026-12-09T06:15:29Z | Task Approvals tab: employee and department filters, approve answers with the row,... | line 22 |
| #636 | 2026-12-09T10:40:08Z | LMS: security fixes, one completion door, course versions + publish gate, Team Lear... | lines 17, 28 |
| #637 | 2026-12-09T11:46:37Z | LMS audit docs: what ran on db3 (sidebar, team grant, admin-rights cleanup) | B: docs only: what ran on db3 for the LMS audit |
| #638 | 2026-12-10T11:16:35Z | Capability: a safe cleanup for empty per-role framework copies, a status fix, and t... | C: data cleanup command for empty framework copies; effect only after an operator runs it |
| #639 | 2026-12-11T09:10:31Z | Capability Intelligence: automatic evidence loop and security hardening | E: text too thin to word safely (R1 to R5 rules are not described in the PR) |
| #640 | 2026-12-11T09:35:00Z | Reconcile automatic capability assignment plan links | F: My Capability and My Learning disagreeing about a completed course, fixed |
| #641 | 2026-12-11T10:40:42Z | Capability loop: report quiz rating exceptions accurately | E: text too thin to word safely (rating exception count, evidence record) |
| #642 | 2026-12-11T13:16:53Z | Record automatic assessment evidence in the capability loop | E: text too thin to word safely (rating exception count, evidence record) |
| #643 | 2026-12-14T06:48:33Z | Record the platform launcher layout change in the agentic CRM log (docs only) | B: docs only: launcher layout evidence |
| #644 | 2026-12-14T09:22:24Z | Capability: assessments written by hand, score matches the engine, GET /login off b... | lines 12, 27 |
| #645 | 2026-12-14T10:33:38Z | Group: a branch whose delegate user was deleted is rebuilt, not refused (Future Var... | F: a group administrator could not enter one branch; fixed for one reported case |
| #646 | 2026-12-14T10:45:37Z | Capability: one module - every capability screen under Capability Intelligence, in... | line 16 |
| #647 | 2026-12-14T11:04:49Z | Roles and Permissions: close account/role holes, keep rights a save cannot see, rec... | lines 23, 28 |
| #648 | 2026-12-15T05:19:34Z | Roles and Permissions: menu rights in shadow mode (D1), screen-access answer for th... | line 14 |
| #649 | 2026-12-15T07:28:33Z | Platform Services > Communication (menu 2): one ledger, one door, honest states, a... | line 2 |
| #650 | 2026-12-15T07:46:16Z | Audit Log: one unified, readable audit system (store, /api/audit, coverage floor, w... | lines 3, 28 |
| #651 | 2026-12-15T08:11:59Z | Audit Log follow-up: reports and tests are reads (floor fix) + the db3 log (seals,... | C: audit floor fix and db3 log; internal |
| #652 | 2026-12-15T08:45:29Z | Capability: four folders under Capability Intelligence, and the Recruitment view fo... | line 16 |
| #653 | 2026-12-15T10:07:00Z | Shared context graph contextual intelligence layer | C: Knowledge Graph, shared context, RAG and AI orchestration internals |
| #654 | 2026-12-16T05:39:48Z | Shared Graph RAG implementation | C: Knowledge Graph, shared context, RAG and AI orchestration internals |
| #655 | 2026-12-16T06:02:09Z | Workflows and Schedules, Stage B: approvals inbox with the older engines, the Talen... | line 6 |
| #656 | 2026-12-16T06:44:10Z | Workflows and Schedules, Stage B: put the onboarding lock lease back to 60 seconds... | C: one-line lock fix and documents of the workflows effort; internal |
| #657 | 2026-12-16T08:55:13Z | Process Builder: complete backend, migration, evidence and Gujarati docs | line 4 |
| #658 | 2026-12-16T11:03:22Z | Complete Support Projects backend and interactive Gantt API | line 7 |
| #659 | 2026-12-17T10:46:34Z | Platform Services: custom field settings integration | F: custom fields for Leave Types and integration credentials; PR says not verified in a browser |
| #661 | 2026-12-18T04:23:44Z | Sonika hp | D: empty body; title is a person name or cut off |
| #662 | 2026-12-18T06:14:29Z | Automated Knowledge Graph Enrichment Engine | C: Knowledge Graph, shared context, RAG and AI orchestration internals |
| #663 | 2026-12-21T10:15:04Z | Shared context graph and graph RAG implementation | C: Knowledge Graph, shared context, RAG and AI orchestration internals |
| #664 | 2026-12-22T05:35:14Z | Self-evolving KG entity extraction | C: Knowledge Graph, shared context, RAG and AI orchestration internals |
| #665 | 2026-12-22T09:09:04Z | feat(ai): G2G on the shared engine - orchestration, content engine, d… | C: Knowledge Graph, shared context, RAG and AI orchestration internals |
| #660 | 2026-12-22T09:28:38Z | Adopt org_locations custom fields in Center Master | line 1 |
| #666 | 2026-12-22T10:36:35Z | Shift / Attendance / Schedule: one system under HRIT (back end) | line 13 |
| #668 | 2026-12-22T10:43:02Z | Remove the Backend (PHPUnit) GitHub Actions workflow | line 7 |
| #667 | 2026-12-22T10:43:25Z | refactor(ai): G2G agents move into G2gAgentProvider and G2gAgentRunne… | C: Knowledge Graph, shared context, RAG and AI orchestration internals |
| #669 | 2026-12-22T10:56:06Z | feat(ai): G2G content agent declares its own KASBA knowledge_sources | C: Knowledge Graph, shared context, RAG and AI orchestration internals |
| #671 | 2026-12-22T11:56:34Z | Darshna hp dev | D: empty body; title is a person name or cut off |
| #670 | 2026-12-22T12:05:52Z | Organization ↔ project connection (back end) + Project Management merge records | F: link a project to an organisation (back end of g2gv0#467) |
| #672 | 2026-12-22T12:33:58Z | Platform Services > Master Setup: five more areas (back end), no migration | line 5 |
| #673 | 2026-12-22T12:52:12Z | Knowledge Graph - Enterprise Brain menu row removed from the database (dev and db3) | line 30 |
| #674 | 2026-12-22T13:12:46Z | Guided Setup and Readiness Gates: admin routes and controllers removed | line 30 |
| #675 | 2026-12-23T04:44:57Z | Self-Evolving KG - Relationship Discovery and Recommendation Engine a… | D: empty body; title is a person name or cut off |
| #676 | 2026-12-23T05:24:24Z | Darshna hp dev | D: empty body; title is a person name or cut off |
| #677 | 2026-12-23T05:58:21Z | Role & Permissions: the six extra roles of organisations 6 and 7 become visible (al... | line 24 |

### g2gv0

| PR | Merged (gh) | Title | Where it went |
|---|---|---|---|
| #376 | 2026-11-23T07:25:45Z | feat(signals, portfolio): Signal Review inside Company Opportunities, and the Produ... | line 18 |
| #377 | 2026-11-23T07:39:24Z | fix(portfolio): the delete-product dialog matches the new refusal to delete a Produ... | F: delete-product dialog wording after the refusal to delete a Product with Sub-products |
| #378 | 2026-11-23T11:05:13Z | Product Portfolio: one list instead of Products and Services | line 18 |
| #379 | 2026-11-23T11:59:26Z | Product Portfolio: the list reads as sections, every Portfolio and Signals page is... | F: Product Portfolio list as sections, full-width pages, two defects fixed |
| #380 | 2026-11-23T12:38:54Z | Market Signals: the Product Portfolio tab keeps the four tabs; the Product Portfoli... | F: Market Signals keeps its four tabs on the Product Portfolio tab |
| #381 | 2026-11-23T14:52:54Z | Milan1 | D: empty body; title is a person name or a mix of topics |
| #382 | 2026-11-24T05:07:33Z | No Product Portfolio entry in the sidebar: the list is the Market Signals tab | line 18 |
| #383 | 2026-11-24T09:36:54Z | ScholarClone deck: plays in My Learning, no status labels, five explainer clips, 16... | G: client presentation decks and film |
| #385 | 2026-11-24T11:10:11Z | Harshit | D: empty body; title is a person name or a mix of topics |
| #384 | 2026-11-24T15:14:15Z | sales ppt + task managment ui + product portfolio | D: empty body; title is a person name or a mix of topics |
| #386 | 2026-11-24T17:04:07Z | Task Management: list race, detail-panel Escape/menu/focus, extension filter option... | F: Task Management list race, detail panel Escape and menu fixes |
| #387 | 2026-11-25T08:39:14Z | S16 pricing front end: currency badge, price + tax card, Product total; Price Book... | lines 11, 29 |
| #388 | 2026-11-25T09:32:20Z | Harshit | D: empty body; title is a person name or a mix of topics |
| #389 | 2026-11-25T09:49:24Z | feat(client-presentation): Product Atlas, every module and sub-module… | G: client presentation decks and film |
| #390 | 2026-11-25T10:25:59Z | S18: People on the company page; All people view; Contacts folded into Organization... | line 19 |
| #391 | 2026-11-25T12:13:23Z | S19: Convert Lead pop-up lets the user decide what to create, reuse and move - fron... | line 20 |
| #392 | 2026-11-25T12:27:45Z | fix(task): status menu Remarks box takes typing; ask for more time is in the status... | line 26 |
| #393 | 2026-11-25T12:55:02Z | feat(contact): add contact details section and related types for signals | D: title cut off, no usable body (signal contact details, outreach messaging, ingestion formats) |
| #394 | 2026-11-25T13:14:18Z | feat(signals): enhance SignalCard layout to include contact details s… | D: title cut off, no usable body (signal contact details, outreach messaging, ingestion formats) |
| #395 | 2026-11-25T13:56:04Z | S20: Convert to lead and Convert to opportunity on a signal, In Prospecting status,... | E: Convert to lead and opportunity on a signal with a Prospecting step; the Prospecting step was removed by g2gv0#396 (kept parts are in the removed line) |
| #396 | 2026-11-26T08:57:24Z | Remove the Prospecting and Forecast screens from GTM (front end) | line 29 |
| #398 | 2026-11-26T09:14:37Z | Client presentation: public signed share link for the ScholarClone deck (and presen... | G: client presentation decks and film |
| #397 | 2026-11-26T09:17:01Z | Harshit | D: empty body; title is a person name or a mix of topics |
| #399 | 2026-11-26T09:56:31Z | feat(contact): enhance research functionality with detailed search ou… | D: title cut off, no usable body (signal contact details, outreach messaging, ingestion formats) |
| #400 | 2026-11-26T12:27:00Z | Remove Purchase Orders and Vendors screens; Sales & Marketing Platform Services bar... | lines 21, 29 |
| #401 | 2026-11-26T13:31:22Z | Market Signals: tab renamed, Web search filter, Partner Network removed (front end) | line 29 |
| #402 | 2026-11-26T14:17:47Z | Master Fields into Field settings, Agent Run History into the Run Log (front end) | F: Master Fields into Field settings, Agent Run History into the Run Log |
| #403 | 2026-11-27T08:19:12Z | Harshit | D: empty body; title is a person name or a mix of topics |
| #404 | 2026-11-27T08:40:10Z | Outreach tab of Market Signals: Outreach and SMS Notifier merged, Organizations lay... | lines 10, 20 |
| #405 | 2026-11-27T11:05:04Z | Milan1 | D: empty body; title is a person name or a mix of topics |
| #406 | 2026-11-27T12:20:31Z | Sales Kit: share link dialog and public share page; Document Library shows files in... | F: Sales Kit public share link and shared folders in the Document Library |
| #407 | 2026-11-27T12:42:20Z | Harshit | D: empty body; title is a person name or a mix of topics |
| #408 | 2026-11-27T13:20:45Z | feat(outreach): Product, Sub-product, ICP and Region filters on Compa… | line 10 |
| #409 | 2026-11-27T13:30:39Z | feat: add location and website fields to ContactPerson and update Fou… | D: title cut off, no usable body (signal contact details, outreach messaging, ingestion formats) |
| #410 | 2026-11-27T13:54:02Z | Fix: the product page lists only the active sub-products (22 shown against 6); arch... | line 18 |
| #411 | 2026-11-30T05:44:01Z | feat(client-presentation): G2G (Gaps to Growth) sales web deck with m… | G: client presentation decks and film |
| #412 | 2026-11-30T06:36:04Z | feat: enhance company opportunities screen and signal card functionality | C: component refactor and test bullets (signal card, fit score) |
| #413 | 2026-11-30T07:11:42Z | G2G deck round 3: 59-second film (slide 10) and a deck-wide layout and grid pass | G: client presentation decks and film |
| #414 | 2026-11-30T08:48:44Z | refactor: enhance SignalFitScore and SignalEvidence components to sup… | C: component refactor and test bullets (signal card, fit score) |
| #415 | 2026-11-30T10:57:32Z | feat(group): institute switcher, group banner and Group overview page | line 9 |
| #416 | 2026-11-30T11:02:59Z | Harshit | D: empty body; title is a person name or a mix of topics |
| #417 | 2026-12-01T04:42:10Z | docs: add runbook for G2G sales kit placement and sharing | B: docs only: runbook |
| #418 | 2026-12-01T06:50:31Z | feat: add bulk messaging dialog and outreach components | D: title cut off, no usable body (signal contact details, outreach messaging, ingestion formats) |
| #419 | 2026-12-01T07:07:48Z | feat: add outreach send component and utilities for multi-channel mes… | D: title cut off, no usable body (signal contact details, outreach messaging, ingestion formats) |
| #420 | 2026-12-01T09:21:24Z | feat: add AI-powered CRM message drafting and outreach components | D: title cut off, no usable body (signal contact details, outreach messaging, ingestion formats) |
| #421 | 2026-12-02T06:27:56Z | feat: add location-based outreach filters with country, state, and ci… | D: title cut off, no usable body (signal contact details, outreach messaging, ingestion formats) |
| #422 | 2026-12-02T06:36:36Z | refactor: update outreach filters tests to include place filter and a… | D: title cut off, no usable body (signal contact details, outreach messaging, ingestion formats) |
| #423 | 2026-12-02T07:47:59Z | Region (zone) > State > City filters and pickers across signals, ingestion and the... | F: Region > State > City filters and pickers |
| #424 | 2026-12-02T08:16:28Z | feat(signals): the Region panel of Generate Signals fits on the screen | F: Region panel of Generate Signals fits on the screen |
| #425 | 2026-12-02T12:44:44Z | feat(org): Centers screen and Center-then-Department in the employee forms (front e... | line 8 |
| #426 | 2026-12-03T04:42:36Z | feat: add ingestion file validation and supported formats | D: title cut off, no usable body (signal contact details, outreach messaging, ingestion formats) |
| #427 | 2026-12-03T05:48:21Z | feat: implement region selection state management and update tests fo… | D: title cut off, no usable body (signal contact details, outreach messaging, ingestion formats) |
| #428 | 2026-12-03T11:58:24Z | Redesign organization structure as interactive graph | E: organisation structure graph, then replaced by a readable tree; final screen not described |
| #429 | 2026-12-03T12:13:58Z | style: refine organization structure graph UI | E: organisation structure graph, then replaced by a readable tree; final screen not described |
| #430 | 2026-12-03T12:43:28Z | refactor: replace graph canvas with readable org tree | E: organisation structure graph, then replaced by a readable tree; final screen not described |
| #431 | 2026-12-05T14:10:46Z | Harshit | D: empty body; title is a person name or a mix of topics |
| #433 | 2026-12-07T06:09:29Z | implement knowledge graph | C: Knowledge Graph, context graph and graph RAG screens or clients; no text a person sees |
| #432 | 2026-12-08T04:33:04Z | Capability Intelligence: front end (new Dashboard and My Capability, employee card,... | F: Capability Intelligence front end (credentials, plans, employee card); the dashboard line cites the later redesign instead |
| #434 | 2026-12-08T07:28:03Z | Capability dashboard: full redesign and a shared dashboard kit (front end) - merge... | line 15 |
| #435 | 2026-12-08T07:49:34Z | Web decks: slide sidebar, control dock on the slide grid, G2G cartoons approved | G: client presentation decks and film |
| #437 | 2026-12-08T11:49:14Z | Master KG, Context Graph & RAG Audit and Implementation | C: Knowledge Graph, context graph and graph RAG screens or clients; no text a person sees |
| #436 | 2026-12-08T12:58:57Z | Capability dashboard key figures and charts + Task Management: Ongoing display (fro... | line 15 |
| #438 | 2026-12-09T06:14:51Z | Task Approvals tab: employee and department filters, a ledger redesign, and Approve... | line 22 |
| #439 | 2026-12-09T10:40:23Z | LMS: Team Learning and trainer screens, course versions, assignment reasons (front... | line 17 |
| #440 | 2026-12-10T11:16:17Z | Capability Intelligence: 3-level skill tree, a clear path to approval, Framework op... | F: Capability: 3-level skill tree, Submit for approval on the Competency Library |
| #441 | 2026-12-11T09:10:49Z | Capability Intelligence: complete frontend evidence flow | E: text too thin to word safely (evidence settings, quiz rating exceptions) |
| #442 | 2026-12-11T10:41:01Z | Show only pending quiz rating exceptions | E: text too thin to word safely (evidence settings, quiz rating exceptions) |
| #443 | 2026-12-11T11:20:58Z | Build evidence-led My Capability report | F: evidence-led My Capability report |
| #444 | 2026-12-14T06:48:51Z | Platform launcher: one row, no scroll, Agent Management dropdown (front end) | F: nine-grid panel on one row with an Agent Management dropdown |
| #445 | 2026-12-14T09:21:31Z | Capability: write an assessment by hand, and four labels that said the wrong thing | line 12 |
| #446 | 2026-12-14T10:45:58Z | Capability Intelligence: open the nine screens that move into the module | line 16 |
| #447 | 2026-12-14T11:05:08Z | Role & Permissions screen: read-only mode, unsaved/stale-edit safety, role edit/del... | line 23 |
| #448 | 2026-12-15T05:19:48Z | Shell: no-access screen and no-screens-yet screen for roles (D10, front end) | line 14 |
| #449 | 2026-12-15T07:28:53Z | Platform Services > Communication (menu 2): the screens | line 2 |
| #450 | 2026-12-15T07:45:52Z | Audit Log screen: own route, filters, before/after drawer, My activity, History tim... | line 3 |
| #451 | 2026-12-15T08:45:46Z | Capability Intelligence: every screen titled like its menu entry, plain words, fewe... | line 16 |
| #452 | 2026-12-15T10:07:59Z | Shared context graph contextual intelligence layer | C: Knowledge Graph, context graph and graph RAG screens or clients; no text a person sees |
| #453 | 2026-12-16T06:02:37Z | Workflows and Schedules, Stage B: My approvals screen and the approval step's picke... | line 6 |
| #454 | 2026-12-16T08:55:25Z | Process Builder: complete frontend workspace and live registry status | line 4 |
| #455 | 2026-12-16T11:03:53Z | Complete Support Projects screens and interactive Gantt | line 7 |
| #456 | 2026-12-17T10:47:00Z | Platform Services: wire custom fields into settings forms | F: custom fields wired into Center Master and the SMS, WhatsApp and integration settings forms; PRs say not verified in a browser |
| #458 | 2026-12-18T06:15:32Z | Automated Knowledge Graph Enrichment Engine | C: Knowledge Graph, context graph and graph RAG screens or clients; no text a person sees |
| #457 | 2026-12-21T06:10:59Z | Wire org_locations custom fields into Center Master | F: custom fields wired into Center Master and the SMS, WhatsApp and integration settings forms; PRs say not verified in a browser |
| #459 | 2026-12-21T10:03:37Z | Shared context graph and graph RAG implementation | C: Knowledge Graph, context graph and graph RAG screens or clients; no text a person sees |
| #460 | 2026-12-21T12:50:38Z | Platform Services > Onboarding screen: nine-grid tile and module-strip pill, one pa... | line 1 |
| #461 | 2026-12-22T05:36:39Z | Self-evolving KG entity extraction | C: Knowledge Graph, context graph and graph RAG screens or clients; no text a person sees |
| #463 | 2026-12-22T09:11:17Z | feat(ai): Courses to create screen for the shared content engine | E: Courses to create page at /ai/content-engine; no way in (menu or link) is stated |
| #462 | 2026-12-22T09:28:54Z | Support Projects into Project Management, release 1 (front end): one Gantt with fil... | line 7 |
| #464 | 2026-12-22T10:00:32Z | Shift / Attendance / Schedule: one desk under HRIT (front end) | line 13 |
| #465 | 2026-12-22T10:43:42Z | Support Projects removed from Project Management (front end): the Gantt uses the wh... | line 7 |
| #466 | 2026-12-22T11:34:36Z | Organisation sidebar: remove Guided Setup, Shift Master, Readiness Gates and Knowle... | line 30 |
| #467 | 2026-12-22T12:09:15Z | A project can be connected to an organization from both sides: Link project on the... | F: link a project to an organisation from both sides |
| #468 | 2026-12-22T12:33:37Z | Platform Services > Master Setup: the screens of five more areas (front end) | line 5 |
| #469 | 2026-12-23T04:39:48Z | Guided Setup and Readiness Gates: the two screens removed | line 30 |
| #470 | 2026-12-23T04:45:32Z | Self-Evolving KG - Relationship Discovery and Recommendation Engine a… | C: Knowledge Graph, context graph and graph RAG screens or clients; no text a person sees |
| #471 | 2026-12-23T05:23:57Z | Darshana g2g | D: empty body; title is a person name or a mix of topics |
| #472 | 2026-12-23T07:24:13Z | Monthly Payroll: stop the page refreshing itself forever (+ Talent 23 Dec commit al... | line 25 |

