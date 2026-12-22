# STEP 6: Structure endpoint, dashboard filter, `org:check`

> Read `docs/organization-structure/PLAN.md` sections 0 (rules) and 5 (business rules) first. Do **only** this step.
> Commit on the current branch with the message `org-structure step 6: Structure endpoint, dashboard filter, `org:check`` and tick the step in `PROGRESS.md`.
> Stop and report if a quoted file or line does not match. Never run anything on db3/live (except step 14, with the owner's go).

## Step 6 (M) — Structure endpoint, dashboard filter, `org:check`
- **Files:** new `app/Http/Controllers/Api/Organization/OrgStructureController.php` + `app/Services/Org/OrgStructureService.php`, `WorkforceMetricsService.php`, `HrDashboardService.php`, `ResolvesDashboardContext.php`, new `app/Console/Commands/OrgCheckCommand.php`, `routes/api.php`.
- **Do:** §7.2 Structure, HR dashboard filter (including the `attendanceToday` trap), §7.3.
- **Don't:** reuse the `location` filter key; count delegates; let a non-group-admin see other institutes.
- **Check (3 min):** `GET /api/organization/structure` as an institute admin → one institute with its centers; as the group admin → all branches; `php artisan org:check` → prints 0 problems on a clean dev; the HR summary with `location_id=<center>` returns a smaller headcount.
- **Done when:** the three checks pass.
