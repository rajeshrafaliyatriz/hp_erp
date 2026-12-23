# Organisation Management: progress

**Read this file first after any compaction or new session.** Then, in this order: `PROMPT-V2-APPROVED.md` (the rules this build follows), `_original/TASK-AS-PASTED.md` (the owner's 14 points, word for word), `PLAN-APPROVED-2026-12-23.md` (evidence and Appendix A), then the newest line of the log at the bottom.

Update this file after every step. A point is DONE only with its proof beside it.

## Where things are (23 Dec 2026)

| | hp_erp (backend, Laravel 12) | g2gv0 (frontend, Next.js 16) |
|---|---|---|
| Folder | `d:\Vivek Work\laravel\hp_erp` | `d:\Vivek Work\next\g2gv0` |
| Branch to commit and push | `Milan-2` | `milan1` (created locally on 23 Dec from `origin/milan1`, then `origin/main` merged: `e17a082c`) |
| PR target | `main` | `main` |
| Compare link | https://github.com/rajeshrafaliyatriz/hp_erp/compare/main...Milan-2 | https://github.com/zeeltank/g2gv0/compare/main...milan1 |
| Start of this build | `255c63a9` (= `origin/Milan-2`) | `e17a082c` |
| Commits of this build | none yet | none yet |

Never merge, never deploy, never force-push. Milan also pushes to both branches: `git fetch` before every commit and push.

## The 14 points

Status words: NOT STARTED, IN PROGRESS, BUILT (code written, not yet checked), DONE (checked, proof in the last column).

| # | Point | Status | Proof (command and file in `_evidence/`) |
|---|---|---|---|
| 1 | Address tab: searchable Country, State, City, PIN, reusing Sales geography | NOT STARTED | |
| 2 | Employee Details drawer: full-size, every tab and sub-tab reviewed | NOT STARTED | |
| 3 | Attendance: one section (sub-tab and tab merged), from HRIT | NOT STARTED | |
| 4 | Upload Documents: Document Library, no second store | NOT STARTED | |
| 5 | "Job Role Skill" becomes "Skills"; old KABA structure out; competency and KASBA mappings kept | NOT STARTED | |
| 6 | Job Role Tasks: Job Role, Critical Work Function, Responsibility, Task, shown as a hierarchy | NOT STARTED | |
| 7 | Level of Responsibility: investigated, redesigned, add/edit/delete for authorised users | NOT STARTED | |
| 8 | Competencies and Capability Progress: one section | NOT STARTED | |
| 9 | Certificates: root cause, Document Library and certification system | NOT STARTED | |
| 10 | Transfer History and History: one list from the Audit Log and business records | NOT STARTED | |
| 11 | Reporting Method (dropdown) and Reporting Manager wired in | NOT STARTED | |
| 12 | Emergency contacts (name, relationship, country code and number; add, edit, remove) and the label and spelling review | NOT STARTED | |
| 13 | Sister companies: edit and delete | NOT STARTED | |
| 14 | Structure Preview removed from Organisation Profile | NOT STARTED | |
| W | Word notes outside the 14: Guided Setup (done by Milan, 22 Dec), one-page set-up (done), sidebar order (owner: organise Organisation Management in the right order, `tblmenumaster_g2g`) | NOT STARTED | |

## Decisions already made by the owner (23 Dec 2026)

1. Guided Setup and the one-page Organisation set-up are already done. Only confirm nothing of them still shows.
2. Sidebar: put Organisation Management in the order the build judges best, in `tblmenumaster_g2g`, the same sub-menu look as Sales.
3. Migrations and menu rows may be applied to dev and live, with safeguards, one file at a time, each only after the owner names it in chat. Nothing has been applied.
4. Push both branches and give the two compare links. Never merge, never deploy.
5. Three agents at most at once.

## Owner questions still open

- (First message) A read-only dev database login, only through the environment of one command. Without it the clone and all row counts are marked unverified.
- (After Phase 1) PIN data, "multiple responsibilities", Level of Responsibility meaning and who edits it, what Reporting method changes, where emergency-contact relationships live.

## Findings (OM-nnn: cause, fix, proof)

None yet.

## Files changed by this build (the declared list; grows)

None yet. Docs created: this folder.

## Agents

None running.

## Log (newest first)

| When | Done | Next |
|---|---|---|
| 23 Dec 2026 | Phase 0 started. Paste, approved prompt and approved plan saved in this folder. `Milan-2` fast-forwarded to `255c63a9` (6 new Talent and Releases commits by others; none touch the employee drawer or the Organisation screens). `milan1` created in g2gv0 and merged with `origin/main` cleanly. | Design skills install, 12 screenshots and the note-to-point matrix, first message to the owner, then Phase 1. |
