# STEP 12: HR dashboard Center filter

> Read `docs/organization-structure/PLAN.md` sections 0 (rules) and 5 (business rules) first. Do **only** this step.
> Commit on the current branch with the message `org-structure step 12: HR dashboard Center filter` and tick the step in `PROGRESS.md`.
> Stop and report if a quoted file or line does not match. Never run anything on db3/live (except step 14, with the owner's go).

## Step 12 (S) — HR dashboard Center filter
- **Files:** §8.2 "HR dashboard".
- **Do:** replace the disabled "All Locations — n/a" select with **All centers**; pass `location_id`; add `locationId` to the React Query key; show "N people have no center" when the server says so.
- **Don't:** change other filters.
- **Check (2 min):** pick Adajan → the headcount tile drops.
- **Done when:** headcount, attendance and the department split follow the filter.
