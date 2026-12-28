# What the first industry pack missed, and what was done about it

26 Dec 2026. The first pack carried departments, job roles, tasks, skills, KASBA items, competencies and what each role requires. The owner then said the taxonomy, the proficiency levels, the frameworks, the responsibilities of a role "and many more" were forgotten. This is the check, what was added, what was left out on purpose, and how nothing is written twice.

How it was checked: tenant 28 (made through the create form that day and untouched) against tenants 6, 3, 1 and 14, table by table (db3, 128.199.17.97, read only); the code that creates, reads and copies each thing; and the product's own decision documents. Of 495 tables with an organisation column, 262 hold rows for tenant 6 and none for tenant 28, and the fresh tenant has rows in only 9 tables (its roles, rights, administrator, profile, academic year, readiness gates, preferences and audit entries).

## Added to the pack (all in version 2, live)

| Component | What a new organisation gets | Where the content comes from | Why it cannot duplicate |
|---|---|---|---|
| Competency groups and categories (`taxonomy`) | The two-level tree of the Competency Library, and each pack competency filed under a category. IT: 2 groups, 8 categories. Healthcare: 4 groups, 10 categories. | Group = the competency type, written the way `capability:taxonomy-seed` writes it; the category is curated per competency. | A group or category is found by its folded name under its parent, so one the seed or a person made is reused. A competency that already has a category is never moved. A category is made only when a pack competency is filed under it, so an organisation whose competencies are all its own gets nothing (tenant 6: 0 rows). |
| Frameworks (`frameworks`) | Named sets of competencies, optionally for one job role, with the default level of each member. IT: tenant 6's own 10 (minus the two competencies the owner dropped). Healthcare: 4, written for this pack. | Curation files. | The product has no unique key on frameworks, so a framework of the same name is a collision (left alone and listed), and a competency that already belongs to a framework is never moved into another (it has exactly one). |
| Proficiency levels (`levels`) | The five-level scale (Awareness to Strategic Leadership, with text) and the five-level descriptions of knowledge, ability, attitude and behaviour. | `database/industry-packs/standard-levels.json`, frozen from tenant 6; the text is identical in tenants 1 to 8. | None of these tables has a unique key and the product reads the lowest id, so a second copy would be silently ignored. Each table is written only when the organisation holds none of it. A per-skill row is not the organisation scale. |
| Responsibilities of a role | The role's distinct critical work functions, one per line, in the `responsibilities` field (empty in every organisation of the product). | The tasks of the pack. | Written only on a role the pack creates, never on one the organisation already had. |

The proof (rolled back, on live): an IT organisation receives all nine components in 29 s; the Competency Library lists 2 groups, Frameworks lists 10, the Proficiency Scale reads 5 rows; 17 integrity checks are 0; applying again changes nothing. Applied to tenant 6, which already holds all of it, the new components write nothing (10 frameworks reported as already there, the scale already present, no empty category created).

## Looked at and deliberately NOT added

| Thing | Why not |
|---|---|
| Competency engine settings (`s_competency_settings`: 3 rows) | Not industry content, so not in the pack. Tenants 1 to 20 received the same three rows on 7 Dec (no target is not met: on, self rating is unverified: on, stale after 180 days; identical in all 18 that hold them); a new organisation had none and ran on the code defaults (all off), so it behaved differently from the 18. **Decided by the owner on 26 Dec 2026 ("haa"): every new organisation gets them at creation.** `TenantProvisioner::seedEngineSwitches` writes them with the engine's own writer, in the creation transaction; test `tests/Feature/Organization/NewOrganisationEngineSwitchesTest.php`, three mutations caught; proof on live inside a rolled-back transaction (`_evidence/prove-industry-pack.php`, step 1b). Organisations 21 to 28 were created after the rollout, have no role requirements (nothing to measure) and still have no rows: `capability:engine-rollout --wave=0` is the existing way to give them the same, with a before-image and a rollback; not run. |
| Per-competency level text (`competency_proficiency_levels`) | Written per competency by hand; the five-level scale above covers a competency with none. The applier copies it when a curation file carries it. |
| Knowledge and ability statements of the catalogue (`s_skill_map_k_a`) | Legacy; the product decided statements are not items. |
| Career paths, certification requirements, leave types, holidays, weekdays, shifts, designations and grades | Customer or country policy, no catalogue source, and some have no unique key. |
| Department process templates, SOPs, policies, rules | The 30 process templates are generic configuration shared by every organisation, not per industry. The rest is typed by the customer. |
| Department code, description, head | No source: `s_industries` holds names only. The screen already shows initials when the code is blank. |
| Job level, sequence order, progression flags of a role | The catalogue has no such column; a guess would read as a fact and drive the career-path order. |
| `s_level_responsibility`, thinking tools (`s_invisible_library`), `s_skill_application` | Global tables every organisation already reads. |

## Things found on the way

* The README said per-competency levels are not part of a pack, but the applier copies them when a curation file has them (neither shipped file does). Corrected.
* A pack roll-back used to leave the taxonomy links of a competency it created. Fixed, and it now also takes back the frameworks, the scale rows and the categories it made (a category somebody has since used stays).
* Setup checklist: "Build a framework" is green after a pack for IT and Healthcare; there is still no step that measures job roles or tasks (a checklist change, not a pack change).
