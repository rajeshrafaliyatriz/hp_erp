# Organization Structure upgrade: progress

Plan: `docs/organization-structure/PLAN.md`. One step file per step: `docs/organization-structure/steps/STEP-NN.md`.
Update this table after EVERY step (status, date, commit). Run only the step's 2-minute check.

| Step | Title | Size | Who | Done | Date | Commit |
|---|---|---|---|---|---|---|
| 0 | Put this plan in the repo | S | Antigravity | [ ] | | |
| 1 | Database: 4 migrations + helper (DEV only) | M | Claude | [x] | 2026-12-02 | step-1 commit |
| 2 | Centers API + menu row + rights | M | Claude | [x] | 2026-12-02 | step-2 commit |
| 3 | Departments backend | M, high care | Claude | [x] | 2026-12-02 | step-3 commit |
| 4 | Employees backend | M, high care | Claude | [x] | 2026-12-02 | step-4 commit |
| 5 | Transfer, history, bulk assign | M | Claude | [x] | 2026-12-02 | step-5 commit |
| 6 | Structure endpoint, dashboard filter, `org:check` | M | Claude | [x] | 2026-12-02 | step-6 commit |
| 7 | Centers screen | M | Antigravity | [ ] | | |
| 8 | Add / Edit employee with Center → Department | M | Antigravity | [ ] | | |
| 9 | Department Management UI | M | Antigravity | [ ] | | |
| 10 | Employee Directory: center column/filter, Transfer, History, bulk assign | M | Antigravity | [ ] | | |
| 11 | Organization Profile tabs + Structure tree | M | Antigravity | [ ] | | |
| 12 | HR dashboard Center filter | S | Antigravity | [ ] | | |
| 13 | Setup checklist card + demo data | S | Antigravity | [ ] | | |
| 14 | Roll out to db3 + PRs (needs the owner's "go") | M | Claude (needs the owner's go) | [ ] | | |

## Next action
Do the first unchecked step. Steps 1-6 are backend (hp_erp, branch `Milan-2`). Steps 7-12 are frontend (g2gv0, branch `milan1`). Step 13 touches both. Step 14 is the live rollout and needs the owner's go.

## Rules that are easy to forget
- Tenant comes from the token, never from the request. New reads of new columns go behind `OrgLocations::ready()`.
- Never edit an old migration. Additive only. Never run on db3/live before step 14.
- Do not rewrite `organization-information.tsx` or `department-list.tsx`; add small components and mount them.
- This repo tracks `docs/` in lowercase.
