# Industry packs: what was done on the live database (db3, host 128.199.17.97, MariaDB 10.1.48)

All on 26 Dec 2026, on the owner's instruction ("apde live kri deva nu che badhu"). Every step is additive; nothing was deleted or altered in an existing table. Dev host 202.47.117.220 got the same migrations first.

| # | Step | Result | Undo |
|---|---|---|---|
| 1 | Rehearsal: scratch table `zz_probe_industry_pack` with the widest keys of the new tables (Compact row format) | created, a widest row inserted, dropped | n/a |
| 2 | `php artisan migrate --database=live --path=database/migrations/2027_02_05_090000_create_industry_pack_master_tables.php` | 11 tables | `down()` drops them only while empty |
| 3 | `php artisan migrate --database=live --path=database/migrations/2027_02_05_100000_create_industry_pack_ledger_tables.php` | 2 tables (`industry_pack_applications`, `industry_pack_map`) | same |
| 4 | `php artisan industry-pack:build --apply --publish --connection=live --confirm-live` | 43 packs, version 1, published (293 departments, 2,889 roles, 54,841 tasks, 3,880 skills, 54,154 role-skill links, 184 KASBA items, 44 competencies, 1,570 role requirements). Identical to dev. | packs are frozen content in new tables: `DELETE` from the `industry_pack*` tables, or leave unused |
| 5 | Proof on live inside a rolled-back transaction (`_evidence/prove-industry-pack.php`, IT): create organisation, apply all six components (23.5 s), read back through the screens' own endpoints, integrity checks all 0, re-run changes nothing | nothing kept (organisation id 29 was consumed from the auto-increment; the next organisation gets 30) | n/a |
| 6 | `php artisan industry-pack:apply --tenant=6 --connection=live --apply --confirm-live` (IT pack into tenant 6) | run `ip_20261226_d5312394`: departments 7 to 18, job roles 270 to 273, tasks 3,574 to 3,714, skills 129 to 211, links +61; 28 competencies and 22 same-named roles left alone as collisions. Counts before/after: `_evidence/tenant6-*.json` | `php artisan industry-pack:apply --rollback=ip_20261226_d5312394 --connection=live` (preview), add `--apply --confirm-live` |
| 7 | `php artisan capability:grant-folder-rights --connection=live --apply --confirm-live` | 5 view-only rows on folder 504 "Capability Model" for the administrator and HR of tenants 13, 14 and 28, which held the library screens but could not see them | `delete from tblgroupwise_rights_g2g where menu_id = 504 and profile_id in (39,40,42,179,180) and can_add = 0 and can_view = 1` |
| 8 | Rehearsal of migration 3 on scratch tables (ALTER ADD COLUMN on a table holding a row; the new unique key), then `php artisan migrate --database=live --path=database/migrations/2027_02_05_110000_add_taxonomy_frameworks_levels_to_industry_packs.php` | 4 new tables, 4 new columns, all on the pack's own tables | `down()` drops the four tables while empty; the columns stay |
| 9 | `php artisan industry-pack:build --apply --publish --connection=live --confirm-live` again | version 2 of all 43 packs (taxonomy 24 nodes, frameworks 14 with 44 members, the standard levels in every pack: 43 x 25 rows). Version 1 stays published and is superseded by the higher version. | the pack tables are frozen content: delete the version-2 rows, or ignore them |
| 10 | Proof on live, rolled back (IT): all nine components in 29 s, 17 integrity checks 0, a re-run changes nothing | nothing kept (organisation id 30 consumed) | n/a |
| 11 | `php artisan industry-pack:apply --tenant=6 --connection=live --components=taxonomy,frameworks,levels --apply --confirm-live` | run `ip_20261226_c3674a89`: content unchanged (tenant 6 already holds all of it: 10 frameworks reported as already there, scale present, no empty category); 3 ledger rows | `industry-pack:apply --rollback=ip_20261226_c3674a89 --connection=live` (removes only the ledger rows) |

## Why step 7

Menus 223, 34 and 154 (the capability library screens) sit under folder 504, and the sidebar shows a screen only when every ancestor row is viewable. Organisations created through the create form had the three screens and not the folder, so an administrator could open the library by URL but not find it. New organisations now get the folder with the rest of their first rights (`App\Services\IndustryPack\CapabilityFolderRights`, called from `TenantProvisioner`).

## Not done by this work

No code was deployed, no server was touched, nothing was merged. The new tables and the data in them are inert until the back end and front end that use them are deployed.
