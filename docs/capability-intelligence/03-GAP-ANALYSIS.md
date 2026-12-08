# Capability Intelligence — feature gaps and process gaps beyond the owner's 23 points

**Written:** 2026-12-04 · **Status:** PROPOSED — nothing here is built until the owner approves it (decision **DEC15**), except the plain bug/permission fixes in the quick-fix slice (marked "Now").
**Format** is the one the owner asked for. Evidence for every line is in `02-REVIEW-23-POINTS.md` and `_evidence/2026-12-04/audit-appendix.md`; the engine-level root causes CI-01..CI-12 are in `00-ANALYSIS.md`.
Ids: **GAP#** = this file · **QF/FO/DA/PL/UX/TE** = steps in `PROGRESS.md` · **DEC#** = `04-DECISIONS.md`.

| GAP | Feature | Priority | Recommendation | Steps |
|---|---|---|---|---|
| GAP1 | Self-rating counts as proof | Critical | Build after DEC15/DEC18 | FO1b | - **Built on dev 5 Dec (FO1b, behind an OFF switch per organisation); live numbers: 837 of 1,300 rated competencies in organisation 7 rest on self-ratings only** |
| GAP2 | A missing target counts as "met" | Critical | Build early, behind tests and a switch | FO1a | - **Built on dev 5 Dec (FO1a, behind an OFF switch per organisation); live numbers: 393 empty passes in organisation 7** |
| GAP3 | Two gap numbers on two screens | Critical | Build | QF8, FO1d |
| GAP4 | No "what level 3 looks like" | High | Build | FO7 |
| GAP5 | Ratings never go stale | High | Build after DEC18 | FO1c | - **Built on dev 5 Dec (FO1c, stale after N days behind an OFF switch); today no rating in live is older than 117 days** |
| GAP6 | Real work never becomes evidence | High | Later — needs the owner's decision | — |
| GAP7 | Forms silently throw data away | High | **Now** | QF4 (→ FO3) | - **FO3 done on dev 5 Dec (the ten details are stored; migration on dev only) and FO5 (the Skill form cannot blank hidden columns); live waits for the owner's go** |
| GAP8 | Other tenants' names appear | High | **Now** | QF3 |
| GAP9 | Open permissions (reads and writes without a role check) | High | **Now** | QF20–QF25 |
| GAP10 | Screens shown to the wrong roles | Medium | **Done on dev 5 Dec (QF28, DEC14 = "Align all three"); live waits for the owner's go.** The sidebar is decided only by the rights table - the front-end visibility file has no callers | QF28 |
| GAP11 | No manager / team view | Medium | After DEC9, DEC13 | DA4 |
| GAP12 | No notifications | Medium | Minimal, after DEC17 | PL5 |
| GAP13 | Four different "expiring soon" windows | Medium | **Now** | QF14 |
| GAP14 | Archive means nothing | Medium | Now (pickers), later (gap) | QF2, FO11 |
| GAP15 | Import dialog crashes; ignored columns | Medium | **Now** | QF26 |
| GAP16 | Hire path never ran; no automatic employee number; two manager fields | Medium | **Now** (+ backfill needs a word) | QF9–QF13 |
| GAP17 | Dev and live databases differ | Medium | A working rule, not a build | — |
| GAP18 | The engine has no automated tests | High | **First** | SU6 |
| GAP19 | Three career-progression engines; plans created from four places | Medium | Build | PL2, PL3 |
| GAP20 | Library items can be deleted while competencies use them | Medium | **Now** | QF27 |
| GAP21 | Scheduled jobs probably not running | High | Needs the owner's / ops answer (DEC17) | PL4b, PL5 |
| GAP22 | My Capability says "you're meeting every requirement" when it only means "no course assigned" (found in the browser, 4 Dec) | High | **Now** (wording + logic) | QF30 |
| GAP23 | The Framework screen opens on a role grid that looks empty (40 of 270 roles A–Z, every cell "—") (found in the browser, 4 Dec) | Medium | Now, inside the Framework clean-up | QF19 |
| GAP24 | Archiving or restoring a competency leaves no audit-log row and overwrites its review state (found 5 Dec while testing QF2a) | Medium | Now, inside QF2b | QF2b | - **FIXED on dev 5 Dec (QF2b): archive and restore write one audit row each, and a restore puts the review state back** |
| GAP25 | A private note HR writes about an employee can be read by that employee on their own profile (read in source 5 Dec while doing QF10; not run - no note exists on tenant 6) | Medium | Ask the owner at the gate sweep (a product decision), then build | QF22 / QF23 · DEC22 |
| GAP26 | A sentence loses a space when its text holds an HTML entity (`&apos;`) right after a bold phrase or tag - e.g. "your own viewof where you stand" (found in the browser, 5 Dec) | Low | Fixed in this module; 2 other files outside it listed | QF10 |
| GAP27 | The people picker `GET /competency/employee-options` answers any signed-in person with up to 500 colleagues' names, employee numbers, job roles and departments of their organisation (read in source 5 Dec while doing QF24; used by Certifications, Development & Career Paths and Recruitment) | Low-Medium | Left open for now: a role tier would break Recruitment (a recruiter is not a record reader). Decide with the owner at QF28 whether employees may see the whole staff list in a picker; a fix needs a recruiter-aware tier or a per-screen picker | QF28 · DEC14 |
| GAP28 | The role-requirement read `GET /competency/role-map` can show another organisation's competency names: its join to `competency` does not check the organisation. Dev: 83 tenant-7 requirement rows point at retired tenant-6 competencies; live: 0 (found by track C, confirmed by the lead with SELECT on both, 5 Dec) | Low | NOT fixed on purpose: a join condition alone would hide those rows from the editor while the gap calculation still counts them (invisible requirements). Decide with the owner: clear the 83 dev rows, then add the condition to the read AND to the gap query together | FO12 · data tidy (TE5) |
| GAP29 | The audit trail's `changes` column is varchar(50) on dev AND live: every one of its 612 stored diffs is cut at exactly 50 characters; on dev's strict connection a longer diff makes the insert fail (error 1406), which turned a plan rename into a 500 and made FO3's audit row silently vanish (found 5 Dec while reviewing QF2b and PL1) | High | **Fixed on dev:** migration `2027_01_10_090800` widens it to text (lossless, never narrowed back). **Live needs the owner's go** (on `10-LIVE-DEPLOY-CHECKLIST.md`); the 612 old rows stay cut | FO3 / PL1 / QF2b |
| GAP30 | Four competency pickers (the job-role and course inline panels, the job-role create form, the course create form) asked for no page size and so saw only the 25 most recently updated competencies (live tenant 6 has 30, dev tenant 1 has 199) - found by track D, 5 Dec | Medium | **Fixed 5 Dec:** they ask for up to 200 (the server's cap). A tenant with more than 200 competencies still needs a search box in those pickers | QF2b |
| GAP31 | There is no screen to see or change the three engine switches, and no screen that shows the preview counts ("if you turn this on, 657 requirement rows become unverified"); today a switch can only be changed through the API, and nobody should before FO1d is finished (eleven other places still compute their own gap) - found while closing FO1c, 5 Dec | Medium | Build with FO1d: a small panel next to the weighting configuration on the Competency Framework screen (the matrix edit right decides who may change it), with the preview numbers beside each switch | FO1d |
| GAP32 | The new admin Dashboard says "2 below" where the mock-up said "2 of 5" (the payload has no per-competency total), and its mock-up link "View all N gaps" is not built because no screen lists every gap - found by track J, 5 Dec | Low | Add the total to the payload only together with a screen that lists all gaps (one change, with the switches off the payload must stay identical) | DA2 follow-up |
| GAP33 | The approval gate's panel in the Approvals tab and its reject dialog were rendered in tests only; the real Approvals screen has never been opened in a browser, and the course and task writers' refusal was not run through the real server - found at the FO10 review, 5 Dec | Medium | One browser pass as the administrator and one real API check of the two writers before any organisation switches the gate on (press "Approve existing" first) | FO10 follow-up |
| GAP34 | A self-rated shortfall and an old reading were worded differently by the first build of the engine than the owner decided (DEC23, DEC24) - caught by asking before FO1d | Medium | **Fixed 5 Dec evening** in `EngineRules::unreliable`; the other ten places that compute their own gap must follow the same words when FO1d reaches them (MeDashboard, CapabilityProgress, task map, RoleFit, the old profile matrix, the plan guidance arm, NineBox, CompetencyProfile, quiz display) | FO1d |

---

**Feature Name:** GAP1 — Self-rating counts as proof
**Current Situation:** The level of a competency is a weighted average of item ratings. `ProficiencyService` reads only the rating number and ignores who gave it (`ProficiencyService.php:47-58, 96`).
**Problem or Gap:** A person's own opinion carries the same weight as an assessor's judgement or a test. On live tenant 7, 92.4% of ratings are self-reported (11,589 of 12,544), 11,111 of them inserted in 3 minutes by an out-of-app script. On tenant 6, 10 "manual" ratings were entered by the person about their own record through the HR panel and are counted as "assessor-rated".
**Real-Life Example:** Ravi rates himself 4 out of 5 in a three-minute bulk entry; the dashboard says "meets the target", and nobody ever checked.
**Proposed Solution:** Show self-only evidence as **"unverified"** (an input that triggers a verification step, never "met" on its own); treat assessor = the person as a self-rating; keep tests, assessor ratings and confirmed task outcomes as verified.
**User Benefit:** The gap the manager sees is a real gap, and HR knows which people to verify first.
**Priority:** Critical.
**Recommendation:** Build after the owner's answers to DEC15 and DEC18, behind a per-organisation switch with a preview count (FO1b).
**Status (5 Dec): the Dashboard half is built and verified on dev (QF29)** — a rating a person gave about themselves now counts as a self-rating there (dev t6 30 of 56, live t6 25 of 80). **Still open:** the engine itself still treats a self-rating as full proof of a level (FO1b, DEC18), and ratings never go stale (FO1c).

**Feature Name:** GAP2 — A missing target counts as "met"
**Current Situation:** `competencyGapFor` casts a NULL required level to 0.0 (`ResolvesCompetencyGap.php:210-212` admits it). 628 of 2,251 live tenant-7 requirement rows have no level.
**Problem or Gap:** A role that "requires" a competency with no level passes everyone automatically: 393 of 1,107 "met" results on tenant 7 are empty passes.
**Real-Life Example:** The role needs Negotiation but nobody set a level, so every employee shows "meets requirement".
**Proposed Solution:** Introduce a separate state **"no target"** that is never counted as met and is listed for HR to fix. (The 4 Dec Dashboard already avoids it; the engine does not.)
**User Benefit:** Pass rates mean something; HR sees exactly which requirements are unfinished.
**Priority:** Critical.
**Recommendation:** Build early (FO1a), after the characterization tests (SU6), behind a switch with a preview of how many results change.

**Feature Name:** GAP3 — Two gap numbers on two screens
**Current Situation:** The Employee Profile and the old Dashboard KPIs use the legacy engine (skill matched by name, gap = current − required, opposite sign); My Capability, the gap report, 9-box, career path and the responder use the KASBA engine (gap = required − measured).
**Problem or Gap:** The same employee gets different gaps on different screens; for tenant 6 the Employee Profile is empty for every active person.
**Real-Life Example:** The profile shows "+1 ahead" while My Capability shows "1 behind" for the same competency.
**Proposed Solution:** Move the Employee Profile grid and the KPIs onto the one engine; keep the old matrix as a read-only "old matrix"; one sign convention on screen ("needs +1").
**User Benefit:** One number everywhere; HR can trust the profile.
**Priority:** Critical.
**Recommendation:** Build — QF8 right after the self-rating fix, FO1d/FO12 for the rest.
**Status (5 Dec): the Employee Profile half is built and verified on dev (QF8).** The grid, summary card, sidebar and CSV export now read `GET /competency/gap` (the endpoint My Capability uses); the gap is printed as "0.73 short" (always positive, always "behind"), never a signed "+1 ahead"; the old matrix is collapsed, read only and labelled. Browser + API as users 28 / 63 / 42: every row on screen equals the API, 24 of 24. **Still open for GAP3:** the old Dashboard KPIs (FO1d) and the legacy matrix writers (FO12); the profile's History tab and the Actions-menu "Add Competency" still use the old matrix (QF10 and a later step).

**Feature Name:** GAP4 — No "what level 3 looks like"
**Current Situation:** `competency_proficiency_levels` (per-competency level descriptions) has 0 rows anywhere; screens show bare numbers.
**Problem or Gap:** Raters choose "3" with no behavioural anchor, so two raters give different 3s.
**Real-Life Example:** One manager's "3" means "works alone", another's means "teaches others".
**Proposed Solution:** One named 5-level scale shown on every screen (DEC4), and an authoring step with an AI-drafted "what level 3 looks like" per competency that a person approves.
**User Benefit:** Consistent ratings and fairer gaps; employees see what the next level means.
**Priority:** High.
**Recommendation:** Build (FO7) after DEC4.

**Feature Name:** GAP5 — Ratings never go stale
**Current Situation:** `rollUp` selects `rated_at` but never uses it; live tenant-7 ratings are 60–65 days old and nobody has re-rated.
**Problem or Gap:** A person who improved (or forgot) stays at a one-time number forever.
**Real-Life Example:** A security certification skill rated 18 months ago still shows "met".
**Proposed Solution:** A "stale after N days" state (default 180, adjustable — DEC18) that triggers a re-check instead of a course.
**User Benefit:** Gaps follow reality; HR re-assesses only where it matters.
**Priority:** High.
**Recommendation:** Build after DEC18 (FO1c).

**Feature Name:** GAP6 — Real work never becomes evidence
**Current Situation:** Tenant 6 has 1,127 completed and approved tasks; `competency_evidence` has 0 rows; the evidence projector is not running and its payload has no competency or assignee (credits the approver); 0 completed tasks sit on a role task that has a competency mapping.
**Problem or Gap:** What people actually do on the job has no influence on their capability.
**Real-Life Example:** A developer closes 261 approved tasks and the Full Stack competency level does not move.
**Proposed Solution:** Carry competency + assignee on task events, a manager "evidence inbox" that confirms evidence, and a rule that confirmed evidence can raise a level.
**User Benefit:** Capability reflects real work; less re-testing.
**Priority:** High.
**Recommendation:** Later — it needs the scheduler (DEC17), task-to-competency mapping and the owner's decision on who verifies.

**Feature Name:** GAP7 — Forms silently throw data away
**Current Situation:** The Competency form sends 8 detail fields that the server does not store; "Add Competency" in Framework Quick Actions sends a category and status the server ignores.
**Problem or Gap:** The user fills a field, saves, sees success, and the data is gone.
**Real-Life Example:** HR types learning resources for a competency; reopening it shows nothing.
**Proposed Solution:** Now: show only fields that are saved (QF4) and add a "post, then read back" test to every form step. Next: store the 8 fields in a 1:1 side table (FO3, DEC12).
**User Benefit:** No lost work; the competency finally holds the detail the owner wants under competencies (point 5).
**Priority:** High.
**Recommendation:** Build now (QF4), then FO3.

**Feature Name:** GAP8 — Other tenants' names appear
**Current Situation:** Plan actions, framework items, profile evidence, certifications and learning assignments look up a competency name in the OLD skills table with no tenant filter. **Measured 4 Dec (dev and live):** the saved ids are of two kinds that share numbers — tenant 1's 972 rows are older "skill-era" rows (the skills table is right for them); tenant 6's 15 live rows hold real competency ids (the skills table is wrong for them).
**Problem or Gap:** For real, current data (tenant 6) every plan action, plan and framework item shows an unrelated word, and one organisation's skill titles leak into another's screens. A blind table swap would break tenant 1 instead (972 rows) — so the obvious fix is the wrong fix.
**Real-Life Example:** Tenant 6 (user 63's plan 2247): the competency is "Secure Software Engineering" (live) but the data the plan screen receives for its three actions read "Automated Operation Monitoring", a skill that belongs to tenant 1. (Checked in the browser on 5 Dec: today's Actions cards do not print that name; the Evidence tab and the certification panel do, and tenant 6 has no rows there. The wrong word was in the server's answer, ready for the next screen that shows it.)
**Proposed Solution:** One small shared helper that resolves each saved id by a four-step, tenant-scoped rule: this organisation's competency (when no skill of this organisation shares the number) → this organisation's skill (when no competency shares it) → if both exist, the competency only when the row was saved on or after that competency was created, else the skill → otherwise "Unknown competency (id n)". Measured: no row is ambiguous today. Detail and numbers: `_evidence/2026-12-04/qf3-competency-id-probe.md`.
**User Benefit:** Correct labels and no cross-tenant leakage.
**Priority:** High.
**Recommendation:** Build now (QF3).

**Feature Name:** GAP9 — Open permissions
**Current Situation:** About 20 competency endpoints have no role check: framework, scale, weights and mapping-review writes; skill edit/delete; career-path create/edit/delete; certification list and requirement CRUD; plan list/gaps/actions; the dashboard; and the legacy role-mapping cell.
**Problem or Gap:** Any logged-in employee can call them directly; hiding a button is not a control.
**Real-Life Example:** An employee can delete a career path, read a colleague's plan gaps or change the proficiency scale for the whole organisation.
**Measured by the route inventory test (SU6, 4 Dec):** 275 routes under the capability API; 123 write; **56 writes have no role gate (5 intentionally open self-service + 51 to gate)** and 121 reads have none. The 51 include a back door the agents did not list: the **legacy `/api/skill_library/competency*` routes** (create, update, archive, delete, import, clone — 6 writes) have no role check, although the newer `/api/competency-library/competency*` routes are gated `profile:admin,hr`; any logged-in employee could create, archive or delete a competency through the legacy path. Also open: assessment-cycle create/edit/configuration (3), library edit/delete for skills, job roles, KASA entries, "invisible" library, job-role tasks and taxonomy (17), certification-requirement CRUD (3), mapping reviews (3), framework/scale/weights writes (13), role-mapping cell (2), career paths (3), `ai-assessment/attempts/{id}/mark` (1). The full list is `open_writes_to_gate` in `tests/Fixtures/competency-route-gates.json`.
**Proposed Solution:** Gate each group with the existing `subject:` tiers (writes: `record_owners`; plan actions: `people_managers`; institute-wide reads: `hr_elevated`), state per route which tier the controller's own guard uses, and freeze the result in the route-gate golden list that every gate step re-checks.
**User Benefit:** Employees see and change only what their role allows; auditors get a provable list.
**Priority:** High.
**Recommendation:** Build now, in five small sweeps (QF20–QF25), after the baseline tests (SU6).
**Status (5 Dec): the 51 open WRITES are resolved - 50 locked (QF20 Framework 17, QF25 libraries 24, QF21 / QF23 / cycles 9) and 1 intentionally open; **the READS: QF22 is done (development plans, learning assignments, the career explorer and the plan report are per person - measured leaks closed, real backend 17/17); QF23 is done too (certification writes AND reads: the nine reads need the new role tier `record_readers`); QF24 is done too (the Dashboard numbers, the approvals queue and the assessment-campaign data - 15 routes - need the same tier, an employee is sent to My Capability and told where their own page is, and the assessments list shows a person only the assessments assigned to them; real backend 59/59); what stays open on purpose: the reference-data reads (library lists, studio configuration, the Dashboard's department / role / centre name lists, which Development & Career Paths loads for employees) and the people picker (GAP27).** The lock is a new matrix gate (`capgate`): an administrator, or the right on the owning screen in Role & Permissions; the refusal names the screen. Enforced everywhere at deploy (owner's choice DEC22b) with an emergency off-switch in config. Measured: HR holds view-only on every Capability screen in every organisation, so the HR Manager's rights must be granted before the backend deploys. **Nothing is left to lock among the writes:** `ai-assessment/attempts/{id}/mark` is self-service and intentionally open (the controller refuses another person's attempt).

**Feature Name:** GAP10 — Screens shown to the wrong roles
**Current Situation:** The sidebar marks almost every Capability screen "everyone"; the Employee profile holds view rights on about ten admin screens while a Reporting Manager holds only three capability menus.
**Problem or Gap:** Employees are offered tools they cannot use (they hit refusals) and managers are offered fewer screens than employees.
**Real-Life Example:** A project manager opens the sidebar and cannot find any team capability screen, while every employee can open Framework and the Gap Inbox.
**Proposed Solution:** One role-by-screen matrix (DEC14) applied to the sidebar (code) and, with the owner's word, to the rights rows of profiles 46/47/48 (a data change). Never hide a menu with status 0 — it wipes its rights.
**User Benefit:** Each role sees exactly its screens; fewer dead-end clicks.
**Priority:** Medium.
**Recommendation:** Decide first; the sidebar part is code (QF28), the rights part waits for the owner.

**Feature Name:** GAP11 — No manager / team view
**Current Situation:** No team screen exists; profile `data_scope` is shown and settable but not enforced; managers are tenant-wide in `SubjectAuthority`; reporting lines exist for 9 of 11 tenant-6 people.
**Problem or Gap:** A manager cannot see their direct reports' capability.
**Real-Life Example:** Rajesh (Project Manager) manages users 29, 61 and 63 and has no screen showing their gaps.
**Proposed Solution:** A "my direct reports" **filter** on the dashboard and profiles (via `reporting_manager_id`), clearly labelled as a convenience, not a security limit (DEC9).
**User Benefit:** Managers act on their own team's gaps.
**Priority:** Medium.
**Recommendation:** Build after DEC9 and DEC13 (DA4).

**Feature Name:** GAP12 — No notifications
**Current Situation:** `certification.expiring` reaches a dispatcher; plan overdue, rating requested, approval waiting have none; the scan jobs are not running.
**Problem or Gap:** Nobody is told when something needs them.
**Real-Life Example:** A certificate lapses and nobody notices until an audit.
**Proposed Solution:** A minimal set through the existing dispatcher: credential expiring, plan overdue, rating requested, approval waiting.
**User Benefit:** Fewer surprises; work arrives to the right person.
**Priority:** Medium.
**Recommendation:** Build after DEC17 (PL5).

**Feature Name:** GAP13 — Four different "expiring soon" windows
**Current Situation:** 90 days (home dashboard), 60 days (compliance), 30 days (Command Center), T-30/T-7 (scan).
**Problem or Gap:** The same certificate is "expiring" on one screen and fine on another.
**Real-Life Example:** A licence expires in 45 days: red on the compliance page, silent on the dashboard.
**Proposed Solution:** One shared rule (90/60/30 reminders, "expiring" at 60) used everywhere.
**User Benefit:** Consistent warnings.
**Priority:** Medium.
**Recommendation:** Build now (QF14).
**Status (5 Dec): built and verified on dev (QF14).** One window, 90 days (the owner's choice), from `CertificationCompliance::EXPIRING_WINDOW_DAYS`, read by the register, the capability Dashboard, the HR Dashboard, the home widget and the LMS; the register's tab and tile ask for `soon`; the screens take the number from the server. A guard test fails if a screen types its own. Browser as 28 and 63: 14 of 14. The reminder job (30 and 7 days) is deliberately separate (PL4b).

**Feature Name:** GAP14 — Archive means nothing
**Current Situation:** Archiving a competency saves "Cancelled", which no query treats as hidden; restore shows "Pending" on screen but saves blank.
**Problem or Gap:** An archived competency still counts in gaps and appears in pickers.
**Real-Life Example:** HR archives an obsolete competency; employees are still measured against it.
**Proposed Solution:** One helper "is usable" for the engine, pickers and writers; archived items leave pickers now (QF2) and the gap behind the approval switch (FO11).
**User Benefit:** Archive does what it says.
**Priority:** Medium.
**Recommendation:** Build.

**Feature Name:** GAP15 — Import dialog crashes; ignored columns
**Current Situation:** The server answers `{created, skipped, errors}`; the dialog reads `.details`, so any skipped row crashes it; Category/Sub-category/Proficiency CSV columns are ignored without saying so; the picker asks for 500 rows and gets 200.
**Problem or Gap:** A bad row turns the import into a blank screen; users think data was imported.
**Real-Life Example:** HR imports 40 competencies, 3 are skipped, the result dialog crashes.
**Proposed Solution:** Match the server shape, name the ignored columns, align the picker size.
**User Benefit:** Honest imports.
**Priority:** Medium.
**Recommendation:** Build now (QF26).
**Status (5 Dec): built and verified on dev (QF26).** The import result dialog no longer crashes (the server's answer is normalised in one tested place), names every skipped and rejected row and every ignored column, and the server no longer refuses a whole file over one bad row (it names the row and imports the rest). Template and export headings are honest ("Framework", "Category", "Criticality"; no empty "Sub Category"). The item picker follows the server's 200-row pages and says when it cannot list everything. 8 PHPUnit tests on the real import, 33 front-end tests, browser as 28: 10 of 10 (one test row written and soft-deleted: competency 470; `_evidence/2026-12-05/qf26/`).

**Feature Name:** GAP16 — Hire path never ran; no automatic employee number; two manager fields
**Current Situation:** No accepted offer exists anywhere; hire copies the joining date but not employee number or manager; nothing assigns an employee number; `supervisor_opt` (read by the profile) and `reporting_manager_id` (written by the Directory) disagree for users 33, 34, 35, 43 on tenant 6.
**Problem or Gap:** New people arrive with blank ID, and the profile shows a different boss than the Directory.
**Real-Life Example:** User 35's competency profile says "Reports to" user 42; the Directory says user 63 (checked on dev and live).
**Proposed Solution:** Automatic employee number at creation; copy the manager on hire; the profile reads `reporting_manager_id`; a list of the 4 mismatches for the owner to fix on screen.
**User Benefit:** Clean people data that every module can trust.
**Priority:** Medium.
**Recommendation:** Build now (QF9–QF13); the backfill of existing records is a separate step that needs the owner's word (TE5).
**Status (5 Dec): BUILT (QF9-QF13 verified on dev); only data entry is left.** **QF13 is verified on dev too: Employee Number, Joined Date and Experience (years) can be filled on both the Add Employee and the Edit Employee forms and are saved and read back (21/21 in the browser with saves aborted; a data-loss trap - the loaded record has no experience - found and closed).** **QF12 is verified on dev too: an accepted offer's manager is copied to the new employee (re-checked for the organisation; 7 tests + 6/6 mutations; no real offer names a manager yet and none has been accepted).** **QF11 is verified on dev too: every new employee now gets an Employee ID automatically** (one shared numbering rule, used by the Add Employee form's suggestion and by the creator behind both the form and an accepted Talent offer; a typed number is kept; 26 tests + 11/11 mutations + a SELECT dry run on dev and live). QF9 is verified on dev (DEC10 = the Directory is the master): the profile card now reads the Directory's manager (`reporting_manager_id`, looked up inside the organisation), Employee ID, joining date (the onboarding journey's date only when the Directory has none), experience and Center/city, and says "Not recorded" with one sentence on where to add it. On the real endpoint all 11 active people of tenant 6 equal the Directory's raw values (0 differences); browser as 63 and 28: 12 of 12. **The four people whose old manager field disagrees with the Directory** (the card now shows the Directory's): Darshana Hirani (old Rajesh Rafaliya, Directory Vivek Gajera), Zeel Tank (old Rajesh Rafaliya, Directory Vivek Gajera), Sonika Pansuriya (old Rajesh Rafaliya, Directory Milan Baldaniya), Abhi Raval (old Rajesh Rafaliya, Directory Kalpesh Sheth) - the owner settles which is right. **Still open (data, not code):** filling the 11 people's Employee ID / joining date / experience (nothing was written; needs his word).

**Feature Name:** GAP17 — Dev and live databases differ
**Current Situation:** Tenant 6 has 22 competencies and different ratings on dev versus 30 on live; schemas are the same, data differs.
**Problem or Gap:** A bug seen on one is invisible on the other; numbers are easily quoted from the wrong one.
**Real-Life Example:** "Full Stack has 16 unnamed competencies" is true on dev and false on live.
**Proposed Solution:** A working rule — every number and screenshot says dev or live; probes are always labelled.
**User Benefit:** No false alarms or false comfort.
**Priority:** Medium.
**Recommendation:** Rule only (no build).

**Feature Name:** GAP18 — The engine has no automated tests
**Current Situation:** No backend test touches `ProficiencyService`, `ResolvesCompetencyGap` or `RatingWriter`; the front end has one test file (the dashboard).
**Problem or Gap:** A small change can silently move every gap in the organisation.
**Real-Life Example:** A fix to NULL targets quietly changes 393 results nobody previewed.
**Proposed Solution:** Characterization tests that freeze today's behaviour (pure data), plus a route-gate golden list, before any engine or gate change.
**User Benefit:** Safe change; regressions caught in seconds.
**Priority:** High.
**Recommendation:** Build first (SU6).

**Feature Name:** GAP19 — Three career-progression engines; plans created from four places
**Current Situation:** Named career paths, a legacy engine on the Employee Profile, and `career_journey`; plan creation from the Workspace, Employee Profile Actions, Quick Actions and the Plans tab with different fields.
**Problem or Gap:** Different screens give different answers and different plan fields.
**Real-Life Example:** Two plans for the same gap, one with a target date and one without.
**Proposed Solution:** One engine for readiness and one plan form (PL1–PL3).
**User Benefit:** One truth, fewer duplicate plans.
**Priority:** Medium.
**Recommendation:** Build in the Plans slice.

**Feature Name:** GAP20 — Library items can be deleted while competencies use them
**Current Situation:** "Used by" counts match by id only (not by kind) and there is no usage check before deleting Knowledge/Ability/Attitude/Behaviour items or tasks.
**Problem or Gap:** Deleting an item can leave competencies with a hole; counts are wrong.
**Real-Life Example:** HR deletes a Knowledge item; three competencies silently lose a part.
**Proposed Solution:** Per-kind usage counts and a block (with the list of users) when something still uses the item.
**User Benefit:** Safe library maintenance.
**Priority:** Medium.
**Recommendation:** Build now (QF27).
**Status (5 Dec): built and verified on dev (QF27).** The library delete path now refuses (409, naming the competencies) to delete a skill, Knowledge / Ability / Attitude / Behaviour item or job-role task that a competency is built from; the "used by" counts are per kind (the old skill count mixed the five kinds by id) and the delete dialog switches Delete off with the reason. 16 PHPUnit tests drive the real delete path; oracle on dev and live: 0 mismatches in 1,605 rows; browser as 28: 11 of 11, nothing deleted (`_evidence/2026-12-05/qf27/`). **Still open:** a tool to take an item out of every competency at once; a skill's legacy role mappings deliberately do not block.

**Feature Name:** GAP21 — Scheduled jobs probably not running
**Current Situation:** `g2g_platform_task_runs` holds 2 rows ever on each database; the event projector's last delivery on live is 19 Oct and the responder's 14 Oct; certification sweeps barely fired (2 expiring events, last 31 Aug) [inferred: the cron is not running].
**Problem or Gap:** Expiry marking, reminders, the "teach → re-measure" loop and readiness recalculation never fire.
**Real-Life Example:** Five tenant-6 people still wait for courses that were mapped weeks ago.
**Proposed Solution:** The owner confirms whether `schedule:run` is wired on live and dev (DEC17); until then tests run the jobs by hand.
**User Benefit:** The loop actually closes.
**Priority:** High.
**Recommendation:** Needs the owner's / operations answer; not a code step.

**Feature Name:** GAP22 — My Capability says "you're meeting every requirement" when it only means "no course assigned"
**Current Situation:** On the employee's main screen the "Your required learning" block shows a green tick and "You're meeting every requirement for your role — Nothing has been assigned because there is no gap to close right now" whenever no course is assigned. It does not look at the gap. Seen in the browser (4 Dec, dev, tenant 6): user 63's row "Secure Software Engineering — 2.27 of 3 required · gap 0.73" sits directly above that sentence; user 42, whose role has **no requirements at all**, sees "No requirements defined yet" and the same green "meeting every requirement" sentence on one page (`browser-before-2/E3-…png`, `M1-…png`).
**Problem or Gap:** The screen congratulates a person who is below the level their role needs, and says "meeting every requirement" to a person who has no requirement. Employees stop trusting the page; managers cannot rely on it.
**Real-Life Example:** Milan is told he meets everything while the line above shows his security competency is 0.73 short and no course is mapped to it.
**Proposed Solution:** Three honest states: (1) no requirements → "Your role has no requirements yet — nothing to compare"; (2) a gap exists but no course is mapped → "You are below the level in <competency>. No course is linked yet — ask your manager or HR" with a link to the self-rating panel; (3) every requirement met → the tick. Same wording on the Dashboard rings.
**User Benefit:** One truth on one screen.
**Priority:** High (it is the employee's landing page).
**Recommendation:** Build now (QF30) — wording and a three-way condition, with a rendered test for each state.
**Status (5 Dec): built and verified on dev (QF30).** `lib/competency/gap-learning-state.ts` decides the empty case (no data → nothing, no requirements → nothing more, gap → named, unrated → "not measured yet", all met → the tick, and only then); `cm-gap-learning-panel.tsx` draws it. Browser as 63 and 42: **7 of 7** — 63 now reads "You are below the required level in 1 competency, and no course is linked yet — Secure Software Engineering. Ask your manager or HR…"; 42 gets no learning claim. **Not done:** the same wording on the Dashboard rings (belongs to DA2/DA3); user 42's page still stacks four separate empty boxes (DA3).

**Feature Name:** GAP23 — The Framework screen opens on a role grid that looks empty
**Current Situation:** The Competency Framework screen opens on "Role Mapping Matrix (view)". It shows "40 of 270 roles" in alphabetical order (Accountant, Accounting Executive, Advertising …) against 22 competencies, so almost every cell is "—". The roles the organisation actually uses (Full Stack Developer, Product Manager …) are off-screen. A line says the rest are not displayed. The tab strip is a horizontal scroller: at 1280 px the last tab ("Workflow & Review") is out of sight. Seen in the browser (4 Dec): `browser-before-2/A3a-…png`, `A3g-…png`.
**Problem or Gap:** The first impression is "nothing is mapped"; the people who use the screen must know to pick a department or switch tabs.
**Real-Life Example:** HR opens Competency Framework to check whether Full Stack Developer has requirements and sees a wall of dashes for roles that belong to other industries.
**Proposed Solution:** List roles in use (held by active people) first, then the rest; open on "Role Requirements" or keep the matrix but pre-filtered to roles in use; give the tab strip a visible scroll hint (UX3).
**User Benefit:** The first screen answers "what is mapped for the roles we actually have".
**Priority:** Medium.
**Recommendation:** Build inside the Framework clean-up (QF19) once the owner has answered DEC3; no new feature, a better default.

**Feature Name:** GAP24 — Archiving or restoring a competency leaves no audit trail and overwrites its review state
**Current Situation:** `CompetencyLibraryCrudController::archive()` (`:1255-1284`) sets `approve_status` to "Cancelled" (archive) or NULL (restore) and stamps `updated_by` / `updated_at`, and nothing else. Found on 5 Dec while testing QF2a: an archive followed by a restore on dev wrote **no row** to the activity log (`s_competency_activity_log`, checked by SELECT). The competency's review state before archiving (for example "Approved") is overwritten and not stored, so a restore always lands on "Not submitted" (the code's own comment says so).
**Problem or Gap:** Nobody can see who archived or restored a competency, or when, except the last-updated stamp; an Approved competency that is archived by mistake and restored has to go through approval again.
**Real-Life Example:** HR archives "Secure Software Engineering" by mistake and restores it a minute later; the audit view shows nothing, and the competency is no longer Approved.
**Proposed Solution:** Write an activity-log row for archive and restore (who, when, previous state), as the framework controller already does for its own writes; keep the previous review state in that row so a restore can return it; keep the dialog wording honest (until FO11 an archived competency still counts in gaps).
**User Benefit:** An audit trail on a destructive-looking action, and no silently lost approvals.
**Priority:** Medium.
**Recommendation:** Build inside QF2b (no new table needed if the previous state travels in the log row; if a column turns out to be needed I ask first).

**Feature Name:** GAP25 — A private note about an employee is readable by that employee
**Current Situation:** The Employee Profile has a "Notes" card ("Add private notes related to this employee competency profile"). Saving is limited to administrator, HR and reporting manager (`profile:admin,hr,manager`), but READING (`GET /competency/employee-profiles/{id}/notes`) is limited only by the "own record or HR-elevated" rule, which lets a person read the note filed about themselves (read in `EmployeeCompetencyProfileController::notes`, 5 Dec; not run, because no note exists on tenant 6 - 5 notes exist in total, tenant 1: 4, tenant 3: 1, dev = live).
**Problem or Gap:** "Private" reads as "HR-only", but the person the note is about can open it on their own screen.
**Real-Life Example:** HR writes "struggled in the last review, consider a coaching plan" on Ravi's profile; Ravi opens his own Employee Profile and reads it.
**Proposed Solution:** Decide the rule first (see the question below), then close the read: HR / admin / the people who may write it, not the subject. Under DEC22 this goes through the Role & Permissions matrix like the other new gates, admin always allowed.
**User Benefit:** A note that is private really is private; or, if the owner wants people to see it, the card says so.
**Priority:** Medium.
**Recommendation:** **Question for the owner at the gate sweep: "Should an employee be able to read HR's private note about them?"** (a product choice, not a bug I can settle). Then add one test that reads the note as the subject.

**Feature Name:** GAP26 — A space disappears after a bold phrase when the text holds an HTML entity
**Current Situation:** Next 16.2.6's compiler drops the leading space of a JSX text that comes right after an element on the same line when that text contains an HTML entity such as `&apos;` (found by comparing the page's text, the served chunk and Next's own compiler; TypeScript's transform and the same text without the entity keep the space). The self-rating paragraph on the Employee Profile and My Capability printed "your own viewof where you stand"; the line is the same at HEAD, so it was visible on the live product.
**Problem or Gap:** A small typo that no test or review would catch.
**Real-Life Example:** "This records **your own view**of where you stand."
**Proposed Solution:** Fixed in `cm-self-rating-panel.tsx` with an explicit `{' '}` and a comment. A scan of the whole front end for the shape (closing tag, space, text with an entity) found two more files outside this module: `components/ai-stack/page-examples-screen.tsx` and `components/domain/talent/performance/nine-box-grid.tsx` - **not touched**.
**User Benefit:** Correct text.
**Priority:** Low.
**Recommendation:** Done here (QF10); the two other files are for whoever owns those screens.
