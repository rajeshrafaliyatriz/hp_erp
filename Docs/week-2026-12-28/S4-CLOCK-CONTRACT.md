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
- stopped + failing: "The clock starts every minute, but every run fails, so nothing scheduled is being done. Ask the person who looks after the server to run the clock by hand and read the first message it prints."
- never: "The clock has never run on this system, so no scheduled workflow has started yet. Ask the person who looks after the server."
(`{N}` = round(cadence_seconds / 60).) No word the contract bans appears in a message.

## Who sees what (unchanged rules, kept)
Host names and the text of an error are for administrators; everybody else gets "Server 1" and "It reported a problem." `ticks` and `rhythm` carry no names and are the same for everybody who may open the page. The organisation check is unchanged (the ledger rows are installation-wide: a scheduled command belongs to the installation, `sub_institute_id` NULL).

## Tests that must exist (they are also the proof)
A pure table test over REAL recorded series (not invented ones): (a) the live 16 Dec series, an exact 30-minute rhythm, healthy, -> `slow`, `running`, at every minute of a full hour; (b) a per-minute healthy series (live 29 Dec before 06:23); (c) the live 30 Dec series: a start every minute, all `failed`, heartbeat frozen -> `stopped` + `failing`; (d) a gap of 40 minutes in an every-minute series -> `stopped`; (e) no ledger and no heartbeat -> `never`; (f) a host with a heartbeat and no ledger table -> the old rule. Boundary mutations (120 s, 300 s, 90 s, the +120 s grace, the 10-minute window, the three-start minimum) must each be caught. A replay table (minutes per state under the old rule and the new rule for the 16 Dec and 30 Dec series) goes into `evidence-s4/`.
