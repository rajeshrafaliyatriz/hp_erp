# S5 report: the outside-guest door (a link + an Interview ID + a passcode), wave 3, 26 Dec 2026

Builder S5. No git write, no migrate, no tinker, no artisan, no real database, no e-mail or SMS, no browser, no other agent started, no worktree. Both repos. Back end + front end, no migration. Everything was run on in-memory sqlite and in the fake browser; what was only read and not run is said so. `[brief]` = "the brief says X, the plan or the source says Y, I did Y and say so".

## 1. What the owner now has (one paragraph)

An interviewer with no account of ours gets a LINK (`<site>/interview?id=IV-ABCD2345`), an INTERVIEW ID (`IV-` + 8 symbols from an alphabet with no 0 O 1 I L) and a PASSCODE (shown `ABCD-2KQ7`). He opens the public page, types the ID and the passcode, sees the brief of ONE interview (the candidate's tests as a band and gaps, the resume, the panel, the time and place) and files the same scorecard employees file. The passcode is DERIVED (HMAC of the application key, the participant row, the ID and a nonce), never stored, so HR and the administrator can read it again, copy it, make new details (the old passcode and every open session stop at once) and switch the access off, also when e-mail is off. A recruiter may add a guest and send the e-mail but never sees the passcode. Every reveal is a typed audit line. Employees do not use this door.

## 2. Item table (item | what changed | the test | not done / why)

| # | Item | What changed (file) | The test | Not done / why |
|---|---|---|---|---|
| 1 | `InterviewGuestLinks` FIRST + API note | `app/Services/Talent/InterviewGuestLinks.php` (add guest, derive and format the passcode, `resolve`, `stillLive`, `accessState`, `reveal`, `regenerate`, `revoke`, `extendFor`, `decorate`, `sendAccessMail`, `emailFor`); API for S6 in `...\scratchpad\w3\S5\S5_api.md` (written about 20 minutes into the building, before any other part) | `InterviewGuestDoorTest`, `InterviewGuestHrTest` | |
| 2 | Session | `app/Services/Talent/InterviewGuestSession.php`: `v1.<participant>.<fragment of the nonce>.<expiry>.<HMAC>`, 120 minutes, no table, in the BODY only, field `session` (never `token`: other middleware reads `token` as a bearer) | `test_a_session_in_the_address_does_nothing_and_a_forged_cut_old_or_borrowed_one_is_refused`, `..._making_new_details_stops_the_old_passcode_and_every_session...`, `..._switching_the_access_off...` | no renewal: after 2 h the page asks again (a draft is saved on the server as it is typed) |
| 3 | Public routes | `routes/talent_interviews.php`, block `BEGIN/END ... slice S5`: `POST api/interview-guest/{open,brief,resume-link,scorecard,scorecard/submit,attendance}`; controller `app/Http/Controllers/talent/InterviewGuestController.php`; the guest brief `InterviewBrief::forParticipant` (+ `saveAsGuest`, `attendanceAsGuest`, `resumeLinkOf`: the resume is the same signed storage address as S2's, 5 minutes, key derived from the application row) | Door, Brief and Throttle tests; GET/PUT answer 405 on all six | |
| 4 | `ThrottleByGuestLink` | `app/Http/Middleware/ThrottleByGuestLink.php`, own keys per (name, typed ID or session's participant, address) plus a failures bucket per (name, address): `open` = `:guest-open,40,10,10` (40 tries per ID and address, 10 refusals per address, per 10 minutes); brief 60/10; resume 20/10; draft 120/1; submit and attendance share `:guest-submit,10,10` | `InterviewGuestThrottleTest` (8): one guest's busy minute does not refuse another guest nor a candidate's test routes from the same address; the stop says the same words for a real and a made-up ID; 429 + `Retry-After` + no-store | |
| 5 | HR routes | same route file: `POST api/interview-schedules/{id}/guests` and `.../participants/{pid}/resend` (`profile:admin,hr,recruiter`), `.../access`, `.../regenerate`, `.../revoke` (`profile:admin,hr`); controller `InterviewParticipantsController.php`; every answer `Cache-Control: no-store, private`; the HR routes are also limited per person (`ThrottleByTokenOwner`, named: `interview-guest-mail,30,10`, `interview-guest-access,60,10`) | `InterviewGuestHrTest` (24) | |
| 6 | The mail | `InterviewGuestLinks::sendAccessMail` + the one seam `transmit()`; link from the ONE new method `CandidateLink::interview($accessId)`; held back when the gate is closed or `unreachableForCandidates()` says so | `test_with_the_mail_open_...`, `test_the_mail_is_not_sent_with_the_gate_closed_...`, `test_force_decides_...`, `test_a_switched_off_or_ended_access_is_never_e_mailed...`, `test_the_passcode_is_never_written_to_a_log_...` | |
| 7 | Audit | `Routes/Recruitment.php` + `Catalogue/Recruitment.php`, one delimited block each: 5 declared HR routes, 7 new types (`guest_interviewer_added`, `guest_access_viewed`, `guest_access_regenerated`, `guest_access_revoked`, `guest_access_emailed`, `guest_opened_brief` (once per guest per day), `guest_access_locked`); NO second line for save / submit / amend / attendance (the service writes them: proved once each) | `tests/Unit/Audit/AuditInterviewGuestRoutesTest.php` (7) | |
| 8 | Back-end tests | `tests/Support/BuildsGuestInterviewWorld.php` (own world, uses S4's `BuildsInterviewWorld`, shared traits untouched), `tests/Support/RecordingGuestLinks.php` (the recording mail seam; S6's tests use it too) + the 5 files above | counts in section 4 | |
| 9 | `/interview` page | `app/interview/page.tsx` + `app/interview/layout.tsx` (noindex) + `lib/interview-guest-api.ts` (POST only, `credentials: omit`, no Authorization, session in memory + the tab's `sessionStorage` only) + `lib/interview-guest-paths.ts` | `lib/talent/interview-guest-page.test.tsx` (16) | |
| 10 | `next.config.mjs` | `/interview` and `/interview/:path*` get `PUBLIC_LINK_PAGE_HEADERS` | `lib/share-kit/share-scans.test.ts` extended (sources list, headers word for word, proxy lets `/interview` through) | |
| 11 | HR side | `components/domain/talent/interviews/interview-guest-dialogs.tsx` (`AddGuestDialog`, `GuestAccessDialog`, `GuestAccessNote`), `services/talent/interview-guests.ts`, mounted in `recruitment-center.tsx` | `lib/talent/interview-access-dialog.test.tsx` (16) and `lib/talent/interview-tab-guests.test.tsx` (5: the REAL Recruitment screen) | "Send e-mail" is disabled with the server's reason AFTER an attempt that did not go; it cannot be disabled in advance because the add answer's `email_sent` is not kept (see section 6, item 10) |
| 12 | Front-end tests | the three new files above (page, dialogs, the real Recruitment screen) + the pin extension | counts in section 4 | |

## 3. Files (one path per line; nothing deleted; line endings checked with Python before and after: CRLF files still pure CRLF, LF files pure LF, new files LF)

hp_erp (branch Milan-2), CREATED:
- app/Services/Talent/InterviewGuestLinks.php
- app/Services/Talent/InterviewGuestSession.php
- app/Http/Controllers/talent/InterviewGuestController.php
- app/Http/Controllers/talent/InterviewParticipantsController.php
- app/Http/Middleware/ThrottleByGuestLink.php
- tests/Support/BuildsGuestInterviewWorld.php
- tests/Support/RecordingGuestLinks.php
- tests/Feature/Talent/InterviewGuestDoorTest.php
- tests/Feature/Talent/InterviewGuestHrTest.php
- tests/Feature/Talent/InterviewGuestBriefTest.php
- tests/Feature/Talent/InterviewGuestThrottleTest.php
- tests/Unit/Audit/AuditInterviewGuestRoutesTest.php

hp_erp, CHANGED (only the hunks named; `S5_be_shared_files.patch` in the scratch folder holds the whole diff, S6's hunks included):
- routes/talent_interviews.php (one delimited block, S5; S6's own block is beside it)
- app/Domain/Audit/Routes/Recruitment.php (one delimited block)
- app/Domain/Audit/Catalogue/Recruitment.php (one delimited block)
- app/Support/CandidateLink.php (ONE new method, `interview()`)
- app/Services/Talent/InterviewBrief.php (`resumeLink()` now calls the new public `resumeLinkOf()`; new `forParticipant`, `saveAsGuest`, `attendanceAsGuest`, `guestViewer`, `guestPanel`; `saveFor` stores `entered_by` NULL for a typist of 0)
- app/Models/talent/talent_interviewschedules.php (one separate try-block in the `saved` hook, `BEGIN/END wave 3, slice S5`: `extendFor()` when the day, time or length changed; S6's block is in the same closure)
- app/Http/Controllers/talent/talent_interviewschedulescontroller.php (ONE line in `index()`: `InterviewGuestLinks::decorate()` adds `access_state` and `opened` to a GUEST's chip; employees' chips are byte for byte what they were; S6's `cancelled()` line is the other hunk of this file)
- tests/Unit/Communication/SendSiteBaselineScanTest.php (pinned: one entry added to BASELINE, see section 5)

g2gv0 (branch milan1), CREATED:
- app/interview/page.tsx
- app/interview/layout.tsx
- lib/interview-guest-api.ts
- lib/interview-guest-paths.ts
- services/talent/interview-guests.ts
- components/domain/talent/interviews/interview-guest-dialogs.tsx
- lib/talent/interview-guest-page.test.tsx
- lib/talent/interview-access-dialog.test.tsx
- lib/talent/interview-tab-guests.test.tsx

g2gv0, CHANGED:
- components/domain/talent/interviews/interview-brief.tsx (LF; the resume loader, the scorecard transport and "guest" are props now; new `BriefDoor`, `BriefSections`, `GuestInterviewBrief`; the employee screen behaves as before: 44 + 8 tests green)
- services/talent/me.ts (LF; two words: `export` on `normaliseBrief` and `scorecardBody`)
- components/domain/talent/recruitment/recruitment-center.tsx (CRLF, byte-exact: imports, four state lines, the guest note beside a guest's name, an "Add guest" button under the participants, two dialogs mounted next to the debrief sheet)
- components/domain/talent/recruitment/recruitment-data.ts (CRLF; two fields on the participant shape)
- hooks/use-recruitment.ts (LF; the two fields in the mapping)
- types/recruitment.ts (CRLF; two optional fields on `InterviewParticipantApi`)
- components/portal/portal-boundary.tsx (CRLF; `/interview` is a bare page like the Customer Portal: none of the employee providers, the AI field assistant or Vercel analytics is mounted for it; see section 6, item 7)
- next.config.mjs (CRLF; two header blocks)
- lib/share-kit/share-scans.test.ts (pinned; see section 5)

Scratch (not in a repo): `...\scratchpad\w3\S5\` (`S5_api.md`, the gate scripts and their results, `S5_eol_check.py`, `S5_tsconfig.json`, the two shared-file patches).

## 4. Commands and results (one process at a time; in-memory sqlite and the fake browser; nothing touched a real database; no e-mail ever left)

Back end, from `C:\Users\MILAN\Downloads\hp_erp`, each `php vendor/phpunit/phpunit/phpunit <path> --no-coverage --colors=never`:

| Path | Result |
|---|---|
| tests/Feature/Talent/InterviewGuestDoorTest.php | OK (23 tests, 1347 assertions) |
| tests/Feature/Talent/InterviewGuestHrTest.php | OK (24 tests, 347 assertions) |
| tests/Feature/Talent/InterviewGuestBriefTest.php (the sentinel scan with the REAL pack: `new CandidatePack()`) | OK (4 tests, 237 assertions) |
| tests/Feature/Talent/InterviewGuestThrottleTest.php | OK (8 tests, 309 assertions) |
| tests/Unit/Audit/AuditInterviewGuestRoutesTest.php | OK (7 tests, 187 assertions) |
| tests/Unit/Communication/SendSiteBaselineScanTest.php (pinned, changed on purpose) | OK (3 tests, 18 assertions) |
| tests/Unit/Audit (the whole folder) | OK (150 tests, 3106 assertions) at the last run; at the 16:17 gate it showed 3 failures in S4's `AuditInterviewScorecardRoutesTest`, caused by S6's new `talent.interview_panel_notice` events (they counted every event type); they were gone by the last run (S6 or the lead dealt with them: not mine) |
| tests/Feature/Talent/MyInterviewsTest.php | OK (59 / 495) |
| tests/Feature/Talent/MyInterviewsAssessmentTest.php | OK (5 / 69) |
| tests/Feature/Talent/InterviewBlindRuleTest.php | OK (12 / 170) |
| tests/Feature/Talent/InterviewScorecardTest.php | OK (32 / 257) |
| tests/Feature/Talent/InterviewRosterTest.php | OK (17 / 102) |
| tests/Feature/Talent/InterviewScheduleFieldsTest.php | OK (13 / 107) |
| tests/Feature/Talent/InterviewFeedbackStateTest.php | OK (12 / 84) |
| tests/Feature/Talent/LegacyFeedbackPathTest.php | OK (10 / 79) |
| tests/Feature/Talent/Finish6InterviewCancelTest.php | OK (27 / 360) |
| tests/Feature/Talent/InterviewMigrationsTest.php | OK (9 / 99) |
| tests/Feature/MenuRightsEnforcementRulesTest.php | OK (7 / 282) |
| tests/Feature/InterviewFeedbackRouteSecurityTest.php | OK (1 / 2) |
| tests/Feature/Talent/MyTalentRoutesTest.php | OK (2 / 46) |
| tests/Feature/Talent/TalentDashboardCenterTest.php | OK (16 / 215) |
| S6's tests that use my helper: InterviewRemindRouteTest (11 / 138), InterviewSweepTest (21 / 169) | OK, run once to prove my later edits did not break them |

`php -l` on every PHP file I created or changed: no syntax errors.

Front end, from `C:\Users\MILAN\Downloads\g2gv0`, each `node --import tsx --test --test-concurrency=2 <path>`:

| Path | Result |
|---|---|
| lib/talent/interview-guest-page.test.tsx | 16 / 16 |
| lib/talent/interview-access-dialog.test.tsx | 16 / 16 |
| lib/talent/interview-tab-guests.test.tsx (the real Recruitment screen: the guest note, the button for administrator and HR only, "Add guest") | 5 / 5 |
| lib/share-kit/share-scans.test.ts (pinned, extended) | 18 of 19; the ONE failure is old and not mine (section 7, item 2) |
| lib/talent/my-interviews.test.tsx | 44 / 44 |
| lib/talent/my-interviews-scorecard.test.tsx | 8 / 8 |
| lib/talent/interview-scorecard-form.test.tsx | 13 / 13 |
| lib/talent/interview-scorecard-contract.test.ts | 10 / 10 |
| lib/talent/interview-tab-scorecards.test.tsx | 6 / 6 |
| lib/talent/interview-drawer-scorecard.test.tsx | 9 / 9 |
| lib/talent/scorecard-matrix.test.tsx | 14 / 14 |
| lib/talent/finish-fe3a-interview-cancel.test.tsx | 19 / 19 |
| lib/talent/closure-fe1-interview-tools.test.tsx | 2 / 2 |
| lib/talent/finish-r2-filters-f1b.test.tsx | 20 / 20 |
| lib/talent/finish-r2-interview-picker.test.tsx | 3 / 3 |
| lib/talent/closure-fe2-red-tint.test.ts | 10 / 10 |
| lib/talent/interview-schedule-custom-fields.test.tsx | 8 / 8 |
| lib/talent-recruitment-contract.test.ts | 22 / 22 |
| lib/competency/cmB-candidate-assessments-home.test.tsx | 9 / 9 |

ESLint (`node node_modules/eslint/bin/eslint.js`, never `npx eslint`) over the 15 front-end files I created or changed (page, layout, client, paths, service, dialogs, brief, me.ts, boundary, recruitment-center, use-recruitment, share-scans, the three new tests): exit 0, no output (it had caught three things on the first run, which are fixed).
Type check: a scoped `tsc -p <scratch tsconfig extending the repo's> --noEmit` over the files I created or changed and everything they import: exit 0, no error, 32 seconds. The config lives in scratch.
Line endings (`S5_eol_check.py`): every file I touched is pure CRLF or pure LF as it began; new files LF.

The whole `lib/talent` folder, once, at the end (`node --import tsx --test --test-concurrency=2 lib/talent/*.test.ts lib/talent/*.test.tsx`, result file `S5_fe_talent_folder.txt`): `# tests 1629, # suites 398, # pass 1628, # fail 1`, 813 seconds. The ONE failure was a slip of mine, in `interview-guest-page.test.tsx`: the new test "the page file exports only the default page" had a literal backspace character where a regular-expression word boundary was meant (the heredoc trap: a doubled backslash and b became 0x08). It was written while that run was already going, so the run saw the broken version. Fixed with `S5_fix_backspace.py`; the file now passes 16 of 16, and the last three of my files (page 16, dialogs 16, Interviews tab 5) plus `share-scans` were re-run together afterwards: 56 tests, 55 pass, the one failure is the old `share-scans` test 4 (section 7, item 2). All the other 1,628 tests of the folder passed, which includes every wave 1 and wave 2 file of `lib/talent` and S6's. A scan of every file I touched in both repos for stray control bytes: none left (the second one, in the dialogs test, was the same trap and is fixed too: that assertion could never fail before).

## 5. Pinned tests changed on purpose (two; each broke exactly as predicted and nothing else)

1. `tests/Unit/Communication/SendSiteBaselineScanTest.php` (back end): `BASELINE` lists every file under `app/` that can send a message, and `InterviewGuestLinks.php` contains `MailSender::mailer` (the brief asks for exactly that, like `CandidateInvitations`). ONE entry added, sorted, with a comment saying why: the guest's mail is the only place a guest's e-mail is built and sent, behind `MailGate`, through the organisation's own mailer, with its one seam. The scan's own rule "route it through the Communication system, then add it here" is the precedent of `CandidateInvitations` / `BulkApplicationService`: not behind Communicator yet.
2. `lib/share-kit/share-scans.test.ts` (front end): the test "leave every other block of the config as it was" pinned the exact list of header sources; it now names `/interview` and `/interview/:path*` after `/share/:path*`. Added on purpose: a block "the headers of /interview" (both blocks equal `/present`'s, word for word) and a proxy test that `/interview` and `/interview?id=IV-ABCD2345` pass `proxy.ts` without the sign-in cookie and set none; the "does not list /share or /present among the protected routes" regex now also says `interview`. `proxy.ts` itself is unchanged.

Not changed, and proved still green: everything of waves 1 and 2 that I touch (section 4), including the five drawer test files and `Finish9RecruitmentCatalogueTest` (via `tests/Unit/Audit` and S4's lists).

## 6. Where the brief or the plan and the source differ, and decisions you may want to change

1. **One refusal is HTTP 403.** The brief says "the same HTTP status and the same sentence" without naming one; the offer pages use 410. 403 says what happened ("the details did not work") and is what the failure bucket of the throttle counts. Body: `{status: false, message}` with no `code`. Change in one place (`InterviewGuestController::refused()` + `ThrottleByGuestLink::REFUSED` + the client).
2. **Make new details also revives an access.** The brief says "expiry kept". But the guest's own sentence says "Ask the hiring team for new ones", so for that to be true new details must open the door again: an access whose expiry has passed gets three days from the moment HR made new details, and a switched-off access is switched on (the dialog says so before it does). An access that is still running keeps its expiry exactly as the brief says.
3. **A session survives a lock.** Wrong tries by somebody else lock the ID for 15 minutes, but a guest who is already signed in is not put out (they proved the passcode; an attacker typing cannot sign them out). Revoke, new details, the access running out, a cancelled interview and a guest taken off the roster end a session at once (checked against the row on every call).
4. **Adding a guest to an interview made before the roster table first brings the employees' rows in** (`InterviewRoster::sync($interviewId)`), exactly as a save would. Without it, a guest's row alone made the interview "tracked", and an interview that has any row is found by its rows alone: its employees would have lost it from "My interviews". Test: `test_a_guest_added_to_an_interview_from_before_the_roster_table_does_not_hide_it_from_its_employees`.
5. **The guest's panel lists the employees (live, enabled, names only) and the other guests who are still on it (names only), the guest marked "(you)".** No e-mail, no mobile, no login name. The pack's `interviews[]` is cut to THIS interview, and the shortlist decision's reason and decider are never given to a guest (not even after their own scorecard, unlike an employee).
6. **`InterviewBrief::saveFor` stores `entered_by` NULL for a typist of 0** (a guest), where it stored `0`. Nothing else uses 0; HR typing for somebody (typist > 0) is unchanged.
7. **`/interview` is a bare page.** The root layout wraps every page in the employee providers and mounts the AI field assistant and Vercel analytics (production). The brief says no analytics and no third-party script on this page, so `components/portal/portal-boundary.tsx` (the Customer Portal's rule: "the page alone") now also gives the bare page to `/interview` (one predicate in the new `lib/interview-guest-paths.ts`). The offer and assessment pages are NOT changed and still carry analytics (they are the lead's call). The page imports `services/talent/me.ts` for the normalisers only (it pulls `apiClient` into the bundle, never calls it; a source scan proves the page and the client never mention localStorage, Authorization, a staff session or any outside address).
8. **"Add guest" is a button in the participants area, not an item in the row menu.** The row menu's lists are pinned by `finish-fe3a-interview-cancel.test.tsx` (S4 had to change them once already); a button under the participants avoids a second pinned-test change. It shows for administrator, HR and recruiter, on an interview that is not cancelled and whose server can say who is on it (`participants` present).
9. **`/interview-details` `participants[]`**: a GUEST's entry gains `access_state` (`active|locked|expired|revoked`) and `opened`; an employee's entry is exactly what S4 sent (S4's own test checks the five keys). It is one line in S4's controller (`InterviewGuestLinks::decorate`), because the chip needs it and no other call carries the guests.
10. **"Send e-mail" disabled with the server's reason when `email_sent` was false**: the add answer's reason is printed in the Add guest dialog; the Access details dialog is opened later and does not know it, so its button is enabled until an attempt does not go, then it prints the reason and turns off (the details stay copyable). If you want it off from the start, the list would have to carry `emailed_at` (the details response already has it).
11. **Rotating `APP_KEY` changes every passcode** (they are derived). HR then reads the new ones in Access details; mails already sent hold the old ones. `InterviewGuestLinks::ready()` is false with no key: HR actions answer 409, the door answers its one refusal.
12. **The unknown-ID path is made to cost about what a wrong try on a real ID costs** (`burn()`: the same three statements aimed at nothing; a test counts them). It is best effort: the lock itself (fifth wrong try) and its audit line are not mirrored.

## 7. Seen and not fixed

1. **A guest's submit line reads "The system submitted an interview scorecard".** `InterviewScorecardService::audit()` writes no actor for `$actorId` 0 and no kind, so the audit screen words an anonymous actor as "The system". It carries the one fact `participant_id` (HR can tell who from the debrief). A one-line change in S4's file (`->anonymous()` when the actor is 0, and the participant's name as a fact) would read "Someone who was not signed in submitted..." with the name; not done: S4's internals, and the brief says not to double the lines.
2. **`lib/share-kit/share-scans.test.ts` test 4 ("does not reach a line that reads the visitor's storage or cookies") fails at HEAD, not because of me:** `components/domain/lms/client-presentation/client-presentation.tsx` (committed in "Web decks: slide sidebar ...", untouched by me) reads `window.localStorage` at lines 81 and 107. The other 18 tests of the file pass, including mine.
3. **`TrustProxies` is not configured anywhere in `bootstrap/app.php`, `config/` or the middleware.** If production sits behind a reverse proxy, `$request->ip()` is the proxy's address, and then every IP-keyed limit of the application (the old unnamed `throttle:`, and the failures bucket of `ThrottleByGuestLink`: 10 refusals per address per 10 minutes) is ONE bucket for everybody: ten wrong tries by anyone would stop every guest's "Open" for the rest of the window. Please check how the server forwards the address before relying on it; it is a deployment fact, not code I could change.
4. **The competency bars call `useProficiencyNames()`** which reads a staff session from the browser if there is one (S2 left it: "a page with none ... gets the five default words"). On a guest's own device there is none; a signed-in employee who opens `/interview` on their own browser would make that one authenticated read of the proficiency words. Harmless; named because the page promises to read no staff session.
5. **`Retry-After` is not in the CORS `exposed_headers`**, so a browser cannot read it cross-origin; the client therefore also reads the minutes out of the 429 sentence (which the middleware writes), and shows "try again in N minutes" either way.
6. **No browser was used.** The page, the two dialogs and the Interviews tab were exercised in the fake browser only; they were never drawn by a real one. The owner should look at: the guest page on a phone width, the Access details dialog (copy buttons), and the participants list under an interview with a guest.
7. **The root layout's `PortalBoundary` change is the only edit outside the interviewer area in the front end** (section 6, item 7); it is small, reversible, and has its predicate in a file of its own.
8. The other Claude session's roughly 140 dirty CRM / GTM files in BOTH trees are untouched (none is in my list in section 3).

## 8. Not done, and why

- Notices, reminders, the sweep, the Remind route and its button (S6; S6 calls `sendAccessMail($row, true, 'reminder')` and my helper `RecordingGuestLinks`, and both of its test files pass against my final code).
- A screen for HR to type a scorecard for a guest (S4's open point; the server side exists for any participant).
- Master Setup policy (S8), `routes/api.php`, rounds and papers, any migration (none written; the guest columns are S4's `2027_02_04_110000`, and a host without them answers the door's one refusal and HR 409).
- A real MariaDB run: the SQL used is plain (`LOWER(TRIM(col)) = ?`, an atomic `increment`, `insertGetId`, no JSON, no window function), but nothing here runs 10.1.
- No second line for save / submit / amend / "did not attend": proved by `test_a_guests_scorecard_lines_are_the_ones_the_service_writes_once_each...`.
- `menu_rights_enforcement.php` is not edited: the five HR routes are judged by the existing `recruitment` rule in SHADOW (a test proves the rule and its mode); the reveal is a read sent as POST, so if the owner ever switches that rule to enforce, `POST api/interview-schedules/*/participants/*/access` belongs in its `except` list.

## 9. For the lead

**Apply and deploy order.** Nothing here is applied anywhere. The two wave 2 migrations (`2027_02_04_110000` then `2027_02_04_120000`) are what turn the door on; until they run, the page answers its one refusal and HR's guest buttons answer 409 "This needs a database update that has not been applied yet." The back end and the front end deploy in either order (an old server: the Interviews list has no `participants`, so no "Add guest" and no guest note are drawn; the guest page against an old server shows the one refusal). Reload PHP after applying (the schema probes are remembered per process on MariaDB).

**Settings the door needs.** `APP_KEY` (it always exists), and `FRONTEND_URL` set to the real site for the e-mail (unset on production: the mail is held back with a plain reason and HR copies the details instead, which works today). The mail gate is the organisation's own switch, as for every other Talent mail.

**Commit grouping.** Back end: the 12 new files + the 8 changed files (the hunks in `S5_be_shared_files.patch`; in `routes/talent_interviews.php`, `talent_interviewschedules.php`, `talent_interviewschedulescontroller.php` and the two audit files S6's hunks sit beside mine: split by the `BEGIN/END ... slice S5` markers). Front end: the 9 new files + the 9 changed files (`S5_fe_shared_files.patch`).

**The shared-file hunks of mine, exactly** (OLD text is "absent" for an insertion):
- `app/Support/CandidateLink.php`: inserted `interview(string $accessId): string` after `to()`.
- `app/Models/talent/talent_interviewschedules.php`: inserted, inside the `saved` closure after S4's `sync()` try-block (and after S6's block): `try { if (! $schedule->wasRecentlyCreated && $schedule->wasChanged(['interview_date', 'time', 'duration'])) { app(\App\Services\Talent\InterviewGuestLinks::class)->extendFor($schedule); } } catch (\Throwable $e) { report($e); }` between `BEGIN/END wave 3, slice S5` comments.
- `app/Http/Controllers/talent/talent_interviewschedulescontroller.php`: after `$people = InterviewFeedbackState::participantsByInterview(...)` in `index()`: `$people = \App\Services\Talent\InterviewGuestLinks::decorate((int) $sub_institute_id, $people);` with one comment line.

**Test pins for S6 / later waves.** `BuildsGuestInterviewWorld` forces `G2G_NOTIFY_EMAIL` false whatever the machine's `.env` says (the same lock as `BuildsBulkRecruitingWorld`), keeps the default mailer `array`, and asserts the switch is off; `RecordingGuestLinks` is the only place a test sees a guest's mail.

## 10. How the owner tries the guest door by hand (local clone; e-mail stays off)

1. The lead applies `2027_02_04_110000` and `2027_02_04_120000` to the LOCAL clone only, reloads PHP, and sets `FRONTEND_URL` in the local `.env` to the address the front end opens at (not needed to try it: the link is built in the browser).
2. Sign in as an administrator or an HR manager. Talent Management > Recruitment > Interviews. Pick an interview with a panel, in the Interviewers column press **Add guest** under the names. Type a name and an address that is NOT a person of the organisation, leave "E-mail the details now" ticked, press **Add guest**. It says the guest was added and, because e-mail is off, that the details were not e-mailed and why.
3. Beside the guest's name (`Dr. Rao: not yet; guest, access on, not opened yet`) press **Access details**. See the link, the Interview ID and the passcode; press **Copy all** (it says Copied) and paste it into a text file: link, ID, passcode and the end date, nothing about the candidate.
4. Open the link in a private window (or another browser: no sign-in). The ID is filled. Type the passcode and press **Open**. See the candidate, the tests as bands, the panel, and "Your scorecard". After the interview's start time (or on an interview that already began) rate a criterion, choose an overall recommendation, write a comment of at least 10 characters and **Submit**. Press **I did not attend** / **I did attend** to see it change.
5. Back as HR: the guest's line now says opened; **Open brief and scorecards** (the debrief) shows the guest's scorecard beside the employees'.
6. Try the refusals: a wrong passcode five times (the same sentence each time; the fifth locks it, the Access details say "Locked for a while"); **Make new details** and try the old passcode (same sentence, and an already open guest page is sent back to the form on its next press); **Switch off**.
7. Sign in as a recruiter: **Add guest** is there, **Access details** is not.
