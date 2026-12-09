# Benchmark: G2G LMS against 9 platforms (requirement 2.1.5)

Inputs: `phase2/R3-benchmark-rubric.md` (40 capabilities, 9 platforms; every cell has a ledger row with URL, quote and date; 121 of 360 cells are `?` because several vendors block automated reading) and this audit's own evidence for the G2G column. Rule: a gap counts as **missing** only when 2 or more platforms score 2, or our own data shows the need.

G2G LMS scores: 2 = 11, 1 = 23, 0 = 2, ? = 4.

## Gaps: 2 or more platforms offer it as standard, G2G scores 0 or 1

| # | Area | Capability | Platforms at 2 | G2G | Why G2G scores this | Register |
|---|---|---|---|---|---|---|
| 1 | Structure and navigation | Learner and admin work in separate spaces; entries appear by role | 6 | 1 | role rights decide entries, but learner and admin entries are mixed and Employees see admin menus (LMS-006, 008) |  |
| 3 | Structure and navigation | A manager can see the learning status of their own team | 0 | 0 | no manager or team-learning screen; manager roles have no LMS menu rights (LMS-007) | LMS-007 |
| 5 | Course creation | Content can be video, document, SCORM/xAPI or external link/LTI | 3 | 1 | video, PDF, link, iframe decks; SCORM deliberately removed; no xAPI or LTI |  |
| 6 | Course creation | Courses are organised by category/tag and content is reusable across courses | 3 | 1 | subject_category and tags; reuse across courses not confirmed |  |
| 8 | Allocation and enrolment | Automatic reminders go out before the due date or when overdue | 2 | 1 | due-date sweep exists but the scheduler is stalled and 40 of 60 past-due assignments are not marked overdue (LMS-031, 036) | LMS-031, 036 |
| 9 | Allocation and enrolment | Enrolment can be automatic by rule (group, cohort, signup, job) | 3 | 1 | auto-assign by job role or competency events exists (LearningAssigner); reactors stalled (LMS-031) | LMS-031 |
| 11 | Allocation and enrolment | Bulk enrolment by upload or by sync from another system | 5 | 1 | CSV import and bulk actions exist but import writes no enrolment (LMS-023) | LMS-023 |
| 13 | Learner experience | Learner home lists assigned items with due dates | 2 | 1 | Dashboard has a Deadlines widget; not observed in a browser | browser check pending |
| 15 | Paths and programs | Ordered multi-course path with sequencing or prerequisites | 3 | 1 | prerequisites table and eligibility check exist; 0 rows; no ordered path object |  |
| 18 | Assessments | Assignment submitted by learner and graded by instructor with feedback | 5 | 0 | no learner submission and instructor grading in the corporate LMS (legacy scaffold is empty) | - |
| 19 | Assessments | Question bank with random draw | 2 | 1 | question bank exists; picker has no UI (LMS-022); random draw not confirmed | LMS-022 |
| 20 | Certification and completion | Completion rule configurable per course | 2 | 1 | pass mark and sequential unlock configurable; completion rule itself fixed (lessons + registered sessions + quiz) |  |
| 21 | Certification and completion | Certificate issued automatically on completion | 5 | 1 | certificate on quiz pass or claim; blocked for 51 of 55 courses (LMS-040) | LMS-040 |
| 23 | Certification and completion | Digital badges | 3 | 1 | 4 achievements defined, 0 awarded (LMS-004) |  |
| 25 | Corporate development | SSO plus API/HRIS provisioning | 2 | 1 | CSV user import and an SSO status record; provisioning API not confirmed |  |
| 27 | Compliance | Mandatory (assigned) vs optional learning tracked against a due date | 3 | 1 | Mandatory / Optional / Recommended with due date; overdue not computed (LMS-036) | LMS-036 |
| 29 | Compliance | Audit-ready export of completion records with timestamps | 4 | 1 | certificate register and CSV exports built in the browser |  |
| 30 | Monitoring and reporting | Admin dashboard of completion by course/group | 6 | 1 | KPI endpoints and employee-analysis report; group-level view not confirmed |  |
| 35 | Recommendations | Admin can curate or push recommendations | 2 | 1 | Gap Inbox and suggested audience let an admin curate | - |
| 40 | Role-based programs | Admin-configurable permission roles (instructor, group admin...) | 3 | 1 | profiles and rights are configurable, but no instructor, group-admin or manager role for the LMS | LMS-007 |

19 gaps by the 2-platform rule, plus **row 3 (manager team view)** by the 'own data' clause: no platform scores a full 2 on it, but 4 of 9 have a scoped manager-like role (navigation pattern 5) and your requirement names managers. Reading them:

- **Exist but do not finish the job** (rows 8, 9, 11, 13, 21, 23, 27, 29, 30): explained by the audit's findings on completion, the stalled event pipeline, the assessment backlog and client-side exports (LMS-004, 023, 031, 035, 036, 040).
- **Navigation and roles** (rows 1, 3, 40): the sidebar mixes learner and admin entries and has no manager or trainer audience (LMS-006, 007, 008).
- **True feature gaps by the rule** (rows 5, 6, 15, 18, 19, 20, 25, 35): content types beyond video, PDF and link (SCORM was removed on purpose; xAPI and LTI are not built, and external platforms are research only), reuse and categories, ordered learning paths, instructor-graded assignments, a question-bank picker, configurable completion rules, SSO / HRIS provisioning, and admin-pushed recommendations. None of these blocks the core learning lifecycle; rows 15 and 18 are the ones to weigh first.

## Where G2G is at the benchmark

| # | Capability | G2G |
|---|---|---|
| 2 | A learner has a "my learning" view distinct from a browsable catalog | 2 |
| 4 | An author builds a course as sections/lessons inside the product | 2 |
| 7 | Admin can assign a course to a user or group with a due date | 2 |
| 10 | A learner can self-enrol (optionally with key or approval) | 2 |
| 12 | Learner sees progress per course and can resume | 2 |
| 16 | Instructor-led/live session with registration and attendance | 2 |
| 17 | Quiz with several question types, attempt limit, pass mark | 2 |
| 24 | Separate sub-portals or tenants for departments/clients | 2 |
| 36 | Skills/competency framework with proficiency levels | 2 |
| 38 | Skills gap per user against a target | 2 |
| 39 | Programs tied to a job role/title and assigned from it | 2 |

G2G is strongest where learning joins competency: job-role and competency assignment, the gap inbox and the skills gap per user (rows 36-39). Only Moodle scores comparably on skills mapping; Coursera and Udemy are `1` or `?` on the pages that could be read.

## Navigation study (R3 Part B): patterns that repeat in 3 or more platforms

1. Admin space behind its own door, separate from the learner space (LinkedIn, Udemy, Coursera, TalentLMS, Moodle, Google Classroom). G2G mixes them.
2. 'My learning' separate from the catalogue (LinkedIn, Moodle, Frappe, TalentLMS, Unacademy). G2G has this.
3. Assigned items with due dates as a learner to-do (LinkedIn 'Assigned by company', Moodle Timeline, Classroom To-do). G2G's Deadlines widget is unverified in a browser.
4. A group, cohort or batch as the unit of allocation (Moodle, Frappe, Open edX, LinkedIn, Udemy, TalentLMS). G2G allocates by user, department, job role.
5. A manager-like role scoped to a slice (LinkedIn sub-admin, Udemy group admin, TalentLMS branch admin, Moodle category manager). G2G has none (LMS-007).
6. The admin landing page is an analytics overview (LinkedIn, Udemy, Coursera, Frappe). G2G's Learning Dashboard is learner-oriented.

These six drive the proposed tree in `02-OWNER-GATE.md` section C (Learn / Team Learning / Training Operations / Course Management / Reports / Administration).
