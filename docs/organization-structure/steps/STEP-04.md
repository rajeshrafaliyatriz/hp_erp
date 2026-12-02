# STEP 4: Employees backend

> Read `docs/organization-structure/PLAN.md` sections 0 (rules) and 5 (business rules) first. Do **only** this step.
> Commit on the current branch with the message `org-structure step 4: Employees backend` and tick the step in `PROGRESS.md`.
> Stop and report if a quoted file or line does not match. Never run anything on db3/live (except step 14, with the owner's go).

## Step 4 (M, high care) — Employees backend
- **Files:** `app/Http/Controllers/HRMS/EmployeeDirectoryController.php`, `app/Http/Controllers/user/tbluserController.php`, `app/Http/Controllers/Api/UserImportController.php` (find with grep), `app/Http/Controllers/HRMS/DepartmentManagementController.php` (`applyEmployeeAssignment`), `app/Http/Controllers/Api/Mobility/MobilityTransferController.php` (`completeTransferInProfile`).
- **Do:** (1) `WRITABLE` (`:97-101`) + `rules()` (`:1145-1188`): `location_id` nullable integer. (2) `checkReferences` (`:1197-1225`): center must exist, be active and be in this tenant; add the R7 check beside the job-role check (`:1305-1326`); R8 only in `store` (`:442-478`). Auto-set `location_id` from a centered department when omitted. (3) `referenceData` (`:364-369`): add `location_id` to departments, `locations`, `centers_required`. (4) `update` (`:625-656`): write history when department **or** center changes, with names. (5) `NEVER_WRITABLE` in `tbluserController.php:106` + import guard (R11). (6) `applyEmployeeAssignment` (`:1074-1102`) and `completeTransferInProfile` (`:371-374`): derive `location_id` from the target department.
- **Don't:** enforce R8 in `EmployeeFactory`; make `location_id` required for existing employees; change `WRITABLE` fields that exist.
- **Check (3 min):** add employee in a centered department with a different center → 422; with the matching (or omitted) center → 200 and `tbluser.location_id` set; in an institute that has centers and no center sent, institute-wide department → 422 "Choose a center."
- **Done when:** the 3 calls behave and `php -l` is clean on all edited files.
