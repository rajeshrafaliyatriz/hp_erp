# Master Setup: handover of 22 Dec 2026, late night (everything PUSHED, work stops for the day, ~72% of the whole task)

Read this first, then `00-PROGRESS.md` sections 0, 8, 9k, 9g, then `02-DECISIONS-GUJARATI.md` (D17 to D24). It replaces `HANDOVER-master-setup-2026-12-22.md` (the afternoon one).

## What is live where

| Thing | State |
|---|---|
| **GitHub, hp_erp** | `Milan-2`: my last CODE commit **`125c3809a`**, my last docs commit `b04ed9fbb` (the branch head when I stopped; other sessions keep pushing on top; PR **#670** `Milan-2` -> `main`, body has a Master Setup section). 13 Master Setup commits re-applied on top of origin. Trial merge with `origin/main`: NO conflicts. |
| **GitHub, g2gv0** | `milan1` head **`783c14d6`** (PR **#467** `milan1` -> `main`, body has a Master Setup section). 5 Master Setup commits, incl. one PageTabs line (MS-075). Trial merge with `origin/main`: NO conflicts. |
| **Not deployed** | The owner merges the PRs (back end FIRST, then front end) and deploys. I cannot and did not. |
| **db3 (live database)** | Has all six Master Setup migrations (`2027_01_22_100000` to `100500`, batches 554 to 559, read back 22 Dec; tables and menu rows 521 / 523 present). The five Stage B areas need **NO migration**. Nothing pending. The leave engine is on for nobody. |
| **dev** | Sentinel organisations and my servers were removed at the stop (see the end of this file). |
| **Local branches** | `Milan-2` / `milan1` in the working folders are DIVERGED from GitHub (other sessions pushed merged versions of their work from scratch trees). Never `git push` them, never force-push. |

## How to push next time (MS-079)

A detached scratch worktree on the REMOTE branch, only my commits re-applied, tests run there, a trial merge with main, then a fast-forward push: `git fetch origin`; `git worktree add --detach /d/dev/push-ms/<repo> origin/<branch>`; `git cherry-pick <my commits oldest first>` (two shared files WILL conflict: `docs/agentic-crm/DB-CHANGELOG.md`: keep every row; `ProjectController.php`: keep theirs, re-port my one change); copy `vendor` (PowerShell robocopy) and `.env` for hp_erp, junction `node_modules` for g2gv0; run the suites there; `git merge-tree --write-tree --name-only HEAD origin/main` must print one hash only; `git fetch` again right before `git push origin HEAD:<branch>` (another session may have pushed in between: then `git rebase origin/<branch>`). Remove the worktrees afterwards (`git worktree remove --force`; remove the `node_modules` junction first with `[IO.Directory]::Delete(path,$false)`). Record the new local-to-pushed hash pairs in `00-PROGRESS.md`.

## What is built (six areas + leave, all with ONE reader and a flip test per setting)

Leave policy and Leave encashment (HRMS), Probation and notice (Talent), Task priorities and deadlines (Task; slice 1), Capability scale and scoring (Capability; slice 1), Performance rating scale (Talent), Credential reminders (Capability). Proof for each: real HTTP and a real browser on dev (documents, scripts and screenshots in `_evidence/`); in a clean checkout of exactly the pushed heads: PHP 1927 tests / 340,102 assertions OK and front end 1311 tests OK.

## What is NOT done, in the order I would do it tomorrow

1. **Check the PRs:** `gh pr view 670` and `gh pr view 467 --repo zeeltank/g2gv0`: GitHub's `mergeable` said UNKNOWN right after the push (it was still computing). If either says CONFLICTING or a check is red, fix it in a scratch tree first.
2. **Owner answers waiting to be built** (`02-DECISIONS-GUJARATI.md`): **B7 numbering** (D20: one unbroken series per financial year, `INV/2026-27/00042`; needs a NEW table: a db3 migration only with the owner's go, scratch table first, one file at a time); **B8 hiring stages** (D21: one standard list Applied, Screened, Assessment, Interview, Offer, Hired, Rejected, words renamable; four stage lists exist today: read the real rows on dev and db3 first, the Talent recruitment files are another session's); **B10 documents retention** (D23: retention days, NO automatic delete; `DocumentLibraryController.php` was another session's uncommitted file: check `git status` first); **B12 outreach limits** (D24: 2 messages per contact per week, quiet hours 9 PM to 8 AM; rules and preview only, SENDING STAYS OFF, the Communication session owns the sender). **B11 discount approval: none wanted (D21), nothing to build.**
3. **Slice 2, the WORDS of a level** for Task priorities (Urgent as "P1") and Capability levels: a stable key beside a display label in the screens that show them.
4. **Areas that still need their owner question first** (`01-REQUIREMENTS-CHECKLIST.md` section 13/14): B11 stage meaning / loss reasons / quote terms, B13 shared lists (a hub), B14 grade master, B15 calendar-dependent thresholds; B9 Support ticket priorities and the SLA clock for tickets.
5. **People gates NOT RUN:** five unaided people, the owner's own walkthrough; the Onboarding screen was never opened in a browser; the rating and credential screens were not seen at 390 px or with axe.
6. **Open warnings to tell the owner:** MS-046 (an unauthenticated, tenant-blind MCP leave route in g2gv0), MS-057, MS-058, MS-062, MS-063, LIM-1, MS-074 (front-desk task create paths refuse Urgent), MS-076 (`SchedulerHardeningTest` red because of `audit:seal`, not mine), MS-077 (goal ratings still 0 to 10).

## State at the stop

My back end (:8080) and front-end copy (:3080, `C:\\Users\\MILAN\\Downloads\\ms-web`) were stopped and deleted, the sentinel organisations 99801-99804 and 99812 removed from dev (rows read back), the session file deleted, the scratch worktrees under `D:\\dev\\push-ms` removed, unless the last message of the chat says otherwise.

## Resume prompt (copy into a new session)

```text
Resume the Platform Services > Master Setup task (owner: Milan). Read Docs/platform-services/master-setup/HANDOVER-master-setup-2026-12-22-night.md, then 00-PROGRESS.md sections 0, 8, 9k, 9g, then 02-DECISIONS-GUJARATI.md (D17 to D24); memory notes g2g-master-setup-effort, g2g-dev-env-tricks-master-setup, g2gv0-react-compiler-memo-trap and g2g-master-setup-push-procedure hold the traps.
State: Leave policy, encashment and five Stage B areas (Probation and notice, Task priorities and deadlines, Capability scale, Performance rating scale, Credential reminders) are built, proved on dev and PUSHED: hp_erp Milan-2 (my last code commit 125c3809a, my last docs commit b04ed9fbb; PR #670), g2gv0 milan1 head 783c14d6 (PR #467); not deployed (the owner merges and deploys). db3 has all six migrations; the five Stage B areas need none. The local branches are diverged from GitHub: never push them or force-push; push only by re-applying my commits in a detached scratch worktree on origin (procedure in the handover).
Work the way we agreed: plan first and update 00-PROGRESS.md after every step; raw evidence before opinions; tag every claim verified / read / inferred / unverified; at most 3 agents, written contract in briefs/, agents never start agents or commit, I review every track myself and re-run the suites; small tests, no repeats of green ones; a setting exists only with its reader (a flip case in the area's own WiringLedger<Area>Test and its name in MasterSetupWiringCommand::FLIP_TESTS); an area is whole or absent; commit through a private index (_evidence/tools/ms_commit_paths.sh and ms_commit_hunks.py); db3 is live: scratch table first, one migration file at a time, never a plain migrate, never delete or drop data, and only with the owner's go; Gujarati explanations in Latin letters with an example and a recommendation; end every message with one line of status and an honest percent; no CRM planning, Signals and Ingestion stay frozen; never send email, SMS or any message; push/deploy only when the owner says so.
Do next, in order: (1) check PR #670 and #467 mergeability and fix anything in a scratch tree; (2) build the areas whose owner answers are in: B8 hiring stages (D21, read the real rows first), B10 documents retention (D23, only if DocumentLibraryController.php is free of another session's edits), B12 outreach limits (D24, rules and preview only), B7 numbering (D20, needs a db3 migration: ask for the owner's go first); (3) slice 2: the words of a level for Task and Capability; (4) for each later area in section 13 of 01-REQUIREMENTS-CHECKLIST.md ask its owner question first; (5) tell me the open warnings (MS-046, MS-057, MS-058, MS-062, MS-063, LIM-1, MS-074, MS-076, MS-077). Start a fresh sentinel set only when a browser proof needs it and remove it afterwards.
```
