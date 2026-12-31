# Ex-employees: the contract between the back end and the Employee Directory screen (S2, 31 Dec 2026)

Written for: the person building the screen, and for Milan to read. Back end (hp_erp, branch Milan-2): S2. Front end (g2gv0, branch milan1, the existing Employee Directory screen): the helper.

## What Milan decided (31 Dec 2026, his words in Romanised Gujarati, in short)

1. **Nothing closes by itself.** A person stays in the company until an administrator removes them. (So the daily job is taken out of the scheduler; the doors close only when HR presses a button.)
2. **When an administrator deactivates a person**, their login is switched off, their name leaves the Employee Directory, and they appear in an **Ex-employees** tab ("inactive, resigned = ex-employee"), with all their data kept as an ex-employee's record.
3. **Design it properly** on the web, with the design skills (`frontend-design`, `impeccable`, `web-design-guidelines`; not `unslop`).

## The rule, one sentence

An **ex-employee** is a person of the organisation (not deleted) who is **inactive** (`status` 0) **or** whose last working day has passed. Everybody else is **current**. The Directory shows current people by default and ex-employees on their own tab. Nobody is ever deleted.

## The list: `GET /api/employees-management`

| Parameter | Meaning now |
|---|---|
| (none) or `former=hide` | **Current** people only: active AND last working day not passed. *Exception: when `status` is sent explicitly the answer is what it always was (the leaving date only), so a caller that asks `status=1` or `status=0` gets what it asked for.* |
| `former=only` | **Ex-employees** only: inactive OR last working day passed. |
| `former=show` | Everybody (unchanged). |

New or changed members of each row (all absent on an older server: read them as "unknown", never as a default):

| Member | Type | Meaning |
|---|---|---|
| `is_former` | boolean | `true` for an ex-employee of EITHER kind (was: left only). |
| `last_working_day` | `"YYYY-MM-DD"` or null | The person's own leaving date. For an ex-employee who has none (deactivated by hand), the last working day of their exit case, once that day is today or past (a day still ahead is not "left on"); the person's own date always wins. Null when neither exists. |
| `former_reason` | `"left"` / `"inactive"` / absent | `left` = their last working day has passed; `inactive` = deactivated, no leaving date passed. Only on ex-employees. |
| `access` | `"login_off"` / `"payslips_only"` / absent | only on ex-employees. `login_off`: they cannot sign in. `payslips_only`: they can still open their own payslips and documents (the grace window). |
| `access_until` | `"YYYY-MM-DD"` or null | with `payslips_only`: the last day they can sign in. |
| `exit_type` | string or null | what the exit case says (`resignation`, `voluntary`, `involuntary`, `termination`, `retirement`, ... as stored; the screen words them: voluntary / resignation = "Resigned", involuntary / termination = "Ended by the company", anything else = the stored word in sentence case, null = no word). |
| `exit_case_id` | number or null | the person's open or closed exit case (not a withdrawn one), for a link. |

`meta.counts` is new: `{ "current": <n>, "former": <n> }`, the numbers of the two tabs for the whole organisation (not narrowed by search or filters), so a tab can show its number without a second request. Absent on an older server: draw the tabs without numbers.

The weekly-off members (`weekly_off`, `weekly_off_is_default`) stay on every row.

## Deactivate and restore: unchanged endpoint

`PATCH /api/employees-management/{id}/status` with `{ status: 0 }` (deactivate: switches the login off, ends every sign-in, refuses the last administrator and the person themselves) or `{ status: 1 }` (restore: login back on; a leaving date that had passed is cleared; the message says so). The service is `employeeDirectoryService.setStatus(context, id, 0|1)`. The back end's sentence in `message` is shown as it is.

## What the screen must do

1. **Two tabs on the Directory, standard tab behaviour**: "Employees" and "Ex-employees", each with its number (muted), arrow-key movement, `role="tablist"`, the chosen tab kept in the address (`?tab=ex`) so a refresh and a shared link land on the same tab. The old "Show" choice (Current / Include / Only) is **replaced** by the tabs, not kept beside them. (No twin screen: this is the existing Directory.)
2. **Employees tab** = what the Directory always was, for current people. The Status filter goes (everybody here is active). The four summary cards stay here. The subtitle under the heading says "N employees".
3. **Ex-employees tab**, list view columns: Employee (name, e-mail), Department, Job role, **Left on** (the date, or "Not recorded"), **Exit** (the word, or a dash), **Access** ("Login off" / "Payslips only until 30 Jan 2027"), and the row menu: **View record** and **Restore access**. No Weekly off column here. No summary cards here. The hierarchy view is not offered here (list and grid only). The grid card says the same three facts in a muted line each.
4. **Deactivate** replaces "Suspend Access" in the Employees row menu: a proper confirmation (not `window.confirm`), in plain words: "Deactivate {name}? Their login switches off now and they move to Ex-employees. Nothing is deleted, and you can restore their access later." Buttons "Deactivate" and "Keep". After it succeeds: the person leaves the list, both numbers update, and a notice says "{name} is deactivated and moved to Ex-employees." with a "View" link that switches to the tab. A refusal (last administrator, yourself) shows the server's sentence.
5. **Restore access** (from the Ex-employees tab): the same kind of confirmation ("Restore access for {name}? Their login switches back on and they return to Employees."), then the person moves back; the server's message is shown.
6. **The record of an ex-employee** (the drawer that opens when a row is chosen): a quiet banner at the top, "Ex-employee: left on 30 Aug 2026. Login off." (or "Deactivated. Login off." when there is no date), and an outlined "Restore access" button in it. Everything else in the drawer stays as it is (HR can still read and correct the record).
7. **Four states on both tabs**: loading (skeleton rows, not a spinner), empty (Employees: as now; Ex-employees: "No ex-employees yet" and one line that says when somebody appears here), error (the server's sentence and Retry), and no permission (as the screen already does).
8. **Phone (390 px)**: the tabs scroll or fit without wrapping badly, the list falls back to the existing responsive behaviour, nothing runs past the screen edge that did not before.

## Design brief (Operate mode: an existing working screen, so familiar beats clever)

Keep the incumbent look: the G2G blue, the existing Card, Button, Select, StatusBadge and DataTable vocabulary, one type family. The tab bar is the one standard control (underline style, the active tab in the primary blue, its number in a muted pill). No new colours, no gradient, no icon-in-a-circle cards, no animation beyond a 150 ms state change, no eyebrow labels, no all-caps labels, no modal where an inline notice will do (the deactivate confirmation is the one place a dialog is right: it stops a destructive action). Sentence case everywhere; plain words; no system words ("status code", "terminated_date", "token", "door").

## Files you will touch (and must not go beyond)

`components/domain/organization/employee-directory.tsx` (the screen), `components/domain/organization/employee-directory-parts/former-employee.tsx` (replace the Show select by the tabs, or add a sibling file `ex-employee-tabs.tsx` and delete what nothing uses any more), `lib/organization/former-employees.ts` (the model: tab values, request parameter, words), `services/organization/employee-directory.ts` and `types/employee.ts` (the new members), the drawer (`employee-directory-sheets.tsx` and what it opens), tests under `lib/organization/`. Nothing from another feature.
