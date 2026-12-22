# P1-C: the mutation universe and the coverage matrix (route table, code reading, SELECT-only database)

Read `AGENT-RULES.md` first. Your folder: `docs/platform-services/audit-log/_evidence/coverage/`. Prefix `P1C_`. You may write PHP scripts there. Database: `SELECT` only on dev.

## Do

1. `au_route_universe.php`: re-runnable; boots the app (copy the bootstrap lines from `docs/platform-services/roles-permissions/_evidence/rp_e2e_seed.php`; the repo root is five `..` up from your folder). Use the Illuminate Router (`Route::getRoutes()`), not artisan output parsing. Keep routes whose methods include POST, PUT, PATCH or DELETE. For each: methods, uri, name, action (`Controller@method` or Closure), middleware list, controller file. If route registration fails because another session is mid-edit, say which file, retry once later, and never edit it.
2. For every controller method, use Reflection (file, start line, end line) and read the method body. Count: raw writes (`DB::table(...)->insert|update|delete|upsert|insertGetId|updateOrInsert|truncate`, `DB::insert|update|delete|statement`); Eloquent writes (`->save(`, `::create(`, `->update(`, `->delete(`, `->forceDelete(`, `->restore(`, `->sync(`, `->attach(`); recorder calls (`EventRecorder`, `GtmAudit::record`, `LmsAudit::record`, `taskAudit`, `TaskAuditService`, `recordCrmAudit`, `logCompetencyActivity`, `logPerformanceActivity`, `logOnboardingActivity`, `Audit::record`, `RoleRightsService`). Follow ONE level of delegation (`$this->xService->m(`, `app(X::class)->m(`): when the callee contains a recorder call say `delegated`, say how you resolved the callee, and list the unresolved. Classify each method: `recorded`, `delegated`, `unrecorded-writes`, `no-writes-found`.
3. Module: (a) the controller namespace under `App\Http\Controllers`; (b) a best-effort `menu_guess` from `tblmenumaster_g2g` (`SELECT id, name, parent_id, access_link`, whatever the real columns are) by matching the route uri to `access_link`; mark `unmapped` honestly.
4. Outputs:
   - `route-universe-dev.json`, one object per route.
   - `coverage-matrix.md`: module × mutating routes × raw writes × Eloquent writes × recorded / delegated / unrecorded-writes / no-writes-found, totals, and the 15 largest `unrecorded-writes` modules.
   - `out-of-band-writers.md`: artisan commands, queue jobs, scheduled closures in `routes/console.php`, importers such as `UserImportController`, listeners and observers that write. Give `file:line` and say whether each records an event.
5. Validate your own script: pick 10 mutating routes at random from the output, open each method, and show in a table whether your classification was right. Fix the script if it was wrong more than once.

Report the 5 facts that most change the design, and the exact command to re-run.
