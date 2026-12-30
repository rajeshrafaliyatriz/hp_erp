# S2 / E and D: the back-end contract the front end builds against (30 Dec 2026)

Back end: `hp_erp`, branch `Milan-2`. Front end: `g2gv0`, branch `milan1`. Every endpoint is under the same bearer-token API the Offboarding screen already uses (`apiClient` + `withLaravelParams(context)`); reads need the HR read tier (`subject:hr_elevated`: administrator, HR, executive, auditor), writes the narrower tier (`subject:record_owners`: administrator, HR manager, HR executive). Another organisation's case is a plain 404. Dates are `YYYY-MM-DD` on the wire; the front end writes them the way a person reads them ("31 Dec 2026"). Every refusal is `{status:0, message:"<a sentence a person can act on>"}` with HTTP 422 (a rule), 403 (no permission), 404 (not found).

## 1. The access card (the "two doors") on an exit case

`GET /api/offboarding/cases/{id}/access`
```json
{ "status": 1, "data": {
  "case_id": 3, "available": true,
  "person": {"id": 98, "name": "Asha Patel"},
  "exit_status": "Notice Period", "withdrawn": false,
  "last_working_day": "2026-08-30",
  "grace_days": 30,
  "work_access": {"state": "closed", "enforced": true, "closes_after": "2026-08-30", "closed_at": "2026-08-31 07:00:12", "closed_by": "the daily job"},
  "login":       {"state": "on",     "enforced": false, "switches_off_after": "2026-09-29", "closed_at": null, "closed_by": null},
  "restored_at": null,
  "can": {"close_work": false, "switch_off_login": true, "restore": false},
  "why_not": {"close_work": "Work access is already closed.", "restore": "The exit has not been withdrawn."}
}}
```
`state` of `work_access`: `open` (the last working day has not passed), `due` (it has passed, the gate already refuses work routes, the daily job has not written it yet), `closed` (written). `login.state`: `on`, `due`, `off`. `enforced` = the gate is already refusing it by date. `available` false = this server has not got the new columns yet (show "Not set up on this server yet", no buttons). `closed_by` is a person's name, or "the daily job".

`POST /api/offboarding/cases/{id}/access/close-work`   body `{}` -> same `data` plus `message`: "Work access closed for Asha Patel. They can still open their payslips and documents until 29 Sep 2026."
`POST /api/offboarding/cases/{id}/access/switch-off-login`   body `{}` -> `message`: "The login of Asha Patel is switched off."
`POST /api/offboarding/cases/{id}/access/restore`   body `{}` (only for a withdrawn exit) -> `message`: "Access restored for Asha Patel."
Refusals (422): "You cannot close your own access.", "Asha Patel is the last administrator of this organisation. Make somebody else an administrator first.", "The last working day (30 Aug 2026) has not passed yet.", "This exit has not been withdrawn, so access cannot be restored.", "Asha Patel's login is a group account and is not closed here."

## 2. The handover list on an exit case

`GET /api/offboarding/cases/{id}/handover`
```json
{ "status": 1, "data": { "person": {"id": 98, "name": "Asha Patel"}, "rows": [
  {"key": "tasks", "title": "Open tasks", "count": 12, "can_reassign": true,
   "items": [{"id": 5512, "title": "Prepare Q3 hiring plan", "due": "2026-09-05"}],
   "ids": [5512, 5513],
   "reassign": {"method": "POST", "path": "/api/task-management/workspace/bulk/reassign", "ids_field": "task_ids", "to_field": "assignee_id"}},
  {"key": "reports", "title": "People who report to them", "count": 3, "can_reassign": true,
   "items": [{"id": 71, "title": "Ravi Shah"}],
   "ids": [71, 72, 73],
   "reassign": {"method": "POST", "path": "/api/reporting-line/bulk", "body_hint": "assignments[{user_id, manager_id}]"}},
  {"key": "interviews", "title": "Interviews they sit on", "count": 2, "can_reassign": false,
   "items": [{"id": 40, "title": "Round 2 interview", "when": "2026-09-10"}],
   "note": "Change the interviewer on each interview, in Interviews."},
  {"key": "approvals", "title": "Approvals waiting on them", "count": 1, "can_reassign": false,
   "items": [{"id": 9, "title": "Leave request"}],
   "note": "Nobody can decide these as this person once work access closes. An administrator can still decide them."}
]}}
```
`count` is the real total, `items` at most 10 (for the list on screen), `ids` at most 500 (every id the "Hand over" button needs: for tasks the body is `{task_ids: ids, assignee_id}`, for reports `{assignments: ids.map(user_id => ({user_id, manager_id: newManager}))}`). A row with `can_reassign` false has a `note` and no button. The person to hand over to is chosen with the existing people picker (current employees only: the same pick-lists now exclude people who left). The task endpoint answers `{results: [{task_id, ok, reason}], summary: {succeeded, failed}}`: show the failures by their `reason` (HR may be refused on some tasks).

## 3. Directory: the "Former employee" rule

The Directory list takes `former=hide|show|only` (default `hide`). Every row carries `is_former` (boolean) and `last_working_day`. A person who left is hidden by default, shown with a "Former employee" label when `show`/`only`. Assignee, approver and manager pick-lists never offer a former employee.

## 4. Master Setup: "Leaving the company" (organisation-wide, in the Talent group beside Probation and notice)
Area key `people.leaving_rules`, module `talent`, ONE saved version holds ALL THREE settings (the form must send all three; a missing box is a mistake the server names next to the box). The screen reads the area's own description (`settings`, `sentences`, `examples`) like the other areas.
- `access_grace_days`: whole number 0-365, default 30. Label "Days a person can still open their payslips and documents after their last working day". Help: "On their last working day they work as usual. The day after, they can open only their own payslips and documents. When these days are over their login is switched off, and payroll and the attendance grid stop listing them (they list only people whose login is on), so keep the days long enough to run the payroll of the last month. Use 0 to switch the login off the day after the last working day."
- `day_of_pay_basis`: choice, default `calendar_days`. Label "One day of pay is a month's pay divided by". Options (value: label): `calendar_days`: "Every calendar day of the month (what payroll does today)"; `fixed_30`: "A fixed 30 days"; `shift_working_days`: "The working days of the person's own shift". Help: "The first choice is what payroll does today. This values one day in the draft final dues and in leave cash-in. Payroll itself is not changed: it pays by the days of the month."
- `recover_unserved_notice`: choice, default `not_decided`. Label "A person who resigns and does not serve all their notice". Options: `not_decided`: "Not decided yet: the draft final dues asks HR"; `none`: "They are not charged for the days missing"; `basic`: "They are charged the days missing, at their basic pay per day". Help: "While this is not decided, the draft final dues says it needs HR's input and the total stays open. A person whose job is ended by the organisation is never charged."
The `examples` of the preview have keys `work`, `login` and `day_of_pay` (each `{key, at, sentence}`); `sentences` has `window`, `day_of_pay`, `notice`.

## 5. The final-dues card (draft) on an exit case

`GET /api/offboarding/cases/{id}/final-dues`: HR and administrators only (`subject:record_owners`; an auditor or executive gets 403: show "You do not have permission to see a person's final dues."). A withdrawn exit answers 422 with the message "This exit was withdrawn, so there are no final dues.". Another organisation's case is 404. It is READ-ONLY: there is no save, send or post.
```json
{ "status": 1, "data": {
  "draft": true, "label": "Draft, to be checked by HR", "currency": "INR",
  "person": {"id": 98, "name": "Asha Patel"}, "exit_type": "voluntary", "notice_date": "2026-07-31", "last_working_day": "2026-08-30",
  "day_of_pay": {"basis": "calendar_days", "label": "Every calendar day of the month", "month": "2026-08", "divisor": 31, "payroll_divisor": 31},
  "lines": [
    {"key": "notice", "title": "Notice not served", "status": "ok", "amount": 0, "amount_text": "0.00",
     "working": "30 days of notice are required and 30 days were served, so nothing is short.", "needs": []},
    {"key": "leave_cash_in", "title": "Leave cash-in", "status": "needs_input", "amount": null, "amount_text": null,
     "working": null, "needs": ["Leave policy is not turned on for your organisation.", "The joining date is not filled in."]}
  ],
  "info": [{"key": "attendance", "text": "No attendance is recorded for the notice period (21 days working). Shown for HR, not taken off."}],
  "not_included": ["Salary for the days worked in the last month", "Bonus", "Gratuity", "PF and ESI", "Tax", "Advances and loans"],
  "total": {"open": true, "amount": null, "amount_text": null, "so_far": 0, "so_far_text": "0.00", "reason": "1 line still needs HR input."}
}}
```
- `exit_type` is `voluntary` (a resignation) or the organisation's own word for an exit it ended (`involuntary`, `termination`, `retirement`, `end-of-contract`, `absconding`): show it in plain words; for anything but `voluntary` the notice line is always 0.
- `status` of a line: `ok` (has `amount` and `working`), `needs_input` (no amount, no working, one or more sentences in `needs`). A line's `amount` is SIGNED: positive = the organisation owes the person (leave cash-in), negative = the person owes (notice not served, "taken off"). `amount_text` is the same with two decimals and thousands separators ("-8,710.00").
- `total.open` true: show NO total (`amount` is null); show `reason` and, quietly, "Worked out so far: {so_far_text}". `total.open` false: show `amount_text` as the total.
- `day_of_pay` is null when the exit has no last working day. When `divisor` differs from `payroll_divisor`, say so in one quiet line: "Payroll divides by {payroll_divisor} days; this draft uses {divisor}."
- `info` is for HR to read, never added or taken off. `not_included` is ALWAYS shown under the lines.
- Currency: amounts are in `currency` (an ISO code, "INR" shown with the project's usual money formatter if one exists).
