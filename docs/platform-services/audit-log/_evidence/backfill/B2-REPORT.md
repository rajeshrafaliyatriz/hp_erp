# B2: old audit trails in the central log (15 Dec 2026)

Tags: **verified** = I ran it and saw the output; **read in source** = file named.

**Files (new, untracked, nothing added or committed):** `database/migrations/2027_01_15_092000_create_g2g_audit_legacy.php`, `app/Console/Commands/AuditBackfill.php`, `app/Domain/Audit/Legacy/{LegacyIds,LegacyMapper,LegacyNote,LegacyBackfill}.php`, `config/audit_legacy.php`, `tests/Unit/Audit/AuditLegacyTest.php`. **Edited:** `app/Domain/Audit/AuditQuery.php` (merge of two sorted streams, cursor `[time,row id,e|l]`, legacy find/facets), `AuditSchema.php` (`hasLegacyTable()`, flushed), `tests/Unit/Audit/AuditMariaDb101SafetyTest.php` (migration count 2 to 3, forced by the new migration). `AuditController.php` and routes needed no change.

**Real mapping** (all three tables have the same columns; verified by SHOW COLUMNS): `created_at` to `occurred_at` (copied unchanged: UTC wall clock, read in source: the three writers use `now()`); `user_id`/`actor_name` to `actor_id`/`actor_label` (NULL = system); `sub_institute_id`; `subject_type/id/name` to `entity_type/id`/`subject_label`; `action` to `type` = `<module>.<action>`; `description` + actor to `summary`; the whole old row, untouched, to `detail`. `subject_user_id` stays NULL (the old logs name a record, not a person).

**Numbers (dev, verified by SELECT):** source 2,548 / 166 / 7 = 2,721; imported 2,721; skipped 0 (no tenant 0/NULL rows exist on dev; the skip path is unit-tested); 612 sentences carry the 50-character mark (= the 612 cut values); 45 system rows. Batch **`bf-20261215-055529`**; second `--apply` imported 0 (2,721 already there). Rollback: `php artisan audit:backfill --rollback=bf-20261215-055529`. Kept on dev.

**Tests:** `phpunit tests/Unit/Audit`: 27 pass (9 new). Mutations caught: cursor id space, missing visibility scope, missing merge sort. In-process read as organisation 6 (real controller; token step replaced, so route middleware not exercised): 17/17 checks, 73 pages hold 7,264 rows = 6,987 events + 277 old, none repeated, newest first.

**Decisions:** copy table also has `acting_for_id/label` (Visibility reads them); entry id = 1,000,000,000,000 + row id; detail adds `note: {label:"Old log entry", text}` (null for events); a protected field in an old change record is shown as "changed (value hidden)"; a value of 50 characters that is valid JSON is not marked (none on dev); search on old rows uses LIKE (no FULLTEXT); `tier` activity for comments/exports/reminders, else business; `outcome` success.

**Finding (not mine, not fixed):** `AuditViewer::FULL_TIER = ['administrator','auditor']`, but `RoleKey::satisfies()` only knows the alias `admin`, so a real administrator is NOT the full tier today (no technical details, no export). Fix: `['admin','auditor']`. My tests use an auditor.

**Not done:** db3/live (never contacted); real HTTP with a token; front end for `note`; a scheduled re-run for new old-trail rows; legacy rows in the Seal/Verify (not append-only by design).
