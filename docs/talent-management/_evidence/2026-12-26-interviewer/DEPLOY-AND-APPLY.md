# The interviewer programme: how to put it live, in order (26 Dec 2026, after wave 3 and the real-browser run)

Nothing of this is applied on live or pushed yet. Everything below waits for the owner's word, one step at a time. The order protects live: the code tolerates a missing table or column on every path (a host that has not run a migration behaves exactly as before), so the code and the migrations can arrive in either order EXCEPT the menu row, which must come last.

## 0. What is already on live
- Applied 26 Dec 2026 with the owner's "haa": the two round-2 tables `talent_team_roles` (+ `talent_team_members.role_id`) and `talent_candidate_competency_scores` (+ `fit_percent`, `strategy` on `talent_candidate_assessments`). Batches 598 and 599. Evidence: `live/`.
- Nothing of the interviewer programme: none of the six migrations below, no code (the programme's commits are local; see `../../HANDOVER-INTERVIEWER-PORTAL-2026-12-26.md` section 3).
- **Rehearsed on a real MariaDB (the local copy of the dev data), 26 Dec 2026**: all six, each run twice, no error, no duplicate, no row lost, exactly the planned columns and keys (`smoke/SMOKE-RESULTS.md` section 2, `smoke/clone/`). That is NOT the `zz_probe_` rehearsal on live's own server (10.1.48) that section 2 asks for: that one still comes first, with the owner's word.

## 1. The code (the owner merges; I never merge)
1. Front end first (Vercel): everything new is hidden unless the server says it is ready (`rounds_ready`, `tracks_scorecards`, a report that answers), so an older server draws today's screens.
2. Back end second. On the server: `git fetch origin && git merge --ff-only origin/main && php artisan optimize:clear`, then reload PHP. NEVER `git pull`, NEVER a plain `php artisan migrate`.
3. The scheduler: the notices slice adds `talent:interview-sweep` every 15 minutes (a lock of 30 minutes, the house rule of the `routes/console.php` header) to `routes/console.php`; the server's cron that runs `php artisan schedule:run` must already be on (it runs the other tasks). The in-app notices themselves are written by `events:react` (every 10 minutes), so one arrives within about ten minutes. **Dry-run the sweep first, by hand:** `php artisan talent:interview-sweep --dry-run --tenant=<organisation id>` (numbers only: it writes nothing, sends nothing, clears nothing).

## 2. The schema migrations on live (each: read-only before image, `zz_probe_` rehearsal, apply, after image, the owner's word first)
Tools are in `tools/` (this folder): `live_images.php` (before / after), `rehearse_live_multi.php` (a schema migration), `rehearse_live_data.php` (a data migration); the proven applier is `../2026-12-24/finish/apply_live.py --no-pretend live <migration> <tables>`, run in a shell WITHOUT the local-clone environment (it prints the host: it must say 128.199.17.97).

| Order | Migration | What it does | Rehearse with |
|---|---|---|---|
| 1 | `2027_02_04_090000_add_shortlist_verdict_to_talent_job_applications` | five nullable columns on `talent_job_applications` (283 rows, 0.27 MB: instant) | `rehearse_live_multi.php <file> TABLE=talent_job_applications:copy` |
| 2 | `2027_02_04_100000_add_rounds_to_talent_assessments` | round columns + the key swap on the blueprints, round / attempt columns + a UNIQUE key on the sittings (both tables hold 0 rows) | `... BLUEPRINTS=talent_assessment_blueprints:copy SITTINGS=talent_candidate_assessments:copy` |
| 3 | `2027_02_04_110000_create_talent_interview_interviewers` | the per-interview table (employees derived, guests primary) | `... TABLE=talent_interview_interviewers:create` |
| 4 | `2027_02_04_120000_add_scorecard_and_meeting_columns` | author / interview / submitted columns on `talent_evaluation_form` (124 rows, a stray column named `Column 11`, only a PRIMARY key), mode / link / instructions on `talent_interview_schedules` (144 rows) | `... SCORECARDS=talent_evaluation_form:copy SCHEDULES=talent_interview_schedules:copy` |
| 5 | `2027_02_04_140000_add_interview_notice_templates` (DATA, two rows in `g2g_notification_template`) | the in-app WORDS of the two notices. **Run it WITH or BEFORE the code**: until the words exist the notices are not recorded at all (nothing is lost: no counter moves, the reminder is written the moment the words exist, and HR's Remind button says so) | `rehearse_live_data.php <file> g2g_notification_template` |

Reload PHP after the last one (the probes are memoised per process).

## 2b. Wave 4 additions (WORK IN PROGRESS at the safe stop of 26 Dec 2026: written by builders, NOT yet reviewed, gated or rehearsed; read the hand-over's safe-stop section)
Two more migrations and some code that is not a migration. Same rules as section 2 (read-only before image, `zz_probe_` rehearsal on live's own server, apply, after image, the owner's word first).

| Order | Migration | What it does | Rehearse with |
|---|---|---|---|
| 4b | `2027_02_04_130000_add_assessment_integrity` | two counters (`focus_losses`, `pastes`) on `talent_candidate_assessments` (0 rows on live: instant); sort position: between `120000` and `140000` | `rehearse_live_multi.php <file> SITTINGS=talent_candidate_assessments:copy` |
| 6 | `2027_02_04_150000_add_erasure_marker_to_talent_job_applications` | `erased_at` on `talent_job_applications` (283 rows: instant); the erase and retention commands refuse with one plain sentence until it exists | `rehearse_live_multi.php <file> TABLE=talent_job_applications:copy` |

- **Scheduler:** a new entry `talent:assessment-sweep` every 15 minutes (lock 30): it closes and grades a TIMED test that was started and abandoned 5 minutes past its deadline; it never touches a test that was not started. Dry-run it first: `php artisan talent:assessment-sweep --dry-run --tenant=<id>` (counts only).
- **Hand-run commands, never scheduled, dry-run by default, `--tenant` required, counts only (each needs the owner's separate word to run on live):** `talent:resumes-private` (sets the existing resume files to private; the screens use the signed link), `talent:candidate-erase {application}` (erases one candidate's personal data on request), `talent:candidate-retention` (lists, and with `--apply` erases, candidates of closed postings older than 12 months). The rules are in the hand-over.
- **Setting:** `TALENT_RESUMES_PRIVATE` (default false): when true, NEW resume uploads are stored private. New resume file names now carry 8 random characters (two same-name candidates no longer overwrite each other).
- **Front end first**, as always: the new screens degrade quietly against an older server (a missing endpoint or key means the old behaviour).

## 3. Per organisation, by hand (never `all` on the first run)
`php artisan talent:interviewers-backfill --tenant=<id> --dry-run`, read the counts, then the same without `--dry-run`. Until an organisation is backfilled, its OLD interviews have no roster rows, so nobody is shown as owing a scorecard on them and the dashboard's "pending feedback" tile reads 0 for it (by design: no flood of "scorecards due" for last year's interviews). Its NEW interviews are tracked from the first save.

## 4. The menu row LAST, after the code is deployed
`2027_02_04_080000_add_my_interviews_menu_and_rights` (data): one menu row "My Interviews" under Talent Management and a VIEW-only right for every profile that can already open Talent Management (54 profiles on 26 Dec: Admin 12, Employee 11, HR 10, Department Head 8, Reporting Manager 8, HR Executive 2, Auditor 1, Executive 1, Recruiter 1). A profile without a view right on Talent Management gets no row. Rehearse: `rehearse_live_data.php 2027_02_04_080000_add_my_interviews_menu_and_rights.php tblmenumaster_g2g tblgroupwise_rights_g2g`. Undo: the migration's `down()`.

## 5. Smoke checks after each step (read-only first)
- Candidates > a candidate > Screening: "Hiring rounds" and "Shortlist decision" appear; Print works (print preview once).
- Candidate assessments > Exam templates: the plan cards appear (only after step 2); add Test 1 (simple) with a pasted paper and Test 2 (competency); publish; send; open the candidate link; submit; see the result and "Needs a decision". **Look first at whether the list shows at all**: before the back-end fix of 26 Dec (commit "Fix: four things a real-browser run ...") `GET talent/assessment/blueprints` selected `s_user_jobrole.sector`, a column live does not have (read-only `SHOW CREATE TABLE` on live), so the screen is expected to read "No exam templates yet" on live today, whatever is saved. The fix ships with the back end. A card is moved on by the rule only if it is already in the Assessment stage: drag it there first (the invitation does not move it).
- The e-mail of an invitation or of the next test: it goes only if the organisation's mail gate is open AND `FRONTEND_URL` is a real public address (a candidate-reachable one). Otherwise HR copies the link, and the rule, which cannot reach the candidate, leaves "Invite to test 2" to a person.
- Employee login > Talent Management > My Interviews (after step 4): the list, a brief, the scorecard form, Submit; the others show as a count until your own is in.
- HR > Recruitment > Interviews > a row > "Open brief and scorecards"; add a guest; "Access details" shows the link, the ID and the passcode; open the link in a private window and sign in with them; revoke; the old details stop.
- Mail: with the e-mail service OFF the guest's "Send e-mail" is disabled with its reason and the details can be copied; nothing is sent by any of this unless the organisation's mail gate is open.

## 5b. Known red tests that are NOT from this work
`tests/Feature/SchedulerHardeningTest.php` fails on the pristine `origin/Milan-2` already (3 failures): the other session's `kg:` and `audit:` jobs are not pinned in it and `kg:ingest-hr-activity` is scheduled twice (plus one Windows-only line about `runInBackground`). It is theirs to fix; the interviewer sweep's own line (`talent:interview-sweep` => 30) is in it and proved by `InterviewSweepScheduleTest`. `lib/platform/registry-onboarding.test.tsx` fails 2 tests ("the strip keeps its Knowledge Graph pill") on the pristine `origin/milan1`: also the other session's.

## 6. What stays a decision of the owner
Whether `advanceTo('Completed')` should keep landing the card in the Hired column; the word "Round N" on the Interviews tab; a screen for HR to type a scorecard FOR somebody (the server side exists); the resume-file privacy and the same-name overwrite fix (wave 4); whether guests are mailed when an interview moves or is cancelled (today HR presses Send e-mail by hand); whether production sits behind a reverse proxy (`TrustProxies` is configured nowhere: if it does, every per-address throttle is one bucket for the whole site). Small things the real-browser run saw and left (`smoke/SMOKE-RESULTS.md` section 6): "Send the next test" after the last test; today's ended interviews under "Upcoming"; the dead details still shown after "Switch off".

## 7. The first look on the real server (a person, once, after step 4)
The things the run on the copy could not prove (`smoke/SMOKE-RESULTS.md` section 7): a production front-end build, the guest's invitation e-mail through a real send (what it says, that it carries no candidate name or score), a competency test (the AI writes its paper), `php artisan talent:interview-sweep --dry-run --tenant=<id>` on real rows, and the resume button on the real storage (a presigned address works on the real adapter: proved with fake keys; the local disk cannot sign).
