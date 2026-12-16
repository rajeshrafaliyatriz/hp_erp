# B1 worklog (front-end core, g2gv0, branch milan1)

Owner of this file: track B1. Started 15 Dec 2026 ~17:20 IST. Tags: verified / read in source / inferred / unverified. Report: `Docs/support-projects/_evidence/frontend/B1-report.md`.

## STATE AT THE SAFE STOP (15 Dec 2026, ~19:00 IST)

- All six work packages (WP-B1 .. WP-B6) are DONE and GREEN. Nothing is half-edited: every file listed below is valid TypeScript and its tests pass. [verified: last runs below]
- Tests: 403, `lib/gantt/*.test.ts` (9 files), all pass in 7 time zones (machine zone Asia/Calcutta, America/Los_Angeles, Asia/Kolkata, America/Havana, Pacific/Auckland, Australia/Lord_Howe, UTC). [verified]
- `tsc` (my files plus everything they import): exit 0, no output. `eslint` on my 23 files: 0 errors, 0 warnings. [verified]
- Self-mutation check: 249 mutants over 8 passes, 245 killed, 2 equivalent, 2 superseded by a rewrite (their replacements were killed). [verified, own harness]
- Nothing is committed, pushed or deployed by me. No server, no port, no `next dev` / `next build` / `npm install` / `npx`, no database access, nothing sent anywhere. [verified: I ran none]

## RESUME POINT (for the next session, which starts the screens brief B2)

B1 needs no more work to be consumed. Start at `Docs/support-projects/briefs/B2-screens-and-gantt.md`. The screens are built on the modules below; nothing in `components/` exists yet. Read the "API map" section first. Open items that touch B1 (none blocks B2):

1. Contract questions CQ-1..CQ-10 in the report (the contract should be amended to match the producer; B1 already reads the producer's real shapes).
2. A screen that needs the per-task reasons of a refused batch or the 409 body must call `scheduleTask` / `scheduleBatch` (services/support-projects/schedule.ts), not `taskService.updateTaskSchedule` / `batchSchedule` (their `ApiError` drops the body).
3. Milestone drag (DT-26): `planMilestoneMove` plans only; no request is built because the existing `PUT /task-management/milestones/{id}` replaces the whole record (CQ-7).
4. Nothing was run against a live server or in a browser: the first real-feed run (B2 / track C) is the first proof against real answers.

## Files I created or edited (explicit paths)

g2gv0 (`C:\Users\MILAN\Downloads\g2gv0`), all new unless marked:

- `types/support-projects.ts` (553 lines): the wire types of CONTRACT section 5, aligned to the producer's real answers.
- `services/support-projects/index.ts` (112): `supportProjectsService` (list, get, create, update, archive, options, tickets, link/unlink ticket, ticket options, implementations).
- `services/support-projects/schedule.ts` (248): `scheduleTask`, `scheduleBatch` (own fetch; a 409 and a batch refusal come back as values).
- `lib/gantt/dates.ts` (333), `lib/gantt/dates.test.ts` (367; 32 tests)
- `lib/gantt/scale.ts` (412), `lib/gantt/scale.test.ts` (405; 37 tests)
- `lib/gantt/model.ts` (773), `lib/gantt/model.test.ts` (648; 70 tests)
- `lib/gantt/layout.ts` (541), `lib/gantt/layout.test.ts` (555; 50 tests)
- `lib/gantt/deps.ts` (512), `lib/gantt/deps.test.ts` (702; 63 tests)
- `lib/gantt/intents.ts` (248), `lib/gantt/intents.test.ts` (429; 42 tests)
- `lib/gantt/pending.ts` (267), `lib/gantt/pending.test.ts` (422; 30 tests)
- `lib/gantt/keyboard.ts` (293), `lib/gantt/keyboard.test.ts` (369; 32 tests)
- `lib/gantt/feed-query.ts` (73): `ganttFeedQuery`, the query a feed request sends.
- `lib/gantt/fixtures.ts` (320): test-only builders (`scenarioFeed`, `producerFeed`, `conflictBody`, ...). Not for screens.
- `lib/gantt/client.test.ts` (654; 47 tests): feed query, `taskService.getGanttFeed / updateTaskSchedule / batchSchedule`, `scheduleTask`, `scheduleBatch`, `supportProjectsService`.
- `services/task/index.ts` (EDITED, +28 / -0, `git diff --stat` verified; existing functions byte-identical): optional `expected` and `via` in the `updateTaskSchedule` payload type, new `getGanttFeed` and `batchSchedule`, two imports.

hp_erp (`C:\Users\MILAN\Downloads\hp_erp`):

- `Docs/support-projects/briefs/B1-worklog.md` (this file)
- `Docs/support-projects/_evidence/frontend/B1-report.md`
- `Docs/support-projects/_evidence/frontend/B1-evidence/` (scripts and raw outputs: `run-tz.ps1`, `zones-final.txt`, `tsc-targeted-final.txt`, `tsc-targeted-tsconfig.json`, `eslint-final.txt`, `diff-edgestate.ts`, `diff-edgestate.php`, `diff-edgestate-old.ts`, `edgestate-differential-output.txt`, `mutation/` with the mutation scripts and result JSON)

Outside both repos (scratch, mine, safe to delete): `D:\dev\sp-scratch\B1\` (mutation mirrors and logs), and files in the session scratchpad. No file of another session was edited.

## Work packages (final)

| WP | Status | Files | Tests |
|---|---|---|---|
| WP-B1 types + typed client | DONE | types/support-projects.ts, services/support-projects/{index,schedule}.ts, lib/gantt/feed-query.ts, services/task/index.ts (+28/-0) | client.test.ts 47 |
| WP-B2 dates + scales | DONE | lib/gantt/dates.ts, scale.ts | 32 + 37 |
| WP-B3 layout | DONE | lib/gantt/model.ts, layout.ts (+ fixtures.ts) | 70 + 50 |
| WP-B4 dependencies | DONE | lib/gantt/deps.ts | 63 (+ 114,688-case differential against the PHP rule) |
| WP-B5 interaction model | DONE | lib/gantt/intents.ts, pending.ts | 42 + 30 |
| WP-B6 keyboard | DONE | lib/gantt/keyboard.ts | 32 |
| Final: tsc, eslint, time zones, self-mutation, report | DONE (whole-project tsc 18:54: exactly the 13 known errors in lib/signals + lib/intelligence-center, none in my files) | | |

## Commands to re-run (from `C:\Users\MILAN\Downloads\g2gv0`, PowerShell)

The nine test files: `lib/gantt/client.test.ts dates.test.ts deps.test.ts intents.test.ts keyboard.test.ts layout.test.ts model.test.ts pending.test.ts scale.test.ts` (each under `lib/gantt/`).

```
# 1. the machine zone (Asia/Calcutta on this PC)
node --import tsx --test lib/gantt/client.test.ts lib/gantt/dates.test.ts lib/gantt/deps.test.ts lib/gantt/intents.test.ts lib/gantt/keyboard.test.ts lib/gantt/layout.test.ts lib/gantt/model.test.ts lib/gantt/pending.test.ts lib/gantt/scale.test.ts

# 2. Los Angeles, then 3. Kolkata. TZ MUST be set before node starts, and in PowerShell (Git Bash did not reliably honour it).
$env:TZ = 'America/Los_Angeles'; node --import tsx --test <the same nine files>; Remove-Item Env:TZ
$env:TZ = 'Asia/Kolkata';        node --import tsx --test <the same nine files>; Remove-Item Env:TZ

# all seven zones in one go (the script sets TZ per run and prints one line per zone):
powershell -File Docs\support-projects\_evidence\frontend\B1-evidence\run-tz.ps1 -Files <the nine files> -Zones '', 'America/Los_Angeles', 'Asia/Kolkata', 'America/Havana', 'Pacific/Auckland', 'Australia/Lord_Howe', 'UTC'
```

Expected: `# tests 403  # pass 403  # fail 0` in every zone. The first test of `dates.test.ts` checks `getTimezoneOffset()` against the zone that was asked for, so a run in which TZ was not honoured fails loudly instead of passing in the wrong zone.

```
# types: my files and everything they import (needs a tsconfig that extends the repo's; the copy is in B1-evidence)
node node_modules/typescript/bin/tsc -p Docs\...\B1-evidence\tsc-targeted-tsconfig.json     # exit 0, no output
# lint, my files only
node node_modules/eslint/bin/eslint.js lib/gantt types/support-projects.ts services/support-projects services/task/index.ts   # 0 problems
# the dependency rule against the server's PHP class (114,688 cases):
node --import tsx <B1-evidence>\diff-edgestate.ts out.json ; php <B1-evidence>\diff-edgestate.php out.json     # mismatches=0
```

## API map for B2 (what to call for what)

- Read the feed: `taskService.getGanttFeed(context, params)` (services/task) -> `normalizeFeed(answer.data, { now })` (lib/gantt/model) -> `GanttFeed` (rows by key, children, edges, tray, meta, `problems`). A bad row is repaired and listed in `feed.problems`; only a non-feed throws `GanttFeedError`.
- Draw: `createTimeline`, `buildHeader`, `weekendBands`, `todayMarker`, `suggestRange`, `fitToRange` (lib/gantt/scale); `layoutFeed(feed, { timeline, collapsed, shown })` -> rows with geometry (bar / deadline / milestone / summary / none), hit areas, handles, anchors, tray; `layoutEdges(feed, layout, { shown })` -> routed lines with state and sentence; `describeRow`, `rowAt`.
- Gesture to request: `planIntent(task, shownWindow, intent)` -> `Plan` or `Refusal` (lib/gantt/intents); `scheduleBody(plan.write, expected)` -> the exact body; keys: `barKeyAction`, `treeKeyAction`, `rovingTabIndex`, `liveMessage`, `describePlan` (lib/gantt/keyboard).
- Keep what the user sees until the server answers: `step(state, action)` -> `{ state, send[] }` (lib/gantt/pending); `shownWindows(state)` feeds `layoutFeed`'s `shown`; each entry of `send[]` goes to `scheduleTask`; its outcome (`saved` / `conflict` / `refused` / `failed`) goes back as an action. A refetch is announced to the reducer so SP-29 holds.
- Move dependents: `proposeMoveDependents({ feed, rootTaskIds, shown })` -> preview; `fitsInOneBatch`, `toBatchBody(proposal, versionOf)`, then `scheduleBatch`.
- Support Projects screens: `supportProjectsService` (services/support-projects), types in `types/support-projects.ts`.

## Log

- 17:20-17:35 IST read the six briefs, CONTRACT sections 2/4/5/7, SP-13/24..30, research C parts 2-3; read `services/task/index.ts`, `services/core/api-client.ts`, `lib/date-only.ts`, the schedule controller and `DependencyController::schedule()`. Findings that shaped the work:
  - `ApiError` (services/core/api-client.ts) keeps only `message`, `errors`, `detail` of an error body; the 409 body's `code` and `current` are lost. The conflict state needs `current`, so the schedule calls that must read a 409 use their own fetch (read in source).
  - `apiClient.get` takes `Record<string,string>`: an array parameter is sent as indexed keys (`project_ids[0]=1`), which PHP reads as an array.
  - The repo's zone-test convention (a first test that checks `getTimezoneOffset()`, lib/task/server-time.test.ts) was copied.
- 17:20-17:54 WP-B2 .. WP-B6 written, each with its tests (green on the first run in the machine zone). Day numbers are integers (Hinnant civil algorithm), no `Date` in arithmetic; cross-checked against `Date.UTC` for every day 1900-2100 and every 13th day 1000-9999.
- 17:54-18:20 self-mutation passes 1-4 (about 205 mutants): real gaps found and closed with new tests (18 over all eight passes) (inverted equal dates, same-day cascade, completed+locked precedence, move order, hidden-edge anchors, milestone lock, year in a spoken date, half-pixel rounding, 409 codes, ...). Zone-dependent mutants (a UTC `Date`, UTC words) survive in a zone east of Greenwich, so those passes were run under America/Los_Angeles: all killed.
- 18:20-18:35 aligned B1 with the REAL producer (Track A's code, read in source): feed rows carry `key`, `position`, `order` = kind word; tickets `ticket_no` / `organization` / `redacted`; `meta.weekend_days` = `[6,7]`; batch items `{index, task_id, ok, moved, status, code, message, current, schedule}`; list filter names `customer / parent / department`; `include=none`; `MAX_MOVES = 100`. Types, model, transport, fixtures (`producerFeed()` is type-checked against the wire types and reads with zero problems) and tests changed accordingly.
- 18:35-19:00 SAFE-STOP ORDER from the lead received. Finished only what could be made green within minutes:
  - Pass 5/6/7/8 of the self-mutation check on the producer-alignment code: 1 survivor found (a numeric `order` as sibling order) -> test added.
  - Found by reading `DependencyScheduleRules` (Track A's shared PHP class): my `edgeState` differed from the server in 1,784 of 114,688 grid cases (the due-only exception ignored the lag and had no start-to-start case). Fixed in `lib/gantt/deps.ts`; a differential run of the TypeScript against the PHP class now shows 0 mismatches; 4 tests added; the old rule fails the same harness (so the harness can fail).
  - Added the missing test for a 409 with the right code and no usable `current`; one test for the batch body of a start-only / due-only task; fixture timestamps made ISO like the producer's; two stale comments corrected (`include=dependencies` is no longer "ASSUMED").
  - Final runs: 403 tests x 7 zones green, targeted tsc clean, eslint clean.

## Not done / not verified (honest list; details in the report)

- Nothing rendered: no DOM, no pointer events, no browser, no axe. Everything here is pure functions plus stubbed `fetch`. (unverified in a browser)
- No request was ever made to a running server. The producer's answers were read in PHP source and turned into fixtures by hand; they were not captured from a live response.
- No performance claim beyond a throwaway timing of the pure core in Node (see the report).
- The contract still says what the producer no longer does in several places (CQ-1..CQ-10).
- Whole-project `tsc` (18:54, 302 s): exit 2 with exactly the 13 known errors in `lib/signals/*` and `lib/intelligence-center/*`, none in my files, none added by me. It started before three timestamp strings in test files were changed; the targeted `tsc` after them is clean.
