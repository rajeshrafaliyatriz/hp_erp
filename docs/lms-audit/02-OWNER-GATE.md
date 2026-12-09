# LMS audit: owner gate (read this one page, then say go / no-go per line)

> **Status update, 9 Dec 2026 (night): this gate has been answered.** Your answers and what I did with each are in `06-OWNER-DECISIONS-AND-BUILD-PLAN.md`; what is built, what ran where and what still needs your word is in `00-PROGRESS.md`, `08-DB-CHANGELOG-LMS.md` and `10-GO-LIVE-CHECKLIST.md`. Everything below is the page as it stood when I stopped; the paragraph that says "no code, menu or database change has been made" was true then and is **not** true now. Nothing is committed, pushed or deployed. The register's `build_status` column shows per finding whether it is fixed in code.

Date: 2026-12-09. Work stopped here as agreed: Phases 0-2 done (all 10 screens audited from source, 3 probe files with 12 tests, both databases read, 3 research dossiers, a blind second audit), **no code, menu or database change has been made** (all database access was SELECT / SHOW; the only writes were these documents and probe files under `Docs/lms-audit/`). **263 findings** (8 P0, 47 P1, 159 P2, 49 P3) are in `01-FINDINGS-REGISTER.md` / `.csv` (ids `LMS-nnn`); evidence for every line is there and in `_evidence/`. Read this page first, the register second.

## A. Security: seven P0 bugs (eight register ids: LMS-038 and 076 are one bug) and a short P1 list I would fix first (they are bugs, not product choices)

The per-screen audits (10 screens, source only) found that the LMS trusts the browser in many places: the server often takes the user, the role or the profile from the request, or checks only that *a* token exists. Where I could, I proved it with a probe on in-memory SQLite (real code, fake data); otherwise I re-read the lines myself.

| Id | What an ordinary signed-in user (an Employee) can do today | Proof | Smallest fix |
|---|---|---|---|
| LMS-034 | Create and edit courses, if their profile merely has the *view* right on Course Builder. 8 Employee profiles hold it on both hosts = **194 active users in 6 tenants** (tenant 7: 86, tenant 3: 65, tenant 2: 40, tenants 4, 5, 8: 1 each). | **Probe**: without the right 403; with it 201 Created and 200 Updated | Two route guards ask for `@add` / `@edit`; remove Employee view on Course Builder, Governance and Administration (menus 84, 85, 76) by a migration with a before-image |
| LMS-038, 076 | Mark any colleague's enrolment completed, delete it, or **create a "completed" enrolment for a colleague** (course rules are skipped unless status is "enrolled"); mark their own completed with no lesson done | **Probe**: own 200, colleague 200, delete 200, create 200; other tenant 404 | Take the learner from the token; admin / HR path for others; drop `completed` from PUT and POST |
| LMS-137 | Set any colleague's **mandatory-training status** to Completed, one by one or in bulk, with no audit row | **Probe**: 200 and 200; other tenant 404 | Admin / HR guard, audit row |
| LMS-136 | Enrol anyone in bulk through the CSV import (the single-assign route was gated because of exactly this; import was left open) | Re-read by me: `import()` checks a token only, route has no middleware | Same guard as `store` |
| LMS-166 | Read, post and reply in **another organisation's** course discussion by guessing a course id; an admin / HR of one organisation can delete another's threads | Re-read by me: the list filters by course id only | Add the tenant condition everywhere in the five discussion methods |
| LMS-235 | An HR user can create an account with the **Administrator** profile, promote anyone to it, or reset an administrator's password and sign in as them (any profile id is accepted, even another organisation's) | Re-read by me: `user_profile_id` is `required\|integer` and inserted as sent | Check the profile belongs to the tenant and is not above the caller; block password reset for higher roles |
| LMS-236 | Creating or renaming a role to "Administrator" gives every holder administrator rights (the role name decides privilege while `role_key` is empty) | Re-read by me: `storeRole` writes the name only; `RoleKey::LEGACY_NAMES` maps the name | Set `role_key` on creation; refuse reserved names |

P1 in the same family (all re-read or reported with line numbers in the register): any employee can list a session's attendees with their emails (LMS-041); cancel a registration on another organisation's session (LMS-042); read the tenant-wide assignment register and email directory (the Assignments read routes have no guard); read any course's full content list and media URLs including drafts (Course Builder); read trainer rates and vendor contract values (Governance partners); look up any colleague's name, department and job role through the audience preview; read a colleague's enrolments through `/enrolled_courses` (LMS-039). The Roles & Permissions tab edits legacy rights tables that nothing enforces (it reports "Saved N permissions" and changes nothing).

None of these changes a screen. Each fix gets a failing test first and a mutation proof (break it, see red, restore); the list is long enough that I would do it as one slice (S0) in the order above. Until fixed the exposure is limited to staff of the tenants that hold the rights, and to their own organisation (cross-tenant reads were refused wherever I probed, except the discussions and the two session routes above).

## B. Decisions I need from you (each has my recommendation)

| # | Question | What the system does now | Options | Recommendation |
|---|---|---|---|---|
| D1 | A course is edited after people were allocated: what does an in-flight learner see? (your requirement 2.1.4, example 4) | Edited in place, no versions. Lessons added later change the denominator; lessons deleted later still count as done (a learner can finish without doing a new lesson, LMS-024); deleting a course leaves enrolments; deactivating it does not hide it from enrolled learners. | (a) keep as is; (b) full versioning; (c) in-place plus rules | **(c)**: completed records never reopen; new lessons count and the learner is told; deleted lessons stop counting; delete is blocked while enrolments are active (archive instead); a deactivated course stays visible to those already enrolled, hidden from the catalogue. |
| D2 | Does attending a session count toward completion? | Yes, but only for sessions the learner registered for; unregistered sessions count nowhere (by design, `CourseCompletion`). | keep / add a "mandatory session" flag | **Keep**; add the flag later if a course needs it. |
| D3 | How does a course without a quiz finish? | Only 4 of 55 courses with lessons (live) have a valid assessment (paper + questions + pass mark). Finishing the other 51 leaves the learner "awaiting an assessment"; the enrolment becomes completed only when a certificate is claimed (or through the unprotected PUT, LMS-038). 9 completions and 3 to 4 certificates exist in total (LMS-040). | (a) keep the block; (b) lesson-only courses complete at 100% lessons (+ registered sessions) with no certificate, certificate only when the assessment is valid; (c) assessment mandatory before a course can be published | **(b)** now, **(c)** for courses that are meant to certify. Keep the Needs-assessment tab. |
| D4 | Past data: repair or leave? | 5 (dev) / 3 (live) completed enrolments with no lesson done; 3 duplicate enrolments; 21 stale competency-map rows (dev); 44 (dev) / 40 (live) active courses with no lesson; 8 of 9 completions (live) have no `course.completed` event. | repair with a dry-run command and your go / leave | **Repair after fixes A**, dry run first, counts shown to you, nothing deleted (mark, not remove). |
| D5 | Sidebar approach | The sidebar is built from database rows; changing parents moves rights too (hiding a row wipes its rights on the next Role & Permissions save; granting an ancestor can reveal stale leaf grants). | **A** regroup in code (no row moves) / **B** re-parent rows by migration | **A**, plus a small migration for rights cleanup. Details in section C. |
| D6 | Who is the sidebar for? (your requirement: employees, managers, trainers, admins) | Employee, HR manager and Administrator profiles have LMS rights. **Managers (reporting manager, department head, executive) have none, on either host.** There is no Trainer role (trainers are a data table with 1 row). | add a Team Learning entry for managers + "My sessions" for trainers / leave | **Add**: managers get Learn + a read-only Team Learning view (their reports' allocations, progress, overdue); a trainer is a person on `lms_trainers`, shown "My sessions" in Sessions & Calendar. Needs new rights rows for the manager roles, which you must approve per tenant. |
| D7 | Hand-set status | Admins can set an assignment's status by hand (updateStatus, bulkUpdateStatus); 35 of 60 assignments disagree with the learner's enrolment (LMS-035). | keep / audited override only | **Audited override only**; one derived status shown everywhere. |
| D8 | External learning platforms (research only, nothing built) | Nothing exists in our code. Coursera dossier done (`phase2/R1-coursera-mcp-standards.md`, 17 of 26 facts verified on primary pages): Coursera and Udemy became one company on 11 May 2026 (Udemy is now a wholly owned subsidiary; checked on two outlets), so one vendor conversation covers both catalogues. Coursera documents a REST Business API (enrolment report) and an xAPI push (PROGRESSED, COMPLETED), both on the Enterprise tier (500+ users, price not published); the Claude connector is a per-user sign-in tool (search, material, role-play), **not** a server API for our LMS; no certificate field and no embed right were found. | commission one later / none | **No build now (your instruction).** If you ever want it: ask Coursera sales the 5 questions in section 5 of R1; the only documented zero-API route is a link-out course plus learner certificate upload plus admin check (design note A). Other providers (`phase2/R2-udemy-linkedin-unacademy-others.md`, 25 of 40 facts verified on primary pages): LinkedIn Learning has the best public documentation (xAPI completion within minutes, reporting API next day, LTI 1.1, AICC, no SCORM, must open in a new tab, Teams price $379.88 per seat per year for 20 or fewer seats, re-checked on LinkedIn's own pages); Udemy facts are search excerpts only (its sites refused the fetch tool); Skillsoft Percipio has REST + xAPI behind an account team; **Unacademy has no B2B or API route on any official page, and NPTEL/SWAYAM has no API** (its licence statements conflict across pages). |
| D9 | The event pipeline (LMS-031) | No event has been reacted to since 19 Oct (live) / 24 Oct (dev); 1,034 events (live) and 391 (dev) since 25 Oct have no delivery. Certificates by event, achievements, auto-assignment, gap inbox and notifications depend on it. | I cannot see the servers' cron | **Ops check on each host** (is a cron calling `schedule:run`?); then I add a "last reacted at" health row and a replay plan. |

## C. Sidebar: current tree (verified from both hosts' rows) and proposal

**Current** (`tblmenumaster_g2g`, identical on both hosts; sort order as stored):

```
LMS
 Learning:            Learning Dashboard, Learning Catalog, My Learning, My Assessment
 Training & Records:  Assignments, Sessions & Calendar, Certifications & Records, Capability Gap Inbox   (two rows share sort_order 3)
 Administration:      Course Builder, Administration & Governance
 Assessments          (competency review cycles, ratings, calibration: a Competency Management screen)
 Simulation Learning
 hidden, still in the table: "Assesment library" (typo), Skill Assessment, Career Explorer, Platform Services
Reports > LMS Report: Employee Analysis, Quiz Progress, Question wise
```
Problems measured: employee and admin entries are mixed inside the same groups; managers see nothing; "My Assessment" and "Assessments" are competency screens with names that look like course quizzes; Employee profiles see Administration, Course Builder and Governance (LMS-006); reports live in another module; one order tie; four hidden legacy rows. Usage logs cannot rank screens (30 users, 5 LMS menus recorded, last row 3 Nov: LMS-011), so the order below follows the learning workflow, and the tree test (section D) is the check.

**Proposed (Option A: regroup in sidebar code, rows and rights untouched except the cleanup):**

```
LMS
 Learn                  everyone      Learning Dashboard (renamed Overview), My Learning, Learning Catalog,
                                      Simulation Learning, My Certificates (learner tab of Certifications & Records)
 Team Learning          managers      NEW read-only view (D6)
 Training Operations    HR / L&D      Assignments, Sessions & Calendar, Certifications & Records, Course Requests (= Capability Gap Inbox)
 Course Management      authors       Course Builder
 Reports                HR / L&D      the three LMS reports (shown here, still stored under Reports)
 Administration         LMS admin     Administration & Governance
 Competency assessments (rename)      My Assessment -> "My Competency Assessment", Assessments -> "Competency Assessments"
                                      (stay where their rights are; owner may move them to Competency later)
```
Role fit: Employee sees Learn only; Manager Learn + Team Learning; Trainer Learn + Sessions (own); HR / Administrator everything. Names, icons and page titles follow one pattern (noun phrase, no "&"). Benchmark evidence for the grouping (learner space vs manager vs admin space) is in `phase2/R3-benchmark-rubric.md` (navigation study); `05-BENCHMARK-G2G.md` scores G2G on the same 40 capabilities (11 at the benchmark, 23 partial, 2 missing, 4 unknown) and lists the 20 gaps.

## D. What I could not do (need you or time)
- **Tree test** of old vs new sidebar with 5+ real staff across roles: you arrange the people; the script is `03-TREE-TEST-SCRIPT.md`.
- **Browser crawl as each role + axe**: not run (needs my own servers and a login on the dev database). The route diff, the static dead-control scan and 10 per-screen source audits cover the same ground from the code side; what an Employee actually *sees* on Course Builder and Governance is read in source, not observed.
- **Seeded-defect recall** is measured for the mechanical instruments only (3 of 3). The human-read audit was measured by the blind second auditor: **my own first pass had about 17% of the source-level issues on the three sampled screens; the per-screen auditors were added to fix that** (`04-METHOD-NOTES.md`). The per-screen findings are agent-read; I re-read the P0 and the main P1 lines myself and proved four of them (LMS-034, 038, 076, 137) with probes.

## E. Fix slices in order (after your go)
S0 security (section A, one slice, guard by guard) -> S1 one completion door and derived status (LMS-003, 004, 021, 035, 038) -> S2 course lifecycle rules (LMS-001, 005, 009, 024) -> S3 one allocation service, overdue computed, notification (LMS-023, 036, 037) -> S4 assessment backlog tooling (LMS-040) -> S5 sidebar (LMS-006..008, 010, 028) -> S6 event pipeline health (LMS-031) -> S7 UX and dead code (LMS-020..022, 026, 027, 033). Each slice: failing test, fix, mutation proof, targeted regression, evidence; local dev only; `live` read-only unless you approve each write.
