# S6 report: notices and reminders for interviewers (wave 3, 26 Dec 2026)

Builder S6. No git write in either repo (one `git init` + `git apply --check` in a throwaway scratch folder, outside both repos, to prove the two shared-file patches apply to HEAD), no migrate, no real database, no e-mail or SMS, no other agent started, no browser, no mutants. Back end + one small front-end action. Everything was run on in-memory sqlite and in the fake browser. NOTHING WAS EVER SENT: the mail gates stayed closed, the mailer is `array`, and the "sent" branch of a guest's mail ran through a recording copy of `InterviewGuestLinks` whose one seam (`transmit`) records and sends nothing.

## 0. What the owner gets, in one paragraph

An employee on a panel gets an in-app notice when they are put on an interview, when it moves, when it is cancelled and when they are taken off it (`talent.interview_panel_notice`, one event per person), and a reminder when their scorecard is waiting (`talent.interview_feedback_due`). A guest gets the reminder by e-mail through S5's `InterviewGuestLinks::sendAccessMail($row, true, 'reminder')` (the one place a guest's mail is built; I built none). Reminders: 60 minutes after the interview ended, then every 24 hours, at most 7, only from 08:00 up to (not including) 20:00 on the organisation's own clock, and they stop the moment the scorecard is in, the person says "did not attend", is excused or taken off, or the interview is cancelled. HR can send one by hand (at most one every 6 hours per person). The sweep never settles an interview.

## 1. Item table (item | what changed | the test | not done / why)

| # | Item | What changed (file) | Test | Not done / why |
|---|---|---|---|---|
| 1 | Two NEW events, `talent.` family | `app/Services/Talent/InterviewNotices.php` (records them; `words()`, `facts()`); payload = interview, application, participant, job title, date, time (+ `change`, or how late). No name, score, salary, e-mail. `recruitment.*` untouched | `InterviewPanelNoticeTest` (sentinel scan), `InterviewSweepTest::..._holds_no_candidate_name...`, `InterviewNoticeConsistencyTest` | The payload also carries `participant_id` (the notice is per PERSON) and, for the panel notice, `headline` + `message` (see 6.2) |
| 2 | `RecipientResolver::interviewPanel()` | `app/Services/Notifications/RecipientResolver.php`: 3 `use` lines, ONE `match` arm for the two events, one private method. The person is read AT DELIVERY from the roster row the payload names (tenant-checked); live + enabled (`status = 1`, `deleted_at` null) through the existing `liveOnce`; never a guest; `removed` is told only to a person who IS removed; a reminder is re-checked against `InterviewFeedbackState::forUser` | `InterviewNoticeResolverTest` (10) | Brief says "never a removed participant": a `removed` notice goes to the removed person on purpose (6.1) |
| 3 | Wiring | `NotificationDispatcher::NOTIFIES` (+2, with a comment block); `EventCatalogue::SHIPPED` (+2, ONE hunk); text = DATA migration `database/migrations/2027_02_04_140000_add_interview_notice_templates.php` (the text of the existing notices lives in `g2g_notification_template`); in-app only, `action_path` = `/module/talent-management/my-interviews` | `InterviewNoticeConsistencyTest` (catalogue invariants, NOTIFIES, `handledTypes`, placeholders vs payload keys, migration twice / `down()` / no table, Communication registry), `Finish9RecruitmentCatalogueTest`, `ClosureBe2NoticeConsistencyTest` | The panel notice has four sentences and the composer has no "if", so its row is the frame `{payload.headline}` / `{payload.message}` and the four sentences are ONE function (`InterviewNotices::words`), pinned by a test (precedent: `hr.employee_message`). The reminder's sentence lives whole in the table |
| 4 | Emitting the panel notice | The hook in `app/Models/talent/talent_interviewschedules.php` (keeps `$roster = sync()`, one call) and ONE call in `talent_interviewschedulescontroller::cancel()`; `InterviewNotices` queues and writes when the application TERMINATES (after the response and after the audit floor), fail-open (logged, never shown), idempotency key = interview + participant + change + the interview's time + the millisecond of the change | `InterviewPanelNoticeTest` (19), `AuditInterviewNoticeRoutesTest` (8: the real floor, create / edit / cancel) | Guests are not notified here (S5 mails them) |
| 5 | The sweep | `app/Console/Commands/TalentInterviewSweepCommand.php` + `app/Services/Talent/InterviewReminders.php`; `routes/console.php` (one entry like its neighbours, `TaskRunLedger::track(... 'talent.interview_sweep')`); catalogue key in `config/platform_services.php` (ONE hunk). Options `--tenant=`, `--dry-run`, `--limit=` (0 to 5000, default 200) | `InterviewSweepTest` (22), `InterviewSweepScheduleTest` (3), pinned `SchedulerHardeningTest` (+1 line, see 5 and 8) | (f) settling: not done on purpose, see 6.3 |
| 6 | Manual nudge | `POST api/interview-schedules/{id}/participants/{pid}/remind` (`profile:admin,hr,recruiter`) in `routes/talent_interviews.php` (own delimited block), `app/Http/Controllers/talent/InterviewReminderController.php`, `InterviewReminders::nudge()`; `manual_nudge_hours` = 6 in `config/talent_interviews.php` + `InterviewPolicy::reminders()` (one line each); audit declaration + typed line `recruitment.interviewer_reminded` in the two Recruitment audit files (own delimited blocks) | `InterviewRemindRouteTest` (12), `AuditInterviewNoticeRoutesTest` | |
| 7 | Tests (back end) | new world `tests/Support/BuildsInterviewNoticeWorld.php` (uses S4's `BuildsInterviewWorld`, edits no shared kit) + 7 new test files | counts in section 3 | |
| 8 | Front end: "Remind" | `components/domain/talent/interviews/interview-remind-button.tsx`, `services/talent/interview-remind.ts`, `lib/talent/interview-remind.test.tsx` | 11 / 11, ESLint 0, scoped `tsc` 0 | NOT mounted (the lead mounts it): the one line is in section 9 |

## 2. Files (one path per line; nothing deleted; every file pure LF, no BOM, checked with Python)

hp_erp (branch Milan-2), CREATED:
- app/Services/Talent/InterviewNotices.php
- app/Services/Talent/InterviewReminders.php
- app/Console/Commands/TalentInterviewSweepCommand.php
- app/Http/Controllers/talent/InterviewReminderController.php
- database/migrations/2027_02_04_140000_add_interview_notice_templates.php (data only; NOT applied)
- tests/Support/BuildsInterviewNoticeWorld.php
- tests/Feature/Talent/InterviewNoticeResolverTest.php
- tests/Feature/Talent/InterviewPanelNoticeTest.php
- tests/Feature/Talent/InterviewSweepTest.php
- tests/Feature/Talent/InterviewRemindRouteTest.php
- tests/Feature/InterviewSweepScheduleTest.php
- tests/Unit/Audit/AuditInterviewNoticeRoutesTest.php
- tests/Unit/Events/InterviewNoticeConsistencyTest.php

hp_erp, CHANGED (each hunk small and exact-string; the two shared dirty files have exactly ONE hunk each):
- app/Services/Notifications/RecipientResolver.php (3 `use` lines, one `match` arm, one method `interviewPanel()`)
- app/Services/Events/NotificationDispatcher.php (`NOTIFIES` +2 with a comment)
- app/Services/Events/EventCatalogue.php (SHARED, dirty in the other session: ONE hunk, section 4)
- config/platform_services.php (SHARED, dirty in the other session: ONE hunk, section 4)
- routes/console.php (one entry appended at the end)
- routes/talent_interviews.php (my block between `BEGIN/END ... slice S6`, after S4's group; S5's blocks untouched)
- app/Models/talent/talent_interviewschedules.php (the hook: `$roster = ...::sync(...)` and one call, between `BEGIN/END ... slice S6`; S5's `extendFor` block is below it, untouched)
- app/Http/Controllers/talent/talent_interviewschedulescontroller.php (`cancel()`: one call after the compare-and-set succeeded; S5's `index()` hunk untouched)
- app/Domain/Audit/Routes/Recruitment.php (delimited block, 1 route)
- app/Domain/Audit/Catalogue/Recruitment.php (delimited block, 3 types)
- config/talent_interviews.php (`reminders.manual_nudge_hours` = 6)
- app/Services/Talent/InterviewPolicy.php (`reminders()` returns `manual_nudge_hours`, clamped 1..168, default 6; docblock)
- tests/Feature/SchedulerHardeningTest.php (PINNED, one entry added: section 5)

g2gv0 (branch milan1), CREATED:
- components/domain/talent/interviews/interview-remind-button.tsx
- services/talent/interview-remind.ts
- lib/talent/interview-remind.test.tsx

Scratch (not in a repo): `...\scratchpad\w3\S6\S6_*` (gate script and results, the scoped tsconfig, the two hunk patches, two throw-away probes).

## 3. Commands and results (all `php vendor/phpunit/phpunit/phpunit <path> --no-coverage --colors=never`, one process at a time, from `C:\Users\MILAN\Downloads\hp_erp`; gate script `S6_be_gate.sh`, results `S6_gate1..4.txt`, `S6_final_*.txt`)

MY tests (tests / assertions): InterviewNoticeResolverTest 10 / 70; InterviewPanelNoticeTest 19 / 162; InterviewSweepTest 22 / 179; InterviewRemindRouteTest 12 / 146; AuditInterviewNoticeRoutesTest 8 / 94; InterviewNoticeConsistencyTest 6 / 54; InterviewSweepScheduleTest 3 / 21. Total 80 tests.

Named in the brief: `tests/Unit/Events/Finish9RecruitmentCatalogueTest.php` 5 / 196 OK; `tests/Unit/Events/ClosureBe2NoticeConsistencyTest.php` 5 / 51 OK; `EventCatalogue::assertInvariants()` = [] (asserted in InterviewNoticeConsistencyTest and both files above); the whole `tests/Unit/Audit` folder 150 / 3106 OK; the whole `tests/Unit/Events` folder 16 / 301 OK; `tests/Feature/SchedulerHardeningTest.php` 12 tests, 3 FAILURES THAT ARE NOT MINE AND ARE RED AT HEAD (section 8, first item).

Everything that saves an interview schedule through the model (the hook runs in all of it), all OK: InterviewRoster 17 / 102, InterviewFeedbackState 12 / 84, InterviewScorecard 32 / 257, InterviewBlindRule 12 / 170, LegacyFeedbackPath 10 / 79, InterviewScheduleFields 13 / 107, MyInterviews 59 / 495, Finish6InterviewCancel 27 / 360, Finish6Audit 6 / 122, Finish9InterviewFields 11 / 119, Finish9RecruitmentEvents 19 / 231, ClosureBe1ApplicationStatus 11 / 202, Finish6bDecisionOnCancelled 3 / 36, TalentDashboardCenter 16 / 215, InterviewFeedbackRouteSecurity 1 / 2, MyTalentRoutes 2 / 46, InterviewMigrations 9 / 99, InterviewScorecardStats 2 / 11, ClosureBe1InterviewSchedule 16 / 213, ClosureBe1PostingDelete 15 / 137, ClosureBe4Interviewers 13 / 105, ClosureBe4PostingDelete 18 / 137, ClosureBe4RequisitionReaders 13 / 112, Finish6MigrationSql 15 / 29, Finish6cBoardCancelledRound 4 / 27, Finish8aBaselineMigrations 27 / 7481, Finish8bConsentFilter 8 / 84, HiringStagesReaders 33 / 197, CandidatePack 37 / 583, CandidatePackScorecardCount 2 / 10, MyInterviewsAssessment 5 / 69, Fields/FieldRegistry 8 / 183, ClosureBe2HireNotice 14 / 52, ClosureBe2SelfReviewNotice 20 / 130. The notice chain of other modules: NotifyEmailValve 12 / 47, CourseAlertService 15 / 108, PlanOverdueScan 10 / 74, CertificationExpiredScan 8 / 68, RatingRequestedNotification 4 / 48, TaskRunLedger 10 / 35, Communication/TemplatesTest 5 / 20, MenuRightsEnforcementRules 7 / 282, `tests/Unit/Communication/SendSiteBaselineScanTest.php` 3 / 18 (my files add no send site). S5's current files, read-only check that my hook does not disturb them: InterviewGuestBrief 4 / 237, InterviewGuestDoor 23 / 1347, InterviewGuestHr 24 / 347, AuditInterviewGuestRoutes 7 / 187 (the last inside the Audit folder).

`php -l` on all 27 PHP files I created or changed: no syntax errors. Line endings checked with Python: all pure LF, no BOM.

Front end (from `C:\Users\MILAN\Downloads\g2gv0`): `node --import tsx --test --test-concurrency=2 lib/talent/interview-remind.test.tsx` 11 / 11; `node node_modules/eslint/bin/eslint.js` over the three files: exit 0, no output; a scoped `tsc -p <scratch tsconfig extending the repo's> --noEmit` over the three files and everything they import (548 files): exit 0, no errors (4 seconds). The scratch tsconfig lives outside the repo.

## 4. Shared-file hunks (the two files that are dirty in the other Claude session's tree)

Each has ONE hunk, far from the other session's deleted lines (their deletions are at about line 487 of `EventCatalogue.php` and line 678 of `config/platform_services.php`; I did not touch them). Ready-to-apply patches of ONLY my hunks, against HEAD's text, are in scratch: `...\scratchpad\w3\S6\S6_shared_hunk_EventCatalogue.patch` and `S6_shared_hunk_platform_services.patch` (`git apply --check` passed against HEAD's text of both files). The exact text:

### 4.1 `app/Services/Events/EventCatalogue.php`, inside `SHIPPED`, right after `'performance.self_review_passed_on'`

OLD (exact):
```
        'performance.self_review_passed_on' => [
            'NotificationDispatcher' => self::REACTOR,
        ],
        'task.rejected' => [
```
NEW (exact):
```
        'performance.self_review_passed_on' => [
            'NotificationDispatcher' => self::REACTOR,
        ],
        // Talent interviewer programme, wave 3 (26 Dec 2026). An interviewer on a panel is told, in the app, when they are put on an interview, when it moves or is cancelled, when they are taken off it,
        // and when their scorecard is waiting. One event per person, written by App\Services\Talent\InterviewNotices (after the response, with an idempotency key); the dispatcher reads the person again at
        // delivery (RecipientResolver::interviewPanel). The `talent.` prefix keeps them out of the seven pinned `recruitment.*` workflow events. A guest interviewer has no account and is e-mailed instead.
        'talent.interview_panel_notice' => [
            'NotificationDispatcher' => self::REACTOR,
        ],
        'talent.interview_feedback_due' => [
            'NotificationDispatcher' => self::REACTOR,
        ],
        'task.rejected' => [
```

### 4.2 `config/platform_services.php`, inside `tasks`, after `competency.course_autopilot`

OLD (exact):
```
            'estate_reason' => 'One pass covers every organisation that switched it on; each course is created inside its own organisation.',
        ],

        'documents.purge_trash' => [
```
NEW (exact):
```
            'estate_reason' => 'One pass covers every organisation that switched it on; each course is created inside its own organisation.',
        ],
        'talent.interview_sweep' => [
            'label' => 'Interview scorecard reminders',
            'description' => 'Every 15 minutes: reminds the interviewers who still owe a scorecard (the first reminder 60 minutes after the interview ended, then every 24 hours, at most 7, only between 08:00 and 20:00 on the organisation\'s own clock) '
                . 'and clears an outside interviewer\'s old access 30 days after it ended. A person with an account gets an in-app notice (delivered by events:react); a guest gets an e-mail, only while e-mail is on for the organisation. It never settles an interview.',
            'command' => 'talent:interview-sweep',
            'module' => 'events',
            'component' => 'events.store',
            'tenant_scoped' => false,
            'estate_reason' => 'One pass covers every organisation together; each reminder is judged on its own organisation\'s clock.',
        ],

        'documents.purge_trash' => [
```
(`tenant_scoped => false` on purpose: a tenant-scoped task gets a per-organisation "Run now" and schedule override on the Scheduler screen; one pass covers every organisation, each judged on its own clock. `--tenant=` still works by hand.)

## 5. Pinned tests changed on purpose

1. `tests/Feature/SchedulerHardeningTest.php`: ONE entry added to `$expected` in `test_every_overlap_lock_has_an_explicit_short_expiry`: `'talent:interview-sweep' => 10` (a comment names the slice). That test (and two others of the file) are ALREADY RED AT HEAD for reasons that are not mine (section 8, item 1), so it cannot show my line green by itself. My line was proved in two ways: `InterviewSweepScheduleTest` asserts the entry's expiry (10), expression (`*/15 * * * *`), `onOneServer`, `runInBackground` (false on Windows, as `TaskRunLedger::track` does), catalogue key and that it is not held; and a TEMPORARY copy of the pinned test with the other jobs' missing entries listed (deleted at once, never left in the tree) got through every per-job expiry check including mine.
2. (Not changed after all.) I first had to adjust `tests/Unit/Audit/AuditInterviewScorecardRoutesTest.php` (S4's world records the notices of the interviews it sets up and the first HTTP request flushed them into its event counts). Then I made `InterviewNotices` write NOTHING while the in-app words are not installed (the PL5 rule, section 6.4), which S4's world does not have; so that file is back to its committed bytes (`git status` shows it clean) and passes 6 / 180 untouched.

No front-end pinned file was touched.

## 6. Where the brief, the plan and the source differ; decisions you may want to change

1. **A `removed` notice goes to the REMOVED person.** The brief says the resolver never names "a removed participant", but the notice "you were taken off the interview" is for exactly that person. Rule in `interviewPanel()`: `assigned`, `rescheduled`, `cancelled` and reminders go to a person who is ACTIVE now; `removed` goes to a person who is REMOVED now. Excused, "did not attend", guests, disabled, deleted and another organisation's people get nothing.
2. **The payload is per person and carries the sentence.** The brief lists interview, application, job title, date, time and `change`. The notice is one event per PERSON (a "you were added" to the whole panel would be false), so the payload also holds `participant_id`; and because the composer has no conditionals the panel notice also holds `headline` + `message` (the four sentences are `InterviewNotices::words()`, pinned word for word). Dates read "12 Mar 2027", times "10:30 am", the way My interviews writes them.
3. **Who settles an interview: nobody.** In the new path the sweep, the scorecard and the nudge never touch `talent_interview_schedules.status` or the application (S4 report 6.D; `advanceTo('Completed')` lands the card in the Hired column by today's mapping, which the owner has not decided). `test_the_sweep_never_settles_an_interview` proves it (every scorecard in, two sweeps a week apart, the row and the candidate unchanged). The command's docblock, the catalogue text and `routes/console.php` say so.
4. **No words, no event.** `NotificationComposer` writes nothing for an event type that has no active in-app template and the dispatcher still marks the event delivered (its ledger is permanent): an event recorded before migration 2027_02_04_140000 runs would be a notice that never arrives. Like the PL5 sweeps, `InterviewNotices::record()` writes NOTHING while the row is missing (`templateReady`): the sweep counts it as "held back" (no counter moves, so the reminder is written as soon as the words exist), HR's button says "The wording of this notice is not installed on this server yet ...", a panel notice is logged once per job. **RUN THE DATA MIGRATION WITH OR BEFORE THE CODE.**
5. **After the response, not inside the save.** `EventRecorder::record` marks the request "already audited", and the audit coverage floor then stays silent: the typed lines `recruitment.interview_scheduled` / `interview_updated` / `interview_cancelled` (written by the floor after the response) would be LOST. So `InterviewNotices` queues and writes when the application terminates (`app()->terminating`, which runs after the floor's `terminate()`; a console command runs it at the end, a test calls `InterviewNotices::flush()`). `AuditInterviewNoticeRoutesTest` proves it on the real floor for create, edit and cancel: the floor's line exists, has the lower id, and the notices follow. In production this is also after the response is sent.
6. **A manual nudge counts as a reminder.** It moves `last_reminded_at` (the next automatic one is a day later, not an hour later) AND `reminders_sent` (the cap of 7 protects the person from being messaged, so every reminder counts); it ignores the 08:00-20:00 hours and the cap, never the six-hour rule. Change this if the owner wants hand-sent ones not to count.
7. **The sweep does not mail a guest whose access has ended** (revoked, expired, cleared, a cancelled interview): `InterviewGuestLinks::accessState` is asked first (it would refuse anyway, and the sweep would knock every 15 minutes). They are counted ("N guests whose access has ended"), and reminders resume if HR makes new details. S5's access lasts the end + 3 days, so a guest is reminded on the first three days at most.
8. **Overlap lock 10 minutes**, as the brief and the plan write. The header of `routes/console.php` says "fifteen-minute 30"; the neighbours vary (a 10-minute lock on a 5-minute job). 10 means a lock left by a killed run is gone before the next quarter-hour. Tell me to use 30 if you prefer the header's rule (one number in the route and one in the pinned test).
9. **No `->when(table guard)` on the schedule line.** A guard would have needed an edit to a second pinned test list and `filtersPass`; the command itself says "Nothing to do" and ends (exit 0) on a host without the migrations, which is the same result.
10. **`tenant_scoped` false** for the catalogue entry (see 4.2).
11. **Skipping the actor.** Nobody is told about their own click (`created_by` / `updated_by` of the saved row, or the cancel's token owner): an HR person who schedules an interview and puts themselves on the panel is not sent "you have been added". Proved in `AuditInterviewNoticeRoutesTest` (create) and `InterviewPanelNoticeTest`.
12. **`MessageTypes` labels.** The Communication registry falls back to "Talent interview panel notice" / "Talent interview feedback due" for the two events (its `EVENTS` map is not my file). Two lines there would give plain labels: `'talent.interview_panel_notice' => ['talent', 'An interview you are on has changed', 'optional']` and `'talent.interview_feedback_due' => ['talent', 'Your interview scorecard is waiting', 'optional']`.
13. **`events:react` timing.** The in-app notices are written by `events:react` (every 10 minutes, `--max-age-days=7`), so a notice arrives within about ten minutes of the save or the sweep; the e-mail valve does not apply (no e-mail template is seeded: in-app only, like the hire and review notices).

## 7. Not done, and why

- **Guests are not told when an interview moves or is cancelled.** Neither my brief (guests are not notified here) nor S5's (access extended on a move, mail only on invite / resend / reminder) covers it. A third `kind` (`rescheduled`, `cancelled`) of `sendAccessMail` would. Left for the lead's decision.
- **The "Remind" button is not mounted** (S5 owns that area of the Interviews tab): one line, section 9.
- **No `notified_at` for employees**: that column is S5's "invite e-mailed" mark for guests; I left it alone.
- **No debrief-panel mount**: the HR debrief (`interview-debrief.tsx`) lists the same people with Send back / Excuse / Ask again; "Remind" could sit there too (same component, same props). Not asked, not done.
- **`MessageTypes` labels** (6.12) and **per-organisation policy** (the six-hour limit and the hours are one set for everyone, in `config/talent_interviews.php`; S8 moves them to Master Setup).
- A real run of `talent:interview-sweep` or `events:react` against any database: never, by the rules.

## 8. Seen and not fixed

1. **`tests/Feature/SchedulerHardeningTest.php` is RED AT HEAD, before and without my change.** Three failures: (a) `test_no_command_is_scheduled_twice...`: `kg:ingest-hr-activity` is scheduled twice under one command name (`--source=leave` and `--source=payroll`); (b) `test_every_overlap_lock...`: `kg:ingest-connector-sources` has no entry in `$expected` (HEAD's `routes/console.php` holds four `kg:` jobs, added on 25 Dec by `7651165b8`; the test, last touched 24 Dec, names none: `git show HEAD:tests/Feature/SchedulerHardeningTest.php | grep -c "kg:"` is 0); `audit:seal`, `audit:verify`, `audit:spool-drain` and `g2g:push-competency-relationships-to-eb` are unpinned too; (c) `test_the_competency_sweeps_run_daily...` asserts `runInBackground` is true, and `TaskRunLedger::track` switches it off on Windows (a Windows-only red). "SchedulerHardeningTest must stay green" cannot be met on this machine; the lead needs to pin the kg and audit jobs (or let their owners).
2. `AuditContext::markRecorded()` is called by EVERY event insert: any code that records an event inside a request that a declared route's floor is meant to audit silences the floor for that request. Worth a line in the audit CONTRACT; `InterviewNotices` is written around it.
3. `Application::terminate()` does not clear its callbacks, so a `terminating` callback registered once runs after every later request in the same process (a test that makes several requests). `InterviewNotices` queues jobs and its one callback only drains the queue, so a second run writes nothing.
4. `tests/Feature/Concerns/BuildsNotificationWorld` creates its own `tbluser`, so it cannot be combined with the interview worlds: my world builds the notification tables by itself (same shapes).
5. The notification ledger's sqlite difference (`attempts + 1` inside VALUES for a NEW row) is known; `nwDeliver()` puts the ledger row first, as the existing notice tests do.
6. `PUT api/interview-schedules/{id}` with a date written `2027-03-12` over a stored `2027-03-12 00:00:00` makes the model say `wasChanged('interview_date')`. S5's `extendFor` hook uses that raw test; my hook compares the real moments in the organisation's clock (a form re-saved unchanged is not a move). S5's extension is only ever longer, so it is harmless there.

## 9. For the lead

**Apply order.** Migration `2027_02_04_140000_add_interview_notice_templates.php` (data only: two rows in `g2g_notification_template`, idempotent, `down()` removes exactly those two) WITH or BEFORE the code, after S4's two migrations (the sweep says "Nothing to do" until `talent_interview_interviewers` and the scorecard author exist). `php artisan migrate --path=database/migrations/2027_02_04_140000_add_interview_notice_templates.php --pretend` first. RELOAD PHP afterwards (`RecordSchema` memoises per process on MariaDB).

**The exact line for the owner to DRY-RUN the sweep** (reads only: prints interview and participant NUMBERS, never a name or an address; writes nothing, sends nothing, clears nothing):

`php artisan talent:interview-sweep --dry-run --tenant=<organisation id>`

(omit `--tenant` for every organisation; `--limit=N` caps a run; without `--dry-run` it is the real run the scheduler does every 15 minutes). It prints which database it runs on, then per organisation how many owe a scorecard, how many are due, not yet due, waiting for the morning, at the cap, guests whose access has ended, and how many guest accesses it would clear.

**The one-line front-end mount** (`components/domain/talent/recruitment/recruitment-center.tsx`, the Interviews tab, inside S4's `<ul aria-label="Scorecards">`; S5 edits this file, so mount it after theirs). Add the import and put the component at the end of the `<li>` of a person, after the state words:

```tsx
import { InterviewRemindButton } from '@/components/domain/talent/interviews/interview-remind-button'
...
<li key={person.id} className="text-xs text-muted-foreground">
  {person.name}: {/* the existing state words */}
  <InterviewRemindButton interviewId={interview.id} participantId={person.id} name={person.name} feedbackState={person.feedbackState} interviewStatus={interview.status} />
</li>
```
It draws nothing unless `feedbackState === 'pending'` and the interview is not Cancelled, and says in plain words what happened ("Reminder sent." / "A reminder was sent less than 6 hours ago." / "E-mail is off for this organisation, so the reminder was not sent. Copy the details instead." / the server's own sentence). (A future interview also has `pending` participants; the server then answers "This interview has not finished yet, so no scorecard is due." A `due` flag on S4's `participants[]` would hide the button earlier.)

**What the next slices can rely on.** `InterviewNotices::PANEL_EVENT / DUE_EVENT`, `afterSave()`, `cancelled()`, `flush()`, `feedbackDue()`, `words()`, `facts()`, `templateReady()`; `InterviewReminders::state()`, `windowOpen()`, `sweepTenant()`, `deliver()`, `nudge()`, `clearOldGuestAccess()`; `InterviewPolicy::reminders()['manual_nudge_hours']`. A guest mail is `app(InterviewGuestLinks::class)->sendAccessMail($row, true, 'reminder')` and nothing else.

**Counters** (`reminders_sent`, `last_reminded_at`) move only after a real send; a compare-and-set on the count that was read, so two runs move it once; an employee's reminder carries its number in its idempotency key (`talent.interview_feedback_due:p<participant>:auto:<n>`), so a run that wrote the event and died before the bump is healed, not repeated (`test_a_reminder_that_was_written_before_a_crash_...`).
