# Final checks of the chain effort (26 Dec 2026): clean trees, merged with the newest `origin/main`, then with the Talent branches

Tags: **verified** = I ran it and read the output; **agent-read** = from a subagent's report (I re-ran its tests and spot-checked); **read** = read in source.
Everything ran on this laptop in two clean scratch worktrees (`D:\dev\chain-merge\hp_erp`, `D:\dev\chain-merge\g2gv0`), never in the shared main working trees. Nothing was sent, nothing was written to a live database in this step.

## Trees
| | Chain tip | merged with | Talent merge (local only, NOT pushed) |
|---|---|---|---|
| back end | `48a141940` | `origin/main` `f4f1d1e80` | `a71726ea9` = chain + `origin/Milan-2` `d9d7b2796` (PR hp_erp #708) |
| front end | `bedbcc1d` | `origin/main` `2a0f36ba` | `8163615b` = chain + `origin/milan1` `5b9f9482` (PR g2gv0 #500) |

Size against `origin/main`: back end 415 files (+33,695 / -3,268, 16 deleted), front end 102 files (+6,885 / -2,226).

## Back end [verified]
Each test file on its own, through the scratch runner (`D:\dev\chain-merge\run-phpunit.php`, own autoloader, proved isolated; throwaway `APP_KEY`), list `be-list-final.txt`:
- **69 files OK, 816 tests, 11,970 assertions** (log `be-final-run-2026-12-26.txt`): the new and changed tests of every track (A, B, C1, C2, C3), the neighbours they touch, the route sweeps (`PipelineLinksApiTest` etc.) and **all** `tests/Unit/Audit` tests (every new route has its audit declaration). The line "MISSING tests/Feature/QuoteSweepTest.php" in that log is a wrong path in my list: the file is `tests/Unit/MasterSetup/QuoteSweepTest.php` (22 tests OK, run on the same tree, and again in the merged run below).
- Race check of one order per quote on a real InnoDB (local clone, two PHP processes released at the same instant): with the row lock 5 of 5 trials = one order; lock removed on purpose 10 of 10 trials = two orders (`race-two-process-2026-12-25.md`).
- Not mine: `SchedulerHardeningTest` has 3 failures on pristine `origin/main` (`kg:ingest-hr-activity` scheduled twice); one deprecation notice in `GtmDealConversionTest`.

### After the Talent merge (`a71726ea9`) [verified]
List `be-list-merged.txt` (84 files) = the 70 files of the list above (path of `QuoteSweepTest` corrected) + the 9 test files that the Talent round 2 commits added or changed + 5 Talent route/security files: **84 of 84 files OK, 979 tests, 13,728 assertions**, nothing failed, nothing missing (log `be-merged-run-2026-12-26.txt`; it includes `QuoteSweepTest` with 22 tests, and the one old PHPUnit deprecation notice of `GtmDealConversionTest`). The 14 Talent files all pass on the merged tree, so the chain and the Talent round 2 do not disturb each other in the back end.

## Mutation proofs (each new rule broken on purpose; the tests had to fail)
Logs per track in `_evidence/chain-{a,b,c1,c2,c3}-2026-12-25/`. Totals I know exactly: C1 back end W10 3/3, W5 9/9, W6 14/14 (service 7 + controller 7); C1 front end W10 7/7, W5 23/23, W6 26 of 27 (the survivor W6-P5 is an equivalent mutant, explained in the log); C2 front end **70 of 70** [agent-read; its 153 tests re-run by me]; C3 back end **36 of 36** (the last 19 were run on 26 Dec: no survivor, every mutated file restored byte for byte and `cmp`-checked, tree clean); C3 front end **36 of 36** [agent-read, its 106 tests in the W11 files and neighbours re-run by me]. The survivors of the other tracks (C2 time tracking: the double-Stop guard is unreachable in one PHP process; C2 repeat: one equivalent) are documented in their logs.

## Front end [verified]
`node --import tsx --test` on the affected folders (`lib/task lib/crm lib/opportunities lib/org-accounts lib/product-picker lib/sales-orders lib/agent lib/leads lib/gtm lib/workflows lib/automation/builder lib/intelligence-center lib/signals lib/platform/module-scope.test.ts lib/gtm-retired-addresses.test.ts`):
- Chain tip `bedbcc1d`: **4,240 tests, 4,236 pass, 4 fail** (`fe-final-run-2026-12-26-summary.txt`). The 4 failures are all in `lib/signals/company-opportunities-screen.test.tsx` (1) and `lib/signals/geo-ingestion.test.tsx` (3). **They fail identically on pristine `origin/main` `2a0f36ba`**: I ran those two files in a clean checkout of it: 74 tests, 70 pass, the same 4 fail (`fe-main-baseline-signals-2026-12-26.txt`); the files under `lib/signals`, `components/domain/signals` and `services/signals` are identical to main, so they are not ours.
- With the Talent merge `8163615b` (the same set plus `lib/talent`): **5,654 tests, 5,650 pass, the same 4 fail** (`fe-merged-run-2026-12-26-summary.txt`).
- `tsc --noEmit`: 13 errors in 7 files (`lib/signals/outreach-*`, `signal-parts.test.tsx`, `help-guide-registry.test.tsx`, `LeaveTypesTab.tsx`); **all 7 files are byte-identical to `origin/main`**, and the output is byte-identical before and after the Talent merge (`fe-tsc-2026-12-26.txt`).
- eslint (`node node_modules/eslint/bin/eslint.js`, never `npx`) on the 92 `.ts`/`.tsx` files the chain changed: **3 errors, all old**: `lead-detail-page.tsx` (set-state-in-effect, an unescaped `'`) and `create-task-modal.tsx` (set-state-in-effect in the edit prefill). I ran eslint on the `origin/main` versions of those two files: the same errors, 3 to 33 lines earlier (`fe-eslint-2026-12-26.txt`).

## Browser (local clone, nothing sent) [verified]
Smoke 1, 2 and 3: `SMOKE-1-RESULTS.md`, `SMOKE-2-RESULTS.md`, `SMOKE-3-RESULTS.md`. Smoke 3 (tracks C2 and C3): 7 of 7 steps passed, each read back from the database.

## Not verified (said plainly)
MariaDB 10.1 (live) for the new SQL beyond the retire command that already ran there and the raw-DDL branch of the drop migration; the real DNS/SMTP result of `scheduler:preflight --dns` (needs the server); phone width; the Customer Products "Open tickets" chip and the "Delivery project" label (the clone has no `crm_customer_products`); the per-step result words of the Agent Run Log in a browser (unit-tested only); a real send of anything (never allowed); the Talent branches' own behaviour in a browser (not my work).

## After the owner merged the Talent PRs (26 Dec 2026, about 11:45 IST): the trees that are pushed [verified]
The owner merged hp_erp #708 and g2gv0 #500 at about 11:27 IST (`origin/main` hp_erp `09c8ad7d9`, g2gv0 `8af10752`, which also holds the unrelated #493 autopilot button). The new `origin/main` was merged into the chain:
- **Back end:** the tree of the merge is **byte-identical** to the tree that was tested above as a whole (`git rev-parse <tip>^{tree}` equal, `9af5e8dae11d`), so the **84 of 84 files, 979 tests, 13,728 assertions** apply unchanged; the commit differs from the tested one only by the docs of `docs/agentic-crm/`.
- **Front end:** the tree differs from the tested merge `8163615b` by exactly two files of PR #493 (`app/ai/competency-autopilot/page.tsx`, `lib/intelligence/ai-competency-autopilot.ts`; no test file of it exists under `lib/intelligence`). Re-run on this final tree: **5654 tests, 5650 pass, 4 fail**; the failing tests are exactly the same 4 as before (`lib/signals`, identical on pristine `origin/main`) (`fe-final2-run-2026-12-26-summary.txt`); `tsc --noEmit`: 13 errors, the same 13 in the same 7 files as before (byte-identical output), all 7 files identical to the new `origin/main`.
