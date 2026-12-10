# TE4 HANDOFF - phone, tablet, desktop, keyboard and accessibility checks (Monday 7 Dec, evening)

STATUS: DONE as a written script, NOT RUN (the track rules forbid servers, browsers and tokens). Syntax-checked and its pure helpers unit-tested; the in-page code, the Playwright steps and every selector are unproven until the lead's first run.

## FILES (all new, all under `Docs/capability-intelligence/_evidence/2026-12-05/te4/` except this file; no source file of either repository was edited, no database row written)
- `te4_a11y.cjs` - the run script (893 lines). `te4_helpers.cjs` - pure helpers (guard, spec validation, overflow decision, focus-ring rule, focus-sequence analysis, tap-target rules, baseline compare / merge, exit codes).
- `te4_helpers.test.cjs` - 24 unit tests. `te4_spec.json` - 19 screen states, 3 widths. `README.md` - how to run, exit codes, what each check means, where a first-run slip is likely.
- Created by a run (not by me): `te4_baseline.json` beside the script, and in `<outDir>`: `te4-report.md`, `te4-report.json`, `te4-run-log.txt`, `shots/NOT-REACHED-*.png`.

## TESTS (kind of check: UNIT TEST of pure functions; nothing here touched a browser)
- `node --check te4_a11y.cjs` and `te4_helpers.cjs`: OK.
- `node --test te4_helpers.test.cjs`: 24 tests, 24 pass. Covers: the request guard (local servers allowed, write verbs to the API blocked, another machine blocked and its API call marked fatal, `127.0.0.1:3001` refused), the base URL check, no query string in a printed path, forbidden control names, the REAL spec validates and eight bad specs are caught (a forbidden opener, a third user, a token in a route, a duplicate id, no expectation, a click on something that is not a table row, an unknown step, a non-API write path), overflow decision (the app scrolls inside `main`), focus-ring rule (transparent outline is not a ring), focus sequence (distinct, stuck at 5, wrap-around, invisible, no ring), tap targets (24 px, sub-pixel noise, spacing and inline exceptions, nested controls), baseline compare / first run / resolved / not-reached / merge, exit-code precedence, report builder on synthetic data (every section, an escaped table cell, no token-like text).
- Failing-first: the first run of the file gave `not ok 6 - isForbiddenControlName ... Set Active  false !== true` (a REAL gap: the register's "Set Active" menu item was not on the forbidden list; fixed in the helper) and `not ok 15 - tapTargets ... its circle (centre 48, 8; radius 12) overlaps the 36 px button` (my wrong expectation: a circle that only touches its neighbour does not intersect it; fixed in the test, which now asserts both sides).
- A heredoc ate a backslash in one appended assertion (`'Screen \| one'` became `'Screen | one'`, which passed for the wrong reason); found on re-reading, rewritten with the Edit tool, 24 pass again.
- Deliberate breakages (on COPIES in the scratchpad, repository files untouched): (1) baseline rule "new = serious or critical and not already serious or critical" weakened to `severe && !was` -> `not ok 16 - compareBaseline ...` caught; (2) the overflow decision made blind to a scrolling `main` -> `not ok 9 - decideOverflow ...` and `not ok 24 - buildReport ...` caught.
- NOT done: a breakage of the request guard itself (switching the write-verb block off). I tried to edit `classifyRequest` in place; the permission layer refused ("Undermining Oversight"), I did not retry or work around it. The guard is covered by 3 positive and negative unit tests of `classifyRequest` plus one of the base URL, but "the test fails when the guard is off" was NOT demonstrated. If you want it, do it yourself on a copy.
- tsc / eslint: not applicable (no TypeScript, nothing under the repositories' lint scope).

## CHECK FOR THE LEAD (the ONE real check; exact commands)
Servers running (front end 3001, back end 8000), `session-28.json` and `session-63.json` in one folder. Run alone (the dev back end is single-threaded).
1. Smoke run, about 2 minutes, writes no baseline, catches a selector slip early:
   `node C:/Users/MILAN/Downloads/hp_erp/Docs/capability-intelligence/_evidence/2026-12-05/te4/te4_a11y.cjs <outDir> <sessionDir> --only dashboard-28,my-certs-63 --widths 1280 --no-baseline-write`
2. The real run, about 30 to 50 minutes (57 page opens):
   `node C:/Users/MILAN/Downloads/hp_erp/Docs/capability-intelligence/_evidence/2026-12-05/te4/te4_a11y.cjs <outDir> <sessionDir>`
Expected on the FIRST run: exit 0 (or 4 if a selector slipped or dev lacks a plan or competency to open), `te4_baseline.json` written, many axe findings printed (it never fails on them), a sideways scroll at 390 and 768 on Development Plans (a 1000 px wide block, read in source), `te4-report.md` with 8 sections. Look at section 6 (not reached) first, then 2, 3, 4, 5.
EXIT CODES: 0 ran to the end, nothing new serious/critical (first run: baseline written, cannot fail on violations). 1 NEW serious or critical axe rule against the baseline. 2 the script broke (arguments, missing session / axe file, invalid spec or baseline, crash). 3 the safety guard refused something (an API call to another machine: not sent, the run stops after the current screen state; or a write verb to the API: blocked, run finishes, section 7 names it; a read sent as POST goes in `allow_non_get_paths`). 4 ran to the end but a state could not be reached or measured completely. Precedence 3, 2, 1, 4.
Dev data written: NONE (GET reads only; every dialog is closed with Escape; the guard blocks write verbs). Nothing to clean up. It does write `te4_baseline.json` once and the report files.

## MIGRATION DRAFT: none.

## OWNER NOTE (plain English)
This is a checking tool, not a change to any screen. When the lead runs it, it opens 19 views of the capability screens as the admin and as an employee, on a phone-sized, a tablet-sized and a desktop-sized window, and reports: does anything make the page scroll sideways, which accessibility rules are broken and how badly, can the whole screen be used with the keyboard alone (does focus ever get stuck, vanish, or show no outline, does a pop-up open and close with the keyboard), and are buttons big enough to tap with a finger. It only looks: it never saves, deletes, approves or switches anything, and it refuses to talk to anything but the test servers. The first run becomes the yardstick; later runs fail only when a serious problem is new. Real example: the Development Plans page holds a block 1000 pixels wide, so on a phone it should scroll sideways; the report names that block. Where to see it: `te4-report.md` after the lead runs it. Next: the owner decides which findings to fix first (the first report will show many small ones, such as icon buttons under 24 px and unnamed pickers).

## DOC ROWS
- PROGRESS: `TE4 (phone / tablet / desktop / keyboard / accessibility script): written 7 Dec, 24 unit tests pass, NOT RUN; the lead runs the smoke run then the full run; first run writes te4_baseline.json (never fails on violations).`
- 07-TEST-LOG: `7 Dec TE4 - kind: unit test of pure helpers (24/24) + node --check; real-browser run PENDING (lead); in-page code and selectors unproven; guard breakage not demonstrated (refused by the permission layer).`

## REQUESTS (changes needed in files I do not own): none.

## OPEN QUESTIONS (the owner's): none that blocks the run. One for the lead: if the app posts anything on page load, name the exact path in `allow_non_get_paths` (spec) after the first run; the report names it.

## HONEST LIMITS
- Not run: every claim about what the page looks like comes from reading the components (tab arrays, `main.overflow-auto` in `gtg-app-shell.tsx`, the Viewing picker, the `min-w-[1000px]` block), none from seeing it.
- axe finds part of the problems only; no screen reader, no judgement of reading order or wording. The pointer-only and no-ring lines are heuristics, labelled as such in the report.
- A state that needs data dev may not have (a plan to open, a competency, a second person in the Viewing picker, the taxonomy tables) reports "not reached" with the reason; it never passes silently.
