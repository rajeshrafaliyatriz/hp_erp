# S0 track T1 report: enrolment ownership (LMS-038, LMS-076, LMS-039, dashboard menu)

Nothing committed or pushed. No route change needed. No other agents started. Database used: sqlite in tests only.

## Per register id

| Id | Before | After |
|---|---|---|
| LMS-038 PUT | Any signed-in user set any enrolment (own or colleague's) to `completed`/`in-progress`, no lesson check. | 403 for everyone except admin/HR, including the owner of the row. Admin/HR `completed` needs `reason` (5 to 500, else 422) and writes an audit row (from, to, user, course, reason, actor). Admin `in-progress` needs no reason but is audited. F-71 tenant checks kept (foreign row: 404). |
| LMS-038 DELETE | `user_id` from body; any user deleted any colleague's enrolment. | Learner: own enrolment only (user from token, body optional). Naming someone else: 403 (not turned into a delete of their own). Completed enrolment: 409 for a learner. Admin/HR may name a user (must be in the tenant, else 404) and may remove a completed one; audited when it is someone else's or a completed one. |
| LMS-076 POST | Course rules only when status was `enrolled`; `user_id` from body; a learner created `completed` for a colleague. | Enrolled user = token user. Naming someone else: 403 unless admin/HR. Learner status other than `enrolled`/`pending`: 422, nothing stored. Learner requests always go through `checkEnrolmentEligibility`, so status is `enrolled` or `pending` by the course rules. Admin/HR: `in-progress` as before; `completed` needs reason + audit row; `enrolled` still runs the rules. |
| LMS-039 reads | `index`, `available` (routes `/enroll`, `/enrolled_courses`, `/available_courses`) read any `user_id` from body/query/header; 422 if absent. | User = token user. A `user_id` (body, query or header) naming someone else is honoured only for admin/HR, and that person must be in the caller's tenant (else 404). (Superseded by the Follow-up: a non-admin naming someone else now gets 403.) `user_id` is now optional. |
| LMS-003 (cause) | `completed` with no progress reachable through the dashboard menu. | The two menu items are gone; the PUT behind them is admin-only. |

## Files and lines
- `app/Http/Controllers/lms_course_enroll/LmsCourseEnrollController.php` (841 lines): trait now `ResolvesLmsIdentity` (includes `ResolvesApiIdentity`); class comment rewritten (it said user_id was deliberately not confined); `index` L55, `available` L142 (use `readSubjectId`); new helpers `isAdminOrHr`, `namedUserId`, `readSubjectId`, `completionReasonError` L397-452; `store` L453-605; `update` L612-722; `destroy` L724-841.
- `tests/Feature/LmsEnrolmentSecurityTest.php` (new, 38 tests).
- g2gv0 `components/domain/lms/dashboard/widgets/course-widgets.tsx`: removed "Move to in progress" and "Mark as completed", the two flags behind them and the unused `CheckCircle2` import; the row menu now shows only when the row has an enrolment id and is not completed (the server refuses to remove a completed one, 409). `onSetStatus` is now an optional, unused prop (see decision 3).
- g2gv0 `hooks/use-lms-dashboard.ts`, `services/lms/dashboard.ts`: comments only, plus `reason?: string` on `EnrollmentUpdatePayload`.

## Evidence (PHPUnit, in-memory sqlite)
- RED, new test file against the unfixed controller: `Tests: 38, Assertions: 83, Failures: 26.` (12 controls passed: learner self-enrol, approval gives pending, rules still refuse, admin enrols, HR and legacy admin, cross-tenant 404s, own delete, no-token 401, admin reading another user.)
- GREEN after the fix: `OK (38 tests, 153 assertions)`.
- The original probe `Docs/lms-audit/_evidence/probes/EnrolmentOwnershipProbeTest.php`: was `Failures: 4` of 5, now `OK (5 tests, 7 assertions)`.
- MUTATION proof (each guard undone one at a time on a scratch copy, run, then the fixed file restored; `cmp` against the saved fixed copy says identical, `grep` finds no leftover `if (false)`):
  - update admin gate removed: 4 red (own, colleague, in-progress, identity-cache test)
  - store colleague check removed: 3 red
  - store learner status limit removed: 2 red
  - store eligibility back to enrolled-only: 1 red
  - destroy colleague check removed: 1 red
  - destroy completed guard removed: 1 red
  - reads honour any named user: 2 red
  - reason never demanded: 2 red
  - audit calls disabled: 5 red
  Final `git diff --stat` of the controller shows only the intended change.
- NEIGHBOURS: `phpunit tests/Feature --filter 'Course|Lms|SkillProgress|Enrol'`: 412 tests, 34 failures + 1 error, none in this track. They are `LmsAssignmentSecurityTest` (20) and `LmsSessionSecurityTest` (13), the other tracks' red-first tests, and `LmsProductLearningTest` (2, reads `../g2gf/public/learning/product-learning/g2g.html`, a sibling checkout that is not here). No existing test exercises `LmsCourseEnrollController`. I could not run the pre-change baseline of those (no stash, other tracks are editing).
- FRONT END: `tsc --noEmit` 13 errors, all in `lib/signals/*` and `lib/intelligence-center/*` test and model files; none in my three files and none in `lms-dashboard.tsx`. `eslint` on my three files: exit 0, no output.

## Not done, and why
- (Done in the Follow-up) The dead status-change code, including the `lms-dashboard.tsx` lines, is removed.
- Browser test of the dashboard: not run.
- (Done in the Follow-up) Duplicate enrolment is now a 409.
- The `status` request value `pending` from admin/HR is stored as given (as before).

## Decisions for you to confirm
1. Learner naming someone else on write endpoints (POST, DELETE): I return 403 instead of ignoring the name. Ignoring would enrol or un-enrol the caller themselves, which is not what they asked. Your brief said "ignore the body" for DELETE; the dashboard and catalogue always send the caller's own id, so no real client is affected.
2. (Resolved in the Follow-up: reads now answer 403; AI assistant effect described there.)
3. (Resolved in the Follow-up: dead code removed end to end.)
4. Admin/HR means `lmsRoleMatches(['admin','hr'])`. The register's expected line also lists "the manager of that person" for reads; managers (`reporting_manager`) are not covered. On the app host `role_key` is NULL, and the legacy-name fallback only knows profile names `admin`, `organization administrator` and `hr`; an HR profile with another name will not count as HR here.
5. Audit rows: entity `enrolment`, action `status_override` (PUT, and POST of `completed`) and `removed` (admin delete). Type is `lms.enrolment.status_override`. Admin in-progress changes are audited too, without a reason.
6. The new Unenroll-hiding for completed rows in the dashboard widget is my addition beyond "remove two items"; revert that one line if you prefer the 409 message to show instead.

## Follow-up (lead's three changes, same day)

**1. Reads: 403 for a non-admin naming someone else.** `readSubjectId` now answers 403 `Only an administrator or HR can view the courses of another person.` when the caller is not admin/HR and names a different `user_id` (query, header or JSON body) on `/enroll`, `/enrolled_courses`, `/available_courses`; naming yourself or nobody works as before; admin/HR unchanged (404 for a person outside the tenant). Tests: `test_a_learner_naming_a_colleague_on_a_read_is_refused_with_403` (3 routes x 3 forms, no `data` in the body), `..._naming_themselves_on_a_read_is_fine`, `..._naming_a_user_of_another_organisation_is_refused_too`, and the available-courses flag test now expects 403 for alice naming bob.
AI assistant (`lib/ai/backend/module-catalog.ts`, `lms.enrolled_courses`, not changed): for a non-admin asking about a colleague, `employeeId` becomes `user_id`; Laravel's 403 is classified `forbidden` in `laravel-gateway.ts`, so `module-data.service.ts` returns `status: "unavailable"`, `reason: "forbidden"`, `message: "Only an administrator or HR can view the courses of another person."`. The assistant is told the data is unavailable and why; it no longer receives the caller's own list under the colleague's name. Asking about oneself, or as admin/HR, is unchanged.

**2. Dead status-change code removed (g2gv0).** Grepped all of g2gv0 first (only these files used it): removed `setCourseStatus` and `onSetStatus=` from `lms-dashboard.tsx`; the `setCourseStatus` callback, its interface member, return entry and the `EnrollmentUpdateStatus` import from `hooks/use-lms-dashboard.ts`; `updateEnrollment`, `EnrollmentUpdatePayload` and `EnrollmentUpdateStatus` (and with them the `reason?` field, which nothing else used) from `services/lms/dashboard.ts`; the optional `onSetStatus` prop and its import from `course-widgets.tsx`. `tsc --noEmit`: 13 errors, the identical set as before this change (all in `lib/signals/*` and `lib/intelligence-center/*`), 0 new, none in the four files. `eslint` on the four files: exit 0, no output.

**3. One live enrolment per person and course (LMS-005 family).** In `store`, after the tenant checks and before the reason and course-rule checks, any live (`deleted_at` null) enrolment of the target user on the course in any status gives 409 with a message by status and `existing: {id, status}`; nothing is inserted; admin/HR meet the same rule (a refused override writes no audit row). A soft-deleted row does not count. Tests: `test_enrolling_again_in_a_course_one_already_holds_is_refused_with_409`, `test_a_completed_course_cannot_be_enrolled_in_again`, `test_pending_and_in_progress_enrolments_also_block_a_second_one`, `test_admin_and_hr_meet_the_same_rule_for_any_status_they_ask_for`, `test_after_the_enrolment_is_removed_a_new_one_is_allowed`, `test_the_duplicate_rule_is_per_user_and_per_course`. Front end: no change needed. The catalogue handler (`learning-catalog.tsx` `enrol`) and the dashboard hook `enroll` both show the server's `message` verbatim (the API client lifts `message` from the 409 body) in their banners, and the catalogue re-reads the enrolled ids after every attempt, so a stale card flips to "Enrolled". Not guarded: two simultaneous POSTs can still both pass the check (no unique index; a migration is outside this track).

**Evidence (PHPUnit, in-memory sqlite).**
- RED, new and changed tests against the previous controller: `Tests: 46, Assertions: 172, Failures: 7` (3 read tests, 4 duplicate tests; the removal and per-user controls passed).
- GREEN: `OK (46 tests, 224 assertions)`; the original probe still `OK (5 tests, 7 assertions)`.
- MUTATION (one guard undone at a time, fixed file restored and `cmp`-identical, no `if (false)` left): update admin gate 4 red; store colleague check 3; store learner status limit 2; eligibility enrolled-only 1; destroy colleague check 1; destroy completed guard 1; **reads 403 removed 3 red**; reason never demanded 2; all audit calls disabled 5 red (1 error); **duplicate guard removed 4 red**; **duplicate guard counting removed rows 1 red**.
- Not re-run: the neighbour filter (`Course|Lms|SkillProgress|Enrol`) after these changes; nothing else touches this controller and its earlier result is above.

**S1 override record (CourseLifecycle::recordOverride, the lead's two call sites).** 8 new tests in `LmsEnrolmentSecurityTest` (now 54 tests, 269 assertions, green; probe still 5/5): admin PUT and admin POST to `completed` stamp `completed_at` and append exactly one `override` row for that user and course; PUT completed to completed, and an existing `completed_at`, add nothing and move nothing; in-progress, 403, 409 and 422 paths write no record; and an override still returns 200 with the column and table both absent, only the table, or only the column. Red (both call sites commented out): 5 failed; mutations, each restored and `cmp`-identical: POST site only 1 red, PUT site only 4 red, previous status passed as null 1 red, PUT guard widened to any status 1 red, POST guard widened to any privileged create 2 red. Note: the controller file is now CRLF throughout (it was LF; it became CRLF when the call sites were applied), which I left alone.
