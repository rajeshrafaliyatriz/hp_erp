# BE-6 report (finish run, 24 Dec 2026): interview cancel (D2), HR withdraw of an exit case (D3), hand-over link counts as sent (D13)

State: all three items DONE, tests green. No git write command, no server, no mutants, nothing applied to any database. Scratch: `scratchpad\be6\` (originals in `be6\orig\`, test output in `be6\BE6_run_*.txt`, the follow-up patch `be6\BE6_followups.patch`).

## 0. READ THIS FIRST: three things the lead must do or decide

1. **REQUIRED, one line in a file outside my list.** HR's withdraw stores the word `Withdrawn`, and `app/Models/talent/OffboardingCase.php:61` (`ENDED_STATUSES = ['Closed','closed','cancelled']`) does not know it. Everything that asks `OffboardingCase::whereOpen()` (`TalentDashboardController` :184 open exits, :499 `pendingClearances` which would add 8 pending clearances for every HR-withdrawn case because its checklist is left as it was, :733; `OffboardingCaseFactory::open` :94) reads an HR-withdrawn case as still OPEN until `'Withdrawn'` is added, and so does My Talent through its own constants (`EXIT_ENDED`, `myExitCase`: the Employee's page would show the withdrawn exit and could not file a new resignation). My own controller does not depend on it (it excludes `Withdrawn` itself in `openCases()` / `withoutWithdrawn()`), the others do.
2. **A ready patch for that and the readers of interview status** (6 files, `git apply -p2 scratchpad\be6\BE6_followups.patch`; `git apply --check` is clean on the tree as it is now; NOT run against the suites): `OffboardingCase.php` (ENDED_STATUSES + comment), `MyTalentController.php` (EXIT_ENDED, `myExitCase`, `exitStatusLabel`; BE-7 also edited this file, a different hunk, the patch applies on top), `TalentDashboardController.php:426` ("interview feedback pending" counted a Cancelled interview), `HrDashboardService.php:386` (upcoming interviews listed Cancelled ones), `CandidateDropoffController.php:229` (funnel "interviewed" counted them), `feedbackController.php:204` (feedback did `UPDATE ... SET status='Completed'` on EVERY schedule of the candidate and job, which would overwrite a Cancelled one). Not in the patch: `InterviewController::recordDecision` (POST interviews/{id}/decision, `InterviewController.php:140`) does not refuse a Cancelled interview.
3. **Old test pins the old list rule, kept green on purpose.** `HrOffboardingSeesEmployeeCasesTest::test_the_centre_hides_a_withdrawn_resignation_everywhere` says the Employee's own `cancelled` case is out of HR's unfiltered list and totals. I could not edit it (not my file) and D3 says the Employee's `cancelled` "is unchanged and also shown under Withdrawn", so: the **unfiltered list shows HR's `Withdrawn` and still hides the Employee's `cancelled`; the filter `status=Withdrawn` lists both; the totals count neither**. If you want the Employee's one in the unfiltered list too, delete the `if (!$this->isWithdrawnFilter($status))` guard in `OffboardingController::index` and update that test.

## 1. D2 interview cancel

| What | Where |
|---|---|
| New action `cancel(Request, $id)` + `cancelRefusal`, `interviewHasStarted`, `cancelledEditRefusal` | `app/Http/Controllers/talent/talent_interviewschedulescontroller.php:545-715` |
| Route `POST interview-schedules/{id}/cancel`, `whereNumber('id')`, `profile:admin,hr,recruiter` (same gate as the resource), in a block named BE-6 | `routes/api.php:509-513` |
| `Cancelled` in the `in:` rule of `update` and `customUpdate` and in their `$allowedStatuses` (not in `store`: nothing is created cancelled) | same controller, `update` :280 (+ :376), `customUpdate` :448 (+ :515) |
| Narrow model rule `fallBackToShortlisted()` + `hasLiveScheduledInterview($except)` (advanceTo stays forward-only) | `app/Models/talent/talent_jobapplication.php:135-175` |
| Audit: type `recruitment.interview_cancelled` (label "Interview cancelled with a reason", sentence "{actor} cancelled an interview, giving a reason", tracks `status` only) and the route declaration | `app/Domain/Audit/Catalogue/Recruitment.php:113`, `app/Domain/Audit/Routes/Recruitment.php:42` |
| `getInterviewDetails` (not routed today) picks the latest round that is not Cancelled | same controller, :856 |

Behaviour. Cancellable only when status is Scheduled (or the legacy `active`) and date+time are still ahead (no time given: the whole day is ahead; unreadable time = no time; "exactly now" has started). Reason: trimmed, 3 to 500 characters (non-string = missing). 422 plain words for Completed / already Cancelled / other statuses / started; 404 for another organisation's, a deleted or an unknown id; 401 with no token. Compare-and-set update (two presses cannot both win). Stores `status='Cancelled'`, `cancel_reason`, `cancelled_by` (the token's owner), `cancelled_at`, `updated_by`; the columns are written only when `Schema::hasColumn` says they exist (a host that has not run the migration still cancels, without the reason). The candidate goes back to `Shortlisted` only from `Interview Scheduled` and only when no other live Scheduled interview (same applicant AND same organisation, not deleted) remains. Answer: `{status:1, message:'Interview cancelled.', data:{id,status,cancel_reason,cancelled_at,candidate_id,candidate_status,candidate_moved_back}}`.

**Decisions I took (say if you disagree):**
- Adding `Cancelled` to the `in:` rule would let a plain edit cancel without a reason, without the rollback and without the audit line, so `update`/`customUpdate` accept the word but **neither set it nor change it** (422 "To cancel an interview use "Cancel interview": it asks for a reason." / "This interview was cancelled and cannot be scheduled again. Schedule a new interview instead."). Other fields of a cancelled interview stay editable while its status stays Cancelled.
- "Live Scheduled" ignores the date: an old interview nobody closed out still holds the candidate at Interview Scheduled.
- Interview list (`index`) is unchanged: it returns every status, so Cancelled rows come back with `status:'Cancelled'` and `cancel_reason`; `?status=Scheduled` leaves them out. FE-3 must not draw them as live.

## 2. D3 HR withdraw of an exit case

| What | Where |
|---|---|
| `destroy` no longer deletes: status `Withdrawn`, `withdrawn_by`, `withdrawn_at`, `withdraw_note` (optional `note`, query or body, <= 500), activity-log entry, compare-and-set | `app/Http/Controllers/Api/Offboarding/OffboardingController.php:1191` |
| Helpers `hrWord`, `statusSpellings`, `withoutWithdrawn`, `openCases`, `withdrawnRefusal`, `withdrawalOf` | same file :1260-1330 |
| Refusal "This exit was withdrawn." (422) before validation in `update`, `decideClearance`, `updateClearance`, `uploadDocument`, `updateDocuments`, `addComment`, `updateExitInterview`, `destroy`; `updateStatus` keeps its older sentence for the Employee's `cancelled` and uses the new one for `Withdrawn` | same file |
| Lists: `index`/`show` read the word `Withdrawn` for both spellings and carry `withdrawal` (`by`, `by_employee`, `on`; the note only on `show`); filter `status=Withdrawn` (any case) = `Withdrawn`, `withdrawn`, `cancelled`; `overview` counts neither; `filters` and `store` treat a withdrawn person as free for a new exit; `show` no longer seeds empty columns on a withdrawn case | same file |
| Audit: type `offboarding.case_withdrawn` (stage before and after, never the note); the DELETE declaration now writes it; `case_deleted` stays in the catalogue for the old lines | `app/Domain/Audit/Catalogue/Offboarding.php:30`, `app/Domain/Audit/Routes/Offboarding.php:13` |

My additions: a **Closed exit cannot be withdrawn** (422 "A closed exit cannot be withdrawn."; the person has left); every write on the Employee's `cancelled` case is refused too (it now shows in HR's list as Withdrawn); a second withdraw is 422 and keeps the first note. Route and verb unchanged; the open clearance steps are left as they were.

## 3. D13 `candidateLink` on a draft

`app/Http/Controllers/talent/TalentOfferController.php:843-915` (only that method). A `draft` handed over becomes `sent`, `sent_at = now`, `expires_at = OfferStatus::lastDayFor()` only when empty (HR's own chosen day is kept, like `sendOfferLetter`); an offer already `sent` keeps both dates; the flip and the link are one `DB::transaction` (if `mint` throws, the offer is still a draft), with `status='draft'` in the WHERE. The "waiting for approval", rejected/expired and no-address refusals are unchanged and flip nothing. **My addition:** a draft whose chosen last day has already passed is refused with the existing expired sentence (it would otherwise become sent+expired with a link nobody can use).

## 4. Migrations (block 1100; NOT applied)

| File | What | Read from live BEFORE applying |
|---|---|---|
| `database/migrations/2027_01_29_110000_add_cancel_columns_and_cancelled_status_to_talent_interview_schedules.php` | `cancel_reason VARCHAR(500)`, `cancelled_by BIGINT UNSIGNED`, `cancelled_at DATETIME`, all NULL, one ALTER, only the missing ones; then appends `'Cancelled'` to the ENUM of `status` as the host has it (reads COLUMN_TYPE, keeps nullability, default, charset; leaves a VARCHAR or an ENUM that already lists it alone; stops loudly on a missing column or a default that is not a plain word). `down()` drops the 3 columns, never shrinks the ENUM. | `SHOW COLUMNS FROM talent_interview_schedules` (db3 snapshot says `status` is `enum('Scheduled','Completed','Under Review','Pending Review','Rejected','Selected')`, nullable, default Scheduled; confirm), and `SELECT status, COUNT(*) ... GROUP BY status` as before-image |
| `database/migrations/2027_01_29_110100_add_withdrawal_columns_to_talent_offboarding_cases.php` | `withdrawn_by BIGINT UNSIGNED`, `withdrawn_at DATETIME`, `withdraw_note VARCHAR(500)`, all NULL, one ALTER. `status` is varchar(20) per the create migration, 'Withdrawn' fits: no change to it. | `SHOW COLUMNS FROM talent_offboarding_cases` (is `status` still a varchar of at least 9, and not an ENUM?), `SELECT status, COUNT(*) ... GROUP BY status` |

Apply commands are in each file's header (`--path`, scratch table first on live per DB-RULES.md). Deploy order is free: the code writes the new columns only when they exist. Until the first migration runs on a host whose `status` is an ENUM, a cancel is refused by dev (strict) and stores an empty status on live (not strict): **run the interview migration before the front end shows the button.**

## 5. Tests (new, all green, run once each; the files I touched are in `tests/Feature/Talent/`)

- `Finish6InterviewCancelTest` 27 tests / 360 assertions: reason rules (data provider), not-cancellable cases, start-moment edges, the candidate (still-scheduled round, other applicant/organisation/deleted, every other status, narrow rule, compare-and-set), tenant 404 and 401, the route gate run through `RequireProfile` with real tokens (Employee 403, HR/recruiter/admin pass), Cancelled out of the lists, the edit guards, re-scheduling, a host without the columns, migration up/down on sqlite.
- `Finish6WithdrawTest` 11 / 223: status, who/when/note, nothing deleted, lists and filters and totals, `show`, every write refused (HR's and the Employee's), Closed, 404, new exit allowed, the Employee's own withdraw unchanged, host without columns.
- `Finish6HandOverLinkTest` 11 / 104: draft flips, kept last day, past last day, the clock after, already sent keeps dates, waiting for approval, rejected/expired, no address, mint failure rolls back, other organisation.
- `Finish6AuditTest` 6 / 122: the REAL floor on the REAL routes with real tokens and sentinels: one typed line each, the reason and the note and the exit reason and the candidate never stored, refused / second press / other organisation write nothing.
- `Finish6MigrationSqlTest` 15 / 29: the SQL sent to MariaDB (hand-written recorder in place of the database manager): one ALTER for the columns, the ENUM rewrite for 10.1 and 10.2.7+ default spellings, NOT NULL, no charset, VARCHAR untouched, loud stops, repeatable, `down()`.

Existing files of the area re-run and green: ClosureBe1InterviewScheduleTest, ClosureBe1OfferRulesTest, ClosureBe5OfferValidityTest, ClosureBe4OfferLinkTest, ClosureBe4InterviewersTest, ClosureBe1ApplicationStatusTest, ApplicationLifecycleTest, HrOffboardingSeesEmployeeCasesTest, MyTalentExitTest, TalentDashboardOffboardingTest, ClosureBe3OffboardingAiSourceTest, TalentAdministrationRouteSecurityTest, TalentAcquisitionRouteSecurityTest, and `tests/Unit/Audit` AuditRouteDeclarationTest, AuditTalentClosureRoutesTest, AuditTalentNewRoutesTest, AuditScopeTest, AuditChangeFloorTest, AuditCoreTest, AuditPlatformCatalogueTest. Not run: the whole `tests/Feature/Talent` and `tests/Unit/Audit` folders (BE-7 and BE-8a have half-built files in the same folder) and the patch of section 0.

## 6. For FE-3 (the front end of D2 and D3)

- Cancel: `POST /api/interview-schedules/{id}/cancel`, body `{reason}` (3 to 500), answer above; errors are `{status:0,message}` with 422/404. Cancelled rows come back from the list with `status:'Cancelled'`, `cancel_reason`, `cancelled_by`, `cancelled_at`.
- Withdraw: still `DELETE /api/offboarding/cases/{id}`; optional `note` (query or JSON body, <= 500); answer `{status:1,data:{id,status:'Withdrawn'}}`. A new `withdrawal` object on list rows and on the case: `{by?, by_employee, on, note?}`; status filter value `Withdrawn`; the board has no column for it (it is not one of the six stages).

## 7. Seen, not fixed

- `OffboardingController::update` (PUT) takes `status` as any string, so a crafted PUT could still write `Withdrawn` or `cancelled` without who/when/audit line (HR roles only; the old `cancelled` had the same hole).
- Pre-existing and untouched: the interview validators accept `Accepted` and `active`, which the live ENUM cannot hold (dev refuses, live stores an empty status). My migration only appends `Cancelled`.
- `store` of an interview still numbers rounds by `max(round_no)+1` over cancelled ones too (a cancelled round keeps its number; tested).
- `InterviewController::recordDecision` and `feedbackController` (section 0) can still act on a Cancelled interview.
- `routes/api.php` was edited with one Edit call while BE-8a and BE-7 were editing other places; I re-read the diff afterwards: my block (lines 509-513) and BE-8a's block are both present.
