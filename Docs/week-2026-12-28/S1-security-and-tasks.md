# S1: close the open doors, one overdue rule owned by G2G, Grade on the employee, tasks linked to job-role duties

Read `00-CONTRACT.md` first. Suggested back-end port 8011. Progress file: `PROGRESS-S1.md`. About 15 hours of work.
Order: A (security), C (overdue rule: S3 and S4 will want it), D (Grade), B (duty links). Ship each item on its own. Milan's messages in your session beat this file.

## A. Close the open AI and data routes (week-plan row 1, about 4 h)

Why: `POST /gemini_chat` spends the shared Gemini keys with no login check; Assign Task sends the task's title, description, assignees, KRA and KPI to a hard-coded test webhook; two Next.js routes trust whatever user id the caller sends.
What to build:
1. hp_erp `routes/web.php` lines 313 and 322 to 324: `AIassignTask`, `gemini_chat`, `AICourseGeneration`, `gammaContent`. Put each behind the same login-and-organisation check the API routes use (find it in `routes/api.php` and reuse the middleware; no new auth scheme). The user and the organisation come from the signed-in token, never from a request field. Signed out = 401. Their internal checks were never traced (audit): read each method and make sure it cannot be steered into another organisation's data once the user comes from the token.
2. Find every caller before you lock (grep g2gv0, hp_erp and `C:\Users\MILAN\Downloads\lms_k12` for each route name): a lock that silently breaks a caller is worse than the hole. If the front end calls them without a token today, fix the front end in the same change (these two PRs will be merged together). Assign Task autofill must keep working for a signed-in user.
3. g2gv0 `components/domain/task/create-task-modal.tsx` (around line 1448): remove the post to the `webhook-test` address. Check that no other file posts there, and that Assign Task works exactly as before without it.
4. g2gv0 `app/api/conversation/history/route.ts` and `app/api/mcp/queryBusinessData/route.ts`: require a signed-in session; take the user from the session, never from the URL or body; reading or clearing another person's chat = 403; signed out = 401. Copy the way the other Next API routes read the session.
5. `NEXT_PUBLIC_SUPABASE_SERVICE_ROLE_KEY` in the g2gv0 environment file: remove the line. `.env` is not tracked and stays that way. Tell Milan, in one plain line, that he must rotate that key in Supabase and delete it from the Vercel settings; that part is his. Search for other `NEXT_PUBLIC_` variables whose names suggest a secret and list the names only.
6. Tests: signed out gets 401 on each of the six routes; a signed-in caller gets through; another user's id on the two Next routes gets 403.
Left for March, but write it down: `ignoreBuildErrors: true` in `next.config.mjs` and the current `tsc` error list (turning it off now would break the build for sessions whose code is in the tree). Put the count and the files in your progress file.
Done when: all six routes refuse signed-out calls (a test each), the webhook is gone, the key line is gone, Assign Task autofill works for a signed-in user (one run).

## C. G2G owns the overdue-task rule: one rule, written once (week-plan row 12, about 3 h)

Decision (Milan, 29 Dec): G2G is the boss. The Shared Inference Engine is not wired in and no comparison with it is needed. The audit's real finding is that G2G itself has several separate ideas of "overdue".
What to build:
1. Find every place G2G decides that a task is overdue. Starting points from a grep: `app/Domain/Intelligence/Detectors/Hr/TaskWorkflowDetector.php`, `app/Domain/MasterSetup/Areas/TaskPrioritySlaArea.php` (the SLA), `app/Http/Controllers/Api/TaskManagement/` (`ReportController`, `WorkspaceController`, `LegacyTaskController`, `DependencyController`), `app/Http/Controllers/Api/Onboarding/OnboardingTaskController.php`, the dashboards, the "My tasks" lists in g2gv0, and any workflow condition. Make a small table: place, how it decides, and the count it gives for organisation 6 on dev today. Expect the counts to disagree; that is the evidence.
2. Write ONE rule in ONE place (a small class beside the other task domain code): given a task and "now", is it overdue, and by how many days. Decide, and write down in plain words: which statuses count as finished, what time of day a due date ends, which time zone (the organisation's), what a paused or blocked task does, and how the Master Setup SLA fits in. Every place in your table calls it. Keep the old numbers only where the old number was a different question (say so).
3. ACID for anything the rule triggers (a reminder, an escalation flag, a follow-up task): one transaction, all or nothing; idempotent with a unique key such as task + day + action, so a second clock or a re-run never doubles it; two simultaneous runs cannot both write; notifications leave after the commit.
4. Push the rule class early. S4's first workflow ("an overdue task") and S3's findings can then call it. Tell them in the PR comment.
5. Write `Docs/week-2026-12-28/DECISION-overdue-rule-owner.md`, one page, plain words, a small table first: G2G owns the rule, where it lives, what changed in each place, before and after counts for organisation 6. If Milan later wants the engine compared, the table is the baseline.
Done when: every place in your table reads the one rule, the before and after counts agree, the decision page exists.

## D. Grade on Add / Edit Employee (week-plan row 5, about 4 h)

Today: the organisation keeps its grade list in Master Setup ("Designations and grades": `app/Domain/MasterSetup/Areas/DesignationGradesArea.php`, `app/Services/People/DesignationGrades.php`). Probation and notice rules read a person's grade from the `level` of their `org_designation` row (`ProbationNoticeArea.php` line 27, `DbSubjectFacts::grades`). The employee form has no Grade select (nearest place: g2gv0 `components/domain/organization/employee-hire-terms.tsx`).
Milan's open question was "where is grade stored". You decide, with this aim: store it exactly where the probation and notice rules already read it, so that one saved value changes their result, and nobody who was not given a new grade gets a different result. If the only place is the designation row (shared by everyone with that designation), do not silently change it for other people: choose the least risky design, write the reasoning and a picture of the alternative in your progress file, and keep the old reads working. Ask Milan only if your choice could change an existing person's leave, payroll or notice result.
What to build:
1. Back end: accept `grade` on employee create and update; refuse a code that is not on the organisation's list ("That grade is not on your list."). An organisation with no grade list gets no select and one plain line telling HR to make the list first.
2. Front end: a Grade select on Add / Edit Employee fed by the grade list, next to the hire terms; shows the current grade; saving writes it. Vivek has been changing the same employee form: run `git log -5 --format='%h %an %s' -- <file>` on each file you touch and keep the hunks small.
3. Prove the effect with a test that reads the rule: save a grade, then the probation or notice answer for that person changes. Read-back test: post, then read.
4. Rights and organisation checks like the neighbouring employee endpoints.
Done when: a saved grade changes the probation and notice result, an unknown code is refused, the screen shows the grade on read-back.

## B. Link tasks to job-role duties (week-plan row 8, about 4 h)

Why: work cannot yet feed capability evidence. In organisation 6, 21 of 1,683 tasks link to a job-role task (audit; re-measure).
What to build:
1. Find where a task stores its link to `s_user_jobrole_task` today (the 21 linked tasks show the column). Create Task and Edit Task hit different backends (memory `g2g-task-create-vs-update-different-backends`): cover both.
2. Assign Task: when a title is typed and an assignee chosen, show up to three matching duties from that person's job role ("Looks like this duty: ..."), one click to attach, one click to ignore. Match by plain word overlap on the duty text: deterministic, no model call. The saved task carries the link; Edit Task shows it and can remove it.
3. Old tasks: a proposal list for organisation 6: each old task with its best matching duty and a score. A manager or HR approves or skips, one by one or in a batch; approving writes the link and an audit row; nothing is written without a person. Put the review inside an existing screen (job-role or task management area) and tell Milan where. An artisan dry-run prints the same list for the evidence file.
4. Rights: only people who manage that team see the proposals; scoped to the organisation; read-back test.
5. If the link column exists there is no database change; if you need one, follow contract section 7.
Done when: a new task can carry a duty link and shows it on read-back; the proposal list for organisation 6 exists and one approval writes exactly one link and one audit row; an unauthorised user gets 403.

## Finish line

PR links (hp_erp and g2gv0), `PROGRESS-S1.md`, and a Gujarati summary: what is locked now, what Milan must do (rotate the key), where the Grade select, the duty-link screen and the decision page are.
