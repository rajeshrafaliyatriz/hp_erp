# STEP 13: Setup checklist card + demo data

> Read `docs/organization-structure/PLAN.md` sections 0 (rules) and 5 (business rules) first. Do **only** this step.
> Commit on the current branch with the message `org-structure step 13: Setup checklist card + demo data` and tick the step in `PROGRESS.md`.
> Stop and report if a quoted file or line does not match. Never run anything on db3/live (except step 14, with the owner's go).

## Step 13 (S) — Setup checklist card + demo data
- **Files:** `app/Services/Onboarding/NextStepsService.php` (open the existing `departments` step as the example, `:183-196`; menu ids differ per host, so resolve the Centers menu by `access_link` as the other steps do), new command `app/Console/Commands/OrgDemoCentersCommand.php` (dry run by default; `--apply`; `--confirm-live` required for live; copy the safety style of `GroupDemoSeedCommand`).
- **Do:** NextSteps card "Add your centers" (outstanding when the institute has 0 centers, roles administrator + hr_manager). Demo command: for a given institute create centers, one Sales department per center, and move a few demo employees; defaults create Adajan + Pal + Savarkundla on the demo group's branches.
- **Don't:** run on live here.
- **Check (2 min):** `php artisan org:demo-centers` (dry run) lists what it would create; `--apply` on dev, then `org:check` shows 0 problems.
- **Done when:** the card shows for an institute with no centers and the demo runs on dev.
