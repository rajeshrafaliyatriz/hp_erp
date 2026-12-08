# Track B3 report: last backend clean-up (8 Dec 2026)

Tags: verified = I ran it; read = read in source; inferred; unverified. No server, no DB write, no commit, no sub-agent. Per the owner: no new tests, no mutation proofs.

## Result
All five items are coded. `php -l` clean on the 4 files [verified]. One run of 11 neighbour files: 228 tests, 225 pass, 3 fail, and all 3 fail BY CONTRACT (D17, see below), not by a defect [verified failing; cause inferred from the fixtures, see note].

## Files changed (all in my list; line endings stay LF, diff is 78+/25-)
- `app/Http/Controllers/Api/TaskManagement/WorkspaceController.php`
  1. `update()`: after the assignee refusal and the ongoing refusals, BEFORE the write, asks `sourceOwnedRefusal($tenant,$id,$columns)` with task_title, task_description, task_type (= `$resolvedPriority`, as the controller already resolves it) and task_date (only when `due_date` is sent; the save writes no time columns). 422 `{status:0,message}` like `LegacyTaskController::update`. The ongoing refusals stay first, so an ongoing edit still answers with its own sentence. [read]
  2. `followUp()`: when `describe()` is non-null the clone gets title `'[Follow-up] ' . title` (cut at 255) and a null description; an unlinked original is byte-for-byte as before (`'[Followup] '`, description copied). [read]
  3. `findTenantTask()` now applies `applyVisibility` (= `LinkedTaskService::whereVisibleTo`, privileged = TASK_PRIVILEGED, nothing asked while linked tasks are off). Its six callers are `updateVisibility`, `update`, `destroy`, `followUp`, `approve`, `comment`: a linked task the viewer may not see answers 404 "Task not found." in all six. There is no separate comment controller: comments and the visibility flip live here. [read]
- `.../ActivityController.php` (history + comments of one task): the existence check is now `whereVisibleTo` for a non-privileged viewer; hidden linked task = 404. Unlinked tasks and the switch-off case ask nothing extra. [read]
- `.../WorkstreamController.php` (`show`, the `tasks` list): added tenant, `t.syear` (same rule as the project card: tenant + syear of the project, which the scope already pins to the request), `deleted_at IS NULL` (was there), and `whereNotOngoing`. Also C10.1: each task now carries `source` (null for a task made by hand) through `describeMany`. The assignee join also matches the tenant. [read]
- `.../ReportController.php` (task management): `productivity` joins `tbluser` on id AND `u.sub_institute_id = report tenant`. I made the same assignee-tenant join in `delays` (its overdue list showed the name of another organisation's user with the same id). [read]

## Tests (verified, one run)
`php -d max_execution_time=0 vendor/bin/phpunit --no-progress --colors=never tests/Feature/WorkspaceOngoingAndVisibilityTest.php tests/Feature/TaskDashboardQuickFiltersTest.php tests/Feature/TaskEvidenceHooksTest.php tests/Feature/OngoingCountsTest.php tests/Feature/OngoingProjectsTest.php tests/Feature/SupportQueueAndProjectLinkTest.php tests/Feature/TaskManagementTimesOnTheWireTest.php tests/Feature/DeadlineExtensionApiTest.php tests/Security/DirectCallers/GroupXTaskManagementTest.php tests/Security/DirectCallers/GroupXSourceGuardTest.php tests/Unit/WorkstreamHealthTest.php`
Result: Tests 228, Assertions 915, Failures 3. The productivity/delays/project/workstream/approve/evidence/guard files are all green.

## Existing tests that go red BY CONTRACT (not my files; lead to fix or authorise me)
All three PUT `workspace/{id}` on a LINKED task with a title/description/priority/date that differs from what the task holds, which D17 now refuses with the sentence "The title ... comes from a ...":
1. `WorkspaceOngoingAndVisibilityTest::test_a_responsibility_can_still_be_renamed_put_on_hold_and_kept_undated` (line 227): sends `title: 'Changed title'` for an organization-owner task and asserts the rename (line 230). D17 says the title is the record's. Rewrite as "a responsibility can be put on hold" with the task's own title, and drop the rename assertion.
2. `WorkspaceOngoingAndVisibilityTest::test_a_normal_task_is_dated_edited_and_completed_as_before` (line 239): the task is a linked 'lead' task and `edit()` sends 'Changed title'. Send the stored title (or use an unlinked task).
3. `SupportQueueAndProjectLinkTest::test_the_dashboard_save_refuses_to_reassign_a_ticket_task_but_lets_the_same_assignee_through` (line 588): second call sends title/description/priority/date typed by hand; send the task's stored values back to prove "unchanged form saves".
Cause is inferred from the fixtures (I did not print the 422 body); the first assertion that fails in each is the 200 on a linked task whose fields differ.

## Not proven (plain)
- The new refusal and the 404s have NO test of their own (owner's order). The existing tests above show the refusal fires; "a form sent back unchanged still saves" is covered only by `sourceOwnedRefusal`'s own tests in `LinkedTaskServiceTest` and by it being the same call `LegacyTaskController` makes [read], not by a Workspace test. No mutation proof for any of the five items.
- SQL ran on sqlite only; the `t.syear` / alias SQL is the same shape the project card already uses on MariaDB [inferred].

## Decisions and findings the lead should know
1. Putting the viewer rule INSIDE `findTenantTask` (not only on comment and visibility) also covers approve, archive, follow-up and edit of a hidden linked task, as 404 before the 403 of `canEditTask`. A person who is only `created_by` (not assignee, giver, manager, on a project, or privileged) can no longer edit a linked task; the mirror sets giver = creator, so I judge this empty in practice [inferred].
2. Workstream task list gets no C10.4 visibility filter: C10.4 shows a project task to everyone, and every row there is on a project. A PRIVATE linked task on a project is the one exception and is still listed there [read: visibleToSql]; not in the brief, not changed.
3. Possible false refusal in the foundation (not my file): `sourceOwnedRefusal` compares trimmed text but not line endings. A ticket description stored with CRLF, shown in a browser textarea (which normalises to LF), would be refused when the form is sent back untouched. Suggest `str_replace("\r\n", "\n", ...)` in its `$text` closure [inferred; unverified in a browser].
4. Not done, belongs to others: `TaskBulkActionController` bulk delete and `LegacyTaskController::destroy` still lack the ongoing refusal; the report engine's viewer rule (B2B finding 1) is unchanged.
