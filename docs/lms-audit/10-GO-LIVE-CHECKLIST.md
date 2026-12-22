# Go-live checklist (what must happen, in what order, and what needs your word)

Status 9 Dec 2026 (night): everything in sections 1 and 2 is DONE on dev and on db3 except what is named in step 6 and section 3. The seven migrations (steps 1 and 2), the sidebar restructure (step 3), the cleanup of stray Employee admin rights (step 4) and the Team Learning grant for tenant 6 (step 5) were run on db3 on the owner's word, each after a dry run, with a before-image and a tested rollback (`08-DB-CHANGELOG-LMS.md` rows 3 to 7, evidence `_evidence/migrations/` and `_evidence/db3-final/`). The code is merged (hp_erp #636, g2gv0 #439). **Back end: confirmed live on `hp.triz.co.in` (read from outside on 9 Dec 2026: `/api/lms/team/summary`, `/api/lms/team/people`, `/api/lms/sessions/teaching`, `/api/lms/courses/1/versions` and `/api/lms/learning/course-versions` answer 401 "sign in", not 404, and a made-up path answers 404). Front end: not checked by me.** Still open: section 3 (a server running `schedule:run` for db3, which only the owner can do) and any other organisation for steps 5 and 6.

## 0. What I did NOT do and will not do without you
- merge or deploy (the code is committed, pushed and in PRs #636 and #439, and that is as far as it went);
- run any data command on `live` (db3) other than the tenant-6 repair; the seven migrations are the only schema change made there;
- touch the servers (cron, `.env`, PHP, supervisor).

## 1. Code (back end `hp_erp` branch Milan-2; front end `g2gv0` branch milan1; back end first)
Changed files are listed per track in `build/*-report.md`. Routes added to `routes/api.php`: course store/update rights, five `/lms/team/*`, `GET /lms/sessions/teaching`, and four S2 routes (`POST /lms/courses/{id}/publish`, `GET /lms/courses/{id}/versions`, `GET /lms/learning/course-versions`, `POST /lms/learning/courses/{courseId}/refresher`). The back end is written to deploy before the front end: every new response field is additive, new tables and columns are checked before use (`Schema` / `ColumnExists`), and the old front end keeps working against it except for three deliberate changes. (1) **The Assignments status buttons now need a reason** (the new front end sends it). (2) **A course with no lesson cannot go live**: `POST /lms/courses/{id}/publish` refuses it, and so do the three older writers, answering 422 with "A course needs at least one lesson before it is published": `PUT /lms/courses/{id}` and the catalogue's bulk Activate only on a move from draft to live (a course already live is never asked again; bulk leaves the empty ones as drafts and names them in `data.blocked`), and `POST /lms/courses` with status 1 (a new course has no lesson; the new front end creates drafts). Product Learning cards are exempt on every path. (3) **A bulk Activate that selects only empty courses answers 422** instead of 200.
1. Review the diff (`git diff --stat` in both repos) and tell me to commit by explicit paths, or commit it yourself. A second session also works in `hp_erp`: never `git add -A`.
2. Deploy the back end, then the front end (Vercel).

## 2. Database, in this order, each with your word per host (dev first; dev is done for 2 to 5)
| Step | Command | Dry run (always first) | What it writes | Live numbers measured today (read-only) |
|---|---|---|---|---|
| 1 **DONE** | `php artisan migrate --path=database/migrations/2027_01_10_095000_add_sessions_count_to_lms_course_settings.php` (one file at a time, never unscoped) then `095100_add_completed_at_to_lms_course_enroll`, `095200_create_lms_course_completion_history_table` | read the file; `SHOW COLUMNS` before and after | 2 columns, 1 table, additive and guarded; back end works with or without them | needed before the S1 behaviour is complete on live |
| 2 **DONE** | S2 migrations, one file at a time: `2027_01_10_100000_add_content_version_to_sub_std_map`, `100100_create_lms_course_versions_table`, `100200_add_completed_version_to_lms_course_enroll`, `100300_add_course_version_to_lms_certificates` (after step 1; DDL printed in `build/S2-report.md`) | `SHOW COLUMNS` / `SHOW CREATE TABLE` before and after | 1 column on `sub_std_map` (default 1), 1 new table, 1 column on `lms_course_enroll`, 1 on `lms_certificates`; all guarded, repeatable, `down()` removes only what `up()` added. Not tried on MariaDB 10.1 (no JSON used, so it should be fine) | live courses need no data step: a live course gets version 1 the first time an author opens its history |
| 3 **DONE** | `php artisan lms:restructure-sidebar --connection=live` | the same command without `--apply` | 12 menu rows renamed / moved, 2 created, **no rights changed** | 102 profiles examined, 34 see the LMS, every one keeps every leaf, 0 drift |
| 4 **DONE** | `php artisan lms:cleanup-employee-admin-rights --tenant=2,3,4,5,7,8 --connection=live --apply` | `--all` | Employee profiles lose VIEW on Administration, Course Builder, Governance | 24 rights rows on 8 profiles (tenants 2 3 4 5 7 8 9 10) |
| 5 **DONE** | `php artisan lms:grant-team-learning --tenant=6 --connection=live --apply` (other tenants only when you name them) | `--tenant=6` | view-only rights so managers see Learn and Team Progress, HR sees Team Progress | tenant 6: 33 new view-only rows on 6 profiles |
| 6 | `php artisan lms:repair-tenant-data --tenant=<id> --connection=live --apply` for any other tenant you name | dry run per tenant | marks progress on deleted lessons, re-derives assignment status, collapses duplicate enrolments, backfills history | tenant 6 already done |
Every command saves a before-image and has `--rollback=<image> --apply`. Order of rollback: grant first, then restructure.

## 3. Server (not mine to touch; this is what the data says is missing)
`07-SCHEDULER-RUNBOOK.md`: the live database's scheduler ledger has 2 rows in its life, so no server runs `schedule:run` for it. Until it does, nothing reacts to events (certificates by event, achievements, auto-assignment, notices). After it runs, the new **System Health** card in Administration & Governance shows "Scheduled jobs" and "Event reactions" turning green. The first start is safe by design (`--email=off`, `--max-age-days=7`, held tasks).

## 4. After go-live, check (I will run these when you say so)
1. `php artisan lms:restructure-sidebar --connection=live` says "Nothing to do".
2. As an Employee of tenant 7: no Administration / Course Builder entry; `POST /api/lms/courses` answers 403.
3. As a manager of tenant 6: Learn and Team Learning appear; Team Progress shows the team.
4. System Health card: the two new lines are not red.
5. The register (`01-FINDINGS-REGISTER.md`) shows which ids are `fixed in code`; re-verify each against live after deploy.
