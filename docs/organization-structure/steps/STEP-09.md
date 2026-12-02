# STEP 9: Department Management UI

> Read `docs/organization-structure/PLAN.md` sections 0 (rules) and 5 (business rules) first. Do **only** this step.
> Commit on the current branch with the message `org-structure step 9: Department Management UI` and tick the step in `PROGRESS.md`.
> Stop and report if a quoted file or line does not match. Never run anything on db3/live (except step 14, with the owner's go).

## Step 9 (M) — Department Management UI
- **Files:** §8.2 "Department UI".
- **Do:** Center column + Center filter; Center select in the wizard Basics step and the edit dialog (locked and shown read-only when employees or children exist, with the server's R5 message); parent select limited to the same center or institute-wide parents; group the left tree by center headers ("Adajan (4)", "Pal (3)", "Institute-wide (2)"); row-menu **Duplicate to centers** → new dialog with center checkboxes + "Copy job roles" + "Copy SOPs, policies and rules" (both on) → shows the created/skipped list.
- **Don't:** rewrite `department-list.tsx`; add fields to the six wizard steps other than Basics.
- **Check (3 min):** create Sales in Adajan; duplicate it to Pal; both rows show the right center; creating a second Sales in Adajan shows the 409 message.
- **Done when:** the 3 actions work.
