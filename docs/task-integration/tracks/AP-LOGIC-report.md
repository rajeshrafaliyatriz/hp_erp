# Track AP-LOGIC report (9 Dec 2026): pure approval rules, types, service calls

Claims are tagged: verified (I ran it), read (in source), inferred, unverified.

## Files (g2gv0, branch milan1; nothing committed)
- NEW `lib/task/approvals.ts`: every export of the contract's "Pure module", signatures as written. No React, no fetch; only `import type`.
- NEW `lib/task/approvals.test.ts`: 95 tests in 18 suites, node:test.
- EDIT `types/task-management.ts` (+16 lines, additive): `ApprovalOutcome`, `ApprovalCounts`, `ApprovalView`, `ApprovalFilters`; `WorkspaceTask.approved_by?`, `approved_by_name?`, `approval.can_decide?`; `WorkspaceSummary.approvals?`; `WorkspaceResponse.data.viewer?`.
- EDIT `services/task/index.ts` (+18 lines): `getWorkspace` takes `departmentId` (sent as `department_id`) and `with`; `decideWorkspaceTask` returns `{status, message, data?: {outcome, task}}`; new `bulkApproveTasks(context, taskIds)` POST `/task-management/workspace/bulk/approve`; one new type import.

## Results
- Red first: the test file failed with "Cannot find module './approvals'" before the module existed (verified). Green after: `TZ=Asia/Kolkata node --import tsx --test lib/task/approvals.test.ts` 95 pass, 0 fail (verified).
- `TZ=Asia/Kolkata node --import tsx --test lib/task/*.test.ts`: 260 pass, 0 fail, 66 suites (verified).
- eslint on the 4 files: no output, clean (verified).
- `tsc --noEmit`: exactly 13 errors, all in the known set (lib/signals x11, lib/intelligence-center x2); none in my files or any file I touched (verified). I ran tsc twice (the second only to count per file), not once.
- No mutation proofs, as the owner asked (so "each test can fail" is unverified beyond the first red run).

## Rules pinned (the contract's list, all covered)
URL round trip (with and without "?"); defaults omitted; `tab`/`layout`/`syear` preserved; junk and negative/fractional/huge pages read as 1; `adjustCounts` for approve, send back, non-final step (same object, zero), the re-completion quirk (rejected then completed: out of pending AND sent back), already approved (zero), never below zero; `clampPage`; `nextFocusId`; `isSelectable`; `pruneSelection`; `bulkOutcome`; `employeeOptions`/`departmentOptions` with a selected id missing from every list; the sentence for 0, 1 and many, with and without filters.

## Decisions the lead and the UI track should know
1. `membership` (read: WorkspaceController::quickFilter lines 1184-1197, APPROVED_VALUES line 38): status compared case-insensitively to COMPLETED; approved = approve_status in approved/1/yes (any case, trimmed); sentBack = "rejected". The optional `approved` boolean is read only when approve_status is empty (the server derives it from approve_status anyway, line 1291). Not mirrored: needs_review also has `AND {$work}` (not an ongoing responsibility); the contract's signature has no `source`, so an ongoing row that somehow reads COMPLETED would count as pending here (inferred: cannot happen, the server refuses COMPLETED for ongoing).
2. `adjustCounts` returns the SAME object when nothing moved (cheap no-redraw check); otherwise a new one, clamped at 0.
3. `settleKind`: still pending -> `step`; else approved -> `approved`; else rejected -> `sent_back`; else "left pending without a decision" -> `sent_back`; else `step`. `already_approved` therefore reads `approved`.
4. `patchRow`: new fields win, fields absent from the answer stay, old `source` kept when the old row had the key (even over a new null). Because absent keys stay, the answer MUST carry `approval` (null when none) so a finished chain clears: the list shape does send it every time (read: WorkspaceController line 1309).
5. `nextFocusId`: next not-settled row down, else the NEAREST not-settled row above (the contract said "the previous one"; a settled row has no Approve button to focus), else null.
6. `pruneSelection` also drops rows that are no longer pending or whose `approval.can_decide === false` (not only missing/settled ids); busy rows keep their tick.
7. `bulkOutcome`: an `ok:true` with an outcome word it does not know goes to `failed` with "Unexpected answer from the server. Refresh the list to check this task." (never counted as approved). `ok:false` is failed whatever the outcome word; no reason becomes "This task could not be approved."
8. `approvalsSummaryLine`: filters are appended after the FIRST sentence: "12 tasks are waiting for approval for Finance, Ritu Shah. 3 were sent back." Pending 0 with sent-back > 0 reads "Nothing is waiting for approval. 3 were sent back." (the contract only gave the 0/0 case). No thousands separator.
9. `describeApprovalFilters` returns bare labels in the order department, employee, then `matching "text"` (so `.join(', ')` gives the plan's "Finance, Ritu Shah"); a blank label falls back to `Department #id` / `Employee #id`.
10. `readApprovalFilters`: ids must be plain digits without a leading zero (max 10); page 1-6 digits; `a_q` capped at 200 characters and a spaces-only search reads as empty. `writeApprovalFilters` replaces only its five keys; `stripApprovalKeys` removes every key starting `a_` (grep found no other `a_` key in components/domain/task or app, read).
11. `toWorkspaceParams` omits unset keys (no `undefined` values), trims the search, never sends a page below 1.

## Not done / not verified
- Nothing outside my four files was touched; components/* untouched (unverified that the UI track compiles against these signatures; they are the contract's).
- The service calls were not run against any server (rules: no servers); their shapes are the contract's (inferred correct until the back end track lands).
- The concurrent tracks' files in the same trees are not covered by my test or tsc results beyond what tsc reported (no new errors).
