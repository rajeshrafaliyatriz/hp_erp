# Master Setup: the two items that are still open (written 24 Dec 2026; the owner will ask for them later)

Tamari kahyu: "aa be kaam pachhi karishu" etle aa document taiyar chhe. Aa be vastu **banavi nathi**; niche lakhyu chhe shu karvanu, kyathi, kon sa risk, ane kya tamaro go joiye.

Read first: `HANDOVER-master-setup-2026-12-24.md`, `02-DECISIONS-GUJARATI.md` D37 (grade) and D38 (documents).

## 1. Grade select on Add / Edit Employee (decision D37, "B2")

**What the owner decided (D37):** HR sets a person's grade with a Grade select on Add / Edit Employee. A grade rule beats a category rule (order: employee > department > grade > category > organisation) and only Probation and notice differ by grade.

**Where it stands today (verified in source, 24 Dec 2026):**
- The grade list is the one written under Master Setup > Designations and grades (`org.grades`, `app/Domain/MasterSetup/Areas/` and `DesignationGrades`).
- A person's grade is NOT stored on the person. `DbSubjectFacts::grades()` takes the person's first undeleted `org_designation` row, reads its `level`, and turns it into the code of the organisation's grade list (" G3 " and "g3" both match). Probation and notice reads it through `GradeFacts::grades()`, asked only when the area holds a grade rule.
- So the screens work today for anyone whose designation row carries a level. What is missing is the select that lets HR choose it from the list without typing a free level.

**Why it waits:** the Organisation Management session is rewriting the Add / Edit Employee form (g2gv0: `components/domain/organization/edit-employee/*`, e.g. `job-role-tab.tsx`; back end: the employee-record routes). Before starting run `git log origin/milan1 -- components/domain/organization/edit-employee` and `git status --short` in the shared tree; if that session still has uncommitted edits there, do not touch those files.

**Design choice the owner must make first (recommended answer first):**
1. **No new column (recommended).** The select writes the chosen grade code into the person's designation row `level` (the place the reader already uses). No migration. Risk: a designation row shared by several people would change for all of them, so check whether `org_designation` rows are per person on this schema before choosing this.
2. A new nullable column for the person's own grade (a migration; the owner's word for dev, a separate word for db3; scratch-table rehearsal first; MariaDB 10.1 rules: no `Schema::hasColumn`, no bound `SHOW ... LIKE ?`). The reader `DbSubjectFacts::grades()` would then read this column first and the designation level second.

**To build (either choice):** a back end route that returns the organisation's grade list for the form and accepts the chosen code (refuse a code not in the list, plain words); the select on both forms (visible label, plain words, empty = "Not set", the list in the saved order); the offer letter's grade field only if the owner asks. Also the small command that matches grades typed earlier to the list (not written; ask whether wanted).

**Proof expected:** unit tests for the route and the form; a flip test (select a grade, then Priya's probation answer changes from the category rule to the grade rule); the real-route script `_evidence/e2e/ms_grade_scope_check.py` extended; a real browser run with axe at 1440, 1024 and 390 px (`_evidence/browser/ms_ui_final.cjs` shows the pattern).

## 2. A Platform Services menu row for "Keeping time of documents" (B10, D38)

**Where it stands today:** the area `documents.retention` is built, proved and in the chain. It lives in the Master Setup module `documents` (`/platform-services/master-setup?module=documents`). It has no menu row of its own, so only people who hold the central "Master setup" right (`/platform-services/master-setup`, made by `database/migrations/2027_01_22_100100_add_master_setup_menu_row.php`) can open it.

**To build:** one DATA migration in its own file, shaped exactly like `2027_01_22_100100_add_master_setup_menu_row.php`: find the parent and the access link `/platform-services/workflow?module=documents` (the template `module_template` in `config/master_setup.php`), create the hidden leaf under the central root, grant it to Administrators only, never overwrite a grant somebody set, and make `down()` remove only what `up()` made. Before writing it, read (SELECT only) how the row of an existing module such as `?module=talent` looks on dev, and copy its columns.

**Words of the owner needed (database, in this order):**
1. dev: his go for this one file;
2. db3 (live, MariaDB 10.1.48): a separate go; first a read-only preflight, then a rehearsal on a `zz_probe_` scratch copy, then `php artisan migrate --database=live --path=database/migrations/<file>.php --force`, never a plain `migrate`. Scripts to copy: `_evidence/db3_preflight_finish_time.php` and `_evidence/db3_rehearsal_resolution_hours.php`.

**Proof expected:** a test that the row is created once, is idempotent, is granted to Administrators only and that `down()` leaves another role's grant alone; then a real-route check that an administrator who does not hold the central right can now open `?module=documents`, and an employee still gets 403.

## Not part of these two items

The accessibility findings that are old (the Document Library's Category and Type drop-downs have no name, the shell landmarks, the red "Remove" buttons at 4.32 : 1), the people gates and the live scheduler: see the handover.
