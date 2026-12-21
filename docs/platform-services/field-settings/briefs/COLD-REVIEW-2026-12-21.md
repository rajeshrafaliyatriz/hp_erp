# Cold review of the Field settings work, brief (21 Dec 2026)

Written for: one outside reviewer agent who has not seen this project. The owner's rule 6 (verify, never assume) and the approved plan (Part 7, item 11) ask for a reviewer who is given **only the prompt and the code**, so that what the author believes does not colour what the reviewer sees. Its report is a supplement to proof, never the proof, and it goes into the final report unedited.

## Your input

Read this one file first: `C:\Users\MILAN\Downloads\hp_erp\Docs\platform-services\field-settings\PROMPT-V2-APPROVED.md` (the owner's approved prompt).

**Do not read any other file under `Docs/platform-services/field-settings/`** (no progress log, handover, plan, contract, evidence, briefs or resume prompt). You are testing whether the code meets the prompt without being told what its author thinks. Code comments inside the source files are fine to read.

## The code to judge

Two repositories, one checkout each. The work is every commit of the effort since 15 Dec (messages starting with `Field settings:`, `fields:`, `S9`, `S10`, `S11`, `S12`, `Adopt`, `Wire`, `Register`; use `git log --oneline --since=2026-12-15 --grep="^Field settings:|^fields:|^S[0-9]|^Wire|^Adopt|^Register"` in each repository), plus the code those commits touch.

- hp_erp (Laravel back end), `C:\Users\MILAN\Downloads\hp_erp`, branch `Milan-2`: `app/Domain/Fields/`, `app/Services/Fields/`, `app/Http/Controllers/Api/Fields/`, `app/Http/Middleware/CustomFieldsGuard.php`, `app/Providers/FieldsServiceProvider.php`, `config/fields.php`, `routes/fields.php`, `database/migrations/2027_01_16_09*`, `tests/Feature/Fields/`, `tests/Unit/Fields/`, `tests/Feature/Platform/FieldSettingsCharacterisationTest.php`, and the older routes the work repaired in place (`app/Http/Controllers/Platform/FieldConfigController.php`, `CustomFieldValueController.php`, `app/Services/Platform/CustomFieldValues.php`), `app/Http/Controllers/HRMS/EmployeeDirectoryController.php` (the `cf` filter hunk), `app/Domain/Reports/ReportModuleRegistry.php`.
- g2gv0 (Next.js front end), `C:\Users\MILAN\Downloads\g2gv0`, branch `milan1`: `lib/fields/`, `components/domain/fields/` (the editor is under `editor/`), `app/platform-services/fields-configuration/page.tsx`, `components/domain/crm/create-*-modal.tsx`, `components/domain/organization/employee-directory.tsx`, `components/domain/organization/employee-directory-parts/add-employee-sheet.tsx`, `components/domain/organization/edit-employee/`.

Other sessions have uncommitted edits in both repositories (the process builder, support projects, automation, task management, launcher). They are not part of this work: judge committed code, and ignore the working-tree changes outside the paths above.

## Rules (hard)

- Read-only. Write no file anywhere. Run **no** PHPUnit, `php artisan`, node test, server, browser, database or network command: another team shares the test lock and the database. Use Read, Glob, Grep and read-only `git` (`log`, `show`, `diff`, `status`) only.
- You may NOT start other agents of any kind.
- Time box: about 25 minutes of work. Prefer breadth first, then verify your ten most important claims yourself by opening the code.

## What to produce

A report of **at most 90 lines**, returned as your final message and nothing else (it is saved unedited):

1. One line per requirement of the prompt (its opening paragraph, "Scope", and parts 1 to 7), each marked **MET**, **PARTLY**, **NOT MET** or **CANNOT TELL**, with `file:line` evidence. A requirement is MET only if you saw the code do it: not a comment, not a test's name. A test counts as evidence only if its assertions pin the behaviour.
2. "Top gaps": the ten most important things the prompt asks for that the code does not do, or does in a way that can fail (security and tenant isolation first, then data loss, then usability), ranked, each with `file:line` and a concrete failing scenario.
3. "Claims I checked myself": ten claims you verified by opening the code, each with how.
4. "Not judgeable from source": what needs a browser, a database or real users.

Be adversarial but fair. Do not pad. Do not praise.
