# Are the mappings inside the pack? (28 Dec 2026)

The owner asked whether the links between things (a competency to a job role, to its KASBA items, a framework to a role, and the others) are part of the pack, or whether the pack only holds loose lists. Answer: they are part of the pack, each as its own table, and each arrives in a new organisation count for count. One defect was found and fixed (608 duplicate role-skill links); the thin spots are listed at the end.

Evidence is in `_evidence/`: `check-pack-mappings.php` (orphans, duplicates, coverage, read only, output saved), `compare-it-pack-with-tenant6.php` (output saved), `trace-framework-levels.php`, and step 4b of `prove-industry-pack.php`.

## The mappings, what holds each, and whether it arrives

Live (db3), inside a rolled-back transaction, through the real create request (IT: pack v3; Healthcare: on the dev host, same pack content). "Pack" is the number of rows in the pack's mapping table, "organisation" what the new organisation holds afterwards.

| Mapping | Held in the pack by | Written to | IT pack / org | Healthcare pack / org |
|---|---|---|---|---|
| role to department | `industry_pack_roles.department_ref` | `s_user_jobrole.department_id` (and the text) | 152 / 152 | 193 / 193 |
| task to role | `industry_pack_tasks.role_ref` | `s_user_jobrole_task.jobrole_id` (and the role name) | 3,643 / 3,643 | 3,923 / 3,923 |
| role to skill | `industry_pack_role_skills` | `s_user_skill_jobrole` | 3,279 / 3,279 | 3,534 / 3,534 |
| role to skill, the reference the employee tab reads first | the same rows with a number level | `role_skill_reference` | 3,279 / 3,279 | 3,529 / 3,529 (5 carry a word for a level and stay in the text table only) |
| competency to KASBA item | `industry_pack_competency_items` | `competency_kasba_item` | 80 / 80 | 108 / 108 |
| role requires competency (level, mandatory, days) | `industry_pack_role_competencies` | `jobrole_competency_map` | 22 / 22 | 1,548 / 1,548 |
| competency to category | `industry_pack_competencies.taxonomy_ref` | `competency_taxonomy_link` | 28 / 28 | 16 / 16 |
| category to group | `industry_pack_taxonomy.parent_ref` | `competency_taxonomy.parent_id` | 10 / 10 | 14 / 14 |
| framework to role | `industry_pack_frameworks.role_ref` | `s_competency_frameworks.jobrole_id` | 9 / 9 | 0 / 0 (see below) |
| framework to competency, with its level | `industry_pack_framework_items` | `s_competency_framework_items` | 28 / 28 | 16 / 16 |
| competency to its framework | the same rows | `competency.framework_id` | 28 / 28 | 16 / 16 |

Inside the pack, across all 43 packs: 0 orphans (a mapping row pointing at something the pack does not hold), and after the fix below 0 duplicates.

## Found and fixed: the same skill listed twice for a role

608 role and skill pairs (1,220 rows) in 18 packs held the same skill for the same role twice, at two levels under two codes (for example the Vice President of Air Transport needs "Service Level Agreement Management" at level 5 and at level 6). The catalogue lists them that way, and the builder only removed a repeat of the same level. The copy would have shown the skill twice on the role.

Rule now: one link per role and skill, at the highest number level (a number beats a word, the first stays on a tie). This is the rule the product's own reference table already follows (unique key `uq_rsr`, level 6 counts as 5), and tenant 6 holds no such pair. Rebuilt: 18 packs became version 3 on live (IT 3,404 to 3,279 links, Healthcare 3,561 to 3,534); the others had no repeat and stay at version 2. Dev: same rule, its own version numbers. Tests: 58 in `tests/Feature/IndustryPack`, three mutations of the rule caught. Organisations that already hold links (tenant 6) are untouched.

## The IT pack against tenant 6, mapping by mapping

Tenant 6 is where the IT mappings came from. The pack equals it, except for what the owner dropped:

* Role requires competency: 22 of 22, same level, mandatory flag and remediation days on every one.
* Competency to KASBA item: 80 of tenant 6's 82; the two missing are the items of the two competencies the owner dropped.
* Frameworks: 10 of 10 by name and by role; 28 of tenant 6's 30 competencies are in their framework (the two dropped are the other two).
* Framework member levels: all 28 trace to tenant 6. 11 are tenant 6's own member rows; 17 are the level tenant 6 requires of the framework's role. None was made up, none differs.
* Category of a competency differs on purpose: tenant 6 filed all 28 under "General"; the pack files them under 8 curated categories. **These category names are mine and the owner has not reviewed them** (nor Healthcare's 10).

## Healthcare

The role requirements were built by pattern on role titles (not copied from an organisation): 1,548 rows across 179 of 193 roles, 1 to 14 per role (average 8.6). Spread by competency, from 165 roles (Infection Prevention and Control) to 22 (Healthcare Operations). Spot checks: Pharmacists get Medication Safety, Infection Prevention, Teamwork and Patient Safety (4 requirements); a Chief Nurse gets a longer list with Care Planning, Clinical Assessment and Handover at level 4. 14 roles get none (the "All Other" occupations, the researcher roles, veterinarians, opticians, bioengineers, epidemiologists, medical scientists). The 4 Healthcare frameworks are generic and not tied to a role. None of this has had a clinical review.

## Thin spots, said plainly

* IT: only 9 of its 152 roles require a competency, because tenant 6 holds 22 requirements and nothing more is known. Every other IT role has skills and tasks but no required competency.
* 41 industries have no competency, KASBA, requirement, framework or category at all (owner's ruling: competencies start from tenant 6 and tenant 3; nothing says so on screen).
* Per-competency level text (`competency_proficiency_levels`): none in either pack. Tenant 6 holds none either; tenant 3 holds 70 rows. The organisation's five-level scale covers a competency without it.
* 6 of IT's 28 competencies are required by no role.

## Mappings a set-up organisation holds that are deliberately not in the pack

* Task to competency (`task_competency_link`, 4 rows in tenant 6) and career-path steps (4): made by a person, no source.
* Certifications and their requirements (tenant 3 only), course requests, assessment tests, ratings, evidence, development plans, appraisals, job postings: what people do with the content, not content.
* `role_skill_reference.competency_id` is empty in every organisation of the product; HR fills it when they promote a reference (`RoleSkillPromoter`), so the pack leaves it empty too.

## One thing to know (read in source, not run)

`legacy-skills:reconcile` counts skill and role-skill rows that have no `legacy_skill_map` row as not migrated (its checks R1 and R2), and `legacy-skills:migrate` turns skill rows into `SKILL-n` competencies. A pack organisation has such rows by design. Both commands are manual and need `--tenant`; nothing schedules them. Do not run the migrator on an organisation that took a pack: it would create competencies from the pack's skills.
