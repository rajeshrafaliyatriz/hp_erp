# Track F — the front end of the linked tasks, ticket pick-up and the project link

Read first: `Docs/task-integration/CONTRACT.md` (C1, C4, C5), `FINDINGS.md` (Bug 1.2.3, 1.1.2), `Docs/task-integration/00-PROGRESS.md` (Status). Acceptance lines you serve: A2 (a task made in the Task Calendar with a project reaches the project; a failed link is a visible failure, never a green success), A4 (an employee picks up an unassigned support ticket from Task Management and tracks it there), A5 (a task that came from a CRM record or a ticket says so and opens it).

## The back end you code against (built and verified; do not edit it)
All calls need `?syear=<context syear>` like the other task-management calls in `services/task/index.ts`; follow that file's style (`apiClient`, `context`).
- `POST /task-management/my-tasks/quick` now also accepts `project_id` (number) and `workstream_id` (number|null). One write: success `201 {status:1, data:{id, project_id, workstream_id}}`; a refusal is `403` or `422` `{status:0, message}` and NOTHING was created (the message already ends "The task was not created.").
- `PUT /task-management/my-tasks/{id}/project` body `{project_id: number|null, workstream_id?: number|null}` puts the caller's own task in a project (or, with null, takes it out). `200/201 {status:1, message, data:{task_id, project_id, workstream_id}}`; `403` ("not part of that project", "only your own task"), `404`, `422` (archived project, wrong workstream) as `{status:0, message}`. This is what the Assign Task modal and the Edit path must use for the project, NOT `POST /projects/{id}/tasks` (that route needs the project-management role an Employee does not have; measured: even a project's own manager got 403).
- `GET /task-management/support-queue?page=&per_page=` -> `{status:1, data:{enabled:boolean, tickets:[{id, ticket_no, title, priority, status, organization, created_at}], meta:{total,page,per_page}}}`. `enabled:false` (switch off or no Support tables) means: render nothing. `created_at` is ISO with offset: use `lib/task/server-time.ts` for "ago".
- `POST /task-management/support-queue/{id}/claim` -> `201 {status:1, message, data:{task_id, ticket_id}}`; `409` (someone else got it first, or it is closed), `404`, `503` (not switched on) as `{status:0, message}`.
- `GET /task-management/my-tasks` items and `GET /task-management/my-tasks/{id}` now carry `source: null | {type, id, label, url}` (`type` e.g. `ticket`, `calendar_event`, `lead`; `url` is a front-end address such as `/module/crm/support/tickets/12`, or null).

## You own exactly these files (nobody else edits them)
In `C:\Users\MILAN\Downloads\g2gv0`:
- `services/task/index.ts` (add `getSupportQueue`, `claimSupportTicket`, `linkMyTaskToProject`; extend `quickAddMyTask` with the project fields; types for `source`)
- `components/domain/task/self-task-entry-modal.tsx` (send the project in the SAME quick-add request; remove the second `attachTaskToProject` call and the swallowed catch)
- `components/domain/task/task-calendar-view.tsx` (only the handling of the `onCreated(message)` banner around lines 619 and 724, so a failure is shown as an error in the error colour and role, not in the green success style; if the modal can show its own error and stay open, that is better: a refused task is NOT created, so keep the user's form)
- `components/domain/task/create-task-modal.tsx` (ONLY the project attach/detach after create and in `saveEdit`, about lines 991-1069 and the create `submit`: switch to `linkMyTaskToProject`; a failed link after a successful create must be shown as an error naming what happened ("the task was saved but could not be put in <project>: <reason>") and must not close as a success. Do NOT touch the Department / Job Role / Assignee / prefill code: another track just fixed it and `lib/task/edit-form-guards.test.ts` (35 tests) must stay green)
- `components/domain/task/my-tasks-view.tsx` and a new `components/domain/task/support-queue-panel.tsx` (the "Support tickets waiting for someone" panel INSIDE the existing My Tasks screen; no new sidebar entry, no new route; shown only when `enabled` and there is at least one ticket; each row: ticket number, title, priority, organization, age, a "Pick up" button; after a successful claim refresh My Tasks and say "It is now in your tasks"; 409 -> say it was taken and refresh the queue; 503/404 -> plain sentence; button disabled while the call runs; keyboard and screen-reader friendly, contrast-safe (see `unslop`/`web-design-guidelines` skills for taste; match the existing My Tasks look))
- a source chip + link ("From support ticket TT-12 - open") in `components/domain/task/my-task-details-drawer.tsx` and on the task rows of `my-tasks-view.tsx` (use `source.label` and `source.url` with a normal Next link; nothing when `source` is null)
- new pure helpers and tests under `lib/task/` (the front end's test runner only sees `lib/**` and `packages/**`: `node --import tsx --test lib/task/<file>.test.ts`): put the decisions there, e.g. mapping a refused response to the sentence shown, deciding whether the queue panel renders, the "ago" text for a ticket, and the source chip's text/URL safety (only same-origin relative addresses starting with `/` are links)
Do NOT edit `task-workspace.tsx`, `date-utils.ts`, `extension-format.ts`, `tm-audit-logs.tsx`, `backlog-board.tsx`, `lib/task/server-time.*`, `lib/task/edit-form-guards.*` (other tracks' finished work), nor anything under `components/domain/signals/*`, `lib/signals-nav.ts` or the CRM screens.

## How to work
1. Write the pure-logic tests first (red), then the code. Run `node --import tsx --test lib/task/<your test>.test.ts` and re-run `lib/task/edit-form-guards.test.ts` and `lib/task/server-time.test.ts` (set `$env:TZ` from PowerShell for the latter; Git Bash drops it) to prove you broke nothing.
2. eslint only on your changed files: `node node_modules/eslint/bin/eslint.js <files>`; run `node node_modules/typescript/bin/tsc --noEmit` ONCE at the end (about 40 s) and report only errors in your files (13 errors elsewhere are known and not yours).
3. Mutation proof for each pure rule you add: undo it, name the red test, restore.
4. Do not render in a browser yourself (the lead runs the real-browser pass with his own script against his servers); say in your report what you could not verify.

## Rules (binding)
- No servers, no calls to 127.0.0.1:8000 or localhost:3000 (single-threaded backend; a second client wedges it). No database access. No commits, branches, worktrees or sub-agents. Never print tokens. Nothing may send email/SMS/webhook.
- Keep diffs small and local; match the surrounding style and comment density. Several of these files are large: do not reformat them.

## Report back (one message, plain)
Files changed (path + one line each), tests with exact commands/results, mutation proofs, what you could not verify (browser), anything you found outside your files.
