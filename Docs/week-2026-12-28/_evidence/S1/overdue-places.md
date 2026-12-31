# Overdue tasks: every place that decided "late", before and after (S1, item C, 30 Dec 2026)

Organisation 6 on the development database, read-only, "today" = 2026-12-30. 1,643 live tasks. Counts are for the whole organisation so the places can be compared; each real screen applies its own scope (a person, a team, an academic year), which the switch did not change.
Evidence tags: **verified** = run; **read in source** = read in code.

## Back end (17 rows in 11 files; the first scan said 16, by a different way of counting)

| # | Place (file, what it shows) | How it decided before | Before | After | Tag |
|---|---|---|---:|---:|---|
| 1 | `WorkforceMetricsService::overdueTasks`: HR dashboard tile and Group overview | due before the server's day and status not COMPLETED, this academic year only | 666 | 662 | verified |
| 2 | `MeDashboardService`: My dashboard "overdue" card | due before the server's day and status in PENDING, IN-PROGRESS, IN PROGRESS, ON HOLD, this year | 555 | 551 | verified |
| 3 | `MeDashboardService`: "past due, no status" | the same, status blank | 111 | 111 | verified |
| 4 | `MeDashboardService`: signals (`overdue` flag per task) | the same as 2 | (as 2) | (as 2) | read in source |
| 5 | `ReportController`: productivity per person | due before the server's day, not COMPLETED | 671 | 667 | verified |
| 6 | `ReportController`: delays list and "days overdue" | the same; days from Carbon on the server's day | 671 | 667 | verified |
| 7 | `WorkspaceController`: workload per person | the same | 671 | 667 | verified |
| 8 | `WorkspaceController`: "Blocked / Overdue" card | ON HOLD, or (due before the server's day and not COMPLETED) | 671 | 671 (4 blocked + 667 late) | verified |
| 9 | `WorkspaceController`: quick filter "Overdue" | due before the server's day, not COMPLETED | 671 | 667 | verified |
| 10 | `WorkspaceController`: quick filter "Needs attention" | ON HOLD, or the same | 671 | 671 (4 + 667) | verified |
| 11 | `DependencyController`: milestone counts | due before the server's day, not COMPLETED | 671 | 667 | verified |
| 12 | `WorkstreamRollup::tasks` (and `WorkstreamHealth`, which reads its count) | due before the server's day, not COMPLETED | 671 | 667 | verified |
| 13 | `GanttFeedService::isOverdue` | due before the feed's day, not COMPLETED | 671 | 667 | verified |
| 14 | `TaskWorkflowDetector` (Intelligence: count, list, severity) | due before the server's day, status not COMPLETED, upper-case | 671 | 667 | verified |
| 15 | `ReadinessGateRecomputer`: nightly "task hygiene" | due before the server's day and status NOT IN (COMPLETED, COMPLETE, DONE, CLOSED); a NULL status was **never counted** | 560 | 667 | verified |
| 16 | `TaskSources::overdueSql` (AI examples, 4 call sites) | due before the server's day, not COMPLETED | 671 | 667 | verified |
| 17 | `DashboardSources` (AI dashboard "overdue_tasks") | the same | 671 | 667 | verified |

After = the one rule (`App\Services\TaskManagement\TaskOverdue`): due day before the organisation's own day, status not finished (COMPLETED, COMPLETE, DONE, CLOSED), not paused (ON HOLD, ON-HOLD), a blank status counts as open. The academic year stays a scope each screen chooses (rows 1 to 3 keep it; that is why 662 and 551 are smaller than 667).

**Not switched, and why**

| Place | Why it stays |
|---|---|
| `GanttFeedService` day (`$today`) | The feed's own "today" is still the server's day, because the organisation's day costs the feed one more query (`TenantSettings::get`) and the feed's query budget is pinned by `GanttQueryBudgetTest` / `GanttFeedBudgetTest` (8 to 13 queries). The verdict itself is the rule's. The only difference: between 00:00 and 05:30 India time a task due yesterday turns red on the Gantt 5.5 hours after it does elsewhere. |
| `DeadlineExtensionService` "overdue at request" | A different question: a snapshot on the request's own date ("already past its date on the day they asked"), stored in the row, not "is it late now". |
| Onboarding checklist tasks (4 places in the Talent module) | Another table (`onboarding_*`), another kind of task. |
| Leave, ticket, invoice, learning assignment, interview and development-plan "overdue" | Other questions (`PlanOverdue` is its own rule for plans). |
| SLA (`TaskSla`) and `time_end` | The SLA only fills a due date when a task is made; `time_end` is a calendar slot. Neither says "late". |

## Front end (g2gv0)

| # | Place | Before | After | Tag |
|---|---|---|---|---|
| F1 | Calendar border (`calendar-event-mapping.ts`) | not COMPLETED, not ON HOLD, the **later of the due date and the planned start** before the browser's day (a task with only a start date went red) | the rule on the due date only | verified (`overdue-screens.test.ts`) |
| F2 | "Overdue 3d" chip (`date-utils.ts` `dueBadge`, used by the list row, the detail panel, the properties list) | not COMPLETED; ON HOLD was **not** exempt | a paused task says "On hold", never "Overdue" | verified |
| F3 | Gantt after a drag (`lib/gantt/layout.ts` `isOverdueOn`) | COMPLETED / ON HOLD only | the rule's finished and paused words; the dragged window keeps its own rule that an inverted window ends on its later day | verified |
| F4 | Task dashboard cards, reports, workload bar, My dashboard | read the server's counts | unchanged: they follow the back end | read in source |

The front end's "today" is the browser's day (`localToday()`); the back end's is the organisation's. They agree for everyone sitting in the organisation's time zone.

## What the table says

- Before the rule, the same 1,643 tasks gave **555, 560, 666, 671** (and 667 on the calendar). After it, every screen that counts the whole organisation gives **667**.
- Three words made the differences: ON HOLD (4 tasks in organisation 6: counted late by every server place and by the chip, quiet only on the calendar border and in the Gantt drag), a blank status (111 tasks: ignored by the nightly gate, shown apart by My dashboard, counted late by the rest), and the day (the server's UTC day everywhere; an Indian organisation flips 5.5 hours late).
- The rule's 667 was reproduced by a helper that was given only the plain words, not my code: the two id lists are identical (sha256 `a4cc8e71...`, see `overdue-oracle-agreement.txt`).

## Files here

`overdue-before-org6.txt`, `overdue-after-org6.txt`, `overdue-rule-run-org6.txt` (the PHP form, the SQL form and the id list; the two forms agree), `overdue-oracle-agreement.txt`, and the read-only scripts in `tools/` (run through `w4db.py dev -- php <script> 6 2026-12-30`; they only read).
