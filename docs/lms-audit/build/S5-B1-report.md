# S5 / track B1 report (items 1, 2, 3, 5; item 4 waits for T2)

Status: items 1, 2, 3 and 5 done. Item 4 (trainer, `LmsSessionController`) NOT started, file untouched. No commits, no `routes/api.php` edit, no `--apply` anywhere, no database but sqlite (tests) and two read-only dry runs on the dev connection `mysql`.

## Files (all new)
- `app/Services/Lms/LmsSidebar.php`: the target tree, the plan (what moves), and an in-memory copy of the `displaySidebarMenu` rule (held / visible / ancestors / viewGrant).
- `app/Console/Commands/LmsRestructureSidebarCommand.php` (`lms:restructure-sidebar`), `LmsGrantTeamLearningCommand.php` (`lms:grant-team-learning`).
- `app/Services/Lms/TeamLearning.php`, `app/Http/Controllers/Api/LmsTeamLearningController.php`.
- Tests: `tests/Feature/LmsRestructureSidebarCommandTest.php` (14), `LmsGrantTeamLearningCommandTest.php` (15), `LmsTeamLearningTest.php` (18), fixture `tests/Support/BuildsLmsSidebarWorld.php`.

## Before / after
- **Sidebar (item 1).** Before: LMS root has Learning / Training & Records / Administration (order tie 475 vs 83), Assessments and Simulation Learning at root level. After: Learn (Overview, My Learning, Learning Catalog, Sessions & Calendar, Certificates & Records, Simulation Learning, My Competency Assessment), Team Learning > Team Progress (new rows, status 1, seen by nobody until the grant), Training Operations (Assignments, Capability Gap Inbox), Administration, Competency Assessments. Access links, status, icons never change; hidden rows 77/78/79/327 and their children are byte-identical after. Sort numbers are unique among ALL siblings including hidden ones (Administration 7, Competency Assessments 9 skip the hidden 4/5/6/8). Visibility is measured with the REAL `displaySidebarMenu` as oracle in the tests: every profile of the live-shaped fixture sees the same leaves before and after, except the 3 deliberately awkward ones, which the command lists and refuses to apply without `--accept-drift`. Learn is granted only when it reveals nothing else (measured by replaying the sidebar rule).
- **Grant (item 2).** Line managers (`reporting_manager`, `department_head`, `executive`): learner leaves + Team Progress with the ancestors they need; `hr_manager`, `hr_executive`, `administrator`: Team Progress. View only (asserted: only `can_view` of an existing row, or a new view-only row, ever differs), roles found through RoleKey (legacy "Administrator" with empty role_key works), a parent is granted only if it reveals nothing else and then NOTHING is written for that group, individual deny untouched, per-organisation (`--tenant` required for apply, `--all` dry run only), before-image + rollback, idempotent. Dry run works before the restructure (plans against the target tree); apply refuses until the restructure ran. Rollback order: grant first, then restructure (restructure rollback refuses while rights exist on the new rows).
- **Team Learning API (item 3).** New; shapes in the controller doc comments. Scope from the caller's role on the server (PeopleScope), 403 "You do not manage anyone" for everybody else, 404 outside scope/tenant, 429 on a second reminder for the same person+course on the same day (a reminder with no course is its own slot), 409 for an already assigned / pending / completed course, 403 for `approve=true` from a non-HR caller.

## Evidence
- Red (feature absent): Team Learning `Tests: 18, Assertions: 18, Errors: 2, Failures: 16`; both commands `Tests: 29, Assertions: 0, Errors: 29`.
- Green: `OK (18 tests, 196 assertions)`, `OK (14 tests, 362 assertions)`, `OK (15 tests, 286 assertions)`; together `OK (47 tests, 844 assertions)`.
- Mutations (each applied alone, suite run, file restored, suite green again): all 13 went red.

| Mutation | Red tests |
|---|---|
| restructure: reveals-nothing guard off | 2 |
| sidebar model: exact-organisation row no longer wins | 3 |
| sidebar model: individual deny ignored | 1 |
| grant: reveals-nothing guard off | 1 |
| grant: roles by `role_key` column instead of RoleKey | 2 |
| team: role gate off | 2 |
| team: executive totals-only off | 1 |
| team: scope off (everyone sees the organisation) | 8 |
| team: caller not excluded from own list | 3 |
| team: reminder throttle off | 1 |
| team: approve gate off | 1 |
| team: already-assigned 409 off | 1 |
| team: pending requests counted as obligations | 3 |

- Neighbours: `--filter "Lms|MariaDb101|CapabilityAlignSidebar|Intelligence"` = 1004 tests; 1 error + 4 to 5 failures (the S1 one comes and goes), none in my files: `LmsProductLearningTest` x2 (known, needs `../g2gf`), three `Intelligence` tests expecting no `cross` domain (a vocabulary change that is not mine), and `LmsCompletionLifecycleTest::test_passing_the_quiz_completes...` (S1, in progress).
- Query count: summary and people are 14 requests-worth of queries for 3 people AND for 300 (about 9 are token/identity overhead); the test asserts equal counts and a ceiling of 16.

## Dry runs on dev (`mysql`, read only)
`php artisan lms:restructure-sidebar` (trimmed):
```
Menu rows: 12 to rename / move / re-order, 2 to create, 3 already as wanted.
Profiles: 111 examined, 34 see some of the LMS today; 111 would keep every leaf as it is; 0 need Learn; 0 cannot be repaired; 0 would newly see a leaf.
AFTER: LMS [4] seen by 34 > Learn [74] 33 (Overview 31, My Learning 32, Learning Catalog 32, Sessions & Calendar 31, Certificates & Records 31, Simulation Learning 7, My Competency Assessment 10) | Team Learning [new] 0 > Team Progress [new] 0 | Training Operations [75] 33 (Assignments 31, Capability Gap Inbox 31) | Administration [76] 29 | Competency Assessments [155] 31
```
`php artisan lms:grant-team-learning --tenant=6`:
```
6 profile(s) in 1 organisation(s): 33 new view-only row(s), 0 row(s) turned on, 0 group(s) NOT granted
administrator 1 profile (2 active users): 2 rows | hr_manager 1 (0): 2 | hr_executive 1 (0): 2 | reporting_manager 1 (0): 9 | department_head 1 (0): 9 | executive 1 (0): 9
```
Dev has zero drift, so on dev the restructure alone writes no right. Live and the other organisations have NOT been measured (not authorised); run the same dry runs with `--connection=live` after the owner's go.

## Decisions for the lead
1. **S5-1 HR executive scope.** The Intelligence map gives `hr_executive` their department only; I followed the owner's "HR sees the organization" (and the Assignments screen). One constant (`TeamLearning::ORG_WIDE`) switches it.
2. **Executive = totals only** (Intelligence rule): `can_see_people: false` in the summary, people/person/remind/request refuse 403. `auditor`, `recruiter`, `employee`, unresolved roles: 403 for everything. The grant gives `executive` the menu as the spec says; its Team Progress screen will show the totals row only. F1 must read `can_see_people`.
3. The caller never appears in their own team (their learning is My Learning).
4. A request's note has no column: it rides in `review_note` until HR decides (the review overwrites it) and stays in the audit row. Manager requests are type `Recommended`; HR's direct assign may pass `assignment_type`.
5. A course the person already completed is a 409 (a re-certification belongs to S2's re-open).
6. `version_note` is null until S2's tables exist; it assumes `sub_std_map.content_version`, `lms_course_enroll.completed_version`, `lms_course_versions(sub_institute_id, course_id, version, change_note)` (guarded, tested with those names). Check against S2 when it lands.
7. Reminders insert one in-app row into `g2g_notification` (event_id NULL, no e-mail path at all); `NotificationDispatcher` is event/template driven and may e-mail, so it was not used. The once-a-day rule is read from that row (`recipient_reason = manager_reminder:<course|all>`).
8. `--accept-drift` exists on the restructure so one odd profile does not block the whole host; without it apply refuses and lists them. Gains (a dormant right coming alive) are reported, never revoked.
9. New menu rows: group page_type NULL, no icon; leaf `page` with `mdi mdi-alpha-s-circle` (the Learn leaves' bullet).
10. Audit types written: `lms.team.reminder_sent`, `lms.assignment.manager_requested`, `lms.assignment.manager_assigned`.

## Not done / not verified
Item 4. Never executed on MySQL or MariaDB 10.1: the Team Learning SQL was only COMPILED with the MySQL grammar (plain derived tables, CASE, COALESCE, LIKE ... ESCAPE; no JSON, windows or CTEs). Column probes on non-sqlite use `SELECT ... LIMIT 1`, as the Intelligence detectors do. No browser test. A request for a person in a tenant-less state is covered by the identity layer only.

## Route lines for `routes/api.php`
Add `use App\Http\Controllers\Api\LmsTeamLearningController;` beside the other LMS imports, and after the `/lms/sessions` block:
```php
// S5 Team Learning (B1). Token only; the role and the scope are decided in LmsTeamLearningController (403 for anybody who manages nobody).
Route::get('/lms/team/summary', [LmsTeamLearningController::class, 'summary']);
Route::get('/lms/team/people', [LmsTeamLearningController::class, 'people']);
Route::get('/lms/team/people/{userId}', [LmsTeamLearningController::class, 'person'])->whereNumber('userId');
Route::post('/lms/team/people/{userId}/remind', [LmsTeamLearningController::class, 'remind'])->whereNumber('userId');
Route::post('/lms/team/request-course', [LmsTeamLearningController::class, 'requestCourse']);
```
Until they are added the tests register these same lines themselves; once added, the tests use the real ones.

---

# Item 4: "I'm teaching" (trainer back end)

Done after T2 and S1 released `LmsSessionController`. I read the file's current state first and changed only what the item needs; T2's guards (admin/HR attendees, tenant checks, 409 rules, the cancel / delete rules) and S1's `syncLearnerOnCourse` calls after register / cancel / attendance are untouched.

## Files
- `app/Http/Controllers/Api/LmsSessionController.php`: new `teaching()`; new private `guardAdminOrSessionTrainer()`, `trainerIdsOf()`, `isTrainerOfSession()`; `attendees()` and `markAttendance()` now call `guardAdminOrSessionTrainer()` where they called `guardAdmin()` (docblocks updated). Nothing else in the file moved.
- `tests/Feature/LmsSessionTrainerTest.php` (new, 14 tests).

## Before / after
- **GET /api/lms/sessions/teaching** (new), shape as fixed: `{status: true, data: {is_trainer, sessions: [{id, title, course_id, course_title, event_date, from_time, to_time, session_type, venue, url, seats_total, registered, attended, no_show, status}]}}`. A trainer = a LIVE `lms_trainers` row with `user_id` = the caller, the caller's organisation, not deleted and not switched off (`status` 0). Their sessions = `trainer_id` names that row, same organisation, not deleted, `event_date` from 30 days ago onwards, ordered by date then time. Counts are by registration status, exactly: `registered` = still to be marked, `attended`, `no_show` (`no-show`); cancelled and deleted registrations count nowhere. Two grouped reads for any number of sessions. Everybody else: 200 with `is_trainer: false` and `sessions: []`. The room password is never returned; the meeting `url` is (it is their own session).
- **GET /lms/sessions/{id}/attendees** and **POST /lms/sessions/{id}/attendance**: before, admin/HR only. After: admin/HR, or the trainer of THAT session. The check is in the database from the token's own user and organisation: the session must be live and in the caller's organisation and its `trainer_id` must name a live, active trainer row of that organisation with `user_id` = the caller. Anything else gets the same 403 and message an employee always got (so the answer never says whether a session exists); the other organisation's administrator still gets 404, admin/HR still pass for every session. Marking attendance by a trainer goes through the unchanged body of `markAttendance`: only registered people, the `training_attendance.changed` event (actor = the trainer) and `CourseLifecycle::syncLearnerQuietly` per learner (S1), asserted.
- A trainer gains nothing else: scheduling, editing, deleting a session and registering somebody else stay 403 (asserted).

## Evidence
- Red (the controller as it was: guards back to `guardAdmin`, no `teaching`): `Tests: 14, Assertions: 44, Failures: 9` (the 5 that pass are the controls: refusals and admin behaviour that already held).
- Green: `OK (14 tests, 98 assertions)`.
- Mutations, each applied alone to the controller, suite run, file restored byte-for-byte (compared): 12 mutations, all red.

| Mutation | Red tests |
|---|---|
| the trainer link no longer checks WHICH session | 2 |
| session organisation scope off in `isTrainerOfSession` | 2 |
| a switched-off trainer still counts | 3 |
| a soft-deleted trainer row still counts | 2 |
| a trainer row of another organisation still counts | 2 |
| `teaching` lists every trainer's sessions | 4 |
| `teaching` 30-day window dropped | 2 |
| `teaching` counts a cancelled seat as registered | 1 |
| `teaching` counts a deleted registration | 1 |
| attendance gate back to admin/HR only | 2 |
| attendee gate back to admin/HR only | 1 |
| the session gate lets any signed-in person through | 2 |

  (My first "cancelled counted as registered" mutation was too weak and survived; I rewrote it to add instead of assign and it went red. Both are in the table above as the one row.)
- Neighbours: `LmsSessionSecurityTest`, `LmsCompletionLifecycleTest`, `LmsAssignmentSecurityTest`, `LmsTeamLearningTest` and the new test together: `OK (128 tests, 760 assertions)`. The wider `--filter "Session|Assignment|Completion|Lms"` run has 1 error + 2 failures, none mine: `LmsProductLearningTest` x2 (known, needs `../g2gf`) and `LmsGovernanceSecurityTest::test_the_response_shapes_the_partner_screens...` (system health gained `scheduler` and `event_reactions` keys from another track).

## Decisions for the lead
1. A trainer switched off in Governance (`status` 0) is not a trainer (one `where` in `trainerIdsOf`). Remove it if "live" should mean only "not deleted".
2. `registered` in the teaching counts is the people still to be marked, not seats taken (seats taken = registered + attended, as the calendar counts them). The screen should label it that way, or add them.
3. The test harness cannot see the new route until it is added, so the test registers the same line itself when missing; once the line is in, it uses the real one.

## Route line for `routes/api.php`
Place it with the other fixed GET routes, right after the `deadlines` line and before `Route::get('/lms/sessions', ...)` (there is no GET `{id}` route, so it cannot be swallowed, but keep it ahead of the `{id}` group as agreed):
```php
Route::get('/lms/sessions/teaching', [LmsSessionController::class, 'teaching']);
```
