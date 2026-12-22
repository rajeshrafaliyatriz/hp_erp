# Track A7 — editing a saved task never wipes the form

Read first: `Docs/task-integration/CONTRACT.md` (C7) and `FINDINGS.md` (Bug 1.2.2). Acceptance line A7: "In edit mode on a saved task, opening Department, Job Role or Assignee changes nothing else in the form (title, description, dates, times, priority, others). An assignee can be added to a previously unassigned task and saved."

## Facts already measured (raw evidence in `Docs/agentic-crm/_evidence/task-integration-2026-12-08/`, files `e2-*`)
- Real browser, saved task with only a Department: before choosing a Department the form held title, description, dates 2026-12-09 / 2026-12-08, times 10:00 / 11:00 and observer "Sonika Ashvinbhai Pansuriya". After choosing Department "Development" (the only way to enable Assign To): title "" and description "" and the observer back to "Select Observer". Dates/times survived in that run.
- Causes, read in source: `components/domain/task/create-task-modal.tsx` line ~1227 (Department `onChange`: `setTitle(''); setDescription('')` unless a backlog seed, plus `void chooseAssignees([])`) and `chooseJobRole` (~660-663 and ~712, which also flips `titleSource` so the title input is swapped for the catalogue picker). `chooseAssignees` already has the guard `!isEdit && !isBacklogSeed` at ~740; the other two were missed. Plain setters are used in the prefill effect on purpose (see the comment near 438-440).
- Why the user must touch Department at all: a task saved with only a Department stores that department id in `task_allocated_to`. The prefill (~431-447) finds the Department only through a person, so it shows "Select..." and keeps Assign To disabled.

## API change the lead is making (code against this shape; do not edit the back end)
`GET /task-management/workspace/{id}` for a task whose `task_allocated_to` is a department id (not a user of the task's tenant) will return `assignee_id: null`, `assignee: null`, and `department_id` / `department` = that department's id and NAME. For a task with a real person nothing changes (`assignee_id` = the person, `department` = the person's department name). So in edit mode: when `assignee_id` is null and `department` is present, set the Department state to that department name (the Department select's values are the department NAMES, keys of `directory`) and leave assignees empty, so Assign To is enabled without the user touching Department.

## You own exactly these files
`C:\Users\MILAN\Downloads\g2gv0`: `components/domain/task/create-task-modal.tsx`; new `lib/task/edit-form-guards.ts` and `lib/task/edit-form-guards.test.ts`.
Anything else (services/task/index.ts, task-detail files, other modals) you must not edit; report instead.

## How to work
1. Extract the decisions into pure functions in `lib/task/edit-form-guards.ts` so they can be unit tested with `node --import tsx --test` (the front end's test runner only picks up `lib/**` and `packages/**`): for example `shouldClearFieldsOnDepartmentChange({isEdit,isBacklogSeed})`, `shouldClearFieldsOnJobRoleChange(...)`, `departmentForPrefill({assigneeId, department, directory})`. Write the failing tests first, then make the modal use them.
2. Fix: in edit mode, changing Department, Job Role or Assignee must not clear title, description, dates, times, priority, KRA/KPA, observer, project, attachments; in create mode behaviour stays exactly as today. A Department change in edit mode may still reset the dependent lists (employees of that department) and the assignees, but NOT the observer and NOT the text fields. Job-role change in edit mode must not swap the title input to the catalogue picker.
3. Prefill as described above. Keep working when the API still returns an assignee (older back end).
4. Check: `node --import tsx --test lib/task/edit-form-guards.test.ts`; eslint on your files with `node node_modules/eslint/bin/eslint.js <files>`; run `node node_modules/typescript/bin/tsc --noEmit` once at the very end (2-7 minutes), and report only errors in your files (3 known errors exist elsewhere).
5. Mutation proof: undo each guard, name the test that goes red, restore.

## Rules (binding)
- Do not start any server and do not call the running servers (127.0.0.1:8000 backend is single-threaded; a second client wedges it). The lead will run the real-browser check with his own script. No database access. Do not commit, push, create branches or worktrees, or start sub-agents. Never print tokens. Nothing may send email/SMS/webhook.
- Match the surrounding style; the modal is large, keep your diff small and local.

## Report back
Files changed, tests with exact commands and results, mutation proofs, anything found outside your files (esp. other places in the modal that clear fields in edit mode), what you could not verify.
