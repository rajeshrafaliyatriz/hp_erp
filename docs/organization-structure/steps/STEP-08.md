# STEP 8: Add / Edit employee with Center → Department

> Read `docs/organization-structure/PLAN.md` sections 0 (rules) and 5 (business rules) first. Do **only** this step.
> Commit on the current branch with the message `org-structure step 8: Add / Edit employee with Center → Department` and tick the step in `PROGRESS.md`.
> Stop and report if a quoted file or line does not match. Never run anything on db3/live (except step 14, with the owner's go).

## Step 8 (M) — Add / Edit employee with Center → Department
- **Files:** §8.2 "Shared fields" + "Types/service".
- **Do:** build `center-department-fields.tsx`; use it in the add sheet and the edit tab; send `location_id`; map server 422 on `location_id` to the field (`FIELD_STEP`); show Center in the employee detail.
- **Don't:** change the other fields or steps; call a new endpoint for the edit tab (use the reference data / legacy response).
- **Check (2 min):** add an employee: choose Adajan → only Adajan + institute-wide departments appear; save; the directory row shows the center.
- **Done when:** both forms offer Center first and filter departments.
