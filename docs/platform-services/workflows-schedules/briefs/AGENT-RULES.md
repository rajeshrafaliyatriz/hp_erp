# Rules every agent on this work follows (read before anything else)

You are one of at most three agents working in parallel for the lead. The task is **Platform Services > Workflows and Schedules** (the two nine-grid menus, now one system). The lead has already built, tested, committed and migrated the back end. Your brief says what you own. This file says how to behave.

## 1. Boundaries

- **You never start another agent** (do not use the Agent tool, any workflow runner, or a background agent). If the work is too big, do the most valuable part first and say what is left.
- **You never commit, stage, stash, reset, checkout, rebase or push.** `git status` and `git diff` to look are fine. Other people's uncommitted work is in both repositories; it is not yours and not a problem for you.
- **You never start a server, never touch a database, never mint or read a token, never read an `.env` file.** You cannot run a browser. The lead does all of that.
- **You write only the files your brief lists as yours.** Everything else is read-only, however small the fix would be. If something outside your files must change, write it under "Needs from the lead" in your report with the exact change. Do not "just fix" it.
- **Off-limits for everyone** (another session is changing them right now): in `g2gv0`: `components/shell/gtg-app-shell.tsx`, `components/shell/content-gate.tsx`, `components/shell/no-access-screen.tsx`, `hooks/use-role-permissions.ts`, `hooks/use-sidebar-navigation.ts`, `hooks/use-screen-access.ts`, `lib/screen-access*`, `services/navigation/screen-access.ts`, anything named `role-permissions*`, `menu-rights.ts`, `next-env.d.ts`, `hooks/content-map-m2.ts`. In `hp_erp`: `app/Services/Rbac/`, `app/Support/MenuRight*.php`, `app/Http/Middleware/EnforceMenuRights.php`, `app/Http/Controllers/user/tblmenumasterG2gController.php`, `tbluserController.php`, `routes/api.php`, `routes/user-api.php`, `routes/user.php`, `bootstrap/app.php`, anything with `RolePermission` or `menu_right` in its name.
- **Lead-only shared files** (never edit; ask in your report): `packages/platform-services-core/src/registry.ts`, `components/shell/gtg-platform-services-launcher.tsx`, `lib/platform/workflow-tabs.ts`, `lib/platform/icons.tsx`, `app/platform-services/workflow/page.tsx`, `app/platform-services/workflow/WorkflowTabs.tsx`, and in `hp_erp` `routes/*.php`, `config/*.php`, `database/migrations/*`.
- Nothing you write may send e-mail, SMS or any message to anyone. A "notify" is an in-app notice only.

## 2. Tools and how to run them (this is Windows with Git Bash; the traps are real)

- **Never `npx`.** It resolves the wrong `tsc` and `eslint` in `g2gv0`. Use `node node_modules/typescript/bin/tsc --noEmit -p tsconfig.json` and `node node_modules/eslint/bin/eslint.js <your files>`. The whole-project `tsc` also reports other people's work in progress: only errors in **your own files** are yours; do not fix the others.
- **Front-end tests** are `node --import tsx --test <file>` (node:test, `node:assert/strict`, jsdom wired by hand: copy `lib/platform/workflow-tabs-screen.test.tsx`). `npm test` only globs `lib/**` and `packages/**`, so **tests must live under `lib/`** to be picked up. Never `assert.equal(domNodeA, domNodeB)`: a failing equality on jsdom nodes exhausts the heap and kills the run; use `assert.ok(a === b)`. Find glyph-only buttons by `title` or `aria-label`.
- **Dead controls:** `node scripts/dead-controls.mjs <file.tsx>` must print nothing for each of your component files.
- **PHP tests (hp_erp):** only through `bash D:/g2g-wpa1-work/phpunit-lock.sh <test paths>` (it serialises runs; the whole suite exceeds PHP's time limit here, so run the files you touch plus their neighbours, never everything). In-memory SQLite is the test database. Live is MariaDB 10.1: no JSON columns or functions, no `SKIP LOCKED`, no CTEs or window functions; `tests/Unit/MariaDb101SafetyTest.php` scans the code.
- Scratch files go in `C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\60f32e57-53eb-46c1-bda1-4f061667104b\scratchpad\<your-prefix>\` (create it first; the folder is not pre-made). Give every scratch file your prefix (`t2a_`, `t2b_`, `t3_`): another agent writing `mutate.py` over yours cost a day once.
- **Python heredocs:** a `\a` or `\b` typed inside an edit becomes a control character. Prefer the Edit and Write tools. Check line endings with Python, not `grep -c $'\r'`.
- **JSX:** Next 16 drops the space after a tag before `&apos;` text ("viewof"): write `{' '}` there.
- **Do not run `next dev`** (the lead does); if anything you do dirties `next-env.d.ts`, say so.

## 3. How to write the code

- Match the surrounding code: comment density, naming, idiom. The back end here writes long comments that explain WHY (the failure the code prevents); the front end's `lib/platform/*.ts` does the same. A comment that restates the line is noise; a comment that records a trap is gold.
- **No mock data, no placeholder text, no control that does nothing, no `TODO`.** Every button calls a real endpoint or changes real local state; every list shows what the server returned; every empty, loading and error state is written.
- **Plain words for a person who has never seen this screen.** Banned in anything a person reads: cron, UTC, tick, dedupe, idempotent, lease, claim, payload, webhook, endpoint, JSON, slug, enum, scope (say "who it is for"), trigger (say "when it starts"), "N/A". Times come from the server already written in the organisation's zone (`label`); never format an instant with the browser's zone.
- Money-saving rule for the reader: each screen has **one** primary action. Details hide behind a disclosure. A sentence beats a table when the reader is deciding.
- Use the design system that is there: tokens in `app/globals.css` (Tailwind v4, CSS-first), the primitives in `components/ui` and `components/shared/scaffolds` (`RecordDrawer`, `PageTabs`, `useUrlTab`, `Field`, `FormLayout`, `useConfirm`, `useListQuery`, `EmptyState`, `ErrorState`, `Skeleton`, `StatusBadge`). No new colours, no gradients, no glows, no emoji, no "New ✨" badges, no uppercase tracked labels, no pulsing, no gradient text.
- **Design skills** (installed; read `SKILL.md` and its `references/` before you write a line): `C:\Users\MILAN\.claude\skills\unslop\` (credit: Damir Sokolovsky, CC BY 4.0), `...\impeccable\`, `...\web-design-guidelines\`. Apply their rules as you write. Before you report, run Unslop's manual audit over your own files, list the tells it names and what you found for each (clean, fixed, or kept with the reason), and say which rules of the other two you applied. Do not install anything; never run `impeccable install`.
- Accessibility is part of "done": every input has a visible label, focus is managed in drawers and dialogs, status is never colour alone, the page works by keyboard, targets are at least 40 px on a phone (390 px wide is a real width here), `aria-live` for results that appear.

## 4. Honesty

Tag every claim in your report: **verified** (you ran it and saw the output), **read in source** (you opened the file), **inferred**, **unverified**. Say plainly what you did not do or could not check. If a test fails, say so with the output. If you found the brief wrong, say that first. Do not mark something done unless it is implemented AND you ran its test. The lead re-checks two of your claims before trusting the rest.

## 5. Your final report (this is all the lead sees)

1. Files created / changed (full paths), one line each.
2. What each file does that a reader could not guess.
3. Commands you ran and their results (counts: tests, assertions, tsc errors in your files, eslint, dead-controls).
4. Where you chose between options, what you chose and why.
5. **Needs from the lead** (exact changes to lead-only files, missing endpoints, contract gaps).
6. What you did NOT do, and anything surprising.
