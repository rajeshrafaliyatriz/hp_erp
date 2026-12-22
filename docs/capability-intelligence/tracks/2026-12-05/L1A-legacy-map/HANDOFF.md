# Track L1-A - the legacy skill migration, part 1 (map, reference table, dry run, reconciliation)

## STATUS
DONE (7 Dec 2026, evening). L1-L6 built, back end only, nothing run against any database (SELECT-only probes through q.php; tests on in-memory sqlite). 29 new tests + 42 neighbours green. Nothing committed.
Kinds of check: [test] PHPUnit on sqlite; [SELECT dev/live] q.php, read-only; [read] source. NOT done by me: any run of my commands on dev or DB3 (yours), M4/M6/M7/M8, promote, consumers (L1-B / L1-C).

## FILES (hp_erp only; all LF)
New services `app/Services/Competency/`: `LegacySkillMap` (the only writer of the map: `put` = look up by the unique key, never a second row), `LegacySkillResolver` (skill ladder code > code family > title; role rule; level rule), `LegacySkillMigrator` (plan / apply / rollback for M2, M3, M5), `LegacySkillReconciler` (R1-R9, the exact SELECTs, M0 snapshot), `LegacySkillReport` (M0 columns / migrations compare).
New commands `app/Console/Commands/`: `legacy-skills:report` (M0), `legacy-skills:migrate` (M2, M3, M5), `legacy-skills:reconcile` (R1-R9) on `LegacySkillBaseCommand` (abstract; the connection guard `ProductMasterIsolateTenantsCommand::refusal`). They register by themselves (no `bootstrap/app.php`, `routes/*` change).
Changed: `app/Services/Org/JobRoleMergeService.php` (L5), `app/Services/Competency/CompetencyTaxonomySeed.php` + `app/Console/Commands/CapabilityTaxonomySeedCommand.php` (L6, 10 lines of output only).
Tests: `tests/Feature/LegacySkill{Resolver,Migrate,Reconcile,Report,TaxonomyRule}Test.php`, `JobRoleMergeLegacySkillTest.php`, trait `tests/Support/BuildsLegacySkillWorld.php`. Evidence: `_evidence/2026-12-07/l1a/` (the SELECT outputs below, test runs).

## TESTS (29 new, 464 assertions; neighbours `CompetencyTaxonomySeedTest`, `CompetencyTaxonomyTest`, `TaxonomyTreeTest` 42 green)
- Resolver 5 / Migrate 10 / JobRoleMerge 2 / TaxonomyRule 2: written first, seen failing: `Class ...LegacySkillResolver not found` (5 errors), `The command "legacy-skills:migrate" does not exist` (10 errors), `Undefined array key "references_folded"` + `skill references (not enforced)` missing (2), `Undefined array key "reviewed_rule"` (2).
- Reconcile 7 / Report 3: HONEST NOTE: written AFTER their code, not before. Their first run found two real slips (sqlite returned CRC32 as a signed 32-bit number, so the checksum was wrong there: fixed by handing it back as text; one regex). Their sensitivity is shown by breakage B4.
- Proven by tests (read back from the tables): dry run sends only SELECT and writes nothing; every old row gets ONE map row (13 = 6 migrated + 7 held for tenant 8801); duplicates collapse to the highest level (rows 1+2 -> 5), 6 kept as 5 with `legacy_level` 6, word / blank / retired role / twin skills / another organisation's role id are HELD, never guessed; the legacy tables' fingerprint is identical after apply and after rollback; second run writes nothing; a run for one organisation touches nothing of another; a held row is picked up when its skill is adopted and the rollback of that run puts it back; rollback keeps a promoted reference; a failure (sqlite trigger) leaves nothing of the organisation; the checksum equals an independent PHP computation of the audit's expression.
- Breakages (each: break, see it fail, restore, byte-identical): B1 drop the tenant filter on roles -> 3 Migrate tests fail; B2 the map "forgets" what exists -> second-run + held-row tests fail; B3 rollback ignores a promoted reference -> rollback test fails; B4 checksum blind to the level -> Reconcile R8 + checksum tests fail; B5 organisation 1 not protected -> TaxonomyRule test fails.

## CHECK FOR THE LEAD (all on dev first; DB3 only with `--connection=live` after the owner's go; every `--apply` saves a before-image + summary to `_evidence/legacy-skills/`)
0. Move the draft (below) to `database/migrations/` and run it on dev. Dry runs also work BEFORE it (they say so).
1. `php artisan legacy-skills:report --save` (then `--compare=live`): expect R5 org 1:7, 6:22, 7:2251, 15:26; R6 116; R8 `s_user_skill_jobrole` 87,804 rows, checksum 188221014560398 [SELECT dev + live: identical, `reconciliation-statements.*.txt`]; `s_skill_matrix` 169 rows. Per table checksums differ legitimately dev/live (`s_users_skills` dev 4,468 rows, live 4,466).
2. `php artisan legacy-skills:migrate --step=all --tenant=6,7` (dry). Expected [SELECT dev = live, `m5-expected-counts.*`, `m3-m2-expected-counts.*`]:
   M2 tenant 0: 8,987 = 5,640 `master_skills` (S 2,359 O 35 E 3,246) + 3,347 `s_jobrole` (S 1,869 O 1,011 E 467).
   M3 tenant 6: 129 alive = 121 stamped (S 89, O 32) + 8 no_code. Tenant 7: 76 = 74 (S 49, O 25) + 2 no_code. (All 12 organisations: 4,464 alive = S 4,017 + O 337 + no_code 25 + code_not_in_catalogue 85 (all organisation 4).)
   M5 tenant 6: 3,239 = refs 1,440 + collapsed 0 + skill_not_in_library 1,780 + role_unresolved 19 (+0 level_text, 0 skill_ambiguous, 0 role_deleted); 67 rows at level 6.
   M5 tenant 7: 5,554 = refs 1,332 + collapsed 19 + skill_not_in_library 2,131 + role_deleted 2,072; 74 at level 6.
   M5 all 12 organisations: 87,804 = refs 68,008 + collapsed 92 + skill_not_in_library 12,088 + role_unresolved 5,280 + level_text 157 + skill_ambiguous 107 + role_deleted 2,072. Tenant 1 alone: 50,230 = 46,657 + 0 + 0 + 3,355 + 152 + 66. The "check:" line of every block must say OK.
   Tolerance: the expectations come from SQL under the column collation (accents ignored); PHP folds capitals and outer spaces only, so a handful of rows may move between "held" and "migrated"; the block prints how each row was found (by code / family / title, by id / name).
3. `php artisan legacy-skills:migrate --step=all --tenant=6,7 --apply` then `php artisan legacy-skills:reconcile --tenant=6,7 --baseline=<the M0 file of step 1>`: expect R1 R2 R3 R4 R5 R7 R8 R9 OK, R6 N/A (step M6 is L1-B). The apply output also prints `legacy tables unchanged (R8): OK`.
4. Run 3 again: "Nothing to write". Then `php artisan legacy-skills:migrate --rollback=<summary file>` (dry) and `--apply`; `reconcile` again: R1/R2/R4 say "not started", R8 OK.
5. The exact SELECTs: `php artisan legacy-skills:reconcile --tenant=6,7 --sql`. I ran all of them through q.php on DB3 (MariaDB 10.1): the ones on old tables returned the baselines above; the ones on the new tables stopped at error 1146 (table missing), i.e. they parse (`reconciliation-statements.live.txt`). Tenant 1 plan peaks near 200 MB (memory_limit here 512M): run it alone.

## MIGRATION DRAFT
`Docs/capability-intelligence/tracks/2026-12-05/L1A-legacy-map/migration-draft/2027_01_10_092000_create_legacy_skill_map_tables.php`: `legacy_skill_map` (audit part 3 + `updated_at`) and `role_skill_reference` (audit part 3 + `run_id`, needed for an exact rollback). Additive, guarded through information_schema, utf8mb4_unicode_ci (SHOW CREATE / information_schema on both hosts: every joined table is utf8mb4_unicode_ci, InnoDB), keys 304 / 268 / 24 bytes, sqlite branch for the tests; `down()` drops only EMPTY tables.

## NOTES YOU SHOULD KNOW
- L5: only `role_skill_reference` needs the merge list (`legacy_skill_map` has no role column). It is UNIQUE per (organisation, role, skill), so a plain re-point would have thrown on any merge where both roles hold a skill: I added `mergeSkillReferences()` (higher level wins, promotion kept, map rows follow). The brief said "the table list only"; this extra method is why.
- L6: the rule is in `SKILL_CATEGORY_GROUPS` ('critical core skills' -> Core), listed in `REVIEWED_RULES`, printed as its own block, withheld for `REAL_LIBRARY_TENANTS = [1]`. Measured [SELECT dev + live]: organisation 1's 199 competencies hold 0 skills of that category, and no other organisation has `migrated` competencies yet, so today the rule changes nothing; it matters when L1-B makes the wrappers (tenant 7 holds 25 such skills).
- A held row is looked at again by the next run (its cause may be fixed); a migrated row is never rewritten. M3 prefers `catalogue_skill_id` (the adoption writes it; 0 rows today) over the code.
- `JobRoleMergeService` (existing feature) DELETES duplicate rows of `s_user_skill_jobrole` when roles are merged (`mergeSkillCells`, `foldDuplicateSkills`). After such a merge R4 and R8 legitimately differ from a baseline. Not changed (not mine).

## REQUESTS (files I do not own)
- Move the migration draft to `database/migrations/` (name unchanged). Nothing for `routes/api.php`, `bootstrap/app.php`, `routes/console.php`, the frozen route list.
- DOC ROWS: PROGRESS: "L1-A done: legacy-skills:report / migrate (M2, M3, M5) / reconcile (R1-R9), draft migration 092000, merge + Core rule; 29 tests; dry run on dev next". 07-TEST-LOG: "LegacySkill* + JobRoleMergeLegacySkill: 29 tests, 464 assertions; breakages B1-B5 caught".

## OPEN QUESTIONS (the owner's)
1. 2,072 old rows of organisation 7 point at RETIRED roles (573 of them would match one live role by name). I hold them (`role_deleted`; the role id is authoritative). Attach by name instead? Recommend: hold; the ids are in the held CSV.
2. Role merges delete legacy rows (note above). Stop that for `s_user_skill_jobrole` (soft delete: the `deleted_at` column exists, unused) so "never delete a legacy row" holds forever? Recommend: yes, as a small separate change.
3. 5,280 old rows have no usable role (3,355 in organisation 1, 1,497 in organisation 9) and 157 carry a level word. They stay held and listed by id; nothing is lost.
