# HANDOVER: the interviewer portal, round-wise tests and the candidate report (Talent, 26 Dec 2026)

Written by the lead Claude session. A fresh session must be able to continue from this file alone. Owner: Milan Baldaniya (Gujarati, Latin letters; answer in simple Gujarati; end every message with ONE line: status + rough percent). Tags: **[verified]** seen in a run, **[source]** read in the code, **[inferred]** a conclusion.

Nothing of this programme is pushed, no pull request is open for it, and no migration of it is applied on any database except the local copy used for the smoke run.

---

## 0. The resume point in ten lines

1. Waves 1, 2 and 3 are BUILT, tested in clean trees and run in a real browser on a real MariaDB (local copy). Wave 4 (ranking, compare, CSV, timer, policy screen, retention) is NOT started and is optional.
2. The code exists as commits on the local `Milan-2` (back end) and `milan1` (front end) AND, integrated onto the new remote tips after the owner merged #709 and #501, in two detached scratch trees (section 3). **Next action when the owner says "haa": push the integrated commits (fast-forward, only `Milan-2` and `milan1`). BUT both branch names are the heads of the other session's OPEN pull requests (hp_erp #710 "Docs only: D3 done on live" + Industry packs, g2gv0 #503 "Industry packs"): a push now rides in them. Ask him: wait until #710 / #503 are merged and then push and open two NEW pull requests (my recommendation), or let it ride. Never merge.**
3. Live has only the two round-2 tables (applied this morning). The six migrations of this programme wait for his word, one set at a time, in the order of `_evidence/2026-12-26-interviewer/DEPLOY-AND-APPLY.md`; the menu row last.
4. One defect found by the real-browser run is ALREADY IN PRODUCTION and fixed only in these commits: the list of exam templates is a 500 where `s_user_jobrole` has no `sector` column, which includes live (section 5).
5. Read `_evidence/2026-12-26-interviewer/smoke/SMOKE-RESULTS.md` for what was run and seen; `PLAN-approved-2026-12-26.md` for the design; `DEPLOY-AND-APPLY.md` for the order.
6. Constraints that never change: never merge, never a new remote branch, never force, `git fetch` first, `gh pr view N --json state` before touching a PR (a push after a merge needs a NEW pull request); commit with explicit paths through the private index (`_evidence/2026-12-25-round2/tools/commit_private3.py`) because another Claude session shares both trees; additive MariaDB 10.1 DDL only (no JSON, no CTE, keys under 767 bytes, `RecordSchema` not `Schema::hasColumn`); never a plain `migrate` on a shared host; never write his passwords; never send real e-mail or SMS.
7. The other session's work is interleaved in both local branches (its commits, and about 140 uncommitted CRM / GTM files in `hp_erp`, 96 in `g2gv0`). Never touch, stage or revert its files. No commit while a `*.mutation-backup` file exists.
8. Server deploy: front end first (Vercel), then `git fetch origin && git merge --ff-only origin/main && php artisan optimize:clear` and reload PHP. Never `git pull`.
9. Decisions waiting for the owner: section 7.
10. First command tomorrow: `git fetch` in both repos, `git status`, `gh pr list --head Milan-2` and `--head milan1`, then read section 3 here.

---

## 1. What the owner asked and decided (26 Dec 2026)

His words (translated): apply the two pending round-2 tables on live ("haa"); a screen "My interviews" for an interviewer and, bigger, a portal ("public" for people outside) where the interviewer sees the whole picture of the candidate before the interview: the aptitude tests (round 1, round 2), the results, the shortlist; research how the world does it and then plan; creating assessments must be round-wise (simple and competency) at a broad level with NOTHING duplicated; and the candidate's report with the result and the shortlist. The employee drawer "Hiring team" stays admin + HR (no change).

Decisions (question dialog): (1) the door: employees sign in and use "My interviews"; outsiders use a link + Interview ID + passcode, **and HR and admin can see the link with the ID and the passcode, also when the e-mail service is off**; employees do not get the link door. (2) The interviewer sees a test as a BAND with the gaps and some questions to ask, never marks, rank, composite, salary, offer or HR notes; the others' scorecards only after one's own is in. (3) The same fixed paper for every candidate of a test, the order of the questions shuffled per sitting. (4) Automatic move-on only on a clear pass (5 points over the bar or more, no AI-marked answer, "move on automatically" on); everything else "Needs a decision"; **nothing is ever auto-rejected**. Defaults used: the pass mark in percent; "Test N of M" and "Interview N"; the amend window 24 h; retention 12 months and erase within 90 days; a guest's access ends 3 days after the interview; reminders 60 minutes after the end, then every 24 h, at most 7, 08:00 to 20:00 on the organisation's clock. The plan and the research: `_evidence/2026-12-26-interviewer/` (`PLAN-approved-2026-12-26.md`, `design-*.md`, `research-*.md`, the builders' contracts and reports).

## 2. What exists (three pillars, one spine)

1. **Candidate pack + verdict + report** (`CandidatePack`, audience `hr` or `interviewer`, the interviewer's allow-list is ONE constant; `ShortlistVerdict`; `CandidateReportController`; front end: the report in the candidate drawer with Print and the decision control).
2. **Rounds**: a blueprint row is one test of a role's plan (kind simple or competency, frozen pass mark, weight, "move on automatically", validity, one fixed paper); sittings keyed (application, round, attempt); one invitation path (`CandidateInvitations`); `afterDecision` (a clear pass sends the next test, after the last one records "Move to interview"); the "Needs a decision" queue; hand-written papers (`HandAuthoredQuestions`, `RoundPapers`).
3. **Interviewer portal**: `talent_interview_interviewers` (employees derived from the schedule, guests primary), one scorecard per participant in `talent_evaluation_form`, ONE definition of pending feedback (`InterviewFeedbackState`), the blind rule (`InterviewBrief`), the HR debrief, the guest door (Interview ID `IV-` + 8 symbols, a passcode DERIVED from the application key and never stored, one refusal sentence, five wrong tries lock 15 minutes, a signed 2-hour session in the request BODY, its own named throttle), the notices and reminders (`talent:interview-sweep`, HR's Remind), the public page `/interview`.
New routes live in their own provider and files (`TalentHiringRoutesServiceProvider`, `routes/talent_assessment.php`, `routes/talent_interviews.php`), not in `routes/api.php`.

## 3. Where the code is (git state at 26 Dec 2026, ~18:00)

| | Back end (`hp_erp`) | Front end (`g2gv0`) |
|---|---|---|
| Local branch (shared tree, the other session's commits interleaved) | `Milan-2`: `9fca5e01b` (plan, docs, plumbing), `800c6d7c0`, `f455a2288` (wave 1), `4fbabde4b`, `6d3740a5d` (wave 2), `c2d85eb72` (throttle fix), `6a3299a10` (wave 3), `aa9492b45` (real-browser fixes); the other session's `b013d9c33` sits among them | `milan1`: `1362f444`, `9d32b596` (wave 1), `a50692be` (wave 2), `63494fc7` (wave 3), `1f375d40` (hydration fix); the other session's `c6a22220` |
| Remote | `origin/main` = `1f5868774` (the merge of #709, merged 09:45 UTC); `origin/Milan-2` = `b8e3a42d5` (main + the other session's "Industry packs") | `origin/main` = `a32922e3` (merge of #502); `origin/milan1` = `f8d1cc7c`; #501 merged 09:45 UTC |
| **Integrated, not pushed** (detached HEAD in a scratch tree: `D:\dev\w1-scratch\hp_erp`, `D:\dev\w1-scratch\g2gv0`; my commits cherry-picked onto the remote tips with no conflict) | `6316c65c7`, `f21a3905e`, `53b47c5e0`, `44d923b77`, `a64034c3d`, `bf8399028`, `243214837`, `45c1f9dd0`, and the docs `56ec240d3` (+ a later docs commit) on `b8e3a42d5` | `ff4f23ef`, `5e6e8d6e`, `20c1f264`, `70be74e9`, `edce7f2b` on `f8d1cc7c` |
| Backup | `D:\dev\backup-interviewer-w1\integrated-be-2026-12-26.bundle` and `integrated-fe-2026-12-26.bundle` (the integrated commits; each needs the remote tip it was made on as its base), and the older wave 1 bundles; the integrated trees can always be recreated by the same cherry-pick | same |

**Push procedure (when the owner says so, see section 7 item 1):** in the scratch tree, `git fetch origin`; check it still contains `origin/Milan-2` (or `origin/milan1`), re-do the cherry-pick on the new tip if the remote moved; `git push origin HEAD:Milan-2` (fast-forward only, never `--force`); then, if no open pull request carries the branch, open a NEW pull request to `main` and write which migrations it needs and in which order (the body ends with the Claude Code line); never merge. This pushes ONLY my commits (the other session's are already on the remote). The other session's unpushed local commits stay local.

The three shared files my commits touch and the other session also changed (`routes/api.php`, `app/Services/Events/EventCatalogue.php`, `config/platform_services.php`) auto-merged with only my hunks (checked by reading the diff against the remote tip).

## 4. What was proved [verified]

- **Clean-tree gates before the integration** (BE `D:\dev\w1-scratch\hp_erp` at the old base, FE `D:\dev\w1-scratch\g2gv0`): BE 122 files, 2,338 tests, 33,277 assertions, 0 failures (plus `SchedulerHardeningTest`, 3 failures that were already on the pristine branch); FE `lib/talent` 1,663 of 1,663, hrms 112, organization + fields 78, kit 49, competency 27, platform + automation 46 of 48; whole-project `tsc` 13 errors, none in a file of mine (same as the base).
- **After the integration onto the new remote tips** (the same scratch trees, my commits on `origin/Milan-2` `b8e3a42d5` and `origin/milan1` `f8d1cc7c`, cherry-picked with no conflict): back end 122 files, **2,342 tests, 33,322 assertions, 0 failures** (the four new tests of the real-browser fixes included) plus `SchedulerHardeningTest`, whose 3 failures are the remote branch's own (the same 3 fail with the pristine `routes/console.php`, `config/platform_services.php` and test file of `origin/Milan-2`); front end `lib/talent` **1,664 of 1,664**, hrms 112, organization + fields 78, dashboard kit 49, competency 27, platform + automation 46 of 48 (the Platform Services strip and the launcher: files my commits do not touch), `lib/share-kit/share-scans.test.ts` 18 of 19 ("everything the public page reaches": `client-presentation.tsx`, not mine); whole-project `tsc` 13 errors, none in a file of mine; 3,295 routes, no duplicate method + address; and a short runtime check of the integrated back end against the real MariaDB copy, 9 of 9 (`smoke/tools/check_integrated.py`: the templates list, the distinct count, the candidate names, the guest on the panel, the guest door, the report, the 403 for a passcode).
- **A real MariaDB, a real browser** (`_evidence/2026-12-26-interviewer/smoke/SMOKE-RESULTS.md`): the six migrations on a copy of the dev data, each run twice; the chain of tests through the public routes (a clear pass sends the next test by mail by itself, with e-mail off it waits for a person, a retake keeps the first attempt, after the last test the verdict is "Move to interview"); the employee's list, brief and scorecard; HR's plan card, results, report, Interviews tab, guest access, "new details", "switch off", Remind, debrief; the guest's page (no shell, no AI, one refusal sentence, scorecard, reload, "Close this page") and 390 px phone width. Five defects found and fixed (section 5).

## 5. The five defects the real-browser run found (all fixed, each with a test)

1. **In production already:** `GET talent/assessment/blueprints` selected `s_user_jobrole.sector`; the table has no such column on the copy, on dev and on live (read-only `SHOW CREATE TABLE` on live, 26 Dec 2026) **[verified for the schema, inferred that live's API fails]**. The Candidate assessments screen reads "No exam templates yet" and no plan card can appear. Since the first version of that feature (`734556c1f`); the test world had invented the column. Fixed in `aa9492b45` (asks the table, answers null). Until the back end with this fix is deployed, the plan screens of this programme cannot show on live.
2. "Sent to N candidates" counted a retake twice. 3. Every row of the Interviews tab read "Candidate" (the list sent no name). 4. An employee's panel left the guests out. 5. The guest page failed to hydrate on a reload.

## 6. Traps this run taught (read before the next real-browser run)

- **The sqlite test world can invent columns.** A green suite did not see `sector`. Before trusting a select on a table of live, `SHOW COLUMNS` it (read-only, `tools/live_images.php`).
- **The clone's mail profile is the company's real `smtp.gmail.com`** (a copy of dev). `COMM_FLOOR=enforce` (in `e2e_env.sh`) is the belt: it holds everything not on the allow-list (`COMM_TEST_ALLOWLIST_EMAIL`, an address or `@domain`; made-up `@example.invalid` addresses are held unless allowed). For a real send path: move the profile to the loopback sink first (`local_mail_profile_smoke.php sink <port>`, `smtp_sink_full.py`), only then `gate open`, and ALWAYS `gate close` and `restore` after (the helper refuses to open the gate unless every profile is on `127.0.0.1`).
- **A stale `.next` gives a 404 for every module route** on a private copy of the front end that was synced after a long time: delete the copy's `.next` (6 GB here) and restart.
- **`php -S` needs opcache** (7 to 15 s a request without), and is single-threaded: run requests one at a time. Use `127.0.0.1` for the back end and `localhost` for the front end. The login token travels in the query string: never log a URL without cutting its query.
- **A card is moved on by the rule only from the Assessment stage.** An invitation does not move a card (original rule). In a test, drag the card first.
- **An unreachable `FRONTEND_URL` or a closed mail gate makes the rule send nothing**: the next test waits for a person ("Invite to test 2"). Correct, but surprising in a demo. Use a public-looking address (`https://x.example.test`) and the sink to see the automatic path.
- **The local disk cannot sign a resume address** (the button says it cannot open it); the real s3 adapter signs fine (proved with fake keys and a closed port; the existence check then takes about 17 s).
- The resume files are public-read with guessable names (`resume_<tenant>_<first>_<middle>_<last>`; two same-name candidates overwrite each other). A signed address hides only the hand-out. Wave 4 / the owner's word.

## 7. Decisions waiting for the owner (none blocks the push)

1. **Push, and when?** The branch names `Milan-2` / `milan1` are the heads of the other session's OPEN pull requests hp_erp #710 and g2gv0 #503 (state on 26 Dec ~18:00: #710 open, #503 open and mergeable). Recommended: he merges those two first, then I push my commits (only mine; the other session's are already on the remote) and open two NEW pull requests. Or I push now and the work rides in #710 / #503 and he reviews it there.
2. **Live apply**: the six migrations, one set at a time, each with a `zz_probe_` rehearsal on live's server and before / after images first; backfill per organisation; the menu row last.
3. `advanceTo('Completed')` lands a card in the Hired column today (the board maps `Completed` to Hired); nobody settles interviews in the new path. Keep?
4. The word "Round N" on the Interviews tab; a screen for HR to type a scorecard FOR somebody (the server side exists).
5. Guests are not mailed when an interview moves or is cancelled (HR presses Send e-mail by hand).
6. Is production behind a reverse proxy? (`TrustProxies` is configured nowhere; then every per-address throttle is one bucket for the whole site.)
7. The three small things left from the run: "Send the next test" after the last test, today's ended interviews under "Upcoming", the dead details after "Switch off".
8. Wave 4 (S7: composite, rank, compare, CSV, the timer and integrity flags, migration `2027_02_04_130000`; S8: policy in Master Setup, retention and erasure command, resume privacy command): start it, or stop here?
9. `history` in the HR report is empty for HR and recruiter (the audit layer lets only the administrator and the auditor read it).

## 8. Files

`_evidence/2026-12-26-interviewer/`: `PLAN-approved-2026-12-26.md`, `DEPLOY-AND-APPLY.md`, `design-*.md`, `research-*.md`, `contracts-and-briefs/`, `w1-reports/`, `w2-reports/`, `w3-reports/` (builders' reports and the gate results), `live/` (the round-2 apply), `tools/` (imaging, rehearsal, gates), `smoke/` (results, images, the rig). Progress log: `TALENT-MANAGEMENT-PROGRESS.md`. Memory notes of the lead session: `g2g-interviewer-programme-2026-12-26.md`.
