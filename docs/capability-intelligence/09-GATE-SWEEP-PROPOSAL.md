# Gate sweep (QF20–QF25, QF28) — proposal for the owner's decision

> Written for: the product owner. Plain English first; the exact rows are at the end.
> Status: **ANSWERED 5 Dec 2026 (see section 8); QF20 code is built; no rights row has been changed yet.** Everything below was measured with SELECT only (dev and live), 5 Dec 2026. Evidence: `_evidence/2026-12-05/qf20_matrix.php`, `qf20_group.py`, `qf20_routes_by_screen.json`.

## 1. What is open today

51 competency **write** endpoints have no role check at the route (frozen list `tests/Fixtures/competency-route-gates.json`, key `open_writes_to_gate`). Any signed-in person, an Employee included, can call them directly (the screens only *hide* the buttons). Grouped by the screen that owns them:

| Screen (menu id) | Routes | add / edit / delete | What they do |
|---|---|---|---|
| Competency Framework (154) | 17 | 6 / 7 / 4 | create, edit, delete, clone frameworks; framework items and weights; role requirements cell; mapping reviews (incl. bulk approve); proficiency scale; weighting |
| Capability Library (223) | 16 | 4 / 6 / 6 | skills, knowledge/ability/attitude/behaviour items, job roles, role tasks, taxonomy |
| Competency Library (34) | 8 | 4 / 2 / 2 | competencies (new and legacy screens): create, edit, archive, import, clone, delete |
| Development & Career Paths (157) | 3 | 1 / 1 / 1 | career paths |
| Certifications (158) | 3 | 1 / 1 / 1 | certification requirements |
| Assessment cycles (screen to confirm) | 3 | 1 / 2 / 0 | cycles and their configuration |
| Self-service (own attempt) | 1 | 1 / 0 / 0 | `ai-assessment/attempts/{id}/mark` — the caller marks their own attempt; to be confirmed and moved to "intended open" |

(The 121 *read* endpoints with no gate are QF22–QF24 and need "own record or HR" rules rather than a role gate; they come after this decision.)

## 2. The rule you chose (DEC22) and what it means in practice

"**Matrix decides, admin always in.**" A write is allowed when the caller is an **administrator** (always, so nobody can lock the admin out) **or** their profile holds the right (add / edit / delete) on the screen that owns the endpoint, as set on **Role & Permissions**. The refusal says "your role does not have edit rights on *<screen>*" — it names a row an administrator can change, never "admins only".

## 3. What the matrix says today — and the catch

Measured with the very function the gates will use (`MenuRight::can`), tenant 6 (dev = live) and tenant 7 (dev = live):

| Profile | Competency screens (154, 223, 34, 157, 158) |
|---|---|
| Admin, tenant 6 | full (view, add, edit, delete) |
| Admin, **tenant 7** | **view only** — it works only because "admin always in" is a role rule, which is exactly why you chose it |
| **HR Manager** (tenants 6 and 7) | **view only** on all six screens |
| HR Executive | **no rows at all** on these screens |
| Employee | view only on most (a read-only look), nothing on Certifications |
| Reporting Manager, Department Head, Executive, Auditor, Recruiter | nothing (they only have the self-service screens) |

**The catch:** HR can edit these libraries today only because the endpoints are wide open. The moment they are closed by the matrix, **HR can edit only if the matrix says so — and it says view-only.** Closing the gates without granting HR the rights would lock HR out of work they do now.

## 4. What I propose

1. **Give the HR Manager the rights, on Role & Permissions' own table** — 12 existing view-only rows become view + add + edit + delete (6 screens × the HR Manager profile of tenants 6 and 7). Dev first; live only on your "go". Nothing else changes: HR Executive (no rows today) and all other roles stay as they are until the sidebar-per-role step (QF28, DEC14) decides their screens.
2. **Ship the locks switched OFF by default, and turn them on per organisation.** A new setting lists the organisations where the locks are enforced (empty = none). Deploying the code changes nothing for anyone; you (or I, on your word) switch tenant 6 on first, test as admin / HR / employee, then tenant 7, then others as their HR rows are checked. Without this, deploying would lock every organisation's HR out at once — only 2 of about 20 organisations have been looked at.
3. **Close the 51 writes in small steps** (QF20 Framework, QF25 Libraries, QF21 Career paths, QF23 Certification requirements, then cycles), each with its own tests (Employee refused, HR with rights allowed, HR without rights refused, Admin always allowed, another organisation refused) and the frozen list updated on purpose.
4. The reads (QF22–QF24) follow with "own record, or the people who may see it" rules.

You can also grant HR these rights yourself on **Role & Permissions** instead of my doing it — the result is the same rows.

## 5. The exact rows (dev = live: 12 rows, all already exist, all `can_view = 1`, `can_add/edit/delete = 0`)

Change `can_add`, `can_edit`, `can_delete` from 0 to 1 on `tblgroupwise_rights_g2g` where **profile_id and menu_id** match (never on the tenant stamp: it is text, NULL on some rows, a list on others).

| Profile (role) | Tenant | Menus (id) |
|---|---|---|
| 18 (HR Manager) | 6 | 34 Competency Library · 154 Competency Framework · 155 Assessments · 157 Development & Career Paths · 158 Certifications · 223 Capability Library |
| 21 (HR Manager) | 7 | the same six |

Done by a dry-run-by-default command that prints exactly these rows first (before/after), then applies on dev only; live later on your word; reversible by setting the three columns back to 0.

## 6. What I need from you

- **Q1** — is that the right power for the HR Manager (add, edit and delete on these six screens)? Options: full as above · everything except delete · view only (administrators alone edit).
- **Q2** — locks **off by default, switched on per organisation** (recommended), or on everywhere at deploy.
- Nothing is touched until you answer; the code for the new lock can be written and tested without any data change.

## 7. Not decided here (listed so nothing is lost)

HR Executive's screens and rights (QF28 / DEC14) · Reporting Manager and Department Head team screens (DA4 / DEC9, DEC13) · the other ~18 organisations' HR rows (their own SELECT first) · whether an employee may read HR's private note about them (GAP25).

## 8. Your answers, and what they mean (5 Dec 2026, afternoon)

- **HR Manager: "Add, edit and delete (Recommended)"** — the 12 rows in section 5 are approved for dev; live only on your "go".
- **Locks: "On everywhere at deploy"** — not my recommendation, so here is exactly what it means, measured on dev and live (`_evidence/2026-12-05/qf20_lockout.php`):
  - Every organisation's **Admin passes** (by role).
  - **18 HR Manager profiles (one per organisation) would lose editing** until granted: 14 real people on live (12 in tenant 3, 1 in tenant 1, 1 in tenant 7); the other 15 organisations' HR profiles have nobody in them.
  - **10 Employee profiles (192 people)** are stopped from calling these endpoints directly — which is the point; they never had a button.
  - So the **HR rows must be in place in every organisation BEFORE the backend is deployed**. Granting them for 12 rows (tenants 6 and 7) is approved; the rest (about 18 profiles × the screens each can see: tenants 1-10 six screens each, 13-14 one, 15-20 three) I will list for you as a dry run before touching them.
- **What I added that you did not forbid:** an emergency off-switch (`COMPETENCY_MATRIX_GATES_OFF`, or an exempt-organisation list) in `config/competency.php`, not set by default. It exists so a wrong deploy can be undone in a minute without a code change; it does not change your decision.
- **Built so far:** the lock (`capgate`) and the 17 Competency Framework writes (QF20). Next: Libraries (QF25, 24 routes), career paths (QF21), certification requirements (QF23), assessment cycles, then the reads (QF22-QF24).

## 9. Where it stands (5 Dec 2026, evening)

- **All 51 open writes are resolved**: 50 carry the matrix lock, 1 (`mark my own attempt`) is open on purpose because the controller refuses another person's attempt. Frozen list: to-gate 0, intentionally open 6.
- **The rights command exists and is tested** (`php artisan capability:grant-hr-rights`). **The 12 rows you approved are applied on DEV** (tenants 6 and 7); the undo line is in the ledger of `07-TEST-LOG.md`.
- **Live is untouched.** The dry run for every organisation (read-only) says: live **18 HR Manager profiles, 80 rows** would change (28 screens HR cannot view are left alone); dev 20 profiles, 80 rows. Of the 18 live profiles only three have people in them (tenant 3: 12, tenant 1: 1, tenant 7: 1). Because you chose "on everywhere at deploy", **those 80 rows must be on live before the backend with the locks is deployed** — I will not run it without your go; the exact list is `php artisan capability:grant-hr-rights --all --connection=live`.
- **The reads are done too (QF22, QF23, QF24):** development plans, learning assignments and the career explorer are per person; the certification register, the Dashboard numbers, the approvals queue and the assessment-campaign data need the new role tier (administrator, HR, executive, auditor, reporting manager, department head); the assessments list shows a person only their own. **Open on purpose:** reference data (library lists, studio configuration, the Dashboard's department / role / centre name lists - Development & Career Paths loads them for employees) and the people picker (GAP27). **Not done yet:** hiding the sidebar entries and buttons for roles that cannot use them (QF28).
