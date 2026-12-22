# STEP 3: Departments backend

> Read `docs/organization-structure/PLAN.md` sections 0 (rules) and 5 (business rules) first. Do **only** this step.
> Commit on the current branch with the message `org-structure step 3: Departments backend` and tick the step in `PROGRESS.md`.
> Stop and report if a quoted file or line does not match. Never run anything on db3/live (except step 14, with the owner's go).

## Step 3 (M, high care) — Departments backend
- **Files:** `app/Http/Controllers/HRMS/DepartmentManagementController.php` (edit), `app/Services/Org/DepartmentMergeService.php`, `app/Console/Commands/DepartmentsDedupe.php`.
- **Do:** (1) `store` (validation `:196-201`, insert `:240-258`): accept `location_id`; R2, R4 (rule goes after `:216`), R3 — replace the duplicate check at `:221-226` with the R3 rule; do the same in `update` (`:322-328`; note it only runs when `department` is in the request — also run it when `location_id` or `parent_id` changes). (2) `update`: R5. (3) `validateParentChange` (`:1228-1253`) and `setParent` (`:678-701`, which has no duplicate check today): R4 + R3. (4) `index/show` share `departmentSelect` (`:1166-1180`): add `d.location_id` and a left join for `location_name`; guard with `OrgLocations::ready()` (old fixtures lack the column). `index` accepts `?location_id=`. (5) `merge` (`:475-540`) + `DepartmentMergeService`: R6. (6) new `duplicate` action + route (§7.2). (7) `DepartmentsDedupe`: add `location_id` to the group key.
- **Don't:** add a unique DB index; change the existing response fields; touch the LMS foreign keys; copy child departments.
- **Check (3 min):** create Sales@center A → 201; Sales@center B → 201; Sales@A again → 409; institute-wide Sales → 409; duplicate A→C with `copy_roles` → 201 and `roles_copied` > 0; merge A into B → 422.
- **Done when:** the 6 calls behave as written.
