# S2: working days from the shift, payroll week-off fix, exit closes the doors, draft final dues

Read `00-CONTRACT.md` first. Suggested back-end port 8012. Progress file: `PROGRESS-S2.md`. About 16 hours of work.
Order: W (one shared service, small), F (payroll fix), E (exit closes the doors), D (final dues). E and D both live on the exit case: do them one after the other. Milan's messages in your session beat this file.
The Grade select moved to S1. The Talent migration check and "My interviews" check moved to S3.

## The picture Milan has in his head

Every employee has a shift (a company may run a 5-day week, another a 6-day week, another a mix). The shift decides which days are working days. Attendance (punch in, punch out) lives on top of it. Payroll, leave, final dues and the exit all have to read the SAME week of the SAME person, and when a person is hired or resigns the Directory, the shift roster, attendance and access all follow. There are no real customers yet, so wrong behaviour can be changed, not worked around.

## W. One working-days service (about 2 h)

Build the one place that answers: for this person and this date range, which dates are working days, which are weekly offs, which are company holidays.
Where the data is (read it, do not guess): `app/Services/Attendance/ShiftWeek.php` (a week as seven entries, Monday first, `is_working`), tables `hrms_shifts`, `hrms_shift_days`, `hrms_shift_assignments` (per person, `valid_from`, `valid_to`, a `week` text, `kind`, `source`), `hrms_department_shift_defaults`, the older 21 roster columns on `tbluser`, and `hrms_holidays`. Resolution order per DATE (a shift change in the middle of a month must work): the person's assignment valid on that date, else the department default, else the roster columns, else the organisation's old default. Say in your progress file what each fallback is and which one real people on dev use today.
If a shift cannot express "alternate Saturdays off" (2nd and 4th), say so with evidence and leave it as a documented limit; do not invent it. Pure, unit-testable, no clock inside. Everything below reads this service.

## F. Payroll: weekly off from the person's shift (about 5 h)

Found on 29 Dec: `app/Http/Controllers/Payroll/PayrollController.php`, `getTotalDays` (line 3944): the weekly off is counted by `isSunday()` only (lines 3963 to 3971, then `$weekday_off` in the total at about line 4231 and `calculateLeaveCounts` for sandwich leave), whatever the person's shift is. A 5-day person is counted wrongly. Milan: fix it and tie it to Shift management.
Method (a payroll change deserves a measured before and after):
1. Before touching code: run the existing calculation on dev for the last three months for every organisation that has payroll data, and save totals per person (a golden master in `Docs/week-2026-12-28/evidence-s2/`).
2. Replace the Sunday count with W. Keep `$sat_late` (the Saturday late rule from `general_data`), the sandwich-leave logic and the holiday handling working with the new dates: look at each and say whether it still makes sense for a 5-day person (a Saturday that is a weekly off cannot be "late"). Search for other places that count Sundays on their own (`isSunday`, `dayOfWeek === 0`) in payroll, attendance, leave and their reports (`LeaveCountingPolicy`); fix the payroll ones, list the others.
3. After: people whose shift is Sunday-only must give identical totals to the golden master. People whose result changed must each be explainable ("5-day shift, Saturday now a weekly off: +4 paid days"). List them.
4. A locked payroll month (`PayrollMonthLock`) must never change its saved result; the fix applies to months that are not locked.
5. If the Monthly Payroll screen shows week-off or day counts, check that it shows the new numbers; fix the display only if it is wrong.
Done when: payroll weekly off comes from the shift through W, the golden-master comparison is saved and explained, locked months are untouched.

## E. Exit closes the doors: hire, exit and access stay connected (asked by Milan 29 Dec, about 5 h)

Milan's picture: a person is hired, works, resigns. The Directory, the organisation structure, the shift roster, attendance and the person's access all follow. After the last day they keep only what they still need, and some days later the portal login is dead. Nothing about the person is ever deleted (payroll, audit, interviews, tasks, history stay).
Today (found by grep, trace it yourself): the exit case has checklist boxes "Access Revocation" and "Email Deactivation" (`app/Services/Talent/OffboardingCaseFactory.php:34-35`) that a person ticks by hand; ticking changes nothing about the login. A manual deactivate exists in user management (`app/Http/Controllers/user/tbluserController.php` around line 1508: sets `status` 0 and soft-deletes, guarded by `RolePolicy`). No job and no token revocation for a leaver was found.
Two doors (the picture for Milan):
- Door 1, on the last working day: work access closes. Tasks, approvals waiting on them, team and interview-panel seats, admin and manager rights stop; they leave the pick-lists, the shift roster and new attendance days. They keep only "My payslips and documents" (payslips, experience letter, final settlement) for a grace window.
- Door 2, when the grace window ends (default 30 days, one number HR can change in Master Setup beside the notice policy): the login is dead: `tbluser.status` 0 (it is 1/0, never 'active'), every token and session revoked.
What to build:
1. How a request is accepted today (token identity, `status`, soft delete). Prove with one test that a person with `status` 0 who still holds an OLD token is refused (401). If they are not refused, that is the first fix.
2. One service for Door 1 and Door 2 for one person: idempotent, audited like the neighbouring Offboarding code, with a dry mode, all-or-nothing (ACID, contract section 7). On the exit case HR and admin get "Close access now" and "Switch off login", each asks once in plain words. It refuses yourself, the last administrator of the organisation, and another organisation's person (404). A "Restore access" button reverses both doors if the exit is withdrawn.
3. A daily job that applies the doors by the dates on the case (last working day, then plus the window). Register it like the other scheduled tasks (`routes/console.php`, a key in `config/platform_services.php`, your hunk only). It must work on today's 30-minute live clock; the buttons work without any clock. A withdrawn or cancelled exit does nothing.
4. Handover list on the exit case: what is still with this person (open tasks, approvals waiting on them, people who report to them, interviews they sit on). Each row has "Choose who takes over" using the existing reassign endpoints (no new task logic; `create-task-modal.tsx` belongs to S1). Door 1 may close while rows are left open; open approvals fall to the next approver.
5. Directory and organisation chart: a person who left shows as "Former employee" (hidden in the default list, one filter shows them), is absent from assignee and approver pick-lists, and the department headcount drops. Add ONE shared "is a current employee" rule and use it instead of five separate filters; list the places you changed. The same rule keeps a leaver out of the shift roster and attendance lists after the last working day, and a punch-in after that day is refused in plain words ("Your last working day was 31 Dec"); read how a punch is accepted and change only that one check.
6. Hire side, check only: does a new hire get a login with only the access their role needs? Write yes or no, with evidence.
7. Tests (small): after Door 1 the person fails the assignee pick-list, loses approval and admin rights, still reads their own payslip; after Door 2 the old token is 401; a withdrawn exit changes nothing; the last administrator cannot be closed; read-back test on the two buttons; one API run with an Employee login on dev.
8. Rights: prefer one code rule over bulk changes to rights rows (memory `g2g-rights-table-traps`, `g2g-menu-hide-wipes-rights`). The dates on the exit case need plain columns (live has no JSON type); follow contract section 7, dev only, and list the live "go" line.
Done when: on dev, an exit case with a last working day in the past closes Door 1 by the job and by the button, the person keeps only payslips and documents, after the window their old token is refused, and the Directory shows them as a former employee.

## D. Draft final dues at exit (week-plan row 6, about 4 h)

A read-only draft on the exit case for one organisation, from the existing notice policy and leave encashment. No tax, gratuity, PF, payment; nothing posted to payroll. Today it is only a checklist line (`OffboardingCaseFactory.php:47`, `OffboardingController.php:39`).
What to build:
1. Read the exit case, the notice policy (`ProbationNoticeArea`), the leave balance and settings, the salary structure, and the payroll way of counting a day (memory `g2g-payroll-day-count-semantics`). Never guess money: a line that cannot be worked out from data the organisation has entered says "Needs HR input: <what is missing>" and the total stays open.
2. "One day of pay": payroll and final dues must never disagree, so there is ONE rule and ONE setting that both read. Find how payroll divides pay today (by the days of the month, by working days). Let HR see and choose it in Master Setup beside the notice policy, in plain words: every calendar day of the month, a fixed 30, or the working days of the person's own shift (from W: a 5-day person and a 6-day person get different divisors). Choose the default so that payroll's behaviour for an existing organisation does not change, show that default to HR as the current choice, and write the decision in your progress file.
3. Lines: notice shortfall days (required notice minus days served; days served run by the calendar from the resignation date to the last working day) and the amount to recover only if the policy says to recover; leave encashment (encashable balance times a day of pay, per the leave settings). Attendance (days with no punch-in or punch-out, leave, loss of pay in the notice period) is shown beside the line as information, not silently subtracted unless the notice policy says so. Salary for the days worked in the last month comes from attendance and payroll and is NOT part of this milestone: the card says so in one line. Every line shows its working in one sentence ("12 days x 1,840 = 22,080"). The card says "Draft, to be checked by HR" and cannot be saved as final or sent anywhere.
4. Extend the existing exit case screen (g2gv0 offboarding area); the checklist line "Final Dues Calculation" opens the card. HR and admin only; scoped to the organisation.
5. `Docs/week-2026-12-28/final-dues-worked-examples.md`: two worked examples from real dev rows (names hidden), one 5-day shift and one 6-day shift, each tagged "unverified until HR checks". Milan forwards it to one HR person; do not wait for the answer.
Done when: an exit case shows the draft with its working and the "to be checked by HR" mark, missing inputs say what is missing, and nothing in your code writes to payroll.

## Finish line

PR links, `PROGRESS-S2.md`, the live "go" lines (exit-date columns from E, the day-of-pay setting if it needs a column), and a Gujarati summary with one picture each of: the payroll fix (before and after for one 5-day person), the exit case with two doors, the final-dues card.
