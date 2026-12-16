# Track B1 (front-end core): report

Date: 15 Dec 2026 (written at the lead's end-of-day safe stop, ~19:00 IST). Repo: `C:\Users\MILAN\Downloads\g2gv0`, branch `milan1`. Nothing committed, pushed or deployed by me. Provenance: `agent-read` (an agent's own reading of the files and its own runs; no human or second reviewer has checked it).

Tags on every claim: `[verified]` I ran it and saw the result; `[read in source]` I read the code or file; `[inferred]` reasoning from what I read; `[unverified]` not checked.

Worklog (state, resume point, every file, exact commands, API map): `Docs/support-projects/briefs/B1-worklog.md`. Raw outputs and scripts: `Docs/support-projects/_evidence/frontend/B1-evidence/`.

## Five lines

1. All six packages (WP-B1..WP-B6) are built as pure TypeScript with 403 `node:test` tests in 9 files, all passing in 7 time zones; `tsc` (my files plus what they import) exits 0 and `eslint` reports 0 problems on my 23 files. [verified]
2. Read against Track A's real code, not only the contract: B1 reads the producer's actual shapes (`key`, `position`, `ticket_no`, `organization`, `redacted`, `weekend_days [6,7]`, batch item `message` / `code` / `current`, `include=none`, 100 moves). [read in source, verified by producer-shaped fixtures]
3. One real defect of mine found late and fixed: my dependency-state rule disagreed with the server's `DependencyScheduleRules` in 1,784 of 114,688 grid cases (the due-only exception ignored the lag and had no start-to-start case); the final rule shows 0 mismatches against the PHP class. [verified]
4. 249 self-made mutants over 8 passes: 245 killed, 2 equivalent, 2 superseded by a rewrite (their replacements killed); 18 real test gaps were found this way and closed. [verified, my own harness]
5. Not verified: nothing was rendered or run in a browser, nothing was called against a running server, and the contract disagrees with the producer in ten places (CQ-1..CQ-10 below).

## 1. What was built

| WP | Files (all under `C:\Users\MILAN\Downloads\g2gv0`) | Lines | Tests (file: count) |
|---|---|---|---|
| WP-B1 types + typed client | `types/support-projects.ts`; `services/support-projects/index.ts`, `schedule.ts`; `lib/gantt/feed-query.ts`; `services/task/index.ts` (EDIT, +28 / -0) | 553; 112, 248; 73; +28 | `lib/gantt/client.test.ts`: 47 |
| WP-B2 dates + scales | `lib/gantt/dates.ts`, `lib/gantt/scale.ts` | 333, 412 | `dates.test.ts`: 32, `scale.test.ts`: 37 |
| WP-B3 layout | `lib/gantt/model.ts`, `lib/gantt/layout.ts`; `lib/gantt/fixtures.ts` (test-only builders) | 773, 541; 320 | `model.test.ts`: 70, `layout.test.ts`: 50 |
| WP-B4 dependencies | `lib/gantt/deps.ts` | 512 | `deps.test.ts`: 63 |
| WP-B5 interaction model | `lib/gantt/intents.ts`, `lib/gantt/pending.ts` | 248, 267 | `intents.test.ts`: 42, `pending.test.ts`: 30 |
| WP-B6 keyboard | `lib/gantt/keyboard.ts` | 293 | `keyboard.test.ts`: 32 |
| | | | total 403 [verified: the per-file runs add up to the zone runs' 403] |

Test files for `services/support-projects` live in `lib/gantt/client.test.ts` because `npm test` globs `lib/**/*.test.ts`. [read in source: package.json script, per the brief]

The one edit outside my own files is in `services/task/index.ts`: two imports, optional `expected` and `via` on the `updateTaskSchedule` payload type, new `getGanttFeed` and `batchSchedule`. `git diff --stat` shows +28 / -0 and the diff shows nothing removed or reworded, so every existing function is byte-identical. [verified]

## 2. Tests, commands and last lines

Run from `C:\Users\MILAN\Downloads\g2gv0` in PowerShell. Nine files: `lib/gantt/{client,dates,deps,intents,keyboard,layout,model,pending,scale}.test.ts`.

```
node --import tsx --test <the nine files>                                    (machine zone)
$env:TZ='America/Los_Angeles'; node --import tsx --test <the nine files>     then Remove-Item Env:TZ
$env:TZ='Asia/Kolkata';        node --import tsx --test <the nine files>     then Remove-Item Env:TZ
```

The three required runs plus four more, produced by `B1-evidence/run-tz.ps1` (the script prints the offset the process really had, then the summary; file `B1-evidence/zones-final.txt`). Last lines of each run [verified]:

```
(machine zone)         offset=-330  # tests 403  # pass 403  # fail 0  # cancelled 0  # skipped 0
America/Los_Angeles    offset=480   # tests 403  # pass 403  # fail 0  # cancelled 0  # skipped 0
Asia/Kolkata           offset=-330  # tests 403  # pass 403  # fail 0  # cancelled 0  # skipped 0
America/Havana         offset=300   # tests 403  # pass 403  # fail 0  # cancelled 0  # skipped 0
Pacific/Auckland       offset=-780  # tests 403  # pass 403  # fail 0  # cancelled 0  # skipped 0
Australia/Lord_Howe    offset=-660  # tests 403  # pass 403  # fail 0  # cancelled 0  # skipped 0
UTC                    offset=0     # tests 403  # pass 403  # fail 0  # cancelled 0  # skipped 0
```

Per file in the machine zone: client 47, dates 32, deps 63, intents 42, keyboard 32, layout 50, model 70, pending 30, scale 37 (each pass = tests, fail 0). [verified]

What I observed about time zones on Windows:

- The machine zone of this PC is Asia/Calcutta (offset -330), so the "machine zone" run and the Asia/Kolkata run are the same zone. There are six distinct zones in the table, not seven. [verified]
- `TZ` has to be set before `node` starts, and in PowerShell: `$env:TZ = '...'; node ...` gave the expected offsets in every run above. The comment at the top of `dates.test.ts` records that Git Bash rewrites some `TZ` values; I did not rely on Git Bash for any zone run. [verified for PowerShell; the Git Bash behaviour is as observed earlier in this session and not re-measured]
- The first test of `dates.test.ts` compares `new Date(2026, 11, 8).getTimezoneOffset()` with the offset of the zone named in `TZ`, so a zone run in which `TZ` did not take effect fails by itself instead of passing in the wrong zone. With `TZ` unset (machine zone) that test returns without asserting. [read in source; verified by the runs]
- Los Angeles (west of Greenwich), Auckland (+13 in December) and Lord Howe (+11 with a half-hour daylight shift) are the zones in which a wrong `Date` use shows; two mutants of that kind (building a day with `Date.UTC`, reading words in the local zone) survived in the Kolkata/machine zone and were killed only under Los Angeles, which is why mutation pass 4 ran there. [verified]
- Not run: a Linux or CI machine, a browser, and any zone with a daylight-saving change inside the dates under test (all dates in tests are in or near December 2026 and the 1900-2100 sweep is arithmetic only). [unverified]

## 3. tsc and eslint (my files only)

- Targeted `tsc`: `node node_modules/typescript/bin/tsc -p <scratch tsconfig>` (copy in `B1-evidence/tsc-targeted-tsconfig.json`: extends the repo's, `noEmit`, `skipLibCheck`, includes `lib/gantt/**/*.ts`, `types/support-projects.ts`, `services/support-projects/**/*.ts`, `services/task/index.ts`). Exit code 0, no output, so no error in my files or in anything they import. [verified, final state, 14 s]
- `eslint`: `node node_modules/eslint/bin/eslint.js -f json lib/gantt types/support-projects.ts services/support-projects services/task/index.ts`. Exit 0; 23 files linted; 0 errors; 0 warnings (`B1-evidence/eslint-final.txt`). [verified, final state]
- Whole project: `node node_modules/typescript/bin/tsc --noEmit --incremental false -p tsconfig.json`, started 18:54 (302 s). Exit code 2 with exactly 13 error lines, all in the known set: `lib/intelligence-center/intelligence-components.test.tsx` (1), `lib/intelligence-center/pages.test.tsx` (1), `lib/signals/outreach-filters-companies.test.tsx` (2), `lib/signals/outreach-filters-model.test.ts` (3), `lib/signals/outreach-filters-people.test.tsx` (2), `lib/signals/outreach-model.ts` (3), `lib/signals/signal-parts.test.tsx` (1). None is in `lib/gantt`, `services/support-projects`, `types/support-projects.ts` or `services/task/index.ts`. (`B1-evidence/tsc-whole-project-final.txt`.) [verified] After that run started I changed three timestamp strings in two test files and one fixture; the targeted `tsc` above ran after those edits and is clean.
- So the repo's 13 known errors (in `lib/intelligence-center/*` and `lib/signals/*`) are unchanged and I added none: the 18:07 whole-project run and the 18:54 run list the same 13. [verified]

## 4. The dependency rule against the server's own class (the late finding)

At the safe stop I read `app/Services/TaskManagement/DependencyScheduleRules.php` (Track A's shared class: `DependencyController::schedule()` and the feed both call it). Its `state()` has a due-only exception that my `edgeState` did not match: [read in source]

- the server charges the lag (a successor with a due date and no start is violated when its due date is before the predecessor's due date + lag, for FS; before the predecessor's start + lag, for SS); mine ignored the lag and had no SS case.

I fixed `edgeState` in `lib/gantt/deps.ts` and built a differential check: `B1-evidence/diff-edgestate.ts` writes 114,688 cases (4 types x lag -3..3 x each of the four dates null or -2..+4 days around 10 Dec 2026) with the TypeScript answer; `B1-evidence/diff-edgestate.php` recomputes every case with the real PHP class (pure arithmetic: no database, no `.env`, no server). Output (`B1-evidence/edgestate-differential-output.txt`) [verified]:

```
final rule : cases=114688 mismatches=0 php_states={"ok":46272,"violated":43984,"incomplete":24432}
old rule   : cases=114688 mismatches=1784   (the same harness, so the harness can fail)
```

Two tests were added (the lag in the exception; start-to-start), one was widened (FF and SF have no exception), and four rows were added to the PHP-table test; mutation pass 6 shows they are needed (9 of 9 mutants of the new lines killed). Impact before the fix: the optimistic recolouring of an edge while a move is pending, and "Move dependents", could say `violated` or `incomplete` where the server would answer the other after a refresh. Where the feed says what an edge is and nothing has moved, the feed's own state is used, so a loaded screen was never wrong; only the moved-but-not-yet-saved moment could be. [inferred from the code paths `layoutEdges` and `proposeMoveDependents`]

## 5. Self-mutation check (my own harness; the lead will run theirs)

Method: a sandbox copy of my files outside the repo (`D:\dev\sp-scratch\B1\mirror`, `node_modules` junctioned), one small change per run to one source file, then the tests meant to guard it; KILLED = a test failed, SURVIVED = all passed, INVALID = the text to change was not found (never counted as a kill). The file is restored byte for byte after each run and checked. The repo itself was never mutated. Scripts and every result file are in `B1-evidence/mutation/`. [verified]

| Pass | What | New mutants |
|---|---|---|
| 1-2 | every module, three workers and their reruns | 197 |
| 3 | the new tests of the survivors, re-checked | 4 |
| 4 | zone-dependent mutants, rerun under America/Los_Angeles | 3 (5 more were reruns of earlier ones) |
| 5 | the producer-alignment code (key, position, ticket fields, `also_in`, `include`, batch limit, filter names, item reasons) | 26 |
| 6 | the survivor of pass 5 + the corrected `edgeState` | 8 (1 rerun) |
| 7 | a 409 with the right code and no usable `current` | 3 |
| 8 | code that was rewritten after an earlier pass (spoken year, batch body) | 8 |
| | | 249 |

Tally over the final state of every distinct mutant: 249 mutants; 245 killed; 4 not killed, all explained [verified]:

- `model.ts: order then feed position` is EQUIVALENT: the children lists are built by walking the rows in feed order and `Array.prototype.sort` is stable, so the `|| left.index - right.index` tie-break never changes a result. Kept as a guard.
- `deps.ts: repeated points are dropped` is NEAR-EQUIVALENT: in an orthogonal route the next rule (a point in the middle of a straight run is dropped) already removes a repeated point; only a two-identical-point path would differ, and the two ends of an edge are on different rows.
- `deps.ts: the batch gives the start only when there is one` and `keyboard.ts: year in a message` are SUPERSEDED: the code they targeted was rewritten afterwards (the text no longer exists); the replacements (pass 8: three for the spoken year, five for the batch body) are all killed.

Real gaps the check found and I closed with new tests: 18 (16 mutants that survived once and were killed on the rerun after a test was added, and the 2 superseded ones above). The 16: `dates.ts` Date built in the local zone and words through the local zone (zone traps); `deps.ts` edges to hidden rows, moves in the order of the rows, only violated edges ask for a move, the feed believed when nothing moved, the batch sends a due date only for a task that has one; `intents.ts` refusal code of a finished task; `layout.ts` extent counts work only, the inverted test, milestone lock; `model.ts` a numeric `order` as sibling order; `scale.ts` half-pixel rounding and `xToDate` message; `schedule.ts` the 409 code and the 409 `current`. [verified: each is a SURVIVED in an earlier result file and a KILLED in a later one; see `B1-evidence/mutation/results/`]

Limits of this check: 249 mutants is a sample of what could go wrong, not all of it; every mutant is a small textual change I chose, so a test gap in a place I did not think to mutate is invisible to it. [inferred]

## 6. Speed of the pure core (informational, not a requirement of the brief)

`B1-evidence/bench-pure-core-node.txt`: Node 22, this PC, a synthetic feed shaped like the real data (93.5% of tasks due-only). Medians: 600 tasks (613 rows, 200 edges): `normalizeFeed` 9.2 ms, `layoutFeed` 12.8 ms, `layoutFeed` with a pending move 7.5 ms, `layoutEdges` 1.7 ms, `planIntent` about 0.01 ms; 5,000 tasks: 29 ms, 47 ms, 39 ms, 7 ms. Measured while another long job was running on the machine. It says the pure part is not the likely bottleneck for the real projects (the largest has 74 tasks); it says nothing about DOM cost. A full relayout for a drag frame ("layoutFeed with a pending move") is 7.5 ms at 613 rows, 13 ms at 1,021 rows and 39 ms at 5,101 rows, against 16.7 ms for one 60 Hz frame, so a screen with several thousand rows should window them. [verified for the numbers; the conclusion about frames is inferred]

## 7. Decisions where the contract was silent (safest reading taken)

1. Days are integers (days since 1970-01-01, Hinnant's civil algorithm); no `Date` in any arithmetic; the parser accepts only `yyyy-MM-dd` for years 1000-9999 and refuses timestamps, `0000-00-00` and impossible days. A feed date that is not a strict day is dropped for that field and reported in `feed.problems`. Reason: D9. [verified: cross-checked against `Date.UTC` for every day 1900-2100 and every 13th day 1000-9999]
2. Date words come from `Intl.DateTimeFormat('en-US', { timeZone: 'UTC' })` on a UTC carrier ("22 Dec", "Sep"): independent of the viewer's zone. ICU differences between Node 22.14 and a browser are not tested. [verified in 7 zones; the ICU point unverified]
3. Pixel model (from research C; the contract has no numbers): day / week / month = 40 / 16 / 5 px per day; spans are inclusive (a one-day task is one column wide); row 32 px, bar 20, diamond 14; every hit area at least 24 px (WCAG 2.5.8); resize handles only on bars at least 36 px wide.
4. "Rule of the keys": a request carries only date keys that change, plus the start whenever `due_date` is sent for a task that has a start (so the order is checked even before the new service is behind the route); plus `expected` (both dates, null allowed) and `via: 'gantt'`; never `time_start` / `time_end`. This one rule gives DT-01..DT-05 and DT-24.
5. A drag is clamped (start never after due); typed dates are refused with the server's own sentence "The start date cannot be after the due date." (DT-06).
6. A completed task, a locked task and a task the viewer may not move are refused before any request, with a sentence ("This task is completed. Reopen it first to change its date."). The server refuses the same cases; B1 just does not ask.
7. Pending moves (D10): one request in flight per task; a second move of that task is queued (newest wins) and sent when the first is answered, with `expected` = the dates that answer stored. A refetch never touches a task with a move in flight or in conflict (SP-29); an acknowledged task keeps its dates until a refetch REQUESTED AFTER the answer arrives; a list that still shows the pre-write dates is read as stale up to twice (`MAX_STALE_REFETCHES`). A logical clock stands in for D10's "sequence number" (same effect). Failure: the bar returns. 409: a conflict state with "Use mine" (resend with `expected` = the dates the 409 returned) and "Keep theirs".
8. "Move dependents": relaxation over the successors, later only (never earlier), tasks that cannot move are listed as blocked with the reason, a loop blocks everything in it, nothing is applied by itself, and the proposal goes out as ONE batch of at most 100 moves; a longer proposal is not split (that would break all-or-nothing): `fitsInOneBatch` says so and `toBatchBody` throws `RangeError`.
9. `normalizeFeed` never throws for one bad row: it repairs and reports (`problems`): a bad date, an unknown kind, an orphan (goes to the top level), a loop of parents (broken), a duplicate (`task:520#2`), an ongoing responsibility (dropped, DT-10). Only an answer that is not a feed throws `GanttFeedError`.
10. Edge state used locally = the server's rule (section 4); where the feed says what an edge is and nothing has moved, the feed wins.
11. Schedule writes use their own `fetch` (`scheduleTask`, `scheduleBatch`) and return `saved | conflict | refused | failed` as values, never throw; a 5xx message is not shown to the person ("The server had a problem (HTTP 500)"). Ids that go into a URL are digits only (`apiId`).
12. Arrays in a query go as indexed keys (`project_ids[0]=1`) because `apiClient.get` takes `Record<string,string>`; `include: []` is sent as `none`, `include` left out is left out.
13. A task filed in two projects is two rows with one set of dates (`task:520`, `task:520#2`; `keysByTaskId` lists both); the "also in" names come from the task's `also_in` first, then from project rows in the answer.
14. A redacted ticket is shown as "Support ticket" (never a number or a customer); its linked task's bar is drawn only if the feed sent it.
15. Keyboard: modifier sets are exact. On a bar: Left / Right move it one day, Shift + arrow resizes the end, Alt + Shift + arrow resizes the start, Enter opens the date popover, Escape cancels, Up / Down go to the bar above or below; Alt alone with an arrow and anything with Ctrl or Meta are left to the browser (`none`). The tree follows the WAI-ARIA treegrid keys of research C. Live messages are plain sentences with the year only when it differs from the year being looked at.

## 8. Contract questions (what the contract says, what the real code does, what B1 does)

CQ-1. Fields the producer sends that CONTRACT section 5 does not list. The contract names `parent` and `order` (`project | workstream | task | ticket | milestone`); the producer (`GanttFeedService`) also sends `key` (`kind:id`, what `parent` names), `position` (the sibling number), and for tickets `ticket_no`, `organization {id,name}`, `redacted`, an embedded `task`; for tasks `also_in`, `project_id`, `workstream_id`; for groups `counts`, `progress_basis`, `archived`, `code`; for milestones `version.target_date`; in `meta`, `viewer {id, privileged}`. B1 reads all of them and tolerates every one missing. Ask: add them to section 5 so the contract is the one list. [read in source: `GanttFeedService`; B1 verified by a producer-shaped fixture that reads with zero problems]
CQ-2. `meta.weekend_days` and `meta.week_start` numbering is not stated. The producer writes `[6, 7]` and `1` (ISO: Monday = 1, Saturday = 6, Sunday = 7). B1 accepts ISO 1..7 and JavaScript 0..6 (7 and 0 are both Sunday). Ask: pin ISO in the contract. [read in source]
CQ-3. `updated_at` in the 409 `current`: the contract names it, not its format. The producer sends ISO-8601 with the offset (`ApiTime::iso`, e.g. `2026-12-15T11:42:07+00:00`), on both routes since they share `TaskScheduleService`; `ApiTime`'s own comment says a bare `Y-m-d H:i:s` made every client guess the zone. B1 passes the text through untouched (its fixtures now use the ISO form); a screen should format it in the viewer's zone. Ask: state it in section 5. [read in source]
CQ-4. The batch answer: the contract says only "per-item reasons on failure". The producer answers with `results[] {index, task_id, ok, moved, status, code, message, current, schedule}`, at the top of a refusal and inside `data` on success (plus `batch_id`), with codes `forbidden | not_found | validation | refused | schedule_changed | rolled_back`. B1 reads `message` before `reason` and keeps `code` and `current` per task. Ask: put the item shape in section 5 (screens depend on `code` and `current`). [read in source]
CQ-5. The batch limit: the producer validates `moves` as 1..100 (`ScheduleBatchController::MAX_MOVES`). The contract is silent on what "Move dependents" does beyond 100. B1 refuses to build such a batch and says so (it never splits one: all-or-nothing). Ask: confirm that the screen should say "too many to move at once", or raise the limit. [read in source]
CQ-6. D6's due-only exception. The contract text says an edge is `incomplete` "unless the successor's due date is before the predecessor's, which is violated". The producer's final rule is different in two ways: it adds the lag, and it also covers start-to-start (section 4). B1 now follows the producer exactly. Ask: amend the contract text to the producer's rule. [read in source; verified by the differential run]
CQ-7. DT-26, the milestone move: the contract says "existing milestone route, date-only". `PUT /task-management/milestones/{id}` (`DependencyController::updateMilestone`) validates `project_id`, `name`, `target_date` and `status` as required and writes `description` from the request (`milestoneValidator`, `milestonePayload`), so a date-only request is refused or blanks the description, and the feed's milestone row carries no description to send back. B1 plans a milestone move (`planMilestoneMove`) but builds no request. Ask: a date-only milestone route, or the description in the feed row. [read in source]
CQ-8. `include`: the producer treats an absent `include` as all three of `tickets,milestones,dependencies` and `none` as none; the contract lists only the three names. On the schedule route, `include=dependencies` returns `data.dependencies[]` in the feed's edge shape (`TaskScheduleService::dependenciesOf`); the contract says only "returns the derived state". Ask: document both. [read in source]
CQ-9. The contract's 409 body cannot reach a screen through the repo's shared client. `ApiError` in `services/core/api-client.ts` keeps only `message`, `errors` and `detail`, so `code` and `current` are lost for `taskService.updateTaskSchedule` and `taskService.batchSchedule`. B1's `scheduleTask` and `scheduleBatch` read the answer themselves. Ask the lead: either give `ApiError` the parsed body (a change outside B1's files) or make these two functions the only schedule writers on the Gantt. [read in source]
CQ-10. Redaction: a viewer without the ticket right gets `title: null`, `ticket_no: null`, `organization: null`, `redacted: true`, and the linked task's `title: null`, but still the task's dates, status and `can`. The contract (D3) says a ticket never widens who sees a task's text; it does not say that dates and status of the linked task stay visible. B1 draws the bar and the sentence "Support ticket" for it. Ask: confirm that showing the dates is intended. [read in source]

Resolved while I worked (no longer questions): list filter names (now `customer`, `parent`, `department`, `include_archived` as the contract and the producer agree); the old `ASSUMED:` markers (none is left in code; the header of `types/support-projects.ts` explains the convention).

## 9. Findings for other tracks

- Fixtures here are written by hand from the producer's PHP; a later change in the producer that is not copied here will not fail B1's tests. A test that takes a REAL `GanttFeedService` answer and reads it with `normalizeFeed` (expecting no problems) would close that gap and belongs with Track A or C. [inferred]
- The producer's `DependencyScheduleRules` is now the single source of the edge rule on the server; B1 mirrors it and `B1-evidence/diff-edgestate.*` can be re-run after any change to the PHP class to prove they still agree. [verified]
- Fixture sentences (for example "...while you were moving it.") differ in wording from the server's ("...while you were working on it."); B1 code passes the server's sentence through and only its own fallback sentence is written by B1. Cosmetic. [read in source]

## 10. Not done / not verified

- Nothing was drawn: no component, no DOM, no pointer or keyboard events in a browser, no axe. All of B1 is pure functions plus a stubbed `fetch`. Pixel positions, hit areas and key maps are checked as numbers and functions only. [unverified in a browser]
- No request was made to a running server. The producer's answers were read in source and turned into fixtures by hand; none was captured from a live response. The first real proof is a real feed read by `normalizeFeed`. [unverified against a server]
- The 600-task and drag-frame budgets of section 9 of the contract belong to the browser journeys (track C); only the Node timing of section 6 exists. [unverified in a browser]
- No run on Linux, in CI, or with the project's full `npm test` (which also runs other sessions' test files); only `lib/gantt/*.test.ts` was run. [unverified]
- ICU differences between Node and the browsers for the date words. [unverified]
- Whole-project `tsc`: see section 3 for the run made at the end; it can show errors of other sessions' in-progress files, which I report but do not touch.
- The milestone drag request (CQ-7) and the "Use mine" resend in a real conflict are covered by tests only; no route exists to try them against. [unverified end to end]
- The self-mutation check is mine: it can only show gaps in places I thought to mutate.
- I ran no database query, read no `.env`, printed no secret, sent nothing, started no server or port, spawned no agent, committed nothing. [verified: by what I ran]

## 11. How to re-run everything

See the worklog (`Docs/support-projects/briefs/B1-worklog.md`, "Commands to re-run"). In short, from `C:\Users\MILAN\Downloads\g2gv0` in PowerShell: the nine-file test command in each zone (section 2), the `tsc` and `eslint` commands (section 3), `node --import tsx <B1-evidence>\diff-edgestate.ts out.json` then `php <B1-evidence>\diff-edgestate.php out.json` (section 4), and `python -u mutate_p8.py <results.json> "" <mirror>` from `B1-evidence/mutation/` after recreating the mirror (section 5; paths inside the scripts are absolute to this PC).
