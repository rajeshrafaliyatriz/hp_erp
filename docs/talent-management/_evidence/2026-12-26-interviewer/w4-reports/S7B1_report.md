# S7B1 report (builder B1, slice S7b back end), SAFE STOP, 26 Dec 2026

Tree: `D:\dev\w1-scratch\hp_erp` only. No git write command, no migrate, no server, no browser, no network, no real database. Test command used for every line below:

`cd /d/dev/w1-scratch/hp_erp && export APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')" && php -d memory_limit=1G vendor/phpunit/phpunit/phpunit <file> --no-coverage --colors=never`

## 0. Contract with B2: NOTHING OF CONTRACT_W4 WAS CHANGED (names and shapes are as written there)
`S7B1_API.md` is still exact (no shape changed since I wrote it). Four things B2 should know that CONTRACT_W4 left open:
1. `show().time_limit_minutes` is now the limit that is ENFORCED (the one frozen on the sitting; the paper's for a sitting made before test numbers). Equal to the paper's in every normal case.
2. `extend` moves `token_expires_at` (only when the link would end before the new deadline) to the new deadline PLUS the 30 s grace, so a final Submit at the deadline is not met by "link expired". The answer carries both as ISO UTC with a Z.
3. Rows of `GET talent/assessment/candidates` carry `deadline_at` as ISO UTC with a Z (other date keys of that list stay raw database text, as they were). `integrity`, `deadline_at`, `can_extend` are ALWAYS present (zeros / null / false on a host without the columns).
4. A test that was already running when this deploys (an attempt exists, no deadline) is NEVER timed, refused or swept: `started:true, deadline_at:null, seconds_remaining:null`. Only a sitting that had no attempt when Start (or its first answer) arrives gets a deadline.
`extend` refusals (409) carry `reason`: `not_ready`, `replaced`, `already_submitted`, `no_time_limit`, `not_started`; 422 bodies are `{status:0, message}` in plain words.

## 1. Status per file

### FINISHED AND TESTED
| File (new = N) | What | Lines | Test (result) |
|---|---|---|---|
| `app/Services/Talent/AssessmentClock.php` N | the shared clock: `secondsRemaining` (null / never negative / floors), `deadlineFor`, `GRACE_SECONDS`=30 + `graceSeconds()`, `isPastGrace`, `SWEEP_AFTER_MINUTES`=5 + `isPastSweepLine`, `limitMinutes`, `isExtended`, `at`, `iso` | whole file | `AssessmentClockTest` OK (11 tests, 63 assertions) |
| `app/Services/Talent/AssessmentIntegrity.php` N | the two counters: one atomic `UPDATE ... CASE WHEN col + n > 999 THEN 999 ELSE col + n END` (no LEAST), only started / not submitted / not superseded / not removed, behind `RoundSchema::integrity()` | whole file | `AssessmentSignalTest` OK (11, 104) |
| `app/Services/Talent/AssessmentHandIn.php` N | the controller's submit steps (burn the token, mark the MCQs, `finaliseAndShortlist`) moved here UNCHANGED so the candidate's Submit and the sweeper use one path; `$onlyIfOpen` guard for the sweeper | whole file | `AssessmentSweepTest` OK (15, 149); `TalentRoundChainTest` OK (16, 163); `TalentRoundInviteTest` OK (12, 169); `ClosureBe5AssessmentLinkTest` OK (6, 80) |
| `app/Services/Talent/RoundSchema.php` | `INTEGRITY_COLUMNS` (41), `integrity()` (68-71, first and last column asked) | 41, 63-71 | `AssessmentIntegrityMigrationTest` OK (8, 96) |
| `database/migrations/2027_02_04_130000_add_assessment_integrity.php` N | `focus_losses`, `pastes` SMALLINT UNSIGNED NOT NULL DEFAULT 0 on `talent_candidate_assessments`; ONE ALTER on MariaDB, Blueprint on sqlite, probed, re-runnable, `down()` exact; no AFTER, no key | whole file | `AssessmentIntegrityMigrationTest` (twice, partial host, no table, DDL text, down, name and agreement with RoundSchema) |
| `app/Http/Controllers/talent/CandidateAssessmentResponseController.php` | `show` 77 (+ the 5 new keys), `saveAnswer` 175 (time check 219, first answer starts the clock via `startClock`), `submit` 266 (now `AssessmentHandIn::run` at 289; `autoScoreMultipleChoice` moved out), NEW `start` 313, `signal` 359, private `startClock` 440, `timerOf` 483, `timeOver` 498; constructor unchanged | see left | `AssessmentTimerRoutesTest` OK (16, 312); `AssessmentTimerUnmigratedHostTest` OK (3, 46); `AssessmentSignalTest`; keep-green runs above |
| `app/Http/Controllers/Api/Talent/TalentAssessmentPlanController.php` | `extend` (delimited block 344-454), import of `AssessmentClock` / `Carbon`, header line | 5-14, 25-26, 344-454 | `AssessmentExtendTest` OK (12, 118) |
| `routes/talent_assessment.php` | my block S7B-BE: `POST candidate-assessment/{token}/start` (throttle 20/1 `candidate-assessment-start`), `.../signal` (60/1 `candidate-assessment-signal`), `POST talent/assessment/sittings/{id}/extend` (`profile:admin,hr,recruiter`); fully qualified class names, the shared `use` block untouched | 80-95 | route tests above + `CandidateAssessmentThrottleRoutesTest` |
| `app/Domain/Audit/Routes/Recruitment.php` | my block: `'POST api/talent/assessment/sittings/{id}/extend' => ['type' => 'recruitment.assessment_time_extended']` | ~129-136 | `AuditRouteDeclarationTest` OK (25, 100) (includes "every shipped declaration is well formed" and "every declared key is a real route") |
| `app/Domain/Audit/Catalogue/Recruitment.php` | my block: type `recruitment.assessment_time_extended` ("Test time extended"; who, which sitting, minutes, reason; no candidate name) | ~267-274 | `AssessmentExtendTest` (the typed line, its words, no name / e-mail anywhere in the row) |
| `app/Services/Talent/CandidatePack.php` | HR round only: `integrity`, flags `left_page`, `pasted`, `timed_out`, `time_extended`, `overtime_s` against the deadline when there is one (old rule otherwise); the interviewer audience returns before this code | 599-626, 667 | `AssessmentTimerRoutesTest` (timed_out, overtime 1800 / 360, taken), `AssessmentExtendTest` (time_extended, no overtime after an extension), `AssessmentSignalTest` (left_page / pasted), `AssessmentTimerUnmigratedHostTest` (zeros), `CandidateReportRoutesTest` OK (12, 119) |
| `app/Http/Controllers/Api/Talent/TalentAssessmentController.php` | `candidates()`: imports (10-11), select of `a.deadline_at`, `a.time_limit_minutes`, `a.focus_losses`, `a.pastes` each behind its probe (886), row keys `integrity`, `deadline_at`, `can_extend` (942-944), private `canExtend` (984-990) | as left | `AssessmentTimerUnmigratedHostTest` (defaults; `can_extend` false after hand-in; `deadline_at` ISO). See section 3 for what is NOT covered |
| `app/Console/Commands/TalentAssessmentSweepCommand.php` N | `talent:assessment-sweep --dry-run --tenant= --limit=`; closes started + timed + not handed in + deadline more than 5 min past; excludes invited, untimed, deadline-less (running before the timer), replaced, removed, link used, application / requisition gone, no attempt; guarded close, idempotent, a failure on one does not stop the rest; counts and ids only | whole file | `AssessmentSweepTest` OK (15, 149) |
| `routes/console.php` | schedule entry after the interview sweep: `everyFifteenMinutes()->withoutOverlapping(30)->onOneServer()->runInBackground()`, `TaskRunLedger::track(..., 'talent.assessment_sweep')` | 700-722 | `AssessmentSweepScheduleTest` OK (6, 26) |
| `config/platform_services.php` | catalogue entry `talent.assessment_sweep` (not held, not tenant scoped) | 604-615 | `AssessmentSweepScheduleTest` |
| `tests/Feature/SchedulerHardeningTest.php` | ONE line: `'talent:assessment-sweep' => 30` in the expected overlap map | 78-80 | see section 2 |
| `tests/Feature/Talent/CandidateAssessmentThrottleRoutesTest.php` | existing test updated from 3 to 5 routes and 5 buckets (it pinned exactly three routes under `api/candidate-assessment/`, so adding two would have turned it red) | whole | OK (2, 4) |
| `tests/Support/BuildsAssessmentTimerWorld.php` N | my own support trait (built on `BuildsTalentRoundsWorld`; no existing kit edited) | whole | used by all my feature tests |
| New tests N | `AssessmentClockTest` 11, `AssessmentIntegrityMigrationTest` 8, `AssessmentTimerRoutesTest` 16, `AssessmentTimerUnmigratedHostTest` 3, `AssessmentSignalTest` 11, `AssessmentExtendTest` 12, `AssessmentSweepTest` 15, `AssessmentSweepScheduleTest` 6 = 82 tests, all OK | `tests/Feature/Talent/` | each OK as listed |

Not mine, only seen: `CareersController.php`, `talent_jobapplicationcontroller.php`, `InterviewBrief.php`, `CandidatePackTest.php` (modified by the other builders in the same tree), `CandidateComposite` / `CandidateRanking` / ranking controller, S8B files, `routes/talent_assessment.php` blocks S7A and S8B, `Audit` S8B blocks. I did not touch them.

### WRITTEN BUT NOT TESTED
None. Every file I wrote was run at least once; the last one written (`AssessmentSweepScheduleTest`) ran OK (6, 26) just now, and `php -l` is clean on all 26 PHP files I created or changed.

### HALF-DONE
Nothing in the code. One cosmetic slip in a test: in `AssessmentExtendTest.php` the LAST test (a retake made in the meantime) sits under a comment heading that says "a host without the rounds" (that heading belongs to nothing now; rename it "a retake"). No effect on any result.

### NOT STARTED (planned, so the next person can pick them up; the code for each already exists)
1. `AssessmentHrViewTest`: (a) the interviewer audience of the pack gets NONE of `integrity`, `left_page`, `pasted`, `timed_out`, `time_extended` (a sentinel scan like the one in `CandidatePackTest`; by construction `INTERVIEWER_ALLOW` copies named keys only and my code sits after `if (! $hr) return $round;`, but no test of mine proves it for the new keys); (b) the Results list `can_extend` matrix on a migrated host (started + timed = true; invited, handed in, replaced, untimed = false), `integrity` numbers and `deadline_at` as ISO.
2. `extend` on a host without the rounds migration answers 409 `not_ready` (code at the top of `extend`; untested).
3. `talent:assessment-sweep` on a host without the rounds migration prints "Nothing to do..." and exits 0 (code in `handle()`; untested).
4. Not run, for time: the whole `tests/Unit/Audit` folder (I ran only `AuditRouteDeclarationTest`), `AuditScopeTest`, `MenuRightsEnforcementRulesTest` (the `extend` route is already judged as an Edit by the existing `api/talent/assessment/sittings/*` rule; the two public routes are not judged), `InterviewSweepScheduleTest` (the interview sweep is untouched; my schedule test asserts it is still scheduled once). The lead's gate should run these.

## 2. SchedulerHardeningTest and the pin
- Baseline BEFORE any edit of mine (12 tests, 102 assertions, 3 failures): `test_no_command_is_scheduled_twice_and_every_scheduled_command_exists` (kg:ingest-hr-activity twice), `test_every_overlap_lock_has_an_explicit_short_expiry` (stops at `kg:ingest-connector-sources`), `test_the_competency_sweeps_run_daily_at_seven_india_time_and_the_plan_scan_is_scheduled` (Windows runInBackground).
- AFTER my pin and my schedule entry (12 tests, 103 assertions, 3 failures): the SAME three names, and no fourth. The one extra assertion is my command being known to Artisan in the first test.
- Honest limit: because the expiry test stops at `kg:ingest-connector-sources`, it never reaches my entry, so my pin line is correct by reading but not exercised by that test. `AssessmentSweepScheduleTest` asserts `expiresAt === 30`, `*/15 * * * *`, onOneServer, runInBackground, scheduled once, catalogued, not held, and that the pin line is in `SchedulerHardeningTest`.

## 3. Other results of the keep-green list
`TalentRoundChainTest` OK (16, 163), `TalentRoundInviteTest` OK (12, 169), `ClosureBe5AssessmentLinkTest` OK (6, 80), `CandidateAssessmentThrottleRoutesTest` OK (2, 4), `CandidateReportRoutesTest` OK (12, 119), `AuditRouteDeclarationTest` OK (25, 100). `CandidatePackTest` (37 tests): 2 failures, BOTH caused by builder A's `composite` key (`assertArrayNotHasKey('composite')` at the time of my run, lines 589 and 788); none by my keys. A has since modified that test file in the tree; I did not re-run it after that.

## 4. What I saw and did not fix (decisions for the lead)
1. A link that ends mid-test: `start` does not lengthen `token_expires_at`. A candidate who starts a 60-minute test 10 minutes before the link ends meets 410 "expired" at minute 10 (as before this slice, for any test). Only `extend` lengthens a link. Should `start` raise the link end to deadline + 30 s?
2. Tests already running at deploy time have no deadline and are never timed, refused or swept (deliberate: nothing is taken from anybody who began under the old rules). They stay "In progress" until the candidate hands in, as today.
3. The sweeper does not retry a failed decision: `AssessmentHandIn` burns the link first (exactly like a Submit), so a sitting whose decision threw stays `submitted`, the run exits 1, and HR can decide it again with `re-evaluate` (proved in `AssessmentSweepTest`). A persistent bug is therefore reported once, not retried every 15 minutes.
4. The candidate's `submit()` now delegates to `AssessmentHandIn::run` and the private `autoScoreMultipleChoice` left the controller: same behaviour, tests green, but it IS a change to existing submit code, so it deserves the lead's eye.
5. `extend` audit type is `recruitment.assessment_time_extended` in the Recruitment pair (as CONTRACT_W4 lists), while the older `re-evaluate` of the same controller lives in the TalentGeneral pair (`talent.assessment_re_evaluated`). Both work; only the filing differs.
6. IDE warnings of the form "Call to unknown method buildTimerWorld()" in my test files are false (the IDE does not see trait methods in the scratch tree); PHPUnit is green.
7. `config/menu_rights_enforcement.php`: no edit needed; the existing `recruitment` rule already judges `api/talent/assessment/sittings/*` as an Edit.
8. Nothing was sent by any code path I wrote: no e-mail, no notice. A flag never fails, rejects, holds back or lowers anybody (proved: a perfect paper with 12 departures and 2 pastes still passes, `AssessmentSignalTest`).
