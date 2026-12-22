# R3 - Benchmark rubric, navigation study, entity checklist

Research only, 2026-12-09. Every ledger row below was retrieved on 2026-12-09; a matrix cell is `score + ledger id`, and the id resolves to URL + quoted line + that date.
Scores: **0** = not offered (how checked is in the ledger), **1** = partial / add-on / premium tier / only part of the sentence verified, **2** = offered as standard, **?** = unverified (no primary page found or readable).
Source tags: **P** primary page fetched; **X** extract of a primary page seen only in search results (page blocked or not opened, treat as softer); **G** public GitHub file read (line numbers); **lead** third party, never scored.

Scope notes. Corporate LMS = **TalentLMS** (marketing/feature pages readable; Docebo and TalentLMS help centres return 403 to fetch and docs.docebo.com closed the socket, so Docebo could not be evidenced). K-12 LMS = **Google Classroom** (help pages readable; Canvas guides redirected and were not pursued). Coursera and Udemy completed a combination (CB5, 2026-07-08) but still sell two products; scored separately. "G2G LMS" is blank for the audit owner.

## Part A - Rubric (40 capabilities, 13 areas)

| # | Area | Capability (testable) |
|---|---|---|
| 1 | Structure and navigation | Learner and admin work in separate spaces; entries appear by role |
| 2 | | A learner has a "my learning" view distinct from a browsable catalog |
| 3 | | A manager can see the learning status of their own team |
| 4 | Course creation | An author builds a course as sections/lessons inside the product |
| 5 | | Content can be video, document, SCORM/xAPI or external link/LTI |
| 6 | | Courses are organised by category/tag and content is reusable across courses |
| 7 | Allocation and enrolment | Admin can assign a course to a user or group with a due date |
| 8 | | Automatic reminders go out before the due date or when overdue |
| 9 | | Enrolment can be automatic by rule (group, cohort, signup, job) |
| 10 | | A learner can self-enrol (optionally with key or approval) |
| 11 | | Bulk enrolment by upload or by sync from another system |
| 12 | Learner experience | Learner sees progress per course and can resume |
| 13 | | Learner home lists assigned items with due dates |
| 14 | | Native mobile app |
| 15 | Paths and programs | Ordered multi-course path with sequencing or prerequisites |
| 16 | | Instructor-led/live session with registration and attendance |
| 17 | Assessments | Quiz with several question types, attempt limit, pass mark |
| 18 | | Assignment submitted by learner and graded by instructor with feedback |
| 19 | | Question bank with random draw |
| 20 | Certification and completion | Completion rule configurable per course |
| 21 | | Certificate issued automatically on completion |
| 22 | | Certificate/completion expires and triggers recertification |
| 23 | | Digital badges |
| 24 | Corporate development | Separate sub-portals or tenants for departments/clients |
| 25 | | SSO plus API/HRIS provisioning |
| 26 | | Development plan or goals with approval step |
| 27 | Compliance | Mandatory (assigned) vs optional learning tracked against a due date |
| 28 | | Recurring assignment is re-issued automatically before expiry |
| 29 | | Audit-ready export of completion records with timestamps |
| 30 | Monitoring and reporting | Admin dashboard of completion by course/group |
| 31 | | Reports can be scheduled and emailed |
| 32 | | Custom report builder |
| 33 | | Learner transcript / learning history |
| 34 | Recommendations | Personalised recommendations from role, skills or behaviour |
| 35 | | Admin can curate or push recommendations |
| 36 | Competency and skills | Skills/competency framework with proficiency levels |
| 37 | | Courses mapped to skills; completion updates proficiency |
| 38 | | Skills gap per user against a target |
| 39 | Role-based programs | Programs tied to a job role/title and assigned from it |
| 40 | | Admin-configurable permission roles (instructor, group admin...) |

### Score matrix

| # | Coursera Biz | Udemy Biz | LinkedIn Learning | Unacademy | Moodle | Open edX | Frappe LMS | TalentLMS | Google Classroom | **G2G LMS** |
|---|---|---|---|---|---|---|---|---|---|---|
| 1 | 2 CB5 | 2 UB9 | 2 LL1 | 1 UN2 | 1 MD14 | 2 OX1 | 1 FR1 | 2 TL8 | 2 GC4 | |
| 2 | ? | ? | 2 LL4 LL5 | ? | 2 MD14 | 1 OX2 | 1 FR1 | 1 TL1 TL8 | 1 GC3 | |
| 3 | ? | 1 UB3 | ? | 0 UN3 | 1 MD10 | 0 OX8 | 0 FR10 | ? | 1 GC3 | |
| 4 | 1 CB4 | 1 UB6 | 1 LL6 | ? | 2 MD18 | 2 OX1 | 2 FR8 | 1 TL1 | 1 GC1 | |
| 5 | ? | 1 UB6 | 1 LL6 | 1 UN1 | 2 MD16 | 1 OX1 | 2 FR8 | 2 TL1 | 1 GC2 | |
| 6 | ? | ? | 1 LL5 | ? | 2 MD18 | 2 OX6 | 1 FR8 | 2 TL1 TL8 | 1 GC4 | |
| 7 | 1 CB7 | 2 UB1 | 2 LL2 | 0 UN3 | 1 MD3 | 1 OX3 | 1 FR3 | 1 TL2 | 2 GC1 | |
| 8 | 1 CB6 | 2 UB1 UB2 | 2 LL3 | 0 UN3 | 1 MD3 | 1 OX3 | 1 FR4 | 1 TL1 | 1 GC5 | |
| 9 | ? | ? | 1 LL11 | 0 UN3 | 2 MD1 | ? | 0 FR0 | 2 TL3 | 2 GC2 | |
| 10 | ? | ? | ? | 2 UN1 | 2 MD2 | 2 OX2 | 2 FR8 | ? | ? | |
| 11 | ? | ? | 2 LL1 | 0 UN3 | 2 MD1 | 2 OX3 | ? | 2 TL1 TL8 | 2 GC2 | |
| 12 | ? | ? | 1 LL3 | 1 UN2 | 2 MD12 | 2 OX2 | 2 FR3 | ? | ? | |
| 13 | ? | ? | 2 LL4 | 0 UN3 | 2 MD13 | 1 OX2 | 1 FR3 | ? | 1 GC3 | |
| 14 | ? | ? | 2 LL12 | 2 UN2 | 2 MD12 | 1 OX1 | ? | 2 TL1 | 2 GC3 | |
| 15 | 1 CB1 | 1 UB6 | 2 LL11 | ? | 1 MD6 MD8 | 1 OX5 | 2 FR5 | 2 TL2 | 0 GC4 | |
| 16 | ? | ? | ? | 2 UN1 UN2 | 1 MD16 | 1 OX6 | 2 FR4 FR5 | 2 TL6 | ? | |
| 17 | ? | ? | ? | 1 UN2 | 2 MD7 | 2 OX1 | 2 FR6 | 2 TL1 | 1 GC2 | |
| 18 | ? | ? | ? | ? | 2 MD20 | 2 OX1 | 2 FR0 | 2 TL1 | 2 GC1 GC2 | |
| 19 | ? | ? | ? | ? | 2 MD7 | 1 OX6 | 2 FR6 | ? | ? | |
| 20 | ? | ? | ? | ? | 2 MD5 | 1 OX2 | 2 FR3 | ? | ? | |
| 21 | 2 CB3 | ? | 2 LL7 | ? | 0 MD16 | 2 OX1 | 2 FR2 FR7 | 2 TL1 | 0 GC4 | |
| 22 | ? | ? | ? | ? | 1 MD8 | 0 OX3 | 1 FR7 | 2 TL3 | 0 GC4 | |
| 23 | 2 CB1 | 1 UB4 | ? | ? | 2 MD15 | 1 OX2 | 2 FR7 | 1 TL1 | 0 GC4 | |
| 24 | ? | ? | ? | 0 UN3 | 1 MD8 | 1 OX6 | ? | 2 TL5 | ? | |
| 25 | 1 CB2 | 1 UB5 | 2 LL8 | 0 UN3 | ? | 1 OX6 | ? | 2 TL1 | 1 GC2 | |
| 26 | ? | ? | ? | 0 UN3 | 2 MD10 | ? | 0 FR0 | ? | ? | |
| 27 | ? | 2 UB4 | 2 LL2 LL4 | 0 UN3 | 1 MD4 | ? | 1 FR3 | ? | 2 GC1 | |
| 28 | ? | ? | ? | 0 UN3 | 1 MD8 | ? | 0 FR4 | 2 TL3 | ? | |
| 29 | ? | 1 UB4 | 2 LL1 | 0 UN3 | 2 MD20 | 2 OX4 | 1 FR3 | 2 TL4 | ? | |
| 30 | 2 CB5 | 2 UB4 UB9 | 2 LL1 | 0 UN3 | 2 MD11 | 1 OX7 | 2 FR11 | 2 TL4 | 1 GC4 | |
| 31 | ? | ? | ? | 0 UN3 | 2 MD11 | ? | ? | 2 TL4 | ? | |
| 32 | 1 CB2 | 1 UB5 | ? | 0 UN3 | 2 MD11 | 1 OX4 | ? | 2 TL4 | ? | |
| 33 | ? | ? | 2 LL7 | ? | ? | ? | ? | ? | ? | |
| 34 | ? | 2 UB7 | ? | 1 UN2 | 0 MD17 | ? | ? | 1 TL7 | ? | |
| 35 | ? | 2 UB7 | 2 LL9 | ? | ? | ? | 1 FR8 | 1 TL7 | ? | |
| 36 | 2 CB3 | 1 UB7 | ? | 0 UN3 | 2 MD9 | 0 OX6 | 1 FR9 | 1 TL7 | 0 GC4 | |
| 37 | 1 CB3 | 1 UB7 | ? | 0 UN3 | 2 MD9 | 0 OX6 | 0 FR9 | 1 TL7 | 0 GC4 | |
| 38 | 1 CB8 | 2 UB7 | ? | 0 UN3 | 1 MD10 | 0 OX6 | 0 FR9 | 1 TL7 | 0 GC4 | |
| 39 | 1 CB7 | ? | 1 LL9 | 0 UN3 | 1 MD10 | ? | 0 FR0 | 1 TL7 | ? | |
| 40 | ? | 1 UB3 | 1 LL11 | 0 UN3 | 2 MD19 | 2 OX6 | 1 FR10 | 2 TL1 | 1 GC4 | |

Reading cautions. Coursera, Udemy and LinkedIn rows are mostly `?` or `1` because their help centres block automated fetch (403) and their public marketing pages are thin; `?` means "not shown", not "absent". Rows tagged X are softer. Unacademy `0` rows mean no enterprise/institutional product was found (UN3), not a proven absence. Moodle `0` on #21 is core-only (a certificate add-on exists in the plugin directory; its page returned 403). Open edX `0` on #36-38 is "no such app in the platform tree" (OX6).

### Evidence ledger (each row: id, source tag, URL, quoted line; all retrieved 2026-12-09)

**Coursera for Business**
- CB1 P https://www.coursera.org/business/compare-plans - "Custom learning paths with badging" (Team, Enterprise)
- CB2 P same - "Single sign-on (SSO) for easy and secure student access" and "APIs for custom reporting and syncing student analytics" (both Enterprise only)
- CB3 P same - "150+ Globally recognized certificates"; "Analytics for skills learned, proficiency, and time to mastery"
- CB4 P same - "AI-powered Course Builder for accelerated content creation, curation and customization"
- CB5 P https://blog.coursera.org/accelerating-product-and-platform-innovations-across-coursera-and-udemy/ - "redesigned with a unified dashboard for utilization, engagement, and skills insights"; "expanded integrations with Workday and Degreed"
- CB6 P https://blog.coursera.org/q1-coursera-for-business-quarterly-product-release/ - "reach out to your learners with tailored messaging"; "view and manage learners across your different learning programs" (2020)
- CB7 X https://www.coursera.org/business/teams - "assign role-based learning paths, and track progress through skill dashboards and proficiency benchmarks"
- CB8 X https://blog.coursera.org/coursera-for-business-launches-ai-powered-skills-benchmarking-tool/ - "comparing an organization's talent against a peer group"
- Not found: due dates, reminders, manager view (searched; admin guide on mass.gov and /business page gave nothing).

**Udemy Business** (business-support.udemy.com and business.udemy.com return 403; X rows come from search extracts)
- UB1 X https://business-support.udemy.com/hc/articles/360036743014-How-to-Assign-Learning-Paths - "optional due date, just like courses"; "send up to three reminders per learner"
- UB2 X https://business-support.udemy.com/hc/articles/115005251247 - "sends a reminder email at the midway point between assignment and the due date"
- UB3 X same as UB1 - "Group admins can assign courses and learning paths to users and groups, for the groups they manage"
- UB4 X https://business-support.udemy.com/hc/en-us/articles/115005418728 - reporting covers "path insights (including whether learners were assigned or self-enrolled)", "badges"; "Data export reports ... Enterprise Plan only"
- UB5 X https://business.udemy.com/plans/ - Enterprise: "single sign-on (SSO), LMS and LXP integrations, APIs (user, course, and reporting)"
- UB6 X https://business-support.udemy.com/hc/en-us/sections/4419761940887-Learning-paths - paths mix "Udemy courses with custom courses, web links, and internal wikis"
- UB7 X same - assessment results "feed skill-proficiency tracking"; "AI-powered recommendations show where to focus development"; admins "make recommendations"
- UB8 P CB5 URL - "Team Plan customers can now create AI-generated Learning Paths, assign courses, paths, and assessments"
- UB9 X https://business-support.udemy.com/hc/en-us/sections/4419746978455-Insights - admins "land on an insights dashboard"; "admin tools icon at the top right ... Members in the left panel"

**LinkedIn Learning** (help pages fetched)
- LL1 P https://www.linkedin.com/help/learning/answer/79778 - "Learning Management is divided into a homepage and three main tabs" (People, Content, Insights); People "helps admins organize all the learners"; Insights has "report downloads"
- LL2 P https://www.linkedin.com/help/learning/answer/72053 - "Assign content with a due date to clarify timelines and encourage completion."
- LL3 P https://www.linkedin.com/help/learning/answer/121320 - "an email reminding them to complete recommended content two weeks after"; assigned reminders "three days before the due date"; "Reminders to continue learning" for in-progress courses
- LL4 P https://www.linkedin.com/help/learning/answer/a700799 - "My Content" then "Assigned by [Company Name]"; due date "Under or beside the course title"; completion not enforced
- LL5 P https://www.linkedin.com/help/learning/answer/93862 - left sections "Business, Technology, Creative, Certifications, or Organization Name"; org section browses "tags, skills, and custom content"
- LL6 P https://www.linkedin.com/help/learning/answer/92920 - custom content: video, "DOC, DOCX, ODT, PPT, PPTX, ODP, and PDF"; SCORM/xAPI not mentioned
- LL7 P https://www.linkedin.com/help/learning/answer/82974 - "won't receive a certificate of completion until you've finished watching all the video in a course or a learning path"; keep "Learning history and Certificates of Completion"
- LL8 P https://learn.microsoft.com/en-us/linkedin/learning/lms-integrations/integration-docs/learn365 - "You can configure SSO authentication in your LinkedIn Learning Admin settings"; admin item "Access content and reports via API"
- LL9 P https://www.linkedin.com/help/learning/answer/a599888 - "Recommendations by Job Title"
- LL11 X linkedin.com/help/learning (article not opened) - "Learning Paths suggest content in a specific order"; later group joiners "automatically included"; sub-admin limited "to specific groups"
- LL12 X https://www.linkedin.com/help/learning/answer/a1379805 - "Admin functionality isn't available within the Learning mobile app"
- Not found: manager/team report (searched).

**Unacademy**
- UN1 P https://unacademy.com/ - "Select your goal / exam"; "Daily live classes"; "Practice and revise"; "Join for free"
- UN2 P https://unacademy.com/offline/centres/subscribe - "RFID based attendance, real time updates"; "Batch Test Series & All India Test Series"; "Detailed performance reports"; footer "Learner app", "Parent app"
- UN3 Check: home page, offline-centre page, one web search for an enterprise/institutional offering; only a 2020 free-live-class scheme for schools (lead). No admin console, B2B plan or HR integration found.

**Moodle** (docs.moodle.org/503/en/... ; G = github.com/moodle/moodle branch MOODLE_503_STABLE, `public/lib/db/install.xml`)
- MD1 P /Cohorts - "Cohorts are site-wide or course category-wide groups."; CSV upload; cohort sync enrols/unenrols automatically
- MD2 P /Enrolment_methods - self enrolment "either directly or via an enrolment key"
- MD3 G install.xml:263-267 - `enrolperiod`, `enrolstartdate`, `enrolenddate`, `expirynotify` "notify users before expiration"
- MD4 G install.xml:343 - `completionexpected` "Date at which students are expected to complete this activity"; :3726 competency_plan `duedate`; mod/assign install.xml:19 `duedate`
- MD5 P /Course_completion - "Course completion shows if a course has been completed." (criteria: grade, manual, prerequisite course)
- MD6 P /Restrict_access - restrict "any activity or even a course section" by date, grade, group, completion
- MD7 P /Question_types - "The standard quiz question types" (17); G mod/quiz install.xml:21 `attempts`, :76 quiz_slots; install.xml:1481 question_bank_entries
- MD8 P /Moodle_Workplace (separate paid product) - "Establish training paths for your employees grouping courses and content into programs"; certifications with "a defined validity period"; multi-tenancy "own full LMS platform"
- MD9 P /Competencies - "Teachers can add competencies to courses and course activities."
- MD10 P /Learning_plans - "A learning plan template defines a set of competencies which you can assign to a group of users."; drafts go to approval; supervisors with view-all can see plans
- MD11 P /Custom_reports - "From Audience you can select a system role, cohort or manually selected users."; schedules by email; sources include Courses, Course participants, Cohorts, Badges, Competencies
- MD12 P /Moodle_app - "Browse the content of your courses, even when offline"; "Track your progress, mark tasks as complete and browse your learning plans"
- MD13 P /Dashboard - "Course overview and Timeline in the centre"; "upcoming deadlines"
- MD14 P https://docs.moodle.org/dev/Moodle_4.0_navigation_improvements (page marked obsolete) - "Home, Dashboard, My Courses, Site Admin"
- MD15 G install.xml:3204 badge, :3216-3217 `expiredate`, `expireperiod`
- MD16 G API listing of `public/mod`: assign, bigbluebuttonbn, book, choice, data, feedback, folder, forum, glossary, h5pactivity, imscp, label, lesson, lti, page, qbank, quiz, resource, scorm, subsection, url, wiki, workshop - no certificate, no attendance module
- MD17 P /Analytics - "Three built-in models: Students at risk of dropping out, Upcoming activities due and No Teaching"; no course recommender
- MD18 G install.xml:70 course, :123 course_categories, :324 course_modules, :382 course_sections, :2327 tag
- MD19 G install.xml:1184 role, :1230 capabilities, :1329 role_capabilities
- MD20 G install.xml:203 course_completions (`timecompleted` :210), :534 log; mod/assign install.xml:59 assign_submission, :83 assign_grades

**Open edX**
- OX1 P https://docs.openedx.org/en/latest/educators/index.html - "What Is the LMS?", "What Is Studio?", "Open Response Assessments", "Single Select Problem", "View Certificate Data", "Learning Tools Interoperability (LTI)", "Designing Your Course For a Mobile Experience"
- OX2 P https://docs.openedx.org/en/latest/learners/index.html - "About the Course Dashboard", "Checking Your Progress in a Course", "Getting a Course Certificate or Badge", "Participating in Course Discussions", "Enrolling in a Course"; no mobile-app or programs title
- OX3 G github.com/openedx/edx-platform master: certificates/models.py:169 GeneratedCertificate (grep "expir|validity": no hit); student/models/course_enrollment.py:298 CourseEnrollment, :1608 CourseEnrollmentAllowed, :1794 BulkChangeEnrollmentConfiguration; schedules/models.py:57 `enqueue_recurring_nudge`
- OX4 P https://docs.openedx.org/en/latest/educators/references/data/grade_report.html - "a time-stamped .csv file that identifies each learner by ID, email address, and username"
- OX5 X https://openedx.org/blog/whats-new-in-ulmo/ - "Modular Pathway Support"; stackable pathways for programs planned for Verawood
- OX6 G edx-platform `openedx/core/djangoapps` listing: content_libraries, course_live, programs, site_configuration, system_wide_roles, oauth_dispatch; no skills/competency app
- OX7 P https://edx.readthedocs.io/projects/open-edx-building-and-running-a-course/en/open-release-lilac.master/CA_instructor_dash_help.html - "Enrolling Learners", "Managing Cohorts", "Generating Grade Reports", "Sending Email to Learners", "Issuing Certificates"
- OX8 P https://docs.openedx.org/en/latest/ - role guides: "Educators, Learners, Site Operators, Software Developers, Documentors, Translators" (no manager)

**Frappe LMS** (G = github.com/frappe/lms, branch develop)
- FR0 G API listing `lms/lms/doctype` (78 entries): no enrolment-rule, recurring-assignment, job-role, development-plan or report-schedule doctype
- FR1 G lms/hooks.py:424-438 `standard_sidebar_items`
- FR2 P https://docs.frappe.io/learning - "A program strings several courses together in a set order, like a semester."; certificates "automatically on course completion, or in bulk for a whole batch"
- FR3 G lms_enrollment.json:104 `progress`, :160 `due_date`, :178 `passed_on`, :188 `acknowledged_on`, :194 `signed_off_by`
- FR4 G hooks.py:254-274 scheduler: send_batch_start_reminder, send_live_class_reminder, update_attendance; no due-date or recertification job
- FR5 G lms_program.json:61 `enforce_course_order`; lms_batch.json:144 `seat_count`; lms_live_class.json:177 `attendees`
- FR6 G lms_quiz.json:62 `max_attempts`, :104 `passing_percentage`, :130 `limit_questions_to`; lms_question.json:93 "Choices / User Input / Open Ended"
- FR7 G lms_certificate.json:42 `expiry_date`; lms_course.json:177 `enable_certification`; doctypes lms_badge, lms_badge_assignment
- FR8 G course_chapter.json:57 `is_scorm_package`; lms_course.json:129 `disable_self_learning`, :145 `tags`, :261 `featured`, :283 `category`
- FR9 G skills.json (only `skill_name`), user_skill.json (only `skill`)
- FR10 G lms_role_assignment.json:26 "Editor / Grader / Live class conductor"; docs: "Only Moderators can publish a course." (roles Student, Instructor, Evaluator, Moderator)
- FR11 G dashboard_chart: certification, course_enrollments, lesson_completion, new_signups; sidebar item "statistics"

**TalentLMS** (marketing pages fetched; help centre 403)
- TL1 P https://www.talentlms.com/features - feature names "Mass Actions", "SCORM", "Gamification", "Mobile App", "Custom Roles & Permissions", "API", "SSO", "TalentLibrary", "Notifications", "Custom Reports"
- TL2 P https://www.talentlms.com/features/learning-paths - "progress through each course in order, unlocking the next step as they complete it."; "assign paths to branches"; due dates not mentioned
- TL3 P https://www.talentlms.com/blog/talentlms-automations/ - "Z hours before course X certification expiration, reset and assign course(s) Y"; "Z hours after user signup, assign course(s) Y"
- TL4 P https://www.talentlms.com/features/lms-reporting - "Schedule your reports to arrive on a weekly or monthly basis to custom recipients."; "Timeline captures every action every user takes on the platform"
- TL5 P https://www.talentlms.com/features/branches - "Create fully independent and personalized training environments for your teams, partners, and customers."
- TL6 P https://www.talentlms.com/features/blended-learning-lms - "allow learners to self-register for sessions"; "all ILT sessions, registered participants, attendees, and grades"
- TL7 P https://www.talentlms.com/skills - "AI automatically matches relevant courses to skills when you create them."; "available on TalentLMS Pro and Enterprise plans"; "You approve recommendations to maintain accuracy."
- TL8 X https://help.talentlms.com/hc/en-us/articles/14758084707228-TalentLMS-redesign-guide - "Usertypes, Categories, Gamification and Import-Export are now part of the Account & Settings submenu"; main menu on the left

**Google Classroom**
- GC1 P https://support.google.com/edu/classroom/answer/6020265 - "By default, an assignment has no due date."; "Work is marked Missing or Turned in late as soon as the due date and time arrive."; "You can only add one topic to an assignment."
- GC2 P https://edu.google.com/workspace-for-education/products/classroom/ - "customizable rubrics that students can see"; "sync class lists from your student information system (SIS)"; "Create interactive assignments, even from existing Google Forms"
- GC3 X https://support.google.com/edu/classroom/answer/9157286 - class tabs Stream, Classwork, People, Grades; "To review"; tabs "at the top" on computer, "at the bottom" on mobile
- GC4 P https://support.google.com/edu/classroom - headings "Manage reports and data" (administrators), "Manage settings and permissions", "Share & preview classwork & class templates"; no certificate, skills or learning-path heading (checked landing + product page)
- GC5 X https://support.google.com/edu/classroom/answer/6386354 - guardian summaries cover "missing work, upcoming work, and recent class activity"

## Part B - Navigation study

Audience key: **L** learner/employee, **M** manager, **T** trainer/instructor, **A** admin.

| Platform | Learner navigation (tree) | Admin / other navigation (tree) | Evidence |
|---|---|---|---|
| LinkedIn Learning | Home; Library (Business, Technology, Creative, Certifications, <Org>); My Content > Assigned by <Company>; profile menu > From Your Organization (L) | "Go to Admin" > Learning Management: Homepage, People, Content, Insights; side items "Access content and reports via API", "Configure reporting integrations" (A); sub-admin scoped to groups (M-like) | LL1 LL4 LL5 LL8 |
| Udemy Business | not documented in reachable pages (?) | Admin Overview (insights dashboard) > User Activity; admin tools icon > Members, Communities; Manage tab > skill proficiency (A); group admin (M-like) | UB3 UB9 (X) |
| Coursera for Business | not documented (?) | Admin Home (dashboard); Universal learners list; learner messaging; programs (A) | CB5 CB6 |
| Unacademy | Goal/exam picker; Daily live classes; Practice and revise; Educators (L); separate Learner app and Parent app | none found | UN1 UN2 UN3 |
| Moodle | Primary: Home, Dashboard (Course overview, Timeline, Calendar), My courses (L); course secondary tabs, max 5 plus More (L, T) | Site Admin node (A), e.g. Site administration > Competencies > Learning plan templates; Appearance > Navigation; category managers (M-like); Reports with Schedules and Audience tabs | MD1 MD10 MD11 MD13 MD14 |
| Open edX | Dashboard, course navigation sidebar, Progress page, discussions (L) | Instructor dashboard (Enrolling Learners, Cohorts, Grade Reports, Email, Certificates) and Studio authoring (T); Site Operators (A) | OX1 OX2 OX7 OX8 |
| Frappe LMS | Sidebar rows: Home, Search, Notifications, Courses, Programs, Batches, Certifications, Jobs, Statistics, Contact Us, Quizzes, Assignments, Programming Exercises (L, T) | Row types Built-in / Web Page / Route / External set in Settings > Sidebar (`lms_sidebar_item.json:76`); roles Student, Instructor, Evaluator, Moderator (A) | FR1 FR10 |
| TalentLMS | New learner dashboard; Course Store/TalentLibrary (L) | Left main menu (collapsible); Users > Add user; Account & Settings > Usertypes, Categories, Gamification, Import-Export (A); Branches = separate portals with own admins | TL1 TL5 TL8 |
| Google Classroom | Class page tabs: Stream, Classwork, People (L); To-do | Teacher adds Grades tab and "To review" across classes (T); admin help areas: reports and data, settings and permissions (A); guardian email summaries (parent audience) | GC3 GC4 GC5 |

### Navigation patterns that repeat in 3 or more platforms

| Pattern | Platforms | Evidence |
|---|---|---|
| Admin space separate from learner space, entered through its own door | LinkedIn ("Go to Admin"), Udemy (admin tools icon), Coursera (Admin Home), TalentLMS, Moodle (Site Admin), Google Classroom | LL8 UB9 CB5 TL8 MD14 GC4 |
| "My learning" view separate from catalog/browse | LinkedIn (My Content vs Library), Moodle (My courses vs course list), Frappe (Home vs Courses), TalentLMS (dashboard vs Course Store), Unacademy | LL4 LL5 MD14 FR1 TL1 |
| Assigned or due items surfaced in a learner to-do view | LinkedIn (Assigned by <Company>), Moodle (Timeline), Google Classroom (To-do) | LL4 MD13 GC3 |
| Group/cohort/batch as the unit of allocation | Moodle cohorts, Frappe batches, Open edX cohorts, LinkedIn/Udemy groups, TalentLMS groups/branches, Classroom classes | MD1 FR2 OX7 LL1 UB3 TL1 |
| Scoped sub-admin or group admin for a manager-like role | LinkedIn sub-admin, Udemy group admin, TalentLMS branch admin, Moodle category manager | LL11 UB3 TL5 MD1 |
| Admin landing page is an analytics overview | LinkedIn homepage, Udemy Admin Overview, Coursera Admin Home, Frappe Statistics | LL1 UB9 CB5 FR11 |
| Tabs inside a course or class | Moodle course tabs, Classroom class tabs, Open edX course sidebar/Progress page | MD14 GC3 OX2 |

### Patterns that appear in only one platform

| Pattern | Platform | Evidence |
|---|---|---|
| Sidebar rows stored as data, with Built-in / Web Page / Route / External types and per-row hide | Frappe LMS | FR1 |
| Organisation shortcut in learner chrome ("My Org", logo, "From Your Organization") | LinkedIn Learning | LL4 |
| Separate parent audience with its own app and email summaries | Unacademy, Google Classroom | UN2 GC5 |
| Cross-class "To review" queue for the teacher | Google Classroom | GC3 |
| Branches as independent portals with own URL, admin and catalog | TalentLMS | TL5 |
| Authoring split into its own app (Studio) beside the LMS | Open edX | OX1 |
| Goal/exam picker as the entry point | Unacademy | UN1 |

## Part C - Entity checklist (no judgement on our tables)

Moodle files are under `public/` in MOODLE_503_STABLE: core = `lib/db/install.xml`, modules = `mod/<name>/db/install.xml`. Frappe entries are doctype names in `lms/lms/doctype/`.

| Entity | Moodle table (file:line) | Frappe LMS doctype |
|---|---|---|
| Course | course (core:70) | LMS Course |
| Category | course_categories (core:123) | LMS Category |
| Section/chapter | course_sections (core:382) | Course Chapter |
| Lesson/activity | course_modules (core:324); lesson (mod/lesson:7) | Course Lesson |
| Enrolment method | enrol (core:255) | (batch or self-enrol) |
| Enrolment | user_enrolments (core:302) | LMS Enrollment |
| Batch/cohort | cohort (core:2456), cohort_members (core:2475) | LMS Batch, LMS Batch Enrollment |
| Group | groups (core:2384), groupings (core:2407) | n/a |
| Activity completion | course_modules_completion (core:365), course_modules_viewed (core:4871) | LMS Course Progress |
| Completion criteria | course_completion_criteria (core:162) | `enforce_lesson_completion` field |
| Course completion | course_completions (core:203), course_completion_crit_compl (core:182) | `passed_on` on LMS Enrollment |
| Grade | grade_items (core:2020), grade_grades (core:2069), grade_categories (core:1997) | LMS Quiz Result |
| Quiz | quiz (mod/quiz:7), quiz_slots (:76) | LMS Quiz, LMS Quiz Question |
| Quiz attempt | quiz_attempts (mod/quiz:148); question_attempts (core:1595) | LMS Quiz Submission, LMS Quiz Violation Log |
| Question bank | question_bank_entries (core:1481), question_categories (core:1430) | LMS Question, LMS Option |
| Assignment and submission | assign (mod/assign:7), assign_submission (:59), assign_grades (:83) | LMS Assignment, LMS Assignment Submission |
| SCORM | scorm (mod/scorm:7), scorm_attempt (:204) | `is_scorm_package` on Course Chapter |
| Live/virtual session | bigbluebuttonbn (mod/bigbluebuttonbn:7), bigbluebuttonbn_recordings (:82) | LMS Live Class, LMS Live Class Participant |
| Attendance | not in core (MD16) | `attendees` child table of LMS Live Class |
| Timetable | event (core:473) | LMS Batch Timetable, LMS Timetable Template |
| Learning path/program | none in core (Workplace only, MD8) | LMS Program, LMS Program Course, LMS Program Member |
| Certificate | none in core (MD16) | LMS Certificate, LMS Certificate Request, LMS Certificate Evaluation |
| Badge | badge (core:3204), badge_criteria (:3240), badge_issued (:3270) | LMS Badge, LMS Badge Assignment |
| Competency framework | competency_framework (core:3668), competency (:3623) | Skills |
| Competency-course link | competency_coursecomp (core:3694), competency_modulecomp (:3957) | n/a |
| User competency/evidence | competency_usercomp (core:3812), competency_evidence (:3892), competency_userevidence (:3919) | User Skill |
| Learning plan | competency_plan (core:3716), competency_template (:3742) | n/a |
| Role/permission | role (core:1184), role_assignments (:1304), role_capabilities (:1329) | LMS Role Assignment, LMS Course Mentor Mapping |
| Tag | tag (core:2327), tag_instance (:2361) | `tags` field on LMS Course |
| Message/notification | message (core:590), notifications (core:740) | notification folder (certificate_request_reminder) |
| Review/feedback | module `mod/feedback` exists (MD16); table not read | LMS Course Review, LMS Batch Feedback |
| Payment/coupon | PayPal enrolment (enrol fields cost, currency) | LMS Payment, LMS Coupon |
| Course request | course_request (core:405) | n/a |
| Navigation config | n/a | LMS Sidebar Item, LMS Settings |
| Audit/log | log (core:534) | LMS Lesson Evidence, LMS Video Watch Duration |
