# Track AA - L1 legacy skill system audit: HANDOFF (final)

## STATUS
DONE (audit and migration design written). READ-ONLY: no source file edited, no database row written (every query was SELECT / SHOW through q.php on dev and live), no server, browser, token or HTTP call, no agent started, nothing committed, no migration file created (the DDL is text inside the audit). One heavy SELECT ran past 120 seconds and was moved to the background by the shell; it finished normally and was read-only.

## FILES
Created (this folder only): `LEGACY-SKILL-AUDIT.md` (about 210 lines, limit 400), `HANDOFF.md`. Changed in hp_erp or g2gv0: none. A throwaway Python helper was written in the scratchpad (outside the repos) to rename ids inside the audit.

## TESTS
None written or run (read-only audit; the brief allows no test suite). The reconciliation SELECTs R5, R6, R7, R8 were executed on both hosts to prove the syntax and to record today's baselines (they use no new table); R1-R4 and R9 need the new tables and were NOT run.

## CHECK FOR THE LEAD (the one real check)
1. Spot-read: audit "In plain English" items 1-7, then Part 3 (mapping table) and Part 5 (steps and R1-R9).
2. Re-run four numbers (SELECT only): `php Docs/capability-intelligence/_evidence/2026-12-04/q.php live php://stdin` with
   `SELECT COUNT(*), SUM(skill_id IS NOT NULL), SUM(jobrole_id IS NOT NULL), SUM(catalogue_skill_jobrole_id IS NOT NULL) FROM s_user_skill_jobrole;` expect 87804, 0, 82505, 0;
   `SELECT type, COUNT(*) FROM s_jobrole GROUP BY type;` expect E 467, O 1011, S 1869;
   `SELECT skill_type, COUNT(*) FROM master_skills GROUP BY skill_type;` expect E 3246, O 35, S 2359;
   `SELECT COUNT(*) FROM s_users_skills WHERE skill_code REGEXP '^[0-9]\\.[A-Z]\\.';` expect 338 (dev and live).
3. Open the file:line citations in Part 4 and Part 3 (all spot-checked by me with `sed -n`).

## MIGRATION DRAFT
None as a file. The audit (Part 3) holds the draft DDL, as text, for two additive tables: `legacy_skill_map` (old id -> new id, provenance, tenant, run id, unique key `uq_lsm_legacy`) and `role_skill_reference` (a non-enforcing skill-level role requirement, unique key `uq_rsr`). MariaDB 10.1 compatible (no JSON, no CTE, no window functions; key width computed).

## OWNER NOTE (plain English)
The old skill tables are not one thing. The skill list itself is still the live "Skill" list of the new model and stays. What is truly old is the table that says which role needs which skill (87,804 rows) and the old person ratings (117 real rows). O*NET has no table of its own: it sits inside the shared catalogue under the letter O (35 skills, 1,011 occupations with codes, 12,765 role-skill links) and has been copied into 11 organisations. The old role-skill rows were mostly copied in bulk at sign-up and can only be matched to skills by name, so switching them on as real requirements would flood every pilot person with "not yet rated" items (tenant 6 would go from 22 to about 3,260 requirements). The design therefore moves them into a safe reference list first and lets HR promote roles one by one. Nothing is deleted or dropped. Where to see it: the audit file. Next: your answers to the five questions, then a build track.

## DOC ROWS
PROGRESS: "L1 legacy skill audit + migration design done 7 Dec (AA); build track not started; waits on 5 owner answers."
07-TEST-LOG: "AA: read-only; SELECT baselines R5-R8 run on dev and live (identical); no tests."

## REQUESTS (changes needed in files I do not own)
None for this track. For the BUILD track (not edits now): add `role_skill_reference` and `legacy_skill_map` to `JobRoleMergeService.php:92-96`; add the map as a third lookup in `CompetencyNames.php`; fix `LibraryDependantsController.php:65` (it counts a column that is always NULL); extend `CatalogueAdoptController::write()` (:419) to record framework and code in the map at adoption time.

## FINDINGS WORTH THE LEAD'S ATTENTION (also in the audit)
1. SECURITY: O*NET web-service username and password are hard-coded in `app/Traits/Constants.php:6-7` (value not copied anywhere). Recommend rotating and moving to `.env`; the file is not mine to edit.
2. `CompetencySeeder` hard-deletes a tenant's `s_competency_*` rows when run (database/seeders/CompetencySeeder.php:40-44): guard it.
3. A live learner widget (`/skill-development/progress`, SkillDevelopmentController.php:118) still reads the old matrix, which FO12 did not list.
4. `LibraryDependantsController` reports zero role dependants for every skill (reads `skill_id`, always NULL).
5. `/table_data?table=<name>` can read any legacy table; outside use cannot be seen from here (no request-log table; the web-server access log is needed).

## NOT VERIFIED (said so in the audit)
Matching analysis (role-skill rows to skills, code families, 1,390 ambiguous titles) ran on DEV only; live figures for the plain counts match, the joins were not re-run on live. The model classes under app/Models were listed, their callers not traced. The Blade views behind the old web routes were not opened. The O*NET scale behind the 1-5 numbers is inferred. Whether `/gemini/save-jd` is called from outside is unknown (and on live probably fails at `Schema::hasTable`, read in code, not run).

## OPEN QUESTIONS (owner; recommendation first, full text in audit Part 5)
1. Legacy role-skill rows: reference only, promoted per role (recommended), or enforced requirements.
2. One shared catalogue + one adopted row per organisation (recommended), or one shared KASBA item across organisations.
3. Map "Critical Core Skills" (incl. 24 O*NET skills) to the Core group (recommended) or leave for people to place.
4. The 171 old rows with a word level or no level (Basic, Intermediate, Advanced, blank): hold (recommended) or map.
5. Does anything outside this repo call `/gemini/save-jd` or `/table_data`?
