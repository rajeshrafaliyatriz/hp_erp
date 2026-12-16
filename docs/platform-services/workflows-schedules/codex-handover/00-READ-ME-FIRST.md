# Handover to Codex: Platform Services > Workflows and Schedules (16 Dec 2026)

Written by Claude (Sonnet 5.5) for **Codex**, who continues this work because Claude's usage limit is ending. The owner is Milan Baldaniya. If the owner tells you something different in the chat, his latest words win; write the difference into the log.

**Read in this order:** this file, `01-STEP-CARDS.md`, `02-COMMANDS-AND-TRAPS.md`, then the documents of section 11. `03-PROMPT-FOR-CODEX.md` is the text the owner pastes into your chat.

## 1. The picture

**What it is.** One automation engine for workflows, schedules and approvals in the G2G ERP (Platform Services). A non-technical person builds "when something happens / every Monday at 9 / on demand, if a condition holds, then do these steps" (create a task, ask a person to approve, send an in-app notice, enrol a person in a course, start onboarding), sees every run and why it ran, and it keeps running when nobody has the site open.

**Where.** Back end `C:\Users\MILAN\Downloads\hp_erp` (Laravel, branch `Milan-2`): engine `app/Domain/Automation/`, tables `g2g_automation*`, clock command `automations:tick` (every minute), module providers listed in `config/automation.php` (Core, Hrms, Competency, Lms, Talent). Front end `C:\Users\MILAN\Downloads\g2gv0` (Next.js, branch `milan1`): screens `app/platform-services/` (`workflow`, `my-workflows`, `my-approvals`), components `components/domain/automation/`, logic `lib/automation/`, API client `services/platform/`. Each repository has ONE worktree, shared with other AI sessions.

**State at the handover (verified 16 Dec 2026):**
- **Done, proven, merged into `main` on 16 Dec at 06:02 UTC (hp_erp #655, g2gv0 #453), NOT deployed:** the engine, the screens and the builder, the `approval` step and **My approvals** (one list: workflow questions answered on the page, plus the older engines' items listed read-only), the WS-021 and WS-025 fixes, Stage B steps S0, S1, S6-lite and S2 (the Talent step `talent.start_onboarding` and a per-offer lock that fixed a real race, WS-082), the dead Talent workflow tables dropped.
- **Open pull request hp_erp #656** (branch `Milan-2`): puts `LOCK_SECONDS` back to 60 (main has 10 by a slip of Claude's: a mutant of its own mutation run leaked into the merged commit), the S2 documents and evidence, and one docs-only commit of another session (`c15cfe89`, Support Projects). The owner merges it.
- **Database:** everything this effort needs is on dev (connection `mysql`, MariaDB 10.11) AND db3 (connection `live`, MariaDB 10.1.48). Nothing of this effort is pending on db3.
- **Tests on the final code (verified):** the three S2 files `OK (61 tests, 445 assertions)`; MariaDB 10.1 safety + Platform + Leave + Talent `OK (239 tests, 1,645 assertions)`; the whole automation set 627 tests / 2,851 assertions; front end `977 tests, 977 pass` for `lib/automation` + `components/domain/automation` (the command is in `02` section B, about one minute) and 1,173 for the wider platform folders (includes other sessions' tests); the front-end mutation script counts its own list (`FULL`, line 39 of `mutate_automation_frontend.py`), which gave about 1,023 on 15 Dec. Mutation proof: back end QR-69 to QR-105 caught 37 of 37; front end FM-17 to FM-31 killed. **Next free ids:** finding `WS-084`, back-end mutant `QR-106`, front-end mutant `FM-32` (check the script's list first), progress section `14.17` (`14.16` is Claude's handover entry).
- **Not production-ready, and each reason is open work:** the live clock exists but fires every 30 minutes, not every minute (WS-083, verified 16 Dec: `_evidence/codex/clock_cadence_output_20261216.txt`; only a server person can change the cron: `04-LIVE-CLOCK-RUNBOOK.md`); nothing is deployed; Unslop was run once (15 Dec evening, before My approvals and the approval step existed), impeccable and the Vercel audit never, so the My approvals screen and the builder's approval step have had no design audit at all; the workflow panel is not embedded in the module screens; nobody except Claude has used the screens; the Gujarati text has not been read by a native reader; no cold review has run on Stage B.

## 2. People and language

The owner writes Gujarati and Hinglish. **Answer him in SIMPLE GUJARATI with a small real example.** Keep button and menu names in English. Say what is verified and what is not. Say your own mistakes plainly. List the decisions he must take as a short numbered list. **End every message to him with one line: status + a rough percent.** Code, commits, docs and PR text are English; the Gujarati report and guide are the exception.

## 3. Hard limits (without the owner's explicit word in the chat)

- **Never deploy. Never delete data. Never drop a table.** Never send e-mail, SMS or any message: notifications are in-app only, tests fake every sender.
- **db3 (`live`) is written only with the safeguards of `docs/agentic-crm/DB-RULES.md`** (read it): dry run, a `zz_probe_<change>` scratch table, a before-image, a tested undo, ONE migration file at a time with `php artisan migrate --path=<file>`, verify by SELECT, one row per change in `docs/agentic-crm/DB-CHANGELOG.md`. **Never a plain `php artisan migrate` on db3:** four migrations of other sessions are unrecorded there, and one of them (`drop_g2g_partners_table`) drops a table the owner is holding. Never apply another session's migration.
- Tests use sentinel organisations **99201 and 99202 on DEV only**, cleaned and scanned afterwards. Never touch 99001/99002 or any other id of 99000 or more.
- **Git:** no `git add -A`, no `git stash`, no `git reset --hard`, no `git clean`, no `git checkout -- <file>`, no plain `git commit` (it sweeps other sessions' staged lines into your commit), no force-push, no new branch. Branches are `Milan-2` and `milan1` only. Commit only your own files, by explicit path, through `_evidence/tools/commit_private2.py`.
- **Push and pull request** are allowed for FINISHED steps (the owner's standing order of 15 Dec: "do the remaining Stage B pieces yourself, then commit, push, create PRs"). Never force. Check `git log origin/Milan-2..HEAD` first: the branch is shared, so name other sessions' commits in the PR text. The owner merges. Never push unfinished work.
- **Other sessions own other things.** Process Builder (`App\Domain\Process`, Department Process, Add Process), Field Settings, Support Projects, Audit Log, Roles and Permissions, Communication, Task Management, the agentic CRM/GTM. Do not edit their files, stop their servers (Next on 3050, `artisan serve` on 8050 to 8072) or delete their locks. `git status` shows dozens of modified files that are not yours: leave them.
- Do not prepare CRM tasks. If you must touch a GTM/CRM file, first read `docs/agentic-crm/00-PROGRESS.md` and `SESSION-RULES.md` and log it there as they require.
- Never `npx` in `g2gv0`. Never `schedule:work` or a bare `schedule:run` on dev (it fires other sessions' tasks).
- **Do not mix the scopes.** The Support Projects effort has its own handover for Codex (`docs/support-projects/CODEX-HANDOVER.md`) with wider authority (the live database) that the owner gave for THAT effort only. It does not extend to this one: for Workflows and Schedules the limits above stand until the owner changes them in this chat.
- If your sandbox cannot run PHP, Node, Chromium, a database connection or create `D:\g2g-wpa1-work\phpunit.lock`, **stop and tell the owner which permission you need. Never pretend a test ran.**

## 4. The owner's design and development rules (keep verbatim in effect)

Real people use the frontend screens; they cannot see the backend, the database, the APIs or the business logic. **The visual design itself must tell them what to do.** The system must be easy to understand, visually intuitive, professional and suitable for everyday use. **Do not use long explanatory paragraphs to make up for a confusing interface.** Use the researched design skills (section 11), including **Unslop** (https://github.com/heydamir/unslop) wherever applicable, and follow the existing design system of `g2gv0` (its tokens and primitives: `Field`/`FormLayout`, `PageTabs`, `RecordDrawer`, `Notice`, `ChoicePicker`, the platform-services shell). Production-grade standards: **no temporary fixes, no unnecessary hard-coded configuration, no mock functionality, no duplicate implementations, no shortcuts.** The actual business process must work correctly through the frontend, the backend AND the database. No control that does nothing. Never mark anything done unless it is implemented AND verified.

## 5. The loop: every step, in this order. A step that skips a line is not finished

1. **Announce.** In the log: the step id, its goal in one sentence, the files you will touch, what could break.
2. **Read.** The files named in the card, then grep EVERY caller, reader and writer of what you will change (a gated read has more than one door; a column has more than one reader). Look at `git status` and `git log` of those paths: has another session changed them?
3. **Red.** Write the failing test (or failing check) FIRST. Run it. Show that it fails and **for the right reason** (not a typo). Save the output.
4. **Green.** The smallest change that makes it pass. No drive-by clean-up, no renames, no reformatting of lines you did not need to change.
5. **Break it on purpose.** Put the safeguard back to the dangerous state (a mutant, or a negative test) and show the suite going RED; restore; show it green. Where two checks protect one thing, break BOTH.
6. **Neighbours.** Run the suite of the area (commands in `02`).
7. **Reality.** If a person can see or trigger the change: real server, real token, real MariaDB; for screens real Chromium with assertions that THROW on mismatch (a loose regex can match stale text; a wait can be satisfied by a title before the sentence exists). Frontend, backend AND database must show the same truth.
8. **Review your own diff**, line by line, against section 6. Delete what you cannot justify.
9. **Commit** your files by explicit path (private index), with no mutation run going on. Then compare every committed blob with the working copy (`02`, section F).
10. **Log** in `00-PROGRESS.md` (section 10): evidence with tags, raw outputs saved under `_evidence/`, your own slips.
11. **Report** to the owner in Gujarati (section 9) and wait for his "next".

A step is DONE only when lines 3 to 10 each have evidence. If you cannot do a line (a tool is missing, the machine is busy), the step is **NOT DONE**: say which line and why. **One step card per turn. Do not combine cards. Do not jump ahead.**

**Evidence tags** (write one after every claim): `verified` = you ran it and saw the output; `read in source` = you read the code that actually runs; `inferred`; `unverified`; `agent-read` = another agent said so and you have not checked two of its claims. "All tests pass" without the pasted result line is `unverified`.

**Stop and ask when:** an unexpected test fails (even an "unrelated" one: find out why first); a file you must edit has another session's uncommitted changes; a command would write to live, delete data, drop a table or deploy; the card says OWNER GATE; you tried the same fix twice without success (write what you tried and saw); the plan looks wrong (write why, with evidence; never redesign silently).

## 6. Think like a senior engineer and system architect

**Before you write**
- Does an implementation already exist? Search the repo for the concept and extend it. Never a second engine, a second approval engine, a duplicate screen or a sidebar twin of an existing screen.
- Who can call this? Tenant isolation (`sub_institute_id` from the authenticated context, never from the client); rights through `MenuRight`, `RoleKey` and `SubjectAuthority` (never read `role_key` raw); every new endpoint is proven against four callers: own organisation, other organisation, no right, no token.
- What if it runs twice, runs at the same moment as itself, crashes in the middle, or the database blips? (UNIQUE keys, compare-and-set claims, leases: the engine already has them; use them.)
- Live is MariaDB 10.1: no JSON columns, no `SKIP LOCKED`; `INSERT IGNORE` truncates long values; `SHOW COLUMNS` on BOTH hosts before you rely on a column (a migration is not a schema).
- What does a person see when it fails? A plain sentence. Never a dead link, never a silent empty list that looks like "nothing to do".
- What old behaviour must not change? Pin it with a characterisation test BEFORE you touch the old code.
- How do I undo it? (`down()`, before-image, a switch.)

**Before you commit**
- Does the diff contain only what the card allows? A file another session owns? Debug output, TODO, commented-out code, a hard-coded id, host, URL or secret?
- Every new control calls a real endpoint; every new endpoint is gated; every string a person reads is plain.
- Did I run every command I am about to claim, and is the output saved?
- Is the log honest about what is NOT verified?

## 7. Decision rights

- **You decide alone:** implementation choices inside a card that follow `CONTRACT.md`; names; test design; the triage class of a finding; the order inside a card; the recommended default of a reversible decision (say so in the log).
- **You ask the owner** (one question, simple Gujarati, a real example, your recommendation, options A/B): business meaning (who may do what, when something expires, what happens to old data), anything irreversible, anything that changes what other people see on live, a shared primitive (for example `components/ui/sheet.tsx`), anything another session owns.
- **When the owner delegates** ("tu tari rite kari nakh"): decide, record why, show him afterwards. **Never guess what a one-word answer meant** ("haa"): write how you read it and say so.
- The decisions already taken are in section 11: do not reopen them.

## 8. The shared checkout

Other AI sessions work in the same folders, with the same git identity and the same index. Query `git status` ONE path at a time (a mixed pathspec once hid 21 untracked files). `git fetch origin` in BOTH repositories before comparing anything with `origin/main`. Commit through the private-index script only. A commit made while a mutation run is going on commits the mutant (this reached `main` once). Never start a server on a port you did not check; never stop a process you did not start.

## 9. Reporting to the owner (Gujarati, short, every turn)

```
**આજે શું થયું (Card N):** 2 થી 4 સરળ વાક્યો, એક સાચા ઉદાહરણ સાથે.
**સાબિતી:** કયા test ચાલ્યા, પરિણામની સંખ્યા સાથે; બ્રાઉઝરમાં ખરેખર શું જોયું.
**જે નથી થયું / મારી ભૂલ:** સીધું લખો.
**તમારે નક્કી કરવાનું:** 1) ... (મારી ભલામણ: ...)
**હવે પછી:** Card N+1
**સ્થિતિ:** એક લીટી, લગભગ NN%
```

## 10. Logging

- `00-PROGRESS.md`: one new numbered section per step, `14.16`, `14.17`, and so on. Template: Goal; Read; Red (test names + first failure line); Change (files, line count); Green (result line); Break-it (mutants N of N); Neighbours; Reality; Commit (sha + blob check); Not verified; Next. Tag every claim.
- New findings: the next `WS-` id in section 5 (root cause, fix, proof, status). Decisions: section 6. Database changes: section 8 and `docs/agentic-crm/DB-CHANGELOG.md`. Test log: section 9.
- Raw outputs under `_evidence/<kind>/` with the date in the file name; keep failed attempts too.
- What a person sees: `01-REPORT-GUJARATI.md` (next part 15) and `03-USER-GUIDE-GUJARATI.md` (next section 13), in simple Gujarati.
- Edit documents with an edit tool, never with a text-mode script that rewrites the whole file (Windows turns LF into CRLF and the diff shows every line changed).

## 11. Documents, decisions and skills

All under `docs/platform-services/workflows-schedules/` unless stated.
- `00-PROGRESS.md`: section 0 (rules), 2 (the 13 requirement sections and their status), 5 (findings), 6 (decisions), 14.10 to 14.15 (the last days).
- `HANDOVER-SAFE-STOP-workflows-schedules-2026-12-15.md`: sections 3 (working style), 4 (design rules), 15 (other sessions); the last paragraph (16 Dec update). `CONTRACT.md`: the architecture (section 16: approval step and inbox). `STAGE-B-PLAN.md`: section 9 (decisions). `04-LIVE-CLOCK-RUNBOOK.md`. `briefs/AGENT-RULES.md`. `docs/agentic-crm/DB-RULES.md` and `DB-CHANGELOG.md`.
- **Design skills** (plain markdown, read them as files): `C:\Users\MILAN\.claude\skills\unslop\SKILL.md` (and https://github.com/heydamir/unslop), `...\skills\impeccable\`, `...\skills\web-design-guidelines\`.
- **Decided: do not reopen.** One engine; a schedule is a trigger type of a workflow. The approval step keeps its question in the OLD table `g2g_platform_approval_steps` (no new table) and decides through `ApprovalEngine::recordDecision` unchanged. The old onboarding reactor `onboarding_launcher` STAYS. S3, S4 and S5 are closed without moving anything (`STAGE-B-PLAN.md` section 9). The GTM executor and its two e-mail actions never move. Department Process and Add Process belong to the Process Builder session. Automatic approve/reject is offered only while `G2G_PLATFORM_AUTO_DECIDE` is on. An unreadable approval chain gives ONE administrator step, never an ungated record. Personal workflows are off by default for non-administrators.
