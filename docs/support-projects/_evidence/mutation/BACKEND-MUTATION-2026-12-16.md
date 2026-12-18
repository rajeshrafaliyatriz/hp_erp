# Mutation proof of the Support Projects back end — 16 Dec 2026 (lead)

Method: `sp_mutate.py` (Track C's runner, 16 self-tests), run in a SCRATCH COPY of hp_erp (`D:/dev/spm/hp_erp`, a real copy of `vendor`, no `.env`) so that no agent or session running tests in the shared tree ever sees a mutant. Each mutant breaks ONE decision of the code; the tests named for it must go red; the file is restored byte for byte afterwards (checked). The shared PHPUnit lock `D:/g2g-wpa1-work/phpunit.lock` was taken once for the run (it waited for another session's sweep first).
Spec: `make_support_projects_mutants.py` -> `support_projects_mutants.json` (31 mutants), `make_support_projects_followup_mutants.py` -> `support_projects_followup_mutants.json` (4). Raw results: `support_projects_mutants_result.json`, `support_projects_followup_mutants_result.json`. Tags: `verified` = run by the lead.

## First run (31 mutants, 10:13-10:35 IST) — verified

| Group | Mutants | Result |
|---|---|---|
| ProjectVisibility (D12): creator, manager, sponsor, member, view right (row rule), everybody sees, SQL kind inverted, `whereVisible` no-op, SQL ignores view right, SQL drops members | PV1-PV10 | **10 of 10 KILLED** by `ProjectVisibilityReadersTest` (the one test that asks 17 readers as 11 kinds of person) |
| TaskEditAccess (D5): project authority | TE2 (year scope), TE3 (tenant scope), TE4 (sponsor), TE6 (whole clause) | **4 KILLED** by `dt09` |
| | TE1 (archived by DATE), TE5 (archived by STATUS) | **2 SURVIVED, not expected** (see below) |
| TaskScheduleService (D5): completed task, one-day span, inverted pair check, authority, ongoing, source-owned | TS1, TS2, TS3, TS4, TS6, TS7 | **6 KILLED** by `ScheduleVersionedRouteTest` |
| | TS5 (organisation scope of the task read) | **1 SURVIVED, not expected** (see below) |
| | TS8 (early 409 check), TS9 (compare under the row lock) | **2 SURVIVED, declared** |
| DependencyScheduleRules (D6): same-day, SS anchor, lag, ok/violated swapped | DR1-DR4 | **4 of 4 KILLED** by the unit test (and the pin test) |
| GanttFeedService (D7): deleted task, PRIVATE task | GF1, GF2 | **2 of 2 KILLED** by `GanttFeedTest` |
| Totals | 31 | **26 killed, 5 survived (2 declared + 3 unexpected), 0 invalid, 0 timeouts; all files restored byte for byte** |

## The three unexpected survivors, explained, fixed, re-run (4 follow-up mutants, 10:35-10:38) — verified

* **TE1 and TE5 (a project archived by its date only / by its status only still grants authority): a REAL gap in the tests.** The archive route sets both markers, every fixture set both, so removing either check alone changed nothing. The test `test_dt09_the_authority_is_only_over_a_project_that_is_live...` now also plants a project archived by `archived_at` only and one archived by `status` only (older rows or another writer can set one). Re-run: **TE1b and TE5b KILLED.**
* **TS5 (the organisation scope of the task read in the schedule route is removed): a mis-targeted test path in the spec, not a weak test.** The cross-organisation case lives in `ScheduleRouteCharacterisationTest::test_another_organisations_task_is_not_found_and_a_deleted_task_is_not_found`. Re-run against it: **TS5b KILLED.** (Why it matters: `TaskEditAccess::can` trusts a privileged ROLE, not the task's organisation, so this one `where` is the route's only organisation isolation.)
* **DP1 (a mutant of the fix made the same morning):** the permission matrix case VIS-03 showed that the dependencies screen's task picker still named the tasks of a hidden Support Project (title and project id). `DependencyController::taskOptions` now applies `ProjectVisibility::whereNoneHidden`; the new reader `the task picker of the dependencies screen` in `ProjectVisibilityReadersTest` failed before the fix (2 named failures) and passes after it (10 tests, 172 assertions); mutant DP1 (the fix removed) is **KILLED**.

## The two declared survivors

TS8 removes the early stale-version check in `plan()`; TS9 removes the compare under the row lock in `commit()`. With one SQLite connection each is covered by the other, so the tests cannot tell. The proof is on the real MariaDB: `_evidence/e2e/sp_concurrency_run.sh` (two real connections, same `expected`, different new dates): **3 of 3 rounds exactly one 200 and one 409, stored date = the winner's** (`_evidence/db/dev-concurrency-20261216.txt`). That shows the pair is safe; it does not show that the LOCK alone is what decides (it would take a run with both checks removed).

## Not covered by this run (open)

The splices (search, CRM, calendar, bulk import, Dashboard save): Track A2's tests are being written; their mutants are specified after its report. Track B1's front-end core has its own 249-mutant self-check (agent-read). The Gantt component and the screens do not exist yet. `ProjectController`, `SupportProjectTickets`, `ProjectTaskLinker::homeRefusal`, `GanttFeedService` beyond GF1/GF2, the batch rollback and the migrations were NOT mutated by the lead today.
