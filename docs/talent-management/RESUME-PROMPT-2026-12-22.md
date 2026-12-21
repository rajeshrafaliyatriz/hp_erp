# Resume prompt for 22 Dec 2026 (copy everything between the lines into a fresh Claude Code session in `C:\Users\MILAN\Downloads\hp_erp`)

---

Continue the **Talent Management** build for g2gv0 (Next/React, branch `milan1`) and hp_erp (Laravel, branch `Milan-2`). You have no memory of the previous session, so read before you act, in this order:

1. `docs/talent-management/HANDOVER-talent-2026-12-21.md` (everything: what I decided, what is done, what is NOT verified, traps, the exact resume point).
2. `docs/talent-management/TALENT-MANAGEMENT-PROGRESS.md`, section "EMPLOYEE'S OWN TALENT SCREENS" and the "BUILD ORDER" at the end; `docs/talent-management/EMPLOYEE-SCREENS-CONTRACT.md`.
3. Your auto-memory entries `g2g-talent-employee-screens-dec2026` and `g2g-talent-session2-dec2026`, and the rule files they link (`feedback-parallel-tracks-with-a-contract`, `g2g-rights-table-traps`, `g2g-menu-hide-wipes-rights`, `g2g-migration-is-not-a-schema`, `feedback-shared-index-private-commit`, `feedback-progress-percent`, `g2g-no-agents-start-agents`).

**State in one paragraph.** Build-order item 1 (the Employee's own Talent screens: My Talent, My onboarding, My exit, Internal jobs, My performance / compensation, backed by `/api/me/talent/*`) is finished, browser-verified on a local database clone, committed and pushed (hp_erp `19f871d6a`, g2gv0 `900870da`; open PRs hp_erp #660 and g2gv0 #460; I merge, nothing is deployed). The Employee profile's Recruitment and Administration menu rights were already removed on dev and live (before-images saved). Decisions: D1 the n8n webhook stays removed; D3 login/employee record stays at offer ACCEPTANCE (final, do not change); D4 done; D5 applied; D6 keep the legacy Hired rows.

**What I want today, in my order:** (a) first, quickly close the security leftovers listed in section 4 of the handover (`/api/performance/filters` and `/api/mobility/filters` hand an Employee the whole tenant's names and employee numbers; `current_incumbent` and calibration fields are sent to an Employee); (b) then **item 2 Offer templates** (Administration > Templates, placeholders merged into the offer letter, safe HTML, preview, the existing `offer_letter2` view as default; check `talent_offers.template_id` with SHOW COLUMNS on dev AND live first); (c) then **item 3 Bulk actions** (assign recruiter, send e-mail through MailSender/MailGate with an audit row and per-candidate result, tags); (d) then **item 4** unhide the Performance and Compensation menu rows 49/50 with the right rights; (e) then **item 5** public-application auto-screening (tenant AI policy switch, candidate consent, cost cap, human review, retention from the official DPDP Rules 2025 text). Production-ready and fast.

**How to work (same as yesterday):**
- Evidence first: raw rows and the controller source, not route comments or summaries. A migration is not a schema: SHOW COLUMNS on dev (202.47.117.220) and live (128.199.17.97, the deployed production DB; MariaDB 10.1, no JSON columns, no plain `migrate` on it: use `--path`). Never write to live without a dry run, a before-image and one transaction.
- Each slice = backend + screen + tests + a mutation check with a VALID mutant + a real-browser run (Playwright, `http://localhost:3000`, local clone MariaDB on 127.0.0.1:3307, recipe in `docs/talent-management/_evidence/RUN-THE-E2E.md`; mint sessions with `mint_session.php`, edit its `$out` folder to your own scratchpad first).
- Use at most 3 agents, none of which may start agents, no worktree isolation. Write one contract file first, give each track disjoint files, and review every track yourself (re-run their tests, read their output against the real rows). Run a cold reviewer before committing a milestone.
- Commit only explicit paths through `docs/talent-management/_evidence/e2e/commit_private.py` (other sessions share the git index and have unpushed commits). Push only fast-forward after `git fetch`, never force, never create branches (only `Milan-2` and `milan1`).
- **Never write my passwords anywhere** (they were given in chat only). If you need a browser login, ask me for the admin (`scholarclone@gmail.com`) and employee (`milanbaldaniya29@gmail.com`) passwords in the first message, pass them only through the environment of one command (`LOGIN_EMAIL=... LOGIN_PW=... node ...`), and mask `"token":"..."` in anything you log. Never send a real e-mail or SMS; never press Test/Send on existing screens.
- Do not kill a process on port 3000 (another session may own it). Do not touch other sessions' uncommitted files.
- Design: Unslop (plain sentences, no uppercase-tracked labels, no icon tiles or gradients, the product DatePicker, selectors instead of free text for known lists, real empty and error states, no raw ids on screen).
- Answer me in simple Gujarati. Business decisions: explain simply with an example and a recommendation, and ask only when the answer changes what you do. End every message with ONE line: status + rough percent.
- Update the progress doc after each slice (tag claims verified / read / inferred / unverified) and the memory entry `g2g-talent-employee-screens-dec2026`.

Start by telling me in three lines what you read and what you will do first.

---
