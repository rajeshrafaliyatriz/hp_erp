# PROGRESS S2: working days from the shift, payroll week-off fix, exit closes the doors, draft final dues

Session S2 of the week plan (28 Dec 2026 to 3 Jan 2027). Owner: Milan. Back end `C:\Users\MILAN\Downloads\hp_erp` on `Milan-2`, front end `C:\Users\MILAN\Downloads\g2gv0` on `milan1`. Started 30 Dec 2026.
Read first when resuming: `00-CONTRACT.md`, `S2-talent-and-hr.md`, this file, then the plan file `C:\Users\MILAN\.claude\plans\pasted-content-id-e83c-i-want-tender-melody.md` (full findings table, approved by Milan on 30 Dec).
Evidence tags: **verified** (I ran it / saw the rows), **read in source**, **inferred**, **unverified**. Replies to Milan: simple Gujarati in English letters, picture first, ONE recommendation, last line = status + rough percent.

## 1. What Milan asked in this session (30 Dec)
- Be S2: read the contract and `S2-talent-and-hr.md` completely; Milan's messages beat those files, extra asks are done, never "not in my brief"; decide small things and log them here; ship each item as the contract says.
- **extra (30 Dec): "deeper, not bigger".** His 4-question template (what a top professional would do that he is not asking for; the rawest material to start from; the methods and tools; what other than me or him would show the result is right), then a rewritten prompt used for the whole task. Answered in the approved plan; the rewritten prompt is section 2 below.
- Source of the tasks: `C:\Users\MILAN\Downloads\G2G_Audit_and_Week_Plan_2026-12-28.xlsx` (read; row 6 "Draft final dues at exit" is D; "Exit to payroll: Final Dues Calculation is a checklist line" is in its Gaps sheet).
- Also pasted: a generic process block (plan first, keep a progress document, parallel agents, targeted tests, no shortcuts, final report). Followed through this file, the item table and the contract's helper-agent limit (one or two at a time, none may start agents).

## 2. The deeper prompt (the one this session works from)
```
You are S2. Read Docs/week-2026-12-28/00-CONTRACT.md and S2-talent-and-hr.md first. Milan's messages beat both.
Same four items, same order (W, F, E, D); nothing added to scope. Depth = where each item starts and what proves it.

W  One working-days service. A NEW pure class (no DB, no clock) whose loader asks RosterTimeline for the week, so
   payroll and the Attendance grid get the same week by construction. Start from raw rows: for every active dev
   person say which source answers today and save the census. Per date: working | weekly_off | holiday | not_set
   (| not_employed when a window is given), plus the source. Order: closed assignment snapshot, live columns,
   department default only when the columns are empty, Sunday for a person with no roster (today's payroll rule).
   An all-off week is not_set. Batch per organisation and range. Holidays follow attendance and leave.
   Prove: seeded random tests vs a Python calendar oracle; invariants; consistency matrix vs the Attendance grid;
   query-count test; "alternate Saturdays" shown not expressible from ShiftWeek::normalise, written as a limit.

F  Payroll weekly off from the shift. Before any edit: pin the old engine (commit + blob), record getTotalDays
   (json + totalDays) per person-month with an input fingerprint, read-only (reuse ss_t1_parity.php), frozen Jul-Nov
   inputs + a fresh window. Change only the SOURCE of weekly-off dates (Sunday loops ~3963-3971 and ~4043), the holiday
   set, the Saturday-late guard, and bind the department id spliced into SQL (~3979). Same or fewer queries per
   employee (one W snapshot per organisation-month). A saved month reads its stored days (payslip PDF ~2212).
   Reason-code every difference; "other" must be 0; Sunday-only and unset people byte-identical.
   Fixture matrix for unexercised branches. Say with a picture what sandwich, "work on a weekly off" and joiner/
   leaver months mean for a 5-day person and ask Milan (not blocking). List other Sunday counters; fix payroll's.

E  Exit closes the doors. Raw first: a real old token of a status-0 test leaver to each route family; route:list --json;
   zero-date census of terminated_date; census of every column that points at a person. Door 1 = deny-by-default
   allow-list in ONE global gate (own payslips and documents only), enforced by DATE at request time; Door 2 =
   status 0 + every token deleted; never delete the person. '0000-00-00' means empty. One service, idempotent,
   one transaction + row lock, audited like Offboarding, dry mode, restore, TenantClock day. Refuse yourself, the last
   administrator (count by RoleKey), a group delegate, another organisation (404). Buttons + a level-triggered job
   that ships HELD until Milan reads its trial-run list; read-only access:audit-leavers must report 0. ONE
   "is a current employee" rule replacing the separate filters (list them). Handover list, Directory "Former
   employee", punch refusal (both punch entry points), 401 handling in the front end, hire-side yes/no.
   Prove with outside checks (real HTTP, sidebar endpoint, route inventory, Playwright as the leaver).

D  Draft final dues. Raw first: exit case row, leave-ledger rows, salary-structure rows, last payslip, the
   organisation's notice clause, what payroll and the leave-encashment engine each divide by today. Build the
   hand worksheet (xlsx with formulas) BEFORE the code; the card must match it to the paisa. Whole paise,
   rounding written on the card, notice policy as of the notice date, every line shows its working, missing input =
   "Needs HR input: ..." and the total stays open, list what is NOT included. ONE day-of-pay setting (default =
   today's calendar-day behaviour) read by final dues and leave cash-in; payroll stays on calendar days because its
   paid days include weekly offs. Nothing in the code writes to payroll (prove with a write listener).

Rails: live DB only after Milan's "go" per file (rehearse on zz_probe_ copies); nothing sent; shared tree = private-index
commits only; no secrets. Ship per item; finish with PR links, live "go" lines with evidence, Gujarati summary
with 3 pictures (payroll before/after for one 5-day person, exit case with two doors, final-dues card).
```

## 3. Item table
| Item | What | Status | Evidence | Commit | Waits for Milan |
|---|---|---|---|---|---|
| 0 | This progress file, evidence folder `evidence-s2/` | done | n/a | with W | - |
| W | One working-days service (`WorkingDays`, `WorkingCalendar`, loader through `RosterTimeline`) | done on dev, shipped with this commit | verified: 23 + 1 oracle + 9 loader tests, 10 of 10 deliberate bugs caught, census of 434 people and 13,020 person-dates with 0 disagreements against the Attendance grid | see section 8 | - (nothing uses it yet; safe to merge alone) |
| F1 | Pin + record the OLD payroll engine (golden master BEFORE any edit) | done | verified: recompute byte-identical to the 22 Dec baseline (2,036 user-months) | with W (so the pin precedes the payroll edit in history) | - |
| F | Payroll weekly off from the shift, reason-coded before/after | done on dev, shipped with this commit | verified: 2,036 user-months before and after, 106 with different paid days (+213 paid days over all of them), 0 unexplained, 0 change for a Sunday-only or no-roster person; 54 payroll tests; 8 of 8 deliberate payroll bugs caught; real MariaDB check of the Saturday-late SQL; query budget 4 statements per person | see section 8 | HR/payroll person to check the 5-day example (`evidence-s2/payroll-diff.md`); 5 questions with pictures (section 6) |
| E | Exit closes the doors (gate, service, job HELD, handover, directory rule, punch, UI) | not started | - | - | live "go" for 1 migration; release of the held job |
| D | Draft final dues (two Master Setup Areas, calculator, endpoint, card, worked examples) | not started | - | - | HR person check of the examples |

## 4. Decisions ("Decision: ..., because ...")
- Decision: no per-organisation switch for the payroll fix; payroll uses the shift weekly offs from the next run, because Milan said "change it" and there are no customers. A saved or locked month reads its stored days so history cannot drift. (`LeaveCountingPolicy` shows the from-month switch option; it would cost a second code path for ever.)
- Decision: W is a NEW pure class whose loader calls `RosterTimeline::load/week`, because attendance already answers "week on date" through it and payroll and attendance must never disagree; department default is a fallback only when the live columns are empty (it is read at hire today); a person with no roster keeps Sunday as the weekly off (today's payroll rule; 150 dev people).
- Decision: holiday rules in W follow attendance and leave (overlap, skip deleted, empty department = whole organisation), because 2 of 3 readers do; payroll changes from this are reason-coded; half-day holiday stays "full" in payroll (reported).
- Decision: Door state lives on `tbluser` (`terminated_date`, `relieving_date`, `status`); the global gate enforces by DATE at request time; the job only persists and tidies and ships HELD; Door 1 closes at the end of the last working day in the organisation's time (`TenantClock`); Restore only for a withdrawn exit. `'0000-00-00'` counts as empty everywhere in the new rule.
- Decision: on a host without the shift tables (`ShiftSchema::ready()` false) W answers as before them: nobody has a roster, the caller's fallback decides (payroll's Sunday). Because the in-memory payroll test world and an un-migrated host are both like that, payroll behaves as it did there.
- Decision: W's period of a closed assignment answers from the snapshot and the open period from the live columns, exactly as `RosterTimeline::week` does for attendance; the one tiny addition to that shared file is `RosterTimeline::usesSnapshot()` (a public one-liner so W can report the source).
- Decision: settings go in two organisation-only Master Setup Areas (grace days; day-of-pay basis + notice recovery), no new settings table; payroll's own pro-rating stays on calendar days (its paid days include weekly offs).

## 5. Findings that shaped the plan (short; full table in the plan file)
- `getTotalDays` returns PAID days; weekly off is paid; payroll counts Sundays only (`PayrollController.php:3963-3971`, `:4043`), so 5-day people are paid ~4 days less a month today. Many dev/live people are 5-day (22 Dec fingerprints). [read in source, counted from the frozen CSV]
- Dev today (30 Dec, SELECT only): 0 shift assignments, 0 department defaults, 425 active people = 131 Mon-Fri + 144 Mon-Sat + 150 with no roster. [verified]
- 200 dev people hold `terminated_date = '0000-00-00'` (orgs 3 and 7); 100 of them are active in org 3. [verified]
- The 3 dev exit cases (org 3, persons 98 / 88 / 151) have last working day 2026-08-30 (four months overdue); 88 and 98 are administrators. [verified]
- Token-based auth is scattered; `auth:sanctum` `/api/my-hr/*` and ~150 direct `PersonalAccessToken::findToken` calls do not check status. [read in source, helper report]

## 6. Extras and questions for Milan
- extra, 30 Dec: the "deeper, not bigger" 4-question template and rewritten prompt (section 2). Done in the plan; this file carries the result.
- extra (found while doing F, small, in the same file): the payslip PDF reads the days saved with the payslip instead of recounting them; `deleteMonthlyPayrolls` now asks the month lock (it did not); the holiday SQL that spliced the department id into the query text is gone; `getSaturdayLateCount` takes the weekly-off dates to leave out.
- **Decision (money, asked afterwards with a picture, not blocking): the sandwich rule judges a Saturday-Sunday block as one.** The rule cuts an off day whose two neighbours are both absent. A five-day person's Saturday and Sunday were each other's neighbour, so a weekend could never be cut: a five-day person who attended ONE day of a month was paid 11 days while a six-day person in the same state was paid 1. A block of touching weekly offs is now judged by the day before it and the day after it, like a lone Sunday, so a five-day person is treated like a six-day one. A lone off day is a block of one: every Sunday-only person is unchanged (verified). If Milan wants the old behaviour, it is one condition in `calculateLeaveCounts`.
- Questions with a picture, each with ONE recommendation (none blocks anything): (a) work done ON a weekly off earns nothing extra today (a Sunday punch never counted; a Saturday punch of a five-day person now does not either): keep and report; (b) a person who joins or leaves mid-month is paid every weekly off of the whole month, also the ones before they joined and after they left (pre-existing; W can give the dates, payroll does not use them): report the count, do not change now; (c) a half-day holiday is paid as a full day (pre-existing): keep and report; (d) the department attendance report's "Week Off" column still counts Sundays only, so HR sees 4 there and 8 in payroll for a five-day person: recommend making it read the same service (about 20 lines in `HrmsController`), say yes or no; (e) `hrms_weekdays` and `org.working_days` hold a third and fourth idea of the weekend and nothing that matters reads them: keep ignoring, say if you want them removed.

## 7. Live "go" lines waiting for Milan
(none yet; filled as items finish, each with its rehearsal evidence)

## 8. Verification log
- **W, pure rules** `bash D:/g2g-wpa1-work/phpunit-lock.sh tests/Unit/Attendance/WorkingDaysTest.php`: 23 tests, 359 assertions OK. [verified]
- **W against the independent oracle** `tests/Unit/Attendance/WorkingDaysOracleTest.php`: 320 seeded cases, 8,851 dates, 1,604 assertions OK. The answers come from `evidence-s2/tools/working_days_oracle.py` (Python `datetime`, written from the specification in its docstring; regenerate with `python -I ...working_days_oracle.py`). [verified]
- **W mutation check** (10 deliberate bugs, one at a time, original restored byte for byte, hash equal): all 10 caught (weekly off beats holiday; last employed day excluded; department default over a recorded schedule; weekday off by one; half beats full; department holiday ignored; last date skipped; fallback unused; holiday on a not-employed date; zero from-date accepted). [verified]
- **W loader on sqlite** `tests/Feature/ShiftSchedule/WorkingDaysLoaderTest.php`: 9 tests, 48 assertions OK: own week per person, another organisation's id gives nothing, closed assignment before / live columns after a change date, Sunday fallback, holidays like attendance and leave, department default only fills a gap, employment window opt-in, query count equal for 3 and 30 people, a host without the shift tables behaves as before them. [verified]
- **Nothing else moved**: `tests/Unit/Attendance` 172 tests OK; `tests/Feature/ShiftSchedule` 88 tests OK. [verified]
- **Census + consistency on dev** (`evidence-s2/tools/w_census_consistency.php`, SELECT only in a READ ONLY session, 551 statements, all SELECT; result in `evidence-s2/w-census.md`): 434 active people in 33 organisations; **275 are answered by the live roster columns (131 Mon-Fri, 144 Mon-Sat), 159 have no roster (Sunday fallback, so their pay does not move), 0 by an assignment snapshot, 0 by a department default**. 13,020 person-dates compared with the Attendance module's own reading (`RosterTimeline::evaluate` + the Attendance controller's own holiday code): absent/absent 6,305, weekend/weekend 1,899, holiday/holiday 46, unset/unset 4,770, **0 disagreements**. [verified]
- **F1 golden master before**: see `evidence-s2/golden-master-before/MANIFEST.md`: recompute byte-identical to the 22 Dec baseline, 2,036 user-months, sha256 `bbb94f14...`. [verified]
- **F, the payroll change** (`PayrollController.php`: weekly-off dates, holiday set and the attendance loop from the working-days service; Saturday-late skips a Saturday that is a weekly off; the sandwich rule judges touching weekly offs as one block; one calendar load per organisation and month in `monthlyPayrollCreate`; the payslip PDF reads the saved days; a lock guard on delete; the string-built holiday SQL is gone):
  - **Before/after on dev, read-only** (`evidence-s2/golden-master-before` and `-after`, harness `ss_t1_parity.php`, SELECT only, 43,213 statements, READ ONLY session): the before run is byte-identical to the 22 Dec baseline; of 2,036 user-months, 1,128 differ in components and **106 differ in paid days** (4,718.5 to 4,931.5, +213 over everything, mostly organisation 6 whose 10 of 11 people work Monday to Friday: 1,474 to 1,679). `evidence-s2/payroll-diff.md` has the table; every change has a reason code (`weekly_off_from_shift` 1,125, `org_wide_holiday_now_counted` 33, `only_attendance_was_on_a_weekly_off` 3) and **"other" is 0**; **no Sunday-only or no-roster person's paid days changed**; the 3 Sunday-only user-months that differ in components are one idle person (no attendance, total 0 before and after) whose Sundays now include organisation-wide holidays. [verified]
  - One picture (organisation 6, one five-day person, May 2026): before 16 attended days + 5 weekly offs (the Sundays) - 3 cut = **18** paid days; after 15 attended weekdays + 10 weekly offs (5 Saturdays + 5 Sundays) - 0 cut = **25**. A Saturday punched is a Saturday paid either way; the +7 is the Saturdays the person did not work. [verified numbers; "unverified until HR checks" what the policy should be]
  - **Tests** `tests/Feature/Payroll` (in-memory sqlite): 54 tests, 215 assertions OK = the 34 that existed (unchanged results: a person with no roster gets the old numbers line for line) + 13 in `GetTotalDaysWeeklyOffTest` (31 / 26 / 26 / mid-month 29 / weekends cut whole / holidays / the Saturday-late argument / handing a calendar in saves queries / reversed range / person not in the organisation) + 6 `DeleteMonthlyPayrollsLockTest` + 1 payslip test (loss of pay = month days - the days saved with the payslip). [verified]
  - **Mutation check** on the controller (8 deliberate bugs, original restored byte for byte, hash `771e5f74...` equal): all 8 caught; one (a calendar handed in is ignored) first SURVIVED because the first call of a process warms a cache and made the second variant look cheaper: the test now measures the second run of each variant and demands a saving of at least 5 statements, and the mutation is caught. [verified]
  - **Real MariaDB** (`evidence-s2/payroll-checks.txt`, SELECT only): the Saturday-late SQL with the new exclusion gives 1 / 0 / 1 / 1 / 0 on the two real late punches of organisation 3 (person 6); **query budget** for organisation 3 (108 people, October 2026): the organisation-wide load is 12 statements in 0.14 s, then 4.01 statements per person with the calendar handed in, against 10 per person when each call loads its own, so a month of 100+ people stays on the F-121 budget. [verified]
  - Other weekly-off counters (listed, payroll's fixed): `HrmsController.php` department attendance report "Week Off" (about line 1984, Sundays only: a DISPLAY number, now different from payroll's for a five-day person; not changed, see the question list), `AttendanceAdminController` / `AttendanceTrackingApiController` / `HRITDashboard\AttendanceApiController` (they read the roster through `RosterTimeline`, no Sunday rule), `helpers.php` `skip_sunday` (never passed), `WorkforceTrendService`, `TaskSla`, `PayrollController::payrollReport` (display only), `LeaveDayCounter.php` (`hrms_weekdays` weights feed leave balances and encashment: unclear, not changed). [read in source, helper report]
- Not yet proved: nothing reads the working-days service except payroll.

## 9. Lessons (for the lead; MEMORY.md is not edited by me)
(filled at the end)
