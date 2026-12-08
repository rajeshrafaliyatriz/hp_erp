# Common rules for every track of the unified task display (8 Dec 2026, wave 2 of the work)

You are one of up to three agents working at the same time in the same two folders: backend `C:\Users\MILAN\Downloads\hp_erp` (branch Milan-2) and front end `C:\Users\MILAN\Downloads\g2gv0` (branch milan1). Both trees contain a lot of uncommitted work of this effort; that is normal.

## What the work is, in four sentences
"Task Management is the one place for every employee's work." One `task` row is the single source of truth; a row in `task_links` says which CRM record / ticket / calendar event it stands for. The owner has now decided that an **organization owner** is an **ongoing responsibility** (no due date, never completed by the person, moves with the owner, ends when there is no owner) and that **every screen, count and report that shows tasks must show the same task the same way, once**. The three audits `Docs/task-integration/audit/AU1-backend-readers.md`, `AU2-front-end-screens.md`, `AU3-counts-permissions-sync.md` list every place that must change; your brief names the rows that are yours.

## Read first (in this order)
1. `Docs/task-integration/CONTRACT.md` - C1 to C10. **C9 and C10 are binding** (kinds, refusals, API shapes, visibility, display).
2. Your brief, then the audit rows it names.
3. `app/Services/TaskManagement/LinkedTaskService.php` - the foundation, finished and mutation-proven by the lead. Use it; do not edit it. What you can call: `nature($type)`, `ongoingTypes()`, `isOngoing($tenant,$task)`, `ongoingRefusal($tenant,$task,'complete'|'date'|'extension'|'project'|'delete'|'dependency'|'recurrence')`, `notOngoingSql($alias)` / `whereNotOngoing($query,$alias)`, `visibleToSql($alias,$viewerId,$privileged)` / `whereVisibleTo(...)`, `describe()` / `describeMany()` (they return `{type,id,label,url,kind}`), `moveTaskStatus()`, `enabled()`. Every SQL helper returns `'1 = 1'` (or does nothing) when linked tasks are off, which is the case on the live server today: your code must behave exactly as before there.
4. `app/Services/TaskManagement/TaskStatusWriter.php::moveTo` already refuses COMPLETED for an ongoing task and honours `from_source`.

## Binding rules
- **No servers, no HTTP calls to any running server** (ports 8000/8001/3000 are not yours; a second client wedges the single-threaded backend). **No database writes anywhere**: tests use sqlite in memory. The only database access you may use is the read-only runner `php C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/3e571a9e-0832-4d1d-9a4f-73a2febc59b0/scratchpad/ro.php <mysql|live> <file.sql>` (SELECT/SHOW/DESCRIBE only, statements separated by `;;`) to read real column names and values. Live is MariaDB 10.1 and not strict (no JSON functions, nothing newer); dev is strict 10.11. `tbluser.status` is 1/0.
- **Nothing sends anything**: no email, SMS, webhook, notification. Never call `LegacyTaskController`/`front_desk\taskController` write paths from new code.
- **No commits, no branches, no worktrees, no sub-agents, no pushing.** Never print a token or a password.
- **Own files only.** The list in your brief is exact. If you need a change in a file you do not own, do NOT make it: write in your report which file, which line, what and why.
- **Failing test first, then the fix, then a mutation proof for each rule** (undo the rule, name the test that goes red, restore byte-identical). Helper: `bash C:/Users/MILAN/AppData/Local/Temp/claude/c--Users-MILAN-Downloads-hp-erp/3e571a9e-0832-4d1d-9a4f-73a2febc59b0/scratchpad/mutate.sh <test-file> <label> <target-file> '<perl substitution>'` (run from anywhere; it works in the backend folder; use SINGLE quotes and `\$` for a PHP variable, `.` for a quote character). It prints the failing test names and "restored identical". A mutation that "DID NOT APPLY" proves nothing - fix the pattern.
- **Run tests by path**, never the whole suite: `php -d max_execution_time=0 vendor/bin/phpunit tests/Feature/<File>.php --no-progress --colors=never`. PHPUnit here uses sqlite in memory, which hides foreign keys and strict-mode errors: where you write a column, check it exists on the real tables with the read-only runner.
- **Shell trap that has bitten this effort five times:** `node -e`, bash heredocs and `sed` strip or double backslashes, so PHP namespaces (`App\Services\...`), regexes and `\x27`-style escapes arrive mangled. Make code edits with the Edit/Write tools, never with a scripted replace of code containing backslashes. After any scripted edit run `php -l <file>`.
- Match the surrounding style and comment density. These files are large and carry long explanatory comments: keep yours short and say WHY. Do not reformat or move code you are not changing.
- **Tag every claim** in your report: *verified* (you ran it), *read in source* (file:line), *inferred*, *unverified*.
- Hospital rule of this effort: never mark something done that you did not run. If a test cannot run, say so.

## What "done" looks like
Tests you wrote and the existing neighbours pass, each rule is mutation-proven, `php -l` is clean on every PHP file you touched, and your report (below) is written to `Docs/task-integration/tracks/<TRACK>-report.md` AND returned as your final message.

## Report (plain, under 120 lines)
Files changed (path + one line each); the audit rows you closed and the ones you did not (with the reason); tests added (names) with exact commands and results; mutation proofs (label -> red test); anything you found outside your files; what you could not verify; decisions you took that the lead should know.
