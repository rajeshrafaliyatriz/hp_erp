# Design critic's review (a read-only Plan agent), delivered 15 Dec 2026 ~13:00 IST

Status of every claim: **agent-read** until I check it (SESSION-RULES: spot-check at least two claims per agent report). The agent read no database. Abbreviations: RC = DepartmentProcessRunController, DPC = DepartmentProcessController, LTS = LinkedTaskService, TSW = TaskStatusWriter. My adjudication of each point is at the bottom.

**Headline.** Evolving S2 is right. Four things would hurt as written: the registry entry, `from_source` completion and the global switch (all in M4), and M6's slug source.

## A. Challenge

- **M1 agree.** S2 has its own all-at-once path, `publishTasks` (DPC:151-254, table `department_process_task_drafts`). Retire it. Its row count: not reached.
- **M2 modify.** `department_id` has no default (process migration:50, runs migration:38), so write `0` explicitly on every insert. Non-strict live hides an omission and strict dev fails. DB-RULES:20 states 0-not-NULL for the tenant column only.
- **M3 agree.**
  - The scan command injects the controller (ScanDepartmentProcessDueSteps:35-40).
  - No test mentions any process class, so write characterization tests first.
  - Fix on purpose: End breaks sibling activation (RC:402-410, 616-624). A non-decision step with two edges never completes (RC:679-693). Fan-in is dropped, not joined (RC:571-575).
- **M4 modify, three defects.**
  - (a) Do not add `process_step` to config/task_link_sources.php. `CrmAssignmentMirror::selected(null)` returns the whole registry (:1081-1085), `run()` loops it (:185-189), and CrmAssignmentMirrorRegistryTest pins the exact 20 types. Use a hard-coded `describeTarget` branch like ticket and event (LTS:465-484).
  - (b) `moveTaskStatus` forces `from_source` (LTS:674). That skips the approval chain and evidence (TSW:196-202, 230-232), which is wrong for work a person did.
  - (c) With the switch off, `find()` returns null (LTS:274-276), so a second `ensure()` rethrows (LTS:582-588). Test `enabled()` first.
- **M5 modify.** S2 already goes step by step (RC:561-641). Only S1 and `publishTasks` are all-at-once. The gap is parallel work: AND-split, AND-join, and the run ends when nothing is pending.
- **M6 modify, one factual error.**
  - `MODULE_LANDING_HREF` is not a slug map (crm maps to `/module/crm/marketing/leads`, lib/platform/access-links.ts). Use `PLATFORM_KEY_BY_MODULE_SLUG` (lib/platform/module-scope.ts, seven keys), mirrored in PHP.
  - "Tenant-visible" means the tenant Administrator profile holds can_view on the module row (ModuleEnablementController:24-31, 79-84).
  - Level-2 `access_link` shape: [assumption].
  - Exclude `/platform-services/%` rows (seeded as level 2: migration 2026_09_29_100000:101-121).
- **M7 modify.** `seedFromTemplate` keys templates by category (DPC:1086). Prefix custom keys `u_` and never reuse one.
- **M8 agree.** The starters fake decisions (Yes/No to one step, DPC:1114). Parity-test the 14 against `../g2gv0/lib/platform/process-templates.ts` through `ProcedureParser`, skipping if the front end is absent.
- **M9 modify.** Wrap S2's `DepartmentProcedureParser` and `/convert-source` (DPC:76-138), not S1's parser.
- **M10 modify.**
  - Dedicated row agreed (copy migration 2027_01_12_150000).
  - Add the Department Management link as a gate alternative, or tab users get 403 (that rule is shadow: config/menu_rights_enforcement.php:155-162).
  - Only seven modules have module rows (RequirePlatformRight:74).
  - Override completion uses `from_source`.
- **M11 agree.** Use `EventRecorder::record` for definition events (signature frozen: audit CONTRACT:25). "App notices" has no path, because `ensure()` notifies nobody (task-integration CONTRACT:50). Say so.
- **M12 modify.** Freeze S1 writes. Old routes check tenant only. Add `department_id > 0` to `findForTenant` (DPC:1135-1142), `start` (RC:155-159) and `findRun` (RC:772-775), or any employee token can edit org-level rows.

**Five risks**
1. `enabled()` also gates the scheduled CRM sweep (routes/console.php:571), MirrorCrmAssignments:93 and about a dozen readers. Flip it and CRM tasks start. Leave it off and sync ships dark on live.
2. The LTS/TSW hunks sit on every status change. A throwing refusal blocks all completion, so fail open.
3. Engine rewrite with zero tests, on a live running run.
4. Cross-tenant assignee. `specific_user` is unchecked (RC:650), publish checks presence only (DPC:979-981), and `dynamic_field` is likewise unchecked (RC:652).
5. Bigger, not deeper (see H).

## B. DDL

Newest migration is `2027_01_15_092000_create_g2g_audit_legacy.php` (DB-RULES:18 is stale; re-list first). New files:
- `2027_01_16_100000_add_scope_columns_to_department_processes`
- `…100100_add_scope_columns_to_department_process_runs`
- `…100200_create_process_groups_table`
- `…100300_add_process_builder_menu_row` (copy of 2027_01_12_150000, Administrators only)

Use raw DDL for mysql/mariadb and `Schema::table` for sqlite. Put every ADD behind a bound information_schema check (DB-RULES:28-38), one statement per column or key.
- **department_processes:**
  - `scope_type VARCHAR(20) NOT NULL DEFAULT 'department'` (backfills existing rows)
  - `module_key VARCHAR(100) NULL`, `submodule_key VARCHAR(150) NULL`
  - `module_label` and `submodule_label VARCHAR(100) NULL`
  - `start_policy VARCHAR(20) NOT NULL DEFAULT 'everyone'` (today anyone starts; the API sets `builders` on new rows)
  - `is_template TINYINT(1) NOT NULL DEFAULT 0`
  - `legacy_ref VARCHAR(60) NULL`
  - KEY (`sub_institute_id`,`scope_type`,`module_key`,`deleted_at`)
  - UNIQUE (`sub_institute_id`,`legacy_ref`)
- **department_process_runs:** `scope_type`, `module_key`, `submodule_key`, `subject_label VARCHAR(191) NULL`, `syear VARCHAR(10) NULL`, `legacy_ref`, plus the same keys. `subject_type` and `subject_id` already exist (runs migration:44-45).
- **department_process_run_steps:** KEY (`task_id`). It is unindexed today (migration:86).
- **process_groups:**
  - Columns: `id`, `sub_institute_id`, `group_key VARCHAR(100)`, `label VARCHAR(191)`, `module_key NULL`, `sort_order`, audit columns, and `created_at`/`updated_at`/`deleted_at TIMESTAMP NULL DEFAULT NULL`.
  - UNIQUE (`sub_institute_id`,`group_key`).
  - `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`.

Add no step columns and leave the enums alone.

Traps:
- Live uses Compact row format (767 bytes) and truncates silently.
- Dev is strict.
- `explicit_defaults_for_timestamp` is OFF on live.
- Run one `--path` at a time.
- Recorded migrations differ per host (DB-RULES:19).

`department_id` audit:
- DPC:85, 273, 397, 549 stay department-only.
- RC:201 must also copy the scope columns.
- RC:651 `department_head` reads hrms_departments. Outside a department, use `context.department_id` or fail validation.
- The hub must LEFT JOIN `hrms_departments`. Nothing handles merged or deleted departments (grep of app: only process files and one comment mention `department_process`).

## C. Engine and task sync

Use namespace `App\Domain\Process` (precedent: app/Domain/Automation).
- `Graph\GraphValidator::validate(array $steps, array $edges, string $scope): list<Problem>`. Move DPC:934-1056 verbatim first. `Graph\ProcessGraph` is pure.
- `Engine\ProcessRunEngine` methods:
  - `start(object $process, ProcessCaller $by, array $input, ?string $syearHint): int`
  - `completeStep(int $tenant, int $run, string $node, ProcessCaller $by, ?string $outcome, ?string $notes, ?string $override): RunResult`
  - `skipStep`, `claimStep`, `reassignStep`, `cancelRun`
  - `completeWaitStep(int $run, string $node): bool` (unchanged)
  - `onTaskStatusChanged(int $tenant, int $taskId, string $status, int $actor): void`
  - `reconcile(?int $tenant, int $limit, bool $apply): array`
- `ProcessTasks` raises and closes tasks. Controllers keep identity, validation, envelope and reads.

Rules:
- **Activate.**
  - Lock the run row and insert the run step (unique run+node: runs migration:101).
  - Check the assignee is active in the tenant.
  - Call `ensure($tenant,$syear,'process_step',$runStepId,$assignee,$run->started_by,$fields)` if `enabled()`, else `TaskPublisher`. Always set `run_steps.task_id`.
- **Sync keyed on `task_id`, not task_links.** Call the engine before the `enabled()` return (LTS:687). Sync then works with the switch off. Chip and assignee/title guards need the switch.
- **Complete in the run view.** Run transaction first, then `moveTaskStatus(..., $byPerson=true)`.
- **Complete in My Tasks.** Hook with `fromTask=true`; no task write.
- **Outcome.** Required only for decision or approval steps with 2+ edges. Refuse before the write inside `ongoingRefusal`. TSW:93-98 and the legacy writers already ask it (e.g. TaskUpdateController:64).
- **Reopen.** Needs a running run. Never re-activate successors.
- **Cancel.** Steps become `cancelled` (enum exists, unused: RC:259-262). There is no CANCELLED task status (TaskOptionSetService:18), so follow D14 (task-integration CONTRACT:93): complete from source and set `source_completed_at`.
- **Reassign.** Use `syncFromSource` (LTS:600-666).
- **Disabled assignee.** Flag once in the scan; an admin reassigns.
- **Deleted task.** Refuse delete; otherwise `ensure(..., revive)` (LTS:529-537).
- **Wait step.** Needs `sla_value` (the scan skips null `due_at`, scan:51).
- **Echo.**
  - Use the `$applyingFromSource` guard (LTS:33, 671-677).
  - Write a side only if `bucket()` differs (LTS:204-211).
  - Hook errors are logged (TSW:240-244).
  - `reconcile` runs in the 15-minute scan.
  - Idempotency is the run-step unique key plus the task_links unique key (migration:43-44).

**SYEAR.**
- Cause: `AiRequestScope` has no `syear` (:21-31), so `$scope->syear ?? null` (ProcessController:481) falls to `now()->year` (TaskPublisher:67). S2 passes none (RC:697-707).
- My Tasks matches syear (MyTasksController:445), so those tasks cannot even be completed.
- `ResolvesTaskContext` takes syear from the request only (:34-37).
- Resolution order: validated request hint, then `TenantSyear::for` (CrmMirror/TenantSyear:17-35, same as CrmAssignmentMirror:167), then run `syear`. If all are null, raise nothing and flag it.
- Widen `TaskPublisher ?int $syear` (:36).

**Shared-file hunks.**
- LTS: a constant after :31. A prelude at `ongoingRefusal` :100 (complete, delete, dependency, recurrence; fail open). A `describeTarget` branch after :484, with a batched prefetch like :324-328. `$byPerson` at :669. The hook at :687.
- config/task_link_sources.php: no change.
- One label line in TaskManagementReportModules:47.

Tests to keep green: LinkedTaskServiceTest (:304, :457, :563, :574), ReconcileTaskLinksCommandTest, CrmAssignmentMirror*Test, MyTasksOngoingTest, TaskEvidenceHooksTest. Find them with `grep -rln "LinkedTaskService\|task_links\|TaskStatusWriter" tests`.

## D. API and rights

- Prefix `api/platform/process-builder`. Put the routes in a new `routes/process.php`, required at the end of routes/platform.php (routes/api.php and bootstrap/app.php hold sibling edits).
- Stack as platform.php:86-88. Envelope is `{success,message,data,errors}` (AiController:45-63), unlike the Department tab's `{status}` (RC:81-84).
- Gate: `platformright:/platform-services/process-builder|/platform-services/workflow?module={module}|/module/organizational-management/organization-setup/department-management,<verb>`. One `module` parameter accepts a key or a slug.

| Verb | Routes |
|---|---|
| view | GET catalog, processes, processes/{id}, versions, groups |
| add | POST processes, import-preview, duplicate, groups |
| edit | PUT processes/{id}, PUT .../graph, POST publish, restore |
| delete | DELETE processes/{id}, groups/{id} |

- **Token only**, authority in `ProcessScopeAuthority` (model: ScopeAuthority:107-118):
  - GET startable, runs, runs/{id}, queue
  - POST processes/{id}/runs (by `start_policy`)
  - POST steps complete/claim/skip/reassign
  - POST runs/{id}/cancel
- **Catalog.** `tblmenumaster_g2g` with parent_id=0, status=1 and tenant NULL-or-own, joined to Administrator can_view (ModuleEnablementController:299-306). Return `can{}` flags instead of filtering.
- **Completing for someone else.** An administrator, the department head or an edit holder, with a reason. Refused today (RC:357-359).
- **No double gate.** No menu-rights rule matches `api/platform/*`, and the old paths stay in the shadow rule. Test the gates like AutomationRouteGateTest.

## E. Legacy migration

Command: `process:migrate-legacy {--tenant} {--apply} {--rollback}`.
- Dry run by default, one transaction per tenant, `insertOrIgnore` on `legacy_ref`, parity JSON to `_evidence/`.
- Rollback deletes `legacy_ref` rows and their children.

Mapping from g2g_process (migration 2026_09_26_130000):
- department_id 0. Module via the slug map (`events` goes to organization).
- Objective goes to description. Trigger, completion and source_text go to `canvas_meta.legacy`.
- Steps: Start, spec.steps, End. `approval` if `is_approval`, else `task`.
- Assignee comes from `g2g_process_task.assignee_id`, else null plus `config.legacy_actor`. No fake role (RC:297-301).
- `sla_value` is `due_in_days`. `workflow_key` is kept in `config`.

Published S1 and live tasks:
- Write a v1 snapshot directly, plus one legacy run whose run steps carry `task_id`.
- `task_links insertOrIgnore`. Tracked steps are safe (RC:571-575).
- Same for S2 run 1 and task 3686.

Orphans: `destroy` deletes `g2g_process_task` (ProcessController:324), but `task_management_idempotency_keys` keeps `process-{id}-{ref}` (TaskPublisher:73-79). Report only. A SYEAR restamp is a separate flag (DB-RULES:24).

## F. Tests

- **PHPUnit (sqlite):**
  - `tests/Feature/ProcessBuilder/`: Characterization, Engine, TaskSync on and off, two-tenant 404s, RouteGate, Catalog, LegacyMigration, OldRoutes, TemplateParity.
  - `tests/Unit/Process/GraphValidatorTest`.
- **Oracle:** networkx writes `tests/Fixtures/process_graphs/*.json` (cycles, unreachable nodes, dead ends, join readiness).
- **Ten mutants:** echo guard, tenant where, lock, optional outcome, calendar-year fallback, join wait, dry-run writes, re-run duplicates, inner join on hrms_departments, `department_id>0`.
- **Front end:** `lib/process/*.test.tsx` with `lib/scaffolds/dom-test-kit.ts` and an own screen-kit (lib/automation is untracked).
- **Browser:** copy Docs/platform-services/workflows-schedules/_evidence/browser/wf_browser_lib.cjs. Use sentinel tenants on syear 2025 so a calendar-year bug fails visibly.

## G. Tracks

- **Track A:** `app/Domain/Process/{Graph,Engine}`, thin RC and DPC, the scan command, engine tests.
- **Track B:** `app/Http/Controllers/Platform/ProcessBuilder/*`, `app/Domain/Process/{Scope,Library,Import}`, the migration command, S1 freeze, `routes/process.php`.
- **Track C:** `lib/process/**`, `app/platform-services/process-builder/**`, `components/domain/process/**`. Existing canvas files stay in place.
- **Lead only:**
  - migrations and the DB-CHANGELOG row
  - the LTS/TSW/TaskPublisher/report-label hunks
  - the routes/platform.php line
  - `packages/platform-services-core/src/registry.ts` and the launcher (sibling-modified)
  - the process-tab swap and the add-process redirect
- **Contract headings:** Vocabulary, Data, Services, Task sync, API, Rights, Legacy migration, Front-end routes, Files by owner, Proof, Open decisions.
- **Order:** characterization tests, DDL on dev, shared hunks, tracks, integration, browser, owner go.
- **Coverage matrix:**

| Requirement | Track | Proof |
|---|---|---|
| Unify | A+B | parity report |
| Central and decentral | B+C | gate test, personas |
| Dynamic picker and groups | B+C | catalog test |
| Procedure | A+B+C | parity test, keyboard test |
| Task sync | A | DB assertions as the assignee |
| Preserve data | B | dry run, re-run |
| No collision | lead | `git diff` of shared files |

## H. Missing and creep

- **Missing:**
  - Role-assigned steps raise no task until claimed (RC:611, 653), so add `GET queue`.
  - A run-subject allowlist.
  - Processes of deleted departments.
  - Fate of `department_process_task_drafts`.
  - Hub paging (the old index ships every graph: DPC:317-331).
  - Canvas last-write-wins.
  - Restore sets draft and blocks Start (DPC:900-902).
  - The chip link for employees: the platform-services layout is auth-only (layout.tsx), page guards not reached.
- **Creep:** a second editor (make Map read-only), History preview, tabs inside modules (use `?module=` consoles), Save as template, `sub_process` nesting, the AI normaliser.
- **Not reached:** level-2 `access_link` shapes, drafts row count, dev switch value, S2 parser line numbers, oracle fixtures.

---

# My adjudication (15 Dec 2026)

| Point | Verdict | What changes |
|---|---|---|
| M1 retire `publishTasks` | accept | Route stays (compat), no screen uses it, marked deprecated; `department_process_task_drafts` is 0 rows on dev **and** live (measured 15 Dec) so nothing to migrate. |
| M2 explicit `department_id = 0` | accept | Every insert writes it; test on strict dev. |
| M3 characterization first | accept | First coding step. Fix-on-purpose list adopted (End vs siblings, 2-edge non-decision, fan-in). |
| M4a no registry entry | accept (already in plan) | Hard-coded `describeTarget` branch. |
| M4b `from_source` wrong for people | **accept — important** | `moveTaskStatus(..., $byPerson)` variant; person completion keeps approval chain + evidence; echo guard still set. |
| M4c `ensure()` unsafe with switch off | **accept — important** | Switch on → `ensure()`; switch off → `TaskPublisher` plain task; `run_steps.task_id` always set; sync keyed on `task_id` and called before the `enabled()` return. Chip needs the switch. Adds KEY(`task_id`). |
| M5 only parallelism is new | accept | Owner's Q1 answer matches S2's existing step-by-step; new work = AND-split / AND-join / run ends when nothing active. |
| M6 slug source / tenant visibility / exclude `/platform-services/%` | accept | Use the `PLATFORM_KEY_BY_MODULE_SLUG` map mirrored in PHP; module row visible when the tenant's Administrator holds can_view; exclude platform-services rows; return `can{}` flags. Level-2 `access_link` shape to be measured in Phase 1. |
| M7 `u_` prefix | accept | Custom group keys `u_<slug>`, never reused. |
| M8 template parity test | accept | 14 S1 procedures parity-tested through the parser; skipped when the front end is absent. |
| M9 wrap S2's parser | accept | Import = `/convert-source` family; no AI toggle in the new UI (not bigger). |
| M10 add Department Management link to the gate | accept | Gate = new row \| module row \| Department Management row. Override completion also by person, not `from_source`. |
| M11 audit via `EventRecorder`; "app notices has no path" | accept, with a check | I will read task-integration CONTRACT:50 and decide whether the assignee bell (`NotificationController::notify`, used by the Task screen) is right for process steps; a deliberate, documented difference if so; never mail/SMS. |
| M12 `department_id > 0` in old lookups | **accept — important** | Old Department routes must not reach organisation/module rows. |
| Risk 1 `enabled()` gates the CRM sweep | accept | Documented for the owner: flipping `TASK_LINKS_ENABLED` starts the CRM mirror too; process sync does not need it. |
| Risk 2 fail open | accept | Every new hunk in `LinkedTaskService` / `TaskStatusWriter` is wrapped so an exception never blocks a completion. |
| Risk 4 cross-tenant assignee | accept | Validate assignee in tenant + active at publish and at activation (specific_user and dynamic_field). |
| B DDL | accept | One difference: column `module_label`/`submodule_label` kept; migration file names as given; first statement of each re-lists the newest migration. |
| C engine/sync | accept | Namespace `App\Domain\Process`; reopen = allowed only while the run is running, never re-activates successors (changes my edge-case 1). SYEAR resolution order adopted. |
| D API | accept, one difference | Hub row link and screen address stay `/platform-services/add-process` (one address, module tabs already build it); API prefix `api/platform/process-builder`; routes in new `routes/process.php`. |
| E migration | accept | Mapping adopted; no fake role. |
| F tests / G tracks | accept | I take lead-only items myself; back-end Track A and B and front-end Track C run as three agents against `CONTRACT.md` once it is written. |
| H missing | accept | `GET queue` for role-assigned steps (claim), hub paging, restore keeps a publishable state, employee-reachable run page. |
| H creep | **partly accept** | Dropped: History preview, `sub_process` nesting, AI normaliser, tabs inside modules. Kept (small, answers a stated complaint): "offer as a template" flag. Map: the existing canvas stays **editable as the advanced view** because making it read-only would remove working functionality from the Department tab; the new list editor is the primary surface. |
