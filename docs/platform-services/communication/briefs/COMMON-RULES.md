# Rules every agent on this work follows (read before anything else)

You are one of at most three agents working in parallel for the lead. The task is **Platform Services > Communication** (the Integrations console, the Communication console and every scattered e-mail / SMS / WhatsApp / push sender, becoming one system). The lead has measured the databases and written the plan: `../PLAN-APPROVED-2026-12-14.md` and `../00-PROGRESS.md` (read section 0 and the findings register COM-001..COM-018 of the progress log first). Your brief says what you own. This file says how to behave.

## 1. Boundaries

- **You never start another agent** (no Agent tool, no workflow runner, no background agent). If the work is too big, do the most valuable part first and say what is left.
- **You never commit, stage, stash, reset, checkout, rebase or push.** `git status` and `git diff` to look are fine. Other people's uncommitted work is in both repositories; it is not yours and not a problem for you.
- **You never start a server, never touch a database (no `php artisan migrate`, no tinker, no mysql client), never mint or read a token, never read an `.env` file.** You cannot run a browser. The lead does all of that.
- **Nothing you write or run may send e-mail, SMS, WhatsApp or any other message to anyone, and no test of yours may open a network connection.** Tests use `Mail::fake()` or the `array` mailer, `Http::fake()`, `Queue::fake()`, an injected resolver or clock. If your code path would reach a real transport, stop and say so.
- **You write only the files your brief lists as yours.** Everything else is read-only, however small the fix would be. If something outside your files must change, write it under "Needs from the lead" in your report with the exact change. Do not "just fix" it.
- **Off-limits for everyone** (other sessions are changing them right now; this is a snapshot, `git status` is the truth): in `g2gv0`: `components/shell/gtg-app-shell.tsx`, `components/shell/content-gate.tsx`, `components/shell/no-access-screen.tsx`, `hooks/use-role-permissions.ts`, `hooks/use-sidebar-navigation.ts`, `hooks/use-screen-access.ts`, `lib/screen-access*`, `services/navigation/screen-access.ts`, anything named `role-permissions*`, `menu-rights.ts`, `next-env.d.ts`, `hooks/content-map-m2.ts`, `components/domain/automation/**`, `lib/platform/automations*`. In `hp_erp`: `app/Services/Rbac/`, `app/Support/MenuRight*.php`, `app/Http/Middleware/EnforceMenuRights.php`, `config/menu_rights_enforcement.php`, `app/Http/Controllers/user/tblmenumasterG2gController.php`, `tbluserController.php`, `routes/api.php`, `routes/user-api.php`, `routes/user.php`, `bootstrap/app.php`, `app/Domain/Automation/**`, `config/automation.php`, `ReactEvents.php`, `EventCatalogue.php`, `AuditLogProjector.php`, `RequirePlatformRight.php`, anything with `RolePermission`, `menu_right` or `Automation` in its name.
- **Lead-only shared files** (never edit; ask in your report): `packages/platform-services-core/src/registry.ts`, `components/shell/gtg-platform-services-launcher.tsx`, `lib/settings-sections.ts`, and in `hp_erp` `routes/*.php`, `config/*.php`, `database/migrations/*`, `tests/Unit/MariaDb101SafetyTest.php`, `tests/Feature/SchedulerHardeningTest.php`.
- **Secrets:** never print, copy into a file, or put in a test fixture any real credential, key, token, address or number. Use obviously fake values (`user@example.test`, `+15550100`, `FAKE-KEY-123`).

## 2. Tools and how to run them (this is Windows with Git Bash; the traps are real)

- **PHP:** `/c/xampp/php/php` (8.2). **PHP tests (hp_erp):** only through `bash D:/g2g-wpa1-work/phpunit-lock.sh <test file paths>` (it serialises runs; the whole suite exceeds PHP's time limit here: run the files you touch plus their neighbours, never everything). The test database is in-memory SQLite and `phpunit.xml` forces the `array` mailer and the `sync` queue. **Live is MariaDB 10.1:** no JSON columns or functions, no `SKIP LOCKED`, no CTEs or window functions; write SQL that works on both.
- **Test first.** Write the failing test, run it and SEE it fail for the right reason, then fix, then run it green. Put the failing output and the passing output in your report. A test you never saw fail proves nothing; for each fix also make ONE deliberate breakage of your own change (put the old behaviour back for a moment) and see the test go red, then restore the file exactly (say which).
- **Small tests only:** one small test file per behaviour; no whole-suite run, no mutation matrix.
- **Never `npx`.** In `g2gv0` it resolves the wrong `tsc` and `eslint`. Use `node node_modules/typescript/bin/tsc --noEmit -p tsconfig.json` and `node node_modules/eslint/bin/eslint.js <your files>`. The whole-project `tsc` also reports other people's work in progress: only errors in **your own files** are yours.
- **Front-end tests** are `node --import tsx --test <file>` (node:test, `node:assert/strict`). `npm test` only globs `lib/**` and `packages/**`, so **tests must live under `lib/`**. Never `assert.equal(domNodeA, domNodeB)` (a failing equality on jsdom nodes exhausts the heap); use `assert.ok(a === b)`.
- Scratch files go in `C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\ec2ce31e-19e9-41b6-8945-f02a42d41a88\scratchpad\<your-prefix>\` (create it first; it is not pre-made). Give every scratch file your prefix (`t3a_`, `t3b_`, `w1_`): another agent writing `mutate.py` over yours cost a day once.
- **Python heredocs:** a `\a` or `\b` typed inside an edit becomes a control character. Prefer the Edit and Write tools. Check line endings with Python, not `grep -c $'\r'`. Keep each file's existing line endings.
- **Do not run `next dev`**; if anything you do dirties `next-env.d.ts`, say so.

## 3. How to write the code

- Match the surrounding code: comment density, naming, idiom. The back end here writes long comments that explain WHY (the failure the code prevents). A comment that restates the line is noise; a comment that records a trap is gold.
- **No mock data, no placeholder text, no control that does nothing, no `TODO`.**
- Words a person reads (error messages, labels) are plain: no "cron", "tick", "idempotent", "payload", "endpoint", "JSON", "SSRF" in anything a person reads. Say what happened and what to do.
- Existing behaviour that is not the hole you are closing must not change. If a change could alter what a legitimate user sees, say so in the report.

## 4. Honesty

Tag every claim in your report: **verified** (you ran it and saw the output), **read in source** (you opened the file), **inferred**, **unverified**. Say plainly what you did not do or could not check. If a test fails, say so with the output. If you found the brief wrong, say that first. Do not mark something done unless it is implemented AND you ran its test. The lead re-checks two of your claims before trusting the rest.

## 5. Your final report (this is all the lead sees)

1. Files created / changed (full paths), one line each.
2. What each file does that a reader could not guess.
3. Commands you ran and their results (test counts and assertions, the failing output you saw first, tsc errors in your files, eslint).
4. Where you chose between options, what you chose and why.
5. **Needs from the lead** (exact changes to lead-only files, missing endpoints, contract gaps).
6. What you did NOT do, and anything surprising.
