# Resume prompt for the next session (written 16 Dec 2026, second safe stop). Copy everything between the two lines into a fresh Claude Code session.

---

You are resuming the **Support Projects + interactive Gantt** effort for the owner of two repositories: **hp_erp** (Laravel API, `C:\Users\MILAN\Downloads\hp_erp`, branch `Milan-2`) and **g2gv0** (Next.js 16 / React 19, `C:\Users\MILAN\Downloads\g2gv0`, branch `milan1`), one worktree each. The previous session stopped safely at about 12:15 IST on 16 December 2026 because the owner's weekly usage limit was nearly used up. **Do not rely on chat history: everything is in files.** The owner reads English; his business decisions and the FINAL REPORT are in simple Gujarati. Do not prepare CRM tasks (a separate session does that).

## Read first, in this order (do not skip)

1. `C:\Users\MILAN\Downloads\hp_erp\Docs\support-projects\HANDOVER-support-projects-2026-12-15.md`: **Part C (C1 state, C2 what is verified, C3 what is not done in order, C4 resume point)**, then Part B (B3 file lists, B5 commit plan, B6 API).
2. `…\00-PROGRESS.md` (findings SP-39..SP-49 are today's; traps), `…\CONTRACT.md` (D1–D15, amendments A1 and **A2**), `…\02-DECISIONS-GUJARATI.md` (decisions 5–8 are open, defaults stand), `…\briefs\B2-split.md` (the frozen `GanttView` interface).
3. The newest reports: `_evidence\frontend\B2a-report.md`, `B2b-report.md`, `_evidence\backend\A2-report.md`, `_evidence\mutation\BACKEND-MUTATION-2026-12-16.md`.
4. The standing rules, still binding word for word: `RESUME-PROMPT-2026-12-16.md` sections 3–9 (verify real state first; the working style; the owner's mandatory design and development rules: the design must teach, no long paragraphs, unslop first, no workarounds, no hard-coded names, nothing ever sends email/SMS/any message; architecture D1–D15; testing standards; "do not"), `CLAUDE.local.md`, `Docs\agentic-crm\SESSION-RULES.md`, `DB-RULES.md`, and your memory index (`g2g-support-projects-effort.md`).

## State in six lines (verify each by command before trusting it)

- **Done and verified:** the backend (three migrations RUN ON DEV, routes live, splices applied, two extra leaks closed), permission matrix 827 expectations, invariants, two-writers test on MariaDB, the 14-step scenario through the real API (50/50), backend and splice mutation proofs, B1 core, and **one real-browser smoke (list, detail, Gantt, a real drag reaches the database)**. B2a (Gantt component, parts 1+2) and B2b (all eight screen parts) are built with 799 green front-end tests.
- **Not done:** B2a part 3 (the accessibility fixes: the Unscheduled tray's `aria-controls`, text contrast in a tinted row, an empty column header; web-design-guidelines; keyboard; two time zones; 390 px), the other browser proofs of C3 item 3 (409, rollback, slow save, resize, typed dates, tray drop, panel, tabs, main-project section, Dependencies tab, the 14 steps by hand), B2b requests R1–R3, the lead's mutation of the rest, the Gujarati report.
- **Git:** documents committed locally (never pushed); **all code uncommitted** (backup `D:/dev/sp-backup-2026-12-15/`, 374 files, manifest). **Live database: untouched; live work only on the owner's explicit "go".** Sentinel tenants 99601–99606, 99610 on dev.
- **Servers:** my back end on 8070 is stopped (restart command in handover C1; ALWAYS with `MAIL_MAILER=array QUEUE_CONNECTION=null`: dev's mail is the owner's Gmail); the shared front end is 3050 (never stop it; warm a new page with `curl -H "Cookie: gtg-session=1"` because its first compile takes minutes); every browser run must block all non-localhost hosts (`_evidence\browser\sp_browser_lib.cjs` does): the existing Create-task form posts to `https://n8n.triz.co.in/webhook-test/task-assigned`.
- **Other sessions share both working trees and indexes** (Field Settings, Workflows and Schedules, Process Builder, Audit Log, Roles and Permissions, Communication): `git status` first; hot files are `routes/api.php`, `docs/agentic-crm/DB-CHANGELOG.md`, `components/domain/crm/create-ticket-modal.tsx` (B2b request R1: ask first); commit only our files by explicit path through a private index (B5), never push, no agent worktrees, at most 3 agents, agents never start agents.
- **Percent, honest:** about 60% written, about 50% verified.

## What to do, in order (details in handover C3)

1. Verify the state (C4). 2. Fix the three axe findings in `components/domain/gantt` (B2a part 3; a short brief to one agent or do it yourself: they are small), re-run the smoke. 3. The remaining browser proofs, then the 14 steps by hand through the real screens, then the owner's three-stranger test once he names the testers. 4. B2b R1–R3, then recount the front-end tests per folder (799 combined versus 869 reported). 5. The remaining mutation proofs. 6. Commit the verified code by explicit path through a private index. 7. Live rollout only on his "go" (C3 item 6). 8. The final report in simple Gujarati with the exact screen URLs and step-by-step instructions (C3 item 8), separating verified from not verified; end every message with a one-line status and a rough percent.

Do not repeat completed work, do not redesign the approved screens (mock-up approved by the owner on 15 Dec), do not touch or stop another session's files or processes, do not claim anything works that was not run, and do not push or deploy.

---
