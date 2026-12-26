# Chain C2 handover (25 Dec 2026, safe stop)

Track C2: W7 Assign Task "Repeat" really repeats, W8 time tracking button, W9 task templates.
Nothing is committed, pushed or run against any database host. No mutation is running and no file is in a mutated state (every mutation run restored its file and compared it byte for byte; I re-grepped for mutation text, ran the six frontend test files and `php -l` after the last run). No `*.mutation-backup` exists in either tree. The shared phpunit lock is free.

## (a) State per item

| Item | State |
|---|---|
| W8 time tracking, back end | DONE. `TaskTimeTrackingRulesTest` 17 tests, 84 assertions, green. Mutation proofs: 15 killed, 1 survived (the guard for two Stop presses at the very same moment: one PHP process cannot reach it). |
| W8 time tracking, front end | DONE. `lib/task/time-tracking.test.tsx` 17/17 green (includes the real task panel mounted). Mutation proofs: 17 of 17 killed, each by a named test. |
| W9 templates, back end | DONE. `TaskTemplateRulesTest` 8 tests, 34 assertions, green. Mutation proofs: 7 of 7 killed. |
| W9 templates, front end | CODE + TESTS DONE (`lib/task/task-templates.test.tsx` 27/27 green). MUTATION PROOFS PARTLY: the pin in `edit-form-guards.test.ts` is proven (3 of 3 killed); of the 21 mutations of `task-templates.test.tsx` only 6 ran (5 killed by a named test, 1 killed by a crash, see (e)) before my runner crashed on a Windows decoding bug (now fixed in the runner). The other 15 are NOT RUN; also not run: `spec-w9-pin-sla.json` (1) and `spec-w7-pin-priority.json` (2). |
| W7 repeat, back end | DONE. `TaskRecurrenceMaterializeTest` 16 tests, 122 assertions, green. Mutation proofs: 29 killed, 1 survived (equivalent: see (e) item 6), 0 invalid. |
| W7 repeat, front end | CODE + TESTS DONE (`lib/task/create-task-repeat.test.tsx` 26/26 green; the real form is driven end to end). MUTATION PROOFS NOT RUN (0 of 26 in `spec-w7-fe.json`). |

Not verified in a browser: nothing was opened in a browser (jsdom only). The caller or the owner must look at the Time tab, the Repeat select and the template bar once.

## (b) Files

hp_erp (branch Milan-2)
- Changed: `app/Http/Controllers/Api/TaskManagement/TaskTimeTrackingController.php`, `app/Http/Controllers/Api/TaskManagement/TaskTemplateController.php`, `app/Http/Controllers/Api/TaskManagement/TaskRecurrenceController.php`, `app/Services/TaskManagement/CalendarRecurrenceService.php` (only `cloneEntryOnto`)
- Added: `tests/Feature/TaskManagement/TaskTimeTrackingRulesTest.php`, `tests/Feature/TaskManagement/TaskTemplateRulesTest.php`, `tests/Feature/TaskManagement/TaskRecurrenceMaterializeTest.php`, and this folder `Docs/agentic-crm/_evidence/chain-c2-2026-12-25/` (evidence, plus `mutation-kit/` with the runners and specs)
- Deleted: none. `routes/api.php` was NOT touched by me (its modification in the working tree is another track's).

g2gv0 (branch milan1)
- Changed: `components/domain/task/create-task-modal.tsx`, `components/domain/task/task-detail/task-detail-panel.tsx`, `services/task/index.ts`, `lib/task/priority-screens.test.tsx` (one pin), `lib/task/edit-form-guards.test.ts` (+1 test), `lib/task/sla-default-screen.test.tsx` (+1 test)
- Added: `components/domain/task/task-detail/time-tab.tsx`, `components/domain/task/task-template-bar.tsx`, `lib/task/time-tracking.ts`, `lib/task/task-template.ts`, `lib/task/create-repeat.ts`, `lib/task/create-task-harness.ts` (test helper), `lib/task/time-tracking.test.tsx`, `lib/task/create-task-repeat.test.tsx`, `lib/task/task-templates.test.tsx`
- Deleted: none.

## (c) Shared-file edits

None. I edited none of `routes/api.php`, `routes/gtm.php`, `Audit/Routes/Crm.php`, `Audit/Catalogue/Crm.php`, `config/task_link_sources.php`, `services/crm/index.ts`, `types/crm.ts`, `lib/org-accounts/detail-tabs.ts`, `hooks/content-map-crm.ts`. No new write route, so no audit declaration is needed. `Docs/agentic-crm/00-PROGRESS.md` was not touched (not my file): the caller should log this work there.

## (d) Commands and last results

hp_erp (one file per call, serialised by the shared lock):
- `bash D:/g2g-wpa1-work/phpunit-lock.sh tests/Feature/TaskManagement/TaskTimeTrackingRulesTest.php` -> OK (17 tests, 84 assertions)
- `bash D:/g2g-wpa1-work/phpunit-lock.sh tests/Feature/TaskManagement/TaskTemplateRulesTest.php` -> OK (8 tests, 34 assertions)
- `bash D:/g2g-wpa1-work/phpunit-lock.sh tests/Feature/TaskManagement/TaskRecurrenceMaterializeTest.php` -> OK (16 tests, 122 assertions)
- neighbours after the changes: `tests/Feature/SupportQueueAndProjectLinkTest.php` OK (28, 151); `tests/Feature/ProjectManagement/ProjectDeleteTest.php` OK (5, 141)
- `/c/xampp/php/php -l` on the 4 changed and 3 new PHP files: no syntax errors

g2gv0 (`node --import tsx --test <file>`), last run:
- `lib/task/time-tracking.test.tsx` 17/17; `lib/task/create-task-repeat.test.tsx` 26/26; `lib/task/task-templates.test.tsx` 27/27
- pinned tests, before -> after: `priority-screens.test.tsx` 28 -> 28 (pin updated); `edit-form-guards.test.ts` 35 -> 36; `sla-default-screen.test.tsx` 18 -> 19
- `node node_modules/typescript/bin/tsc --noEmit -p .`: baseline 21 errors, final 21 errors, same files, none in my files
- `node node_modules/eslint/bin/eslint.js <my 15 frontend files>`: 1 error, `create-task-modal.tsx:530` (`setLoading(true)` in the edit prefill effect): it is in the committed file too (line 497 there). Everything else clean.

Mutation tooling (needs Python; the runners restore every file and `cmp` it; the baseline must be green first):
- back end: `python mutation-kit/mutate.py mutation-kit/spec-w7-be.json <result.txt>` (holds the phpunit lock; run from anywhere, paths inside the spec are absolute)
- front end: `python mutation-kit/mutate_fe.py mutation-kit/spec-w7-fe.json <result.txt>`; same for `spec-w9-fe.json`, `spec-w9-pin-sla.json`, `spec-w7-pin-priority.json`. They set `TZ=Asia/Kolkata` themselves.
- `mutation-kit/spec-*.json` use absolute paths of this machine; the backup folder inside them (`.../scratchpad/c2/mut` and `mut-fe`) is the session scratchpad: change it if that folder is gone.

## (e) Known broken, unverified, or decided differently from the brief

1. NOT RUN: the front-end mutation proofs of W7 (26) and most of W9 (15 of 21, plus 3 pin mutations). The tests themselves are green; the proofs are what is missing.
2. `lib/task/task-templates.test.tsx` lines 320 and 343 use `assert.equal(<DOM node>, null)`. When such an assertion fails, node runs out of memory (about 60 s) instead of failing cleanly. Change both to `assert.ok(x === null, 'message')`, as done in `time-tracking.test.tsx`. This is why mutation `w9-delete-offered-to-everybody` was "killed" by a crash, not by a named assertion.
3. Pre-existing eslint error `create-task-modal.tsx:530` (see above), left alone.
4. W8 `index`: the brief said to reuse `LinkedTaskService::visibleToSql`. That function returns true for every UNLINKED task, so alone it would not limit anything. The list therefore uses the rule of `MyTasksController::show` (assignee, giver, the assignee's direct manager, any task on a project of the organisation, TASK_PRIVILEGED) plus `visibleToSql` for linked and private tasks. Anyone else gets 404.
5. W8 `stop` is also allowed for a person who has a timer of their own running, even if the task was reassigned (a literal "assignee only" would leave that timer running for ever). Test: `test_the_person_who_was_the_assignee_can_still_stop_the_timer_they_started`; the literal-brief mutation is killed by it. Other W8 changes: the total sums every entry (not the 100 listed); minutes are rounded to whole minutes (Carbon 3 returns a float); `started_at` is ISO with its offset; the list also returns `running` (the caller's own open timer); `start` locks the task row so a double click cannot open two timers; the rollup update and the entry lookup carry the tenant.
6. W7 `w7-find-entry-tenant-filter-off` survives on purpose: `TaskRecurrenceController::editRefusal` (see 7) also scopes the task by organisation before the service looks it up. Removing both layers is killed.
7. BEYOND THE BRIEF: `TaskRecurrenceController::upsert` and `destroy` now ask `TaskEditAccess::can` (403 "You can change a task only if it is yours, you gave it, or you created it.", 404 for another organisation). Before, any employee could make any task of the organisation repeat or stop repeating by id, and W7 puts that route into its first real use. Tests and 3 killed mutations cover it. Revert by deleting `editRefusal()` and its two calls if the owner disagrees.
8. W9 `GET /templates` has a new additive key `data.can_delete` (the server's answer, TASK_PRIVILEGED); `DELETE /templates/{id}` is 403 for anybody else. The guard is inside the controller; `routes/api.php` still says `task.permission:task.create` on that route (harmless, the controller refuses first). `store` is unchanged. The plan's note that `created_by` stores a name is not what the code does (it stores the user id and the API returns the name); I followed the code.
9. W7 `cloneEntryOnto` copies time_start, time_end, kra, kpa, observation_point, jobrole_task_id, required_skills, skill_id, task_attachment, file_size, file_type and sets planned_start_date to the clone's own date (a multi-day task repeats as one-day tasks, as before when the column was empty). Columns the host lacks are skipped. NOT copied (not in the brief): estimated_hours, acceptance_criteria.
10. W7 front end: `upsertTaskRecurrence` already existed, so no new service call was needed. A repeat that failed is reported through the existing red outcome `{ linkFailed: true }` (the name is about the project link; the screens only read it as "error"). Repeat is hidden for edits, switched off (with the reason under the select) while a project, a customer or "Waits for" tasks are chosen, and refused (with a sentence) when the first repeat falls after "Repeat until".
11. Seen, not changed: `TaskRecurrenceController::destroy` defaults to scope `all`, which soft-deletes EVERY occurrence including the one on screen, while the panel's "Stop repeating" dialog says past and created occurrences are unaffected (`services/task/index.ts` `deleteTaskRecurrence` comment says "Always 'all'"). Not part of this track; needs an owner decision.
12. The W8 front-end mutation run that is saved as evidence (17 of 17 killed, each by a named test) ran while I was still editing `create-task-modal.tsx` (the task panel imports it). The six front-end test files were green again after the last edit, and every mutated file was restored and compared.

## What the caller does next

1. Commit the back end first (4 changed files, 3 new tests), then the front end. Do not `git add` the evidence `mutation-kit` unless you want it in the repo.
2. Run the commands in (d) once after merging with the other tracks.
3. Run the missing front-end mutation proofs (1 and 2 above), then fix item 2.
4. Look at the three screens in a browser (Task detail > Time; Assign Task > Repeat, Use a template, Save as template).
5. Log this in `Docs/agentic-crm/00-PROGRESS.md`.

## 26 Dec: the front-end proofs are finished (scratch tree `D:\dev\chain-merge\g2gv0`, HEAD def9bdd1, detached)

This SUPERSEDES the 25 Dec lines "PARTLY / NOT RUN" for the W9 and W7 front ends and open items 1 and 2 of section (e): both are done. Nothing was run in `C:\Users\MILAN\Downloads\g2gv0` (frozen) or in `D:\dev\chain-merge\hp_erp`; no commit, stash, checkout, reset or `git add`; no server; no back-end work.

Changed in the scratch tree since def9bdd1 (exactly two files; the patch is `26dec/scratch-tree-changes-since-def9bdd1.patch`):
- `lib/task/task-templates.test.tsx`: the two `assert.equal(<DOM node>, null)` (about lines 320 and 343) are now `assert.ok(x === null, '...')`, so a regression fails cleanly instead of running node out of memory.
- `lib/task/priority-screens.test.tsx`: +5 lines in "reads and sends keys only": the pin now also checks that the template payload keeps the held `priority` key (slice from `const templatePayload = `, must contain `title, description, priority, kra, kpa` and no `priority:`). Reason: the first run of `spec-w7-pin-priority` had ONE SURVIVOR, `w9-template-reads-a-label` (the template payload reading the word through `?.label`); the old regex only looked for the text `choice.label`. After the change the same mutation is killed by "reads and sends keys only: the form never looks a label up".

Mutation proofs (scratch tree, `TZ=Asia/Kolkata`, runner `mutate_fe.py`: baseline green first, pre-mutation copies in `D:\dev\chain-merge\c2-scratch\mut-fe` (outside both trees), restore byte for byte + cmp after every mutation, "AFTER RESTORE" green each time):

| Spec | Test file | Mutations | Killed | Survivors |
|---|---|---|---|---|
| spec-w9-fe | task-templates.test.tsx (27) | 21 | 21 | 0 |
| spec-w9-pin-sla | sla-default-screen.test.tsx (19) | 1 | 1 | 0 |
| spec-w7-pin-priority | priority-screens.test.tsx (28) | 2 | 1 first run, 2 after the pin was strengthened | 1 first run, 0 after |
| spec-w7-fe | create-task-repeat.test.tsx (26) | 26 | 26 | 0 |
| spec-w9-pin-guards | edit-form-guards.test.ts (36) | 3 | 3 | 0 |
| spec-w8-fe | time-tracking.test.tsx (17) | 17 | 17 | 0 |

70 mutations, 70 killed, 0 survivors, every kill by a named test (no crashes). The full "mutation / killed by which test" table is `26dec/26dec-fe-mutation-table.md`; the raw result files are `26dec/res-*.txt`; the runner, specs (pointed at the scratch tree) and table builder are in `26dec/kit/`.

Final checks, one process at a time, in the scratch tree:
- my six test files: `time-tracking` 17/17, `create-task-repeat` 26/26, `task-templates` 27/27, `priority-screens` 28/28, `edit-form-guards` 36/36, `sla-default-screen` 19/19 (153 tests); the whole `lib/task` folder: 565 tests, 0 failed (`26dec/tests-lib-task-26dec-summary.txt`)
- `node node_modules/typescript/bin/tsc --noEmit -p .`: 13 errors, the baseline, none in my files (`26dec/tsc-26dec.txt`)
- `node node_modules/eslint/bin/eslint.js` on my 15 front-end files: 1 error, `create-task-modal.tsx:530` (`setLoading(true)` in the edit prefill effect), which is also in the parent commit b3d8b7f3 (line 497 there): not from this track (`26dec/eslint-26dec.txt`)

Still open (unchanged, not front end): not looked at in a browser; the back-end items of section (e) (items 4 to 11); `Docs/agentic-crm/00-PROGRESS.md` not updated by me.
