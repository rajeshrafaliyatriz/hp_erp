# Track AC - S1 scheduler and e-mail safety (READ-ONLY audit)

## STATUS: DONE (7 Dec 2026). Audit written; nothing in source or in any database was changed. No agent, server, token, HTTP call, test suite or write command was run.
Main result: `SCHEDULER-EMAIL-AUDIT.md` in this folder (about 150 lines, limit 300). Kind of check: SELECT on dev (`mysql`, MariaDB 10.11.9) and on live (`live`, 10.1.48) through `q.php`, reading source, reading `vendor/laravel`, `php artisan schedule:list` and `php artisan list` (read-only). Nothing tested by running code.

## FILES
- CREATED: `AC-scheduler/SCHEDULER-EMAIL-AUDIT.md`, `AC-scheduler/HANDOFF.md`. Nothing else (scratch SQL lives in the session scratchpad only).
- Another actor added `--status-only` to `ScanCertificationExpiry.php` (+ test, uncommitted) while I worked; I read it, did not touch it, and reviewed it in section 5b.

## TESTS
None run, none written (read-only track). The audit lists 8 tests for the e-mail valve (section 4) and one for the ledger writer (section 2); `--status-only` already has one test in the working tree.

## HEADLINE FINDINGS (all in the audit with their tags)
1. Live: the scheduler has never run (ledger = 2 hand-made rows from 28 Sep). Dev: someone runs `schedule:run` by hand at irregular minutes (112 -> 123 ledger rows during my audit).
2. Orgs 6 and 15 are open for e-mail on both hosts. Pending dispatcher events: dev org 6 = 114 (only 4 reach a person, 1 person), org 15 = 0; live org 6 = 6 (all in-app-only types, 0 e-mails), org 15 = 0. Other orgs open for e-mail: none.
3. The real e-mail risk is second order: `gtm:tick` records weekly opportunity events (24 dev / 23 live, one owner, org 6; active e-mail template) which `events:react` would mail one by one, then every week. Dev is exposed today (real SMTP in dev `.env`, org 6 open) the first time a hand-run of `schedule:run` lands on a minute ending in 0.
4. Defects before switching on: `sync:data` names a command that does not exist; `g2g:graph-drain` fails every minute on live (table missing); `documents:purge-trash --execute` runs on BOTH databases from either host (live: 48 rows waiting); 24-hour overlap locks already stuck on dev; two ledger writers and background jobs never closed; the overdue-plan scan has no schedule line; leave:escalate would permanently escalate 37 steps of org 3.
5. The three new PL5 notice types are in-app only on both hosts (no e-mail template). The 104 lapsed credentials are identical on both hosts (orgs 1/3/7).

## CHECK FOR THE LEAD (the one real check, read-only, about 3 minutes, run one command at a time)
1. `php artisan list --raw | grep -c "^sync:data"` expect 0; `php artisan schedule:list` expect 22 lines including `sync:data` (proves D1).
2. `php Docs/capability-intelligence/_evidence/2026-12-04/q.php live php://stdin` with the Appendix queries: documents trash = 48, leave steps = org 3 / 37, lapsed credentials = 18 / 2 / 84, ledger = 2 rows. On dev: cache_locks holds 4 `schedule-...` rows expiring 8 Dec; ledger rows keep growing.
3. Spot-check the e-mail claim: the lead-reply query in the Appendix on dev returns org 6 = 99 events, 96 source rows gone, 3 e-mails, 1 person.

## OWNER NOTE (plain English)
Nothing runs on a clock on the live server today, so none of the reminders you approved are happening. Before the clock is switched on, three things must be made safe: e-mail (it needs an "off" setting for the clock, a cut-off for old events and a preview), the daily jobs (one points at a command that does not exist, one would fail every minute on live, one deletes on both databases) and the old backlog (37 waiting leave requests, 48 old trashed documents). Real-life example: the clock would see 16 open sales opportunities of Scholar Clone that have gone quiet and e-mail the one owner 24 separate messages within the hour, then 24 more every week. The audit designs the settings that prevent this and lists the exact order for the first run. Where to see it: the audit file in this folder. Next: you answer six short questions (section 7), then the build track implements section 4 and 5.

## DOC ROWS
- PROGRESS: S1 scheduler and e-mail audit DONE 7 Dec (read-only): live scheduler never ran; first-run e-mail exposure measured (dev 28, live up to 24, org 15 zero); valve designed (mode off by default, age cutoff, dry-run); 5 scheduler defects listed. Build not started.
- 07-TEST-LOG: Track AC - no tests run (read-only). SELECTs on dev and live listed in the audit appendix; `schedule:list` and `list` read-only.

## REQUESTS (files I do not own; exact text is in the audit)
`routes/console.php` (5a: plan-scan line, `events:react --email=off --max-age-days=7`, explicit lock expiries, delete `sync:data`, purge `--database=`, graph-drain guard); `config/platform_services.php` (5c); `ReactEvents.php`, `NotificationDispatcher.php`, `NotificationSender.php`, `MailGate.php`, new `config/notify.php`, `.env.example` (section 4); `RecordScheduledTaskRun.php` + `TaskRunLedger.php` (one ledger writer); the ledger listener test.

## OPEN QUESTIONS (the owner's; recommendation in the audit section 7)
Skip dispatcher events older than 7 days? Skip GTM workflow events older than 30 days? Escalate org 3's 37 leave requests at once? Delete `sync:data`? Daily jobs at 07:00 UTC or India time? Weekly opportunity e-mails for orgs 6 and 15: wanted, or in-app until a digest exists?
