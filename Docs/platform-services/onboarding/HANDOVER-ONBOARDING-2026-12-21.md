# Handover: Platform Services > Onboarding (21 Dec 2026)

Read `00-PROGRESS.md` first for the full record (requirements, decisions, issues, evidence). This file is the short version for whoever picks the work up next.

## State: built, verified on dev, committed on Milan-2 (hp_erp) and milan1 (g2gv0); the two migrations are APPLIED on db3 = live (21 Dec 2026, owner's go); pushed and in pull requests (see the end of 00-PROGRESS.md section 11); the code is NOT deployed

| Repo | Commit | What |
|---|---|---|
| hp_erp (Milan-2) | `72ea90cb2` | engine, catalogue (61 steps, 8 journeys), API, two migrations, tests, dashboard checklist on the engine, Integrations removal, docs and evidence |
| g2gv0 (milan1) | `a82722d5` | the Onboarding page, return bar, registry/launcher/icons changes, Integrations page removal, tests |

## How it works (one paragraph)

`OnboardingService` (app/Domain/Onboarding) reads the typed catalogue (`Catalogue/Journeys/*.php`) and, for the signed-in person, returns only the steps whose gate screen is reachable for them (the row and every parent: status 1, visible to the organisation, viewable; hidden platform rights rows are accepted at status 0) and whose audience contains their role. "Done" is proved from real rows at request time (`Proof::rows/people/fields/event/manual/custom`). Only skips and manual acknowledgements are stored (`g2g_onboarding_state`, `user_id 0` = organisation-wide). `GET /api/platform/onboarding/{overview, journeys/{module}, people}` and `POST .../{steps/{key}, seen}`. The screen is `/platform-services/onboarding`, with `?module=` from a module's strip.

## To put it on another host (the live / db3 run is DONE, see 00-PROGRESS.md section 11; for any other host, with the owner's word first, see Docs/agentic-crm/DB-RULES.md)

1. Rehearse on a `zz_probe_` copy, one file at a time: `php artisan migrate --database=live --path=database/migrations/2027_01_20_100000_create_g2g_onboarding_state.php`, then `...2027_01_20_100100_add_onboarding_menu_row.php`. Never a bare `migrate`. The table DDL uses `ROW_FORMAT=DYNAMIC`; MariaDB 10.1.48 on live stored the sibling Field Settings tables as Compact with the same DDL, so it works there.
2. Run `php artisan onboarding:verify-catalogue --connection=<host>` (read-only): it reports any gate link or table or column the catalogue needs that this host lacks. The newest tables (`org_locations`, `g2g_automation`, `g2g_field_meta.origin_sub_institute_id`, `g2g_product_master`, `g2g_simulation_progress`, `hrms_shifts`, `hrms_expense_*`) are the likeliest to be missing.
3. The migrations must run BEFORE this code reaches a host: the dashboard checklist reads the state table.
4. Log the change in `docs/agentic-crm/DB-CHANGELOG.md`.
5. A brand-new organisation's Administrator now gets the People right when the organisation is created (`OnboardingProvisionRights`, called from `TenantProvisioner::seedMenuRights`, same pattern as Field settings and Master Setup). An organisation created after the live migration but BEFORE this code is deployed, and any other role (an HR manager), is granted in Role & Permissions ("Onboarding progress of everyone").

## What is known and left

- The outbound-webhook credential editor is gone with the Integrations page; nothing sends to it. Stored rows (none on dev) would stay unreferenced. `IntegrationStatusDetector` was kept and points at Communication.
- Setup steps need add/edit rights; many dev administrator profiles hold view only on the screens, so they see fewer setup steps until Role & Permissions is adjusted.
- `/api/organization/setup-status` and `app/organization/setup` (the wizard) were left untouched: a different concept (one-time actions, includes a `cin` rule and "choose modules"), see `_evidence/a/a_setup_status_parity-output.txt`. Owner decision pending.
- On the dashboard, steps that are waiting on an earlier step are not shown (todo only); the "See all setup steps" link covers them.
- `PageTabs` tabs are 38 px tall on desktop (shared scaffold, another session's uncommitted edits); the guide meets 40 px at phone width.
- Never used by a first-time non-technical person yet: run the script in `03-USER-GUIDE-GUJARATI.md` with 3 to 5 people.
- Sentinel test data: organisations and people named "ONB TEST ..." were created on the dev database for verification and are removed by `_evidence/lead/onb_sentinel_cleanup.php` (name-guarded). Ids are auto-assigned; other sessions use the 995xx to 998xx range.

## Resume prompt (English)

> Read `Docs/platform-services/onboarding/00-PROGRESS.md`, then `HANDOVER-ONBOARDING-2026-12-21.md`, `CONTRACT.md` and `CATALOGUE.md`. The feature is committed (hp_erp `72ea90cb2`, g2gv0 `a82722d5`) and verified on dev. Do not touch other sessions' files (stage by exact path / hunk, commit through a private index). Pending: the owner's decision to run the two migrations on live/db3 (rehearse on `zz_probe_` first), the usability test with real first-time users, and the owner's decision about the setup wizard (`/api/organization/setup-status`). Re-verify with `_evidence/lead/onb_oracle.php` and `onb_lifecycle.php` (they need `onb_sentinel_seed.php` first and a `php artisan serve` of your own on a free port).
