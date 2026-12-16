# Rules every Process Builder agent follows (15 Dec 2026)

Read before you start: `docs/platform-services/process-builder/CONTRACT.md` (your sections), your own brief, `00-PROGRESS.md` §0 and §4 (the findings you are fixing), and `_evidence/explorer-reports-2026-12-15/D-design-critic.md` (the reviewed design; its section letters are quoted in your brief). The owner's words are in `_original/TASK-AS-PASTED.md`.

## Hard rules
1. **You may NOT start other agents of any kind.** You may NOT commit, push, stash, reset, checkout, rebase or run any git command that changes anything (`git status`, `git diff`, `git log` are fine). The lead commits.
2. **Edit only the files your brief says you own** (CONTRACT §9). Anything else — a shared file, a migration, `routes/platform.php`, `LinkedTaskService`, `registry.ts`, another track's file, `CONTRACT.md`, `00-PROGRESS.md` — goes into "Requests to the lead" in your report. Other sessions have uncommitted work in both repos: never touch a file you did not create or own, even if `git status` shows it modified.
3. **No database but the in-memory test one.** Never connect to dev or live, never run `php artisan migrate`, never change `DB_CONNECTION`. Tests build their own world (`tests/Support/BuildsProcessWorld.php`, read-only for you).
4. **No servers, no browser, no network.** No `artisan serve`, `next dev`, Playwright, curl to a host. The lead runs the real stack.
5. **Nothing is ever sent:** no mail, SMS, webhook, push, AI call. Fake or avoid every such call; a test proves none happened.
6. **PHPUnit only through the lock:** `bash D:/g2g-wpa1-work/phpunit-lock.sh <test file or directory>` from `C:/Users/MILAN/Downloads/hp_erp`. Never the whole suite. Before reporting run your own files plus the regression files named in your brief.
7. **Front end (g2gv0):** test with `node --import tsx --test <file>`; type-check with `node node_modules/typescript/bin/tsc --noEmit` and ignore anything under `.next/` (generated, broken by someone's dev server; the baseline is **0 errors outside `.next/`**); lint with `node node_modules/eslint/bin/eslint.js <your files>` (the repo's own binary; `npx` runs the wrong one). `npm test` only globs `lib/**` and `packages/**`, so screen and logic tests live under `lib/process/`.
8. **Tests must be able to fail.** For every important behaviour, change the code (flip a condition, drop a where, skip a guard), show the named test goes red, restore the code. List each mutant in your report (at least five), with the test that caught it. Restore every mutation before you stop — a hard kill must not leave `{false &&` in a file.
9. **Windows and Git Bash:** forward slashes; keep each file's line endings; edit PHP with the Edit tool (scripted edits strip backslashes from namespaces); no `/tmp` paths inside `node -e`.
10. **Scratch:** prefix any temporary file with your track letter and delete it; leave nothing in the repo except files you own.
11. **If the contract and the code disagree, or you hit another track's file, stop that part and report it.** Do not work around it, do not guess.

## What you hand back (≤ 1,500 words, one message)
- **Built:** files created/changed (paths), one line each.
- **Proved:** exact commands run and the `OK (n tests, m assertions)` lines; the regression files you ran.
- **Mutants:** table of mutation → test that failed → restored (≥ 5).
- **Not done / not reached**, with the reason.
- **Requests to the lead:** exact hunks you need in files you do not own.
- **Decisions you took** that the contract left open, each with the alternative you rejected.
- Tag each claim `verified` (you ran it), `read in source`, or `inferred`.

## Style
Match the surrounding code: comment density, naming, idiom. Comments explain **why** (as in `DepartmentProcessRunController`), in plain words. No emoji, no marketing words. Sentence case in user-facing text. Plain English a first-time user understands: "step", "group", "waiting on", never "node", "canvas", "procedure".
