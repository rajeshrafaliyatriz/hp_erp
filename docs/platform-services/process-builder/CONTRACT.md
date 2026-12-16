# Process Builder — architecture contract

Status: **v1, 15 Dec 2026.** Written before any agent starts; the lead (me) changes it and logs the change at the bottom. Every agent builds against this file and `briefs/<track>.md` and nothing else. If the contract and the code disagree, the contract wins until the lead says otherwise.

Decisions M1-M15 are in `00-PROGRESS.md` §5 and `_evidence/PLAN-APPROVED-2026-12-15.md`; the design critic's adjudication is in `_evidence/explorer-reports-2026-12-15/D-design-critic.md`.

## 1. Vocabulary

| User sees | Code | Meaning |
|---|---|---|
| Process | `department_processes` row + `department_process_steps` + `department_process_edges` | a reusable, versioned definition |
| Where it belongs | `scope_type` (`organization` / `module` / `department`), `module_key`, `submodule_key`, `department_id` | scope; `department_id = 0` unless `scope_type = 'department'` |
| Group | `category` (open string, <=100) | system group = a key of `config('department_processes.categories')`; custom group = `u_<slug>` registered in `process_groups` |
| Step | `department_process_steps` | types: task, approval, decision, milestone, wait_delay, notification, sop/policy/rule reference, start, end. `sub_process` is not offered in the new editor (kept readable) |
| Publish / Version 3 | `department_process_versions` | immutable snapshot (steps + edges + name/category/description) |
| Run ("in progress") | `department_process_runs` | one use of a published version for a subject; pins `process_version` |
| Upcoming step | a snapshot step with no `department_process_run_steps` row yet | **derived, never stored** |
| Step task | `task` row linked from `department_process_run_steps.task_id` (+ `task_links` row when linking is on) | the one place "done" is recorded |
| Import | paste a list → preview → step editor | the old text mini-language, authoring never |
| Template | system (config) or a process with `is_template = 1` | what "Start from" offers |

Words that must **not** appear in the UI: procedure, convert, canvas, node, workflow (for a process), publish "draft tasks".

## 2. Data (additive only — DB-RULES)

New files, sorted after the newest migration (re-list `database/migrations` first; at 15 Dec the newest was `2027_01_15_092000`):

1. `2027_01_16_100000_add_scope_columns_to_department_processes` — `scope_type VARCHAR(20) NOT NULL DEFAULT 'department'`, `module_key VARCHAR(100) NULL`, `submodule_key VARCHAR(150) NULL`, `module_label VARCHAR(100) NULL`, `submodule_label VARCHAR(100) NULL`, `start_policy VARCHAR(20) NOT NULL DEFAULT 'everyone'`, `is_template TINYINT(1) NOT NULL DEFAULT 0`, `legacy_ref VARCHAR(60) NULL`; KEY `dp_scope_idx` (`sub_institute_id`,`scope_type`,`module_key`,`deleted_at`); UNIQUE `dp_legacy_unique` (`sub_institute_id`,`legacy_ref`).
2. `…100100_add_scope_columns_to_department_process_runs` — `scope_type`, `module_key`, `submodule_key`, `subject_label VARCHAR(191) NULL`, `syear VARCHAR(10) NULL`, `start_key VARCHAR(100) NULL`, `legacy_ref VARCHAR(60) NULL`; KEY `dpr_scope_idx` (`sub_institute_id`,`scope_type`,`status`); UNIQUE `dpr_legacy_unique` (`sub_institute_id`,`legacy_ref`); UNIQUE `dpr_start_key_unique` (`sub_institute_id`,`start_key`); and KEY `dprs_task_idx` on `department_process_run_steps.task_id`. **Applied on dev 15 Dec 2026.**
3. `…100200_create_process_groups_table` — `id`, `sub_institute_id BIGINT UNSIGNED NOT NULL`, `group_key VARCHAR(100)`, `label VARCHAR(191)`, `module_key VARCHAR(100) NULL`, `sort_order INT UNSIGNED DEFAULT 0`, `created_by`/`updated_by`/`deleted_by BIGINT UNSIGNED NULL`, `created_at`/`updated_at`/`deleted_at TIMESTAMP NULL DEFAULT NULL`; UNIQUE (`sub_institute_id`,`group_key`). `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`.
4. `…100300_add_process_builder_menu_row` — copy of `2027_01_12_150000_add_my_workflows_menu_row`: hidden leaf under root 1, `menu_name 'Process builder'`, `access_link '/platform-services/add-process'`, Administrators only, never overwrites.

Rules: raw DDL for mysql/mariadb and `Schema::table` for sqlite; every ADD behind a **bound** `information_schema` check; one statement per column or key; `down()` removes only what `up()` made; **every insert into `department_processes` / `department_process_runs` writes `department_id` explicitly** (`0` outside a department); no step columns, no enum change; live is MariaDB 10.1 non-strict (no JSON, Compact row format: no index part over 767 bytes), dev is strict.

`department_process_steps.assignee_type` (varchar 30) accepts: `specific_user` (value = user id), `role` (value = role key), `department_head`, `dynamic_field` (value = key in `run.context`), plus new `run_starter`, `previous_doer`, `subject_manager`. Unknown → unresolved (awaits claim). `config` JSON may carry `actor_hint` (text from a template), `evidence` (`{"kind":"none|note|file"}`), `legacy_actor`, `workflow_key`.

## 3. Services (`App\Domain\Process`)

| Class | Owner | Responsibility |
|---|---|---|
| `Graph\ProcessGraph`, `Graph\GraphValidator::validate(array $steps, array $edges, string $scope): list<Problem>` | A | pure; move `DepartmentProcessController::validateGraph` (l.934-1056) **verbatim first**, then extend. `Problem = {code, node_key|null, message}`; codes: `empty, no_start, many_starts, no_end, no_outgoing, no_incoming, decision_branches, no_assignee, unreachable, dead_end, cycle, too_many_steps, title_too_long, scope_assignee` |
| `Engine\ProcessRunEngine` | A | `start(object $process, ProcessCaller $by, array $input, ?string $syearHint): int` · `completeStep(int $tenant, int $run, string $node, ProcessCaller $by, ?string $outcome, ?string $notes, ?string $overrideReason): RunResult` · `skipStep` · `claimStep` · `reassignStep(int $tenant,int $run,string $node,ProcessCaller $by,int $userId,?string $reason)` · `cancelRun` · `completeWaitStep(int $runId, string $node): bool` (unchanged) · `onTaskStatusChanged(int $tenant, int $taskId, string $status, int $actor): void` · `refusalFor(int $tenant, int $taskId, string $what): ?string` (`$what` = the `ongoingRefusal` words `complete|delete|recurrence|…`; null = no objection; called by `LinkedTaskService::ongoingRefusal`, fail-open) · `reconcile(?int $tenant, int $limit, bool $apply): array` |
| `Engine\ProcessTasks` | A | raises and closes step tasks (see §4) |
| `Engine\ProcessCaller` | A | `{userId, tenantId, isAdmin, isDepartmentHead}` value object |
| `Scope\ScopeCatalog::for(int $tenant): array` | B | modules and sub-modules from `tblmenumaster_g2g` (§5.1) |
| `Library\GroupRepository`, `Library\TemplateLibrary` | B | custom groups; system + `is_template` templates (incl. the 14 converted S1 procedures) |
| `Import\ListImporter` | B | wraps `DepartmentProcedureParser` (not S1's `ProcedureParser`) → `{steps, edges, issues[]}`; no AI toggle |
| `Authority\ProcessScopeAuthority` | B | who may view/edit/start/complete/cancel (§6) |
| `Legacy\LegacyMigrator` + `process:migrate-legacy` | B | §7 |

Controllers: `app/Http/Controllers/Platform/ProcessBuilder/*` (B) extend `PlatformController`. The existing `DepartmentProcessController` / `DepartmentProcessRunController` become thin over the engine and keep their routes and response shapes (`{status,message,data}`); they gain `department_id > 0` in `findForTenant`, `start`, `findRun` so the old API cannot reach organisation/module rows.

Events: `EventRecorder::record(type, tenant, 'process', id, actor, payload)` — `process.definition.created|updated|published|archived|deleted`, `process.run.started|completed|cancelled`, `process.step.activated|completed|skipped|claimed|reassigned|overridden|attention`. No other event system is touched.

## 4. Task sync (the heart)

Principle: **Task Management is the one place "done" is recorded.** The run follows the task; the run view completes the task as the person; neither creates a second truth.

- **Activate** (a human step becomes current — types task, approval, decision, milestone): in one transaction lock the run row, insert the run step (unique run+node), check the assignee is an **active member of the tenant** (specific_user and dynamic_field are not trusted), then raise the task: `LinkedTaskService::enabled()` → `ensure($tenant,$syear,'process_step',$runStepId,$assignee,$run->started_by,$fields)`; else `TaskPublisher::publish(...)` with idempotency key `process-step-{runStepId}`. **Always** write `run_steps.task_id`. Giver = the person who started the run. `fields.title` = step title (≤191), description = `Process: <name> · step <n>` + instructions (plain), `due_date` = now + SLA (default 3 days), priority `Medium`. Then the in-app bell: `App\Http\Controllers\Api\TaskManagement\NotificationController::notify($tenant,$assignee,'task_assigned','New task: <title>','Process: <name>',$taskId)` — nothing else is ever sent.
- **School year:** the request's validated `syear` hint → `CrmMirror\TenantSyear::for($tenant)` → the run's stored `syear`. If all are null raise nothing, mark the step `attention`, record an event. Never the calendar year. Widen `TaskPublisher`'s `?int $syear` to `int|string|null` (keep every parameter name and position: Workflows' `CoreProvider` calls it by name).
- **Complete in the run view:** engine transaction first (run step completed, successors activated), then `LinkedTaskService::moveTaskStatus($taskId,'COMPLETED',$tenant,$actor,byPerson: true)` — sets the echo guard but passes `from_source = false`, so the approval chain and competency evidence of Task Management still apply. Decision/approval steps with ≥2 outgoing edges require `outcome` (an edge label); refused with the labels listed.
- **Complete in My Tasks / Workspace:** `TaskStatusWriter::moveTo` → `LinkedTaskService::onTaskStatusChanged`, which calls `ProcessRunEngine::onTaskStatusChanged` **before** its `enabled()` return, looked up by `run_steps.task_id` (not `task_links`) so sync works with `TASK_LINKS_ENABLED` off. The hook writes no task row. A decision/approval step needing an outcome cannot be completed here: refused inside the existing refusal prelude (same place as `ongoingRefusal`) with "Choose the outcome in the process" and the run URL. **Every new hunk is wrapped so an exception never blocks a completion (fail open).**
- **Reopen** (COMPLETED → IN-PROGRESS, the only legal reopen): allowed while the run is `running`; the run step returns to `in_progress`; successors already activated stay; the engine never re-activates a tracked node. Refused when the run is finished or cancelled.
- **Cancel run:** run → `cancelled`; open run steps → `cancelled`; their tasks are completed-from-source with the sentence "Cancelled with the process" and `source_completed_at` set (there is no CANCELLED task status — follows CONTRACT D14 of task integration).
- **Reassign:** only through the run view / API (`reassignStep`): updates run step and task through `LinkedTaskService::syncFromSource`; Task Management's reassign on a process task is refused with a pointer to the run. **Assignee disabled / task deleted:** derived states `needs_person` / `needs_attention` shown to the process owner; nothing is silently completed; deleting a process task in Task Management is refused; `ensure(..., revive)` re-raises on request.
- **Echo:** `LinkedTaskService::$applyingFromSource` guard; a side is written only when `bucket()` differs; hook errors are logged (`report()`), never thrown.
- **Parallel:** a step with several outgoing edges activates all targets (AND-split); a step with several incoming edges activates only when every *taken* incoming branch has completed (AND-join); the run completes when no step is active and an End was reached; reaching an End no longer cancels siblings. **Loops stay forbidden at publish.** Wait steps need `sla_value`; `process-runs:scan-due` (every 15 min) also runs `reconcile` (direct writers, disabled assignees) — a safety net only where the clock runs.
- **`config/task_link_sources.php` is not touched.** `LinkedTaskService::describeTarget` gets a hard-coded `process_step` branch (label `Process: <name> · step n of m`, url `/platform-services/add-process/runs/{runId}`), with a batched prefetch like the ticket/event branches; one label line in `TaskManagementReportModules`.

## 5. API — `/api/platform/process-builder` (new `routes/process.php`, required at the end of `routes/platform.php`)

Envelope `{success, message, data, errors}` (`PlatformController`). A domain refusal is a `RuntimeException` → 422 with its sentence. Another tenant's id is always 404. Lists are paged (`page`, `limit` ≤ 200) with `PlatformController::paged()`.

| Verb (gate) | Route | Notes |
|---|---|---|
| view | `GET /catalog` | one call for the create sheet: `modules[]` (§5.1), `departments[]`, `groups[]` (system + custom), `templates[]`, `step_types[]`, `assignee_types[]`, `people_hint` |
| view | `GET /processes` | `?scope=&module=&submodule=&department=&group=&status=&q=&templates=1&page=&limit=` → `ProcessSummary[]` |
| view | `GET /processes/{id}` | `ProcessDetail` incl. `validation[]` and `etag` |
| view | `POST /processes/{id}/validate` | problems without saving |
| view | `GET /processes/{id}/versions` | with a real step/edge comparison |
| view | `GET /groups` | |
| add | `POST /processes` | `{name, scope_type, module_key?, submodule_key?, department_id?, group_key?, from: {kind:'blank'|'template'|'process'|'import', key|id|spec}}` → detail |
| add | `POST /import-preview` | `{source_text, scope_type?, department_id?}` → `{steps[], edges[], issues[]}`; stores nothing |
| add | `POST /processes/{id}/duplicate`, `POST /groups` | `{label, module_key?}` → `u_<slug>`, never reused |
| edit | `PUT /processes/{id}` | meta; requires `etag`; stale → 409 "Somebody saved this process after you opened it." |
| edit | `PUT /processes/{id}/graph` | `{steps[], edges[], etag}` replaces both in one transaction; returns `validation[]` |
| edit | `POST /processes/{id}/publish`, `POST /processes/{id}/versions/{n}/restore`, `PUT /groups/{id}` | publish refuses on any Problem; restore keeps the process publishable |
| delete | `DELETE /processes/{id}`, `DELETE /groups/{id}` | a process with runs is archived, not deleted; a group in use is refused |
| token only | `GET /startable`, `GET /runs`, `GET /runs/{id}`, `GET /queue` | authority inside `ProcessScopeAuthority`; `runs?mine=1` = runs where I hold a step or started the run |
| token only | `POST /processes/{id}/runs` | `{subject_type?, subject_id?, subject_label?, name?, context?, syear?, idempotency_key}`; idempotent per key |
| token only | `POST /runs/{id}/steps/{node}/complete\|claim\|skip\|reassign`, `POST /runs/{id}/cancel` | §4, §6 |

Gate string (verbs `view|add|edit|delete`): `platformright:/platform-services/add-process|/platform-services/workflow?module={module}|/module/organizational-management/organization-setup/department-management,<verb>`. `module` accepts a registry key or a slug.

**ProcessSummary** `{id, name, code, description, scope_type, module_key, module_label, submodule_key, submodule_label, department_id, department_name, group_key, group_label, group_is_custom, status, current_version, is_template, start_policy, step_count, running_runs, updated_at, updated_by_name, can:{edit,delete,start,publish}}`.
**ProcessDetail** = summary + `steps[]` `{node_key, step_type, title, description, assignee_type, assignee_value, assignee_label, sla_value, sla_unit, linked_sop_id, linked_policy_id, linked_rule_id, is_required, config, position_x, position_y, order}` + `edges[]` `{source_node_key, target_node_key, label, order}` + `validation[]` + `etag`.
**Run** `{id, process_id, process_name, process_version, scope_type, module_key, department_id, subject_type, subject_id, subject_label, name, status, progress:{done,total}, started_by, started_by_name, started_at, completed_at, waiting_on:[{node_key,title,assignee_id,assignee_name,due_at,task_id}], steps:[RunStep], definition:{steps,edges}}`; **RunStep** `{id, node_key, title, step_type, state:'done'|'now'|'next'|'upcoming'|'skipped'|'cancelled', status, assignee_user_id, assignee_name, assignee_label, due_at, started_at, completed_at, completed_by_name, outcome, notes, task:{id,status}|null, attention:null|'needs_person'|'needs_attention'}`. `upcoming`/`next` steps come from `definition` with no row.

### 5.1 Scope catalogue
Source `tblmenumaster_g2g`, `deleted_at IS NULL`, visible to the tenant by the SAME rule as the sidebar, `tblmenumaster_g2gModel::scopeVisibleToTenant` (`sub_institute_id` NULL, or the empty string, or `FIND_IN_SET(tenant, sub_institute_id)`) — for the level-1 row AND for its children (v1.1, 15 Dec: the first wording, `NULL or = tenant`, wrongly dropped rows with an empty-string tenant column: live tenant 6's Support module and five of CRM's sub-modules). **Module** = `parent_id = 0`, `status = 1`, excluding the dashboard (no children) and rows whose `access_link` starts `/platform-services`; a module is offered when the tenant's Administrator profile holds `can_view` on its row (the way `ModuleEnablementController` decides enablement). **Sub-module** = its `status = 1` children (level 2), excluding `/platform-services/%` rows. Keys: `module_key` = the path after `/module/` of the row's `access_link` (e.g. `organizational-management`, `crm/support`); `submodule_key` = the path after `/module/` when the link has one (`organizational-management/organization-setup`), else `<module_key>/<kebab(menu_name)>` (covers `/gtm`, `/signal-review`, empty links). Labels are stored with the process (denormalised) so a renamed menu row never orphans it. Old registry keys map through `PLATFORM_KEY_BY_MODULE_SLUG` (mirrored in PHP): organization↔organizational-management, hrms↔hrit-solutions, talent↔talent-management, lms↔lms, competency↔capability-intelligence, task↔task-management, crm↔crm; `events` maps to `organization`. Returns `can{}` flags per module for the caller instead of silently hiding.

## 6. Rights

- Gate = the string in §5 (a person passes with **any one** of: the new hidden row `/platform-services/add-process`, the module's Platform Services row, or the Department Management row). One verb per route; **view-only never writes**.
- `ProcessScopeAuthority`: **view** a process/run — gate `view`, or the caller holds a step or started the run; **start** — `start_policy = everyone` (any member of the tenant; the compatibility value for existing rows) or `builders` (admin, department head of the process's department, or holder of `add`/`edit`; the default for new rows); **complete a step** — its assignee; **override** — an administrator, the department head or an `edit` holder, with a mandatory `override_reason`, recorded as `process.step.overridden` and still completing the task as that person; **claim** — a holder of the step's role (or any member when the step names no role); **cancel a run** — the starter, an `edit` holder, the department head, an administrator; **reassign** — same as cancel.
- Tenant: from the token's scope, never from input; another tenant's id → 404. Platform owner accounts do not bypass tenant filters.
- Old Department routes keep their shape and add `department_id > 0` lookups; they stay in the shadow `department-management` menu-rights rule untouched.

## 7. Legacy migration (`php artisan process:migrate-legacy {--tenant=} {--apply} {--rollback}`)

Dry run by default; one transaction per tenant; `insertOrIgnore` on `legacy_ref`; writes `_evidence/e2e/legacy-parity-<date>.json`; re-run changes nothing; `--rollback` deletes the rows carrying a `legacy_ref` and their children. Mapping from `g2g_process`: `department_id 0`; `scope_type` `module` (organization for `events`); `module_key` via the slug map; objective → `description`; trigger/completion/`source_text` → `canvas_meta.legacy`; steps = Start, each `spec.steps`, End (linear), `approval` when `is_approval` else `task`; assignee from `g2g_process_task.assignee_id` else null + `config.legacy_actor` (no fake role); `sla_value = due_in_days`; `legacy_ref = 'g2g_process:<id>'`. A published S1 process also gets one v1 snapshot written directly and one legacy run whose run steps carry the existing `task_id`s (tracked steps are safe: the engine skips a tracked node) and `task_links insertOrIgnore` when the table exists. The same for S2 run 1 / task 3686 (links only). Orphans (tasks of a deleted process, e.g. tenant 16's 4560-4563) are **reported, not touched**; a SYEAR restamp is a separate flagged action. S1 tables are frozen read-only (their routes stay for compatibility but write nothing once migrated).

## 8. Front-end routes and files

Routes (address kept: module tabs already build `…/add-process?module=<key>`): `/platform-services/add-process` hub; `/platform-services/add-process/[id]` workspace (`?tab=steps|map|runs|history`); `/platform-services/add-process/runs/[runId]` run view (reachable by any assignee with token-only authority). The Department tab (`department-detail-page.tsx` → `process-tab.tsx`) embeds the same hub/workspace scoped to the department. **The step list is the one editor** (add, reorder by buttons or drag, branch with a "next step" select, assign, due); the **Map tab is a read-only picture** (auto-laid-out with dagre, `@xyflow/react`, coloured by run state when a run is open). Reason (15 Dec, after reading the code): the old canvas builder is wired to the old department-only API (`/api/department-processes/{id}/canvas`, `department_id > 0`), which cannot serve an organisation- or module-level process and which the contract now closes to such rows; a second editor would also mean two ways to break the same graph. The old canvas files stay in the repo untouched and are simply no longer mounted; deleting them is the owner's call later.

Front-end rules: reuse `components/ui/*` (never edited) and the design tokens (`hsl(var(--token))`, no new colours or fonts); named exports; `@/` aliases; domain code under `components/domain/process/**`; pure logic and screen tests under `lib/process/**` (because `npm test` only globs `lib/**` and `packages/**`); sentence case, no emoji, 4 px grid, lucide icons 16 px / 1.5 stroke, one accent; no explanatory paragraphs; WCAG 2.2 AA; states for empty / loading / error / very long / 60 steps; 390 px works.

## 9. Files by owner (disjoint)

- **Lead (me):** migrations, `DB-CHANGELOG` row, the one `require` line at the end of `routes/platform.php`, the `LinkedTaskService` / `TaskPublisher` / `TaskManagementReportModules` hunks (**done 15 Dec, existing tests unchanged**), `tests/Support/BuildsProcessWorld.php`, `packages/platform-services-core/src/registry.ts` (single-hunk staging), launcher label, Department tab swap, `services/organization/index.ts` if touched, every review and commit.
- **Track A (engine):** `app/Domain/Process/Graph/**`, `app/Domain/Process/Engine/**`, edits to `DepartmentProcessRunController.php`, `DepartmentProcessController.php` (validator extraction, `department_id > 0`), `ScanDepartmentProcessDueSteps.php`, tests `tests/Feature/ProcessBuilder/{Characterization,Engine,TaskSync}*Test.php`, `tests/Unit/Process/GraphValidatorTest.php`, `tests/Fixtures/process_graphs/*.json` + the networkx generator under `_evidence/oracle/`.
- **Track B (API):** `app/Http/Controllers/Platform/ProcessBuilder/**`, `app/Domain/Process/{Scope,Library,Import,Authority,Legacy}/**`, `app/Console/Commands/ProcessMigrateLegacy.php`, `routes/process.php`, `config/process_builder_templates.php` (new: the 14 old Add Process procedures converted to structured templates, keyed by module and group; `TemplateLibrary` merges it with `config/department_processes.php`), the S1 freeze in `app/Http/Controllers/Platform/ProcessController.php`, tests `tests/Feature/ProcessBuilder/{Catalog,Groups,Import,Api,RouteGate,Tenant,LegacyMigration,OldRoutes,TemplateParity}*Test.php` and its own API-world trait `tests/Support/BuildsProcessApiWorld.php` (it may `use` the lead's `BuildsProcessWorld`, not edit it).
- **Track C (front end):** `lib/process/**` (client, types, pure logic, tests), `app/platform-services/add-process/**`, `components/domain/process/**`; reads but does not edit `components/domain/organization/department-management/*`.
- No agent edits another track's files, a shared file, `registry.ts`, a migration, or the progress document. No agent commits or starts an agent.

## 10. Proof (what each track hands back)
Track A: characterization tests green on the **unmodified** controllers first, then green after extraction; engine, sync (switch on and off) and validator tests; ≥5 mutants shown to fail; networkx agreement on ≥5,000 graphs. Track B: gate matrix (admin / module-row holder / personal-row holder / employee / other tenant × each verb), two-tenant 404s, catalogue against the real menu rows, migration dry-run / apply / re-run / rollback parity, template parity with the 14 S1 procedures. Track C: `tsc` clean for its files, `eslint` clean (run the repo's own binary), `node --test` green, dead-controls check, text-equivalent for the rail, keyboard path for every drag.

## 11. Open decisions (none blocks the start)
1. Whether the assignee bell should also be sent for steps raised while `TASK_LINKS_ENABLED` is off — default **yes** (it is the only way the person learns it is their turn).
2. Whether `start_policy = everyone` stays the value for existing rows — default **yes** (compatibility); new rows default `builders`.
3. Role-assigned steps: shown in `GET /queue` for claim; no task until claimed (a task needs a person).

## Change log
- 15 Dec 2026 ~14:15 — v1.1, section 5.1: the menu-tenant rule is the sidebar's `scopeVisibleToTenant` (NULL, empty string, or in the CSV), not `NULL or = tenant`. Measured on live tenant 6: Support (root 456, tenant column '6') has 9 children with '' and CRM's Contacts/Sales/Products/Services/Price Books also ''; the old rule showed CRM 4 and no Support, the right answer is CRM 9 and Support 9 (`_evidence/db/scope-children-live-tenant6-root*-20261215.json`). Track B told to change `ScopeCatalog` and test the five tenant-column shapes (finding PB-31).
- 15 Dec 2026 ~13:45 — lead hunks in `LinkedTaskService` (`PROCESS_STEP`, `moveTaskStatus(..., byPerson)`, process hook before the `enabled()` return, `processRefusal`, assignee refusal, `describeTarget` + batched prefetch), `TaskPublisher` (school year `int|string|null`, title 191), report label; existing task tests green (35/15/12/12/28). Map tab made read-only (see §8). Engine gains `refusalFor`.
- 15 Dec 2026 — v1 written after the design critic's review.
- 15 Dec 2026 ~13:30 — migrations 1-4 applied and verified on dev (menu row id 514); `start_key` (+ unique) added to runs for an idempotent Start; `BuildsProcessWorld` written (`tests/Support/BuildsProcessWorld.php`: tenant 1 under test, tenant 2 outsider, school year 2025, hand-built legacy tables + the real new migrations).
