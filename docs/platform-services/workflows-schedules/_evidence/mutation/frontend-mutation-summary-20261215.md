# Front-end mutation proof, 15 Dec 2026

Script `mutate_automation_frontend.py` (runs `node --import tsx --test`, restores every file byte for byte and proves it; refuses to run while anything is changing). 66 mutants: 16 written by hand (`frontend-mutants.json`: a safeguard put back to the dangerous state) and 50 sampled with a fixed seed (20261215) from 779 operator candidates (one comparison or one `&&`/`||` turned into its opposite) in the logic files of `lib/automation` and `lib/automation/builder`.

**First run (13:05 to 13:07):** 59 of 66 killed (89%): 58 by the unit test of the same file, 1 only by a screen test; 7 survived; none invalid; 185 front-end files compared by SHA-256 before and after: no difference. Raw: `frontend-results-20261215-1306.txt/json`.

**The 7 survivors, judged by reading the code:**
- OP-001 `server-clock.ts:14` (`||` to `&&` in the guard for a missing server time): **equivalent**, `Date.parse(undefined)` is `NaN` and the next line returns 0 as well.
- OP-021 `errors.ts:269` (`>` to `>=` in `afterRemoval`): **equivalent**, the case `index === removed` is decided one comparison earlier.
- OP-003 `errors.ts:133`, OP-013 `draft.ts:370`, OP-028 `cron-words.ts:131`, OP-043 `cron-words.ts:166`, OP-050 `cron-words.ts:98`: **real gaps in the tests** (a three-part key of another trigger part; a department of 0 meaning "removed"; exactly six times of day; exactly three contiguous days; a step that reaches the last value). Five tests were added (`errors.test.ts`, `draft.test.ts`, `cron-words.test.ts`).

**Second run (13:10) of those five, after the new tests:** 5 of 5 killed by the unit test. Raw: the last `frontend-results-*` file.

**Effective result:** 64 of 64 non-equivalent mutants killed; 2 equivalent changes survive honestly. This says the unit tests of the logic catch a wrong comparison or a wrong joiner; it does not say anything about the screens in a browser (that is `_evidence/browser/`).
