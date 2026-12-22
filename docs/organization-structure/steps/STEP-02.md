# STEP 2: Centers API + menu row + rights

> Read `docs/organization-structure/PLAN.md` sections 0 (rules) and 5 (business rules) first. Do **only** this step.
> Commit on the current branch with the message `org-structure step 2: Centers API + menu row + rights` and tick the step in `PROGRESS.md`.
> Stop and report if a quoted file or line does not match. Never run anything on db3/live (except step 14, with the owner's go).

## Step 2 (M) — Centers API + menu row + rights
- **Files:** new `app/Http/Controllers/HRMS/OrgLocationController.php` (**open `ShiftController.php` first and copy its shape**: `resolveApiIdentity`, `Validator::make`, tenant from the token); routes in `routes/api.php` next to `Route::prefix('shifts')` (`:1713`); new migration `2027_01_10_090400_add_centers_menu_row.php` (copy `2026_11_18_100100_add_shift_master_menu.php`: LINK `/module/organizational-management/organization-setup/centers`, `AFTER_LINK` = the shift-master link, name `Centers`, keep `status` 1, same grants as that migration).
- **Do:** implement the 5 endpoints of §7.2 with rules R1, R9. Counts come from `hrms_departments` and `tbluser` (`status=1`, not deleted, not delegate). Guard with `OrgLocations::ready()`.
- **Don't:** accept `sub_institute_id` from the request; hard-delete; touch other controllers.
- **Check (3 min), as any institute admin on dev:** create "Adajan" → 201; create "adajan" again → 409; list → shows it with counts 0; delete → 200.
- **Done when:** the Centers menu row exists on dev and the 4 calls behave.
