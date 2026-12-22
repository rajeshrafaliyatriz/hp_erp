# STEP 5: Transfer, history, bulk assign

> Read `docs/organization-structure/PLAN.md` sections 0 (rules) and 5 (business rules) first. Do **only** this step.
> Commit on the current branch with the message `org-structure step 5: Transfer, history, bulk assign` and tick the step in `PROGRESS.md`.
> Stop and report if a quoted file or line does not match. Never run anything on db3/live (except step 14, with the owner's go).

## Step 5 (M) — Transfer, history, bulk assign
- **Files:** `EmployeeDirectoryController.php` (3 new actions), `routes/api.php`.
- **Do:** implement `transfer`, `transfers`, `bulk-center` exactly as §7.2 (R10). Reuse the history insert code in `update()`; emit `employee.role_assigned` as `update()` does.
- **Don't:** allow a future effective date; allow another institute's center/department; write a history row for a first assignment from NULL.
- **Check (3 min):** transfer an employee Adajan→Pal (+ department in Pal) → 200; `GET …/transfers` shows 1 row with both center names; transfer to a department of another center without the matching center → 422.
- **Done when:** the history row shows both departments and both centers.
