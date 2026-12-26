# S2 report: "My interviews" for employees (read-only list + candidate brief), wave 1, 26 Dec 2026

Builder S2. No git write, no migrate, no artisan except `route:list`, no browser, no agents started. Started 13:09, every gate green at 14:00 (box 120 min, so about 51 minutes used). Everything below was read in the source or run in place; what was only read and not run is said so.

## 1. Item table (item | what changed, file:line | the test | not done and why | seen and not fixed)

| # | Item | What changed | The test | Not done / why |
|---|---|---|---|---|
| 1 | Routes | `routes/talent_interviews.php:25-30`: `GET api/me/talent/interviews`, `.../{id}`, `.../{id}/resume-link` (`api.token` only; the resume link adds `ThrottleByTokenOwner:interview-resume,20,10`). Controller `App\Http\Controllers\Api\Me\MyTalentInterviewsController` (`index` L40, `show` L55, `resumeLink` L69). | `MyInterviewsTest` routes + 401 + throttle (21st request = 429, another person not held up) | none |
| 2 | `InterviewRoster` | `app/Services/Talent/InterviewRoster.php`: `parse` L58, `userIsOn` L69, `interviewsFor` L84 (LIKE pre-filter on the text + exact PHP check; window 120 back / 120 ahead; listing columns only, never `*`), plus the one definition of the status words (`statusKey` L120, `groupOf` L145). Static methods; S4 adds `talent_interview_interviewers` behind the same signatures. | roster data provider (21 shapes), 12 vs 112/120, text search finds only whole numbers | `feedbackController::containsUserId` (L218) and the schedule controller's `interviewersOf` (L792) are untouched, as told; see section 5 |
| 3 | `InterviewBrief` | `app/Services/Talent/InterviewBrief.php`: `listFor` L58 (page 30, `q` search, counts), `upcomingCount` L100, `for` L112, `resumeLink` L154, `resumeKey` L206, `narrowed` L413. Same 404 body for "not yours" and "missing". `my_scorecard`, `others` null, `feedback_state` `not_available_yet`. | `MyInterviewsTest` (brief, list), `MyInterviewsAssessmentTest` | none |
| 4 | Resume link | `InterviewBrief::resumeLink`/`resumeKey`: key = `public/hp_resume/<one file name>` made from `talent_job_applications.resume_path` (the column is `resume_path`, not `resume_url`), 5 minutes, `{url, expires_at}`, `Cache-Control: no-store, private`, 404 with a sentence when no file / not under the folder / not on the store / cannot sign. The stored public address is never in any payload. | fake disk `digitalocean`: signed url has the key and `expiration=`, never the stored address; nothing in the query chooses the file; non-participant and foreign tenant = the same 404; every odd stored address (traversal, `%2e%2e`, `%00`, `%5C`, other folder) gives no key | none |
| 5 | Summary count | `MyTalentController.php:94` `interviews: {upcoming: n}` and `:784` `upcomingInterviews()` (try/catch, 0 on any failure or absent table). +18 lines, additive. | `MyInterviewsTest` summary x3, `MyTalentRoutesTest`, `MyTalentOnboardingTest`, `MyTalentExitTest` | none |
| 6 | Menu migration (data) | `database/migrations/2027_02_04_080000_add_my_interviews_menu_and_rights.php`: row "My Interviews", `/module/talent-management/my-interviews`, level 2, status 1, parent found by the module's own link `/module/talent-management` (level 1; id 3 only as fallback), appended after the module's last child (no `sort_order` moved), id from the table; VIEW only for every profile that has a view right on the module row (the rule of `110500`, matched on the right, never on `role_key`); one transaction; repeatable; `down()` removes only view-only rows and the row when nothing else grants. NOT applied. | `MyInterviewsMenuMigrationTest` (9 tests, sqlite) | not applied by me, as told |
| 7 | Tests (BE) | `tests/Feature/Talent/MyInterviewsTest.php` (59), `MyInterviewsAssessmentTest.php` (5), `MyInterviewsMenuMigrationTest.php` (9), `tests/Support/BuildsMyInterviewsWorld.php` (new trait; no shared kit edited) | see section 3 | none |
| 8 | FE screens | `components/domain/talent/interviews/my-interviews.tsx` (list, groups Upcoming / Earlier, search through `DashboardFilters`, per-state Panels) and `interview-brief.tsx` (order: interview facts, candidate, resume, screening summary "AI estimate", tests with `Test N of M` + band word + competency bars + "Questions you could ask", shortlist decision label, panel, the quiet line "Your scorecard opens here in the next release."). Also `interview-format.ts`, `use-my-interviews.ts`, `open-resume.ts`, `index.ts`. The brief opens inside the same screen with a Back button; `?interview=ID` opens it directly (the address a later notice will carry). Keyboard: the brief takes focus when it opens (its Back button is the next Tab) and the row that opened it gets focus back on Back. | `lib/talent/my-interviews.test.tsx` | none |
| 9 | Service, map, nav, summary row, bars | `services/talent/me.ts:136` (summary keeps `interviews`), `:212-` `myInterviewsService` (list = every page up to 10, brief, resumeLink; normalisers copy only the fields the screen draws), `types/my-interviews.ts` (new), `types/my-talent.ts:44`, `hooks/content-map-m3.ts:10,28` (bound by link only, no menu id), `lib/gtg-navigation.ts:183`, `components/domain/talent/dashboard/my-talent.tsx` (one linked row "My interviews / N upcoming", only when N > 0), `assessment-competency-bars.tsx` (optional `names`, `detail='band'`, `hideFit`; absent = unchanged), `hooks/use-my-talent.ts:42` (one word: `export` on `useMyResource`, so the new hooks do not copy it). | same FE file + existing suites | `hooks/use-my-talent.ts` is not in my ownership list: one-word edit, justified in section 5 |
| 10 | Tests (FE) | `lib/talent/my-interviews.test.tsx` (44 tests) | see section 3 | no browser (rule 3): the visual check is for the owner on the preview |

## 2. Files (one path per line)

hp_erp, created:
- app/Http/Controllers/Api/Me/MyTalentInterviewsController.php
- app/Services/Talent/InterviewRoster.php
- app/Services/Talent/InterviewBrief.php
- database/migrations/2027_02_04_080000_add_my_interviews_menu_and_rights.php
- tests/Feature/Talent/MyInterviewsTest.php
- tests/Feature/Talent/MyInterviewsAssessmentTest.php
- tests/Feature/Talent/MyInterviewsMenuMigrationTest.php
- tests/Support/BuildsMyInterviewsWorld.php

hp_erp, changed (additive hunks only):
- routes/talent_interviews.php
- app/Http/Controllers/Api/Me/MyTalentController.php

hp_erp, deleted: none.

g2gv0, created:
- components/domain/talent/interviews/my-interviews.tsx
- components/domain/talent/interviews/interview-brief.tsx
- components/domain/talent/interviews/interview-format.ts
- components/domain/talent/interviews/use-my-interviews.ts
- components/domain/talent/interviews/open-resume.ts
- components/domain/talent/interviews/index.ts
- types/my-interviews.ts
- lib/talent/my-interviews.test.tsx

g2gv0, changed (line endings checked with Python before and after: CRLF files still 0 bare LF, LF files still LF):
- services/talent/me.ts (LF)
- types/my-talent.ts (LF)
- hooks/use-my-talent.ts (LF, one word)
- hooks/content-map-m3.ts (CRLF)
- lib/gtg-navigation.ts (CRLF)
- components/domain/talent/dashboard/my-talent.tsx (CRLF)
- components/domain/talent/recruitment/assessment-competency-bars.tsx (LF)

g2gv0, deleted: none. (A temporary `tsconfig.s2-scoped.json` was made for a scoped `tsc` and removed again.)

Never touched: `routes/api.php`, the dirty CRM / GTM files, `feedbackController`, the schedule controller, `InterviewController`, the drawer files, any shared test kit or trait, `CandidatePack` (S1).

## 3. Commands run and results (one process at a time, `--no-coverage --colors=never`)

Back end, `cd C:/Users/MILAN/Downloads/hp_erp` then, one process at a time (in-memory sqlite):

| Command | Result |
|---|---|
| `php vendor/phpunit/phpunit/phpunit tests/Feature/Talent/MyInterviewsTest.php --no-coverage --colors=never` | OK, 59 tests, 490 assertions |
| `php vendor/phpunit/phpunit/phpunit tests/Feature/Talent/MyInterviewsAssessmentTest.php --no-coverage --colors=never` | OK, 5 tests, 69 assertions (the real pack on a real graded paper) |
| `php vendor/phpunit/phpunit/phpunit tests/Feature/Talent/MyInterviewsMenuMigrationTest.php --no-coverage --colors=never` | OK, 9 tests, 49 assertions |
| `php vendor/phpunit/phpunit/phpunit tests/Feature/Talent/MyTalentRoutesTest.php --no-coverage --colors=never` | OK, 2 tests, 46 assertions (named in the brief) |
| `php vendor/phpunit/phpunit/phpunit tests/Unit/Audit/AuditScopeTest.php --no-coverage --colors=never` | OK, 15 tests, 272 assertions (named in the brief) |
| `php vendor/phpunit/phpunit/phpunit tests/Feature/Talent/MyTalentOnboardingTest.php --no-coverage --colors=never` | OK, 24 tests, 148 assertions (same controller, asserts on `summary`; run because I edited `summary()`) |
| `php vendor/phpunit/phpunit/phpunit tests/Feature/Talent/MyTalentExitTest.php --no-coverage --colors=never` | OK, 22 tests, 218 assertions (same reason) |
| `php -l` on the 10 PHP files of section 2 | all "No syntax errors detected" |

Front end, `cd C:/Users/MILAN/Downloads/g2gv0`:

| Command | Result |
|---|---|
| `node --import tsx --test lib/talent/my-interviews.test.tsx` | 44 tests, 44 pass in 7 suites (list 10, brief 17, resume 5, summary row 2, service and map 4, competency bars 4, design gate 2); also `node --import tsx --test lib/talent/closure-fe2-red-tint.test.ts` re-run after my last edit: pass |
| `node --import tsx --test --test-concurrency=2 "lib/talent/*.test.ts" "lib/talent/*.test.tsx"` (the whole folder, once, 91 files, started before my last wording edit in `interview-brief.tsx`, which the file above was re-run after) | 1457 tests, 351 suites, 1457 pass, 0 fail, 10 min 11 s (11 s over the 10 minutes because I held it to 2 files at a time so as not to starve S1). It includes `my-talent-*`, `finish-r2-assessment-format`, `finish-r2-assessment-screen`, `closure-fe2-red-tint` and S1's own tests as they stood at 13:44. Output kept in the scratch folder: `...\scratchpad\w1\S2\S2_fe_talent_folder_run1.txt` |
| `node node_modules/eslint/bin/eslint.js` on every file I created or changed in g2gv0 (incl. the test) | exit 0, no message |
| a scoped `tsc` (a temporary tsconfig, removed again; 2 min) over my files and what they import | 1 error, in `components/domain/hrms/hrit/leave-management/leave-configuration/components/LeaveTypesTab.tsx(227,32)`: not mine, it is one of the known baseline errors; none in my files |

Not run, on purpose (rules 3 and 9): a browser, `next dev`, `artisan serve`, mutants, a cold review, any whole-suite run, a full `tsc`, the migration on any database. What the unit gates cannot show (how the screen looks and wraps on a phone, the pop-up behaviour of a real browser, MariaDB 10.1 behaviour of the two `LIKE` / `information_schema` queries) is for the owner's preview and for the lead's rehearsal.

## 4. What the owner gets, and what is not in it

Gets: Talent Management > My Interviews (after the data migration is applied and the front end is deployed): the interviews the person is on, upcoming first, a search, and for each one a read-only brief (interview facts, candidate summary, resume on request, screening summary, every test as a band with competency gaps and questions to ask, the shortlist decision label, the panel). My Talent shows one linked row "My interviews / N upcoming" when N > 0.

Not in it (by the brief): the scorecard, drafts, submit and the blind-rule data (S4); the guest door (S5); notices and reminders (S6); the fields `mode`, `meeting_link`, `instructions` are READ when the host has them (so S4 needs no change here) but nothing writes them; the HR Interviews tab and drawer are untouched.

## 5. Decisions, source-vs-plan differences, things seen and not fixed

Where the source or the brief differs from the plan (the source wins, as the contract says):
1. Resume link is `GET` (brief and the route-file header), the plan's Appendix B says `POST`. Kept `GET`: it changes nothing, the credential is the bearer header, the interview id is not a secret. The guest door (S5) is a different story (POST only, nothing secret in a URL) and is not affected.
2. The resume column is `talent_job_applications.resume_path`, not `resume_url`. All three writers (CareersController::apply, talent_jobapplicationcontroller store and update) store the FULL public address of an object under `public/hp_resume/` on disk `digitalocean`. The key is `public/hp_resume/` + the last path segment (percent-decoded); an address that is not under that folder, or whose name is `.`, `..`, empty, has a control character or a slash/backslash, gets no key and so no link. The host and the part before the folder are ignored.
3. The parent menu row is the module row found by its own link `/module/talent-management` (level 1); id 3 is only the fallback. Verified: `2026_09_30_110000` (`PARENT = 3`), `110400`, `110500` (`ANCESTOR = 3`, "Talent Management - the container") and the test worlds of `ProcessApi`, `CapabilityGroupSidebarCommandTest` and `CapabilityRecruitmentViewGrantCommandTest` (id 3, parent 0, level 1, that link; the HelpGuide world gives the same link another id, which is why nothing here relies on the id). The migration throws (and writes nothing) if neither is found.
4. Status words: `talent_interview_schedules.status` also holds the hiring side's words about the candidate (`Under Review`, `Pending Review`, `Rejected`, `Selected`), and a non-strict host stores '' for words the ENUM lacks. The interviewer is told only Scheduled / Completed / Cancelled ('' and the legacy `active` read as Scheduled). This is applied to the list, the facts AND to `candidate_pack.interviews[].status` (S1's pack passes the stored word through, so an interviewer could have read `Selected` or `Rejected` of an earlier round there: see the note for S1 below).
5. "Upcoming" = not cancelled, not finished, and the day is today or later in the organisation's own calendar (`TenantClock::today`, India when none is set); an interview with no date yet is upcoming. A Scheduled interview whose day has passed is "Earlier" and still says Scheduled (the status as stored). A cancelled interview is "Earlier" even when its day is ahead, with the chip "Cancelled".
6. Panel names: first and last name of live, enabled people of the organisation only (`tbluser.status = 1`, `deleted_at` null; never `status = 'active'`); never `user_name` (a login can be an e-mail address); the viewer is included and marked `is_me`.
7. Menu row: appended after the module's last child (nothing is moved or re-numbered), icon '', visible. A profile that cannot open Talent Management gets nothing, so an Employee profile WITHOUT a view right on the module row will not see "My Interviews": run the read-only probe in the migration header before applying (`SELECT COUNT(DISTINCT profile_id) ...`).
8. The front end asks for every page of the list (30 per page, up to 10 pages) and searches the rows it has; the server also takes `?page=` and `?q=` (tested) for other consumers.
9. The resume is opened with a tab that the press opens FIRST (blank, `opener` cleared, as `rel="noopener"` does), then sent to the signed address when it arrives; a pop-up blocker's refusal leaves an ordinary link with `rel="noopener noreferrer"`. The signed address is validated as http(s), is never stored and is not on the page after use.

Narrowing done in `InterviewBrief::narrowed()` (L413), always by taking away, never by adding a key the pack's allow-list left out, and never by copying the allow-list: `resume` becomes `{has_file}`; `verdict` becomes `{value, label}` (the reason and the decider are withheld; S4 lifts this once the viewer's own scorecard is in); the status words of `interviews[]` become the interview's own three. A pack that says `audience` is not `interviewer` is refused with an exception (500), never sent.

For S1: `CandidatePack::interviewerIds()` (private) can now call `InterviewRoster::parse()`: it reads every shape yours reads (including `{"id":..}` / `{"user_id":..}` records) plus a JSON string holding a list. Please also consider mapping `interviews[].status` to the interview's own words inside the pack (the stored column holds hiring decisions); the brief narrows it anyway.
For S4: the extension points are `InterviewBrief::narrowed()` (reason / decider), `facts()` (already reads `mode`, `meeting_link`, `instructions` when the columns exist and never `additional_notes`), `rows()` (add `feedback_state`, `overdue`), `MyTalentController::upcomingInterviews()` (add `feedback_due`), and `InterviewRoster::interviewsFor()` / `userIsOn()` (read `talent_interview_interviewers` behind the same signatures). `feedbackController::containsUserId` and the schedule controller's `interviewersOf` are the two private copies to repoint at `InterviewRoster::parse()`; they differ from it in small ways, read in source: `interviewersOf` reads the RAW column, and for a JSON string such as `"12,15"` it splits the text with its quotes still on, so nothing numeric is left and the panel reads as empty; it also accepts any numeric text through `intval`, so `"12.5"` reads as 12. `containsUserId` is handed the model's already-decoded value and compares trimmed strings, so it is only as good as that cast. (Read in source, not run.)

One dependency to know: `MyInterviewsAssessmentTest` is built on S1's `tests/Support/BuildsCandidatePackWorld.php` (and the existing `BuildsTalentAssessmentWorld` / `BuildsHiringStagesWorld` under it) and calls `competencySitting`, `sittingService`, `assessmentTemplate`, `hsPerson`, `hsToken`; if S1 renames one of those helpers, that one file needs the same rename. `MyInterviewsTest` has its own world and depends on nothing of S1's except the real `CandidatePack` class in one test (the sentinel scan) and the `CandidatePack::INTERVIEWER` constant.

Seen and not fixed (not mine, or out of the brief):
- Three copies of the interviewer parser now exist until S1 and S4 repoint theirs (see above).
- `MyTalentController::openInternalJobs()` uses `Schema::hasTable` on the mysql path (pre-existing, contract rule 6 says not to); one line, not touched.
- `talent_interviewschedulescontroller::store()` validates `status` against a list that holds `Accepted` and `active`, which are not in the ENUM: strict dev refuses them, live stores ''. My code reads '' as Scheduled.
- Read in source: the HR form's `store()` names the resume `resume_<tenant>_<first>_<middle>_<last>.<ext>` and its `update()` drops the tenant; both are built from the candidate's name, so two candidates of one name overwrite each other's file in the public folder (the public careers form uses the posting and the time and does not have this). Plan risk 2: the signed link hides the hand-out, not the object.
- A resume that is on the application row but not on the store (or an application whose `resume_path` is not under `public/hp_resume/`) shows the button and answers "The resume could not be opened. It may not be on file. Ask HR for it." (a 404 with that sentence); the pack's `has_file` only knows the column.
- The rest of the dirty tree (CRM / GTM, `routes/api.php`, `routes/gtm.php`) was not opened.

Order of release (the sidebar row appears as soon as the data migration runs): deploy the front end first (the content map already binds the link), then the back end, then apply `2027_02_04_080000` last, with the owner's go and a `zz_probe_` rehearsal as DB-RULES.md asks. Until it is applied nothing new is visible.

Disclosure: I ran `php artisan route:list --path=me/talent/interviews` once to read the registered routes (it boots the framework and runs no query of its own). No other artisan command, no migrate, no tinker, no real database, no network, no e-mail or SMS.
