# Commands and traps (copy the form, change the paths)

Shell: Git Bash for `bash`/`git`/`python`; PHP is `C:\xampp\php\php.exe`. Run every command from the repository root unless a line says otherwise. **A timeout or empty output is NOT a pass: wait for the result line (`OK (` or `FAILURES!` or `ERRORS!`).** Long runs: start them in the background writing to a file under the scratch folder you are given, then read the last lines.

## A. Back-end tests (only through the lock wrapper)

```
bash D:/g2g-wpa1-work/phpunit-lock.sh tests/Unit/Automation tests/Feature/Automation
bash D:/g2g-wpa1-work/phpunit-lock.sh tests/Unit/MariaDb101SafetyTest.php tests/Feature/Platform tests/Feature/Leave tests/Feature/Talent
bash D:/g2g-wpa1-work/phpunit-lock.sh --filter test_name path/to/SomeTest.php
```
Expected on 16 Dec: the first `627 tests / 2,851 assertions`, the second `239 / 1,645`. The wrapper waits for `D:\g2g-wpa1-work\phpunit.lock` (one PHPUnit at a time in the tree, shared with every session) and removes a lock older than 20 minutes: **never delete the lock by hand.** The whole suite does not fit PHP's 300 s limit: run it in chunks by folder. In Git Bash a filter starting with a slash is mangled: write `--filter '(A|B)'`, not `'/(A|B)/'` (it runs NO tests and exits 0).

## B. Front-end tests (in `C:\Users\MILAN\Downloads\g2gv0`; never `npx`)

```
node --import tsx --test <test files>                 # pure tests and screen tests: name the files (e.g. lib/automation/**/*.test.ts and the screen tests under components/domain/automation/)
node --import tsx --test "lib/**/*.test.ts" "lib/**/*.test.tsx" "packages/**/*.test.ts"   # what `npm test` runs (package.json); it does not cover the screen tests under components/
node --import tsx --test "lib/automation/**/*.test.ts" "lib/automation/**/*.test.tsx" "components/domain/automation/**/*.test.tsx" "components/domain/automation/**/*.test.ts"   # the automation baseline: 977 tests, 977 pass on 16 Dec (about 1 minute)
node node_modules/typescript/bin/tsc --noEmit -p .    # the repo has old unrelated errors: read only your own files
node node_modules/eslint/bin/eslint.js <your files>
node scripts/dead-controls.mjs <your folders>         # read the script's first lines for its arguments; must report 0
```
`assert.equal(domNodeA, domNodeB)` can run out of memory on failure: use `assert.ok(a === b)`.

## C. Mutation proof (breaks a file on purpose and restores it byte for byte)

```
python docs/platform-services/workflows-schedules/_evidence/mutation/mutate_automation_backend.py [QR-106 ...]     # holds the PHPUnit lock; no ids = all
python docs/platform-services/workflows-schedules/_evidence/mutation/mutate_automation_frontend.py --nobody-is-editing [--operators N] [--seed S] [FM-32 ...]
```
Add your mutants to the lists at the top of each script (the back end's are tuples `(id, what, file, [(exact text, replacement)], targeted tests)`; the front end's are in `frontend-mutants.json`). A mutant must be CAUGHT; SURVIVED means a test is missing (or the mutant is equivalent: say which); INVALID proves nothing and is fixed, not counted. **While a run is going, nobody edits the mutated files and nobody commits.**

## D. Real stack, sentinel data, real browser

- Sentinel organisations 99201/99202 on DEV only: `docs/platform-services/workflows-schedules/_evidence/e2e/sentinel_seed.php`. **Read the header of every script in `_evidence/e2e/` and `_evidence/db/` before running it.** Useful fixtures: `e2e_approval_db.php`, `older_items_fixture.php`, `e2e_onboarding_db.php`; end-to-end passes: `e2e_approval.py`, `e2e_onboarding_step.py`.
- Servers: `php artisan serve --port=8010` (single-threaded: run probes ONE AT A TIME; two at once wedge it). Next 16 allows one dev server per folder: if another session's runs on 3050, do not stop it; point the browser at it. Stop only the servers YOU started.
- Browser: `_evidence/browser/wf_browser_lib.cjs` (Playwright-core with the system Chromium) and the pattern of `wf_pass_13_onboarding_step.cjs`. Auth is two `localStorage` keys plus a cookie (the library's header says which). Use `localhost` consistently: `127.0.0.1` gives a blank page. Every PASS must throw on mismatch. Check 1440 px and 390 px; run axe-core; no console or request errors.
- **Cleanup order, then check:** `older_items_fixture.php clean` and `e2e_onboarding_db.php clean` BEFORE `sentinel_cleanup.php`, then `sentinel_cleanup_graph_outbox.php`; `sentinel_remaining_check.php` must show 0 rows. Delete minted tokens.

## E. Databases (connections: `mysql` = dev, `live` = db3)

- Every probe's FIRST statement: `SET SESSION TRANSACTION READ ONLY`. Ready-made read-only scripts in `_evidence/db/`: `migration_parity_dev_vs_live.php`, `my_objects_dev_vs_live.php`, `live_clock_look.php`, `live_clock_cadence.php` (the gaps between the last `automations:tick` rows), `triage_counts.php` (jobs, events without a delivery, ledger rows left open) and `main_vs_live_migrations.php <file>` (the file lists migration names; make it with `git ls-tree --name-only origin/main database/migrations/ | sed 's#.*/##'`).
- A write on dev or db3 follows `DB-RULES.md` in full (section 3 of `00-READ-ME-FIRST.md`).

## F. Git (shared checkout)

```
git -C <repo> status --short -- <ONE path>            # one path at a time
git fetch origin                                      # in BOTH repositories
python docs/platform-services/workflows-schedules/_evidence/tools/commit_private2.py <message file> [--override path=<file>] [--allow-delete <path>] <path> [<path> ...]
```
Set `COMMIT_ROOT` to the repository (`C:\Users\MILAN\Downloads\hp_erp` or `...\g2gv0`) and **edit the `TMP_INDEX` line of a copy of the script to a writable scratch path** (its README is beside it). It commits only the named paths, never pushes, and points the shared index at the same blobs afterwards. Write the message file with a file-writing tool (a heredoc can swallow backslashes). End it with the attribution line YOUR harness gives (do not use Claude's).
**After every commit:** `python -I docs/platform-services/workflows-schedules/_evidence/tools/leak_check.py` (read only; fetch both repositories first), and for each committed path compare `git rev-parse HEAD:<p>` with `git hash-object --path=<p> <p>`. ` M` in `git status` on a file you just committed does NOT prove a leak (the script sets the shared index to the committed blobs): compare the hashes.
Push: `git push origin Milan-2` (or `milan1`), never force. PR: `gh pr create --base main --head Milan-2 --title ... --body-file <file>`; end the body with the attribution line your harness gives.

## G. Traps that already cost time

- **A mutation run in the background leaked a mutant into a commit that reached `main`** (QR-101, `LOCK_SECONDS` 10 instead of 60). No commit while a run goes on.
- Rights and tenants: `tbluser.status` is `1/0` (`= 'active'` returns the DISABLED users); `sub_institute_id` in rights and menu tables is text/NULL/CSV (use `visibleToTenant`, never `IS NULL OR = tenant`); `role_key` is NULL on the app host (use `RoleKey`, not `whereIn('role_key')`); `RoleKey::satisfies` takes `'admin'`, not `'administrator'`; a list that is stricter than its detail makes rows 404 on open.
- MariaDB 10.1: no JSON, no `SKIP LOCKED`; a UNIQUE index, not a coarse key, enforces idempotency; `INSERT IGNORE` truncates; `QueryException` is a `RuntimeException`, so mutate every protecting layer.
- Time: PHP's time-zone data here is 2023.3 (the six tested zones are exact; Asia/Almaty and a few others fire an hour wrong). Store `next_fire_at` in UTC.
- Windows: a text-mode Python write turns LF into CRLF (use binary mode or an edit tool); a heredoc collapses backslashes; Git Bash rewrites a leading-slash argument (set `MSYS_NO_PATHCONV=1`); `grep -c $'\r'` counts every line (detect CRLF per file with Python).
- Front end: an unmemoised `getLaravelContext()` in an effect's dependencies is an infinite fetch loop; a text box in a Popover inside a Dialog needs the focus-scope fix; `&apos;` after a tag loses its leading space (write `{' '}`); a dropdown inside a dialog needs the wheel fix; `changeView()` in a bare effect can unmount FullCalendar (use `queueMicrotask`); a dev route that 404s although the file exists = a stale route table, restart.
- New organisations appear on db3 mid-work (each gets six empty standard roles): re-measure a count before you quote it. Counting rows on live overstates people: filter `deleted_at`, `status`, `last_login`.
- An agent's report is `agent-read`: check two of its claims in source. Green tests missed three false claims once: tabulate each sentence of a document against the rows it describes.
