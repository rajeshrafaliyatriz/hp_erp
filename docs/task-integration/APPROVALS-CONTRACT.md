# Approvals tab: the contract between the back end, the pure logic and the screen (9 Dec 2026)

Plan: `C:\Users\MILAN\.claude\plans\i-want-a-deeper-cuddly-metcalfe.md` (read its "Back end" and "Front end" sections first). This file fixes the shapes so three people can work at once. Anything not here is asked, not invented.

## Wire contract (back end, `WorkspaceController` + `routes/api.php`)

**List** `GET /api/task-management/workspace?syear=..&quick=needs_review|approved_review|sent_back&assignee_id=..&department_id=..&search=..&page=..&per_page=..&with=approvals`
- New validated params: `department_id` (nullable integer), `with` (nullable, in: approvals). `department_id` filters `COALESCE(department.id, dept_only.id) = ?` (an assignee with no department matches no department; a department-only task lists under its department, never under an employee). `assignee_id` and `search` are shared with the existing code through one private `applyPeopleFilters($query, Request)`.
- With `with=approvals` the response `data.summary.approvals = { needs_review:int, approved_review:int, sent_back:int }`, computed from `baseQuery` + `applyScope` + `applyVisibility` + the people filters (employee, department, search) but NOT the sub-tab, scope all. Each number equals the `pagination.total` of the same request with that `quick`. Without `with=approvals` nothing new is computed (`summary()` itself is untouched).
- `data.viewer = { can_approve: bool }` on every list response (`SubjectAuthority::userSatisfies(user, TASK_PRIVILEGED)`).
- New optional row fields: `approved_by: string|null`, `approved_by_name: string|null` (left join `tbluser as approver` on the same tenant); `approval.can_decide: bool` present only while a chain step is pending (`roleMayDecide` for the caller). `approved_on` stays raw.

**Approve / send back** `PATCH /api/task-management/workspace/{id}/approval` body `{decision:'approve'|'reject', remarks?}` (unchanged codes and messages: 404, 422 "Only completed tasks can be reviewed.", 403 "You are not the approver for this step.", 409 conflict). Every 200 now also has `data: { outcome: 'approved'|'sent_back'|'step_recorded'|'already_approved', task: <list row shape> }` (the row re-read after the write; for `step_recorded` the row is still pending with its new `approval`). An approve on a task that is already `approved` with no open chain writes NOTHING and answers `already_approved` (reject is unchanged). The body of `approve()` moves to `decideTask($context,$id,$decision,$remarks): array{0:int,1:array}` so bulk can reuse it.

**Bulk approve** `POST /api/task-management/workspace/bulk/approve` body `{task_ids: int[]}` (required, 1 to 50, no remarks, approve only), route middleware `task.permission:task.approve`. Response `{status:1, message, data:{ results:[{task_id:string, ok:bool, outcome:'approved'|'step_recorded'|'already_approved'|'failed', reason:string|null, task?:<row>}], summary:{succeeded:int, failed:int} }}`. One failing row never stops the others; 403/409/422/404 reasons are per row; ids are de-duplicated; another organisation's id is `ok:false`.

## Types the screen uses (`types/task-management.ts`, additive and optional)
```ts
export type ApprovalOutcome = 'approved' | 'sent_back' | 'step_recorded' | 'already_approved'
export interface ApprovalCounts { pending: number; approved: number; sentBack: number }   // = needs_review / approved_review / sent_back
export type ApprovalView = 'pending' | 'approved' | 'sent_back'
export interface ApprovalFilters { view: ApprovalView; employee: string; department: string; q: string; page: number }
// WorkspaceTask gains: approved_by?: string | null; approved_by_name?: string | null; approval?.can_decide?: boolean
// WorkspaceSummary gains: approvals?: { needs_review: number; approved_review: number; sent_back: number }
// WorkspaceResponse.data gains: viewer?: { can_approve: boolean }
```

## Pure module `lib/task/approvals.ts` (no React, no fetch; all exported; tests next to it)
```ts
export const DEFAULT_APPROVAL_FILTERS: ApprovalFilters           // { view:'pending', employee:'', department:'', q:'', page:1 }
export const APPROVAL_PAGE_SIZE = 25
export function readApprovalFilters(search: string): ApprovalFilters          // keys a_view a_emp a_dept a_q a_page; junk -> defaults; page < 1 -> 1
export function writeApprovalFilters(f: ApprovalFilters, currentSearch: string): string   // query string WITHOUT '?'; keeps unrelated keys (tab, layout); omits defaults
export function stripApprovalKeys(search: string): string                      // removes every a_* key, keeps the rest
export function countActiveFilters(f: ApprovalFilters): number                // employee, department, q
export function toWorkspaceParams(f: ApprovalFilters): { quick: 'needs_review'|'approved_review'|'sent_back'; assigneeId?: string; departmentId?: string; search?: string; page: number; perPage: number; with: 'approvals' }
export function membership(task: Pick<WorkspaceTask,'status'|'approve_status'> & {approved?: boolean}): { pending: boolean; approved: boolean; sentBack: boolean }   // mirrors quickFilter: pending = COMPLETED and not approved; approved = approve_status approved; sentBack = approve_status rejected (a rejected-then-recompleted task is pending AND sentBack)
export function adjustCounts(counts: ApprovalCounts, before: WorkspaceTask, after: WorkspaceTask): ApprovalCounts   // delta of membership per sub-tab; zero when nothing changed (non-final step)
export function patchRow(rows: WorkspaceTask[], task: WorkspaceTask): WorkspaceTask[]     // merge over the old row by id, keep its `source`; returns the same array when the id is absent
export function settleKind(before: WorkspaceTask, after: WorkspaceTask): 'approved' | 'sent_back' | 'step'
export function clampPage(page: number, lastPage: number): number              // 1 <= page <= max(1,lastPage)
export function nextFocusId(rows: WorkspaceTask[], settled: ReadonlySet<string>, id: string): string | null   // next row after `id` that is not settled, else the previous one, else null
export function isSelectable(row: WorkspaceTask, viewer: { can_approve?: boolean } | undefined, busy: ReadonlySet<string>, settled: ReadonlySet<string>): boolean   // viewer.can_approve !== false && row.approval?.can_decide !== false && pending && !busy && !settled
export function pruneSelection(selected: ReadonlySet<string>, rows: WorkspaceTask[], settled: ReadonlySet<string>): Set<string>
export function bulkOutcome(results: Array<{ task_id: string; ok: boolean; outcome: string; reason: string | null }>): { approved: string[]; steps: string[]; already: string[]; failed: Array<{ id: string; reason: string }> }
export function employeeOptions(primary: Array<{ id: string; name: string }>, fallback: Array<{ id: string; name: string }>, selectedId: string, rows: WorkspaceTask[]): Array<{ value: string; label: string }>   // "All employees" ('') first; dedupe by id; a selected id missing from both lists is kept, label from a row or `Employee #id`
export function departmentOptions(primary: Array<{ id: string; name: string }>, selectedId: string, rows: WorkspaceTask[]): Array<{ value: string; label: string }>   // "All departments" first, same rules
export function approvalsSummaryLine(counts: ApprovalCounts, filtersText: string): string   // "12 tasks are waiting for approval. 3 were sent back." singular/plural agree; with filtersText: "... for Finance, Ritu Shah."; "Nothing is waiting for approval." when pending is 0
export function describeApprovalFilters(f: ApprovalFilters, employeeLabel: string, departmentLabel: string): string[]
```
Rules the tests must pin: URL round trip; defaults omitted; `tab`/`layout` preserved; junk and negative pages; `adjustCounts` for approve, send back, non-final step (zero), re-completion quirk, already approved (zero); `clampPage`; `nextFocusId`; bulk selectability and pruning; `employeeOptions` with a missing selected id; the sentence for 0, 1 and many, with and without filters.

## Service additions (`services/task/index.ts`)
`getWorkspace` params gain `departmentId?: string` and `with?: 'approvals'` (sent as `department_id`, `with`); `decideWorkspaceTask` return type becomes `{status:1; message:string; data?: {outcome: ApprovalOutcome; task: WorkspaceTask}}`; new `bulkApproveTasks(context, taskIds: string[])` -> `POST /task-management/workspace/bulk/approve`.

## Words (one vocabulary on every surface)
Sub-tabs **Awaiting approval / Approved / Sent back**; buttons **Approve** and **Send back** (the API decision is still `reject`); column **Updated** (not "Submitted"); signed line "Approved by <name>, <d MMM>".
