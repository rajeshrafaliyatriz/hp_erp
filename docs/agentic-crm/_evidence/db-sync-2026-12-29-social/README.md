# DS-3: Social Posts migrations applied on live (db3), 29 Dec 2026

**What happened [verified in the session at the time, outputs re-created below]:** `2027_02_06_090000_create_g2g_social_publishing_tables` and `2027_02_06_090100_add_social_posts_menu_entry` were pending on live (MariaDB 10.1.48). Each was rehearsed on `zz_probe_*` copies on live's own server and then applied alone (`migrate --path=<file> --database=live`), through the DS-1 applier, with the host proved by address first.

| Step | Result recorded at the time (laptop clock 06:24 to 06:25 UTC) |
|---|---|
| Rehearsal 1 (tables) | OK: three tables created on the copy, six `publish_*` columns added to a copy of `g2g_data_connectors`, second `up()` changed nothing, `down()` returned the copy to its start, the copies were dropped, the real tables unchanged (`g2g_data_connectors` 27 columns and 8 rows before and after) |
| Rehearsal 2 (menu) | OK: +1 menu row, +26 rights rows, second `up()` added nothing, `down()` returned rows and checksums (296 / 7,775) |
| Apply 1 | exit 0 in 2.8 s, migrations id 809, batch 618; the three tables exist with 0 rows; `g2g_data_connectors` still 8 rows |
| Apply 2 | exit 0 in 3.5 s, migrations id 810, batch 619; `tblmenumaster_g2g` 296 -> 297, `tblgroupwise_rights_g2g` 7,775 -> 7,801 |
| Independent check | `live/verify-after-live.txt` (a separate read-only script, re-run on 29 Dec after the working copy was cleared): all three tables, the six columns, the menu row (id 527, then under the Sales & Marketing root) and 26 rights rows exist; no `zz_probe_` table left (701 tables) |

**Note:** the original tool outputs (rehearsal-1, rehearsal-2, one file per migration) were deleted when the owner cleared Source Control later the same day; the numbers above are copied from the session transcript, and `live/verify-after-live.txt` is regenerated. Authority: the owner's words "haa live migration run kri ne ap" (29 Dec 2026). Log row: DS-3 in `../../DB-CHANGELOG.md`.
