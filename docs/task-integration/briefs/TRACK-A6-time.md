# Track A6 — task times read right in every browser zone

Read first: `Docs/task-integration/CONTRACT.md` (C6) and `FINDINGS.md` (Bug 1.2.1). Acceptance line A6: "A task created now reads 'just now' (within 1 minute) in every task screen for a browser in Asia/Kolkata, UTC and America/Los_Angeles, for created and updated times wherever shown (detail, activity, comments, extensions, audit log)."

## Facts already measured (raw evidence in `Docs/agentic-crm/_evidence/task-integration-2026-12-08/`)
- App timezone is UTC; every stored task time is UTC wall clock. The task row API field is already ISO with offset. Comments, activity events, audit rows, extension rows and backlog rows are sent as zone-less strings like `2026-12-08 07:54:08` / `2026-12-08 07:54:49.393`.
- The client parser `relativeTime` (`components/domain/task/task-detail/date-utils.ts:62-75`) and `formatDateTime` (`components/domain/task/extensions/extension-format.ts:40`) treat a zone-less string as BROWSER-LOCAL. Real browser for a 5-minute-old task: Asia/Kolkata "6 h ago", UTC "6 min ago", America/Los_Angeles "just now".
- Correct parsers already exist and should be reused, not re-invented: `lib/workflows/time.ts` `parseServerTime` (zone-less = UTC), and the back-end `iso()` pattern in `app/Http/Controllers/HRMS/TravelVisitController.php:565-573` (`Carbon::parse($v, config('app.timezone'))->toIso8601String()`).

## You own exactly these files (nobody else edits them)
Front end `C:\Users\MILAN\Downloads\g2gv0`:
- `components/domain/task/task-detail/date-utils.ts` (`relativeTime` and any other zone-less parse in it)
- `components/domain/task/extensions/extension-format.ts`
- `components/domain/task/tm-audit-logs.tsx` (the raw `new Date(naive)` near line 295 only)
- `components/domain/task/backlog-board.tsx` (the date parse near line 611 only)
- `components/domain/task/task-workspace.tsx` ONLY the `updated_at?.slice(0,10)` near line 646 (it shows the previous date for 5.5 h after midnight IST on a UTC ISO string)
- new `lib/task/server-time.ts` and `lib/task/server-time.test.ts` (pure functions, node:test)
Back end `c:\Users\MILAN\Downloads\hp_erp`:
- new `app/Support/TaskManagement/ApiTime.php` (static `iso($value): ?string`; null in, null out; zone-less strings read as `config('app.timezone')`; already-ISO strings pass through; Carbon/DateTime accepted)
- the timestamp fields only of `app/Http/Controllers/Api/TaskManagement/ActivityController.php`, `AuditLogController.php`, `BacklogController.php` and `app/Services/TaskManagement/DeadlineExtensionService.php` (about lines 54/67/79, 137/198, 449, 406/408)
- new tests: `tests/Unit/TaskManagementApiTimeTest.php` and, if the existing test patterns allow it on sqlite, one feature test per controller you change (copy the pattern of `tests/Feature/TaskDetailCanFlagsTest.php` or `tests/Feature/MyTasksTodayGroupsTest.php`)
Do NOT edit `WorkspaceController.php` (the lead owns it and will switch its comment timestamp to `ApiTime::iso` himself), `create-task-modal.tsx`, any route file, any migration, or any other file. If you find a fifth place that needs the same change, report it; do not edit it.

## How to work (in this order)
1. Write the failing tests first: front end `lib/task/server-time.test.ts` run THREE times with `TZ=Asia/Kolkata`, `TZ=UTC`, `TZ=America/Los_Angeles` (check empirically that `TZ=` really changes `new Date()` behaviour for node on this Windows machine; if it does not, inject the zone through `Intl`/an explicit offset parameter instead and say so). Cases: zone-less `2026-12-08 07:54:49.393` read at 07:59:49Z must give "5 min ago" in all three zones; ISO with `+00:00`; ISO with `Z`; ISO with `+05:30`; a time in the future up to 60 s ("just now"); null/empty/garbage. Back end: `ApiTime::iso` with `app.timezone` set to UTC and to Asia/Kolkata (zone-less input is read in the app zone and the offset is printed).
2. Make them pass with the smallest change. Then run: `node --import tsx --test lib/task/server-time.test.ts` (three TZ values), `node node_modules/typescript/bin/tsc --noEmit` is slow (2-7 minutes): run it once at the end, not repeatedly; eslint with `node node_modules/eslint/bin/eslint.js <your files>`; PHP: `php vendor/bin/phpunit tests/Unit/TaskManagementApiTimeTest.php` and your feature tests, by file path.
3. Mutation proof for each fix: undo it, name the test that goes red, restore, show green again. Record the commands and outputs.

## Rules (binding)
- Do not start any server and do not call the running servers on 127.0.0.1:8000 or localhost:3000 (the backend is single-threaded; a second client wedges it). Do not touch any database; tests run on sqlite only. Do not commit, push, create branches or worktrees. Do not start sub-agents. Never print tokens.
- Nothing may send email, SMS or webhook.
- Match the surrounding code style and comment density; no new dependencies.

## Report back (one message, plain)
Files changed (path + one line each), tests added with the exact commands and results, mutation proofs, anything you found outside your files, anything you could not verify.
