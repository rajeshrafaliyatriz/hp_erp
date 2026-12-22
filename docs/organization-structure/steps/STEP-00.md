# STEP 0: Put this plan in the repo

> Read `docs/organization-structure/PLAN.md` sections 0 (rules) and 5 (business rules) first. Do **only** this step.
> Commit on the current branch with the message `org-structure step 0: Put this plan in the repo` and tick the step in `PROGRESS.md`.
> Stop and report if a quoted file or line does not match. Never run anything on db3/live (except step 14, with the owner's go).

## Step 0 (S) — Put this plan in the repo
- **Files:** create `docs/organization-structure/PLAN.md` (this file, sections 0–9), `docs/organization-structure/STEP-01.md … STEP-14.md` (one per step, copied from below), `docs/organization-structure/PROGRESS.md` (table: step, status, date, commit).
- **Don't:** use capital `Docs/`.
- **Check (1 min):** `git diff --cached --name-only | grep -c '^Docs/'` prints `0`.
- **Done when:** the files exist and PROGRESS.md lists 14 steps unchecked.
