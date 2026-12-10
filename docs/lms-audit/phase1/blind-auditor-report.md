# Blind audit: Sessions & Calendar, Certifications & Records, Capability Gap Inbox

Method: source reading only (g2gv0 front end, hp_erp back end). No database, server, tests or earlier audit documents were touched. Paths are relative to `g2gv0/` (FE) or `hp_erp/` (BE). Tag `[R]` = read in source, `[I]` = inferred beyond the lines read. Short key: FE = front end, BE = back end.

Abbreviated fields per finding: Where / Now (current behaviour) / Issue / Expect / FE / BE / Also affects / Fix / Evidence.

## Screen 1: Sessions & Calendar

**S1. Functional Bug. P1. [R]**
Where: `GET /lms/sessions/{id}/attendees`. Now: any signed-in employee of the tenant gets every registrant's name, employee number and email. Issue: token check only, no profile guard. Expect: admin/HR only, as the UI assumes. FE: calls it only when `canManage` (cosmetic gate). BE: tenant-scoped, role-unchecked. Also: none. Fix: `guardAdmin`. Evidence: `LmsSessionController.php:346-367`; `sessions-calendar.tsx:225-228`.

**S2. Functional Bug (tenant scoping on admin writes). P1. [R]**
Where: `DELETE/POST /lms/sessions/{id}/register`, `trainer_id` on store/update. Now: cancel looks up by session+user with no tenant predicate, so an admin of one organisation can cancel a registration on another organisation's session id. Register accepts any `learner_id` (never checked to be in the tenant, then joined to name/email in attendees). `trainer_id` is unvalidated and `index` left-joins `lms_trainers` without a tenant condition, exposing a foreign trainer's name and email. Expect: every id checked against the caller's tenant (`course_id` already is). FE: sends ids from its own lists. Fix: tenant predicates or exists-checks. Evidence: `LmsSessionController.php:643-648, 535-546, 354-359, 135, 169-170, 829, 884-886, 901-911`.

**S3. Functional Bug (data exposure). P2. [R]**
Where: `GET /lms/sessions` plus the detail sheet. Now: every employee's response carries each session's meeting `url` and `notes`; the sheet prints "Link" and "Joining notes" to anyone and only the Join button is gated on `is_registered`; the form promises notes are "Shown to registered learners". Expect: url/notes returned only to registrants and admins. FE: gating is cosmetic. BE: no registration condition. Fix: null them server-side for non-registrants. Evidence: `LmsSessionController.php:162-166`; `sessions-calendar.tsx:601-608, 621-637`; `session-form-sheet.tsx:459-461`.

**S4. Functional Bug (data loss). P1. [R; Neo4j part I]**
Where: `DELETE /lms/sessions/{id}` and `DELETE …/register`. Now: destroy soft-deletes every registration including `attended`; cancel overwrites `attended`/`no-show` with `cancelled` (also for the learner via "Cancel my registration", shown while attended). `CourseCompletion` ignores deleted and cancelled rows, so course progress and certificate eligibility regress retroactively. No event is emitted, so a graph ATTENDED edge likely persists. The per-attendee "X" removes with no confirmation. Expect: cancel allowed only from `registered`; deleting a held session keeps attendance; confirm dialog. Also: My Learning, Assignments, certificate claim, graph. Fix: status guard, archive instead of delete, confirm. Evidence: `LmsSessionController.php:509-512, 643-660`; `CourseCompletion.php:41-62`; `sessions-calendar.tsx:631-650, 762-774`.

**S5. Synchronization Issue. P2. [R]**
Where: `POST /lms/sessions/{id}/attendance` (also register/cancel). Now: writes registration status and one event. Lesson progress, by contrast, recomputes `lms_assignments.progress/status` and the enrolment status and runs the assessment gate; attendance does none of it. Issue: Assignments and enrolment stay stale; finishing the last item by attendance triggers no completion sync. The event insert is not wrapped in try/catch after the rows were updated, so a store fault returns 500 for a change that happened. Fix: share the recompute helper. Evidence: `LmsSessionController.php:753-788`; `LmsLearningController.php:649-715`.

**S6. Synchronization Issue. P2. [R]**
Where: `GET /lms/sessions/deadlines`. Now: unions `lms_course_enroll.end_date` with no status filter; `completeCourse` overwrites `end_date` with the completion date. Issue: completed courses show as red "course-deadline" chips; for admin one chip per learner, `limit(200)` silently truncates a busy week. Expect: open enrolments only, aggregated per course. FE: shows 2 chips per day, "+N more" is not clickable. Also: Certifications transcript (R3). Evidence: `LmsSessionController.php:297-313`; `LmsLearningController.php:1733-1735`; `CourseOutcomeService.php:258-263`; `sessions-calendar.tsx:369-394`.

**S7. Workflow Gap. P2. [R]**
Where: store/update/destroy/register. Now: editing says "Changes apply to everyone already registered", but no notification, reminder or event is raised on schedule, change, cancel or registration (the only event is `training_attendance.changed`). Expect: notify registrants; reminder before start. FE n/a. BE none. Evidence: `session-form-sheet.tsx:266-269`; `LmsSessionController.php:370-519`.

**S8. Frontend Gap. P2. [R]**
Where: `register` with `learner_id`; `attendance` with `user_ids[]`. Now: BE, service and hook accept both; the UI only self-registers and marks one learner per click. Expect: "Add attendee" picker and "mark all attended". Evidence: `use-sessions.ts:189-196`; `sessions.ts:191-195, 221-240`; `sessions-calendar.tsx:657, 730-761`.

**S9. UI/UX Issue. P2. [R]**
Where: calendar view detail sheet. Now: Edit and Cancel exist only as icon buttons in List view; the sheet opened from the default calendar grid has neither, and empty slots cannot create. The grid has no empty or loading state (spinner only). Evidence: `sessions-calendar.tsx:531-554` vs `567-788`, `342-447`.

**S10. Feature Gap. P2. [R; race I]**
Where: store/update/register. Now: no overlap check for trainer, venue or time; `url` accepted as any string and rendered as an `href` to registrants (no scheme check, Input is not `type=url`); no multi-day or recurring sessions; seat check is count-then-insert without a lock. Evidence: `LmsSessionController.php:565-613, 809-831 (url :825)`; `session-form-sheet.tsx:421-430`; `sessions-calendar.tsx:631-634`.

**S11. Integration Gap. P3. [R]**
Now: search matches `v.trainer_name` only although the grid shows the linked trainer's name (COALESCE), so the "trainers" placeholder misleads; the API returns `trainer_record_email` but the FE type never reads it, so Contact is blank for directory trainers; "Open/Full" KPIs count all future sessions while "Upcoming" is 30 days, so cards do not reconcile; form course picker caps at 200 courses silently. Evidence: `LmsSessionController.php:146-152, 169-170, 216-249`; `sessions.ts:29-59`; `sessions-calendar.tsx:287-291`; `session-form-sheet.tsx:156`.

**S12. UI/UX Issue (Sessions and Records). P3. [R]**
Now: clickable `TableRow onClick` with no tabIndex or key handler (sessions list; every certificate table), so certificate detail, download, verify and re-issue are unreachable by keyboard; view toggle and tab buttons lack `aria-pressed`/tab roles; error banner uses `role="status"`; 9px deadline text; CSV helpers escape quotes only (formula injection) and Sessions export covers the visible week only. Evidence: `sessions-calendar.tsx:107-138, 280, 305-322, 380, 497-501`; `certifications-records.tsx:79-90, 172-176, 345-364`.

## Screen 2: Certifications & Records

**R1. Functional Bug (access control). P1. [R]**
Where: `GET /enrolled_courses` (Transcript tab). Now: the controller reads `user_id` from the request or header, not the token, so any employee can read any colleague's enrolments, status and dates inside the tenant. FE: sends its own id. BE: tenant-filtered via course, user unbound. Also: My Learning, dashboard. Fix: use identity id unless admin. Evidence: `LmsCourseEnrollController.php:47-62, 86-105`; `routes/api.php:1329`; `services/lms/dashboard.ts:243-244`.

**R2. Integration Gap. P2. [R]**
Now: for admin/HR the header says "across your organisation" and Certificates are org-wide, but Transcript, History and "Download Transcript" use only the admin's own enrolments. Expect: one scope, or a learner picker. Evidence: `use-certifications.ts:643-660`; `certifications-records.tsx:282-294, 312-315, 404-445`.

**R3. Functional Bug. P2. [R]**
Now: Transcript "Completed" and History "Due" both print `end_date`. The certify path keeps a pre-set deadline (`end_date ?: today`), `completeCourse` overwrites it, so "Completed" is often the deadline and the original deadline can be lost. Also: Sessions deadlines (S6), Assignments. Evidence: `certifications-records.tsx:438, 502`; `CourseOutcomeService.php:258-263`; `LmsLearningController.php:1733-1735`.

**R4. Synchronization Issue. P2. [R]**
Where: `GET /lms/learning/certificates`. Now: superseded rows are returned and `expiry_state` uses `expires_at` only; FE state maps have no "superseded". After Re-issue the old credential stays in the table, Expired/Expiring KPIs and Renewals Due, so the renewal list never clears. The HR expiry detector excludes superseded; `LmsReportController` counts them. Fix: exclude or label superseded. Evidence: `LmsLearningController.php:1543-1605`; `certifications-records.tsx:58-68`; `CertificationExpiryDetector.php:75-77`; `LmsReportController.php:124-130`.

**R5. Synchronization Issue. P2. [R]**
Where: `POST …/certificates/{id}/reissue`. Now: inserts a row and indexes it only; first issue records `certification.issued` (capability evidence, holder notice), re-issue does not. `CourseCertificateIssuer::find` returns the oldest row, so "already issued" can hand back the superseded certificate. No re-assessment is required for a fresh validity period. Evidence: `LmsLearningController.php:1934-2026`; `CourseCertificateIssuer.php:43-52, 115-134`.

**R6. Functional Bug. P2. [R]**
Now: `verification` state survives closing the sheet and selecting another certificate; certificate A's "Valid credential" renders on B. Reset only after re-issue. Evidence: `certifications-records.tsx:257, 399, 527, 625-639, 714-717`.

**R7. Functional Bug. P3. [R]**
Now: KPI cards and tab badges are computed from the server-searched list, so typing in search changes "Total Earned: All time" and Active/Expired. Evidence: `use-certifications.ts:644-650, 675-683`; `certifications-records.tsx:260-263, 333-343`.

**R8. Functional Bug (credential in URL). P2. [R]**
Now: "Download PDF" is an `<a href>` whose query string carries the bearer token, user and org ids, opened in a new tab; it lands in history, logs and copied links. Expect: short-lived signed URL or authenticated blob. Evidence: `services/lms/learning.ts:525-534`; `certifications-records.tsx:644-652`; `services/core/api-client.ts:343-346`; `lib/laravel-context.ts:69-82`.

**R9. Workflow Gap. P2. [R; absence I]**
Now: Renewals Due is read-only; no learner-initiated renewal; the scheduled expiry sweep targets `s_competency_certifications`, not `lms_certificates`; the only LMS-certificate consumer I found is an HR insight detector. Expect: reminders to holder and manager, renewal path. Evidence: `CredentialExpired.php:34`; `ScanCertificationExpiry.php:160-170`; `certifications-records.tsx:511-525`.

**R10. Backend Gap. P3. [R]**
Now: "Download Transcript" is a client-built CSV of the caller's courses (no server transcript or PDF); detectors honour status `revoked` but nothing in the LMS can revoke; pre-renewal certificates have null `verification_code`, so no Verify. Evidence: `certifications-records.tsx:282-294, 326, 654-665`; `learning.ts:404-405`; `CertificationExpiryDetector.php:77`.

**R11. Frontend Gap. P3. [R]**
Now: API and service support `course_id` and `user_id` filters; screen offers only search and status; org-wide list has no pagination. One failing call in the three-way `Promise.all` blanks the whole screen. Evidence: `learning.ts:479-516`; `LmsLearningController.php:1553-1567`; `use-certifications.ts:643-664`.

## Screen 3: Capability Gap Inbox

**G1. Integration Gap. P3. [R]**
Now: drawer prints `times_seen` ("re-raised N times") but `show()` does not return it (nor `affected_count`, `days_pending`, `jobrole_name`); timestamps print raw. Evidence: `gap-detail-drawer.tsx:171-175`; `CapabilityCourseRequestController.php:317-341`.

**G2. Synchronization Issue. P2. [R]**
Now: "Auto-assigned" counts `course_created` only but opens the Resolved tab (course_created + superseded), so number and list disagree; label says auto although HR maps manually. "People Affected" is `SUM(affected_count)` over open rows, so one person in three gaps counts three. "Days pending" keeps growing on resolved and dismissed rows. Evidence: `CapabilityCourseRequestController.php:257-280, 113`; `capability-gap-inbox.tsx:325-342`; `use-capability-gap-inbox.ts:274-282`.

**G3. Functional Bug. P2. [R]**
Now: department filter compares `row.department`, null whenever affected people span several departments, so the largest gaps vanish when any department is chosen; job-role filter matches only the role that first raised the row; "Severity" column prints "Needs level N" while the filter is a proxy (mandatory and 5+ affected). Evidence: `CapabilityCourseRequestController.php:87-91, 117-121, 155-165`; `use-capability-gap-inbox.ts:72-74, 252-256`; `capability-gap-inbox.tsx:193-202`.

**G4. Workflow Gap. P2. [R; reopen I]**
Now: mapping a course assigns and then deletes all subjects and sets `affected_count=0`; Resolved rows show "Affected 0" and the drawer says "Nobody is currently below the requirement", so who was affected is lost. A `course_created` row never reopens when new subjects arrive (they land in Resolved); drawer offers Reopen only for dismissed/superseded, no un-map. Evidence: `CapabilityGapResponder.php:227-272, 419-440`; `CourseCompetencyMapController.php:224-254`; `gap-detail-drawer.tsx:192-195, 266-276`.

**G5. Integration Gap. P2. [R]**
Now: `dismiss` has no status guard (can dismiss a mapped row, overwriting reasons) and answers HTTP 200 "Request not found." when nothing updated, which the client counts as success. `bulkDismiss` loops sequentially and on failure never reloads or clears the selection, leaving dismissed rows shown as open. In the drawer a failed dismiss/reopen sets `error`, replacing the content with "Couldn't load this request". Evidence: `CapabilityCourseRequestController.php:370-386, 402-418`; `use-capability-gap-inbox.ts:172-197`; `gap-detail-drawer.tsx:112-139, 153-155`.

**G6. Workflow Gap. P2. [R]**
Where: Needs an assessment, dismiss. Now: placeholder says "a reading list: it needs no assessment" and the server says "Say why this course needs no assessment", yet the dialog states learners still cannot be certified. No way to declare a course assessment-free. Evidence: `needs-assessment-panel.tsx:211-212, 265-266`; `CourseAssessmentAlertController.php:79`.

**G7. UI/UX Issue. P3. [R]**
Now: `linkPaper` answers ok with "linked, but the course is still not ready" when `valid=false`; the panel forwards only ok/message so the dialog shows green success and hides the list. `loadPapers` swallows errors and shows "None of your assessments is free to link". Evidence: `CourseAlerts.php:573-579`; `needs-assessment-panel.tsx:281-285`; `use-course-assessment-alerts.ts:133-144`; `link-assessment-dialog.tsx:70-73, 86-98, 111-113`.

**G8. Workflow Gap. P2. [R; race I]**
Where: Map existing course. Now: reads the course's mapping then POSTs the whole set (a destructive sync), so a concurrent edit is overwritten; new items carry no `proficiency_level`; copy promises everyone "gets assigned automatically", but assignment is event-driven and never confirmed in the UI. Evidence: `map-existing-course-dialog.tsx:95-126, 138-142`; `CourseCompetencyMapController.php:196-204, 260-271`.

**G9. UI/UX Issue. P3. [R]**
Now: status tabs and KPI cards are `div onClick`; the map dialog is a custom overlay without `role=dialog`, Esc or focus trap; filter labels lack `for`; search hidden below `md`; dismiss text omits that dismissed rows reopen automatically after the reflag cooldown (default 30 days), clearing the reason; `actionError` banner has no dismiss. Evidence: `capability-gap-inbox.tsx:288, 299-303, 405-413`; `map-existing-course-dialog.tsx:128-136`; `dismiss-reason-dialog.tsx:28-29`; `CapabilityGapResponder.php:395, 419-436`.

**G10. Dead Component. P3. [R]**
Now: hook exports `reopen`, `allRowsCount`, `dismissActionError`, `clearActionError` that the screen never uses; `quickFilter === 'mandatory'` is never set; `jobrole_name` is returned but no column shows it; the "Affected" avatars are three identical generic icons. Evidence: `use-capability-gap-inbox.ts:199-218, 263, 288-310`; `capability-gap-inbox.tsx:203-221`.

## Counts by category (33 findings)

Functional Bug 10 (S1-S4, R1, R3, R6-R8, G3); Synchronization Issue 5 (S5, S6, R4, R5, G2); Workflow Gap 5 (S7, R9, G4, G6, G8); Integration Gap 4 (S11, R2, G1, G5); UI/UX Issue 4 (S9, S12, G7, G9); Frontend Gap 2 (S8, R11); Feature Gap 1 (S10); Backend Gap 1 (R10); Dead Component 1 (G10); Navigation Issue 0 (none found; "Create course/assessment" deep links work: the builder reads `competency_id`, `course_id` and `step`).

## Things I could not tell from source alone

- Whether the graph ATTENDED edge really survives a cancel (Neo4j projector not read) and whether `training_attendance.changed` needs registering in EventCatalogue.
- Whether another scheduler, outside the folders I searched, reminds holders of expiring `lms_certificates`.
- Whether re-issue without re-assessment, and self-registration to course-linked sessions without enrolment, are intended policy.
- Whether a role other than admin/HR can be granted the Gap Inbox menu right (it would then meet 403 and a generic "Try Again").
- Whether `DataTable` and `TableRow` give keyboard activation; whether React in use blocks `javascript:` hrefs.
- Tenant columns on `lms_trainers` and `calendar_events`, and real data volumes (200-row caps).
- Nothing was run: no behaviour here was confirmed at runtime.
