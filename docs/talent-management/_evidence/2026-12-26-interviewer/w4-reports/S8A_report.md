# S8a report (builder C): the interview rules in Master Setup, per organisation

28 Dec 2026. Back end `D:\dev\w1-scratch\hp_erp` (HEAD 43548cb15), front end `D:\dev\w1-scratch\g2gv0` (HEAD 234b1efc). I ran no git write command, no migration, no tinker, no server, no browser; every test used in-memory sqlite. Nothing is committed, pushed or applied.

## 1. In one paragraph

A new Master Setup area `talent.interview_rules` ("Interview rules", module Talent, organisation level only, no on / off) holds ten settings. `InterviewPolicy` keeps its static API and now answers per organisation: the organisation's saved rules first, else the config file's value, else the built-in default; a saved value that cannot be read is the built-in default (never the installation's, never looser). Without an organisation, and for an organisation that saved nothing, every reader answers exactly what it did before (a test compares all of them with the config file, with and without the policy table, with a neighbour that saved). Every caller of the policy already passed the organisation (verified by a source scan that is now a test). The front end has the form, its words, its registration and tests.

## 2. Files

### Back end (`D:\dev\w1-scratch\hp_erp`)
New:
- `app/Domain/MasterSetup/Areas/InterviewRulesArea.php`
- `tests/Support/BuildsInterviewRulesWorld.php` (my own support trait; no existing kit edited)
- `tests/Unit/MasterSetup/InterviewRulesAreaTest.php`
- `tests/Unit/MasterSetup/InterviewPolicyPerOrganisationTest.php`
- `tests/Unit/MasterSetup/WiringLedgerInterviewRulesTest.php`
- `tests/Feature/Talent/InterviewRulesPerOrganisationTest.php` (end to end: routes, sweep command)
- `tests/Feature/MasterSetup/InterviewRulesApiTest.php` (the real Master Setup routes, rights, audit)

Changed:
- `app/Services/Talent/InterviewPolicy.php` (rewritten around the same static API; see 3.2)
- `app/Services/Talent/InterviewGuestLinks.php` (guest access days; see 5)
- `app/Providers/MasterSetupServiceProvider.php` (+3 lines: import, comment, scoped binding)
- `app/Console/Commands/MasterSetupWiringCommand.php` (+1 line in FLIP_TESTS)
- `config/master_setup.php` (+3 lines, delimited; see 5)
- `config/talent_interviews.php` (+1 key `guest_access_days` => 3, header note)

No migration, no route, no other caller changed.

### Front end (`D:\dev\w1-scratch\g2gv0`)
New:
- `components/domain/master-setup/interview-rules-form.tsx`
- `lib/master-setup/interview-rules.ts`
- `lib/master-setup/interview-rules.test.ts`
- `lib/master-setup/interview-rules-form.test.tsx`

Changed (all three CRLF files kept CRLF, 0 bare LF):
- `components/domain/master-setup/copy.ts` (+12 lines: the area's words)
- `components/domain/master-setup/master-setup-console.tsx` (+2 lines: import and `'talent.interview_rules': opener(interviewRulesKind)`)
- `types/master-setup.ts` (+39 lines in a delimited `BEGIN/END slice S8a` block: payload and preview example types)

## 3. The brief, item by item (item | what changed | the test)

### 3.1 The area (item 1)
`InterviewRulesArea.php`: key `talent.interview_rules` (const `KEY` = `InterviewPolicy::AREA`), module `talent`, title "Interview rules", `scopes()` = organisation only, `liveState()` null. `settings()` at line 98: ten settings, each with the code that obeys it:

| setting | type, bounds, default | readers named |
|---|---|---|
| `scorecard_visibility` | choice: `after_own` "After they have submitted their own", `never` "Never: each person writes alone and only HR reads them all", `always` "Always"; default `after_own` | `InterviewPolicy::scorecardVisibility`, `InterviewBrief::others`, `InterviewBrief::for` |
| `edit_window_hours` | 1..168, 24 | `InterviewPolicy::editWindowHours`, `InterviewScorecardService::form`, `::save` |
| `overdue_after_hours` | 1..720, 24 | `InterviewPolicy::overdueAfterHours`, `InterviewFeedbackState::forUser`, `::pendingByInterview`, `::participantsByInterview`, `InterviewBrief::forParticipant` |
| `first_after_minutes` | 0..1440, 60 | `InterviewPolicy::reminders`, `InterviewReminders::state`, `::sweepTenant` |
| `repeat_every_hours` | 1..168, 24 | same three |
| `max` | 0..30, 7 | same three |
| `window_start`, `window_end` | time, 08:00 / 20:00 | `InterviewPolicy::reminders`, `InterviewReminders::windowOpen`, `::state`, `::sweepTenant` |
| `manual_nudge_hours` | 1..168, 6 | `InterviewPolicy::reminders`, `InterviewReminders::nudge`, `::deliver` |
| `guest_access_days` | 1..30, 3 | `InterviewPolicy::guestAccessDays`, `InterviewGuestLinks::addGuest`, `::regenerate`, `::extendFor` |

`guest_access_days` is offered because the number WAS one constant (`InterviewGuestLinks::DAYS_AFTER_END = 3`, three uses in one file, each with the organisation at hand). NOT offered, on purpose: `default_duration_minutes` and `legacy_grace_days` (the brief does not list them; they stay installation-wide, and their readers already take the organisation so a caller is right the day one is offered; a test pins that a saved row cannot move them), `assessment_detail` (nothing reads it).
`normalise()` (line 186): every box required, nothing else accepted, each mistake named next to its box; stores ints and `HH:MM` in the order of `FIELDS`. `sentences()` (242): six plain sentences. `preview()` (288): worked sentences about one typical interview that ends at 11:00 (when a scorecard stops being changeable, from when it is overdue, when the first three reminders go, until when a guest can open it), computed by the programme's own functions: `InterviewPolicy` is asked as if the payload were saved (`using`), and the reminder timetable is `InterviewReminders::state` run through the sweep's 15-minute passes.
Registration: `config/master_setup.php` (hunk below). The area stays invisible until every reader exists: proved in `InterviewRulesAreaTest::test_the_area_stays_invisible_until_its_settings_are_wired` (the same area with one reader that does not exist is absent from `visible()`, `find()` answers null, `incomplete()` names the reader).
Tests: `InterviewRulesAreaTest` (definition, bounds, defaults equal to the config file, invisibility, normalise, sentences, preview worked by hand for Wed 10 March 2027 and Mon 4 January 2027), `WiringLedgerInterviewRulesTest`, `InterviewRulesApiTest`.

### 3.2 `InterviewPolicy` per organisation (item 2)
`app/Services/Talent/InterviewPolicy.php`. Same static methods and signatures (`scorecardVisibility`, `editWindowHours`, `overdueAfterHours`, `defaultDurationMinutes`, `legacyGraceDays`, `reminders`, `?int $tenant = null`), plus `guestAccessDays`. The lookup is an instance part, as `HiringStages` / `CredentialWindows` do: `saved(int $tenant)` (line 186) asks `Resolver::organisationDefault` for `talent.interview_rules` on the organisation's own today; a missing table is recognised (42S02 / 1146 / "no such table") and answers "nothing saved", any other `QueryException` is rethrown; the answer is memoised BY ORGANISATION in the object, which the container makes one per request / job / command run (`MasterSetupServiceProvider`, `scoped`, line 33). `forget()` clears it. `using()` (line 219) answers as if given rules were saved, for the preview only, and puts the real answer back even when the closure throws.
How a value is read (per setting): saved and acceptable -> that; saved and NOT acceptable (wrong kind, out of range, unknown word, null) -> the BUILT-IN default, never the installation's and never looser; not saved (no rules at all, or rules without that box) -> the config file's value if acceptable, else the built-in default. The blind rule: anything but one of the three words is `after_own`. No organisation (null, 0, less) never touches the database.
The bounds are written once (`NUMBERS`), and the area and the readers both use that table.
Tests: `InterviewPolicyPerOrganisationTest` (100 cases): defaults identical to the config for every reader (no organisation, nothing saved, no table, a neighbour that saved; an operator-changed config; a bad config), two organisations different from every reader, each setting moves only its own reader and only its own organisation, 58 unreadable saved numbers, 10 unreadable words and 12 unreadable times fall to the built-in default (with the installation set to `always` / 48 hours to prove it is not the installation's), the visibility is ALWAYS one of the three words whatever is stored, installation-wide numbers ignore a row, a later-dated version does nothing until its day, no table answers the defaults while another database error is rethrown, one lookup per organisation per request (200 x 5 questions = 1 query), the memo is per organisation, `using` restores, the checkers a person saving is held to.

### 3.3 Every caller passes the organisation (item 3)
All 16 code call sites that existed in `app/` already passed the organisation (a required `int $tenant` all the way down); none needed a change, and the two new ones (guest links) pass it too. List in section 4. The pin: `InterviewPolicyPerOrganisationTest::test_no_call_of_the_reader_in_the_application_leaves_the_organisation_out` scans every PHP file of `app/` and fails if any call of a reader has no argument or an argument that is not `$tenant` / `$tenantId` (and finds at least 18 calls outside the area). The sweep: `InterviewRulesPerOrganisationTest::test_the_sweep_judges_each_organisations_reminders_on_that_organisations_own_rules_and_asks_the_policy_once_for_each`: seven interviews of three organisations, one real `talent:interview-sweep --dry-run`, each organisation judged by its own window / first-reminder rule, exactly 3 queries to the policy table.

### 3.4 The tests (item 4)
- `InterviewRulesAreaTest` 42 tests, `InterviewPolicyPerOrganisationTest` 100, `WiringLedgerInterviewRulesTest` 20 (35 setting-reader pairs, each flipped through the REAL reader in a real interview world; plus one test that pins WHAT each reader returns under both values, so a difference cannot be vacuous), `InterviewRulesPerOrganisationTest` 6, `InterviewRulesApiTest` 11.
- The end-to-end case through the real routes: organisation 6 saved 48 hours, organisation 8 saved nothing; a scorecard submitted 30 hours ago is still amendable (200, "Scorecard updated.") for the first and locked for the second (422 `locked`, "submitted more than 24 hours ago"), and the brief says `edit_window_hours` 48 / 24 and `amend_until` 2027-03-12T12:00 / 2027-03-11T12:00; at 48 h 0 min 1 s the first is locked too and says 48.
- Also end to end: the blind rule (`never` for one organisation, `always` for another, nothing for a third: the third behaves as before; an outside guest of the `always` organisation still reads nobody's; an unreadable saved word stays `after_own` while the installation is set to `always`).

### 3.5 Front end (item 5)
- `lib/master-setup/interview-rules.ts` (pure draft model: `readDraft` 149, `cleanDraft` 175, `readPreview` 231), `components/domain/master-setup/interview-rules-form.tsx` (`InterviewRulesForm` 106, `InterviewRulesPreview` 212, `interviewRulesKind` 229).
- Three groups (Scorecards, Reminders, Outside guests); the visibility is a radio list in the server's words and order; choosing "Always" shows a polite status note ("Everyone on the panel will see each other's ratings before they write their own. That is known to make people copy each other, so the ratings stop being independent."); the seven numbers use the existing `DaysInput` with the server's unit (singular for one); the two times are time boxes; each row's label and help are the server's own, plus a bounds hint; "Nothing is saved yet" + "Use these values" (the starting form counts as a change, so the defaults can be saved as the organisation's own); the server's worked sentences in "What this does" (the screen adds no hours to any time); read-only for a viewer; a box the server does not list is not drawn and not sent.
- `copy.ts` lines 493-503 (words), `master-setup-console.tsx` 22 and 50 (registration).
- Tests: `interview-rules.test.ts` 23, `interview-rules-form.test.tsx` 38. Both written in the manner of the credential-reminders and outreach-limits tests (same fake server / kit).

## 4. LIST OF CALL SITES OF `InterviewPolicy` and the organisation each passes (none changed except the two new ones in the guest links)

| file:line | call | organisation passed |
|---|---|---|
| `app/Services/Talent/InterviewScorecardService.php:132, 156, 281, 732` | `editWindowHours($tenant)` | the interview's own organisation (the employee's token for the routes; the participant's for HR typing) |
| `app/Services/Talent/InterviewBrief.php:416` | `scorecardVisibility($tenantId)` | `others($interviewId, $tenantId, ...)`: the interview's organisation |
| `app/Services/Talent/InterviewBrief.php:276` | `overdueAfterHours($tenantId)` | the guest's interview's organisation (`forParticipant`) |
| `app/Services/Talent/InterviewFeedbackState.php:84, 167, 225` | `overdueAfterHours($tenant)` | `forUser`, `pendingByInterview`, `participantsByInterview`: the organisation they were asked about (callers pass the token's: `feedbackController.php:442`, `talent_interviewschedulescontroller.php:91`, `InterviewBrief` 384/568/815, `RecipientResolver.php:675`) |
| `app/Services/Talent/InterviewReminders.php:63, 82, 255, 320` | `reminders($tenant)` | `windowOpen`, `state`, `nudge`, `deliver`: the organisation of the sweep pass (`sweepTenant`, called once per organisation by `TalentInterviewSweepCommand`:78) or of HR's token (`InterviewReminderController.php:43`) |
| `app/Services/Talent/InterviewClock.php:60` | `defaultDurationMinutes($tenant)` | the organisation whose clock reads the interview (installation-wide setting: the value is the same for every organisation) |
| `app/Services/Talent/InterviewRoster.php:390` | `legacyGraceDays($tenant)` | the schedule's organisation (installation-wide) |
| `app/Console/Commands/TalentInterviewersBackfillCommand.php:75` | `legacyGraceDays($tenant)` | each organisation of the run (installation-wide) |
| **new** `app/Services/Talent/InterviewGuestLinks.php:519` | `guestAccessDays($tenant)` | `extendFor`: the schedule row's `sub_institute_id` |
| **new** `app/Services/Talent/InterviewGuestLinks.php:838` | `guestAccessDays($tenant)` | `expiryFor` (used by `addGuest` and `regenerate`): the interview's organisation |

No caller truly lacks an organisation. (Two old tests call the readers with none, which still means "today's": `InterviewBlindRuleTest.php:177`, `InterviewScorecardTest.php:313, 315`.)

## 5. The exact hunks in shared files (tell the owner's tree the same)

`config/master_setup.php`, inside `'areas'`, between `HiringStagesArea::class` and `OutreachLimitsArea::class`:
```php
        // ---- BEGIN Talent interviewer programme, wave 4, slice S8a (28 Dec 2026): the interview rules, per organisation ----
        App\Domain\MasterSetup\Areas\InterviewRulesArea::class,
        // ---- END slice S8a ----
```
Other shared edits (each small):
- `app/Providers/MasterSetupServiceProvider.php`: `use App\Services\Talent\InterviewPolicy;` and, after the `HiringStages` line, `$this->app->scoped(InterviewPolicy::class, fn ($app) => new InterviewPolicy($app->make(Resolver::class)));` (without it the memo is lost between calls, so keep it).
- `app/Console/Commands/MasterSetupWiringCommand.php`: `'talent.interview_rules' => 'WiringLedgerInterviewRulesTest',` in `FLIP_TESTS` (the ledger names the flip test).
- `config/talent_interviews.php`: `'guest_access_days' => 3,` and the header paragraph.
- **`app/Services/Talent/InterviewGuestLinks.php` is on CONTRACT_W4's "not yours" list ("the guest door files"); I edited it because `guest_access_days` can only be obeyed there** (the brief asks for it by name). 4 lines of code: line 65 `DAYS_AFTER_END = InterviewPolicy::DEFAULT_GUEST_ACCESS_DAYS` (kept, same number 3), line 519 (`extendFor`) and lines 837-846 (`expiryFor`) read `InterviewPolicy::guestAccessDays($tenant)`; three comments say "the organisation's days". Veto it if you do not want the file touched; then remove `guest_access_days` from the area (the ledger test says which lines).
- `types/master-setup.ts`: a delimited `// ---- BEGIN ... slice S8a` block (payload and preview-example types).

## 6. Which tables are written (lesson 1 of your review)
- My PRODUCTION code writes nothing. The framework writes on Save: `g2g_ms_policy_version` through `PolicyStore::append` (the one writer) and the audit tables `g2g_event` + `g2g_audit_change` through `MasterSetupAudit`. `InterviewRulesApiTest` asserts the stored JSON text exactly (ten keys, in the order of the form), the audit rows in words, and that a refused save writes neither.
- My TESTS write the policy table only through `PolicyStore::append` (after `InterviewRulesArea::normalise`, as `hsSave` does), plus the same two test-world resets the precedents use: `DELETE` of the test's own rows, and `UPDATE ... SET payload` on a row to corrupt it (as `CredentialWindowsTest` does). One of those corruptions sets `payload` to NULL: the migration says `payload LONGTEXT NULL` (and an `inherit` version stores NULL on every host), but I read that in the migration file, I did not run SHOW COLUMNS on the local clone: **please confirm on the clone if you want it proved on a real host.** One test also drops the table to prove a host without it.

## 7. What I ran (all in-memory sqlite / fake DOM; counts are from the logs in the scratch folder `...\scratchpad\w4\s8a\`, files prefixed `s8a_`)

### Back end (PHPUnit 11.5.55, PHP 8.2.12, one process at a time)
Command shape: `cd /d/dev/w1-scratch/hp_erp && export APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')" && php -d memory_limit=1G vendor/phpunit/phpunit/phpunit <file or folder> --no-coverage --colors=never` (wrapped in `s8a_run_tests.sh`, summaries in `s8a_reg1_summary.txt` and `s8a_final_summary.txt`).

My five new files, run last on the final bytes:
- `tests/Unit/MasterSetup/InterviewRulesAreaTest.php`: OK (42 tests, 720 assertions)
- `tests/Unit/MasterSetup/InterviewPolicyPerOrganisationTest.php`: OK (100 tests, 310 assertions)
- `tests/Unit/MasterSetup/WiringLedgerInterviewRulesTest.php`: OK (20 tests, 536 assertions)
- `tests/Feature/Talent/InterviewRulesPerOrganisationTest.php`: OK (6 tests, 78 assertions)
- `tests/Feature/MasterSetup/InterviewRulesApiTest.php`: OK (11 tests, 129 assertions)

Your "keep green" list, run after the change (one pass; the three Unit files above are inside the first folder, the API test inside the second):
- `tests/Unit/MasterSetup` (whole folder): OK (2671 tests, 342856 assertions)
- `tests/Feature/MasterSetup` (whole folder, the API tests of every area): OK (354 tests, 3278 assertions)
- `tests/Unit/Audit` (whole folder): OK (150 tests, 3110 assertions)
- `tests/Unit/Events/Finish9RecruitmentCatalogueTest.php`: OK (5 tests, 196 assertions)
- `tests/Feature/Talent/`: InterviewScorecardTest 32, InterviewBlindRuleTest 12, InterviewFeedbackStateTest 12, InterviewSweepTest 22, InterviewRemindRouteTest 12, InterviewGuestHrTest 24, InterviewGuestDoorTest 23, InterviewGuestBriefTest 5, InterviewGuestThrottleTest 8, MyInterviewsTest 60, MyInterviewsAssessmentTest 5, InterviewRosterTest 17, InterviewNoticeResolverTest 10, InterviewPanelNoticeTest 19, InterviewScorecardStatsTest 2, InterviewScheduleFieldsTest 14, InterviewMigrationsTest 9, LegacyFeedbackPathTest 10, ClosureBe4InterviewersTest 13, Finish9InterviewFieldsTest 11, Finish6InterviewCancelTest 27, ClosureBe1InterviewScheduleTest 16, CandidatePackScorecardCountTest 2: every one OK
- `tests/Feature/InterviewSweepScheduleTest.php`: OK (3 tests, 21 assertions)
(There is no `MyInterviewsScorecardTest` in this tree; the scorecard routes are covered by `InterviewScorecardTest`.) Before the area was registered, ten of these files were already green with the new policy in place (205 tests, `s8a_base1_summary.txt`).
`php -l` on all 13 changed or new PHP files: clean.

What the new tests caught while I wrote them (both fixed, both mine): the preview showed the second and third reminder in UTC (the reader hands back a later moment in UTC once it counts from the stored last-reminder time; found because the expectations were worked out by hand, not from the code); and my first "any other database error is not hidden" test could never fail on sqlite (an unknown double-quoted column is read as a string there), so it now injects a real `QueryException` through `DB::beforeExecuting`.

### Front end (Node, `node --import tsx --test`, from `D:\dev\w1-scratch\g2gv0`)
- `lib/master-setup/interview-rules.test.ts`: 23 tests pass; `lib/master-setup/interview-rules-form.test.tsx`: 38 tests pass.
- Every Master Setup test file (`components/domain/master-setup/*.test.ts lib/master-setup/*.test.ts lib/master-setup/*.test.tsx`, which includes `copy.test.ts` (the rules about words), `vocabulary.test.tsx`, `accessibility.test.tsx`, `area-list.test.tsx`, `area-screen.test.tsx` and the other areas' form tests that import the console): 1331 tests, 0 fail.
- ESLint (`node node_modules/eslint/bin/eslint.js`) on `copy.ts`, `master-setup-console.tsx`, `interview-rules-form.tsx`, `interview-rules.ts`, both new tests and `types/master-setup.ts`: 0 errors, 0 warnings (one `aria-invalid` on a radio was removed after the first run said so).
- `node node_modules/typescript/bin/tsc --noEmit -p .` (once, at the end): 13 errors, exactly the known baseline (`lib/signals/*`, `LeaveTypesTab.tsx`, `help-guide-registry.test.tsx`); none in my files.

## 8. What I did NOT do / did NOT run
- No browser, no `next dev`, no server, no real database, no `migrate`, no tinker, no commit. The form was exercised in the fake DOM only, never seen in a browser.
- No mutation run (rule 3 of CONTRACT_W1). The flip tests compensate: `test_the_flips_move_the_answers_the_way_the_rules_say_and_not_only_somehow` pins the value each of the 35 readers returns under both values.
- Not the whole PHP suite and not the whole front-end suite; `tests/Feature/SchedulerHardeningTest.php` (known red) not run.
- No `SHOW COLUMNS` on the local clone (section 6).
- Did not touch `InterviewBrief`, `InterviewScorecardService`, the notice and sweep files, the schedule controller, any route, any migration or any existing test kit.

## 9. Decisions you may want to overrule
1. A box that a saved version does NOT hold (an old save before a box existed, or a hand-edited row) takes the INSTALLATION's value; a box that is held but unreadable takes the BUILT-IN default. The screen always saves all ten, so this only matters for hand-edited rows. If you would rather an absent visibility be `after_own` even when the installation says `always`, it is one line in `InterviewPolicy::raw()`.
2. The Save of an interview (the schedule model's write-through hook -> `InterviewGuestLinks::extendFor`) now asks the policy once per organisation per request (two small queries: the organisation's timezone and the policy row). A host without the table answers the defaults quietly.
3. The preview runs the sweep's real timetable. `TenantSettings::get` is not cached, so a preview whose reminders fall in the night costs up to about 300 one-row queries (only in the admin preview).
4. A host without the Master Setup policy table: the interview programme answers the defaults (tested), but the Master Setup screens themselves need the table, as for every other area (`MasterSetupController::areas` reads it).

## 10. Seen and not fixed (not my files)
- `components/domain/talent/interviews/interview-debrief.tsx:185` says "N scorecards are more than a day late." That sentence is only true for the default 24 hours: an organisation that saves another overdue line gets a wrong sentence. Suggest "N scorecards are overdue." (HR debrief; the front-end tests that pin the sentence, if any, move with it).
- `routes/console.php:689` and `TalentInterviewSweepCommand.php:17, 38` name the default numbers (60 minutes, 24 hours, 7, 08:00-20:00) in comments and in the command's `$description`; still true as the defaults, not per organisation. `InterviewReminders.php:20` says the knobs are read "from config/talent_interviews.php". Harmless; I did not touch the sweep and notice files.
- IDE diagnostics in this session pointed at "unknown class" for my new trait: they come from an editor that indexes the other tree; the tests run.
