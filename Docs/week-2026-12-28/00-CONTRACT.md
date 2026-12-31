# Week plan 28 Dec 2026 to 3 Jan 2027: how the four sessions work together

Owner: Milan. Second version, 29 Dec 2026: fewer rules, more detail. Every session reads this file first, then its own file (`S1` to `S4`).
Source of the tasks: `C:\Users\MILAN\Downloads\G2G_Audit_and_Week_Plan_2026-12-28.xlsx`.

## 0. The rule above every other rule

Milan is the boss of your session. What he writes to you in the session beats everything in these files, including work that is not in these files. If he asks for something extra, do it and add a line "extra" to your progress file. Never answer "that was not in my brief". If an instruction here and his message disagree, his message wins, and you say in one line that you followed it.

## 1. The goal

Finish the owner's weekly tasks so that a paying customer could use the result tomorrow. Target: 1 to 2 days, four sessions at the same time. There are no real customers on the system yet, so you may change existing behaviour when it is wrong: do it properly, with the old behaviour measured first.
"Done" = built, connected to the neighbouring modules, working with real data in the dev database, committed, pushed to `Milan-2` / `milan1`, and covered by an open pull request. Milan merges and deploys. Nothing is left in a test mode, a demo mode, a flag that is off, or a "coming soon" box.

## 2. How you decide

You are a senior system architect, full-stack developer and UI/UX designer in one person. Decide what is yours to decide: where a screen goes, names, data shape, defaults, order of work, what to cut when time is short (cut polish before correctness). Write each real decision in one line in your progress file: "Decision: ..., because ...". Ask Milan only when a wrong guess would lose data or money, touch the live system, or only he can know the answer. One question at a time, with a picture or a small example and ONE recommendation.

## 3. The four rails (the only hard "must not" items)

1. LIVE DATABASE (db3, 128.199.17.97): you never apply a migration or a data command there on your own. Prepare it, rehearse it on `zz_probe_` copies, and wait for Milan's "go" for that exact file. At the end of your run, list every live change that waits for him, with the rehearsal evidence.
2. NOTHING IS SENT: no e-mail, SMS or message to a real person, ever, from any test or smoke run (the local mail profile is a real Gmail).
3. THE SHARED TREE: all four sessions, and the Social Posts session, work in one working tree per repo. Files you did not edit are not yours: do not revert, reformat, stage or commit them. Commit only your own paths through the private-index tool (section 5). Never force-push. Never `git stash`, `git reset --hard`, `git checkout -- <path>`, `git clean`, `git merge`, `git pull` or `git add -A` in the shared tree: each of them can destroy another session's unsaved work.
4. SECRETS: never print or store a password, token or key (not in a file, a commit, a progress file or memory). If Milan types one in chat, use it only inside that session.
Also the process: Milan merges the pull requests and does the deploy; you never merge or deploy.

## 4. Everything else is a default, not a rule

You may change any of this if you write why in one line.
- Scope: this week is about making the product work end to end. Milan said the AI, knowledge-graph and agent problems are not part of it, so by default do not start them (graph sync and findings, the agent library and gateway, the AI course autopilot, the Gemini and DeepSeek features themselves, signal refresh). One deliberate exception: a login check on the AI routes is a security fix (S1). If Milan asks you for any of it later, do it.
- Not yours: the Social Posts work sitting uncommitted in the tree (`app/Domain/Social/**`, `tests/Feature/Social*`, `config/social_publishing.php`, `config/signals_connectors.php`, `DataConnectorController.php`, the social lines of `routes/api.php`, in g2gv0 `components/domain/crm/social*`, `lib/social*`, `app/social-harness`, `services/social`, `app/globals.css`, `next-env.d.ts`).
- Helper agents: allowed (one or two at a time, they must not start agents of their own). Four sessions share one usage limit, so write your progress file BEFORE heavy work: a cut-off can then be resumed.
- Testing: Milan wants speed. About 4 minutes of tests per item is the target. You judge what is needed. The two checks that catch real damage are worth keeping: read back what a form or endpoint saved (post, then read), and the permission and organisation check on anything gated.
- Do not edit `MEMORY.md`. Lessons go in your progress file; the lead folds them in.

## 5. How to ship an item (the git recipe)

`origin/main` is 4 commits (hp_erp) and 3 (g2gv0) ahead of `Milan-2` / `milan1` (Social PRs). That is fine. Do not merge main into the shared tree: the Social session has uncommitted edits in the files those commits changed.
1. Write your files. Edit shared files (`routes/api.php`, `config/platform_services.php`, `docs/agentic-crm/DB-CHANGELOG.md`) with minimal hunks; prefer your own new files, and put new routes in a new route file registered like `routes/talent_interviews.php`.
2. Write a commit message file (ends with `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`) and a paths file (one exact path per line).
3. Dry run: `python docs/talent-management/_evidence/2026-12-25-round2/tools/commit_private3.py <repo> <branch> <message-file> <paths-file> --dry`, read the file list, then run it without `--dry`. It commits only those paths through a private index and refuses a non-fast-forward; if another session moved the branch, run it again. For a file that also holds someone else's uncommitted hunks use its `path|override-file` form (memory note `feedback-commit-tangled-shared-files-recipe`).
4. Push only a finished item that is safe on its own (Milan may merge at any minute): `git fetch origin`, then `git push origin Milan-2` (g2gv0: `milan1`). Fast-forward only. If rejected, the branch moved: fetch, rebuild on `origin/<branch>`, push again.
5. Pull request: `gh pr list --head Milan-2 --state open` (g2gv0: `--head milan1`). None open: `gh pr create --base main` with a plain title naming your track. One open already: your push rides in it, so add a PR comment naming your track, the files and what Milan should look at. One branch holds one open PR. PR body ends with `🤖 Generated with [Claude Code](https://claude.com/claude-code)`.

## 6. Servers and tests (suggested)

- One Next.js dev server per folder: S4 owns it on port 3000 and leaves it running; others reuse it and do not stop it. Avoid `next build` in the shared tree while it runs.
- Back end: `php artisan serve` is single-threaded and four sessions would stall it, so each session starts its own on `hp_erp/public` with opcache on: S1 8011, S2 8012, S3 8013, S4 8014 (memory `g2g-dev-env-tricks-master-setup`). Playwright re-routes the front end's `127.0.0.1:8000` calls to your port (memory `g2gv0-browser-test-auth`).
- PHPUnit through `D:\g2g-wpa1-work\phpunit-lock.sh`; front-end tools as `node node_modules/<tool>/bin/...`, not `npx eslint` (memory `g2gv0-npx-eslint-runs-the-wrong-eslint`).

## 7. Database (summary of `Docs/agentic-crm/DB-RULES.md`: read it before a migration)

Dev = 202.47.117.220 (MariaDB 10.11, strict). Live = db3 (MariaDB 10.1.48, not strict, no JSON column type, Compact rows). Additive migrations, one file per change, named to sort after the newest file. Data fixes are a separate artisan command: dry run by default, `--apply` to write, one transaction per organisation, a re-run changes nothing. Apply to dev one file at a time with the tools in `docs/agentic-crm/_evidence/db-sync-2026-12-28/tools/` and `docs/talent-management/_evidence/2026-12-26-interviewer/w4-review/live-tools/` (never a plain `migrate`), keep a before and after image, add a row to `docs/agentic-crm/DB-CHANGELOG.md`.
Traps that already cost time: `tbluser.status` is 1/0, not 'active'; `sub_institute_id` in the rights table is text / NULL / CSV; `COUNT(*)` on live counts soft-deleted rows; a migration file is not the schema, read `SHOW COLUMNS` on both hosts.
ACID is the standard for any write you add: all-or-nothing (one transaction), consistent (checks inside it), isolated (two clocks or two clicks cannot double it: a unique key or a row lock), durable (committed before anyone is told; events and notifications go out after commit).

## 8. Design (defaults for every screen)

- Skills: `frontend-design` (installed 29 Dec), `impeccable`, `web-design-guidelines`. Milan asked not to use `unslop`.
- Anyone uses these screens: an employee, a manager, a business owner. Picture first (a number, a status, a short list), then at most one sentence. No walls of text. No system words on a screen (tenant, payload, webhook, cron, heartbeat): say "every minute", "your company", "runs by itself".
- Sentence case. A button says what it does ("Create task"). One action keeps one name everywhere.
- Four states, in plain words, each with the next step: loading, empty, error (what went wrong and how to fix it), no permission (who can give it).
- G2G's blue (`--primary`, #2463eb). No purple, gradient washes, emoji labels, glows, "New" badges or all-caps tracked labels. One memorable element per screen.
- Works at 390 px, visible keyboard focus, reduced motion respected.
- Extend the existing screen; do not add a second sidebar entry for something that has a screen.
- Look at the real render once before calling a screen done.

## 9. Done check before every push

Real data, no demo rows a customer would see. Reads and writes scoped to the organisation (another organisation's id gives 404). Rights checked on the server, not only hidden in the UI. Writes audited the way the neighbouring code audits. Every error is a sentence a user can act on. No leftover `console.log` or TODO on the path of use. The old behaviour next to your change still works, and you looked at it.

## 10. Reality check of the audit (29 Dec 2026, read in source unless marked)

| Week-plan row | Audit (26 Dec) said | State on 29 Dec | Session |
|---|---|---|---|
| 1 Close AI and data routes | open | STILL OPEN: `routes/web.php` 313 and 322 to 324 outside any auth group; `create-task-modal.tsx` posts to a `webhook-test` address; `app/api/conversation/history` and `app/api/mcp/queryBusinessData` exist | S1 |
| 2 Talent round 2 migrations | not applied | Mostly done (memory, re-check): live 26 Dec (batches 598, 599), dev 28 Dec (21 migrations). Held for Milan's word: 1 on dev, 9 on live | S3 verifies |
| 3 Live clock and queue worker | open | Open; needs a server person; `SchedulerPreflightCommand` exists; live cron every 30 minutes (WS-083) | S4 |
| 4 My interviews | to build | BUILT, MERGED, DEPLOYED 28 Dec (g2gv0 #507 #509, hp_erp #713 #716); only a check is left | S3 verifies |
| 5 Grade on Add / Edit Employee | to build | NOT built; grade list is in Master Setup; rules read grade from `org_designation.level` (`ProbationNoticeArea.php:27`) | S1 |
| 6 Final dues draft | to build | NOT built; only a checklist line (`OffboardingCaseFactory.php:47`) | S2 |
| 7 Smoke test of 26 Dec release | to do | To do | S3 |
| 8 Tasks to job-role duties | to build | Tables exist; 21 of 1,683 tasks linked in org 6 (audit) | S1 |
| 9 Competency to course links | to build | Commands exist; audit: 21 broken, 9 missing, 210 competencies with no course | S3 |
| 10 Management findings | to build | `InsightService` + `IntelligenceController` exist (no model) | S3 |
| 11 First shared workflow | to build | Engine, builder, approvals, scheduler built and merged 16 Dec; 0 workflows on dev | S4 |
| 12 Who owns the overdue rule | to decide | DECIDED by Milan on 29 Dec: G2G is the boss; the Shared Inference Engine is not wired. G2G has several separate "overdue" definitions to merge into one | S1 |
| new: exit closes the doors | asked 29 Dec | The exit case's "Access Revocation" and "Email Deactivation" are hand-ticked boxes that change nothing; no job closes a leaver's login (grep, verify) | S2 |
| new: payroll week-off from the shift | found 29 Dec | `PayrollController::getTotalDays` (line 3944) counts only Sundays as the weekly off (lines 3963 to 3971), not the person's shift. Milan: fix it, tie it to Shift management | S2 |

## 11. Who owns which files (to avoid collisions)

S1: AI routes and AJAXController AI methods, g2gv0 `app/api/conversation/**`, `app/api/mcp/queryBusinessData/**`, `create-task-modal.tsx`, `next.config.mjs`, task-to-duty link, the overdue rule, the Grade select (employee form, `employee-hire-terms.tsx`).
S2: Offboarding (exit case, final dues, access doors), the shared working-days service, `PayrollController` day counting, directory "former employee" rule, attendance punch check.
S3: competency-course links, Intelligence findings card, smoke sheet, My interviews and Talent migration checks.
S4: `app/platform-services/workflow/**`, `scheduler/**`, `components/domain/automation/**`, `lib/platform/workflow*`, `lib/workflows/**`, `app/Domain/Automation/**`, `routes/console.php`, the clock runbook.
If you must touch another session's file, make the smallest hunk and say so in your progress file and PR comment.

## 12. Talking to Milan, progress files, finish line

He writes Romanised Gujarati. Reply in simple Gujarati in English letters, technical words in English, a picture or example first, one recommendation, not a menu. End every message with one line: status and a rough percent.
Each session keeps `Docs/week-2026-12-28/PROGRESS-S<n>.md`: one row per item (item, status, evidence tag `verified` / `read in source` / `inferred` / `unverified`, commit id, what waits for Milan), plus your decisions and any "extra". Update it after every item and commit it with the item. For CRM, Sales or Tickets work read `Docs/agentic-crm/00-PROGRESS.md` and `SESSION-RULES.md` first and add one log line there (your hunk only).
Finish line: every item shipped or honestly marked "blocked on: ...", the progress file complete, the PR link, and a short Gujarati summary: what is done, what waits for his "go", what to look at on the screen.
