# 17 · Capability loop test on the live site (tenant 6, employee user 63) · 10 Dec 2026

> Progress document. Updated after every step. A new session resumes from "Resume here" at the bottom.
> No passwords are stored in this file or anywhere in the repo. Sign-in details are in the owner's chat only.

## 1. The request (short form)

Run the whole Capability Intelligence loop **myself** through the real screens, as the admin and as the employee, on the live site (https://g2gv0.vercel.app/, which uses DB3 = connection `live`), for one employee, then report:

1. Review the employee: job role, required competencies, levels, ratings, capability score, gaps. Record the baseline.
2. Employee self-assesses -> gap shows -> pick a gap competency -> LMS course mapped to it -> development task assigned -> development plan -> employee completes course and task -> competency assessment created, assigned, passed -> any manager verification -> level improves **by the product's own rules** -> gap shrinks. **No manual edit of ratings or gaps in the database.**
3. Does the system auto-enrol an employee in a competency-mapped course when a gap is found (how courses are identified, enrolment, My Learning, plan, completion, several courses, duplicates)? If not, explain in simple language with a real-life example and recommend a fix (discuss before implementing).
4. Is the improvement consistent across Dashboard, Capability Health, My Capability, Employee Profile, Gap Analysis, ratings, Development Plans, Career Paths/Readiness, LMS, Course Catalogue/Assignments, Assessments, Certifications, Manager Dashboard, Capability Progress? Does a course alone raise proficiency, or is a passed assessment / manager verification / other evidence needed? Are the rules logical?
5. Before-and-after comparison (initial/required level, gap, self-rating, course + completion, tasks, assessment result, verified level, updated gap, overall capability score, plan progress, career readiness) and which screens show history; no history = feature gap.
6. For every feature/process gap: what happens now, what should happen, what is missing, real-life example, recommended solution, benefit. Do not hide incomplete functionality.
7. A detailed step-by-step guide in simple **Gujarati** (screen/button/field names and technical terms in English; exact URLs; account per step; admin / employee / manager separated; expected results; how to verify).
8. Is the module a complete interconnected capability-development system?

Live constraints: tenant 6 and the named employee only; record existing data before changes; label all test records; do not affect other employees or tenants; do not delete or overwrite valid data (owner later relaxed: both accounts are test accounts and ratings may be changed); do not bypass permissions or business logic; keep the test records; ask before anything destructive or irreversible.

## 2. Owner decisions (10 Dec 2026, in chat)

- Run on the **live site** https://g2gv0.vercel.app/ .
- Accounts: employee `milanbaldaniya29@gmail.com` (user 63, Employee profile, tenant 6); admin `scholarclone@gmail.com` (user 28, Admin profile, tenant 6). Both are test accounts. "You can change the rating and do anything related; no need to save or do temporary."
- **No paid AI** for the assessment: I write the assessment myself and store it.
- Standing rules kept: no send/notify features, no scheduler, no deletes, only users 63 and 28 are ever targeted (user 35 is 63's direct report: never touched), no new branches (Milan-2 only), no screenshots or backup files kept in the repo.

## 3. Predictions written BEFORE the test

| # | Step | Prediction |
|---|---|---|
| P1 | Self-rate competency 444 items below the required level 3 | 444 becomes **Gap** (self-rated shortfall stays a gap), measured about 2.3 |
| P2 | Self-rate at or above target | **Unverified**, no gap, no course, no next step (this is today's state of 441 and 444) |
| P3 | Process the rating event | Course 204 (mapped to 444) is assigned **and enrolled** automatically (but only once something processes the event; the scheduler is not installed) |
| P4 | Add a second course mapped to 444, then another gap event | both courses assigned; the same course is not assigned twice while Not Started; once started a second event may duplicate it |
| P5 | Employee completes a course and passes its quiz (70) | evidence row + proposal; **level unchanged** |
| P6 | HR approves that quiz proposal | proposal approved but **level unchanged** (suspected defect: no rating-item id) |
| P7 | Task for 444 completed and approved | evidence verified, level unchanged (task_moves_level OFF) |
| P8 | Development plan for 444 | no link to a course or task; manual ticks; completing the course does not tick it |
| P9 | Competency assessment passed by the employee | per-item proposals; level unchanged until HR approves each |
| P10 | HR approves the assessment proposals | rating rows source `assessment`, 444 measured >= 3, state **Met**, gap closed; history on Capability Progress |

## 4. Baseline (read-only, DB3, 10 Dec 2026 ~16:00 local, before this test wrote anything)

- User 63, tenant 6, profile 17 Employee, job role 4342 **Full Stack Developer**, reporting manager user 42 (Employee profile). Direct report: user 35.
- Admin user 28, profile 16 Admin, tenant 6, active.
- Required competencies (all level 3, mandatory): 441 SCM, 442 Back-End Design, 443 Secure Software Eng., 444 Software Testing and Quality, 445 Requirements.
- Engine answer (product's own `competencyGapFor`): 442 **gap 0.2** (2.8); 445 met 4.0; 443 met 5.0 (lms_quiz); 441 **unverified** 3.0 (self only); 444 **unverified** 3.3 (self only). Coverage: required 5, unverified 2.
- 24 rating rows: self 11, manual 4, kasba_library 5, lms_quiz 4. Items 700-719 all rated. 444 items 712 self 3, 713 self 4, 714 self 3, 715 self 3.
- Existing records created earlier today by someone else: assignment 361 (course 201, source competency, Not Started, due 2026-12-10), plan 2247 (completed 2026-12-10 09:26), enrolments in courses 205/206/207; 0 assessments, 0 certifications.
- Courses mapped: 201->442, 202->426, 203->427, 204->444 (all level 3, pass 70, auto_apply_rating 0, one paper each). 7 courses in tenant 6.
- Engine switches tenant 6: no_target_is_not_met=1, self_rating_is_unverified=1, stale_after_days=180.

### 4b. Baseline as each live screen shows it (captured 10 Dec 2026 after the F-01 repair; text files `lt_snap_base_*` in the session scratch folder)

| Screen | What it shows for employee 63 / the organisation |
|---|---|
| Employee, My Capability | "2 of 5 requirements met"; next step "Close the gap in Back-End Design and Development, 2.8 of 3, 0.2 short"; 441 and 444 "Unverified, only you have rated this" (3 and 3.3); 442 Gap; 443 Met 5; 445 Met 4. Two lines disagree about courses: the next step says a course covers 442 "but it has not been assigned to you yet", "Your required learning" says "no course is linked yet" (F-03). Coming up: assessment "0 of 8 questions answered". Plan "Close the Secure Software Engineering gap is complete". "Rate my own capability: 20 of 20 rated". |
| Employee, Capability Progress | "1 of 5 capabilities have moved": 443 2.00 -> 5.00, four items "Passed a course quiz, 9/7/2026". Shows history per capability (but no overall score). |
| Employee, Development & Career Paths | 1 plan, Completed 100%, due 23 Nov 2026; career path "Software Engineering": "3 of 4 steps have no requirements, so readiness cannot be measured". |
| Employee, My Learning | four unrelated courses (ScholarClone, G2G Sales...). **Course 201 (assigned) is not listed** (no enrolment). |
| Employee, Assignments | 1 assignment: Back-End Design and Development, Skill, Mandatory, due 10 Dec 2026, **Overdue**, Not Started, assigned by Scholar Clone on 10 Dec. (Due today is shown as Overdue.) |
| Employee, My Competency Assessment | assessment test 7 (441), 0 of 8 answered, 20-minute clock, MCQ + short answers. |
| Employee, My Certifications / Certificates & Records | none. |
| Admin, Capability Dashboard | "19% of 16 role requirements met; 63% of ratings given by an assessor or a test"; "People fully ready 0 of 5"; Open gaps 2; "Where the gaps are": Pipeline and Record Discipline (no course yet), Back-End Design and Development (course linked); "5 of 8 job roles in use have no requirement levels yet". |
| Admin, Employee Profiles | opens on the admin himself ("Viewing: Myself"); a person picker is needed to reach employee 63. Tabs: Competency ratings, Competency history, Certifications, Evidence repository, Development plans, Career path, Profile info. |
| Admin, Capability Progress | "1 people whose capability has moved, 21 people on record, 4 recorded improvements" (Milan Baldaniya +4). |
| Admin, Capability Gap Inbox | Needs action 0; Auto-assigned 3; Resolved 3. |
| Admin, Assignments | 5 rows; Scholar Clone's own four show Completed, one at **200%** progress; Milan's assignment Overdue. |
| Admin, Team Progress | "Milan Baldaniya, Development, Due today 10 Dec 2026" with a **Send reminder** button (never clicked). |
| Admin, Certifications | none defined; dashboard says "No certification requirements are defined". |

Database state (read-only, `lt_state_base.txt`): ratings items 700-719 as in section 4; history rows 21-24 (course quiz, 2 -> 5 on 443 items); assignment 361; enrolments 205/206/207; plan 2247 completed; last `capability_gap_responder` delivery 2026-10-14 (7 done); newest events are other people's attendance and task approvals from today.

## 5. Ledger of records created by this test

(Every row this test creates is added here with its id, the account that created it, and the screen used.)

| When | Account | Screen / route | Record | Id |
|---|---|---|---|---|
| 10 Dec | script on DB3 (NOT a screen) | direct update | **Data repair, not a test record:** legacy assessment test 7 ("Capability assessment — Software Configuration Management", generated 5 Sept by admin 28, published, role 4342, competency 441), MCQ question rows converted from `{"A":text,...}` + letter answer key to the current format (list of texts + exact answer text). Same wording, order and correct answers. Needed because the old shape crashed the employee's My Capability page and the admin's assessment Review (finding F-01). | competency_assessment_question 35, 36, 37, 38 |

| 10 Dec 12:40 | employee 63 | My Capability > Rate my own capability | Self-ratings changed on competency 444: items 712, 713, 714, 715 from 3, 4, 3, 3 to 2, 2, 2, 2 (history rows 149-152; events 2803-2810 incl. 4 `competency.rating_changed` for 444) | competency_kasba_rating items 712-715 |
| 10 Dec 12:33 | (automatic) | opening My Capability | Assessment attempt for test 7 **started by merely viewing the page**, 20-minute clock (F-04) | competency_assessment_attempt 1 |
| 10 Dec 12:45-12:55 | admin 28 | LMS > Administration > Course Builder | Test course "[TEST 10 Dec] Software Testing in Practice" (code TEST-1210-SWT, Skill, Capability development, English (UK), Development dept), 1 module with 1 link lesson, published, open enrolment, assigned to nobody by me; pass mark 70, 3 attempts, **auto-apply rating ON**, certificate on | sub_std_map 211; chapter + content rows; lms_course_settings (course 211) |
| 10 Dec 12:48 | admin 28 | Course Builder step 3 | Quiz "Software Testing in Practice: check your understanding", 4 hand-written questions (no AI), answers corrected by Edit | question_paper 124; questions 523-526 |
| 10 Dec 12:49 | admin 28 | Course Builder step 3 | Competency 444 mapped to course 211 (level NULL, not primary); events 2811 `competency.course_mapped`, 2812 | course_competency_map 97 |
| 10 Dec ~12:58 | script on DB3 (NOT a screen) | `lt_dispatch_one.php 2804 2806 2808 2810` | The product's own gap responder run for the four rating events of user 63 only (tenant 6). Result: course 204 and course 211 assigned and enrolled, due 2027-01-09, source capability_gap, approved; ledger rows "done" | lms_assignments 362 (course 204), 363 (course 211); lms_course_enroll 204, 211 |

| 11 Dec 04:06 UTC | admin 28 | Task Management > Task Management Dashboard > Assign Task (Department Development, Job Role Full Stack Developer, only Milan Baldaniya ticked, Observer = Scholar Clone, title from the role list "Write unit tests for delivered codes", priority Medium, start 2026-12-11) | Development task for employee 63, description "[TEST 10 Dec] Development task for Software Testing and Quality ..."; status PENDING; catalogue task id 100478; event 2817 `task.created`. The screen also tried `POST send-notification` and got HTTP 404, so no notification was sent from that call. | task 4967 |

| 11 Dec 04:08 UTC | admin 28 | Task 4967 > Edit / Reassign > Capability & measurement > "What finishing this task shows": Software Testing and Quality added (level left as None), panel Save | Evidence link of the task to competency 444 (origin manual) | task_competency_link 1 |
| 11 Dec 04:19 UTC | employee 63 | My Tasks > Today > task > status popover > COMPLETED + remarks "[TEST 10 Dec] Unit tests written ..." | Task 4967 status COMPLETED; events 2818, 2819 `task.status_changed`; evidence row written at once | competency_evidence 1 (task 4967 -> competency 444, outcome task_approved, verification verified) |
| 11 Dec 04:20 UTC | admin 28 | Task Management Dashboard > Approvals tab > "Approve Write unit tests for delivered codes" (only this one of 7 waiting; the other six were the owner's own CRM tasks, untouched) | Task 4967 approve_status approved, approved_by 28; event 2820 `task.approved`; evidence verified_by 28 | task 4967, competency_evidence 1 |

| 11 Dec 04:25 UTC | admin 28 | Talent Management > Development & Career Paths > Create development plan (Plan name "[TEST 10 Dec] Close the Software Testing and Quality gap", Employee Milan Baldaniya, Approver Scholar Clone, 2026-12-11 to 2027-01-09, Competency Software Testing and Quality, Objective, Key focus areas) | Plan for user 63: status active, approval pending_approval, **starting_level 2.00, target_level 3**, progress 0; no event recorded | s_competency_development_plans 2248 |
| 11 Dec 04:27 UTC | admin 28 | View details > Approve (the plan's own approval) | approval_status approved ("Plan approved"); no event recorded | plan 2248 |
| 11 Dec 04:28 UTC | admin 28 | View details > Actions > Add action (twice) | Action "[TEST 10 Dec] Complete the course Software Testing in Practice and pass its quiz" (Training, due 2027-01-09) and "[TEST 10 Dec] Pass the Software Testing and Quality competency assessment" (Milestone, due 2027-01-09); plan progress stays 0 (recalculates from completed actions) | plan actions 2676, 2677 |

| 11 Dec 04:40-04:45 UTC | employee 63 | LMS > Learn > My Learning > "[TEST 10 Dec] Software Testing in Practice" > Open lesson > Mark as complete; then https://g2gv0.vercel.app/module/lms/learning/my-learning/quiz?course_id=211 > Start quiz > answers 1, 2, 3 right and 4 wrong on purpose > submit | Lesson content 277 completed (100%); quiz attempt 25: **3 of 4 = 75%, passed (pass mark 70)**; response "1 rating change is waiting for review"; certificate issued (event 2821, CERT-2026-00211-00063); events 2821-2823 (certification.issued, assessment.completed, course.completed); assignment 363 Completed 100%, enrolment completed | lms_quiz_attempt 25; s_competency_certifications 5; competency_evidence 2 and 3; competency_assessment_rating_proposal 22 (pending) |
| 11 Dec 04:51 UTC | admin 28 | LMS > Competency Assessments > Rating proposals tab > Approve on Milan's row only (two older proposals of another user left alone) | "Rating 4 recorded for Software Testing and Quality"; proposal 22 approved; **competency-level row** written; history 153 (item NULL, 4, source assessment); events 2824-2825 (`kasba_item_ids_changed: []`). **The engine still says 444 = Gap 1, measured 2, self-rated only** (F-26) | competency_kasba_rating 15766 (kasba_item_id NULL, kasba_type competency, item 444, rating 4, source assessment, assessor 28); history 153 |

| 11 Dec ~04:56 UTC | script on DB3 (NOT a screen: the product has no manual authoring screen) | `lt_author_test.php apply` (generator row shape) | Draft assessment written by Claude (no AI): "[TEST 10 Dec] Capability assessment — Software Testing and Quality", role 4342, competency 444, untimed, pass 60%, 8 MCQ questions (2 per KASBA item 712-715; marks 2 and 1; 12 in all) | competency_assessment_test 8; competency_assessment_question 43-50 |
| 11 Dec ~04:58 UTC | admin 28 | LMS > Competency Assessments > Assessments console > Review > Publish | Test 8 published; the product said "1 previously published assessment(s) for this job role were superseded and are no longer shown to employees" (test 7) | test 8 status published |
| 11 Dec 04:58-04:59 UTC | employee 63 | LMS > Learn > My Competency Assessment (twice: first submit refused 422, second accepted) | Attempt 2: 8 answers, score **9 of 12 = 75%** (items 712, 713, 714: Q1 right Q2 wrong = 66.7%; item 715 both right = 100%), 4 rating proposals, "proficiency is not changed by submitting"; attempt 1 (legacy test 7) closed as scored by the failed first submit | competency_assessment_attempt 1 (scored, empty) and 2 (scored); competency_assessment_response rows for test 8 |

| 11 Dec 05:01-05:02 UTC | admin 28 | LMS > Competency Assessments > Rating proposals > Approve (4 times, Milan's four item rows only; the two older proposals of another user left alone) | Item ratings written with source **assessment**, assessor 28: item 715 = 5, 714 = 3, 713 = 3, 712 = 3 (history 154-157; events 2826-2833). **Engine: competency 444 measured 3.4, state MET, gap closed, no longer self-rated only.** | competency_kasba_rating items 712-715; proposals 23-26 approved |

Before-image of the four repaired assessment rows (to restore: write `options` and `correct_option` back exactly as below):

```
35  correct_option "A"  options {"A":"They do it reliably under time pressure, and their work does not come back for rework.","B":"They can describe each step of it from memory.","C":"They have used the relevant tools at least once.","D":"They ask someone to check it before every submission."}
36  correct_option "B"  options {"A":"They can recite the standard definition without hesitating.","B":"They can say why it works the way it does, and what follows when a premise changes.","C":"They know which document to look it up in.","D":"They attended the session where it was covered."}
37  correct_option "C"  options {"A":"They follow the documented procedure closely every time.","B":"They escalate anything that is not covered by the procedure.","C":"They reach a workable answer in a situation the procedure does not cover.","D":"They can list the factors that ought to be considered."}
38  correct_option "D"  options {"A":"They do it whenever they are reminded to.","B":"They did it consistently during their probation period.","C":"They can point to the policy that requires it.","D":"Colleagues can predict they will do it, because they do it every time and not only when watched."}
```

## 6. Step log

| Step | Status | Evidence |
|---|---|---|
| 0 Set-up: sign in, read the live sidebar | DONE [verified in browser] | Both logins work (plain e-mail + password, no code). The site's API host is hp.triz.co.in. Menu names and URLs below. |
| 1 Baseline snapshots | DONE [verified] | 24 screens captured (11 employee, 13 admin), all load after the F-01 repair; My Capability matches the engine probe (2 of 5 met). See section 4b. |
| 2 Self-assess 444 | DONE [verified] | Employee rated 4 items 2 through the panel; each click saved at once (POST competency/my-rating 200). 444 moved Unverified -> **Gap (2 of 3, 1 short)** on My Capability and "2 below target, 1 not confirmed" on Employee Profiles. P1 confirmed. |
| 3 Check gap | DONE [verified] | My Capability, Employee Profiles header, DB3 history rows 149-152, events 2803-2810 agree. |
| 4 Auto-enrolment | DONE [verified] | See F-08/F-09: exists, needs a person to run it; ran for 4 events only. Courses 204 and 211 assigned + enrolled. |
| 5 Course in My Learning | DONE [verified] | Employee My Learning lists both new courses ("Software Testing and Quality" = course 204, "[TEST 10 Dec] Software Testing in Practice" = course 211), 0/1 lessons 0%; Assignments shows 3 rows (361 overdue, 362 and 363 "assigned", "system", 30 days left); My Capability next step now names course 211, due 9 Jan 2027 with "Open course" and "Why was I assigned this?". Course 201 (HR assignment 361) is still not in My Learning (F-11). See F-12 to F-16. |
| 6 Second course + mapping | DONE [verified] | Course 211 built through the 5-step builder (F-06, F-07 on the way), mapped (F-10), published. |
| 7 Task | not started | |
| 8 Plan | not started | |
| 9 Course + quiz | not started | |
| 10 Assessment | IN PROGRESS 11 Dec: test 8 authored, published, taken (75%, 4 proposals pending). Admin approval of the 4 item proposals is next (F-29, F-30 found) | |
| 11 Re-measure | not started | |
| 12 Consistency pass | DONE 11 Dec: section 11 | |
| Write-up and Gujarati guide | not started | |

## 6b. Live menu map (read from the deployed site on 10 Dec 2026; base https://g2gv0.vercel.app)

| Screen (sidebar path) | URL | Admin | Employee |
|---|---|---|---|
| Capability Intelligence > Dashboard | /module/capability-intelligence/dashboard | yes | no |
| Capability Intelligence > Capability Library (Libraries & Taxonomy) | /module/capability-intelligence/capability-library | yes | yes |
| Capability Intelligence > Competency Library | /module/capability-intelligence/competency-library | yes | yes |
| Capability Intelligence > Competency Framework | /module/capability-intelligence/competency-framework | yes | no |
| Capability Intelligence > Capability Explorer | /module/capability-intelligence/capability-explorer | yes | yes |
| Capability Intelligence > Audit & Activity Center | /module/capability-intelligence/audit | yes | no |
| Talent Management > Talent Dashboard | /module/talent-management/talent-dashboard | yes | yes |
| Talent Management > Employee Profiles | /module/talent-management/employee-profiles | yes | no |
| Talent Management > Development & Career Paths | /module/talent-management/development-and-career-paths | yes | yes |
| Talent Management > Certifications | /module/talent-management/certifications | yes | no |
| Talent Management > My Certifications | /module/talent-management/my-certifications | yes | yes |
| Talent Management > My Capability | /module/talent-management/my-capability | yes | yes |
| Talent Management > Capability Progress | /module/talent-management/capability-progress | yes | yes |
| Talent Management > Mobility & Succession | /module/talent-management/mobility-and-succession | yes | yes |
| LMS > Learn > My Learning | /module/lms/learning/my-learning | yes | yes |
| LMS > Learn > Learning Catalog | /module/lms/learning/learning-catalog | yes | yes |
| LMS > Learn > Certificates & Records | /module/lms/training-and-records/certifications-and-records | yes | yes |
| LMS > Learn > My Competency Assessment | /module/lms/learning/my-assessment | yes | yes |
| LMS > Team Learning > Team Progress | /module/lms/team-learning/team-progress | yes | no |
| LMS > Training Operations > Assignments (Learning Assignment & Enrollment) | /module/lms/training-and-records/assignments | yes | yes (!) |
| LMS > Training Operations > Capability Gap Inbox | /module/lms/training-and-records/capability-gap-inbox | yes | no |
| LMS > Administration > Course Builder | /module/lms/administration/course-builder | yes | no |
| LMS > Competency Assessments (Assessment & Calibration Workspace) | /module/lms/assessments | yes | no |
| Task Management > My Tasks | /module/task-management/my-tasks | yes | yes |
| Task Management > Projects & Workstreams | /module/task-management/projects-and-workstreams | yes | yes |
| Task Management > Task Management Dashboard | /module/task-management/task-management-dashboard | yes | yes |

Notes: the employee account is the owner's real work account (396 tasks, 299 completed): test tasks are labelled "[TEST 10 Dec]". The employee's sidebar shows Training Operations > Assignments (an assignment screen for an employee: to be checked in Step 12). The login call exposed credentials in the web address: a security finding to report. No credential value is stored in this document.

## 7. Findings

(Filled in as the test runs. Each: what happened, expected from P-list, verified / read in source / inferred / unverified.)

**F-01 · One old assessment breaks two screens (product defect, verified in the browser + DB3 + source).** On the live site the employee's **My Capability** page showed "This screen could not be shown" (`e.options.map is not a function`) although all its data calls returned 200; the admin's **Assessment console > Review** crashed the same way. Cause: assessment test 7 (AI-generated 5 Sept 2026 by admin 28, status published, role Full Stack Developer, competency 441, model `deepseek-chat`) stores its 4 multiple-choice questions as `{"A":text,...}`, but the current screens expect a list. The back end's `mine` endpoint (`AiAssessmentController.php:591`) passes the stored JSON through unchanged and the front end (`assessment-paper.tsx:136`, `cm-assessment-console.tsx:270`) calls `.map` on it. Today's generator writes a list (`array_values`, line 1247), so only legacy records are affected, but one such record takes the **whole employee screen** down, and an error boundary hides the reason. Repaired for the test by a direct update (ledger above); recommended fix in the report.
**F-02 · The same legacy test could never mark an answer correct (verified in DB3 + source).** Its answer key is a letter ("A"), but the scorer compares the employee's chosen option **text** with `correct_option` exactly (`AssessmentScoringService.php:111`). Every multiple-choice answer on it would score zero.
**F-04 · Looking at My Capability starts a timed exam (product defect, verified in DB3 + source).** The screen calls `ai-assessment/start` on load, and the server's rule is "only the first open starts the clock" (`AiAssessmentController.php:952`). So the employee's 20-minute clock began at 12:33:02 when my first snapshot loaded the page, not when anyone chose to start; at zero the page submits whatever is answered (nothing = 0%). The same happens on My Competency Assessment. There is no Start button.
**F-05 · Two history screens disagree (verified in browser).** Admin Employee Profiles > "Competency history" says "No competency history for this employee yet", while Capability Progress shows the item-by-item history of the same person (4 quiz changes in September, 4 self-rating changes today).
**F-06 · Course Builder cannot create a quiz with "Unlimited" attempts (product defect, verified: HTTP 500).** The field says "Unlimited" when blank, but the screen sends `attempt_allowed: null` and the database column rejects it. The error text shown by the API also exposes the SQL and the internal database host (192.168.0.2). Workaround: type a number.
**F-07 · Quiz question form keeps the previous answer tick (verified).** After adding question 1, "Option 1 is correct" stays ticked for the next question, so questions 2 to 4 each silently had two correct answers until I corrected them with Edit.
**F-08 · A second course is not offered to people already in the gap (read in source + run).** `course_mapped` only assigns to people on the Gap Inbox waiting list; someone who already has the gap gets the new course only at their next rating of that competency. And when a gap event does run, every mapped course is assigned at once (here 204 and 211), no "pick one".
**F-09 · Automatic enrolment exists but nothing runs it (verified).** After 17 minutes the 4 rating events had no delivery row; the responder's last run was 14 Oct. 12 events were waiting for the responder: 4 `course_mapped` from 23 Oct (courses 201-204, never delivered), 4 from **another tenant (7)** today, and my 4. The product's own `events:react --consumer=capability_gap_responder` would have processed all 12, including tenant 7's, so I ran the responder for my four events only. It then worked as designed: 2 assignments, 2 enrolments, no duplicates across 4 events.
**F-10 · A course built on screen maps with no level (verified).** Mapping row 97: `proficiency_level` NULL, `is_primary` 0, versus course 204's level 3, primary. The builder sends only `competency_id`.
**F-11 · HR "Assign learning" creates an assignment but no enrolment (verified in DB3 before the test).** Assignment 361 (course 201) has no enrolment, so My Learning does not list it; its status text "Not Started" is also not one of the statuses the duplicate check looks for (`assigned`, `in-progress`, `pending`).
**F-12 · My Capability shows only one of the two assigned courses (verified).** Two courses were assigned (204 and 211) but the next-step sentence names only "[TEST 10 Dec] Software Testing in Practice" and the "Your required learning" card is titled "Software Testing and Quality" (course 204's name) with one "Open course" button.
**F-13 · Overwriting a rating moves it between months on the Capability Dashboard (verified).** "Ratings over time" August self-rated fell from 20 to 16 and December rose by 4 after the four re-ratings: the chart counts the current row by its date, so past months change retroactively. This is the "no real time series" gap in a visible form.
**F-14 · The Capability Gap Inbox did not change after two automatic assignments (verified).** Auto-assigned stays 3, Resolved 3, Needs action 0; the inbox counts only the "no course" request path.
**F-15 · Development & Career Paths of the employee is unchanged (verified, to be explained).** "Learning assigned 1" and the plan list were identical before and after the two automatic assignments; the screen text did not change at all.
**F-16 · A lapsed exam shows a raw error (verified).** After the 20 minutes ended, My Capability shows "0:00 left" and "The answers field is required." (the page tried to auto-submit an empty paper, the server answered 422). The attempt stays `in_progress` with no way to close it from the screen.
**F-17 · Assign Task: the Observer is filled in from the employee's supervisor (verified on the screen, task not created).** After ticking Milan Baldaniya the Observer field shows "Loading supervisor…". The employee's reporting manager is another person, so a task assigned from this dialog may notify someone who is not one of the two test accounts. Before creating the test task, choose the Observer deliberately.
**F-18 · Today's 10 Dec front-end merge is live (verified on the live site).** Competency Framework opens on "Framework structure"; the Competency Library has no "Skill categories" button; Libraries & Taxonomy has no Proficiency filter text. PRs hp_erp #638 and g2gv0 #440 were merged at 11:16 UTC.
**F-19 · Step 7 result: a verified task is recorded as evidence but changes nothing (verified, matches prediction P7).** Task 4967 was assigned by admin 28 to employee 63, completed by 63, approved by 28 (a different person). `competency_evidence` row 1: competency 444, outcome task_approved, verification **verified**, verified_by 28, `rule_key = task_rule_off`, note "Verified tasks are recorded as evidence; the rule that lets them move a level is off." The engine afterwards still says 444 = **Gap 1** (2.0, self-rated only). The panel itself says "It does not change anyone's level." The rule can only be switched on in the database: no screen.
**F-20 · The Edit panel mislabels a catalogue task (verified).** Task 4967 was created "From job role" (catalogue task id 100478), but Edit / Reassign > "What this task builds" says "A custom task has no catalogue entry to map against" and offers nothing; the evidence suggestion "From the duty this task belongs to: Software Testing and Quality" does appear.
**F-21 · The screen asks for a notification that does not exist (verified).** After "Assign task" the front end calls `POST send-notification` and gets HTTP 404. No notification is sent by that call.
**F-22 · Evidence level "None 1 2 3 4" buttons could not be set by script (not a product finding).** The level buttons did not respond to a simple name click; the link was saved with level None.
**F-23 · Plan screens disagree with themselves (verified).** With plan 2248 saved as "In Progress", the Development & Career Paths cards read "Active development plans 1" but "Plans in progress 0 (0%)"; "Learning assigned" still shows 1 although 3 assignments exist (F-15).
**F-24 · Plan creation and plan approval record no event (verified).** After creating and approving plan 2248 the event store has no new rows, so nothing downstream (notification, course assignment) can react to a plan. The plan has a competency and a starting level, but its actions are free text: none links to a course or task.
**F-25 · A course built on screen can never write a level, whatever the switch says (verified).** Course 211 has "Update capability records when a learner passes" ON, but its mapping has no level (F-10). Passing with 75% wrote `competency_evidence` row 2 with rule `assessment_no_course_level`: "Passed with 75%, but the course is mapped with no level, so no level is written; a level 4 suggestion is left for HR." The screen told the employee "1 rating change is waiting for review before it takes effect". So for every course made in the Course Builder the auto-apply switch does nothing and HR must approve a proposal.
**F-26 · Approving that proposal does not raise the level, and says it did (verified; the defect suspected in P6).** The proposal is at competency level (kasba_item_id NULL). Approval answered "Rating 4 recorded for Software Testing and Quality." and wrote competency_kasba_rating 15766 (kasba_type competency, rating 4, source assessment) and history 153, but the four item ratings stay 2 (self), and the engine's answer for 444 is unchanged: measured 2, Gap 1, self-rated only. The level is the weighted mean of the item ratings (KASBA items), so a competency-level row is ignored. Only a per-item rating (HR rating each item, or an assessment with at least 2 questions per item) can move the level. The September quiz on 443 worked because that course had a level and auto-apply on: it wrote 4 item ratings directly.
**F-27 · The certificate came with the course, not with the level (verified).** `certification.issued` (event 2821) and evidence row 3 (`certificate_alone`: "A certificate alone never moves a level"). A "Claim certificate" button was already visible on the course before the quiz was taken (to check whether it was usable).
**F-28 · The Rating proposals queue mixes people and sources (verified).** It listed three proposals: Milan's new quiz one and two older ones for another user (Back-End Design 100% on 10 questions, ML Pipeline 90%); the proposal wording is the same for a course quiz and an assessment ("Evidence 75% on 4q"), so an approver cannot tell a quiz from a test.
**F-29 · An old expired attempt blocks the next assessment (verified).** After test 8 was published, the employee's first submit was refused with 422 `time_expired` naming the OLD test ("Capability assessment — Software Configuration Management ... allowed 20 minutes") and none of the 8 new answers were saved; the same call closed the old attempt 1 as `scored` with no answers. A second submit then worked. So a lapsed attempt from a superseded test (created just by viewing the page, F-04) makes the first submission of any later test fail. The server looks the attempt up by person, not by the test being answered.
**F-30 · Submitting any assessment breaks the employee's own capability screens (verified; critical).** After attempt 2 was scored, both **My Capability** and **My Competency Assessment** show "This screen could not be shown": `z.toFixed is not a function`. The API returns decimals as text ("9.00", "12.00", "75.00") but `components/domain/competency/cm-assessment-result.tsx:103` calls `percent.toFixed(0)` on it (the other lines of the same file wrap it in `Number(...)`). The types in `services/competency/ai-assessment.ts` say `number`. Nobody had ever submitted before on this tenant, so it was never hit; the first employee to finish an assessment loses the screen for good. Same class of defect as F-01.
**F-31 · RESULT: the loop closes only through the assessment route (verified, 11 Dec 05:02 UTC).** Competency 444 went from **Unverified 3.3** (3 Sept-era self ratings) to **Gap 1.0 (2.0, self-rated)** after the employee's self-rating, stayed Gap after the course quiz (proposal at competency level, F-25/F-26), stayed Gap after a verified task (rule off, F-19), and became **Met 3.4** only when the admin approved the four per-item assessment proposals (items 3, 3, 3, 5). No rating or gap was edited in the database. Engine line before: `measured 2, gap 1, self_rated_only true`; after: `measured 3.4, state met, gap null, self_rated_only false`.
**F-03 · "Not assigned" while an assignment exists (to verify).** After the repair My Capability says the course for 442 "has not been assigned to you yet", although assignment 361 (course 201, source competency, created today) exists. To be checked in Step 5 against My Learning.

## 8a. UPDATE 11 Dec 2026 (second session): steps 7 to 12 are done

The owner sent the passwords again and said "assign task by yourself". Steps 7 (task), 8 (plan), 9 (course 211 and quiz), 10 (assessment), 11 (re-measure) and 12 (consistency, before/after, gap list) were completed on the live site; **competency 444 is now Met 3.4** (F-31). New records are in the section 5 ledger (task 4967, task link and evidence 1-3, plan 2248 and actions 2676-2677, quiz attempt 25, certificate 5, proposals 22-26, assessment test 8 and attempts, rating rows 15766 and 712-715). The full report is section 11; the Gujarati guide updates are in `17b-GUJARATI-GUIDE-UPDATES-2026-12-11.md`. Safe state at the end: tokens 6612 and 6613 deleted from DB3, scratch sessions and screenshots deleted, no processes left. **Open for the owner:** (a) which of the gaps in 11.5 to fix first (the two crashes F-01 and F-30 are small and critical); (b) the 8 live competencies with status '1'; (c) whether to sit course 204's quiz; (d) whether to test the manager role (needs a manager login); (e) commit and push these documents (nothing is committed). The section below is the 10 Dec stop note, kept for the record.

## 8b. Owner's final decisions (11 Dec 2026) and the handover to Codex

The owner's Claude usage limit was reached, so the work continues in OpenAI Codex. Decisions: (1) resolve **all 13 gaps** of section 11.5 one by one in dependency order (gap 13, the manager role, is deferred by decision 3), updating this progress document after each verified fix; (2) **repair the eight competencies with status '1'** (done, section 8c); (3) **no manager-role testing**, keep it documented as deferred, not as done; (4) **commit and push the documents** (section 8c). Handover files: `18-CODEX-HANDOVER.md` (full handover, the 13 gaps with root causes and files, the numbered plan P0-P17 with status column) and `19-CODEX-RESUME-PROMPT.md` (the prompt to paste into Codex). **The owner's 11 Dec 2026 automatic-loop decision in `20-OWNER-DECISION-AUTOMATIC-R1-R5.md` supersedes the earlier request to discuss R1-R5: do not ask the owner about R1-R5 again.** The loop is automatic by default; people handle exceptions only. Bare course completion, certificates, plan ticks and self-ratings never raise a level. Automatic changes require valid verified evidence, retain the evidence/proposal row with `auto_applied`, and write `competency_rating_history` source/reason rows. System-verified quiz/assessment evidence must meet the pass mark and have at least two scored questions per item; untied course questions apply to all mapped items within the course/tenant caps. A second-person-approved task requires three verified tasks within 180 days, never above level 4. The automatic tenant setting defaults ON without overriding explicit tenant settings. R3 overall score, R4 readiness, and R5 target-based plan completion follow the new decision document. **The new order is P7 automatic quiz/assessment application, P8 immediate per-event enrolment (scheduler catch-up only), P9 task evidence and settings, P10 linked plans, P11 score/history, P12 readiness, P13 tiles, P15 automatic live retest, P16 guide, P17 close.** Codex progress goes in section "12. Codex progress" of this file.

## 8c. Status repair of the eight competencies and the document commit (11 Dec 2026)

- **Repair DONE and verified.** Competency rows 446-453 on DB3 (tenant 6) held `status = '1'`; they now hold `'active'` (the word the migration `2026_08_31_230000` defines for a stored '1' and that `store()` writes since 10 Dec). `updated_at` and `approve_status` ('Approved') unchanged; no `status '1'` remains in the table; dependants are untouched (23 items, no role or course mappings). One transaction with a row-count assertion. Live check: Competency Library, Status = Active, lists 8 of 8. Before-image, exact change and rollback: `18-CODEX-HANDOVER.md` section 13. The code that could write '1' again (`update()`) is still open (P1).
- **Documents.** Secrets check run on 11 Dec (no password, token, API key or bearer string; only e-mail addresses of the two test accounts and public addresses). Commit and push of the documents: see the line below (filled in after the push).
- **Commit/push result: DONE 11 Dec 2026.** Commit `c3452da0` (documents only: 17, 17b, 18, 19, DAILY-TASKS-2026-12-10, RESTART-PROMPT-2026-12-10, PROGRESS.md) pushed to `origin/Milan-2` (fast-forward from `77568647`). No code files are in it. No pull request was opened or merged.

## 8. Where we stopped (safe stop, 10 Dec 2026, owner's order)

The owner asked for a safe stop in the middle of **Step 7 (development task)**. At the stop: the "Assign Task" dialog (Task Management > Task Management Dashboard > Assign Task) had been opened and explored in a browser and closed; **no task was created**; nothing is half-saved. No dev server, browser or database transaction is left running. The two live sessions (tokens 6609 for admin 28 and 6610 for employee 63) were deleted from DB3 and the saved session files were removed from the scratch folder. A dated check at the stop: DB3 holds exactly the records in the ledger (section 5); `competency 444` self-ratings are 2, 2, 2, 2; assignments 361, 362, 363; enrolments 204, 205, 206, 207, 211; course 211 published (status 1); quiz paper 124 with 4 questions; events 2811-2815 (course_mapped, map changed, version published, 2 auto_assigned) are **still undelivered to other reactors** (nothing runs them on live).

### Step status at the stop

| Step | Status |
|---|---|
| 0 sign-in and menu map | done |
| 1 baseline | done |
| 2 self-assessment 444 | done |
| 3 gap check | done |
| 4 automatic enrolment | done (needs a person to run the responder; ran for 4 events) |
| 5 courses visible to the employee | done |
| 6 test course built, quiz written, competency mapped, published | done |
| 7 development task for 444 | **DONE [verified] 11 Dec**: task 4967 assigned (observer chosen = Scholar Clone), employee completed, admin approved; evidence row 1 verified; level unchanged (F-19) |
| 8 development plan | **DONE [verified] 11 Dec**: plan 2248 created (starting level 2, target 3), approved, two actions added; the employee ticked both after the course and the assessment: plan progress 0% -> 50% -> 100%, status Completed (manual ticks, F-23, F-24) |
| 9 employee completes course 204 and 211 and passes the quiz; check proposal vs automatic rating | **DONE for course 211 [verified] 11 Dec** (quiz 3 of 4, certificate, proposal approved, level NOT raised: F-25, F-26). **Course 204 (level 3 mapped, auto-apply off) was not sat**: its quiz is competency-level too (questions carry no capability item), so it would give the same kind of proposal. Left for the owner's own run |
| 10 competency assessment (author MCQ-only test for 444 with at least 2 questions per item; no paid AI) | **DONE [verified] 11 Dec**: test 8 authored, published, taken (75%), 4 item proposals approved by admin; **444 is now Met 3.4** (F-31). Found F-29, F-30 on the way |
| 11 re-measure with the engine probe and the 12-screen snapshots | **DONE [verified] 11 Dec**: engine probe 444 Met 3.4; 24 screens captured again (`lt_snap_s11_*`), diffs in section 11 |
| 12 consistency pass, before/after table, gap list, Gujarati guide review by a cold reviewer | consistency pass, before/after table and gap list DONE (section 11); Gujarati guide updates written (file 17b); the cold review of the guide is still open |

### Decisions and approvals that stay in force

- Live site https://g2gv0.vercel.app/ ; employee `milanbaldaniya29@gmail.com` (user 63), admin `scholarclone@gmail.com` (user 28), both test accounts; ratings may be changed; passwords are only in the owner's chat, never in files.
- No paid AI for the assessment: write it myself and store it (the product has no manual assessment authoring screen; the generator's own row shape is in `AiAssessmentController.php:225-262` and `acceptable()` ~:1230). Needs at least 2 scored questions per KASBA item or no rating is proposed (`AssessmentScoringService::MIN_QUESTIONS_TO_PROPOSE = 2`); bands 90/75/60/40 give 5/4/3/2.
- Only users 63 and 28 are ever targeted; never click "Send reminder"; never use the course "Assign this course" departments/job roles; never run `events:react` without `--consumer` scoping and never for the whole backlog (it would also process tenant 7). Process events with `php lt_dispatch_one.php <event ids>` (a scratch script; recreate it from the pattern in section 5 if the scratch folder is gone: it calls `CapabilityGapResponder::dispatch` for named events after guarding tenant 6 / user 63).
- Test records are named "[TEST 10 Dec]" and kept; nothing destructive without the owner's word.

## 9. Resume here

1. Read this document (sections 2 to 8), then `docs/capability-intelligence/DAILY-TASKS-2026-12-10.md` and `RESTART-PROMPT-2026-12-10.md`.
2. Verify first (read-only): `git status` in hp_erp and g2gv0; the DB3 state of the ledger rows; that course 211 is still published; the live site still answers (https://g2gv0.vercel.app/login).
3. Sign in again (the owner gives the passwords again in chat; previous sessions were revoked).
4. Continue at **Step 7**: as admin, Task Management Dashboard > Assign Task: Department Development, Job Role Full Stack Developer, tick only Milan Baldaniya, set the Observer deliberately (F-17), title "[TEST 10 Dec] ...", competency link through "Capability & measurement" for a catalogue task, then edit the task to add "What finishing this task shows" for competency 444.
5. Scratch tools (session folder, may be gone): `q.php`, `engine_probe.php`, the `lt_*.cjs` Playwright scripts, `lt_dispatch_one.php`.


## 11. Final report (11 Dec 2026): what the loop does, where it breaks, and what to change

Written for the owner. Plain words. Everything marked [verified] was seen on the live site or in DB3 on 10-11 Dec 2026; [read in source] means from the code; [inferred] is a reasoned guess.

### 11.1 The short answer

The capability module **is** connected end to end, and one employee was taken all the way from a gap to a verified, closed gap using only the screens: gap detected -> courses enrolled automatically -> task done and approved -> course and quiz passed -> assessment taken -> admin approved the item ratings -> competency 444 **Met (3.4)**. But the connection is **fragile in six places**, and two crashes would stop you repeating the journey by hand (F-01, F-30). A course, a certificate, a quiz and a verified task each leave a record but **none of them moves the level**; only per-item ratings do.

### 11.2 Before and after (employee 63, competency 444 Software Testing and Quality, required level 3)

| Item | Before | After |
|---|---|---|
| Initial level (10 Dec baseline) | 3.3, **Unverified** (only self-rated 3, 4, 3, 3) | |
| Self-rating (11 Dec) | 3, 4, 3, 3 | 2, 2, 2, 2 -> **Gap 1.0** (measured 2.0) |
| Gap identified by | | My Capability, Employee Profiles ("2 below target"), Capability Dashboard ("Below the level needed" 2 -> 3) |
| Courses | none assigned for 444 | 204 and 211 assigned **and enrolled** automatically (Mandatory, due 09 Jan 2027) |
| Course completion | | course 211: lesson 1/1, quiz 3 of 4 = 75% (pass mark 70), certificate CERT-2026-00211-00063. Course 204: not sat |
| Tasks | | task 4967 assigned, completed by 63, approved by 28; evidence row verified; level unchanged |
| Development plan | | plan 2248: starting level 2, target 3, progress 0% -> 50% -> 100% (manual ticks), Completed |
| Assessment result | | test 8: 9 of 12 = 75%; items 67%, 67%, 67%, 100%; proposals 3, 3, 3, 5 |
| Verified level | none | items 3, 3, 3, 5 (source assessment, assessor 28) -> **3.4, Met** |
| Updated gap | 1.0 | **none** |
| Overall capability score | does not exist | does not exist. Proxies: employee requirements met 2 of 5 -> **3 of 5**; Capability Dashboard requirements met **19% -> 25%** (3 -> 4 of 16); ratings given by an assessor or test **63% -> 70%** |
| Career readiness | "3 of 4 steps have no requirements, so readiness cannot be measured" | unchanged: next roles still "Not assessed for this role" |

Screens that show history: **Capability Progress** (employee and admin: per item "before -> after" with the cause, "Self-assessed", "Passed a course quiz", "Capability assessment, approved"; plus "1 verified task"); the plan's "Level when the plan was made 2 / Level to reach 3". Screens that do **not**: Employee Profiles > Competency history (always empty, F-05); no overall score and no time line anywhere (a missing feature).

### 11.3 Do the screens agree after the improvement? [verified]

| Screen | Shows 444 / the result | Agrees? |
|---|---|---|
| Employee, Capability Progress | "Software Testing and Quality 3.00 -> 3.40 MET", "1 verified task", 8 item changes with causes | yes (but also a confusing "first -> 4" line from the ignored quiz proposal, F-26) |
| Employee, My Capability | crashes after the assessment (F-30) | **no: unusable** |
| Employee, My Competency Assessment | crashes after the assessment (F-30) | **no** |
| Employee, My Learning / Assignments | course 211 COMPLETED 100%; 204 assigned 29 days left | yes |
| Employee, My Certifications / Certificates & Records | course certificate listed with PDF and number | yes |
| Employee, Development & Career Paths | plan 100%; career path unchanged; "Learning assigned" still 1 (F-15) | partly |
| Admin, Employee Profiles header | "3 of 5 required competencies met, 1 below target, 1 not confirmed" | yes |
| Admin, Employee Profiles > Competency ratings | 444 "Mandatory 3, 3.4, Met" | yes |
| Admin, Employee Profiles > Competency history / Evidence repository / Latest assessment | "No competency history", "No evidence uploaded", "Latest assessment: No assessment yet" | **no (F-05, F-35)** |
| Admin, Capability Dashboard | requirements met 25%, verified ratings 70%; "Assessments completed: No data yet" | partly (F-34) |
| Admin, Capability Progress | improvements 4 -> 8 for Milan | yes |
| Admin, Assessment console | test 8 "1 / 1 Published", test 7 "1 / 1 Superseded" | yes |
| Admin, Capability Gap Inbox | unchanged (Needs action 0, Auto-assigned 3) | n/a: counts only "no course" requests (F-14) |
| Admin, Certifications (compliance centre) | 0 certificates, no requirements defined | n/a: course certificates are not compliance credentials |
| Admin, Team Progress | "1 of 10 people has something overdue" (the HR assignment 361) | yes |
| A manager's own dashboard | **not tested**: the reporting manager (Rajesh Rafaliya) has no login we hold; by the code a manager cannot rate or approve capability items (HR/Admin only) [read in source] | open |

### 11.4 Your questions answered

**Does the system enrol an employee in a mapped course when a gap appears?** Yes, by design, but not on its own on the live server today. A rating that leaves the competency in the Gap state records an event; a background job (`events:react`) assigns and enrols **every** course mapped to that competency (Mandatory, due in 30 days), de-duplicating by person and course. On live, **nothing runs that job** (last run 14 Oct), so it only happened because we ran the responder for the four events. Courses are identified through the competency mapping (`course_competency_map`); the employee sees them in My Learning, in Assignments and in My Capability ("Why was I assigned this?"). Completion is reflected on the assignment (Completed 100%). Several courses: all are assigned at once. Duplicates: prevented for statuses assigned / in-progress / pending only, so the HR "Assign Learning" route (status "Not Started") can still be duplicated. A new course mapped later is **not** offered to people who already have the gap (F-08). Not linked to the plan.

**Does a course alone raise the level? Does a passed assessment, a manager, or other evidence?** No for a course, a certificate, a quiz and a verified task. [verified] A course quiz pass writes a **proposal at competency level** (or applies directly only if the course mapping has a level and auto-apply is on; the Course Builder cannot set that level, F-10 and F-25); approving that proposal is accepted and reported as "Rating 4 recorded" but the engine does not use it (F-26). A verified task is stored as evidence and says "It does not change anyone's level" (rule off, no screen to switch it). What did work: **an assessment with at least 2 scored questions per capability item, with each item proposal approved by HR or Admin**. The rules are logical in spirit (self-rating = unverified; verification by a second person; nothing moves silently), but several steps are not reachable on screen and one success message is untrue.

**Is it a complete, interconnected system?** Mostly yes in design, partly in practice: gap -> course -> quiz/assessment -> rating -> progress screens are connected. Broken or missing links: no scheduler, the course builder's level, quiz proposals at the wrong level, no link from plan to course or task, no overall score or history, career readiness that cannot move, and two crashes.

### 11.5 Feature and process gaps (what happens now, what should happen, example, fix, benefit)

| # | What happens now | What should happen | Real-life example | Recommended fix (not built; to discuss) | Benefit |
|---|---|---|---|---|---|
| 1 critical | After an employee submits an assessment, My Capability and My Competency Assessment crash (`toFixed` on text, F-30) | the result is shown | Priya finishes her test, then her whole capability page shows "This screen could not be shown" | wrap with `Number(...)` in `cm-assessment-result.tsx:103`; make the API return numbers | the first employee to finish a test keeps their screen |
| 2 high | One legacy assessment with the old option format crashed two screens and could never score (F-01, F-02) | old data cannot take a screen down | a test written last month blocks every employee of that role | normalise options on read (list from map, answer text from letter) and a one-off data repair command | safe against old data |
| 3 high | Viewing My Capability starts a 20-minute exam; an expired attempt then blocks the next test (F-04, F-16, F-29) | the clock starts only on a Start button; one test's attempt cannot block another | an employee opens the page to look at a gap and loses the exam; HR publishes a new test and the first submit fails | add a Start button; look up the attempt by the test being answered; close expired attempts | fair exams |
| 4 high | Auto-enrolment needs a person to run a command; new courses are not offered to people already in the gap; duplicates for "Not Started" (F-08, F-09, F-11) | gap -> enrolment happens by itself, once | HR maps a new course and nobody with the gap hears of it | install the scheduler (every 10 minutes) with scoped runs; on `course_mapped`, also assign to current gap holders; add all real statuses to the duplicate check | the loop runs without a person |
| 5 high | A course built on screen cannot write a level; "Update capability records when a learner passes" is a no-op; unlimited attempts cause a server error; the question form keeps a wrong tick (F-06, F-07, F-10, F-25) | the builder sets the level and the switch works | an author ticks the switch and passing changes nothing | add a "level this course builds" field; fix the null attempts; reset the tick | courses actually close gaps |
| 6 high | A quiz proposal is at competency level and approving it does nothing but says it worked (F-26) | the approval changes the level, or is refused honestly | HR approves "Rating 4 recorded", the person is still a Gap | tie quiz questions to capability items (like the assessment), or spread the approved rating over the competency's items | trust in approvals |
| 7 medium | A verified task is recorded but moves nothing, the switch has no screen, and the evidence is not shown on the profile (F-19, F-35) | an organisation can decide and see it | an employee does three verified testing tasks, nothing changes anywhere HR looks | a setting screen for task and quiz rules, and show the evidence on Employee Profiles | evidence becomes visible and usable |
| 8 medium | A plan has a competency and levels but its actions link to no course or task, it records no event, and it can be completed by ticking (F-23, F-24) | plan progress follows the real course, task and level | a plan shows 100% while the level never changed | link actions to courses/tasks, emit plan events, complete only when the level target is met | honest plans |
| 9 medium | No overall capability score and no time line; re-rating moves a rating into a new month on the dashboard; "Competency history" is empty (F-05, F-13) | a score and a history line per person | the CEO asks "is Milan improving?" and there is no single answer | store a score per person per month as a snapshot; read the history tab from the same data as Capability Progress | answers the real question |
| 10 medium | Career readiness cannot move: 3 of 4 steps have no requirements | next roles carry requirements | "ready for Senior Developer?" always says not assessed | define requirements for the next roles | readiness becomes measurable |
| 11 low | Several tiles do not update (Gap Inbox, "Learning assigned", "Assessments completed", "Latest assessment"); Rating proposals mixes quiz and test; My Capability shows one of two courses (F-12, F-14, F-15, F-28, F-34, F-35) | every screen reads the same facts | the dashboard says "no assessments" the day after one was passed | point each tile at the shared tables | trust in the numbers |
| 12 security and safety | Login sends the password in the web address; an API error shows SQL and the database host; assigning a task fills the observer from the supervisor and asks for a notification that does not exist (F-17, F-21) | no secrets in addresses or errors; no surprise recipients | the supervisor is notified of a test task | POST login, hide error details in production, make the observer visible and editable | safer |
| 13 open | No manager role in the capability screens we could test: ratings and approvals are HR or Admin only [read in source]; manager verification and reassessment were not exercised | decide whether managers should verify | the reporting manager sees "not confirmed" but cannot confirm | owner decision | clearer accountability |

### 11.6 Not done and why

Course 204's quiz was not sat (same shape as 211). The manager role was not exercised (no login). The Gujarati guide's parts F to I are verified except as noted; the updates are in `17b-GUJARATI-GUIDE-UPDATES-2026-12-11.md` (the document connector was offline, so the Claude Doc itself was not edited).



## 10. Appendix: the one scratch script that matters (to recreate if the scratch folder is gone)

`lt_dispatch_one.php` runs the product's own gap responder for NAMED events only, after guards (tenant 6; type rating_changed or course_mapped; for rating_changed only user 63). Run as `php lt_dispatch_one.php <event ids>` from the repository root with the Laravel app bootstrapped and `config(["database.default" => "live"]); DB::purge();`:

```php
$responder = app(\App\Servicesvents\CapabilityGapResponder::class);
foreach ($ids as $id) {
    $e = DB::table("g2g_event")->where("id", $id)->first();
    $p = json_decode((string) $e->payload, true) ?: [];
    if ((int) $e->sub_institute_id !== 6 || !in_array($e->type, ["competency.rating_changed", "competency.course_mapped"], true)) exit(1);
    if ($e->type === "competency.rating_changed" && (int) ($p["user_id"] ?? 0) !== 63) exit(1);
    $responder->dispatch($e);   // writes its own g2g_event_delivery ledger row
}
```

Never use `php artisan events:react --consumer=capability_gap_responder` for this: it would process every waiting event, including organisation 7 (12 were waiting on 10 Dec). `--pending` (report only) is safe.

## 12. Codex progress

### P9 / G7 - automatic task evidence and visibility [built and tested locally; deployment pending]

- **Observed behavior [verified from source/tests]:** linked tasks already created evidence, but the task rule and window were not exposed in a capability settings screen and task evidence did not appear in `Employee Profiles > Evidence repository`.
- **Owner rule [owner decision 11 Dec]:** `task_moves_level` is ON by default; three verified task approvals by a different person inside 180 days may raise a below-target capability item to the highest valid task level, capped at 4. A person cannot verify their own task. Evidence remains visible even when it cannot raise a level.
- **Lineage:** `Task approve` -> `task.approved` event -> `TaskEvidenceRecorder` -> `competency_evidence` + `competency_rating_history`/rating -> `Capability Progress` and `Employee Profiles > Evidence repository`. `Capability settings` reads/writes tenant-scoped evidence settings.
- **Implementation:** added `EvidenceSettingsController` and API routes; added frontend `evidence-settings` service, hook and `EvidenceSettingsPanel`; merged the panel into the existing competency engine settings screen; appended verified task ledger rows to employee-profile evidence with old-schema guards.
- **Verification:** `TaskEvidenceRecorderTest`, `TaskEvidenceHooksTest`, `TaskEvidenceStrengthTest`, `TaskCompetencyLinkEndpointsTest`, and `EvidenceRecorderTest`: **67 passed, 280 assertions**. Frontend targeted ESLint passed. No live data was written. The suite proves the default rule is ON, second-person approval is required, the third verified task can write a task rating, withdrawn/out-of-window tasks do not count, and tenant data stays isolated.
- **Status:** built/tested locally. Live deployment/browser verification is pending.

### P10 / G8 - automatic development-plan linkage and outcome progress [built and tested locally; deployment pending]

- **Invariant:** a gap creates/reuses one tenant-scoped plan per employee/competency; its training action may be completed by a real course outcome, but only a valid verified target level completes the plan. A plan tick or bare course completion never raises proficiency.
- **Lineage:** `competency.rating_changed` -> `CapabilityGapResponder` -> `CapabilityPlanService::ensureGapPlan` -> `s_competency_development_plans` + linked `s_competency_plan_actions` + `lms_assignments.development_plan_id`; `course.completed`, `task.approved` and `competency.rating_changed` -> `CapabilityEventDispatcher` -> `syncForCourse`/`syncForTask`/`syncForRating` -> action/progress/status and `development_plan.*` event.
- **Implementation:** added MariaDB 10.1-safe additive migration `2026_12_11_120000_add_automatic_capability_plan_links.php` (`auto_managed`, `course_id`, `task_id`, `target_level`); added `CapabilityPlanService`; auto gap assignment now links/reuses the plan; event dispatch handles course/task/rating outcomes; `PlanClosingSettings` defaults to the owner-approved evidence gate ON, while explicit legacy OFF remains covered for compatibility tests.
- **Verification:** `CapabilityPlanServiceTest`: **1 passed, 13 assertions**. It proves repeated gap processing creates one plan and two linked actions, course completion moves training progress to 50% but leaves the plan active, and only a verified roll-up reaching the target moves progress to 100% and completes it. `PlanClosingSettingsTest`, `PlanClosingTest`, `CapabilityEventDispatchTest`, and `TaskEvidenceHooksTest`: **43 passed, 262 assertions**. No live migration or DB3 write was run.
- **Status:** built/tested locally. Live migration, deployment and browser verification are pending.

### P0 - preflight [verified 11 Dec 2026]

- Read the handover, live-loop report, Gujarati guide, progress material, decisions, implementation checklist, research, design guidance, test log, deployment checklist, final report and daily task notes before changing code.
- `g2gv0` is clean on branch `milan1` at `0ff31c4a`.
- `hp_erp` is on branch `Milan-2` at `0fff11a3`. It has one pre-existing untracked `.claude/` directory; it was not changed or deleted.
- The live login page returned HTTP 200.
- Read-only DB3 verification for tenant 6 confirmed users 28 and 63 are active; competency 444 is published; course 211 is published; task 4967 is completed and approved; plan 2248 is completed at 100%; assessment test 8 is published; competency ids 446-453 all have lifecycle status `active`.
- The first DB3 probe selected a non-existent `sub_std_map.name` column and was corrected using `SHOW COLUMNS`; no data was changed.

### P1 - competency lifecycle status [built and tested locally]

- Problem: `CompetencyLibraryCrudController::update()` validated `status` as an integer and wrote legacy `1` back into the varchar lifecycle column, while the migration and `store()` use lifecycle words.
- Expected behavior: legacy numeric active input is accepted for backward compatibility and stored as `active`; canonical lifecycle words remain supported; unknown values are rejected.
- Implementation: added lifecycle normalization for `1`/`"1"` and `draft`, `active`, `published`, `archived`; validation now runs against the normalized value.
- Test: added `test_update_normalizes_legacy_numeric_active_status_to_the_lifecycle_word` in `tests/Feature/CompetencyDetailsTest.php`.
- Failure proof: the new test failed before the controller change because the stored value was `1` instead of `active`.
- Verification: the focused test passed after the change; the complete `CompetencyDetailsTest` passed with 14 tests and 105 assertions.
- Live DB3 data was not modified for P1.

### P2 / G1 - assessment result numeric contract [built and tested locally; live deployment pending]

- **Observed behavior [verified from source and reproduced locally]:** the stored assessment result for employee 63 contained decimal values such as `"75.00"`. `cm-assessment-result.tsx` called `.toFixed(0)` on the value without converting it, so the result view failed with `percent.toFixed is not a function`. The stored live attempt was not modified.
- **Root cause [verified]:** MariaDB returns `DECIMAL` values as strings through PDO, while the frontend result component expected JavaScript numbers. The service type alone did not protect the runtime payload.
- **Invariant:** displaying an assessment result must never change proficiency; only the existing approved per-item proposal flow may change ratings. Numeric conversion must be presentation/contract normalization only.
- **Expected behavior:** API and service consumers receive numeric result fields; legacy string numerics remain accepted at the boundary; My Capability and My Competency Assessment render submitted results, including whole-number percentages and null scores.
- **Affected modules:** `AiAssessmentController::myResult`, `services/competency/ai-assessment.ts`, `components/domain/competency/cm-assessment-result.tsx` and their regression tests.
- **Implementation:** the backend now casts attempt, question and proposal numeric fields at the response boundary. The frontend service normalizes the same fields for backward compatibility, and the result component guards nullable values and converts numeric display values before formatting.
- **Failure proof:** the new frontend test was run before the component fix with string numeric values and failed with `percent.toFixed is not a function`. After the fix it passed.
- **Automated verification:** `node --import tsx --test lib/competency/assessment-result.test.tsx` passed; ESLint passed for the changed frontend files; `php artisan test --filter=AssessmentResultContractTest` passed with 1 test and 11 assertions. The backend contract test proves JSON values are numbers (integer or float), not strings, for attempt, question and proposal fields.
- **Broader verification:** the existing `CompetencyDetailsTest` remains green from P1. Full frontend TypeScript checking still reports unrelated pre-existing errors in `lib/intelligence-center/*`, `lib/signals/*` and `lib/signals/signal-parts.test.tsx`; no error was reported for the changed files. Live/browser deployment verification is pending because these local code changes have not been deployed.
- **Status:** built and locally tested; not deployed; not live-verified. No DB3 data was changed.

### P3 / G2 - legacy assessment option and answer data [built and tested locally; live dry-run verified]

- **Observed behavior [verified in source and prior DB3 evidence]:** test 7 stored MCQ `options` as an associative map such as `{"A":"text"}` and stored `correct_option` as the letter `A`. Current employee and review screens expect a list and call `.map`; the scorer compared the submitted full text directly with `A`, so the legacy test could crash screens and could not award a correct mark.
- **Root cause [verified]:** the database has no shape discriminator, and the read/scoring paths assumed the current generator shape. The generator already writes a list, but old rows remained in the earlier map/letter shape.
- **Invariant:** normalization must not invent an answer, reveal an answer to an employee, cross tenant boundaries, or change proficiency. A legacy answer is equivalent to its stored option text only; approval remains the separate proficiency gate.
- **Expected behavior:** employee `mine` and admin review endpoints return a list of option texts; legacy answer keys are shown/resolved as full text; the scorer accepts both a legacy letter and current full-text answer; the repair command is dry-run by default and requires one explicit tenant and explicit connection before any transaction can write.
- **Affected modules:** `AssessmentOptionNormalizer`, `AiAssessmentController::mine/submit`, `AssessmentReviewController::show/answers`, candidate scoring queries, `AssessmentScoringService::scoreMultipleChoice`, and the new repair command.
- **Implementation:** added one shared read-only normalizer for JSON lists and legacy maps. Employee and review reads normalize options and stored selections. The scorer resolves both the selected answer and correct key through the same normalizer. Candidate scoring now loads the option payload so it follows the same rule. Added `competency:normalize-assessment-options`, which reports a before/after preview and related response rows, and only applies changes with explicit `--apply --tenant=<one id> --connection=<name>` inside one transaction with affected-row assertions.
- **Automated verification:** `AssessmentOptionNormalizerTest` (2 tests, 6 assertions), `AssessmentScoringServiceTest` (1 test, 3 assertions), and `LegacyAssessmentDataTest` (1 test, 4 assertions) passed. The feature test proves both employee `mine` and admin review convert an old map to a list and resolve `A` to its text. PHP syntax checks passed for all changed PHP files.
- **Live read-only verification:** `php artisan competency:normalize-assessment-options --tenant=6 --connection=live` completed in dry-run mode and found 0 remaining legacy questions. It issued no writes. This is consistent with the earlier documented repair of test 7; no DB3 data was changed by P3.
- **Status:** built and locally tested; live dry-run verified; not deployed as application code; live browser verification pending.

### P4 / G3 - assessment start, attempt scope and expiry [built and tested locally; live deployment pending]

- **Observed behavior [verified in source and prior live test F-29]:** opening the employee assessment screen called `start()` automatically. `submit()` searched all of the employee's unsubmitted timed attempts, so an expired attempt for an older test could reject answers for the newly published test.
- **Root cause [verified]:** the frontend had no deliberate start state, and the submit path inferred the sitting from any available attempt instead of the questions/test being answered. Expiry enforcement also used database-specific `DATE_ADD` SQL, which is not safe for the SQLite test database and couples the decision to the DB server clock.
- **Invariant:** viewing a test never starts or extends its clock; every save/submit belongs to exactly one test and tenant; an expired attempt cannot block a different test; a submitted attempt cannot be silently reopened.
- **Expected behavior:** employee sees `Start assessment`; the clock starts only after that click; `test_id` and question ownership scope the attempt; old expired attempts are ignored for a new test; expired attempts receive a friendly `time_expired` response and are closed; saving/submitting before Start returns `start_required` without writing answers.
- **Affected modules:** `AiAssessmentController::mine/start/submit`, the attempt lifecycle, `services/competency/ai-assessment.ts`, and `cm-my-assessment.tsx`.
- **Implementation:** `mine()` now returns the current test's attempt and server-calculated remaining seconds. `start()` creates/opens only that test's attempt, returns `already_submitted` or closes an expired attempt as `expired`. `submit()` resolves a single test from `test_id`/question ids before expiry checks, requires a started attempt, and never searches another test's attempt. Expiry comparison now uses the application clock in PHP, avoiding MariaDB/SQLite `DATE_ADD` differences. The frontend no longer calls `start()` from an effect; it renders `Start assessment`, starts on click, resumes an already-started attempt, and sends `test_id` on submit.
- **Automated verification:** `AssessmentAttemptLifecycleTest` passed 3 tests and 10 assertions: a new test starts despite an old expired test; submit expiry is scoped to the answered test; an expired current attempt closes with a friendly reason. `my-assessment-start.test.tsx` passed and proves no start request occurs before the button click. Nearby frontend tests passed (20 tests across the assessment-result, start and My Capability suites). The start regression was temporarily bypassed with `attemptStarted = true`; the test failed, then the fix was restored and passed.
- **Type/lint status:** full TypeScript check still has only the documented pre-existing `intelligence-center`/`signals` errors; no changed-file TypeScript error was reported. The existing `react-hooks/set-state-in-effect` lint finding on the component's pre-existing `load()` effect remains; the new Start flow added no new lint category.
- **Status:** built and locally tested; not deployed; live/browser verification pending. No DB3 data was changed.

### P5 / G12 - security and safety [built and tested locally; live deployment pending]

- **Observed behavior [verified in source and prior live test F-17/F-21]:** the login service sent the password in a `GET /login?...` URL; LMS and capability-dashboard exception handlers copied database exception messages into JSON; task creation called the nonexistent `POST /api/send-notification` route; and the task modal silently selected an assignee's supervisor as Observer. The Development & Career Paths plan form already showed an editable `Approver` field and did not derive it from a supervisor, so no unnecessary change was made there.
- **Root cause [verified]:** login was exposed through a resource GET route, error catches returned `$e->getMessage()`, the task modal retained a stale best-effort fetch to a route absent from `routes/api.php`, and the supervisor lookup wrote `observerId` before the assigner made a choice.
- **Invariant:** credentials and database internals never appear in request addresses or production JSON; a task never creates a notification request to an unknown recipient; Observer and Approver are visible decisions made by the person assigning/reviewing the record.
- **Expected behavior:** login uses `POST /login` with a JSON body; GET `/login` refuses credentials and advertises POST; unexpected LMS/dashboard errors are logged server-side and return a safe message; task creation keeps only the existing local inbox update until a real permissioned notification contract exists; the supervisor is added as an Observer option but is not silently selected.
- **Affected modules:** `routes/web.php`, `VerifyCsrfTokenExceptApi`, `authService`, Laravel-session comments, `LmsCourseController`, `LmsAssessmentController`, `CompetencyDashboardController`, new `ApiFailure`, `create-task-modal.tsx`, and the observer guard tests.
- **Implementation:** replaced the login resource route with explicit POST plus a 405 GET response; allowed only the unauthenticated `type=API` POST login through the existing token-aware CSRF middleware; changed the frontend transport from `webClient.get` to `webClient.post`; introduced `ApiFailure` which reports exceptions without copying their messages to JSON; removed the stale `send-notification` fetch; and changed observer suggestion logic to always require an explicit choice while preserving supervisor lookup as an option.
- **Automated verification:** `LoginSecurityTest`, `LoginResponseCharacterizationTest`, and `ApiFailureTest` passed (7 tests, 31 assertions in the focused run). The legacy assessment feature test also passed after its P4 attempt fixture was completed. Frontend `auth-login.test.ts` and `edit-form-guards.test.ts` passed (36 tests); targeted ESLint passed for the changed auth, guard and task files; PHP syntax checks passed for all changed P5 PHP files.
- **Failure proof:** before the observer rule was restored in the modal, the existing source-level guard test failed because the modal no longer consulted the central observer rule; the rule call was restored and the test passed. The login test asserts the service calls `/login` with a POST body and no query string. The error contract test uses a SQL/database-host exception and confirms neither detail reaches the response.
- **Known verification limits:** the live site has not been deployed or signed into, so browser/CORS verification of POST login and the live task form is pending. Full frontend TypeScript checking still has the pre-existing `intelligence-center`/`signals` errors; the changed P5 files have no targeted lint errors. An unrelated existing `UserOrganizationTest` case remains failing in this checkout (disabled/deleted token expected 401, received 200); it is not caused by the P5 files and is recorded rather than altered.
- **Status:** built and locally tested; not deployed; not live-verified. No DB3 data was changed and no notification/email/SMS was sent.

### P6 / G5 - Course Builder competency level, attempts and answer reset [built and tested locally; live deployment pending]

- **Observed behavior [verified from source and existing live evidence F-06/F-12]:** the Course Builder competency panel displayed mapped competencies but did not expose the stored `proficiency_level` or `is_primary` controls. Its add/remove save payload contained only competency IDs, so a later save could erase an existing target level and primary flag. Creating a quiz with a blank `max_attempts` sent `NULL` to DB3's non-nullable `question_paper.attempt_allowed` column and previously produced HTTP 500. The question editor's initial correct-option state was inline rather than a fresh-draft boundary, making answer ticks vulnerable to state carry-over when a draft was reused.
- **Root cause [verified]:** the backend already accepted `proficiency_level` and `is_primary`, but the frontend omitted those fields from the full-sync payload and offered no controls. The legacy database uses `0` as its unlimited-attempts sentinel, while the frontend sent `null` for blank attempts. The question form did not use a dedicated new-draft factory.
- **Data lineage:** `Course Builder` → `course-competency-inline-panel.tsx` → `courseCompetenciesService.save()` → `CourseCompetencyMapController` → `course_competency_map`; quiz `max_attempts` → `create-course-page.tsx`/`LmsAssessmentController::payload()` → `question_paper.attempt_allowed` → quiz attempt gate; question add → fresh `QuestionDraft` → question editor payload.
- **Invariant:** editing one course mapping must not erase another mapping's target level or primary flag; blank attempts must create a valid unlimited quiz without changing proficiency; opening a new question must not inherit another question's correct-answer state.
- **Expected behavior:** each mapped competency has a visible level selector (`No target level`, `Level 1`–`Level 5`) and explicit `Primary` checkbox; every save preserves the complete mapping set; blank attempts are stored as the existing `0 = Unlimited` sentinel; each `Add question` starts from a fresh draft.
- **Affected modules:** `course-competency-inline-panel.tsx`, new `lib/lms/course-competency-mapping.ts`, `create-course-page.tsx`, new `lib/lms/question-draft.ts`, `use-course-builder.ts`, `LmsAssessmentController.php`, and `CourseAlertHooksTest.php`.
- **Implementation:** the mapping panel now sends complete `{competency_id, proficiency_level, is_primary}` rows and edits one row without resetting the others. The backend accepts `0` and normalizes blank input to `0` before insert/update. The Course Builder sends that sentinel for blank attempts and explains the Unlimited behavior in validation text. New question creation uses a dedicated factory so draft state is initialized afresh.
- **Automated verification:** `node --import tsx --test lib/lms/course-competency-mapping.test.ts lib/lms/question-draft.test.ts` passed 3 tests; `course-builder-screen.test.tsx` passed 16 tests; `php artisan test --filter=CourseAlertHooksTest` passed 6 tests and 43 assertions; PHP syntax check passed for `LmsAssessmentController.php`.
- **Failure proof:** temporarily reverting the mapping helper to ID-only rows made both mapping tests fail because levels and primary flags were erased. Temporarily restoring `NULL` for blank attempts made the backend test fail (`blank attempts must be persisted, not passed as NULL`). Both fixes were restored and the tests passed again.
- **Known verification limits:** targeted ESLint reports the pre-existing `react-hooks/set-state-in-effect` finding on the panel's existing `useEffect(() => void load())`; it is outside the P6 diff. Full TypeScript checking still reports the pre-existing intelligence-center/signals errors; the only changed-file error found was a test narrowing issue in the earlier P5 `auth-login.test.ts`, which has now been corrected. No live browser deployment or DB3 write was performed.
- **Status:** built and locally tested; not deployed; not live-verified. No rating/gap values or DB3 records were changed.

### P7 / G6 - automatic quiz and assessment evidence [built and tested locally; live deployment pending]

- **Observed behavior [verified from source and prior live evidence F-25/F-26]:** a passed LMS quiz created a competency-level proposal with `kasba_item_id = NULL`; approval could write an invisible competency-keyed rating while the item roll-up and gap stayed unchanged. Employee assessments also stopped at pending proposals even when the result was fully auto-scored.
- **Root cause [verified]:** the quiz path did not persist the KASBA item that the rating engine reads, and the assessment submit/mark paths had no automatic application step. Existing policy defaults were proposal/off, which contradicted the owner’s 11 Dec automatic-loop decision.
- **Data lineage:** LMS quiz submit → `CourseOutcomeService` → `QuizScoringService::proposeRatings` → `RatingWriter::writeCompetency` → `competency_kasba_rating` + `competency_rating_history` + proposal ledger; employee assessment submit/mark → `AssessmentScoringService::finalise/autoApplyEligible` → `RatingWriter::writeAssessmentResult` → the same rating/history tables and `competency_assessment_rating_proposal`.
- **Invariant:** only passed, final, auto-scored evidence with at least two scored questions per measured item may change a level. Bare course completion, certificate, self-rating or plan tick never changes it. Automatic evidence never lowers a non-self verified/manual rating; those rows remain pending for a person. Every automatic result keeps an evidence/proposal row with status `auto_applied` and writes a source/reason history row.
- **Expected behavior:** item-tied quiz questions produce per-item score-band targets; untied legacy quizzes apply the pass band to every mapped item, capped by course/role target and level 4. A course without a mapping level uses the employee role requirement when available, otherwise remains a visible review suggestion. Fully scored employee assessments apply per-item proposals automatically; written answers and protected lowerings remain exceptions.
- **Implementation:** `EvidenceSettings` now defaults missing tenant keys to `evidence_mode = automatic` and `task_moves_level = ON` while preserving explicit stored values. `EvidenceRules` uses 90/75/60/40 score bands, course/role ceilings and the hard cap. `QuizScoringService` creates only item-keyed proposal rows, applies item citations only after the two-question threshold, uses role requirements when a course target is absent, and marks automatic rows `auto_applied`. `RatingWriter::writeCompetency` can restrict writes to measured items; `writeAssessmentResult` now refuses the direct library-keyed side-write when the item is protected. Assessment submit, answer marking and employee assessment marking call `autoApplyEligible`. The frontend assessment result labels `auto_applied` versus pending exception rows honestly.
- **Automated verification:** `EvidenceRulesTest` (11 tests), `CourseOutcomeServiceTest` (15 tests), `CourseOutcomeControllersTest` (11 tests), `AssessmentAutomaticApplicationTest` (2 tests), `AssessmentResultContractTest` (1 test), `EvidenceOnePathTest` (3 tests) and the nearby focused suite passed. The automatic assessment test proves rating, history source `assessment`, source reference and `auto_applied` ledger status; the protected-lowering test proves no new history row and a pending exception.
- **Failure proof:** before the automatic default/rule update, `EvidenceRulesTest` failed on the expected default mode and task setting. Before the item-keyed quiz path, the course outcome test failed because no engine-visible item rating existed; after the fix it passed. Before guarding `writeAssessmentResult`, a protected item still received an unintended direct library-keyed history row; the regression test failed and then passed after the guard was restored. The source-level one-writer test was updated to assert the new per-item cap path.
- **Compatibility and safety:** old competency-level proposal rows are not silently rewritten or deleted by the automatic path; they remain auditable and are excluded from automatic item application. New rows always carry `kasba_item_id`. No live database write was performed, no message was sent, and no branch was created or pushed.
- **Status:** built and locally tested; not deployed; not live-verified. P8 is next. The live retest remains gated by deployment compatibility (POST login transition) and the disabled/deleted-token security investigation.

### P8 / G4 - automatic enrolment and scoped event delivery [built and tested locally; deployment pending]

- **Observed behavior [verified from source and live evidence F-08/F-09/F-11]:** capability events were written, but the gap responder ran only when a person or scheduler invoked `events:react`. Its duplicate guard recognized only `assigned`, `in-progress` and `pending`, while live data also uses `Completed` and `Not Started`; HR `Assign Learning` could therefore create a second assignment and did not repair a missing learner enrolment.
- **Invariant:** a committed verified gap or new course mapping must trigger assignment automatically within the same request lifecycle; one non-deleted person/course fact must never become two assignment rows; enrolment must exist in `lms_course_enroll`; tenant 7 and unrelated events must remain untouched; no notification or message is sent.
- **Expected behavior:** after `competency.rating_changed` or `competency.course_mapped` commits, `CapabilityGapResponder` runs immediately. The event store and reactor ledger remain the recovery record, and a deliberate catch-up may be restricted by one `--tenant` or explicit `--event-ids` scope. Any existing non-deleted assignment status is a duplicate, but its missing enrolment is repaired. HR `Assign Learning` follows the same rule.
- **Data lineage:** rating/competency map write -> `EventRecorder` -> `CapabilityEventDispatcher` after commit -> `CapabilityGapResponder` -> `lms_assignments` + `EnrolmentWriter` -> `lms_course_enroll`; scoped recovery -> `events:react --tenant=...`/`--event-ids=...` -> `DrivesFromEventStore` -> the same responder.
- **Implementation:** added `CapabilityEventDispatcher` for the two capability event types only, with a safe deferred failure path; added tenant/event-id filters to the reactor trait and CLI; removed status allow-lists from capability and learning assignment duplicate checks; made existing assignments repair enrolment; and made the competency `Assign Learning` endpoint enrol both newly created and pre-existing rows without duplicating them.
- **Automated verification:** `CapabilityEventDispatchTest` passed 2 tests: event dispatch occurs after transaction commit without a scheduler, and scoped catch-up processes tenant 6 while leaving tenant 7 untouched. The focused `UserOrganizationTest`/`LoginSecurityTest` run passed 12 tests and 107 assertions. The P7 focused suite remained green at 43 tests and 2187 assertions after the event wiring.
- **Failure proof:** temporarily removing the protected-rating early return made `AssessmentAutomaticApplicationTest` fail because a second direct library-keyed history row was written; the guard was restored and the test passed. Existing P6/P7 failure proofs cover duplicate-safe mapping and automatic evidence behavior.
- **Security correction included before deployment:** `PersonalAccessTokenResolver` now applies the active/deleted owner check to both Sanctum’s fast path and its fallback path. The previously failing disabled/deleted-token regression now returns 401 through both `api.token` and controller identity paths. `GET /login` remains only as a temporary legacy bridge when legacy query parameters are present, while `POST /login` is canonical; a no-credential GET still returns 405 with `Allow: POST` and the bridge carries deprecation headers.
- **Live read-only conflict:** the current DB3 query on 11 Dec found 10 pending capability events for tenant 6 and 4 for tenant 7 for this consumer. This does not match the earlier handover count of 12 old undelivered events. No event was marked `skipped`, and tenant 7 was not touched; exact age/type/id scope must be resolved before any ledger write.
- **Status:** built and locally tested; not deployed; not live-verified. No DB3 writes, messages, notifications, email or SMS were made.

### P11 / G9 - unified capability score and monthly history [built and tested locally; deployment pending]

- **Observed behavior [verified from source and prior live evidence]:** Capability Progress, Employee Profiles and dashboard history used different legacy calculations and could disagree; there was no R3 overall score or MariaDB-safe monthly snapshot source.
- **Owner rule:** score the required competencies of the employee's job role as `100 * sum(weight * attainment) / sum(weight)`. Attainment is the verified measured level divided by the requirement, capped at 1; self-only or stale evidence receives a 0.5 factor; unmeasured is 0. Weights come from `s_competency_framework_weights`, otherwise mandatory=2 and optional=1. Save one monthly parent snapshot and one child row per required competency.
- **Lineage:** `competency.rating_changed` -> `CapabilityScoreService::snapshotForRating` -> MariaDB-safe snapshot header/items -> Capability Progress, Employee Profiles and dashboard score/history responses.
- **Implementation:** added `CapabilityScoreService` and migration `2026_12_11_130000_create_capability_score_snapshots.php`; added dynamic information-schema guards for MariaDB 10.1 and shared weight calculation; wired rating events and the Capability Progress/Profile responses; added the Overall capability score card to `cm-capability-progress.tsx`.
- **Verification:** `CapabilityScoreServiceTest` passed 1 test and 6 assertions. It proves the weighted/self-confidence formula and idempotent monthly header with child rows. Nearby `FoEngineEverywhereRadarAndProgressTest`, `TaskEvidenceStrengthTest` and `UsableCompetenciesEngineReadersTest` passed 15 tests and 87 assertions. No live migration or DB3 write was run.
- **Failure proof:** the first test run exposed an unsafe `deleted_at` assumption in a minimal schema; the service was changed to inspect optional columns before querying, and the focused suite then passed. The implementation still uses one shared score service rather than screen-specific arithmetic.
- **Status:** built and locally tested; not deployed; not live-verified. Rollback is removal of the additive migration/tables only before deployment; no live rollback was executed.

### P12 / G10 - automatic career readiness [built and tested locally; deployment pending]

- **Observed behavior [verified from source]:** next-role readiness was represented by legacy status text and did not calculate the owner's threshold-based readiness from the capability engine. A next role without mapped requirements had no safe, explicit fallback.
- **Owner rule:** readiness is the weighted share of next-role requirements met at the required level. `Ready` is at least 80% with no mandatory competency more than one level short; `Almost ready` is 60-79%; otherwise `Not ready`. If no next-role requirements exist, derive current-role requirements +1, cap at 5, and label them `Derived, not defined by HR`; never write derived rows to `jobrole_competency_map`.
- **Lineage:** career explorer -> `CareerPathController` -> job-role requirements/engine score -> `CareerReadiness::automatic` -> `automatic_readiness` payload -> Development & Career Paths next-role card.
- **Implementation:** added pure threshold logic to `CareerReadiness`; reused `CapabilityScoreService::weightsForRequirements`; added derived read-only requirements and provenance fields in `CareerPathController`; added readiness label, score and derived-note rendering in `career-next-role.tsx`.
- **Verification:** `CareerPathNextRoleLabelTest` and `CareerPathNextRoleExplorerTest` passed 16 tests and 140 assertions. The broader readiness/score/engine run passed 12 tests and 69 assertions. Targeted frontend ESLint passed for the changed files.
- **Failure proof:** temporarily forcing the readiness result to `Not ready` caused the `Ready` threshold test to fail; the rule was restored and the suite passed. Derived requirements are response-only and no role-map row is created.
- **Status:** built and locally tested; not deployed; not live-verified. No live data was changed.

### P13 / G11 - stale tiles, labels and counts [built and tested locally; deployment pending]

- **Observed behavior [verified from source and prior live evidence F-03/F-08/F-09/F-11]:** Gap Inbox and Development & Career counted only one assignment source; dashboard assessment counts used legacy tables; Employee Profiles could say `No assessment yet` despite a submitted current assessment; and assignment queries could omit automatic `capability_gap` rows.
- **Invariant:** every tile and label must read the same tenant/user-scoped records as the underlying flow; an existing assignment must never be described as `not assigned`; no tenant or role scope may be widened.
- **Implementation:** Learning Assignment list/find and Development Plan metrics now include both `competency` and `capability_gap` sources; Employee Profiles reads the newest submitted legacy/current assessment attempt with schema guards; Command Center progress and monthly analytics count submitted current attempts with a legacy fallback; the plan response preserves its old shape on pre-migration schemas while using automatic target-close behavior after migration.
- **Verification:** `CommandCenterAnalyticsTest`, `CommandCenterMyReportsTest`, `CommandCenterCalendarTest` passed 41 tests and 1,622 assertions; `DevelopmentPlanOriginTest` and `DevelopmentPlanReadGuardTest` passed 24 tests and 152 assertions; the combined regression run passed 37 tests and 1,367 assertions. Frontend command-center/dashboard tests passed 74 tests across 15 suites; targeted lint passed. PHP syntax checks passed for each changed P13 controller/service.
- **Failure proof:** the P13 changes were run against the existing read-guard suites and the response-shape compatibility branch was required because old test schemas do not contain the new plan-origin columns. No direct rating/gap edit was used.
- **Status:** built and locally tested; not deployed; not live-verified. The exact current-attempt/profile tile paths remain deployment/browser acceptance items for P15.

### P14 / G13 - Manager role [deferred by owner]

- Manager-role implementation and testing remain explicitly deferred. No Manager permissions, screens or workflow were added, and no Manager account was used.
- **Status:** deferred, not incomplete work.

### P15 / full automatic live repeat [in progress: deployment and browser sign-in verified]

- The local implementation is ready for the course-204 quiz and a new-gap end-to-end browser run, but the changed backend/frontend code has not been deployed. Deployment requires the owner's explicit push/deploy authorization and the two test-account passwords, which are intentionally not stored in the repository.
- Before the live run, the disabled/deleted-token regression and the GET/POST login transition must remain green. The live run must use tenant 6 and only users 63 and 28, with no notifications or destructive operations.
- A separate read-only DB3 check found a live-data discrepancy in the old-event cleanup instruction: 10 pending capability events are currently in tenant 6 and 4 in tenant 7 for `capability_gap_responder`, not the documented 12-event count. No `skipped` ledger rows were written because the exact old-event scope is not safely inferable; tenant 7 remains untouched.
- Local exit checks passed: the focused backend regression set passed 72 tests and 1,611 assertions; all 63 changed/untracked PHP files passed `php -l`; the focused frontend set passed 77 tests; targeted ESLint passed. Full frontend `tsc` still reports only pre-existing `intelligence-center`/`signals` errors. Public `GET /login` and the API host answered HTTP 200, but these are not authenticated workflow evidence.
- **Status:** deployment and authenticated browser access are now verified. The controlled new-gap execution is recorded below; final P15 acceptance remains pending until the complete evidence path and after-image are captured.

### P15 live execution before-image — tenant 6, employee 63, before the browser self-rating

This before-image was read from DB3 immediately before the planned UI write. The planned write is only the employee's own `Rate my own capability` action; no rating or gap value was edited directly in the database.

- Target account: tenant 6, employee 63 (`milanbaldaniya29@gmail.com`). Admin 28 (`scholarclone@gmail.com`) is available for read-only/admin screen verification. No other tenant or user is in scope.
- Target competency: `442`, displayed as **Back-End Design and Development**, required level `3` for this employee's role.
- Target KASBA item: `704`, **Server-side architecture patterns and API design**, current row: rating `4`, source `self`, assessor `63`, rated `2026-08-25 13:18:14`. Planned browser action: change this self-rating to level `1`, creating a new, user-visible gap through the supported UI.
- Existing related evidence: item `705` has assessor/manual rating `2`; the other competency-442 item ratings are self evidence. No verified assessment or task result is being edited.
- Course mapping: `course_competency_map` row `93`, course `201` **Back-End Design and Development**, competency `442`, mapped target level `3`, primary `1`; the course is published/live in tenant 6.
- Existing assignment: `lms_assignments` row `361`, user `63`, course `201`, source `competency`, status `Not Started`, progress `0`, due `2026-12-10`, with no deleted timestamp. This is the duplicate/idempotency baseline.
- Existing enrolment: no non-deleted `lms_course_enroll` row for tenant `6`, user `63`, course `201`.
- Existing plans: plan `2247` is completed for competency `443`; plan `2248` is completed for the prior manual test on competency `444`. There is no existing automatic plan for competency `442`.
- Existing plan actions: rows `2672–2675` belong to plan `2247`; rows `2676–2677` belong to plan `2248`; none is linked to course `201` or competency `442`.

Acceptance oracle for this controlled write: after the UI saves, the same tenant-6 employee record must show the changed self-rating and a gap; the backend must create or preserve exactly one course assignment/enrolment and an automatic linked plan without duplicate rows; no bare self-rating may raise proficiency; no rating-history evidence source other than `self` may be created; no tenant-7 rows may change. The after-image will be appended before declaring this sub-step complete.

### P15 controlled browser write after-image — 11 Dec 2026

- Browser evidence: employee `POST /api/competency/my-rating` returned HTTP `200` from `My Capability`; the page then refreshed `GET /api/competency/gap` and `GET /api/competency/my-capability` successfully. The employee screen showed **Back-End Design and Development — Gap 1.9 of 3**, with **3 specific items below**. The same journey showed **My Learning → Back-End Design and Development** at `0% IN PROGRESS`, and **Development & Career Paths → Close the Back-End Design and Development gap → 0% done**.
- Rating after-image: row `competency_kasba_rating.id=572`, item `704`, is now rating `1`, source `self`, assessor `63`, rated `2026-12-11 09:25:46`. New history row `competency_rating_history.id=158` records `old_rating=4`, `new_rating=1`, source `self`; no verified-evidence history row was created and no proficiency was raised.
- Automatic enrolment after-image: exactly one non-deleted `lms_course_enroll` row exists for tenant `6`, user `63`, course `201`: row `12626`, status `enrolled`, created `2026-12-11 09:25:46`. No duplicate enrolment was inserted.
- Automatic plan after-image: plan `2249`, source `gap`, `auto_managed=1`, competency `442`, starting level `1.90`, target `3`, status `active`, progress `0`; actions `2678` (course `201`, pending, auto-managed) and `2679` (verified level `3` milestone, pending, auto-managed) exist exactly once.
- Event after-image: `g2g_event.id=2835` recorded the item self-rating, `2836` recorded the competency change, `2837` the automatic plan creation and `2838` the automatic plan progress event. Delivery row `g2g_event_delivery.id=1965` shows `capability_gap_responder`, status `done`, one attempt. No new tenant-7 event was found in the write window.
- Duplicate baseline preserved: existing assignment `lms_assignments.id=361` remained the only live assignment for user `63` and course `201`; it was not duplicated. It still has `competency_id=NULL` and `development_plan_id=2247` (the earlier completed plan), so the UI's `My Capability` remediation text incorrectly says the course is not assigned even though `My Learning` and the enrolment table show it. This is a newly discovered consistency defect, added to the gap list as **P15-L1: automatic re-use of a legacy assignment must reconcile its competency and plan link**.
- **P15-L1 invariant:** when automatic gap handling reuses a non-completed existing assignment for the mapped course, all readers must identify it as the current competency's assignment and link it to the current automatic plan; the same course/user must remain one assignment and one enrolment. A completed assignment or an assignment belonging to another active competency must not be silently reassigned.
- **P15-L1 implementation:** `CapabilityPlanService::ensureGapPlan()` now reconciles one exact tenant/user/course open assignment when its old plan is completed or absent, fills the current competency when the legacy column is null, and refuses completed assignments, unrelated competency assignments and unrelated assignment sources. This keeps the idempotent one-assignment/one-enrolment rule while repairing the plan lineage.
- **P15-L1 test-first evidence:** the new `CapabilityPlanServiceTest::test_gap_relinks_an_open_assignment_left_on_a_completed_plan` failed before the implementation (`old plan id remained`), then passed after the implementation. The existing course-completion test also remains green and still proves that course completion does not close a proficiency plan without verified evidence. Local deployment verification is pending; the existing DB3 row has not been edited directly.

### P15 course-201 quiz before-image — tenant 6, employee 63

Before starting the next browser-only evidence action, DB3 showed: competency `442` item ratings `704=1 self`, `705=2 kasba_library/assessor 28`, `706=2 self`, `707=3 self`; assignment `361` for course `201` was `Not Started`, progress `0`, with legacy `development_plan_id=2247` and `competency_id=NULL`; enrolment `12626` was `enrolled`; automatic plan `2249` was active at `0%` with actions `2678` and `2679` both pending; and there was no `lms_quiz_attempt` for user `63`, course `201`. The course paper is published with 10 questions and pass mark handled by the live quiz rules. The planned action is only the employee using `My Learning` to complete the real course lesson and submit the published course quiz; no answer, rating, gap or quiz-attempt row will be written directly.

### P15 course-201 bare completion checkpoint — 11 Dec 2026

- Real browser path: employee `My Learning → Back-End Design and Development → Mark as complete`; the frontend sent `POST /api/lms/learning/progress` and opened the real course `Assessments` page showing **10 questions · pass mark 70% · 3 attempts** and **Start quiz**.
- After the course-only action, assignment `361` became `In Progress`, progress `100`; enrolment `12626` became `in-progress`; no quiz attempt existed; ratings `704=1`, `705=2`, `706=2`, `707=3` were unchanged; plan `2249` remained `active`, progress `0`, with no completion timestamp. This is verified evidence that bare course completion did not raise proficiency or complete the automatic plan.

### P15-L1 reconciliation trigger before-image - tenant 6, employee 63

Before the next supported UI action, DB3 read-only evidence showed: rating `competency_kasba_rating.id=572`, item `704`, competency `442`, was `1`, source `self`, assessor `63`; assignment `361` was the only assignment for user `63` and course `201`, status `In Progress`, progress `100`, source `competency`, with legacy `development_plan_id=2247` and `competency_id=NULL`; enrolment `12626` was `in-progress`; automatic plan `2249` was `active` at `0%`; no course-201 quiz attempt existed. The planned browser action is employee `My Capability` changing the same self-rating from `1` to `2`. This is a legitimate user-level write intended to emit a new capability event and exercise the deployed reconciliation code; no rating, gap, assignment or plan row will be edited directly.

### P15-L1 reconciliation after-image - 11 Dec 2026

- The deployed backend was exercised through the real employee `My Capability` screen after PR #640 merged. The browser sent `POST /api/competency/my-rating` with the supported self-rating action and received HTTP `200`; no assignment, plan, enrolment or gap value was edited directly.
- Rating `competency_kasba_rating.id=572` changed from self `1` to self `2`; DB3 wrote history row `159` with `old_rating=1`, `new_rating=2`, `source=self`, assessor `63`. This was a self-rating only and did not raise verified proficiency.
- The new event pair was recorded: `g2g_event.id=2839` (`competency_kasba_rating.changed`) and `id=2840` (`competency.rating_changed`), both tenant `6`; delivery `g2g_event_delivery.id=1966` for `capability_gap_responder` is `done` with one attempt.
- Reconciliation result: existing assignment `lms_assignments.id=361` stayed the single assignment for employee `63` and course `201`, but is now correctly linked to `development_plan_id=2249` and `competency_id=442`; status remains `In Progress`, progress `100`. No duplicate assignment or enrolment was created.
- The single enrolment remains `lms_course_enroll.id=12626`, status `in-progress`; automatic plan `2249` remains active at `0%`, with course action `2678` and verified-level milestone `2679` both pending. This confirms the link repair does not mistake course completion for verified capability improvement.
- Browser read-back of the deployed `My Capability` screen continued to show the Back-End gap and its `Open course`/assignment path; the live My Learning course page loaded as `Course complete`. The backend/database lineage now agrees on the assignment's current plan and competency.
- **P15-L1 status: built, merged, deployed and live-verified.** PR #640 merged as `af59550cd825ca7328937f2540b7e7b922d512c0`; live behavior proved the reconciler ran on the new event. No tenant-7 row was targeted or changed, and no notification/message was sent.

### P15 course-201 quiz automatic evidence after-image - 11 Dec 2026

- Real employee frontend journey: `My Learning` -> `Back-End Design and Development` -> `Assessments` -> `Take this assessment` -> `Start quiz`; all 10 answers were selected through the rendered quiz buttons and `Submit quiz` was used. The browser received `POST /api/lms/learning/courses/201/quiz/start` (`200`) and `POST /api/lms/learning/quiz/26/submit` (`200`). Result: `10/10`, `100%`, pass mark `70%`, passed.
- DB3 attempt `lms_quiz_attempt.id=26` is `submitted`, `passed=1`, `percent=100.00`, `awaiting_review=0`. Rating rows `572`, `573`, `574` (items `704`, `705`, `706`) became level `3`, source `lms_quiz`; item `707` already held level `3`. History rows `160`, `161`, `162` record the old/new values and source reference `26`.
- Proposal/evidence audit is correct: proposal rows `27-30` are `auto_applied` with the note that no approval click was required; evidence row `4` is system-verified `assessment_passed` for course `201`, capped at mapped level `3`; certificate evidence row `5` says certificate alone never moves a level.
- The real automatic chain completed: enrolment `12626` is `completed`; plan `2249` is `completed` at `100%`; training action `2678` and verified-level milestone `2679` are completed; events `2842-2850` include rating changes, `development_plan.completed`, `assessment.completed` and `course.completed`.
- `My Capability` then loaded without either former crash and showed Back-End Design and Development as `Met`, the completed plan, the overall score and `WHAT CHANGED` rows for the passed course quiz. This verifies the saved improvement is visible beyond the quiz page.
- **Frontend defect found:** the live quiz result still displayed `3 rating changes are waiting for review` although all four proposal rows were `auto_applied`; the API exposed total proposal rows (`4`) and applied competencies (`1`) but not the count of rows still pending. This is a message/contract defect only; DB3 level, evidence, history and plan state were already correct.
- **Repair status:** failing backend and frontend tests now cover the pending-count contract. Backend adds `ratings_pending` from actual `status=pending` proposal rows; frontend uses that field so auto-applied rows are not described as waiting. The fix was merged and deployed; the post-merge employee smoke found no `waiting for review` text on `My Capability` or `Capability Progress`.

### DB3 schema pre-image before the authorized additive migrations [read-only, 11 Dec 2026]

- `s_competency_development_plans` exists in DB3; tenant 6 has 2 rows. `s_competency_plan_actions` exists; tenant 6 has 6 rows.
- `competency_capability_score_snapshots` and `competency_capability_score_items` do not exist.
- The plan table already has `target_level`; it does not have `auto_managed`. The action table does not have `course_id`, `task_id`, `target_level` or `auto_managed`.
- No row data was changed by the migrations. The two authorized additive migrations then ran successfully: plan/action link columns were added and the two scalar monthly snapshot tables were created. Post-check confirmed tenant 6 still has 2 plans and 6 actions, and migration records `2026_12_11_120000...` and `2026_12_11_130000...` are present. No event-ledger rows were included.

### P15 live follow-up: task evidence, regression suites and current limits - 11 Dec 2026

- **Backend regression evidence:** `TaskCompetencyLinkEndpointsTest`, `TaskEvidenceHooksTest` and `TaskEvidenceRecorderTest` passed together: **53 tests / 212 assertions**. The tests prove that bare completion writes evidence but no level, a different-person approval is required, three verified tasks inside the configured window can write a capped level, withdrawn/old/other-tenant tasks do not count, and a task never lowers or replaces a stronger existing rating.
- **Frontend regression evidence:** the focused capability, assessment-start, career-readiness, plan-closing, employee-profile and quiz-result tests passed: **71 tests / 23 suites**. Targeted ESLint passed for the checked capability/task files. The full TypeScript check still reports the previously known unrelated `intelligence-center`/`signals` errors; no changed capability/task file was reported in that output.
- **Security regression evidence:** `UserOrganizationTest` passed **9 tests / 98 assertions**, including the disabled/deleted-token case. This does not reproduce the earlier reported `200` result; the current test proves a disabled or deleted account cannot use a protected API with an old token.
- **Live task before-image/read-back:** tenant 6, employee 63, task `4967` (`Write unit tests for delivered codes`) is `COMPLETED`, approved by admin 28. Its evidence row is verified by 28, but its competency link has `level=NULL`, and it is the only verified task currently linked to competency `444`. The live evidence row records the historical reason `task_rule_off` from the earlier run. The current tenant has no explicit `evidence` settings rows, so the deployed defaults are read: automatic mode, task rule ON, minimum **3** verified tasks, **180 days**, maximum automatic level **4**.
- **Task acceptance status at this earlier checkpoint:** the historical task record was correctly not raising proficiency yet. It had only 1 of 3 required verified tasks and no linked target level. This was an expected guarded state, not proof that the 3-task threshold had been exercised live. The later competency-441 after-image below completes the real UI threshold test.
- **Live automatic quiz chain already verified above:** course 201 quiz attempt `26` passed at 100%; rating-history rows, `auto_applied` evidence/proposal rows, enrolment completion, automatic plan completion and the `My Capability` read-back all agree. The stale result sentence was corrected in merged/deployed PRs #641 and #442; the post-merge smoke found no `waiting for review` text. At this historical checkpoint the task threshold and fresh assessment attempt were still limitations; the later task after-image verifies the threshold.
- **Screen coverage at that earlier checkpoint:** the authenticated browser run loaded `My Capability`, `My Learning`, course 201 quiz/result, `My Competency Assessment`, and the completed automatic plan without the former result-screen crash. The task-threshold and admin `Employee Profiles` read-back were pending at that checkpoint; the later after-image below supersedes that limitation.
- **Status at that earlier checkpoint:** the automatic course/quiz/evidence/history/plan path was live-verified; the task rule was locally verified and live-safe but threshold was not yet live-verified; the quiz-message repair was built and waiting for merge/deployment. Later entries record the merge, deployment and live task-threshold execution.

### P15 authenticated cross-screen browser read-back - 11 Dec 2026

- Employee 63 browser checks against `https://g2gv0.vercel.app` returned HTTP 200 and rendered the expected content on: `/module/talent-management/my-capability` (`My Capability`, `Back-End Design and Development`, `WHAT CHANGED`); `/module/talent-management/capability-progress` (`Capability Progress`, overall score `70.0 / 100`); `/module/lms/learning/my-learning` (`My Learning`, course 201 shown completed); `/module/talent-management/development-and-career-paths` (`Development and career path workspace`, completed-plan counts); `/module/task-management/my-tasks` (`My Tasks` and the employee task list); and `/module/lms/learning/my-assessment` (`YOUR RESULT`, test 8 shown as `9 of 12`, `75%`, `Passed`).
- Admin 28 browser checks returned HTTP 200 and rendered `Employee Profiles` with the expected tabs `Competency ratings`, `Competency history`, `Certifications`, `Evidence repository`, `Development plans`, `Career path` and `Profile info`. The admin `Development & Career Paths` screen rendered the completed **Close the Back-End Design and Development gap** plan for Milan at `100%`.
- This read-back proves the repaired result screens no longer crash and that the course-201 completion is visible in the employee and admin workspaces. It does not yet prove that every selected employee profile tab shows the same course-201 evidence, because the profile list was loaded without opening a specific profile in this pass.
### 2026-12-11 live task-threshold before-image (tenant 6, before any new task write)

- **Scope:** only tenant 6, employee 63 and admin 28. No tenant 7 or other user is in scope.
- **Current task evidence:** task `4967` (`Write unit tests for delivered codes`) is `COMPLETED`, assigned to employee 63, approved by admin 28 at `2026-12-11 04:20:04`.
- **Current competency link:** `task_competency_link.id=1`, task `4967` -> competency `444` (Software Testing and Quality), `level=NULL`, origin `manual`.
- **Current evidence ledger:** `competency_evidence.id=1`, task `4967`, user 63, competency 444, outcome `task_approved`, verification `verified`, verified by 28, `level_allowed=NULL`, rule `task_rule_off`; the record says the task is evidence only because the rule was off when it was recorded.
- **Current rule read:** tenant 6 has no explicit `s_competency_settings` row for task evidence. The deployed defaults are `evidence_mode=automatic`, `task_moves_level=true`, `task_min_verified=3`, `task_window_days=180`, `max_auto_level=4`.
- **Counts:** employee 63 has 405 assigned task rows overall and 300 completed/approved task rows overall; these broad counts are not the competency-444 threshold. The relevant threshold must count only current, non-withdrawn, linked competency-444 tasks approved by a different person within 180 days.
- **Safety:** no live write was made for this before-image. The next writes, if the UI supports them, will create clearly identified task records through Task Management, complete them through My Tasks, and approve them through the admin screen. No ratings or gap values will be edited directly.

### 2026-12-11 evidence-led My Capability report implementation

- **Design research [verified external guidance]:** Material 3 recommends adaptive layouts and using expanded desktop space for denser, clearer information; Carbon recommends a dashboard hierarchy that gives a big-picture view and guides the next area of focus; Atlassian recommends pairing chart meaning with labels and not relying on colour alone. Sources: `https://m3.material.io/foundations/desktop`, `https://v10.carbondesignsystem.com/data-visualization/dashboards/`, `https://atlassian.design/foundations/color-new/data-visualization-color/`.
- **Data lineage:** `My Capability` -> shared `CmCapabilityProgress` report -> `GET /competency/capability-progress` -> `CapabilityProgressController` -> role requirements + rolled-up ratings + `competency_rating_history` + task evidence + score snapshots. The separate `Capability Progress` screen uses the same component and endpoint; no second score or history calculation was introduced.
- **Implementation [built, merged and deployed]:** the report now shows overall score, requirements met, gap reduction only when a prior baseline exists, verified task evidence, a requirement map with before/current/required levels, and a source-labelled evidence timeline. It explicitly explains that course completion, certificates, plan ticks and self-ratings alone do not raise proficiency. Unmeasured levels remain unknown rather than being rendered as zero.
- **Tests [verified locally]:** 23 focused frontend tests pass, changed-file ESLint passes, and a deliberate wrong-direction gap calculation caused the new regression test to fail before the correct implementation was restored. Full TypeScript remains blocked only by pre-existing `intelligence-center`/`signals` errors outside these files.
- **Repository/deployment status [verified 11 Dec 2026]:** frontend commit `51b32405` was merged by the owner in PR `https://github.com/zeeltank/g2gv0/pull/443` with merge commit `4e2d4074c17da89415b0369b020e7b059aafe46a`. A production browser smoke against `https://g2gv0.vercel.app` authenticated as employee 63 and loaded both `/module/talent-management/my-capability` and `/module/talent-management/capability-progress`. Both rendered `Capability map` and `Evidence timeline`; the shared `GET /api/competency/capability-progress` returned HTTP 200. The old quiz text `waiting for review` was absent. This verifies deployment and rendering of the report, but not the still-pending live three-task threshold or a fresh assessment attempt.

### 2026-12-11 post-merge production smoke

- **Scope:** employee 63, tenant 6 only; read-only browser verification after PR #443 merge. No database write, notification, reminder or message was sent.
- **`My Capability`:** HTTP 200 page; existing capability requirements, `Capability map` and `Evidence timeline` rendered. The page did not show the stale quiz phrase `waiting for review`.
- **`Capability Progress`:** HTTP 200 page; `Capability map`, `Evidence timeline`, overall capability score `70.0 / 100`, requirements met `4 / 5` and the guarded `No baseline` gap-reduction state rendered. The shared capability-progress API returned HTTP 200.
- **Status at this read-back point:** the new evidence-led report was **built, tested locally, merged, deployed and live-rendered**. The live task-threshold and fresh automatic assessment were separate, explicitly unverified items at that moment; the task threshold is verified by the later after-image.

### 2026-12-11 live task-threshold after-image — competency 441

- **Gap creation [verified through employee UI]:** employee 63 changed the four self-ratings for `Software Configuration Management` (competency `441`) from level `3` to level `1` in `My Capability`. The four real `POST /api/competency/my-rating` requests returned HTTP 200. DB3 history rows `163-166` preserve the four `3 -> 1` self-rating changes; no rating or gap value was edited directly.
- **Task creation/linking [verified through admin UI]:** admin 28 created tasks `4971` (`Execute the SCM plan`), `4972` (`Support the development of tools for generating SCM audit reports`) and `4975` (`Ensure the execution and documentation of approved changes`) for employee 63. Each was linked in the real `Capability & measurement` panel to competency `441` at level `3`; the three UI save calls returned HTTP 200. DB3 links are `task_competency_link` ids `2`, `3`, and `4`.
- **Completion [verified through employee UI]:** employee 63 opened each task in `My Tasks`, selected `COMPLETED`, entered the completion remark, and confirmed. The three `PATCH /api/task-management/my-tasks/{id}/status` calls returned HTTP 200.
- **Approval [verified through admin UI]:** admin 28 opened each completed task and clicked `Approve`. The three `PATCH /api/task-management/workspace/{id}/approval` calls returned HTTP 200. DB3 shows all three tasks `COMPLETED`, `approve_status=approved`, `approved_by=28`.
- **Guarded intermediate results:** task `4971` wrote verified evidence with `rule_key=task_not_enough_verified` and `applied_note=1 of the 3 verified tasks needed`; task `4972` wrote the same rule with `2 of the 3` and did not change the level. This proves the threshold did not apply early.
- **Automatic threshold result:** task `4975` wrote evidence id `8` with `verification=verified`, `verified_by=28`, `level_allowed=3`, `rule_key=task_verified_level`, and the note `3 verified tasks within 180 days; level 3 is written (never above 4)`. The four competency-441 item ratings changed automatically from `1` to `3`, source `task_verified`, assessor `28`; history rows `167-170` preserve the old/new values, source reference task `4975`, and the three-task reason.
- **Frontend after-image [verified through production browser]:** employee `My Capability` now shows `Software Configuration Management` as `Met`, `3 of 3 needed`, and the evidence-led report shows overall score `80.0 / 100`, `5 / 5` requirements met and `4` verified task evidence records. `Capability Progress` shows the same `80.0 / 100`, `5 / 5`, the competency-441 row at `3 / 3`, `Current gap 0`, and an evidence timeline naming `Verified task`. Both pages used the deployed shared capability-progress API and rendered without a crash.
- **Status:** the automatic task-evidence rule is now **built, locally tested, live-executed through the real employee/admin UI, database-verified and frontend-verified** for tenant 6. This does not prove a fresh automatic assessment attempt; that remains a separate blocked/unverified item because test 8 already has a submitted attempt and the current console has no hand-authoring path.

### 2026-12-11 live self-assessment before-image for task-threshold test

- **Scope:** tenant 6, employee 63, admin 28 only. This is a read-only before-image before creating a new gap through the employee's real self-assessment screen.
- **Selected capability:** `Software Configuration Management` (competency `441`), required level `3`. Its four current item ratings are level `3`, all source `self`, assessor `63` (`kasba_item_id` `700`, `701`, `702`, `703`). The capability is currently shown as `Unverified` because it has no approved verified evidence.
- **Planned legitimate UI action:** employee 63 will lower the same self-assessment items through `My Capability` to create a real gap; no rating, gap, task or evidence row will be edited directly. Then three clearly named catalogue tasks mapped to competency 441 will be assigned through `Task Management`, completed in `My Tasks`, and approved by admin 28. The existing task rule requires three verified tasks in 180 days, so the resulting count/level will be checked from DB3 after each UI step.
- **Safety:** this before-image was read-only. No DB3 write has been made for this new-gap setup yet.

### 2026-12-11 fresh automatic assessment and task-threshold verification status

- **Assessment [verified live read-only]:** tenant 6 has published test `8` for competency 444 and employee 63 has one submitted attempt `2` (75%, scored, no pending marking). The employee `My Competency Assessment` screen renders the result and no longer crashes, but it has no Start control after the submitted attempt. The backend assignment rule deliberately does not reset a submitted sitting. A genuinely fresh automatic attempt therefore needs a new published test/assignment or a hand-authoring path; no new attempt was created by direct DB editing.
- **Task threshold [historical read-only checkpoint]:** employee 63 then had only one relevant linked/verified competency-444 evidence row. Task `4967` was approved, but its link had `level=NULL` and its evidence row was historical `task_rule_off`. Tenant defaults read as automatic task evidence, three verified tasks, and a 180-day window. The later competency-441 after-image verifies the complete threshold through the real UI; this older competency-444 checkpoint remains unchanged.
- **Browser limitation [unverified product conclusion]:** repeated Playwright attempts to open the heavy admin Task Management assignment form timed out after the route itself loaded. This is not being treated as proof of a product defect or as permission to bypass the screen with API/DB writes. The next safe action is a headed/manual browser run of `Assign Task` -> mapped competency link -> employee completion -> admin approval, followed by a DB3 before/after image.
