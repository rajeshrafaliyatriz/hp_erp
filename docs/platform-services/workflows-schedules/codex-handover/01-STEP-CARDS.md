# Step cards: the remaining work, in order, one card per turn

**How to use.** Do exactly one card per turn, in this order. Run the loop of `00-READ-ME-FIRST.md` section 5 inside every card that changes something. A card is DONE only when every line of its **Gate** has evidence (command + real output) in `00-PROGRESS.md`; otherwise say NOT DONE and why. Tags: **AUTO** = proceed when the previous card's gate is met; **OWNER GATE** = ask first, build only after his answer; **BLOCKED** = cannot start yet, write that in the log and take the next card. Log sections start at `14.17` (`14.16` is Claude's handover entry); finding ids at `WS-084`; mutants `QR-106` / `FM-32`.

**Status 21 Dec 2026.** Cards 0 to 6 were done by Codex (18 Dec). Cards 7, 8 (the two Process moments only: the "Start a process" action is not built) and 9c were done by Claude (21 Dec, `00-PROGRESS.md` 14.28). Card 10 was done by a fresh agent (`_evidence/codex/cold-review-20261221.md`): no High finding, four fixed (WS-095 to WS-098), the rest registered (WS-088 to WS-094, WS-099). The Performance goal trigger exists (`14.29`). Still open: a real-browser pass of the host screens (the dev database takes no writes: WS-087), "Start a process", the open findings above, and the owner decisions of Card 9.

---

## Card 0: Orient and verify the state [AUTO; changes no code and no data]

**Goal.** Know the real state before touching anything, and prove your tools work in your sandbox.
**Read.** All of `00-READ-ME-FIRST.md`; `00-PROGRESS.md` 14.13 to 14.15; the handover's sections 3, 4, 15; the table of contents of `CONTRACT.md`.
**Do.**
1. In BOTH repositories: branch, `git log -5 --format='%h %s'`, `git fetch origin`, then `git status --short -- <path>` for ONE path at a time: hp_erp `app/Domain/Automation`, `tests/Feature/Automation`, `routes`, `config`, `docs/platform-services/workflows-schedules`; g2gv0 `components/domain/automation`, `lib/automation`, `app/platform-services`, `services/platform`. Write down which modified files are NOT yours.
2. `gh pr view 656` in hp_erp: merged or open? If merged, `git show origin/main:app/Services/Talent/OnboardingJourneyFactory.php | grep LOCK_SECONDS` must print `60`.
3. Does `D:\g2g-wpa1-work\phpunit.lock` exist; what listens on 8010, 3010, 3050 and 8050 to 8072 (look only, never stop).
4. Read-only database check: `_evidence/db/migration_parity_dev_vs_live.php`. Expected: nothing of this effort pending on db3; the unrecorded ones belong to other sessions.
5. Baselines (`02` A and B): back-end sets (expect 627 and 239 tests) and the S2 files (expect 61); front-end node tests with the exact command of `02` section B (expect 977 tests, all green, verified 16 Dec; the wider platform set is 1,173). Explain every difference from the expected numbers before Card 1.
6. Create `docs/platform-services/workflows-schedules/_evidence/codex/` for your outputs; write section 14.17 (the state, the raw numbers, the differences).
**Gate.** 14.16 holds the raw numbers with tags; every difference is explained; the Gujarati report gives the state in five lines and asks: is #656 merged, and has he decided anything since 16 Dec.
**Stop if.** A test cannot run in your sandbox; an unexpected red appears.

---

## Card 1: Triage the open findings [AUTO; read-only; the owner answers only the B items]

**Goal.** Separate small safe fixes from owner decisions and from other sessions' areas, so nothing is fixed in the wrong order.
**Read.** `00-PROGRESS.md` section 5 and every 14.x entry that names an id. Open ids: WS-001, 002, 003, 004, 010, 016, 030, 031, 040, 050, 060, 078, 079, 080, 081.
**Do.** For each id: (1) quote the register's claim and tag; (2) re-verify it with ONE read-only command (grep, a `READ ONLY` SELECT, or a test) and tag the result; say so if it is already fixed or obsolete; (3) classify: **A** small, safe, in our files (name the smallest fix and the failing test you would write); **B** needs the owner (business meaning, a server person, a shared primitive); **C** another session's area (Process Builder owns WS-040; GTM files follow `docs/agentic-crm` rules, so WS-030 and WS-031 are B or C).
**Output.** `_evidence/codex/triage-WS-open-findings.md`, one table: id | claim | evidence | tag | class | proposed fix or question. **Claude already wrote a first pass on 16 Dec (that file; `00-PROGRESS.md` 14.16). Your Card 1 is to re-check three rows of your own choice (one A, one B, one C) against the source, correct what you find, then ask the owner the B questions at the end of the file.**
**Gate.** Every row has evidence and a tag (no "probably"); no code changed; the Gujarati report asks the B questions as a numbered list, each with your recommendation (live clock, approval deadline and WS-081 first).

---

## Card 2: Fix ONE A-class finding [AUTO; repeat this card, one finding per turn, in the triage table's order]

**Do.** The whole loop (section 5), with the finding's own failing test first. **Gate.** The loop's gate; ONE commit per finding by explicit path; the finding's status updated in `00-PROGRESS.md` section 5; a new mutant for the safeguard you added.

---

## Card 3: Unslop pass on the My approvals screen [AUTO]

**Goal.** A person understands the screen from its design alone: no wall of text, no generic "AI-looking" patterns.
**Read.** `C:\Users\MILAN\.claude\skills\unslop\SKILL.md` (and https://github.com/heydamir/unslop); in g2gv0 `app/platform-services/my-approvals/page.tsx`, `components/domain/automation/approvals/ApprovalsInbox.tsx`, `lib/platform/approvals.ts` and their tests; `00-PROGRESS.md` 14.12 and 14.13 (how the list behaves: the 200-place merge rule, `older_unavailable`, read-only older items).
**Do.**
1. Seed sentinel data (`e2e_approval_db.php`, `older_items_fixture.php`; read their headers). Take BEFORE screenshots at 1440 and 390 px of: a list with questions and older items, the empty state, the `older_unavailable` notice, a decision with a reason. Save under `_evidence/design/unslop-my-approvals-before-*.png`.
2. Run the Unslop audit as the skill describes. Write each finding with severity, the screenshot, and the line of code. No finding without evidence.
3. Fix ONE finding at a time: a failing test or strict DOM assertion first, the change, green, an AFTER screenshot. **Do not change behaviour, rights or the API.** Use `g2gv0`'s primitives; add no explanatory paragraphs.
**Gate.** Before and after screenshots; the audit table (each finding fixed, or declined with a reason); node tests green with counts; scoped `tsc` 0, `eslint` 0, `dead-controls` 0; the front-end mutation script (new `FM-` ids) for any logic you changed; a strict Chromium pass at 1440 and 390 px; axe finds nothing inside the page's section; committed in g2gv0 on `milan1` by explicit path; section 14.xx written.

## Card 4: Unslop pass on the builder's approval step and the Talent step [AUTO]
Same procedure and gate as Card 3. Screens: the builder drawer with an `approval` step (the "Who decides" picker offers only the words the server accepts: `restrictWords`) and with the Talent step "Start onboarding for the new hire" (a step with nothing to fill in). Files: `components/domain/automation/builder/`. The three 16-px radio inputs inside 48-px label cards are fine; the 16-px drawer Close X is WS-081 (Card 9c, not yours to change here).

## Card 5: impeccable audit of the same screens [AUTO]
Read `C:\Users\MILAN\.claude\skills\impeccable\` and follow its `critique`, `audit` and `polish` procedures on My approvals and the builder (approval step, Talent step). Same evidence and gate as Card 3; new findings get `WS-` ids.

## Card 6: web-design-guidelines audit of the same screens [AUTO]
Read `C:\Users\MILAN\.claude\skills\web-design-guidelines\` (Vercel's Web Interface Guidelines) and audit the same screens file by file. Same evidence and gate as Card 3. Two moderate axe findings (nested banner and main landmarks) belong to the application shell, outside the section: record them, do not fix them.

---

## Card 7: Embed the workflow panel in the module screens [AUTO per module; one module per turn: 7a LMS, 7b HR, 7c Capability Intelligence, 7d Performance]

**Goal (the owner's requirement 4).** Inside the module's own screen a person sees and manages only that module's workflows; the module screens and the central screen use the same API and the same components.
**Read.** `CONTRACT.md` (module panels); `config/platform_services.php` (the six module rows and their keys); `packages/platform-services-core/src/registry.ts` (read only: it is a shared file, do not edit it without the owner's word); the central screen `app/platform-services/workflow/` and `components/domain/automation/`; the module's provider: `LmsProvider`, `HrmsProvider`, `CompetencyProvider` (Performance has none).
**Do, per module.**
1. Discovery, written into the log: the module key; its existing screen file; where the panel goes (a tab or section of THAT screen); the triggers and actions its provider offers; how the API filters by module (read the controller); what a person with only that module's right can and cannot do.
2. Red: (a) a test that the embedded panel asks for `module=<key>` and shows no other module's workflow; (b) a server-side negative matrix: own organisation, other organisation, no right, no token, and a viewer of this module cannot read or change another module's workflow.
3. Build by reusing the central components with the `module` prop. **No copy of components, no new sidebar item, no second screen.**
4. Reality: with a sentinel organisation create a workflow from the module screen, run it, see the run and its plain sentence; strict Chromium pass at 1440 and 390 px; axe; cleanup and a 0-row scan.
5. Write the person's guide section (Gujarati) and a report line.
**7d needs a provider first: OWNER GATE.** Ask which Performance events and actions he wants (propose three from `EventCatalogue`, each with a real example), then build `PerformanceProvider` as ONE class + tests + one line in `config/automation.php`, additive, with mutation proof.
**Gate.** The loop's gate + the negative matrix + the real browser + the guide section.

## Card 8: "Start a process" action [BLOCKED until the Process Builder session has committed `app/Domain/Process`]
`git log --oneline -3 -- app/Domain/Process`: empty means BLOCKED (write it in the log, take the next card). Otherwise read `docs/platform-services/process-builder/REQUEST-TO-WORKFLOWS-SESSION.md` and build `ProcessProvider` additively: an action to start a process and the triggers `process.run.completed` and `process.step.attention`. Tests, mutation proof, real stack. **Do not edit their files**; if you need something from them, write a request file in their folder and tell the owner.

---

## Card 9: The owner's decisions [OWNER GATE: ask each in simple Gujarati with a real example; build only after his answer]

| # | Question | Options | My recommendation | What you build after his answer |
|---|---|---|---|---|
| 9a | A person never answers an approval question: what happens? | A nothing (today); B a visible "Overdue" mark after N days and an in-app notice to the approver's manager; C an automatic decision | B, N = 3 per step, **no automatic decision** (automatic decisions are OFF by design) | A due rule in the approval step: engine + builder field + inbox mark; a migration only if a column is needed (DB-RULES) |
| 9b | Leave has 38 pending steps since 7 Sep. What now? | A leave them; B HR reviews them in My approvals; C close in bulk | B first; if C, a before-imaged, undoable script on dev, db3 only on his word | Nothing, or the script |
| 9c | WS-081: the Close X of every drawer is 16 px (shared `components/ui/sheet.tsx`) | A enlarge the clickable area to 40 px, same look; B leave | A | Change only that file; check three drawers at 390 px; node test; browser |
| 9d | The live clock exists but fires every 30 minutes (WS-083); the engine and the runbook expect every minute. Change it? | A the server person changes the cron to every minute (`* * * * *`, `04-LIVE-CLOCK-RUNBOOK.md`); B keep 30 minutes (schedules fire up to 30 minutes late, event-started runs wait up to 30 minutes) | A, unless 30 minutes was chosen on purpose for server load | After the change, `_evidence/db/live_clock_cadence.php` (read only) shows a tick per minute for 24 hours: only then call the clock live |
| 9e | Deploy of both repositories | The owner or his server person deploys; **you never deploy** | After #656 is merged; no plain `migrate` on db3 | A post-deploy smoke list: open `/platform-services/workflow` and My approvals as an administrator of a test organisation; the heartbeat keeps advancing |
| 9f | Roles created later do not get the My approvals door (HR manager, department head and reporting manager got View+Edit on 15 Dec) | A an administrator grants it per role; B add it to the standard-role seeding | A (B touches the Roles and Permissions session's seeding) | Only if B: coordinate with that session first |

---

## Card 10: Cold review [AUTO; needs a FRESH context]
Ask the owner to start a fresh chat (or any fresh reviewer) and give it ONLY Appendix A below. You do not review your own work. Then verify EACH finding in source before acting on it (a finding is `agent-read` until you do); correct wrong statements in the report; real defects become findings and go through Card 2. **Gate:** the review's raw output saved as `_evidence/codex/cold-review-<date>.md`; every finding has a verdict (confirmed or refuted, with evidence) and a status.

## Card 11: Final verification, documents, stop [AUTO]
1. The whole back-end suite in chunks by folder, the full front-end node tests, scoped `tsc`, `eslint`, `dead-controls` on all automation folders: save the result lines.
2. Route inventory: `git diff 323aee0b^ HEAD -- routes/platform.php routes/process.php` in hp_erp; list every new route with its middleware gate; none may be ungated. Save it under `_evidence/codex/`.
3. Requirement check: go through `00-PROGRESS.md` section 2 (the 13 requirement sections), update each row with evidence, and list plainly what is not met.
4. Update `01-REPORT-GUJARATI.md` and `03-USER-GUIDE-GUJARATI.md` for what changed; write a new dated `HANDOVER-*.md` in the shape of the old one; update the findings register.
5. Final Gujarati report: done, not done, decisions; then **STOP and wait for the owner's word before the next Platform Services menu.**

---

## Appendix A: the cold-review brief (give the reviewer this and nothing else)

```text
You are a hostile but fair reviewer with NO prior context. Review the Workflows and Schedules work of the G2G ERP against its requirements.
You get: (1) the requirements: docs/platform-services/workflows-schedules/00-PROGRESS.md sections 0 and 2; (2) the code:
  hp_erp:  git diff 323aee0b^ HEAD -- app/Domain/Automation app/Http/Controllers/Platform app/Services/Talent app/Services/Events routes/platform.php config/automation.php database/migrations tests
  g2gv0:   git diff $(git log --reverse --format=%h -- lib/automation | head -1)^ HEAD -- components/domain/automation lib/automation app/platform-services services/platform
Do not trust any document's claim of "verified": read the code. For each requirement say met / partly / not met, with file:line.
Then list defects: tenant leaks; missing rights checks (own organisation, other organisation, no right, no token); paths that run a job twice or lose a run;
MariaDB 10.1 incompatibilities (JSON columns, SKIP LOCKED); controls that do nothing; mock or hard-coded values; screens that cannot tell a person what to do;
tests that cannot fail. Every finding: severity, file:line, and a concrete failing scenario (input, then wrong result).
No praise, no style remarks, no finding you cannot ground in a line.
```
