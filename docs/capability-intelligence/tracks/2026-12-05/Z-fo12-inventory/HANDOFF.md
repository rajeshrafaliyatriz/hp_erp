# Track Z - FO12 inventory: HANDOFF (final)

STATUS: DONE. Read-only track; the inventory is a proposal for the owner. No source file, database row, route, migration or test was touched. Only two files were written: `FO12-INVENTORY.md` (149 lines, 16 items, owner table at the end) and this file.

FILES
- Created: `Docs/capability-intelligence/tracks/2026-12-05/Z-fo12-inventory/FO12-INVENTORY.md`, `.../HANDOFF.md`. Changed: none in either repo. Scratch SQL lives in the session scratchpad, not in the repos.

TESTS: none run (rule: no suites for a read-only track). Kinds of check used, tagged per claim in the inventory: read in code, grep over hp_erp and g2gv0 (components, hooks, services, lib incl. lib/chat-actions and lib/ai), the frozen route list, SELECT dev and SELECT live through `q.php` (SELECT / SHOW only; the live run was needed to show the legacy figures are identical on both hosts).

CHECK FOR THE LEAD (about 3 minutes; the ONE spot check)
- Re-run, as a lead check, three of the numbers the recommendations rest on, dev then live: `php Docs/capability-intelligence/_evidence/2026-12-04/q.php mysql php://stdin` (then `live`) with
  `SELECT COUNT(*), MAX(updated_at) FROM s_skill_matrix;` expect 169 and 2026-01-11 12:58:40 on both;
  `SELECT COUNT(*) FROM s_competency_activity_log WHERE action IN ('added_employee_competency','updated_employee_competency');` expect 0 on both;
  `SELECT created_by, COUNT(*), MAX(created_at) FROM s_user_skill_jobrole WHERE created_at >= '2026-08-01' AND created_at < '2026-09-01' GROUP BY created_by;` expect user 6, 4 rows, 2026-08-20 05:39:49.
- Grep a claim: `grep -rn "saveCell" C:\Users\MILAN\Downloads\g2gv0\components\domain\competency\cm-framework-mapping.tsx` shows the only two calls (:342, :543) sit under `MATRIX_IS_READ_ONLY` (:113, :339, :529).

MIGRATION DRAFT: none.

OWNER NOTE (plain English)
FO12 asked what the old competency code still does. Answer: the new engine reads none of the old skill tables. Of 16 old items, 4 can be closed now because nothing calls them and nothing newer reads their rows (old matrix writers, the role-mapping cell save, the per-framework weights routes, the "competency = skill" create). 5 should be hidden first (the old role matrix and its export, the "Job Roles Mapped" figures, the old matrix block and History tab on a profile, the old dashboard reports that only the AI assistant calls, the old kaba route). 4 stay (the PL5 "rating requested" notice still hangs on the old assessment-launch route; the skill drawer's 168,000 old descriptors; plan and career guidance until more roles are mapped; the KASA route and key names, which are API names, not words). 3 are your call (the Directory "Jobrole Skill" tick tab, the profile Career-tab count, the old assessment campaigns). Nothing is dropped and no row is deleted; every step is a code change that git can undo. Where to see it: `Docs/capability-intelligence/tracks/2026-12-05/Z-fo12-inventory/FO12-INVENTORY.md`, table at the bottom. Next: you pick the order; I would start with the four "retire now" items.

DOC ROWS (for the lead to place)
- PROGRESS: FO12 | inventory written, nothing changed | 16 items: 4 retire now, 5 hide first, 4 keep, 3 owner decisions | `tracks/2026-12-05/Z-fo12-inventory/FO12-INVENTORY.md`.
- 07-TEST-LOG: Track Z | read-only measurement, SELECT dev + live on the old tables (identical on both), grep of g2gv0 and hp_erp for every caller | no test run.

REQUESTS (changes needed in files I do not own; only if the owner approves a retirement)
- `routes/api.php` and `tests/Fixtures/competency-route-gates.json` (Track C only): lines to remove per item are named in the inventory (L1 :963-964; L4 :674, :675, :680 + web.php:270; L15 :923-924, :953-954; L16 :830-832).

OPEN QUESTIONS (owner)
1. Keep the Employee Directory "Jobrole Skill" confirm tab? It is the last live writer of the old matrix. 2. Keep assessment campaigns, and build a real "request a rating" to replace the old launch path? 3. May the AI assistant's six old reports be repointed to the one engine before the old routes close? 4. Does anything outside this repo call `/gemini/save-jd`?

NOT COVERED (stated in the inventory too)
The older web/Blade library controllers (`skillLibraryController`, `jobroleLibrary1Controller`, `AJAXController`, `jobrolecontroller`, `SkillDevelopmentController`, `SkillDashboardController`) and the `hpbrain_*` tables touch the same old tables and were not read in depth. Reads leave no trace in the activity log or the event store, so "use" means writes except where code shows a read on every screen open. I could not trace which route or script made the three 2026 bulk loads into `s_user_skill_jobrole` (unverified).
Correction to the brief: `LmsSeedCapabilityLoop` is `app/Console/Commands/LmsSeedCapabilityLoop.php` (not under Services) and reads only the new tables.
