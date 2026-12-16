# Track E report: first-time-user polish of the screens (g2gv0, milan1) — AGENT-READ until the lead's verification section below says otherwise

Saved by the lead on 15 Dec 2026 ~16:35 from the subagent's hand-back (a908a38ffb814ea03; ran 15:50 to ~16:33). Brief: `briefs/E-first-time-polish.md` (six items from the screenshot-only reader's findings). The subagent says it used no git command, server, browser or agent and edited nothing outside `components/domain/process/**` and `lib/process/**`. Tags in its text: verified = it ran it.

## Its hand-back (verbatim content, shortened only by the frame)

Track E is finished: all six items are built, each with tests that fail without it. The `lib/process` suite is 391 tests with 0 failures, and eslint prints nothing.

**Files changed (g2gv0)**
- Source: `components/domain/process/{chips.tsx, hub/process-hub.tsx, run/process-run-view.tsx, workspace/history-tab.tsx, workspace/process-workspace.tsx}`, `lib/process/{types.ts, read.ts, fixtures.ts, catalog.ts, diff.ts, run-state.ts}`.
- Tests: `lib/process/{workspace-screen, run-screen, hub-screen}.test.tsx`, `{diff, catalog, run-state, client}.test.ts`, and `screen-kit.ts` (new `says()` helper).

**Proof (verified)**
- `node --import tsx --test "lib/process/**/*.test.ts" "lib/process/**/*.test.tsx"` ended `# tests 391 # pass 391 # fail 0` (56 of those are the agent's; 3 are `launcher-tile.test.ts`, which the lead added at 16:26).
- `node node_modules/eslint/bin/eslint.js components/domain/process lib/process` printed nothing (exit 0).
- tsc: 0 errors in its folders. Outside `.next/` there are 19 lines of existing errors in `lib/intelligence-center` and `lib/signals` (other sessions' work), identical before and after its changes, so COMMON-RULES' "0 errors outside .next" baseline is stale.

**Reverted-line proofs (verified):** 19 mutants, each run on its test file, each red, each restored.
- Item 1 (4): dropping `editor.etag !== detail.etag` fails the "save keeps it loud" and "rename keeps it loud" tests; dropping `detail.unpublished_changes` fails 2; making Publish always filled fails 3; flipping `readDetail`'s default to false fails 3.
- Item 2 (3): History ignoring `summary` fails 1; a count that never names "steps" fails 8; the reader dropping `changes.summary` fails 2.
- Item 3 (2): dropping "In" fails 4; dropping "Group:" fails 3.
- Item 4 (4): no "you" in the top line fails 7; no "Your turn" chip fails 2; the old unlabelled subject fails 2; no "You" owner fails 1.
- Item 5 (4): no hub badge fails 3; badge also on archived processes fails 1; no workspace chip fails 2; badge shown before the catalogue answers fails 1.
- Item 6 (2): old confirm sentence fails 1; old button and busy text fail 2.

**Decisions**
1. `changeSummary` is shared with the Publish dialog, so its heading now reads "Since version 1: 1 step changed" (it was "1 changed"). One function changed rather than two wordings; the 3 assertions that pinned the old text were updated.
2. The real server sends `changes` as an object, so the reader had been dropping it. Added `VersionRow.summary`, read from `changes.summary`. The "What changed" lines still come from the screen's own comparison (before and after).
3. The hub's "View only" appears when `can_add === false` and also when the page passes `canManage=false`, since there is no button then either. It says nothing until the catalogue has answered.
4. "For <subject>" shows whenever `subject_label` is non-empty, even when the title already is that text (the brief's rule; narrowing is one line).
5. With three or more people including the viewer, the top line says "Waiting on you and 2 others" (the brief did not specify).
6. The confirm button says "Restore version", because "Restore this version" would collide with the row button. The row button's aria-label is "Restore version N".
7. Three existing run-screen tests now use a viewer who is not the holder, because the holder now sees "Waiting on you".

**Hazard:** a failing bare `assert.ok(...)` in these long test files makes Node parse the whole file; the first mutant run spun at 100% CPU for 6 minutes until killed. All its assertions have messages, via `says()`. The older message-less assertions in these files have the same hazard.

**Not done:** nothing from the brief. No requests to the lead. All `E-` scratch files deleted.

---

## Lead verification (15 Dec 2026, 16:43 to 16:56)

**Verdict: accepted.** Everything above stays `agent-read` except what is listed here as done by the lead.

1. **Re-run by the lead (verified, `scratchpad/verify_FE.sh`).** `node --import tsx --test "lib/process/**/*.test.ts" "lib/process/**/*.test.tsx"`: **391 tests, 391 pass, 0 fail** (the agent's 388 plus my 3 launcher-tile tests); `lib/platform`: **189 of 189**; eslint (the repo's own binary) over the Process builder folders and the files I touched printed nothing; `tsc --noEmit`: **13 errors outside `.next/`, all in other sessions' files (`lib/intelligence-center`, `lib/signals`), 0 in the Process builder files.** (The agent's "19 lines" are the same 13 errors with their continuation lines; its remark that the "0 errors outside .next" baseline is stale is right: the baseline is 13 foreign errors.)
2. **Code read against the brief (read in source).** Item 1: `publishIsLoud = detail.status !== 'active' || editor.dirty || detail.unpublished_changes || editor.etag !== detail.etag` (`process-workspace.tsx:127`), the reader defaults an absent `unpublished_changes` to true (`read.ts:175`). Item 2: `changesOf` prefers the server's sentence (`version.summary`, read from `changes.summary`), else counts from its own comparison; the "What changed" disclosure is kept. Item 3: status chip, `View only` chip, `Version N`, then `placeWords` ("In HRIT Management › Attendance Management", "In the whole organisation", "In the department X"), then "Group: X". Item 4: `waitingOnWords(run, now, viewerId)` is a pure function ("Waiting on you, due 18 Dec", "Waiting on you and Ravi Nair", "Waiting on you and 2 others"); `isHolder` is null-safe; `YourTurnChip` only where `isYourTurn` (running run, current step, mine); the meta line starts with "For <subject>". Item 5: hub shows `View only` where the button would be, only once the catalogue has answered; the workspace shows it beside the status unless archived. Item 6: button "Restore this version" (busy "Restoring…"), confirm title "Restore version N?", the sentence the brief asked for, confirm button "Restore version".
3. **Two claims spot-checked.** (a) "The real server sends `changes` as an object": `VersionComparer::compare()` returns an array whose first key is `summary` ("First version.", "No changes.", "2 steps added, 1 changed."), and `ProcessQuery` puts it under `changes` (read in source, `ProcessQuery.php:420`, `VersionComparer.php:29,76`): the old reader, which expected a list of strings, would have dropped it. (b) the tsc baseline claim: reproduced as above.
4. **The lead's own mutation proof (verified, `_evidence/mutation/mutate_track_e.py`, result `track-e-lead-mutation-result.json`): 9 mutants chosen by the lead, none one of the agent's 19, 9 caught, files restored byte for byte.** A draft whose only reason to be loud is its status; "Your turn" on every step of mine; "Your turn" after the run ended; every assigned person told "Waiting on you"; "you" no longer named first; the Restore sentence losing "runs already going are not affected"; a department's process with no "In the department"; the New process button shown to a person who may not add anywhere; the first version's History line changed. None survived.
5. **Decisions of the agent, as I see them.** 1 (one `changeSummary` for History and Publish) accepted; 2 accepted; 3 accepted; **4 ("For <subject>" even when the heading is that text) is to be judged on the RENDERED run page** (the heading is the run's name, which the engine fills with the process name when none is given, so the subject is not repeated in the usual case); 5 accepted; 6 accepted (the confirm button says "Restore version" so it cannot be mistaken for the row button); 7 accepted.
6. **Hazard noted by the agent, and known:** a failing bare `assert.ok` in a long jsdom test file can make Node's runner spin; my mutation run counts a run that does not end in 4 minutes as caught and kills the process tree. It never fired (every run ended in under 80 s).
7. **Not verified yet:** how the six items look on the real screens (the browser pass is next).
