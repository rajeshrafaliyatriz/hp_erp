# P1-A: schema truth and data truth (dev, SELECT-only)

Read `AGENT-RULES.md` first. Your folder: `docs/platform-services/audit-log/_evidence/dev-measure/`. Prefix `P1A_`. Scratchpad for raw samples: `C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\c7689b02-6bcc-4fb8-9952-8a1e780073e0\scratchpad` (create the folder first; it is not pre-created).

Scripts boot the app the way `docs/platform-services/roles-permissions/_evidence/rp_e2e_seed.php` does (require `vendor/autoload.php`, `bootstrap/app.php`, bootstrap the Console Kernel; from your folder the repo root is five `..` up). Every script starts with the comment `SELECT/SHOW only` and is re-runnable.

**Tables in scope:** every table named in `database/migrations` matching `audit|activity|event|history|log|trail|feed|journey|ledger` (leave out jobs, failed_jobs, sessions, cache*, migrations, personal_access_tokens, password_reset*), plus `g2g_event`, `g2g_event_delivery`, `g2g_audit_log`, `g2g_platform_task_runs`, `task_status_history`, `group_switch_audit`. Only tables that exist on dev.

## Do

1. `au_schema_truth.php`: `SHOW CREATE TABLE` for each → `schema-dev-20261214.sql`. Then compare with the live schema dump the Workflows session saved (find it with Glob: `docs/platform-services/workflows-schedules/_evidence/**/schema-live*.sql`; read only; db3 is NOT contacted). Write `schema-diff-dev-vs-live.md` for these tables: g2g_event, g2g_audit_log, g2g_event_delivery, task_status_history, s_competency_activity_log, s_performance_activity_log, talent_onboarding_activity_log, group_switch_audit, tbl_user_journey_logs, document_library_history, ai_audit_logs, g2g_platform_task_runs. Per column: type, null, default, charset differences; per index differences. Highlight `json` vs `longtext`, narrow `changes` columns, tables missing on live, missing indexes.
2. `au_data_truth.php` → `data-truth-dev-20261214.json` and `.md`:
   a. exact `COUNT(*)` and min/max date for every in-scope table;
   b. `g2g_event` and `g2g_audit_log`: rows by `sub_institute_id` × month (top 10 tenants, last 6 months);
   c. null rate per column for both;
   d. `g2g_event`: distinct `type` with counts (top 40) and `entity_type` counts;
   e. payload shapes: group `g2g_event.payload` and `g2g_audit_log.detail` by JSON key-set signature (top 20): count, key set, value types, average length. Raw examples only to the scratchpad file `P1A_raw_samples.json`;
   f. events with no audit row, matched by `g2g_audit_log.event_id`: total and by type. First read `app/Services/Events/AuditLogProjector.php` and say whether it skips any event type;
   g. "bare ID" share: define it precisely in the `.md` (for example the share of `g2g_audit_log` rows whose `detail` has no human-readable string value) and report the number;
   h. `acting_for_id` non-null count in both tables; share of rows with `actor_id` NULL (system).
3. Baseline of today's audit endpoint: copy the three queries of `OrganizationSettingsController::audit` (`app/Http/Controllers/Api/Organization/OrganizationSettingsController.php`, about lines 301-390: the list, the COUNT, the DISTINCT type) for the tenant with the most `g2g_audit_log` rows. Run each 20 times with `microtime(true)`; report min, median, p95 in ms. Also time `SELECT 1` 20 times (the dev database is remote, so network time dominates) and save the `EXPLAIN` of each query. Confirm the engine with `SELECT VERSION()`.

Report the 5 numbers that most change the design.
