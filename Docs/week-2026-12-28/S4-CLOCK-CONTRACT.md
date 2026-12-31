# S4 clock contract: what the clock-health answer says (one page, written 30 Dec 2026, before any code)

Why this exists. The strip on the Workflows and Scheduler pages must tell the truth about the clock. Measured on 30 Dec 2026 (see `PROGRESS-S4.md` E2, E19 to E21): the old rule looks only at "seconds since the heartbeat" (running <= 120 s, late <= 300 s, else stopped), which is wrong for a slow clock (a 30-minute clock reads "stopped" for 25 minutes of every half hour) and says nothing when the clock STARTS every minute but every run fails (live, since 29 Dec 06:24 UTC: the ledger shows a row per minute, the heartbeat is frozen).
One definition, written in PHP (`app/Domain/Automation/Engine/ClockHealth.php`, a pure function), used by `GET /api/platform/automations/health`. The front end only draws it. Everything below is ADDITIVE: the old fields keep their meaning and their enum, so a front end that is not yet deployed still works.

## Inputs (two sources, because each alone can lie)
1. The heartbeat: one row per host in `g2g_automation_heartbeat`, written at the END of a tick that got far enough to write it (`Heartbeat::record`). Newest `last_tick_at` wins.
2. The ledger: rows of `g2g_platform_task_runs` where `task_key = 'automations:tick'` (the artisan command name), written by the framework listener when `schedule:run` starts and finishes the task: `started_at` (UTC), `status` ok | failed | skipped | NULL (open), `exit_code`. Read the newest 120 rows of the last 24 hours by the index (task_key, started_at). Guard the table with `SchedulerGuards::tableIsThere` (information_schema; never `Schema::hasTable`, it throws on MariaDB 10.1). No window functions (live is MariaDB 10.1): compute gaps in PHP.

## Output (the answer of `AutomationQuery::health`)
Unchanged: `status` (`running` | `late` | `stopped` | `never`), `message`, `last_tick_at`, `seconds_since`, `hosts[]`, `due_now`, `stuck_runs`, `now`, `zone`.
New, all present on every answer (null / empty when unknown):
- `cadence_seconds`: int or null. Median gap between the starts seen in the ledger (at most the newest 20 gaps, last 24 h), rounded to whole seconds; null with fewer than 3 starts.
- `rhythm`: `every_minute` (cadence <= 90 s) | `slow` (cadence > 90 s) | `unknown` (cadence null).
- `problem`: `null` | `failing`. `failing` = the ledger shows at least one start in the last 10 minutes AND the heartbeat is older than the allowed age below AND none of the ledger starts of the last 10 minutes has status `ok`. (The clock starts, nothing gets done.)
- `ticks`: the starts of the last 60 minutes, oldest first, at most 60: `[{ "at": "2026-12-30T05:35:04Z", "outcome": "ok" | "failed" | "skipped" | "open" }]`. This draws the one-hour picture.
- `ledger_last_start_at`: ISO UTC or null (newest ledger start, any outcome).

## The rule (seconds_since is measured on the server's own clock against the newest heartbeat)
- `cadence <= 90` or unknown: `running` <= 120 s, `late` <= 300 s, else `stopped` (today's numbers, kept).
- `cadence > 90` (a slow clock): `running` <= cadence + 120 s, `late` <= 2 x cadence + 120 s, else `stopped`. A 30-minute clock therefore reads `running` (and `rhythm = slow`) the whole time it keeps its rhythm.
- `never`: no heartbeat row and no ledger row at all.
- `problem = failing` forces `status = stopped` (nothing scheduled is being started) and the message below, even if the ledger is full of rows.
`status` never gains a new value; `failing` and `slow` are carried by `problem` and `rhythm`.

## The messages (plain words; the server writes them; each says who can fix it)
- running + every_minute: "The clock is running every minute."
- running + slow: "The clock is running, but only every {N} minutes. Workflows and reminders can start up to {N} minutes late. Ask the person who looks after the server to run it every minute."
- late: "The clock is running late. Workflows may start a few minutes after their time."
- stopped (no ledger starts): "The clock is not running. Scheduled workflows will not start until it is switched on again. Ask the person who looks after the server."
- stopped + failing: "The clock starts every minute, but none of its latest runs worked, so nothing scheduled is being done. Ask the person who looks after the server to run the clock by hand and read the first message it prints."
- stopped + failing, when the rhythm is SLOW (as built, 30 Dec): the same sentence with "every {N} minutes" in place of "every minute" (a failing 30-minute clock must not be said to start every minute). The wording "none of its latest runs worked" replaced "every run fails" after the cold review of 30 Dec: the rule judges only the last 10 minutes, so it must not claim more than that.
- never: "The clock has never run on this system, so no scheduled workflow has started yet. Ask the person who looks after the server."
(`{N}` = round(cadence_seconds / 60).) No word the contract bans appears in a message.

## Who sees what (unchanged rules, kept)
Host names and the text of an error are for administrators; everybody else gets "Server 1" and "It reported a problem." `ticks` and `rhythm` carry no names and are the same for everybody who may open the page. The organisation check is unchanged (the ledger rows are installation-wide: a scheduled command belongs to the installation, `sub_institute_id` NULL).

## Tests that must exist (they are also the proof)
A pure table test over REAL recorded series (not invented ones): (a) the live 16 Dec series, an exact 30-minute rhythm, healthy, -> `slow`, `running`, at every minute of a full hour; (b) a per-minute healthy series (live 29 Dec before 06:23); (c) the live 30 Dec series: a start every minute, all `failed`, heartbeat frozen -> `stopped` + `failing`; (d) a gap of 40 minutes in an every-minute series -> `stopped`; (e) no ledger and no heartbeat -> `never`; (f) a host with a heartbeat and no ledger table -> the old rule. Boundary mutations (120 s, 300 s, 90 s, the +120 s grace, the 10-minute window, the three-start minimum) must each be caught. A replay table (minutes per state under the old rule and the new rule for the 16 Dec and 30 Dec series) goes into `evidence-s4/`.

## As built: where this contract was silent, and what the code and its tests now say (written 30 Dec 2026 after H1's report and my review)
- `failing` judges the heartbeat against the RUNNING age (120 s, or one gap + 120 s for a slow clock), so `failing` can turn a `late` clock into `stopped`, and failed runs with a fresh heartbeat are not `failing`.
- Ledger starts but no heartbeat row at all: `stopped`, not `never` (`never` needs no heartbeat AND no start).
- A start that is `skipped` or not finished (`open`) counts as not ok for `failing`.
- A running clock whose rhythm is not known yet (fewer than 3 starts) keeps the old sentence "The clock is running." (the contract had no sentence for it).
- A 30-minute clock has at most one start in the 10-minute window, so `failing` is shown only part of the time for it. That is the contract's number and it is kept.
- A rhythm further apart than an hour is not claimed (`slow_cadence_max_seconds` 3600, found by the cold review of 30 Dec): three manual runs in a day would otherwise give a ten-hour "rhythm" and a clock that then died would read "running" for hours. With such starts the rhythm is `unknown` and the old rule (120 s and 300 s) judges the heartbeat. Exactly an hour is still a rhythm.
- The preflight's step 8 (read-only) reads the same rule (`Heartbeat::status`) and adds two things the screen does not: whether each task that started in the last 15 minutes wrote to its output file (`storage/logs/schedule-<hash>.log`; a start more than 5 minutes after the file last changed means the shell could not open it), and what waits in each queue. The file name does not depend on the php program (Laravel 12.58 swaps its path for the word `php` before hashing: probed), only on the copy of the application and the machine, so step 8 must be run from the same copy, on the machine that runs the cron line.
- Proof: `ClockHealthTest` (real recorded series, every threshold mutated), `ClockHealthEndpointTest`, `SchedulerPreflightTest`, and `evidence-s4/clock-replay-2026-12-30.txt` (the old rule against the new on the live series of 16, 29 and 30 Dec).
