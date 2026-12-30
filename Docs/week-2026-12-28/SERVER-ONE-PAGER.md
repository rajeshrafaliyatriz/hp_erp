# Live server: the clock and the queue worker

For the person who looks after the server. From Milan's G2G team, 30 December 2026. Two parts: **A. the clock failed from 29 Dec 11:54 to 30 Dec 13:06 India time and is right again (keep it right: see the update below), B. nothing runs the queue (start a worker: Milan said go on 30 Dec at about 15:20 IST).** Every command is copy-paste. Please send the output of the commands marked "send back".

App folder (as the owner typed it on 29 Dec; confirm with `ls /var/www/html/hp_erp/artisan`): `/var/www/html/hp_erp`. PHP: `/usr/bin/php`. In the commands below, `<web user>` is the user PHP-FPM runs as (`ps -o user= -C php-fpm | sort -u`).

**Update, 30 December 2026, 15:15 India time: part A has already come right, and what is left is to keep it right.** The live database shows the clock working again since **13:07 India time today** (the first good start after the failures is 07:37 UTC; the newest failed one 07:36 UTC; the outage lasted about 25 hours, from 29 Dec 11:54 India time), and since then every minute is ok (60 of 60 in the last hour). The listing the server person sent back shows every `schedule-*.log` owned by `apache:apache`, mode 664, and nothing owned by root. We do not know what changed at about 13:05 today (a deploy, or somebody's `chown`).
What is left for A: (1) **please tell us what was changed at about 13:05 today.** (2) **After every deploy, run the two lines of step 2 at once** (`chown` and `chmod`, below): the clock broke 24 minutes after a new scheduled task, added by a deploy, first ran on the server (29 Dec 11:30 India time), which points at a deploy or a command run as root, but that is not proved. (3) Run the three checks below after the next deploy. Step 1 (look) is no longer needed. **Part B (the queue worker) is now approved: Milan said yes on 30 Dec at about 15:20 IST** (the numbers he said yes to are under B; they were read again at 15:26 IST and are the same: 8 old jobs in `documents`, nothing in `default` or `signals`, no failed jobs).

## A. The clock

**What we saw (read-only, from the live database).** The cron line fires every minute and each minute is recorded. But since **29 Dec 06:24 UTC (11:54 India time)** every scheduled task whose log file already existed fails in 10 to 190 ms with exit code 1 and the same old message: 1,394 failed rows in 24 hours against 46 good ones. Tasks that first ran after that moment (`social:agent-tick`, `ai:task-role-mapping`) work. The workflow clock's heartbeat is frozen at 29 Dec 06:23 UTC.
**What we think (not proved):** the shell cannot open `storage/logs/schedule-<hash>.log` for writing, so the command never starts. The usual cause is that someone ran a task or `artisan` as root at about that time and the files became root's. Step 1 proves it or not.

**Step 1: look (changes nothing). Send back the output.**
```
cd /var/www/html/hp_erp
ls -l storage/logs | grep schedule-
stat -c '%U:%G %a %n' storage storage/logs storage/framework
crontab -l -u <web user>; ls /etc/cron.d
getenforce
df -h /var/www/html
```
The cron line must be in the **web user's** crontab, exactly once:
`* * * * * cd /var/www/html/hp_erp && /usr/bin/php artisan schedule:run >> /dev/null 2>&1`

**Step 2: fix, after the owner has read `FIRST-START-TABLE.md` (what wakes up).** Read-only counts first; on live nothing that sends is waiting today.
```
chown -R <web user>:<web user> storage bootstrap/cache
chmod -R ug+rwX storage bootstrap/cache
```
If `getenforce` said `Enforcing` and `ls -Z storage/logs | head` shows a label unlike the rest of `storage`, also run `restorecon -R storage bootstrap/cache`. After every deploy, run the `chown` again, or run `artisan` as the web user (`sudo -u <web user> php artisan ...`): a root run is how files turn into root's.

**The three checks (about five minutes after step 2).**
1. `cd /var/www/html/hp_erp && /usr/bin/php artisan automations:tick --status` shows `clock: running` (`late` or `stopped` is not good), with "last tick" only a minute or two old, and the number of ticks grows by one every minute (run it twice, two minutes apart).
2. `find storage/logs -name 'schedule-*.log' -mmin -2 | wc -l` prints 3 or more (the per-minute tasks wrote to their files in the last two minutes).
3. `/usr/bin/php artisan scheduler:preflight --dns` prints no `FAIL`. (After the next deploy its STEP 8 also says in words whether the clock runs every minute and whether each task wrote to its log; send that output back too.)
Then, after an hour, the Schedules page of the app should show "The clock is running" with a row of blue marks (one for each minute of the last hour).

## B. The queue worker

**What we saw.** `QUEUE_CONNECTION=database`, and nothing on the server runs `queue:work`. Three queues exist: `default` (e-mail jobs such as scheduled reports and the newsletter), `documents` (OCR and AI sorting of uploaded documents, which costs AI quota) and `signals`. Today on live (30 Dec, read-only): **8 jobs wait, all in `documents`, all from 6 Oct, none tried**; `default` and `signals` are empty. **The 8 jobs are for documents that no longer exist** (the app has no row for any of them), and the job skips a missing document, so a worker would clear them without a single OCR or AI call. A newsletter sent from the app today would never leave, for lack of a worker.

**Step 0: count first (send back).**
```
cd /var/www/html/hp_erp
/usr/bin/php artisan queue:monitor default,documents,signals --max=100
ps -eo user,pid,etime,cmd | grep "queue:work" | grep -v grep
```
**Milan has said go (30 Dec, about 15:20 IST), so step 0 is now only for your own eyes.** Live at 15:26 IST (read from the database, nothing changed): `documents` 8 jobs from 6 Oct, none tried, none held; `default` 0; `signals` 0; `failed_jobs` 0. The 8 old jobs cost nothing (their documents are gone and the job returns at once). From then on the worker runs everything the app queues: OCR and AI sorting of every new upload (AI quota), and any e-mail job (a newsletter, a scheduled report; both are behind the app's own mail gate).

**Step 1: a systemd unit (the host looks like a RHEL family machine).** `/etc/systemd/system/hp-queue-worker.service`:
```
[Unit]
Description=hp_erp queue worker
After=network-online.target

[Service]
User=apache
Group=apache
WorkingDirectory=/var/www/html/hp_erp
ExecStart=/usr/bin/php artisan queue:work database --queue=default,documents,signals --sleep=3 --tries=1 --timeout=900 --max-time=3600
Restart=always
RestartSec=5

[Install]
WantedBy=multi-user.target
```
`systemctl daemon-reload && systemctl enable --now hp-queue-worker`. `--timeout=900` must stay below the queue's `retry_after` (960). `--tries=1` on purpose: the jobs that set their own number of tries keep it (documents 2, the signal jobs 1 to 4, IDMS 3), but the two e-mail jobs (newsletter, scheduled report) set none, and a second try of a half-sent e-mail would send it twice, so they are tried once and a failure shows in `queue:failed`. The worker leaves after an hour (`--max-time`) and systemd starts it again, so a leaked job never lives long. After **every deploy** run `/usr/bin/php artisan queue:restart` (the worker finishes its job and loads the new code).
Supervisor, if you prefer it: the same command in a `[program:hp-queue-worker]` block with `user=<web user>`, `autorestart=true`, `stopwaitsecs=960`.

**The three checks.**
1. `systemctl status hp-queue-worker` says `active (running)`, and `ps -eo user,pid,etime,cmd | grep "queue:work" | grep -v grep` shows one line, owned by the web user.
2. `/usr/bin/php artisan queue:monitor default,documents,signals --max=100` shows every queue `OK` and "Oldest pending job" not older than 5 minutes; the 8 old document jobs are gone (cleared without an OCR or AI call).
3. `journalctl -u hp-queue-worker -n 30` shows no repeated error, and `/usr/bin/php artisan queue:failed` lists nothing new.

## Send back to Milan
The output of A step 1, the output of B step 0, and, after the fix, the three checks of A. If anything is unlike what is written here, say so before you change anything.
