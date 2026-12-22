# Contract: module views of the Audit Log (21 Dec 2026)

One store, one API, one set of components. A module view is the central Audit Log asked a NARROWER question. Nothing here grants anything: `Visibility.php` is applied first and unchanged.

## 1. API (hp_erp, built and tested 21 Dec: `tests/Unit/Audit/AuditScopeTest.php`, 13 tests)

New optional query parameter on `GET /api/audit/events`, `/mine`, `/history` and `/export` (same validation, same endpoints):

| param | meaning |
|---|---|
| `scope` | the platform module the person is working in: one of `organization`, `hrms`, `talent`, `lms`, `competency`, `task`, `crm` (the keys of `packages/platform-services-core` `DECENTRALIZED_MODULES`). An unknown value is a **422** (validation error), never a silently empty list. |
| `module` (existing) | an audit module key. Together with `scope` it is an AND: it narrows to one **section** of the module. A section outside the scope's group matches nothing. |

`GET /api/audit/facets` gains `scopes` (static, the same for every organisation):

```json
{"scopes":[{"key":"talent","name":"Talent Management","sections":[{"key":"talent","name":"General"},{"key":"recruitment","name":"Recruitment"},{"key":"onboarding","name":"Onboarding"},{"key":"offboarding","name":"Offboarding"},{"key":"performance","name":"Performance"},{"key":"mobility","name":"Mobility and succession"}]}, ...]}
```

The scope names and sections are the single source of the map (config `audit.groups`). The front end must NOT keep a second copy of the section names or of which audit modules belong to which scope; it may keep a map from a PAGE PATH to a section key (it knows its own routes).

Sections today (config/audit.php `groups`): organization {organization}; hrms {hrms, leave, attendance, payroll}; talent {talent=General, recruitment, onboarding, offboarding, performance, mobility}; lms {lms}; competency {competency}; task {task}; crm {crm=Sales and marketing, support, signals}.

Not in any view (central log only): documents, sign-in, roles and permissions, audit, platform services, imports.

An OLD backend (not yet deployed with this change) ignores `scope` and returns the whole central list, and returns no `scopes` in facets. The front end must therefore only trust a module view when `facets.scopes` contains the requested key; otherwise it shows the central list with one plain line that the module view is not available on this server yet. It must never show the unfiltered list as if it were a module's records.

## 2. Front end (g2gv0, track F)

- The down-arrow dropdown (`PlatformServicesSubheader`, fed by `packages/platform-services-core/src/registry.ts`) lists "Audit Log" for every module that has a module view, linking `/platform-services/audit-log?module=<scope>` (plus `&section=<audit module key>` when the page the person is on is inside a section). It appears only for a person who holds the Audit right (the same check the central screen uses), never for others.
- URL contract of the screen: `?module=<scope>` and optional `&section=<audit module key>`. The screen reads them as the INITIAL filters, sends `scope=<scope>` and `module=<section>` to the API, shows the module name as a visible chip with an "All modules" action that clears both, and a "Section" choice built from `facets.scopes[scope].sections`. Changing a filter keeps the scope. No manual module selection is needed to open the view.
- Module detection: reuse `useCurrentPlatformModule()` / `lib/platform/module-scope.ts`. Close its known gap (HRMS leave/attendance/payroll paths). Add `auditSectionForPath(scope, pathname)` -> section key or null, from the real route tree and menu paths (read them; do not guess).
- Same components as the central screen (`AuditEntries`, `AuditPanel`, `useAuditFeed`, `audit-filters`); no second list, no second drawer. Existing screens that work are not redesigned.
- Design: compact, no explanatory paragraphs, one accent, 4 px scale. Apply the `unslop` skill, then `web-design-guidelines` to review only the changed header/filter area. Screenshots at 1440 and 390 px are produced later by the browser run (not by this track).

## 3. Safety rules every track follows

- Same people as the central Audit Log. Never widen `Visibility`. The module key is set by the server; the browser only asks for less.
- Secrets never shown or stored (see `config/audit.php` `classify`).
- Other sessions are active. Run `git status --short -- <file>` before editing a file; if another session has uncommitted changes in it, do NOT edit it; report it instead. Use Edit, never overwrite a whole existing file. No commits, no `git stash/checkout/reset/clean`, no worktrees, do not start other agents, no dev servers, no writes to any database except what a track's brief names.
- Tag every claim in a report: `verified` / `read in source` / `inferred` / `unverified`.

## 4. The oracle (track O)

`Docs/platform-services/audit-log/module-views/_evidence/oracle/`: the database-differential oracle. The dev database has `log_bin=ON`, `binlog_format=ROW`, `binlog_annotate_row_events=ON` and the `dev_db` user can read it remotely (`C:\xampp\mysql\bin\mysqlbinlog.exe --read-from-remote-server`, verified 21 Dec). A transaction is attributed to the action by its connection (`thread_id`), so other sessions' writes are excluded exactly. For each real action: tables the ENGINE changed vs `g2g_event` rows the app wrote. Details in the track brief.
