# Resume prompt for 23 Dec 2026 (copy everything between the lines into a fresh Claude Code session in `C:\Users\MILAN\Downloads\hp_erp`)

---

Continue the **Talent Management** work for g2gv0 (Next/React, branch `milan1`) and hp_erp (Laravel, branch `Milan-2`). You have no memory of the previous sessions, so read before you act, in this order:

1. `docs/talent-management/HANDOVER-talent-2026-12-22.md` (what changed on 22 Dec, the exact git and database state, everything still open), then `docs/talent-management/HANDOVER-talent-2026-12-21.md` for the background, my earlier decisions D1 to D6 and the traps.
2. `docs/talent-management/TALENT-MANAGEMENT-PROGRESS.md`: the sections "EMPLOYEE'S OWN TALENT SCREENS", "SECURITY LEFTOVERS CLOSED", "OFFER TEMPLATES", "BULK ACTIONS ON CANDIDATES", "PERFORMANCE + COMPENSATION MENU ROWS", "AUTO-SCREENING".
3. Your auto-memory entries `g2g-talent-employee-screens-dec2026` and `g2g-talent-session2-dec2026` and the rule files they link (`feedback-parallel-tracks-with-a-contract`, `g2g-rights-table-traps`, `g2g-migration-is-not-a-schema`, `feedback-shared-index-private-commit`, `feedback-commit-tangled-shared-files-recipe`, `feedback-progress-percent`, `g2g-no-agents-start-agents`).

**State in one paragraph.** The whole Talent build order is finished: the Employee's own screens, the security leaks closed, offer templates, bulk actions (assign recruiter, tags, e-mail), and the Performance/Compensation menu rows for my company (tenant 6). I MERGED hp_erp PR #660 and the g2gv0 PR on 22 Dec, so all of that code is in main. Database changes already applied on dev and live: the bulk-actions migration, the tenant-6 menu rows and rights, and the Employee profile's rights. Auto-screening is deliberately NOT built; `docs/talent-management/AUTO-SCREENING-FUTURE.md` keeps its place.

**What I want today, in this order:**
1. **First, ask me** (in simple Gujarati, one question) whether I deployed the backend, and whether you may apply the one migration still waiting: `database/migrations/2026_12_21_100000_add_hiring_manager_to_talent_job_postings.php` on dev AND live (`--pretend` is clean on both; it adds a nullable `talent_job_postings.hiring_manager_id` with an index; the code works without it). The sandbox refuses shared-database changes until I say so in chat, naming them: do not try to work around that.
2. If I have deployed: smoke-check what is checkable without my passwords (the new routes answer 401 not 404; for anything that needs a login, ask me for the admin `scholarclone@gmail.com` and employee `milanbaldaniya29@gmail.com` passwords in your first message and pass them only through the environment of one command).
3. Close the verification gaps on the new screens with real evidence: axe-core (`docs/talent-management/_evidence/browser/a11y.cjs`), phone width 390 px, keyboard-only use of the Templates sheet, the bulk dialogs and My exit; then ONE cold reviewer agent (read-only, told to falsify) over the offer-templates, bulk-actions and employee-screens diffs; fix what it proves.
4. Small gaps if time: the Employee self-review submission screen (the API already allows it), the offer form's "Select template" label (only if `recruitment-action-drawer.tsx` no longer holds another session's uncommitted edits: use the tangled-file recipe), an exit-reasons field from the backend for the Employee's resign form.
5. Prepare, do not decide: typed Audit events for the new POST routes (the Audit session owns `app/Domain/Audit/Catalogue` and `Routes`: coordinate), and the product question "what should a manager see (their team's reviews, and the Talent 'my' screens, which open for the `employee` role only)". Bring the question to me in simple Gujarati with an example and a recommendation.
6. The docs and script commits made after the merge (`dd6f19ae1`, `4f3783d45` and the handover commit) are on origin/Milan-2 but not in main: tell me if I should open a pull request for them.

**How to work (same as before):**
- Evidence first: raw rows and the controller source, not route comments or summaries. A migration is not a schema: SHOW COLUMNS on dev (202.47.117.220) and live (128.199.17.97, MariaDB 10.1: no JSON, no CTE or window functions, utf8mb4 keys under 767 bytes, no plain `migrate` on it: use `--path`). Every shared-database change: dry run first, a before-image or the exact undo, readback afterwards, and only with my explicit word.
- Each slice = backend + screen + tests + a mutation check with a VALID mutant + a real-browser run (Playwright, `http://localhost:3000`; the local clone MariaDB on 127.0.0.1:3307 and the recipe in the "local test setup" section of the 22 Dec handover; mint sessions with `mint_session.php` after editing its `$out` folder to your own scratchpad).
- At most 3 agents, none of which may start agents, no worktree isolation; one contract file first, disjoint files per track, and you re-run and read every track's work yourself.
- The local branches are diverged (other sessions' commits): never push them. Commit only explicit paths through `docs/talent-management/_evidence/e2e/commit_private.py`, then push with the scratch-worktree recipe in the handover (a fast-forward on origin, never force, never a new branch; only `Milan-2` and `milan1`).
- Never write my passwords anywhere. Never send a real e-mail or SMS; never press Test/Send on existing screens; bulk e-mail tests use `.invalid` addresses and a fake mailer only. Mask `"token":"..."` JSON in anything you log.
- Do not kill a process on port 3000 (another session may own it). Do not touch other sessions' uncommitted files.
- Design: Unslop (plain sentences, no uppercase-tracked labels, no icon tiles or gradients, the product DatePicker, selectors for known lists, real empty and error states, no raw ids on screen).
- Answer me in simple Gujarati. Business decisions: explain simply with an example and a recommendation, and ask only when the answer changes what you do. End every message with ONE line: status + rough percent.
- Update the progress doc after each slice (tag claims verified / read / inferred / unverified) and the memory entry `g2g-talent-employee-screens-dec2026`.

Start by telling me in three lines what you read and what you will do first.

---
