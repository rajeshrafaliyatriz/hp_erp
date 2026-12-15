# A1 report: adoption wave 1 (15 Dec 2026)

All 20 routes done, none skipped (none dead, audited or modified by another session). New: `app/Domain/Audit/Catalogue/Adoption.php` (21 types), `tests/Unit/Audit/AuditAdoptionTest.php`.

| Route | Type | Controller lines | Txn | Mode |
|---|---|---|---|---|
| POST organization/modules | rights.module_access_changed | ModuleEnablement 167-244 | existing | closed |
| POST import-users | import.users_imported | UserImport 99-171 | added | open |
| user-signup POST/PUT/DELETE | user.created / updated / deleted (+ employee.role_changed, auth.password_changed) | UserSignup 76-130, 265-300, 346-350 | added / existing / existing | created, deleted, role closed |
| POST school-setup | organization.created | SchoolSetup 49-55, 203-210 | added | open |
| departments employees POST/DELETE | employee.department_assigned / unassigned | DepartmentManagement 1232-1396 | existing | open |
| POST shifts/assign | attendance.shift_assigned | Shift 223-262 | added | open |
| leave bulk-decision | leave.request_decided | LeaveRequest 847-856, 1065-1171 | existing | open |
| leave cancel, DELETE request | leave.request_cancelled / withdrawn | LeaveRequest 961-976, 1025-1036 | added | open |
| leave-types write routes | leave.type_created / updated / status_changed / deleted | LeaveType 160-318 | added | open |
| leave allocations/roles/workflow | leave.allocation_changed / roles_changed / workflow_changed | LeaveAllocation 191-290; LeaveWorkflow 96-240 | existing, existing, added | open |
| salary-payments POST/DELETE | payroll.salary_payment_recorded / reversed | EmployeeLedger 264-337 | added | open |

**Tests (verified).** `tests/Unit/Audit` 36 of 36. UserRoleEscalationTest 14, GroupY 308, MenuRightsEnforcementRules 7: all pass. A scratch probe outside the repo drove the real routes on SQLite with the real recorder: 12 of 12 (sentences, no secret or amount stored, fail-closed rollback, fail-open save, one event above 200).

**Decisions.**
- `leave.request_decided`, not `leave.decided`: that type makes NotificationDispatcher message the applicant and needs fields mine lacks.
- user-signup and school-setup events belong to the organisation of the account or the new organisation, not the caller's.
- Role change through user-signup writes existing fail-closed `employee.role_changed`; a password change writes `auth.password_changed`, no value.
- Updates and configuration saves have no idempotency key (no id is produced; a coarse key loses edits).
- Above 200 people, entitlements or requests: one event with the count.
- Amount is `changed_only`; comments, reasons and file rows are never recorded; shifts are recorded by name.
- Now atomic (behaviour change): school-setup, import, user-signup create, shifts, leave type saves.

**Found, not mine.** On PHP 8 a ragged import row throws in `array_combine` (500), so `skipped` stays 0. `bulkDecision` never calls the notifier. user-signup DELETE also deletes the organisation's academic years.

**Not done.** No MariaDB or sentinel-organisation proof, nothing seen in a browser; the single leave decision route (not in the brief) and other department and leave writes stay on the coarse line.
