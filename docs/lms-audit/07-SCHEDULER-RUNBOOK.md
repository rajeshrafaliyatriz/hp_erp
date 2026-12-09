# Why the LMS events are not reacted to (D9), and what to check on the server

Date 2026-12-09. Owner said: "I have switched the cron on; check it yourself". I checked everything I can reach from the repository and the two databases (read-only). I cannot see the servers, so the last step is a short list for whoever has the shell.

## What the data says (all read-only)

1. **The scheduler's own ledger on the live database (db3, 128.199.17.97) holds 2 rows in total**, both from 2026-09-28, both from a laptop (`LAPTOP-M6T4LHH9`): `leave.escalate` and `readiness.recompute`. Not one row from a server, ever. (Table `g2g_platform_task_runs`, one row per scheduled run, written by the listener `RecordScheduledTaskRun`.)
2. **The dev database's ledger (234 rows) comes only from two Windows laptops** (`IdeaPad-315`, `LAPTOP-M6T4LHH9`). On 7-8 Dec `events:project` and `events:react` there were mostly "Skipped: the previous run had not finished" (the overlap lock of a background run that did not clear).
3. **Event reactions on live stopped at 2026-10-19 10:51** and on dev at 2026-10-24: 1,034 events (live) and 391 (dev) recorded since 25 Oct have no delivery row, including types with known consumers (`employee.hired`, `employee.role_assigned`, `department.changed`, `competency_kasba_rating.changed`).
4. `events:react` is **not** on the default hold list (`SCHEDULER_HOLD` holds only `leave.escalate` and `documents.purge_trash`), so nothing in the code is switching it off.

Reading: whatever was switched on is not writing a ledger row into db3. Either the cron that runs `php artisan schedule:run` belongs to a different application folder or database than the one the live site uses, or the command fails before it can write. This is the cause of LMS-031 (and of LMS-004, 036: no course.completed reaction, no overdue sweep, no achievements, no auto-assignment, no notices).

## What to check (on the server whose `.env` has `DB_HOST=128.199.17.97`, or the one that serves the live site)

```
cd <the live hp_erp folder>
php artisan about | head -20                    # shows DB host in use: must be the live database
php artisan schedule:list                       # events:project every 5 min and events:react every 10 min must be listed
php artisan scheduler:preflight                 # the repo's own pre-check; read it before the first start
php artisan schedule:run -v                     # run the clock once by hand; watch the output
crontab -l                                      # the line must be:  * * * * * cd <that folder> && php artisan schedule:run >> /dev/null 2>&1
```

Then read the ledger (this is what proves it): `SELECT task_key, started_at, status, host FROM g2g_platform_task_runs ORDER BY started_at DESC LIMIT 20;` on the live database. **A healthy server adds a row per due task every minute with the server's own host name.**

Things that commonly make a correct-looking cron do nothing: the cron runs under a user without write access to `storage/` and `bootstrap/cache/`; a different PHP binary than the web one; the cron points at an old copy of the folder or a different `.env`; `onOneServer()` needs a shared cache (`CACHE_DRIVER=database` or `redis`), not `file` on more than one machine; a stale overlap lock from a killed run (clear with `php artisan cache:clear` once, or delete the mutex files under `storage/framework/`).

## What happens the first time the clock starts (it is safe by design)
- `--email=off` on `events:react`: in-app notices only, no e-mail from a backlog.
- `--max-age-days=7`: events older than a week are recorded as skipped, not announced as new, so the October-to-December backlog is not replayed into people's inboxes or into auto-assignments.
- `leave.escalate` and `documents.purge_trash` stay held until the owner releases them.
- Consequence to know: reactions the system missed (certificates by event, achievements, auto-assignment, gap requests from Oct 19 onward) will NOT be replayed automatically. That is why the data repair (D4, tenant 6) and a replay plan for other tenants are separate decisions.

## What I will add (Wave 2, S6)
A "Last event reaction" and "Scheduler last run" line in the LMS Governance System Health card, so the owner can see on one screen that the clock is alive: red if no ledger row for 15 minutes or if events older than 15 minutes have no delivery.

## What the server showed on 9 Dec 2026 evening (pasted by the owner; I cannot reach the server)
- The live app folder is `/var/www/html/hp_erp` on `root@lms` = 128.199.17.97, the same machine as db3 (and `hp.triz.co.in`). `/path/to/hp_erp` in the steps above was a placeholder.
- `php artisan schedule:list` works and lists `events:project` (every 5 min) and `events:react --email=off --max-age-days=7` (every 10 min) among 24 tasks.
- A hand-run `php artisan schedule:run -v` at 11:32 UTC wrote the first two ledger rows ever from a server (`signals:connectors:sync-scheduled` ok, `g2g:graph-drain` skipped), host `lms.triz.co.in`. So that app folder is connected to db3; no `.env` read was needed to prove it.
- root's crontab (16 lines) had backup scripts and wget/php jobs for other apps and **no `schedule:run` line for hp_erp**. Cron is the missing piece, not `.env`.
- `php artisan about` printed `Environment local` and `Debug Mode ENABLED` on the live site. `APP_DEBUG=false` is the real fix; in source `APP_ENV=production` only adds connector deployment warnings and disables the `SignalsDemoFixture` command (`routes/app` read in source, not tried).
- Before the line is added: run `php artisan scheduler:preflight` (read-only), check `SCHEDULER_HOLD` in `.env` (default holds `leave.escalate` and `documents.purge_trash`; an empty value releases both, and the purge deletes for good), and add the cron to the user that owns `storage/` rather than root.
