# Employee Talent screens: the contract (21 Dec 2026)

Owner decision: an Employee must have proper Talent screens of their own, not the HR centers. Same menu rows (46 Talent Dashboard, 48 Onboarding, 171 Offboarding, 52 Mobility & Succession; 49/50 Performance/Compensation stay hidden until the menu step); no new menu rows, no migrations.
Employee mode = signed-in `role === 'employee'` (g2gv0 `lib/talent/employee-mode.ts`, `isTalentEmployeeMode(role)`). It is a presentation choice; the server decides what each person may read/write.

## Backend: `GET|POST /api/me/talent/*` (hp_erp, `App\Http\Controllers\Api\Me\MyTalentController`)

Routes are already registered in `routes/api.php` (middleware `api.token`, no role gate). Identity comes from the token (`ResolvesApiIdentity` / `ResolvesG2gActor`): tenant + user id. NOTHING in the request may name another employee. Every query is scoped by `sub_institute_id` AND the caller's own user id. All responses `{status: true, data: ...}`; errors `{status: false, message}` with 404 (not yours / not found), 422 (rule), 401.

| Method + path | Returns / does |
|---|---|
| `GET /summary` | `{ onboarding: {has_journey, status, stage, progress_percent, tasks_open, tasks_total, joining_date} \| null, exit: {has_case, status, last_working_day} \| null, internal_jobs_open: int }` |
| `GET /onboarding` | `null` when the caller has no journey, else `{ journey: {id, status, stage, joining_date, probation_start, probation_end, confirmation_status, progress_percent, position, department, location, manager:{id,name}\|null, buddy:{id,name}\|null}, stages: [{id, key, label, status:'pending'\|'in-progress'\|'completed', due_date, completed_on}], tasks: [{id, title, workstream, due_date, status, is_overdue, mine, can_complete}], documents: [{id, name, type, status, required, submitted_on}] }`. Newest non-deleted journey of the caller. Names, never raw ids, for people. |
| `POST /onboarding/tasks/{id}/complete` | completes ONE task, only when the task belongs to the caller's own journey AND its owner is the caller (`mine`). Idempotent (already complete = 200, no second write). Other people's tasks / HR tasks / other tenant = 404. Recomputes the journey progress the same way `OnboardingTaskController::complete` does (reuse its service/method, do not copy rules). |
| `GET /exit` | `null` when the caller has no active or recent case, else `{ id, status, exit_type, notice_date, last_working_day, exit_reason, can_withdraw, exit_interview_done, clearances: [{department, status}] }`. `can_withdraw` is true only for the caller's own `resignation` in status `initiated`. |
| `POST /exit/resign` | body `{last_working_day (date, today or later, required), exit_reason (string<=191, required), notes (string<=2000, optional)}`. Creates the caller's OWN case: `exit_type='resignation'`, `status='initiated'`, `notice_date=today`, employee/department/manager taken from the caller's own employee record (mirror the column conventions of `OffboardingController::store`; verify `SHOW COLUMNS` of `talent_offboarding_cases` on the local clone AND read-only on dev + live: a migration is not a schema). 422 when the caller already has an active case (`OffboardingCase::ACTIVE_STATUSES`). Returns the same shape as `GET /exit`. Writes `created_by`/`updated_by` = the caller. |
| `POST /exit/withdraw` | the caller's OWN resignation, only while `status='initiated'`: sets `status='cancelled'` (soft, never a hard delete). 422 otherwise. Returns `GET /exit` shape (or null). |

Rules: no e-mail, SMS or notification is sent by any of these. An Employee profile with no linked employee row gets 404/empty, never a 500.

## Frontend (g2gv0)

Each HR center keeps its code; the screen entry becomes a thin gate: `isTalentEmployeeMode(role) ? <MyXxx/> : <XxxManagementCenter/>` (rename the old export to `XxxManagementCenter` and add the new `XxxCenter` that picks; hooks must never be called conditionally; the gate component calls only `useAuth()`).

| Screen (menu) | Employee mode shows | Data from |
|---|---|---|
| Talent Dashboard (46) -> "My Talent" | one compact page: my onboarding (progress, next task), my exit status, internal jobs open, my performance (reviews/goals count) as plain rows with a link each, only to screens the person can actually open | `/me/talent/summary`, existing own-scoped performance overview |
| Onboarding (48) -> "My onboarding" | stages, my tasks (complete the ones that are mine), documents, my manager/buddy by NAME, joining + probation dates; honest empty state when no journey ("HR has not started your onboarding") | `/me/talent/onboarding` (+ complete task) |
| Offboarding (171) -> "My exit" | no case: a short resign form (date picker, reason selector from the existing reasons list, notes) with a confirm step; case: status, last day, clearances, exit-interview state, "Withdraw my resignation" when `can_withdraw` | `/me/talent/exit` + resign/withdraw |
| Mobility & Succession (52) -> "Internal jobs" | open internal jobs (search, department filter), apply (one click + optional note, no applicant re-typing), "My applications" with status, "My career moves" (own transfer/promotion rows read-only). No Transfers/Promotions/Succession/Pools/Create-new/Approvals for an Employee. | existing own-scoped `/mobility/*` endpoints (jobs, applications, transfers, promotions) |
| Performance (49) / Compensation (50) -> "My performance" / "My compensation" | my reviews (status, rating, due), my goals, my appraisal; compensation shows ONLY the caller's own figures; no HR tabs, no calibration, no force-close, no nine-box. Menu rows stay hidden until the next build step, but the employee mode must already work when opened. | existing own-scoped `/performance/*` endpoints (overview, reviews, goals, compensation, appraisals, bonus: probed 200 for Employee on 21 Dec) |

Design (Unslop + owner rules): compact, plain English, human-centred; NO uppercase-tracked labels, NO icon-in-tile KPI cards, NO decorative gradients/sparkles; the product `DatePicker` (never `<input type=date>`); selectors for anything with a known list (reasons, departments), free text only for notes; every list has a real empty state and an error state with a Retry; loading skeletons; keyboard reachable, visible focus, labels on every input, 24px minimum targets; sentences start with a capital; no raw ids on screen.
