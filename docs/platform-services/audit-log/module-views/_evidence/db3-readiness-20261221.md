# db3 (live, 128.199.17.97, MariaDB 10.1.48): is it ready for the module views? (21 Dec 2026)

**Result: nothing had to be written to db3.** The module views need no schema change and no data change there. Everything below was read with SELECT / SHOW only (scripts: scratchpad `db3_probe.php`, `db3_probe2.php`, `db3_modules.php`, `db3_views.php`, kept in the session scratchpad; the logic is the `AuditQuery` / `RouteDeclarations` code of the commit).

| Check | Result |
|---|---|
| Audit migrations `2027_01_15_090000 / 091000 / 092000` recorded | all three present |
| `g2g_event` audit columns (`module`, `sub_module`, `tier`, `outcome`, `actor_kind`, `actor_label`, `subject_label`, `subject_user_id`, `summary`, `data_quality`) | all present |
| Audit code already running on db3 | yes: 3,229 events, last one 21 Dec 09:57 UTC, 616 with a sentence, 84 events on 21 Dec, 223 floor lines (`http.change`) |
| Append-only triggers | 6 present (no update / no delete on `g2g_event`, `g2g_audit_change`, `g2g_audit_seal`) |
| Seals | 56 seal rows |
| Old trails copied into `g2g_audit_legacy` | 2,558 rows (batch `bf-20261215-075218`); rows NOT yet copied from `s_competency_activity_log`, `s_performance_activity_log`, `talent_onboarding_activity_log`: **0** (their newest rows are from 14 Dec / 19 Sep / 19 Aug) -> **no `audit:backfill` is needed** |
| Tables and columns behind the 442 route declarations that read a record | **all exist on db3** (0 missing tables, 0 missing columns): a declared route there writes the rich event, not the generic line |
| Real db3 events no module view would have shown | found and FIXED in code (not in data): keys stamped by older writers (`learning` 60, `certification` 47, `account` 16 stamped + 514 unstamped, `development_plan` 10, `process` 9, `learning_assignment` 3 ...) now belong to a listed module through `config audit.module_aliases`; read-only, the store stays append-only |
| The real new query code against db3's own events (tenant 6, full tier, read-only) | central list 2,863 entries; module views: task 1,724, crm 301, competency 172, hrms 88, lms 12, talent 7, organization 0; 559 entries are central-only (sign-in, platform, roles, documents); the filter list offers no stray key |

What is still the owner's step: **deploy** (pull on the server, `config:clear`): back end first, then the front end. Until the back end is deployed, db3 behaves exactly as before; a front end deployed first shows the whole log with one line saying the module view is not available (never under a module's name).
