# Track T3: defects in the EXISTING Scheduler and Approvals code (back end, hp_erp, branch Milan-2)

Repository: `C:\Users\MILAN\Downloads\hp_erp`. **Read `AGENT-RULES.md` in this folder first**; it binds you. You write PHP and PHP tests only. The new engine (`app/Domain/Automation/`, `/api/platform/automations`) is finished and committed: do not touch it.

## Why this track exists

The owner asked for the Workflows and Schedules menus to be reviewed, and every finding to be fixed with proof. The new engine is the redesign; this track fixes what is wrong in the code that already exists next to it, so the old screens stop offering controls that do nothing and stop letting a person write where they may not. Each finding below was read by the lead in source (tag *read*) or reported by an explorer and NOT yet checked (tag *agent-read*): **for every one, re-verify the claim in source first and say so in your report; if it is wrong, say that and stop on that item.**

## Method (for every item, no exceptions)

1. Re-read the code and write down in your report what it does today, with file and line.
2. **Write the failing test first** and run it: show the failure. A test that has never failed proves nothing. Real routes, real middleware, real tokens, in-memory SQLite: copy the approach of `tests/Feature/Automation/AutomationApiTest.php` and `tests/Support/BuildsAutomationWorld.php` (read-only; build your own helper in your own file if you need other tables).
3. The **smallest** change that fixes it. No refactors, no renames, no behaviour changes the finding does not name. Existing behaviour that works must keep working: run the existing tests of the files you touch and their neighbours.
4. Run it green. Report the counts.
5. For the lead's findings register, give each item: **root cause** (one sentence), **fix** (one sentence), **proof** (the test and what it showed).

## The items, in priority order

### WS-025 (High, *read*): the approval-chain write gate is `view` on ANY module, and the module is not compared with the flow

`routes/platform.php` gates the whole `Route::middleware('platformright:/platform-services/workflow?module={module},view')` group; `WorkflowController::store()` takes `module` from client input and never compares it with the module that owns the `flow_key`. So a person who may only VIEW one module's workflows can define another module's approval chain (live has 3 chains today).
**Do:** in `WorkflowController` (store, update, delete and anything else that writes) refuse with a plain sentence (HTTP 403) when the module of the `flow_key` (look it up in `config/platform_services.php` / `PlatformRegistry`) is not the module the caller is acting in, **and** when the caller lacks the right for that module for that verb (`MenuRight` is the existing resolver: read `app/Support/MenuRight.php` and how `RequirePlatformRight` calls it; call it, never edit it). The read endpoints stay as they are. **Do not edit `routes/platform.php`**: if the route group's middleware must change (per-verb `add`/`edit`/`delete` instead of `view`), put the exact lines under "Needs from the lead"; the controller-level check must close the hole by itself either way.

### WS-011 (High, *read*): the Schedules screen offers a saved override for `readiness.recompute` that nothing acts on

`TenantTaskSchedule::dueTenants()` (read its class comment) is called only from `LeaveApprovalWorkflow` for `leave.escalate`; `readiness:recompute` (`app/Console/Commands/RecomputeReadinessGates.php`, scheduled in `routes/console.php`) never asks it, yet the registry says the task "genuinely runs per organisation" and the screen lets an organisation switch it off or retime it. Live holds a saved override for it (that data stays untouched).
**Do:** make `readiness:recompute` honour the override exactly the way `leave:escalate` does (ask `TenantTaskSchedule::dueTenants('readiness.recompute', $tenantIds)` and `isDisabledFor`, skip tenants that are not due, keep a tenant with no override running every pass), with tests that show: no override runs; disabled skips; a cron that is not due skips; a cron that is due runs; and `--tenant=N` (what the Run now button passes): **read how `leave:escalate` treats a manual `--tenant` run, copy that behaviour exactly, and say in your report what it is**. If the command's structure makes honouring impossible without a redesign, instead make the registry report the task as NOT overridable with the reason and say why you chose that.

### WS-012 (Medium, *read* for the first half, *agent-read* for the second): Run now ignores holds and overlap locks; manual runs are invisible to "last run"

`SchedulerController::runNow()` calls `Artisan::call($command, ['--tenant' => ...])` inside the web request. Some tasks are HELD by default (read `SchedulerGuards`, `ScheduleReader` and `config/platform_services.php` for how a hold is expressed: two tasks are held because a first clock start would act on a backlog of 37 old approval steps and 48 documents); `runNow` bypasses that. Also `TaskRunLedger::start($taskKey, ...)` is called with the DOTTED catalogue key while the scheduled runs are recorded under the command name, so a manual run may never show as the task's last run (verify exactly how the reader joins before you change anything).
**Do:** (a) Run now on a held task answers 422 with a plain sentence saying it is held and why, and runs nothing; (b) a manual run is recorded so it appears as the task's last run (fix the key on whichever side is wrong, or make the reader join both; whichever is smaller and safe); (c) the response says what ran. Tests for each.

### WS-022 and WS-023 (Medium, *agent-read*; decision D6): dead approval options are accepted and never acted on

`ApprovalEngine` reads `config('platform_services.auto_decisions_enabled', false)`; nothing defines it, so `auto_approve` / `auto_reject` on a timeout can never happen, and `EscalateOverdueApprovals` only warns. `on_reject`, `notify_requester` and `allow_delegate` are stored and never read (agent-read: find where, and prove it by grep before believing it). A person configuring them believes something will happen.
**Decision D6:** **refuse them on save** with a plain sentence that says what to do instead ("Automatic approval is switched off for this system. Choose to escalate instead."), **keep reading old stored rows without error** (an existing chain that already has them must still load and run exactly as before), and never delete stored values. If `auto_decisions_enabled` is later set to true by the operator, saving `auto_*` must work again (the refusal follows the same switch the engine reads). Tests: refused when off; accepted when on; an old row with the option still loads.

### WS-021 (High, *read for the fall-through*, cause *agent-read*): an untranslatable approval step voids the whole chain and the record proceeds ungated

`WorkflowChainSelector::chainFor` / `translateSteps` (find the exact fall-through): when a step cannot be translated the engine logs and lets the record through with NO approval. **Do NOT change behaviour on this one.** Analyse and report: the exact lines, what makes a step untranslatable (which stored values), whether any chain that exists today can hit it (read `config/platform_services.php` and the migrations for what the screen can write), and your proposed fail-closed design with its blast radius (what would newly block). Add a **characterisation test** that pins today's behaviour (so a later change is deliberate) and one **audit event** (`EventRecorder`, type `platform.approval.chain_voided`, tenant, flow key, record id, reason) recorded when it happens, which changes no outcome. The lead will read the three live chains read-only and decide.

### WS-004 detail (Low): scheduler ledger status comment

If `TaskRunLedger`'s class or migration comment lists fewer statuses than the code writes (`skipped`), correct the comment only. No behaviour change.

## Files you own

`app/Http/Controllers/Platform/WorkflowController.php`, `app/Http/Controllers/Platform/SchedulerController.php`, `app/Services/Platform/{ApprovalEngine,WorkflowChainSelector,TenantTaskSchedule,ScheduleReader,SchedulerGuards,TaskRunLedger}.php`, `app/Console/Commands/{RecomputeReadinessGates,EscalateOverdueApprovals}.php`, and new tests `tests/Feature/Platform/Ws0xx*Test.php` (one file per finding; the number is in the name) plus a small shared helper of your own if you need one. **Not** `routes/*`, `config/*`, migrations, `app/Domain/Automation/**`, `app/Support/**`.

## Tests to run

Your new files; then the neighbours: `tests/Feature/ScheduleReaderHeldFieldsTest.php`, `SchedulerHardeningTest.php`, `SchedulerPreflightTest.php`, `TaskRunLedgerTest.php`, `tests/Unit/MariaDb101SafetyTest.php`, `tests/Unit/Intelligence/Platform/SchedulerReliabilityDetectorTest.php`, and anything under `tests/` whose name mentions Approval, Workflow, EscalateOverdue or Readiness. Report counts before and after for the neighbours: they must be identical (green stays green).

## Done means

Each item has: the failing output you saw, the passing output, the root cause / fix / proof lines, and what you left alone and why. Items you could not finish say so first.
