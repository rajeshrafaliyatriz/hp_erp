# Industry packs

When the platform owner creates an organisation they pick its **industry** from a list. The organisation can then receive that industry's **starter content**: departments, job roles (with their responsibilities), the tasks of each role, skills, KASBA items, competencies with what each role requires, the competency groups and categories, frameworks, and the proficiency levels. The organisation owns its copy and edits it like anything it made itself.

Built 26 Dec 2026. The pack is its own master: it does not point at tenant 6 or any other organisation, and nobody's later edits change it.

## What a pack is

One frozen, cleaned, versioned set per industry (`industry_packs` and fourteen child tables, no tenant column). The 43 industries are the names in `s_industries`. Roles, tasks and skills come from the global catalogue; competencies, KASBA items and role requirements come from reviewed files in `database/industry-packs/curation/` (today: Information Technology from tenant 6's kept competencies, Healthcare drafted without a clinical review). An industry with no file has no competencies, and nothing on screen says so.

Numbers per industry, and every row left out with its reason: [BUILD-REPORT.md](BUILD-REPORT.md).

## Using it

| Who | How |
|---|---|
| Platform owner, new organisation | Create organisation form: pick the industry, tick what to add. The organisation is created first, then the screen adds each component, one request at a time. |
| Platform owner, existing organisation | Organisations roster, "Industry pack" on the row: preview, tick, add. |
| Command line | `php artisan industry-pack:apply --tenant=6 --connection=live` (preview), add `--apply --confirm-live` to write. `--rollback=<run id>` takes a run back. |
| Rebuilding the packs | `php artisan industry-pack:build --connection=live` (preview and report), `--apply --publish --confirm-live` to write. An identical rebuild writes nothing; a changed one becomes the next version. |

API: [API-CONTRACT.md](API-CONTRACT.md).

## The rules that keep it safe

* **Chosen industry only, chosen components only.** The old signup copied the whole catalogue (11,921 rows for one employee) and was removed in August 2026; this is not that.
* **Preview is the write.** A dry run runs the same code and writes nothing.
* **One transaction per component**, a ledger row for each (`industry_pack_applications`). A failed component leaves the earlier ones in place and can be retried.
* **A map of every row it made** (`industry_pack_map`): a re-run changes nothing, a row the organisation deleted does not come back, and a run can be taken back by its id without touching the organisation's own rows.
* **Same name is not the same thing.** Departments, skills and KASBA items are a flat vocabulary, so a live row with the same name is reused. A job role or competency with the same name or code is left alone and listed; a role that carries the pack role's catalogue id is that role and is linked.
* **Both id and text links are written**, because the product finds a role's tasks by the role's name, its department by id and text, and the job-opening list by the organisation's industry.
* **Nothing is written twice.** Every component names the other thing that could already hold the same content (a person, `capability:taxonomy-seed`, an earlier run) and checks for it: see [AUDIT-2026-12-26-WHAT-WAS-MISSING.md](AUDIT-2026-12-26-WHAT-WAS-MISSING.md). Frameworks and the scale rows have no unique key in the product, so the applier is the only guard.
* **The links are part of the pack.** A role knows its department, its tasks and its skills; a competency knows its KASBA items, its category and its framework; a role knows which competencies it requires, at which level. Each is its own table of the pack and arrives count for count: [AUDIT-2026-12-28-MAPPINGS.md](AUDIT-2026-12-28-MAPPINGS.md). A role holds a skill once, at its highest level.
* **Pack content is never edited in place.** Change a curation file or the cleaning rules, rebuild, publish the new version.

## Adding or changing a competency set for an industry

1. Write `database/industry-packs/curation/<industry-slug>.json` (look at `healthcare.json`: competencies with a `category` and KASBA items, optional levels, role requirements by exact role name or by pattern, and `frameworks`: named sets of the competencies, each competency in at most one). The standard proficiency text is shared: `database/industry-packs/standard-levels.json`.
2. `php artisan industry-pack:build --industry="<name>"` and read the report: anything it could not use is listed.
3. Have it reviewed, then `--apply --publish` on dev, then on live with `--confirm-live`.

## Known limits (v1)

* The catalogue's Knowledge/Ability statements (`s_skill_map_k_a`, legacy) are not copied; knowledge and ability come from KASBA items.
* Per-competency level text is copied only when a curation file carries it (neither shipped file does); a competency without it shows the organisation's scale.
* Competency groups, categories, frameworks and the role requirements exist only for the industries that have a curation file (IT and Healthcare). Thin: IT requires a competency of 9 of its 152 roles (the 22 requirements tenant 6 holds); Healthcare of 179 of 193 (1,548, built by pattern on the role titles, not reviewed).
* Manufacturing, Business Management, Government, Marketing and STEM have no catalogue K/A rows, and Carbon Services has no usable roles (its department is "None"): that pack is empty.
* A pack applies to one organisation at a time; there is no bulk apply.
* The Healthcare competencies were written by Claude on the owner's instruction without a clinical review. They are generic descriptors, not clinical protocols.
