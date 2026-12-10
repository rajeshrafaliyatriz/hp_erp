# S2 report: course versions and the publish gate (owner decision D1)

Nothing committed, pushed or migrated. No agents started. No database touched except sqlite in tests. No browser was available: layout and colour at 390 px, dark theme and focus rings are reasoned from the classes and from the fake-DOM tests, and are for the lead's browser check.

## What the owner gets
A course has a **content version** (`sub_std_map.content_version`, starts at 1). Publishing runs through a gate: a course with no live lesson is refused (422); the first publish makes version 1; publishing again with nothing material changed only sets the status; a material change (lessons added, removed, reordered, retitled, or the assessment paper or its questions changed) needs a **change note** (5 to 500 characters) and an **effect** on people who already completed it: `none`, `refresher` (they may take it) or `require` (the course is re-opened for them). A completed person's record is never deleted: the ledger row comes first, the old certificate stays and keeps the version it was earned on.

**Lead's correction applied (product cards).** A course whose `subject_category` is `Product Learning` has no lessons by design: it publishes, re-publishes and versions like any course without the lesson rule (`lesson_required: false` in the dry run, hash built from title + category + type, nobody completes it, so no effect reaches anyone). The dialog and the Publish step never warn a card about missing content. Tests: card publishes with 0 lessons; a renamed card needs its note; an ordinary course with 0 lessons is still refused.

## Register ids
| Id | Before | After |
|---|---|---|
| LMS-001 | Publish = `PUT status 1`; a course with no lesson went live | `POST /lms/courses/{id}/publish` refuses with 422 "A course needs at least one lesson before it is published" (cards exempt); also answers a dry run |
| LMS-198 | "Continue" and "Save as draft" wrote status 0 and unpublished a published course | a save writes the stored status; only Publish and Unpublish change it (pure `statusToSave`, hook and page tested) |
| LMS-005 / 024 | no version of what a learner completed | `completed_version` on the enrolment, `course_version` on the certificate and on the ledger row; a re-opened enrolment keeps its old `completed_version` until it completes again |

## Back end (hp_erp)
New: `app/Services/Lms/CourseVersions.php`, `app/Http/Controllers/Api/LmsCourseVersionController.php`, `tests/Feature/LmsCourseVersionsTest.php`, four migrations. Edited: `EventCatalogue.php` (one event, `course.version_published`, audit consumer only) and **`CourseLifecycle.php` (S1's file, after its report: three small edits, below)**.

- **Publish** (`CourseVersions::publish`): note and effect validated in code (live is not strict); the version row and the status are one transaction; a lost race on the UNIQUE index answers 409 "reload"; `require` re-opens every live completed enrolment (one per person, active people of this organisation only): ledger row, `completed_at` nulled, `completed_version` kept, then `CourseLifecycle::syncLearner`, which completes again at once anyone with nothing outstanding; everyone else gets an assignment (`source` = `version`, due in `due_in_days`, default 30, 1 to 365, provenance columns written only if the table has them). Each person is re-opened in their own try: one failure does not stop the rest (`failed` count in the answer). After the publish the "Needs an assessment" alert is synced, as the old status save did.
- **Learner calls**: `GET /lms/learning/course-versions` (own enrolments only: `course_id, content_version, completed_version, new_version_available, change_note, published_at, after_completion`, plus `status, reopened, version, left_to_do`); `POST /lms/learning/courses/{id}/refresher` re-opens the caller's own completed enrolment (ledger first, sync, audit `lms.enrolment.refresher_taken`); anyone else's course: 404, not completed or no newer version: 409.
- **Stamps**: `CourseVersions::stampCompletion` (enrolment `completed_version`, certificate `course_version` once). An enrolment completed before versions existed reads as "the version that was current on the day it was completed" (date against the log), never as the newest.
- **Edits in S1's `CourseLifecycle.php`** (all inert while `content_version` does not exist, so S1's own 60 tests are unchanged and green):
  1. `syncLearner`: before the `certified` and `awaiting` returns, `CourseVersions::settleReopened(...)`. Without it a re-opened learner who holds a certificate (every completed learner of an assessed course) could never be completed again: the door leaves them alone. It touches only an enrolment this slice re-opened, only when every lesson is done and the learner passed the paper the course has now.
  2. `appendHistory`: a row that names no version is written with the course's current version (`installedVersionOf`), **before** the duplicate check, so "the same assessment completion twice is one row" still holds once rows carry a version.
  3. `appendHistory`: after the insert, a fresh completion stamps the enrolment and the certificate.
  One change I wanted (drop the version from the duplicate check) was refused by the permission classifier; I did not work around it, and item 2 makes it unnecessary.
- **Baseline**: a live course with no log gets version 1 ("Version history starts here.") the first time an author opens its history (`GET .../versions`); a draft gets none. This is the only write a read makes. It means courses that are live today need no data step; if you prefer one explicit step, a `lms:baseline-course-versions` command (dry run first, DB-RULES 8) can write them all at once.

### Migrations (guarded by information_schema, repeatable, `down()` removes only what `up()` added, run NEVER on mysql/live by me; sorted after `2027_01_10_095200`)
- `2027_01_10_100000_add_content_version_to_sub_std_map.php`: `alter table sub_std_map add content_version int unsigned not null default '1'`
- `2027_01_10_100100_create_lms_course_versions_table.php`: `create table lms_course_versions (id bigint unsigned not null auto_increment primary key, sub_institute_id bigint unsigned not null, course_id bigint unsigned not null, version int unsigned not null, change_note varchar(500) null, after_completion varchar(10) not null default 'none', lesson_count int not null default '0', content_hash char(40) not null, quiz_paper_id bigint unsigned null, published_by bigint unsigned null, published_at datetime not null, created_at timestamp null) default character set utf8mb4 collate 'utf8mb4_unicode_ci'; alter table lms_course_versions add unique uq_lcv_course_version (sub_institute_id, course_id, version)`
- `2027_01_10_100200_add_completed_version_to_lms_course_enroll.php`: `alter table lms_course_enroll add completed_version int unsigned null`
- `2027_01_10_100300_add_course_version_to_lms_certificates.php`: `alter table lms_certificates add course_version int unsigned null`

DDL printed by Laravel's MySQL grammar (`s2-ddl.php`), not executed; the names the Team Learning API reads are exactly as agreed. Not verified: MariaDB 10.1.

### Routes for `routes/api.php` (exact lines, tested through the real `anyaccess` middleware in `test_the_route_lines_given_to_the_lead_enforce_the_same_gate_through_the_real_middleware`)
```php
// S2 (9 Dec 2026), owner decision D1: course versions and the publish gate. Same gate as PUT /lms/courses/{id}: administrator, HR, or the EDIT right on the Course Builder page.
Route::post('/lms/courses/{id}/publish', [App\Http\Controllers\Api\LmsCourseVersionController::class, 'publish'])->whereNumber('id')
    ->middleware('anyaccess:admin+hr,/module/lms/administration/course-builder@edit');
Route::get('/lms/courses/{id}/versions', [App\Http\Controllers\Api\LmsCourseVersionController::class, 'versions'])->whereNumber('id')
    ->middleware('anyaccess:admin+hr,/module/lms/administration/course-builder@edit');
// any signed-in learner, own data only (the controller reads the token's user)
Route::get('/lms/learning/course-versions', [App\Http\Controllers\Api\LmsCourseVersionController::class, 'learnerVersions']);
Route::post('/lms/learning/courses/{courseId}/refresher', [App\Http\Controllers\Api\LmsCourseVersionController::class, 'refresher'])->whereNumber('courseId');
```
Place them beside the audience routes (about line 1624). `?preview=1` (or a body `preview=1`) on the publish route is the dry run. The controller asks the same author question again from the token, so it also refuses without the route middleware.

## Front end (g2gv0)
New: `lib/lms/course-versions.ts` (pure rules), `components/domain/lms/course-builder/publish-version-dialog.tsx`, `course-version-panel.tsx`, `components/domain/lms/delivery/course-version-banner.tsx`. Changed: `services/lms/course-builder.ts` (version service, types, `sessions_count`), `hooks/use-course-builder.ts`, `create-course-page.tsx`, `hooks/use-my-learning.ts`, `learning-delivery-workspace.tsx`, `catalog/course-details-sheet.tsx`. `services/lms/index.ts` is another track's and was not touched (it re-exports `course-builder`).

**Design direction (impeccable, then unslop; polish mode on two work screens, so the incumbent kit and tokens stay):**
- Product: the Course Builder and My Learning of a training platform: an author publishes a new version and decides what it means for people who finished; the learner sees the change and levels up.
- Character: calm, exact, plain-spoken.
- World: a controlled document's revision log: version tags, dated notes, who changed what.
- Moments: the publish dialog (each choice says in numbers who it reaches) and the version history in the Builder rail. No new colour; the accent marks only the chosen option and the one banner.
- Signature: the `v3` tag, one small tabular-numeral badge, identical in the Builder rail, the history list and the Catalogue sheet.

### Components and their states
1. **PublishVersionDialog** (only for a material change on a course that has a version). *Ready*: note empty, "Leave them as they are" chosen, the count of completed people stated. *Invalid*: the box is marked, the error is text under it, focus goes to it, nothing is sent. *Require*: a "Days to finish" box appears (empty = 30; 1 to 365). *Assessment replaced*: one extra line. *Nobody completed*: "this choice reaches no one". *Sending*: every control held, button shows a spinner and "Publishing", Escape and the overlay do not close it. *Refused*: the server's sentence in a `role="alert"` inside the dialog, what was typed is kept. Native radios (arrow keys work), accessible names, 390 px: full-width stacked buttons, `100vw - 2rem` wide, scrolls inside 90% height. Focus returns to the Publish button through a ref (it is disabled while the course saves, so the browser would otherwise drop focus).
2. **CourseVersionPanel** (Builder rail). *Unsaved course*, *loading* (skeleton, `aria-busy`), *error with nothing* (alert + Try again), *empty draft* ("Version 1 is made the first time you publish"), *populated* (badge, "Version 3, published 9 Dec", latest note, newest three versions, "Show all N" with `aria-expanded`), *unpublished* (says the version stays on record), *refresh failed* (last good copy kept, alert above it), *long note* (wraps).
3. **Builder page**: "Save as draft" reads "Save changes" on a published course and says "The course stays published"; "Publish course" / "Publish changes"; "Unpublish" (published only, asks first, focus returns to Publish); a quiet hint with a button to the lessons step when an ordinary course has none (never for a card); the "Count live sessions toward completion" switch (on by default, sent every save); the message banner is now `role="status"` / `role="alert"`; a publish that asked for a note stays on the page to show "12 people re-opened: 9 up to date at once, 3 given an assignment", a plain publish leaves for the catalogue as before; a 422 sends the author back to step 2 with the server's sentence.
4. **CourseVersionBanner** (My Learning, in the course). *Nothing* for an up-to-date learner. *Refresher*: "A new version of this course is available: <note>", "Take the refresher" (primary) and "Not now" (secondary, remembered for that version in the browser session; storage blocked = until reload). *Taking*: both held, spinner, `aria-busy`. *Refused*: the server's sentence in the page's error line, banner stays, button free again. *Re-opened*: "Updated course: <note>", "2 lessons and 1 session left. Your earlier completion is kept.", no buttons, shown even after "Not now"; focus moves to it after a refresher. *Long note*: four lines then clamped (full text in the tooltip). 390 px: actions stack under the words.
5. **My Learning list and header**: a card says "New version available" or "Updated, finish what is new", else "Completed on version N"; the course header says "Completed on version N". A failed version call never costs the learner their course list.
6. **Catalogue sheet**: "Version" (`v3`, "published 2 Apr 2025") and "Last change" (note) for people who may author; others see the version number from the course record and no extra call; a log that cannot be read falls back to the number alone, without an error.

## Evidence
- **PHPUnit** `tests/Feature/LmsCourseVersionsTest.php`: `OK (55 tests, 484 assertions)` (sqlite in memory; real controllers, real Sanctum tokens, the lesson and quiz calls of a learner, the real `anyaccess` middleware).
- **Red first, honestly**: the service and its tests were written in one pass, so there was no run against absent code. The red evidence is the mutation proof below, plus the two hook tests, which go red the moment the edits in S1's `CourseLifecycle.php` are undone.
- **Mutation proof** (one guard undone at a time in the real source, restored byte-identical and checked by SHA-256 after every run; scripts `s2-mutation-proof*.py` and `s2-fe-mutation-proof*.py` in the scratchpad): 48 distinct PHP mutations (gate, card exemption, hash, note and effect limits, dry run, status, counter, every re-open guard, tenant of the course, of the person and of the enrolment, stamps, the three hooks in `CourseLifecycle.php`, the controller's author gate, VIEW-is-not-EDIT, token-only refresher, audit, catalogue entry): 46 red, 2 equivalent (the lesson's position in the hash is implied by the order of the list; the conditional UPDATE in the re-open is now behind the in-transaction recheck). The first sweep had 5 survivors; each got a test and went red, except those two. 21 FE mutations in the rules, hook, page, dialog, panel, banner, workspace and sheet: all red after two tests were made stricter (the page staying on the dialog publish, focus return).
- **Neighbours** (`--filter 'Course|Lms|Completion|Outcome|Assessment|Certificate|Alert|Event|Assignment|Session|Quiz|Enrol|Achievement|Overdue'`, 1131 tests): no failure of mine. The same 4 known failures as S1's baseline (`LmsProductLearningTest` x2, `GtmEventsTest`, `ProductDrivenDiscoveryTest`), plus one that is not mine: `LmsGovernanceSecurityTest::test_the_response_shapes_the_partner_screens_read_are_unchanged...` fails because another track's `LmsGovernanceController` now returns `scheduler` and `event_reactions` in system health. A second filtered run hit `LegacySkillMigrateTest` requiring a Docs draft path that does not exist (unrelated).
- **Front end**: `node --import tsx --test` on the five S2 files: 38 (rules) + 31 (dialog, panel, banner) + 16 (the real Course Builder page) + 10 (the real My Learning workspace) + 4 (Catalogue sheet) = 99, all green; the whole `lib/lms` folder (including the Sessions and Team Learning tests of other tracks) 219 of 219. `tsc --noEmit`: no error in any file I touched (the repo's known unrelated errors are in `lib/signals` and `lib/intelligence-center` tests). eslint: clean on every file I touched.
- The page tests mount the real `CreateCoursePage`, `LearningDeliveryWorkspace` and `CourseDetailsSheet` in a fake DOM with only the network replaced, and run axe on the markup (colour contrast is a real-browser check). They also check that focus returns to Publish after the dialog and after Unpublish. eslint's two errors in `course-audience-panel.tsx` are in a file I did not touch.

## Decisions for you to confirm
1. **Notifications**: none are sent. The event is audit-only; a re-opened person finds the course in My Learning, Assignments and the card marker. Telling them by inbox or e-mail needs a recipient rule and a template.
2. **`settleReopened` is a second completion writer** inside S1's door, narrow as described. The alternative (letting a re-opened certificate-holder stay "in progress" for ever) is worse.
3. **Same paper, edited questions**: the old pass stands. A **replaced** paper must be passed again. If the owner wants edits inside a paper to force a re-take too, the log needs a second hash.
4. **No unpublish endpoint**: the explicit Unpublish is the existing `PUT /lms/courses/{id}` with status 0, as the spec says it never changes the version.
5. **People re-opened by `require`** are the newest live enrolment of each active person of the organisation (a disabled account is not touched, and the dialog counts the same people).
6. The `lms_assignments` row of a re-opened person is pointed at the new work (status, progress, `due_date`, `source` = `version`) rather than duplicated; this overwrites an earlier `source` such as `competency` on that row.

## Not done
- No browser check; no 390 px, dark-theme or focus-ring screenshot.
- The S1 call-sites for `LmsCourseEnrollController` (override) are still for the lead; this slice only reads the ledger.
- `course.version_published` has no reactor by design.

## Lead's follow-up after integration (9 Dec 2026, evening): the gate also had three back doors
Reading `LmsCourseController` after the S2 routes went in showed that the lesson gate of LMS-001 existed only on `POST /lms/courses/{id}/publish`. Three older writers still put status 1 straight onto `sub_std_map` with no lesson check and no version row (read in source, then proved by the tests below going red when the guard is off):
- `PUT /lms/courses/{id}` with `status: 1` (the old wizard's Publish);
- `POST /lms/courses` with `status: 1` (a new course has no lesson, so this creates an empty live course);
- `POST /lms/courses/bulk` with `action: activate` (the catalogue toolbar).

Now closed with one shared question, `CourseVersions::goLiveRefusal($courseId, $category)` (live lesson count, deleted lessons ignored, Product Learning cards exempt):
- **update**: asked only when the course moves from draft to live (`status` was not 1). Saving a course that is already live never starts to fail, and taking one offline is always allowed.
- **store**: a new course with status 1 is refused unless it is a card. The new front end only ever creates drafts (`statusToSave(null, 'draft')` = 0), so nothing it does changes.
- **bulk activate**: courses already live are left alone; empty drafts stay drafts and are named in `data.blocked`; the message says "N left as a draft because it has no lesson"; if nothing is left to activate the answer is 422. `skipped` no longer counts the blocked ones. The catalogue screen already shows the server's `message`, so it needs no change (only the `CatalogBulkResult` type gained `blocked?`).

Evidence: `tests/Feature/LmsCourseGoLiveGateTest.php` 9 tests, 35 assertions, green. 13 mutations (guard off or inverted in the service, the update route, the store route and the bulk route, the deleted-lesson filter, the card exemption, the "already live" exemption, the all-blocked 422, the `blocked` list), all red; both source files restored byte-identical (SHA-256 checked after every run). `LmsCourseBuilderRightsTest` now creates its probe course as a draft (`status` 0) because a created-live empty course is exactly what the gate refuses; its seven tests are green and its rights assertions are unchanged.

**Residual, honest:** an author can still reach status 1 on an empty course by writing the database directly, and a course that is live today with no lesson stays live (what to do with such courses is the owner's call; I have not counted them per tenant outside Product Learning cards, which are empty by design).
