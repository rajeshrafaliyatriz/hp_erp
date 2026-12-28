# The database changes of the interviewer programme on db3 (live) and dev, 28 Dec 2026

The owner's word (28 Dec 2026): "haa db3 ane dev bane per live kr database changes ane push commit kri ne pr create kr milan1 to main , Milan-2 to main".

| | db3 / live (128.199.17.97, MariaDB 10.1.48) | dev (202.47.117.220, MariaDB 10.11.9) |
|---|---|---|
| Before (read-only, 28 Dec ~13:27 IST) | the two round-2 migrations there (batches 598, 599); none of the programme's; `migrations` 785 rows, last batch 603; no stuck write | none of the round-2 or programme migrations (no `talent_team_roles`, no `talent_candidate_competency_scores`); `migrations` 778 rows, last batch 590; writes healthy (the disk-full block of 21 Dec is gone) |
| Rehearsal on `zz_probe_` copies of that host | all eight OK | all ten OK |
| Applied | `090000` .. `150000` = batches 604 to 610 | the two round-2 migrations = batches 591, 592; `090000` .. `150000` = batches 593 to 599 |
| Held back, then applied LAST (the same day, after the owner said both pull requests were live and the deployment was proved with harmless probes) | `2027_02_04_080000` (the menu row) = batch 611, about 09:05 (this laptop's clock): `tblmenumaster_g2g` 294 -> 295 rows, `tblgroupwise_rights_g2g` 7,720 -> 7,774 | batch 600: `tblmenumaster_g2g` 296 -> 297, `tblgroupwise_rights_g2g` 12,167 -> 12,238 |
| After the seven | `migrations` 792 rows, last batch 610; `talent_interview_interviewers` created (0 rows); existing tables keep their row counts; `g2g_notification_template` 40 -> 42 | `migrations` 787 rows, last batch 599; the same tables; `g2g_notification_template` 37 -> 39 |
| After the menu row (`state_after.txt`) | `migrations` 793 rows, last batch 611; all eight migrations of the programme present | `migrations` 788 rows, last batch 600; all eight present |

Files: `rehearsal_<migration>.txt` (the scratch-table run on that host), `apply_<migration>.txt` (host proof, before-image, `--pretend`, the apply, after-image, the migrations row), `state_after.txt` (read-only state after all of it). The tools are in `../live-tools/`. Undo of any one: its `down()` (`php artisan migrate:rollback --path=database/migrations/<file> --database=<live|mysql> --force`).
`rehearsal_2027_02_04_140000_STRICT_checksum_run.txt` (live): the strict run, in which a second `up()` of the notice-templates migration moves the `updated_at` of its two rows (it uses `updateOrInsert`); the main file for that migration is the same check without the two timestamp columns.
