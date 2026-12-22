# Track AP-BE report (9 Dec 2026): Approvals tab back end

Claims are tagged verified (I ran it) / read (in source) / inferred / unverified. Nothing committed, no server started, no DB write, no sub-agent.

## ONE THING FOR THE LEAD (a file I do not own)
`tests/Feature/SupportQueueAndProjectLinkTest.php` builds its own `task` table (line ~98) with no `approved_by` column. Rows now select `t.approved_by` (contract: the signed line), so 3 of its 28 tests fail with "no such column: t.approved_by" (verified): `test_a_department_only_task_reads_as_unassigned...`, `test_a_real_person_still_reads_as_the_assignee...`, `test_the_dashboard_save_refuses_to_reassign_a_ticket_task...`.
Fix, one line, after the `updated_by` line (~115): `$t->unsignedBigInteger('approved_by')->nullable();`. Verified: a scratch copy with that line passes 28/28 (the real file is untouched). The real `task` table has the column on dev and live, bigint unsigned (verified, read-only runner). I did not edit the file (not mine).

## Files changed
- `app/Http/Controllers/Api/TaskManagement/WorkspaceController.php`: A1 to A5 (below).
- `routes/api.php`: one line, `POST /workspace/bulk/approve` -> `WorkspaceController@bulkApprove`, `task.permission:task.approve`, next to bulk/reassign.
- `tests/Feature/WorkspaceApprovalsTest.php` (new, 23 tests, trait `TaskReadersWorld`, real routes and tokens).

## What was built
- A1: validator takes `department_id` (integer) and `with` (in:approvals). `applyPeopleFilters()` holds search, `assignee_id` (unchanged SQL) and `COALESCE(department.id, dept_only.id) = ?`; used by `index()` and the approvals counts.
- A2: `summary.approvals` only when `with=approvals`: `baseQuery + applyScope (request scope, default all) + applyVisibility + applyPeopleFilters`, three `SUM(CASE WHEN quickFilter)` columns. `summary()` untouched.
- A3: `data.viewer.can_approve` on every list; rows carry `approved_by`, `approved_by_name` (left join `tbluser as approver`, same tenant); `approval.can_decide` only while a step is open (also on `show()`); `approved_on` raw.
- A4: `approve()` is a thin wrapper over private `decideTask($context,$id,$decision,$remarks): array{0:int,1:array}`. 404/422/403/409 codes and words unchanged. Every 200 has `data.outcome` (`approved|sent_back|step_recorded|already_approved`) and `data.task`. An approve of an already-approved task with no open step writes nothing (no row, no event, no evidence); reject is unchanged; an open step is still decided.
- A5: `bulkApprove`: `task_ids` required, 1 to 50, integers; de-duplicated; each id through `decideTask`; an exception on one id becomes a failed row. Answer `{results:[{task_id,ok,outcome,reason,task?}], summary:{succeeded,failed}}`, message "Bulk approve complete.". A posted `decision`/`remarks` is ignored (approve only).

## Tests and results (one run, the six files you named)
`php -d max_execution_time=0 vendor/bin/phpunit WorkspaceApprovalsTest TaskDashboardQuickFiltersTest WorkspaceOngoingAndVisibilityTest TaskEvidenceHooksTest SupportQueueAndProjectLinkTest TaskManagementTimesOnTheWireTest --no-progress --colors=never`
- Result: 92 tests, 89 pass, 3 fail (the fixture gap above, nothing else). verified.
- New file alone: red first (20 of 23 failed before the code), then OK (23 tests, 235 assertions). verified.
- Pinned: department filter (assignee's department, department-only task under its department and under no employee, no-department assignee matches none, another organisation lists nothing, combined with employee, 422 on junk); `with=approvals` numbers equal each sub-tab's `pagination.total` for 9 filter combinations (employee, department, search, together) plus hard numbers 7/2/2, viewer-visibility (Bob 6), sub-tab/page do not change them, absent without `with`; `can_approve` for 5 people; signed line incl. other-organisation approver (id, no name); `can_decide` true/false/absent; approve and send back answer with the row; every refusal keeps code and words; non-final step leaves the row byte-identical; last step approves; 403 and 409 on a chain; already-approved leaves approver, time, updated_at and event count unchanged (second admin, later clock); reject of an approved task still works; open step beats the no-op; bulk: employee 403, mixed results (ok, already, not completed, other organisation, missing, chain 403, duplicate id, string id) with table read back, step recorded, approve-only, 0/51/non-integer ids 422, exactly 50 ok.
- No mutation proofs (your instruction).
- SQL shape of the counts and the signed-line join also executed read-only on dev (strict MySQL) and live (MariaDB 10.1): both ran without error (verified). `php -l` clean on both PHP files. `findToken(` still appears once in the controller (GroupX guard), grep verified; GroupX tests themselves not run (inferred ok).

## Decisions you should know
1. `data.task` is `null` (never an error) if the re-read after a saved decision fails: the write is already done and a 500 would invite a second decision. In `TaskEvidenceHooksTest`'s minimal world it is null (verified by the green run). The screen should reload the list when `task` is null.
2. `already_approved` answers 200, `status:1`, message "This task was already approved.", `data.task` = the untouched row.
3. `assignee_id` SQL kept as `t.task_allocated_to = ?`. A department-only row only exists when no tenant user has that number, so it cannot match a tenant employee (inferred from the join; tested with 4 users).
4. `viewer.can_approve` uses the cached role key (`actorRoleKey()`), one role lookup per request, shared with `can_decide`.
5. Counts follow the request's `scope` (default all) so the "equals pagination.total of the same request" rule holds for any scope; kind, status, priority, project and date window are not applied to the counts (contract lists people filters only).
6. Extra cost per list: one left join on the `tbluser` primary key; per request one role lookup. Nothing else when `with` is absent.

## Not verified
Real browser/HTTP against a running server (forbidden). The GroupXTaskManagement/GroupXSourceGuard tests were not run (not on your list). Behaviour with a real `ApprovalEngine` chain (mocked here as in the neighbouring tests).
