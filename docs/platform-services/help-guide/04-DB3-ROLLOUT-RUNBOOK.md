# Help Guide on db3 (live): rollout runbook. NOTHING in this file has been run on db3.

Prepared 23 Dec 2026. db3 = `live` = host 128.199.17.97 = the deployed database. **Run only after the owner says "go" in words.** Order follows `Docs/agentic-crm/DB-RULES.md` ("Order for every change", "Rehearsal").

## What the go would change (read-only counts, `_evidence/p4-db3-impact-20261223.txt`)
- 2 new empty tables: `help_guide_entries`, `help_guide_events` (no foreign keys, no JSON, utf8mb4_unicode_ci, index keys under the 767-byte Compact limit).
- 1 new hidden menu row `/platform-services/help-guide` (status 0) under root 1, and **165 view rights rows** (one per profile that exists, 25 organisations), **25 of them also with add/edit/delete** (the Administrator profile of each organisation). A row that already exists is never overwritten.
- 19 or more guide documents (PDF) in **organisation 6**'s Document Library (the master organisation; it exists on db3 and has 11 active users) plus one placement row each. EVERY organisation on db3, including the Future Varsity ones, will be able to read them through Help (read-only).
- Nothing else. The ten Document Library tables, the menu table, the rights table, the profile table and `migrations` have identical columns on dev and db3 (`_evidence/p4-schema-compare-20261223.txt`).

## Pre-flight (read-only, before the first write)
1. `php Docs/platform-services/help-guide/_evidence/p4_schema_compare.php`: the Document Library tables still SAME; only the two Help tables MISSING on db3.
2. `migrations` of db3 has none of `2027_01_21_090000`, `2027_01_21_090100`, `2027_01_21_090200`; no menu row with that access link.
3. Dump what will be written to: not needed for new tables; for `tblgroupwise_rights_g2g` the migration saves its own snapshot (`menu-grant-live.json`, used by `down()`).
4. The code that READS these tables (Help API, screens) is on `Milan-2` / `milan1`, uncommitted. The tables and guides are harmless without it; users see Help only after the owner merges and deploys (hp_erp PR + g2gv0 PR, to be prepared on request; the owner merges).

## Steps (one at a time; stop and report at any surprise)
1. **Rehearsal:** create `zz_probe_help_guide_entries` and `zz_probe_help_guide_events` on db3 with the DDL of `_evidence/p3-schema-mysql-20261221.txt` (same CREATE TABLE text, only the name changed). `SHOW CREATE TABLE` on db3, save to `_evidence/`. Then `DROP TABLE` both. Proves DDL permission, the index lengths and the charset on MariaDB 10.1.
2. **Migration 1:** `php artisan migrate --database=live --path=database/migrations/2027_01_21_090000_create_help_guide_entries_table.php`; `SHOW CREATE TABLE help_guide_entries` to `_evidence/p5-schema-db3-<date>.txt` and compare with dev.
3. **Migration 2:** same for `2027_01_21_090100_create_help_guide_events_table.php`.
4. **Migration 3 (menu row + rights):** `php artisan migrate --database=live --path=database/migrations/2027_01_21_090200_add_help_guide_menu_row.php`. Expect 1 menu row, 165 view rows, 25 with add/edit/delete (re-count by SELECT on `tblgroupwise_rights_g2g` for the new menu id, as `rights_recount.php` did on dev: rows = non-deleted profiles). Keep the snapshot file `menu-grant-live.json` (it is what `down()` uses).
5. **Seed, dry run:** `php artisan help:seed-guides --connection=live`: expect "N guides would be written, 0 need attention".
6. **Seed, apply:** `php artisan help:seed-guides --connection=live --apply --i-confirm-db3`. It saves an undo file after every guide (`storage/app/help-guides/undo-live-<time>.json`).
7. **Verify (read-only):** counts of entries and documents in organisation 6; the dry run again must say "left as they are" for every guide.
8. Log a row in `Docs/agentic-crm/DB-CHANGELOG.md` style (date, host, what, undo file) in `00-PROGRESS.md`.

## Undo, in reverse order
- Guides: `php artisan help:seed-guides --connection=live --rollback=<undo file> --apply`.
- Menu + rights: `php artisan migrate:rollback --database=live --path=database/migrations/2027_01_21_090200_add_help_guide_menu_row.php` (removes exactly what `up()` wrote, using the snapshot).
- Tables: `migrate:rollback` of migrations 2 and 1 (they are empty or hold only seeded rows).

## What I will NOT do without a separate word from the owner
Merge or push anything, touch any other table, change any other organisation's data, or run the browser tests on db3 (its tenant numbers 18 to 21 are REAL organisations; the synthetic demo people exist only on dev).
