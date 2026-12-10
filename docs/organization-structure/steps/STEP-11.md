# STEP 11: Organization Profile tabs + Structure tree

> Read `docs/organization-structure/PLAN.md` sections 0 (rules) and 5 (business rules) first. Do **only** this step.
> Commit on the current branch with the message `org-structure step 11: Organization Profile tabs + Structure tree` and tick the step in `PROGRESS.md`.
> Stop and report if a quoted file or line does not match. Never run anything on db3/live (except step 14, with the owner's go).

## Step 11 (M) — Organization Profile tabs + Structure tree
- **Files:** §8.2 "Organization Profile tabs". **Do not edit** `organization-information.tsx`.
- **Do:** tabs wrapper (Profile = existing component); **Institutes** tab (group admin only: cards with centers / departments / people and an **Open** button using the existing switcher calls); **Centers** tab (summary + "Manage centers" link to the Centers screen); **Structure** tab (tree from `/organization/structure`, expand/collapse, "No center: N people" row).
- **Don't:** change the profile save flow; add a sidebar row.
- **Check (2 min):** as an institute admin: 4 tabs, Institutes tab hidden; as the group admin: all branches listed and Open works.
- **Done when:** the tabs show correct counts.
