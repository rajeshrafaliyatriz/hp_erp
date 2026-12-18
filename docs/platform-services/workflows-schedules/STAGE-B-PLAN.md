# Stage B plan: moving the old engines onto the new one (written 15 Dec 2026 night)

**Status at the end of 15 Dec (late night) [updated; the first version of this line said "PLAN ONLY"]:**
- **DONE, additions only (no old engine's behaviour changed):** S0 (golden masters / characterisation tests of both old approval engines), S1 (the `approval` step and the inbox), and **S6-lite**: the inbox also LISTS what waits in the older engines (leave, offers, requisitions, attendance corrections ...), read only, each with a link to the screen that decides it, behind the leave module's own gate for leave and attendance (`00-PROGRESS.md` 14.11 to 14.13).
- **DONE on the owner's explicit word:** the dead Talent workflow tables were dropped (dev and db3, 14.12); WS-021 and the automatic-decision switch were decided and built (14.12), which removes the "WS-021 policy first" blocker of S3.
- **NOT started, each needs the owner's word or a decision (section 6):** S2 (Talent onboarding launcher), S3 (the 7 `ApprovalEngine` points behind switches), S4 (Agentic), S5 (Competency), S6 proper (leave's 38 stuck steps: no decision yet; nothing about them was changed), G1 to G3 (GTM), P (Process Builder session).
- The rest of this file is the ORIGINAL plan of the night and is kept as written.

**Original status line:** PLAN ONLY. The owner said "haa" to Stage B on 15 Dec; the rule he set is "plan first". This plan waits for his word on section 6 before any code.

**Where the facts come from:** three read-only inventory agents (SB-A, SB-B, SB-C). Their reports are agent-read. I checked eight of their claims myself in source (section 7); the rest keep the tag `agent-read`. File references are theirs unless marked [checked].

## 1. What each old thing really is

| Thing | What it really is | Live data (measured 14 Dec, not re-queried) | Verdict |
|---|---|---|---|
| Talent "workflows" tables (`talent_workflows`, `_stages`, `_approvers`) | A dead catalogue: nothing writes or runs it; only a seeder (referenced by nothing) filled it; the controller's own note calls it dead [checked] | 8 / 5 / 3 rows | **Retire, do not move** (stop reading; dropping tables needs the owner's word) |
| Talent onboarding launcher (`employee.hired` to a journey) | The one live, event-driven Talent flow; idempotent on `offer_id`; sends no message (`OnboardingLauncher.php:53-71`) | journeys exist | **Move** (one new action `talent.start_onboarding`) |
| The 7 `ApprovalEngine` points (requisition, offer, attendance regularisation, exit clearance, transfer, mapping review, task execution) | An approval engine; an unreadable chain lets the record pass with no approval (WS-021) [checked `ApprovalEngine.php:85-116`]; the offer approval emails the candidate behind `MailGate` | step table 0 rows; 3 chains (2 active for leave, 1 draft offer) | **Move, after the `approval` step exists** |
| Leave approval | A SECOND copy of the same design with its own step table; an unreadable chain falls back to the leave settings chain, so leave is never ungated [checked `LeaveApprovalWorkflow.php:221-255`]; only a list filter `awaiting_me=1`, no inbox | **41 steps, 38 pending since 7 Sep**; `leave:escalate` is HELD | **Move last, read adapter only; never rewrite the 41 rows** |
| Competency approvals | A state machine written onto live records (`competency.approve_status`, framework status); three overlapping paths (queue, mapping reviews, the platform chain); other screens read the gate | 5 rows dev, 4 live | **Nearly nothing maps; last, or never** |
| Agentic workflows | A tracker: Run only inserts rows; people type "Complete" or "Fail" by hand; `instruction` is never run [checked `WorkflowController.php:374-422`] | 1 workflow, 3 steps, 0 runs | **Owner's call: keep as tracker or retire** |
| Department Process (HR) and Add Process | The Process Builder session is turning both into ONE engine `App\Domain\Process`; it asked Workflows only for a "Start a process" action and two trigger events [checked `process-builder/REQUEST-TO-WORKFLOWS-SESSION.md`] | 8 processes / 1 run; 3 / 4 / 0 | **Do not move.** Add only what they asked for, after they commit |
| GTM workflows | The CRM automation engine: 33 triggers, 24 actions, own clock `gtm:tick`, own rules (`docs/agentic-crm/SESSION-RULES.md`). `email_quote` and `start_lead_followup` CAN send real email when `CRM_EMAIL_SENDING_ENABLED` is on (default off) [checked `WorkflowActions.php:502-531`, `config/crm.php:19`]; the code comments saying "never sends email" are false then | 0 (db3, 26 Nov) / 22 dev, recount needed | **Do not move the executor.** Catalogue and list adapter only |

## 2. The key finding: five of the eight things wait on one missing piece

The approval engines (both copies), Competency, Agentic's "Complete/Fail" and a human step in a process all need the same thing the new engine lacks: **an `approval` (human-wait) step and an inbox of what is waiting for me** (open item O-A in `CONTRACT.md`, decision D8). Today there is no inbox anywhere: every domain shows its own pending items on its own screen (SB-B). So the first real work of Stage B is to build it as an ADDITION, without editing `ApprovalEngine` or `LeaveApprovalWorkflow`.

Smallest design (SB-B, inferred, to be proved by tests): a step `{type: "approval", params: {title, approvers: [...]}}` using the chain vocabulary; it writes rows to `g2g_platform_approval_steps` with `subject_type = 'automation_run'`; the run goes `waiting` with a short `wake_at` re-check; a decision calls `ApprovalEngine::recordDecision` unchanged and wakes the run; `approvals:escalate` is reused unchanged; one read-only inbox endpoint over both step tables with an `open_url` per row (in-place approve and reject only for automation rows; domain rows keep deciding in their own controllers because their side effects, like the offer email, live there). What cannot be kept: decisions inside the web request (the clock ticks once a minute), `approved_lwp`, the leave settings fallback, conditions (approvals keep their own evaluator), the old void behaviour. Remind and escalate would send in-app notices, which the old code never did: that is NEW behaviour, not preserved behaviour.

## 3. Proposed order (each step is its own small piece, tested, then committed by explicit path)

| Step | What | Touches old engines? | Needs the owner first |
|---|---|---|---|
| **S0** | Record golden masters (section 5) for everything that will be touched, on a scratch organisation with the clock frozen. Add decision-path tests for both approval engines (SB-B found none). | no | no |
| **S1** | Build the `approval` step and the read-only inbox as an addition. | no | no |
| **S2** | Talent onboarding launcher: a Talent provider with `talent.start_onboarding`; remove the old `onboarding_launcher` reactor in the same change (both would react to `employee.hired`; the factory is idempotent, so a double fire is harmless). One thing to check first: whether the action can see the event's `offer_id` (unverified). | yes, one reactor | no |
| **S3** | The 7 `ApprovalEngine` points: make `ApprovalEngine` a facade over the new step, point by point, each behind a switch. Zero live rows to migrate. | yes | **WS-021 policy first** |
| **S4** | Agentic: decide first (keep as a tracker, or rebuild on the human-completion step). | maybe | **yes** |
| **S5** | Competency approvals: only after S1, and only if the owner wants it; needs rules the engine lacks (self-approval off, a mandatory reason, the 409 count check, rejected goes back to draft). | yes | **yes** |
| **S6** | Leave: LAST, a read adapter only (the inbox lists its steps); leave the 41 rows, the `leave.*` events and the held `leave:escalate` alone. | no (read only) | **the 38 stuck steps need a decision** |
| **G1** to **G3** | GTM: (G1) a golden-master harness on the current engine; (G2) the read-only `crm` catalogue and a list adapter (the contract's own plan); (G3) later, only the in-product actions (notes, tasks, status, assign, next step, log activity), and only after approval states exist. | no until G3 | confirm "never move the email actions" |
| **P** | Process Builder: nothing, except to provide the "Start a process" action and the `process.run.completed` and `process.step.attention` triggers once that session commits. | no | no |

## 4. What is NOT to be moved (written down so nobody does it by accident)

`email_quote` and `start_lead_followup`; `gtm:tick` (sendDue, follow-ups, stale-send recovery, snapshots, sweeps); `GtmWorkflowRunner` and its delivery consumer `gtm_workflow_runner` (re-pointing it could redeliver history); the consequential and approval logic of GTM until the new engine has approval states; every old run and step table (they are history); Department Process and Add Process; the 41 leave steps; `TalentWorkflowsSeeder` (it truncates: never run it).

## 5. Golden masters, per engine (record BEFORE, compare AFTER; fixed fixture, clock frozen, sending faked)

- **Talent launcher:** replay one `employee.hired` with an `offer_id` on a scratch organisation: the journey row, 7 stage rows, the template tasks with due dates, the `onboarding.journey_started` event, the delivery row; a second replay creates nothing; one without `offer_id` gives a `skipped` delivery.
- **Approval engines:** all 41 leave step rows with their leave status; `g2g_platform_approval_steps` stays 0; the 3 chains and 3 versions; counts of `leave.*` and `platform.approval.chain_voided` events and their notices; `leave:escalate --dry-run` and `approvals:escalate --dry-run` (both roll back); the JSON of the points and simulate endpoints; fixtures per path (settings-only, 2-step, conditional chain, send back, reject, bulk, escalate, remind, and the five void causes).
- **Competency:** the 5 queue rows with the matching record columns; the activity-log rows and the two event types; the list JSON per status; the sequences submit then approve, reject without a reason (422), self-approve with the switch off (403), bulk, approve-existing with a changed count (409); the tests `ApprovalDecisionTest`, `ApprovalExistingTest`, `CompetencyRouteGateInventoryTest`.
- **Agentic:** rows of the five tables and the JSON of the list and detail; on a scratch organisation a 3-step workflow in both modes (complete in order; fail step 2 gives run `error`).
- **GTM:** one event per trigger family with sending OFF and mail faked: runs (status, attempts, trace), steps, the events the actions write, delivery rows, `crm_emails` stays Queued, tasks and notes created, `retryDue` with its 10/60/240 backoff, and a hash of the catalogue (33 triggers, 24 actions).

## 6. What the owner must decide before the step that needs it

1. **Approve the order above** (S0, S1 can start on this word alone; both are additions).
2. **WS-021** (before S3): hold the request and tell the administrators (recommended), pass it through (today), or use a default approver. Only the 7 `ApprovalEngine` points are affected.
3. **Agentic** (before S4): keep it as a tracker, rebuild it on the human-completion step, or retire it.
4. **Leave's 38 steps pending since 7 Sep** (before S6): somebody has to decide what happens to them; `leave:escalate` is held for exactly this reason.
5. **GTM:** confirm that the executor and the email actions never move.
6. **Talent's dead tables:** stop reading them now; drop them later only on his word.
7. **Department Process and Add Process:** confirm they are left to the Process Builder session.

## 7. What I checked myself in source (eight claims, all held)

`ApprovalEngine::chainFor` returns an empty chain for an unreadable chain (`:85-116`); `LeaveApprovalWorkflow` falls back to the settings chain (`:221-255`); `approvals:escalate` is not on the default hold list while `leave.escalate` is (`routes/console.php:296-330`, `config/platform_services.php:44`); the Talent workflow tables have no writer and the seeder is referenced by nothing; Agentic `run()` only inserts rows; `email_quote` ends in `CrmEmailQueue::deliver`, which sends only when `crm.email_sending_enabled` is true, default false; `start_lead_followup` calls `LeadFollowUp::start`; the Process Builder session's request asks Workflows only for a "Start a process" action and two trigger events. Not re-checked: row counts (taken from the 14 Dec measurement files), the 33 and 24 counts of GTM, the exact line numbers not named above, and whether any test exercises the decision endpoints. The full agent reports are not saved word for word; this plan keeps their facts and references.

## 8. Safety rules for every Stage B step

Each move is additive first, then switched per point; the old path stays until the golden master matches; nothing is deleted or dropped without the owner's word; nothing sends a message; no live data is rewritten; no live deploy; every change has a failing test first and a mutation proof; database changes follow `docs/agentic-crm/DB-RULES.md` with a row in `DB-CHANGELOG.md`; commits by explicit path through a private index; at most three agents at once, never starting agents.

## 9. Decisions of the engineer, 15 Dec 2026 night (the owner said "tu tari rite kri nakh": do the rest your own way). NOT YET SHOWN TO THE OWNER: explain each to him in simple Gujarati and ask whether he accepts it

- **S2 (Talent onboarding): BUILD, additive; the old reactor `onboarding_launcher` STAYS.** This overrides the table in section 3 ("remove the old reactor in the same change"). Removing it would stop onboarding for every organisation that has not built the workflow, a workflow in every organisation would be new data written to live, and the live clock is not proven for either engine. The factory makes at most one journey per offer, so both may run. State: **DONE and proven on 16 Dec** (`00-PROGRESS.md` 14.15): the step, the template, the shared factory methods, a per-offer lock (WS-082: six simultaneous callers made six journeys per offer, measured on the real MariaDB), 32 characterisation tests that pass on the original AND the refactored code, mutation proof, real stack 33 of 33, real Chromium 8 of 8; pushed and merged by the owner on 16 Dec 2026 (PRs hp_erp #655 and g2gv0 #453). The merged commit carried a lock lease of 10 seconds by my slip (a mutant leaked into it); `3fd6651e` puts 60 back (`00-PROGRESS.md` 14.15).
- **S3 (the 7 `ApprovalEngine` points): CLOSE WITHOUT re-routing them.** [verified in source 15 Dec] All seven `*ApprovalWorkflow` services (Attendance regularisation, Competency mapping review, Mobility transfer, Offboarding clearance, Offer, Requisition, Task execution) already construct and call the same `ApprovalEngine` and write the same table `g2g_platform_approval_steps` that the new `approval` step uses; the step calls `ApprovalEngine::recordDecision` unchanged. The facade in section 3 would run the dependency backwards. One engine, one table, one list (S6-lite lists all eight points; a test pins that they equal the registry's eight) and one chain editor already exist. Deciding inside the inbox would need a copy of every controller's module-right gate and side effects (the offer e-mail behind `MailGate`, record state changes): drift for no gain. WS-021 and the automatic-decision switch, the blockers named in section 3 and section 6, are done.
- **S4 (Agentic): KEEP AS IT IS.** [read in source] `Api/Agentic/WorkflowController::run` only inserts rows, and its own comment says "Reporting each outcome is the executor's job through updateStepRun": it hands steps to external agent executors. It is neither an approval nor a timed flow; 1 workflow and 0 runs on 14 Dec (agent-read). Nothing to move; no data or screen is retired.
- **S5 (Competency): KEEP AS IT IS.** [verified by grep] The approval state is the column `approve_status` on live skill records, read in 37 files of `app/`; the queue holds about 4 live rows (agent-read); the mapping-review path is already one of the eight points listed in My approvals. Moving it would touch records other screens read.
- **Unchanged and still the owner's:** leave's 38 steps pending since 7 Sep (S6 proper), GTM (the executor and the two e-mail actions never move), the Process Builder boundary, and the approval-question deadline.
