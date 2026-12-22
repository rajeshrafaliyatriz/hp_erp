# STEP 14: Roll out to db3 + PRs (needs the owner's "go")

> Read `docs/organization-structure/PLAN.md` sections 0 (rules) and 5 (business rules) first. Do **only** this step.
> Commit on the current branch with the message `org-structure step 14: Roll out to db3 + PRs (needs the owner's "go")` and tick the step in `PROGRESS.md`.
> Stop and report if a quoted file or line does not match. Never run anything on db3/live (except step 14, with the owner's go).

## Step 14 (M) — Roll out to db3 + PRs (needs the owner's "go")
- **Do (in this order, DB-RULES):** read-only preflight (schema diff dev vs live of the 3 altered tables, `migrations` table, before-image of row counts, backup of `hrms_departments`, `s_mobility_transfers` to a file outside the repo) → rehearse each migration's exact DDL on `zz_probe_*` scratch tables (`CREATE TABLE … LIKE`, run, `SHOW CREATE TABLE`, drop) → run the 5 migrations one file at a time: `php artisan migrate --database=live --path=<file>` → verify (counts unchanged, columns present) → add rows to `docs/agentic-crm/DB-CHANGELOG.md` → push both branches → open PRs (hp_erp first, then g2gv0) → owner deploys backend, then frontend.
- **Don't:** run any migration unscoped (`--path` always); touch data (this feature changes no data); store any password in the repo.
- **Check (3 min):** `org:check --connection=live` prints 0 problems; the Centers screen works on live after deploy.
- **Done when:** PRs open and DB-CHANGELOG updated.
