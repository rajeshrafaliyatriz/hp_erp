# Release 1.0.0: First numbered release, December 2026

Status published · release date 2026-12-23 · 30 changes · 1 document

This is the first numbered release of the product. It lists what changed from 23 November to 23 December 2026, and earlier work is not itemised.


## New features (12)

- **Onboarding page with a step-by-step setup checklist** (Platform services)
  Tabs for Organisation setup, My start and, for people who manage onboarding, People. Each step shows its status in words, and the next step opens with a plain reason, when it is done and one button that opens the real screen. The same page opens from the Onboarding pill in each module's strip.
  PRs: hp_erp#660 g2gv0#460
- **Communication page for accounts, message wording, activity and rules** (Platform services)
  One page with four tabs: Accounts, Messages (wording per message type and channel), Activity (a record of every message, with filters) and Rules (mode, daily limits, quiet hours). It covers email, SMS and WhatsApp, and every organisation starts in Watching only mode. Communication replaces Integrations, and My Profile > Notifications gets a grid of channel and category.
  PRs: hp_erp#649 g2gv0#449
- **Audit log shows each change as a plain sentence** (Platform services)
  Changes are listed day by day with filters for module, dates, action, person and outcome. A row opens a before and after table, and the list can be exported to CSV. A My activity tab shows your own entries, and the employee drawer and the Roles and permissions screen get a History view for people who may read the audit log.
  PRs: hp_erp#650 g2gv0#450
- **Process builder: step-by-step processes that become tasks** (Platform services)
  A process can belong to the whole organisation, one module or one department. A hub lists them (the first visit offers starter templates) and each process has Steps, Map, Runs and History. When a process runs, each step becomes an ordinary task for its person once the step before it is done. It is open to Administrators by default.
  PRs: hp_erp#657 g2gv0#454
- **Master setup: probation, task deadlines, scoring scales and credential reminders** (Platform services)
  An authorised person can now set Probation and notice, Task priorities and deadlines, Capability scale and scoring, Performance rating scale and Credential reminders for the organisation, and the modules follow them. An organisation that saved nothing keeps today's behaviour.
  PRs: hp_erp#672 g2gv0#468
- **My approvals lists everything waiting for your decision** (Platform services)
  A workflow's questions can be answered on the page with Approve or Reject and a reason. Requests that wait in the older approval flows (leave, offers, requisitions, attendance corrections, exit, transfers, mapping reviews and task approvals) are listed read only, each with a link to the screen that decides it.
  PRs: hp_erp#655 g2gv0#453
- **Project Management gains a Gantt timeline and permanent project delete** (Task Management)
  Every project has a Timeline tab with an interactive Gantt chart, and the project list has a Projects | Timeline switch with filters for project, workstream, person, type, status and dates. Dates changed in the chart show in My Tasks and the Task Calendar. A project can be deleted permanently from its menu after typing its name.
  PRs: hp_erp#658 hp_erp#668 g2gv0#455 g2gv0#462 g2gv0#465
- **Centers inside an institute, with Center then Department in employee forms** (Organizational Management)
  A Centers screen under Organization Setup lists each center with its place, manager and department and people counts, and lets you add, edit, activate or deactivate it. Add Employee and the employee drawer ask for a Center first, then a Department, and once an institute has centers a new employee must have one.
  PRs: hp_erp#623 g2gv0#425
- **Group administrators enter any branch with one sign-in** (General)
  A group administrator signs in once and switches to any branch from a dropdown in the header, with a banner that says which branch is open and a way back to the group. A Group overview page shows every institute side by side with a Group total.
  PRs: hp_erp#619 g2gv0#415
- **Outreach tab in Market Signals brings Outreach and SMS Notifier together** (Sales & Marketing)
  Companies, All people and Messages views list the companies and people that signals found, with a Reach chip such as Email and phone, Phone only or Do not contact, and filters for Product, Sub-product, ICP and Region. Write message saves one draft per person; nothing is sent from the tab.
  PRs: hp_erp#610 g2gv0#404 g2gv0#408
- **Prices carry a currency and tax, and a Product shows its total** (Sales & Marketing)
  A Sub-product price has a currency (12 to choose from, INR by default) and a tax rate that matches it, and the form shows price plus tax as a total. A Product shows one total per currency from its Sub-products. Quotes, sales orders and invoices warn when line currencies do not match.
  PRs: hp_erp#593 g2gv0#387
- **Write a competency assessment by hand, with no AI** (Capability Intelligence)
  A new card in the Assessment Studio lets HR or an administrator write multiple-choice questions one by one. The rules (2 to 6 options, no duplicates, a marked correct answer, at least 2 questions per tested item) are checked as you type, and Save stays off until the draft is valid.
  PRs: hp_erp#644 g2gv0#445

## Improvements (12)

- **Shifts, attendance and schedules on one screen under HRIT** (HRIT Management)
  Manage Employee Attendance now has four tabs: Attendance, Shifts, Schedules and History. A shift is a weekly pattern, so a half-day Saturday can be set, and a new hire gets the shift from the offer or else the department default. Payroll calculations are unchanged.
  PRs: hp_erp#666 g2gv0#464
- **A clear message when a role cannot open a screen** (General)
  A screen the role may not open now says "You don't have access to this screen" with a way back to your screens, instead of showing grey placeholders. A role with no screens at all sees "Your role has no screens yet". Administrators are never refused.
  PRs: hp_erp#648 g2gv0#448
- **Capability dashboard with key figures, charts and a real calendar** (Capability Intelligence)
  The dashboard opens with one plain sentence, six key figures (Requirements met, People fully ready, Checked by someone else, Open gaps, Needs attention, Ratings this month) and charts. A month calendar marks what falls due, and a numbered Do these next list shows what waits on you.
  PRs: hp_erp#631 hp_erp#632 g2gv0#434 g2gv0#436
- **Capability Intelligence screens grouped into four folders with plain titles** (Capability Intelligence)
  Capability Model, Assess & Review, Gaps & Development and My Growth now hold the capability screens, including nine that moved in from Talent Management and the LMS. Every screen is titled like its menu entry, and the old addresses still open.
  PRs: hp_erp#646 hp_erp#652 g2gv0#446 g2gv0#451
- **Course versions, with a change note and an optional refresher** (LMS)
  Publishing a change to a course asks for a change note and what it means for people who already completed it: leave them, offer a refresher or re-open the course. My Learning shows a banner when a new version is available, and Course Builder keeps a version history. A course with no lesson cannot be published or activated.
  PRs: hp_erp#636 g2gv0#439
- **Product Portfolio is one list of Products with their Sub-products** (Sales & Marketing)
  One list replaces the separate Products and Services screens, with filters for Product, Type, Sold in CRM, Readiness and Status and one Add and Edit form. It opens as a tab of Market Signals, and the old Products and Services addresses still open it. The Product page lists active Sub-products only, with a Show archived button.
  PRs: hp_erp#578 hp_erp#581 g2gv0#376 g2gv0#378 g2gv0#382 g2gv0#410
- **Contacts are now People on the company page** (Sales & Marketing)
  Organizations has a People tab with a panel for each person, a primary contact star and actions such as Email, SMS, WhatsApp, Call, Make primary and Transfer. An All people view lists everyone, and a Company only | Everyone switch widens a company's emails, schedule and documents. The old Contacts addresses open Organizations.
  PRs: hp_erp#595 g2gv0#390
- **Convert Lead lets you decide what to create, reuse and move** (Sales & Marketing)
  One dialog covers the person, the opportunity (name, amount with currency, close date and stage), who it is assigned to, and where related records move. By default the organisation is made when the opportunity is won; a switch attaches an existing organisation or makes one now. The result says what was created and moved.
  PRs: hp_erp#599 hp_erp#610 g2gv0#391 g2gv0#404
- **One Workflows page for Sales & Marketing: Automations, Approvals and Runs** (Sales & Marketing)
  Each automation reads as one plain sentence with an On/Off switch and its last outcome, and 24 ready-made automations can be installed as drafts. Try it shows what an automation would do for a real record without changing anything, and Runs has a Waiting for you inbox. The old Automation Rules screen is retired.
  PRs: hp_erp#606 g2gv0#400
- **Task Approvals: filters, and approve without the page reloading** (Task Management)
  Employee and Department filters, search and the sub-tab stay in the address. Approve updates the row where it stands, so scroll and focus are kept, and several tasks can be approved together after a confirmation. Three sub-tabs show counts: Awaiting approval, Approved and Sent back.
  PRs: hp_erp#635 g2gv0#438
- **An account with no organisation cannot sign in** (General)
  A person whose account has no organisation is refused at sign-in with a message to contact an administrator.
  *Administrators:* Check that every active account has an organisation; an account without one is refused until you assign one.
  PRs: hp_erp#579 hp_erp#580
- **Creating or editing a course needs Add or Edit on Course Builder** (LMS)
  Viewing courses is unchanged. Creating or editing a course now needs the Add or Edit right on Course Builder, not only View.
  *Administrators:* Give Add and Edit on Course Builder in Roles and permissions to the roles that create or edit courses.
  PRs: hp_erp#636

## Fixes (4)

- **Roles and permissions: saving no longer deletes rights the screen did not show** (Platform services)
  Every save used to delete rights on screens the page never drew, including Market Signals, Ingestion Engine, Product Portfolio and Sales Kit, four levels deep. A save now changes only the rows it shows, and every screen at any depth can be granted. The page also has a read-only mode, asks before discarding unsaved changes, and tells you when someone else changed the role.
  PRs: hp_erp#647 g2gv0#447
- **Six hidden roles now show in Roles and permissions for two organisations** (Platform services)
  Reporting Manager, Department Head, HR Executive, Executive, Auditor and Recruiter existed and carried rights, but the list showed only Admin, Employee and HR. They now appear, and an administrator can edit their rights.
  PRs: hp_erp#677
- **Monthly Payroll no longer reloads itself over and over** (HRIT Management)
  The register kept reloading, so the table flickered between the loading skeleton and the rows and could not be used. It now loads once and refreshes only after you lock or reopen a month.
  PRs: g2gv0#472
- **The Remarks box in the task status menu takes typing again** (Task Management)
  In the task panel's status menu you could click the Remarks box but not type in it, and a space closed the menu. Asking for more time is now also in the status menu and beside the due date.
  PRs: g2gv0#392

## Removed (2)

- **Prospecting, Forecast, Purchase Orders, Vendors, Price Book and Partner Network removed** (Sales & Marketing)
  Market Signals does the prospecting work, so Prospecting and Forecast are gone from GTM, and signal cards keep Convert to lead and Convert to opportunity. The Purchase Orders and Vendors screens are removed, the Price Book is removed because price, currency and tax now live in the Product Portfolio, and the Partner Network tab is gone from Market Signals.
  PRs: hp_erp#593 hp_erp#603 hp_erp#606 hp_erp#607 g2gv0#387 g2gv0#396 g2gv0#400 g2gv0#401
- **Guided Setup, Shift Master, Readiness Gates and Knowledge Graph (Enterprise Brain) rows removed** (Organizational Management)
  Four rows are gone from the Organization sidebar and from Find a screen. Shift management now runs from HRIT > Attendance Management > Manage Employee Attendance > Shifts, and the Guided Setup and Readiness Gates screens can no longer be opened by typing their address.
  PRs: hp_erp#673 hp_erp#674 g2gv0#466 g2gv0#469

## Document: How releases work

Release notes for the product, one numbered version at a time. Each release lists what changed, one line per change, and can carry documentation pages.

# Who can publish

Only platform owners can write, schedule, publish, withdraw or delete a release. Everyone who is signed in can read the published and upcoming ones.

# The four states

| State | What it means | Who sees it |
|---|---|---|
| Draft | Being written, never shown to readers | Platform owners |
| Upcoming | Planned, with a release date | Everyone signed in |
| Published | Released to readers | Everyone signed in |
| Withdrawn | Taken back with a reason, hidden until restored | Platform owners |

- A draft can become Upcoming or Published. An upcoming release can go back to Draft or on to Published.
- A published release can be withdrawn, and a withdrawn one can be published again.
- Only a draft can be deleted.

# How versions are numbered

A version has three numbers, `MAJOR.MINOR.PATCH`, for example `1.4.2`. Digits only, no leading zeros, no suffix such as `-rc.1`.

Versions are compared as numbers, not as text, so `1.10.0` is newer than `1.9.0`. The current version is the highest published one. An upcoming or withdrawn release is never current.

# Reading a release

1. Press the nine-grid button in the top bar, then choose Platform services, Setup and configuration, Releases.
2. Pick a version in the list. Upcoming releases come first, then published ones, newest first.
3. Release notes shows the changes grouped as New feature, Improvement, Fix, Security, Deprecated and Removed.
4. Version docs shows the documentation pages of that release.

Filter the notes by module and by type. The search button (or Ctrl+K, or `/`) finds lines and pages.

> You only see lines and pages for modules you can open. A change that belongs to no module is shown to everyone.

# Action for administrators

A line can carry an Action for administrators: something an administrator has to do after the change, such as granting a right in Roles and permissions. It appears under the line, starting with "Administrators:", and the release shows how many there are.

# Writing a release

Platform owners see a New release button. A new release starts as a draft, and the version box suggests the next patch, minor or major number.

- **Details** hold the version, title, summary and date.
- **Changes** hold one row per change: type of change, module, title, detail, action for administrators and pull request numbers. Only platform owners see the pull request numbers.
- **Docs** hold the pages, written in simple markdown. When you create a release, Copy docs from copies the pages of an earlier one.

Schedule needs a release date and Withdraw needs a reason. Each status change asks you to confirm first. If someone else saved first, you see "Someone else changed this release. Reload it and try again".
