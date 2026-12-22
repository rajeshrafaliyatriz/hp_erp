# STEP 1: Database: 4 migrations + helper (DEV only)

> Read `docs/organization-structure/PLAN.md` sections 0 (rules) and 5 (business rules) first. Do **only** this step.
> Commit on the current branch with the message `org-structure step 1: Database: 4 migrations + helper (DEV only)` and tick the step in `PROGRESS.md`.
> Stop and report if a quoted file or line does not match. Never run anything on db3/live (except step 14, with the owner's go).

## Step 1 (M) — Database: 4 migrations + helper (DEV only)
- **Files (new):** the 4 migrations in §6.4 (1–4), `app/Support/OrgLocations.php`.
- **Do:** (1) open `2026_12_31_090200_create_group_admins_table.php` and `2026_12_31_090000_add_parent_sub_institute_to_school_setup.php`, copy their structure. (2) write the 4 migrations with the exact columns in §6.2–6.3. (3) write `OrgLocations` (§6.5). (4) run each on dev, one file per command: `php artisan migrate --path=database/migrations/<file>.php`.
- **Don't:** run on live; add a foreign key; use JSON; edit any old migration; use `->change()`.
- **Check (2 min):** `php artisan tinker --execute="echo json_encode([Schema::hasTable('org_locations'),Schema::hasColumn('hrms_departments','location_id'),Schema::hasColumn('tbluser','location_id'),Schema::hasColumn('s_mobility_transfers','to_location')]);"` → `[true,true,true,true]`. Optional 30 s: `migrate:rollback --step=4` then migrate again.
- **Done when:** the 4 changes exist on dev and `OrgLocations::ready()` is true.
