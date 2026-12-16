# Track C report: Process builder screens (g2gv0, branch milan1) — AGENT-READ until the lead's verification section below says otherwise

Saved by the lead on 15 Dec 2026 from the subagent's hand-back message (a3c0d5da28b093a03). The subagent made no git change. Tags in its text: [V] it ran it, [S] read in source, [I] inferred. **None of it is the lead's own evidence until section "Lead verification" is filled in.**

## Built (75 files, all in its three folders; `add-process/page.tsx` replaced)
- **Pages** (`app/platform-services/add-process/`): `page.tsx` is the hub (keeps `?module=`; search, place, group, status and page in the address). `[id]/page.tsx` is the workspace with `?tab=`. `runs/[runId]/page.tsx` is the run view.
- **`components/domain/process/`**: `index.ts` exports `ProcessHub`, `ProcessWorkspace`, `ProcessRunView`, `StepRail`, `WORKSPACE_TABS`.
  - `hub/`: process-hub, where-nav (a select on phones), process-table, waiting-list, empty-hub (three starter templates), new-process-sheet, where-field, group-field (create in place), template-picker (step preview), import-dialog (unread lines shown by number), choice-chips.
  - `workspace/`: process-workspace, use-editor (etag, unsaved state, 409), steps-tab, step-row, step-drawer, add-step-menu, assignee-editor, next-steps-editor ("goes to" selects), problems-panel, publish-dialog (what changed), details-sheet, runs-tab, start-run-dialog, history-tab (compare and Restore), map-tab with a lazy process-map.
  - `run/`: process-run-view, run-dialogs.
  - root: step-rail, action-dialog, chips, notice, people, use-load, glyph, tone.
- **`lib/process/` pure logic**: types, read, client (every CONTRACT section 5 call), errors, labels (vocabulary and `forbiddenWordIn`), format, steps, validate (the server's problem codes mirrored), rail, catalog, hub-query, run-state, diff, map-layout, viewer. Test support: fixtures and screen-kit (a fake `fetch` server that filters, pages and checks the etag).

## Claimed proof
- Acceptance command `node --import tsx --test "lib/process/**/*.test.ts" "lib/process/**/*.test.tsx"` -> `# tests 327  # suites 81  # pass 327  # fail 0` (189 pure logic; 138 jsdom screen tests: hub 19, create sheet 17, workspace 52, run view 27, controls 19, map 4).
- `lib/platform` 171/171 unchanged. `tsc --noEmit`: 0 errors in its files, 14 elsewhere (`lib/signals` 11, `lib/intelligence-center` 2, `lib/fields/validate.test.ts` 1: other sessions' uncommitted files).
- eslint (the repo's own binary) on its three folders: no output.
- `assertVocabulary` over rendered text caught its own label "A written procedure" and the map library's screen-reader strings containing "node"; both fixed (map now passes its own `ariaLabelConfig`).
- Every control has a test that makes it do something; every drag has a Move up / Move down button path; the rail has a text equivalent ("Step 3 of 7: Interview, in progress").
- Stop-ship check: a save carries the etag it opened with and the next save the new one; a 409 shows "Somebody saved this process after you opened it." with "Reload this process"; Save and Publish stay off until it is read again.
- 25 mutants (14 M + 11 S), all red in the final run, files restored and hash-checked. M6 survived the first run (three rail tests added). S2 first crashed the runner with out-of-memory (`assert.equal` on a DOM node): 23 assertions changed to `assert.ok(x === null)`.

## Not done / not reached (its own list)
- **Nothing was rendered** (no 390/1024/1440 layout, focus ring, contrast or dark mode seen). Phone folding is by CSS only. The map's drawing is not seen (jsdom has no layout).
- "Where" counts only when the server sends `process_count`. "Open task" goes to My tasks (`/module/task-management/my-tasks`): no deep link to one task exists. Group filter is a searchable select (about 33 groups), status is chips.

## Requests to the lead
1. `registry.ts` `platform.add-process`: rename to "Process builder"; its `purpose`, `todayInG2g`, `toBuild` contain "procedure" and "workflow", and the hub header prints `purpose`.
2. Department tab swap: mount `<ProcessHub scope="department" departmentId={Number(department.id)} canManage={canManage} />`, with `onOpen={(id) => ...}` to open in place, then `<ProcessWorkspace processId scope="department" departmentId canManage />`. The back link is hidden in department scope unless `backHref` is passed. Another department's process is refused.
3. Track B payload shapes its reader assumes (CONTRACT section 5 names lists, not their items; `read.ts` tolerates a missing field):
   - `catalog.modules[]`: `{key, label, process_count?, submodules[{key,label,process_count?}], can{view,add,edit,delete}}`; `catalog.departments[]`: `{id, name, process_count?}`; `catalog.groups[]`: `{key, label, module_key, is_custom}`; `catalog.templates[]`: `{key, name, group_key, module_key, step_count, steps[{title, step_type, actor_hint}]}`; the catalogue also carries `organization_process_count` and `can.add`.
   - import preview `issues[]`: `{line, text, message}`; a version row carries `steps` and `edges` (or `snapshot.*`) and `is_current`; `PUT /graph` answers `{etag, validation}`; a start answers `{id}`; a delete answers `{archived}`; `GET /runs` takes `process_id` and `status`. Optional extras: `events[]`, `can{cancel,reassign,override}` on a run and `can{...}` on a run step.
4. `lib/platform/process.ts` and `process-templates.ts` now have no importer; delete when the lead chooses.
5. `fixtures.ts` and `screen-kit.ts` are test-only and not in the `npm test` glob.

## Decisions the contract left open (its own)
- Reused `PageTabs`, `RecordDrawer`, `Field`, `useListQuery`, `useConfirm` from `components/shared/scaffolds` (the brief said no tablist exists; one does and Communication uses it).
- Start and End are fixed "Starts here" / "Ends here" rows, kept in the model, not numbered.
- Re-link rule: a step whose one way out is "the next row" follows the list on any add, remove or move; every other edge keeps its target by key.
- Unsaved baseline is what the server holds (a process saved without Start/End shows "Unsaved changes" until saved with them).
- Unknown step and assignee kinds are kept, not turned into tasks or cleared. A group made in place belongs to no module. Reference steps outside a department have no document picker.
- Publish stays clickable while problems exist, with `aria-disabled`, and moves focus to the problem list (no dead disabled button).

---

## Lead verification (15 Dec 2026, ~15:20; tags: verified = the lead ran it and saw it; read = read in source)

1. **verified** - the acceptance command re-run by the lead: `node --import tsx --test "lib/process/**/*.test.ts" "lib/process/**/*.test.tsx"` -> `# tests 327 / # suites 81 / # pass 327 / # fail 0`. (Log in the lead's scratchpad; numbers equal the agent's.)
2. **verified** - `lib/platform` 171/171 pass (baseline unchanged); `node node_modules/eslint/bin/eslint.js app/platform-services/add-process lib/process components/domain/process` exits 0 with no output; `tsc --noEmit` shows 0 errors in `lib/process`, `components/domain/process`, `app/platform-services/add-process` and 15 `error TS` lines elsewhere (`lib/fields` 2, `lib/intelligence-center` 2, `lib/signals` 11: other sessions' uncommitted files).
3. **verified (spot-check 1 of 2)** - "`lib/platform/process.ts` and `process-templates.ts` have no importer": `grep` over app, components, lib and packages finds no import of either; the only mention is a path in a doc comment of `lib/process/client.ts`.
4. **verified (spot-check 2 of 2)** - "every drag has a button path" and "the vocabulary is asserted over rendered text": my own mutants that kill the Move-up button and that drop the word `workflow` from the guard are both caught by the tests the agent names.
5. **verified, the lead's own mutation proof** (`_evidence/mutation/mutate_track_c.py`, result `track-c-lead-mutation-result.json`, all eight files restored byte for byte): 8 mutants chosen by the lead, none of them the agent's 25 -> **7 caught, 1 SURVIVED**: a decision with only ONE way out passed the screen's own check (`out.length < 2` changed to `< 1`; no test failed). One mutant (a 409 no longer recognised) made `workspace-screen.test.tsx` spin at 100% CPU instead of failing cleanly; it was also caught by two ordinary assertions. **Action taken:** the lead added a test to `lib/process/validate.test.ts` ("a decision with only one way out is not a decision"); with the real code `validate.test.ts` is 24/24, with the mutant 23/24 (that test fails). The agent's suite is now 328.
6. **read - things the lead found that the agent could not**: (a) `app/platform-services/add-process/page.tsx` passes `canManage` as a constant `true`; only the server's `can_add` (which Track B does not send in the shape the reader expects, see PB-32) could hide "New process" from a view-only person, and the hub draws a disabled button rather than none; (b) the catalogue reader takes `organization_process_count` and a top-level `can.add`, Track B sends `organization {label, process_count, can}` and `department_can`; (c) the module tab, the department tab and the page of all processes are one component (good), but the department tab had no way to open a process in place: the lead added two optional props to `ProcessWorkspace` (`onBack`, `onOpenProcess`) and a wrapper `department-processes.tsx`, and swapped `process-tab.tsx` to it. The old `ProcessLibrary`, canvas builder and source panel are no longer mounted (kept in the repo untouched).
7. **not yet verified**: anything about how it LOOKS (the agent saw nothing rendered, nor has the lead yet): 1440 / 1024 / 390 px layout, focus rings, contrast, the map's drawing, empty/loading/error/60-step states on a real screen. That is the lead's browser pass (jobs J1-J9) and the Unslop / impeccable / web-design-guidelines audits on the rendered pages.
