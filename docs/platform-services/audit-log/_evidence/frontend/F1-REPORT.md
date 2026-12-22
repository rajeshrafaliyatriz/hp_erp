# F1 report: Audit Log front end (g2gv0, branch milan1)

Built to the contract. Nothing was run against the real API or rendered in a browser (unverified). Nothing committed or staged.

## Created (g2gv0)
- `services/audit/{types,index}.ts`: typed client (events, events/{id}, facets, history, mine, health, export URL plus an authenticated CSV download).
- `lib/audit/format.ts`, `format.test.ts`, `use-debounced.ts`: day groups (Asia/Kolkata), times, actor words, change display, "details not recorded", filter chips and params, health sentences.
- `components/domain/audit/`: filters, person filter, list, drawer, entries (list plus drawer; focus returns to the row), timeline, health strip, export button, two hooks.
- `app/platform-services/audit-log/page.tsx` and `_components/{audit-panel,tab-strip}.tsx`: tabs Audit log, My activity, Pipeline, by `access.audit` and `access.eventBus`.
- `app/platform-services/event-bus/_components/event-bus-console.tsx`: console body moved unchanged (step 5's example path, outside the four listed folders).

## Changed (existing)
`event-bus/page.tsx` (thin wrapper), `audit-section.tsx` (pointer card), `registry.ts` (audit is own-route; event-bus `listed: false`), and in `packages/platform-services-core/src/`: `types.ts` (+ `listed?: boolean`) and `sections.ts` (`servicesInSection` skips `listed === false`). These two are not on the write list; step 7 said to add the field and honour it where entries are listed. All five were clean in `git status` first.

## Ran
- `format.test.ts`: 32 of 32 pass (verified).
- eslint on my files: clean (verified).
- Whole-project tsc: hit the 4-minute limit, no output, unfinished (verified). Fallback: tsc scoped to my files and their imports (1,403 files, all 21 of mine) exited 0 (verified).

## Not run
Dev server, browser, real API, full suite, a 390 px check.

## Contract gaps and judgement calls
1. The list key is unnamed in the contract; `AuditQuery::page` returns `entries` (read in source). The client also accepts `events`.
2. `can_export` is on `/facets` in `AuditQuery::facets` (read in source). Export shows only when exactly `true`.
3. Raw values: the contract says `technical`; `AuditQuery::find` puts `before_raw`/`after_raw` on each change. Both are read.
4. `/events/{id}` needs the Audit right, so a My activity or history row opened without it shows the row's own data and says so. `/mine/{id}` or `/history/{id}` would fix it (back-end call).
5. No people search in the contract: the person filter uses the Employee Directory read (`GET /employees-management?q=`); people it hides do not come up.
6. Zone fixed at Asia/Kolkata (the session carries none).
7. `PlatformShell`, not `ServiceShell`, which would add an "Open Audit log" button pointing at itself.
8. The `/platform-services` index still lists Activity feed; the launcher's `case 'event-bus'` is now dead code. Left alone.
