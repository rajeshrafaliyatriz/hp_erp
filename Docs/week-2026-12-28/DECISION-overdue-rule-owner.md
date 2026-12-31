# Decision page: when is a task "overdue"? (S1, item C, 30 Dec 2026)

**For: Milan (owner). My recommendation: approve the rule as built. Nothing below blocks anything; the four questions at the end are yes / no.**

## The table first

The same 1,643 live tasks of organisation 6, on one day (30 Dec 2026), asked of every screen that says "overdue". Before the rule they disagreed; after it, every screen that counts the whole company gives the same number.

| Screen | Before | After | Why it moved |
|---|---:|---:|---|
| Task reports, workload, filters, milestones, workstreams, Gantt, Intelligence insight, AI answers | 671 | **667** | 4 tasks that are ON HOLD are no longer called late |
| "Overdue Nd" chip on a task | 671 | **667** | same 4: the chip now says "On hold" |
| Calendar border | 667 | **667** | it already knew ON HOLD; nothing moves |
| Task Dashboard "Blocked / Overdue" card | 671 | **671** | the card means "blocked OR late": now 4 blocked + 667 late, same total |
| HR dashboard tile, Group overview (this academic year only) | 666 | **662** | same 4 |
| My dashboard "overdue" card (this academic year only) | 555 | **551** | same 4 (111 tasks with no status are shown apart, as before) |
| Nightly readiness check "task hygiene" | 560 | **667** | it never counted a task whose status is blank (111 tasks); now it does, minus the 4 on hold |

The full list (17 back-end places, 3 front-end places, what was not switched and why) is in `_evidence/S1/overdue-places.md`.

## The picture

A task is late when its due date is **before today**, it is **not finished** and it is **not paused**. A task due today is not late today. That is all.

## The rule, in seven lines

1. **Due date**: the day on the task. It lasts to the **end of that day in the company's own time zone** (an Indian company: midnight India time, not 05:30).
2. **Finished** (never late): COMPLETED, COMPLETE, DONE, CLOSED, in any capitals. Only COMPLETED is stored today; the others are what other screens already meant.
3. **Paused** (not late while paused): ON HOLD, ON-HOLD.
4. **Everything else is open**, including a blank status (the rest of the product already reads a blank as PENDING). A word the rule does not know never makes a task late.
5. **No due date**: never late. An "Ongoing" responsibility has no due date, so it is never late.
6. **Days late** = whole days from the due date to today (due yesterday = 1 day).
7. The **academic year** is a filter a screen may choose, not part of the answer. `time_end` (a calendar slot) and the SLA hours are not used: the SLA only fills in a due date when a task is created.

One definition, written once: `App\Services\TaskManagement\TaskOverdue` (PHP, and the same rule as an SQL condition for counting many tasks), with a front-end copy `lib/task/overdue.ts`. Both are tested against one table of 29 boundary cases (`tests/Fixtures/overdue_cases.json`, a byte-identical copy in the front end), so they cannot drift.

## How I know the number is right

- The PHP form and the SQL form gave the same 667 ids on organisation 6 (`overdue-rule-run-org6.txt`).
- A helper that was given only the seven lines above, **not my code**, wrote its own query and got the identical list of 667 ids (same checksum, `overdue-oracle-agreement.txt`).
- Every pinned test of the screens that changed passes (359 back-end tests in the run, plus 103 Security tests). The expectations I edited, in two test files, are all about ON HOLD (the progress file lists them).

## What a person will notice

1. A task that is ON HOLD stops showing as late on the task list, cards, reports and insights (4 tasks in organisation 6). It still shows as "blocked".
2. The chip on such a task reads **On hold** instead of "Overdue 5d".
3. The nightly readiness check now sees the 111 old imported tasks with no status as late tasks (it used to skip them), so its "task hygiene" number goes **up**, from 560 to 667. This is the one number that gets worse on a dashboard.
4. A task that has only a planned start date and no due date is no longer red on the calendar (a start is not a deadline).

## Things to know

- **The backlog is old and dead.** In organisation 6, not one task became late in the last 30 days; the oldest has been late for 343 days. Any future "tell the manager when a task turns late" automation must use `TaskOverdue::isNewlyOverdue` (late for 1 to 7 days) or its first run will announce 667 old tasks. Nothing is sent by this change: no trigger fires on a late task today (`task.overdue` is still on the deferred list). S4 chose `development_plan.overdue` for the first workflow, so I built no sweep.
- **Still the server's day:** the Gantt feed's own "today". The organisation's day would cost the feed one more query and its query budget is pinned by tests. Effect: between 00:00 and 05:30 India time a task due yesterday turns red on the Gantt 5.5 hours after it does elsewhere. Say the word and I will trade one query for it.
- **Not touched, different questions:** extension requests ("late on the day they asked"), onboarding checklists, leave, tickets, invoices, learning, interviews, development plans.

## The four questions (yes / no; my answer is yes to all four)

1. **Is a paused (ON HOLD) task "not late"?** A "no" means a task someone paused on purpose keeps showing red, as it does on most screens today.
2. **Does a due date last to the end of that day in the company's own zone?** A "no" keeps the server's day: Indian companies see tasks turn late at 05:30 instead of midnight.
3. **Is a blank status "open"?** A "no" means 111 imported tasks in organisation 6 are neither late nor open, and the dashboards go on disagreeing about them.
4. **Are DONE, COMPLETE and CLOSED finished, like COMPLETED?** A "no" changes nothing today (nobody stores those words); it only protects against a future import.
