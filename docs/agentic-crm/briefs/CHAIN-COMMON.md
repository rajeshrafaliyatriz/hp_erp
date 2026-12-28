# Chain effort (25 Dec 2026): rules every track reads first

Owner-approved plan (the spec, read your workstreams in it): `C:\Users\MILAN\.claude\plans\quote-order-quote-cuddly-toucan.md`.
Evidence of the facts behind it: `../_evidence/module-flow-map-2026-12-25/FINDINGS.md`.
Read `COMMON-RULES.md` first, then this file, then your own track brief. Where this file differs from `COMMON-RULES.md`, this file wins (it is newer).

## Where and what
- hp_erp (Laravel 12, PHP 8.2) at `C:\Users\MILAN\Downloads\hp_erp`, branch `Milan-2`. g2gv0 (Next.js 16, React 19) at `C:\Users\MILAN\Downloads\g2gv0`, branch `milan1`. Both were clean when this effort started.
- NEVER connect to the live host (128.199.17.97, connection `live`/`db3`). Never run `migrate`, `db:seed`, retire commands or any write against ANY real database host, dev included: PHPUnit (in-memory sqlite) is your only database. The caller does the dev rehearsal and the live steps.
- Nothing may send email, SMS, WhatsApp or any message. Never print a secret.
- You do NOT commit, push, stash, checkout, reset, restore, clean or `git add`. The caller commits. You may run `git status`, `git diff`, `git log`, `git grep`.
- You may NOT start other agents (no Agent/Task/workflow tool). If your job is too big, report what is done and stop.
- Another session may leave uncommitted files in a repo. At the start run `git status --short` in both repos and note the baseline. Never touch a file that is not yours. In your report list only your own files.
- Use the Write and Edit tools for files, never shell heredocs. Repo files mix CRLF and LF: match the file's own line endings (use single-line anchors for Edit).

## Shared files (several tracks need a small addition)
Only these may be edited by more than one track: `routes/api.php`, `routes/gtm.php`, `app/Domain/Audit/Routes/Crm.php`, `app/Domain/Audit/Catalogue/Crm.php`, `config/task_link_sources.php` (hp_erp); `services/crm/index.ts`, `types/crm.ts`, `lib/org-accounts/detail-tabs.ts`, `hooks/content-map-crm.ts` (g2gv0). Rules: edit them ONLY with the Edit tool, with a small unique single-line anchor, adding or removing exactly your lines; re-read the region right before the edit; never use Write on them, never reformat. Every other file belongs to exactly one track (your brief names yours). If you need a change in a file that is not yours and not shared, put the exact change in your report and do not make it.

## Tests (one process at a time)
- hp_erp: `bash D:/g2g-wpa1-work/phpunit-lock.sh <one test file>` (the script already passes `--colors=never` and `--no-progress`; do NOT add them; one file per call; it takes about 40-60 s per file; it serialises all tracks). Run only your own files and the neighbours you touched, never the whole suite. Known failures that are NOT yours: `ScholarCloneIcpProposalTest`, `IcpPackResearchTest`, `ProductDrivenDiscoveryTest`, `LeadApiContractTest`, `LeadCampaignAttributionTest`, `SignalFeedFiltersTest::test_a_request_without_the_new_parameters_keeps_its_order_total_and_keys`, `OutreachMailersGateTest` (APP_URL). Compare against the baseline (run the file BEFORE your edit when it matters); do not "fix" them.
- g2gv0: `node --import tsx --test <file>` (never `npx`). Run `node node_modules/typescript/bin/tsc --noEmit -p .` ONCE at the start (record the error count and where) and ONCE at the end: no new error may be yours. ESLint: `node node_modules/eslint/bin/eslint.js <files>` on every file you touched (0 errors). `npm test` globs only `lib/**` and `packages/**`: a test under `components/**` never runs, so new tests go under `lib/`.
- Every new safeguard gets a mutation proof (break it on purpose, watch a named test fail, restore the file byte for byte and `cmp` against a copy taken before). A passing assertion must be one that could fail. When a check of yours fails, suspect your script before the product.
- Save a short evidence file per finished workstream under `../_evidence/<topic>-2026-12-25/` (command + result).

## Product rules that apply everywhere
- No duplicate screens: new abilities go inside the existing screen. Retired addresses become REDIRECT pages (repo convention: see `app/gtm/workflows/page.tsx`), not 404s.
- Menu rows are deleted by the caller's retire command, never hidden (status 0 wipes rights on the next Role & Permissions save). Rows 482, 484 and 444 stay untouched. The Signals screen design (`components/domain/signals/*` layout, `lib/signals-nav.ts`) is frozen except where your brief names a file.
- DB changes: additive, guarded, one migration file per change set, name it to sort after `2027_02_01_090700`, live is MariaDB 10.1 (no JSON column, no `SHOW ... LIKE ?` placeholders, no `->change()`), `down()` removes only what `up()` made. Data changes are artisan commands: dry run default, `--apply`, before-image, `--restore`.
- Match the neighbouring code's style, comment density and naming. No new colours or dependencies. Audit coverage: a NEW write route needs a declaration in `app/Domain/Audit/Routes/Crm.php` (+ `Catalogue/Crm.php` when it has its own event).
- School year of a task row always comes from the tenant's academic year (`CrmMirror\TenantSyear::for()` or the session value the front end already sends), never a calendar year.

## Report back (this is all the caller sees; max ~1200 words)
1. Files added, changed, deleted (yours only). 2. The design as built and every deviation from the brief with its reason. 3. Test commands and counts (before/after for edited files), every mutation with the test that caught it. 4. Evidence file paths. 5. Defects still open with file:line. 6. What you could not verify. 7. Exact shared-file edits you made (file + anchor). 8. What the caller must do next (commands to run, rows to apply).
