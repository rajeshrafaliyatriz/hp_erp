# P1-B: writers, readers, swallowed failures, delegation (code reading; no database)

Read `AGENT-RULES.md` first. Your folder: `docs/platform-services/audit-log/_evidence/code-census/`. Prefix `P1B_`. Ripgrep, Grep, Read and read-only shell commands only. No database at all.

**Audit-ish tables:** names found in `database/migrations` matching `audit|activity|event|history|log|trail|feed|journey|ledger` (leave out jobs, failed_jobs, sessions, cache, migrations, personal_access_tokens), plus `g2g_event`, `g2g_event_delivery`, `g2g_audit_log`.

## Do

1. `writers.md`
   a. Every INSERT, UPDATE, DELETE, TRUNCATE or upsert on `g2g_event` and `g2g_audit_log` ANYWHERE: `app/`, `tests/`, `database/`, `routes/`, and the `docs/**/_evidence` scripts of other sessions. Give `file:line` and say whether each is production code, a test, a cleanup script or another session's script. This decides whether append-only triggers are possible.
   b. The writers of every other audit-ish table: `file:line`, function, how actor and tenant are set, same transaction or not.
   c. All callers of `EventRecorder::record` and its wrappers (`GtmAudit`, `LmsAudit`, `TaskAuditService`, `HasCrmAuditTrail::recordCrmAudit`, Automation `Support/Audit.php`, `RoleRightsService::record`, `logCompetencyActivity`, `logPerformanceActivity`, `logOnboardingActivity`). Per module folder: number of call sites, and each classified as `in-transaction` (inside a `DB::transaction` closure or between `beginTransaction` and `commit`), `after-commit` (`DB::afterCommit`, or after the transaction block), `swallowed` (inside a try/catch that does not rethrow) or `bare`. State your method (manual reading for the 6 biggest folders, regex for the rest) and flag the uncertain ones. Two examples per class.
   d. Named versus positional arguments in the callers, and whether ANY caller passes `actingForId` / `acting_for_id` (grep, including the 11th positional argument).
2. `readers.md`: every route and controller that READS those tables (the Audit `GET /api/organization/audit`, `/api/account/activity`, `/api/platform/events/*`, `/api/competency/audit*`, task-management audit-logs, lms governance audit-logs, group visits, talent admin audit-logs, performance activity, `modules/{key}/activity`, `documents/{id}/history`, the CRM `…/history` routes). For each: route, controller@method, middleware, the authorisation check, filters, pagination, and whether the response returns names or raw ids. Then the front-end consumers in `C:\Users\MILAN\Downloads\g2gv0` (read only): `file:line` of each call and which screen it is.
3. `swallowed-failures.md`: search `storage/logs/*.log` (read only; paste no personal data) for failed audit or event writes (`EventRecorder`, `uq_event_idem`, `Duplicate entry`, `g2g_event`, `audit`). Counts by day and by message; which log files exist and their date range.
4. `delegation.md`: how `app/Services/Group/GroupDelegates.php`, the `ResolvesApiIdentity` trait and `GroupController@enter` decide the effective user, and where the real human lives (`tbluser.group_home_user_id`, `group_switch_audit.home_user_id`). Say exactly what a recorder would read to name both people. Give `file:line`.

Report the 5 facts that most change the design.
