# TRACK C REPORT: Organisation Profile, sister companies, registered address, sidebar (24 Dec 2026)

Format: CONTRACT 0.9. Every claim is tagged **verified** (I ran it and saw the output), **read** (I read the code), **inferred**, or **unverified**. Evidence files are in `docs/organization-management/_evidence/` (`trackC-*.txt`). No git write command was run in either repository. Nothing was applied to dev or live. The only database used was the local scratch MariaDB 10.11 (127.0.0.1:3399, `hp_erp_om`), and sqlite `:memory:` for PHPUnit.

## 1. What is done, what is not

Done (back end, hp_erp `Milan-2`): structured registered address (six parts, server join, old-text parse, postal rule), three id-based sister-company routes, the old whole-list save now updates in place (no more wipe of logo/GSTIN/PAN/phone/e-mail/website), `logo_url` on every sister row, audit events, two migrations (address columns; sidebar reorder), tests, scratch rehearsals.
Done (front end, g2gv0 `milan1`): Organisation Profile screen rewritten around the six address parts, phone with country code, sister companies as card + dialog + confirm-before-remove on their own routes, one Save, tests.
Not done / not possible: nothing in dev or live was touched, so real data, real row ids and real sidebar rows are **unverified**. The sidebar migration was never applied to anything but the scratch database and must be applied last, on the owner's word, one host at a time (section 6). Sidebar front-end fold (OM-034) is outside my file list.

## 2. Files changed

### Back end (hp_erp)
Created:
- `app/Domain/OrgProfile/OrgSchema.php` guarded column/table checks (information_schema) so the code runs on hosts without the new columns.
- `app/Domain/OrgProfile/AddressPlaces.php`, `GeoAddressPlaces.php` interface and geo-master lookup used by the parser.
- `app/Domain/OrgProfile/RegisteredAddressParser.php` reads an old one-line address into six parts against the geo master; never cuts by position.
- `app/Domain/OrgProfile/PostalCodeRule.php` India `^[1-9][0-9]{5}$`, elsewhere up to 12 characters.
- `app/Domain/OrgProfile/RegisteredAddress.php` rules, `forShow`, `forSave`, join.
- `app/Domain/OrgProfile/SisterCompanies.php` rules, find, dependencies, in-place `replaceAll`.
- `app/Domain/OrgProfile/OrgLogo.php` store (cleaned name, same disk/folder as before) and `url()` (new today).
- `app/Http/Controllers/Api/Organization/SisterCompanyController.php` add 201, change, remove (409 with names), audit entry each.
- `routes/org_profile.php` three routes under `api/organization/sister-companies`, middleware `api, api.token, profile:admin,hr`.
- `database/migrations/2027_01_27_100300_add_structured_registered_address_to_org_details.php` six nullable columns, guarded, `down()` drops only those six.
- `database/migrations/2027_01_27_110000_reorder_organisation_sidebar_rows.php` flat list in the owner's order, before-image, `down()`; never applied.
- `tests/Feature/OrgProfile/` `BuildsOrgProfileWorld`, `SisterCompanyRoutesTest`, `RegisteredAddressParserTest`, `OrganizationProfileAddressTest`, `OrganizationProfileSistersTest`, `RegisteredAddressMigrationTest`, `OrgProfileMariaDb101SafetyTest`, `SidebarReorderMigrationTest`.
- `docs/organization-management/_evidence/sidebar/` `sidebar_plan.php`, `rehearsal_stub.php`, `served_oracle.php`, rehearsal logs and dumps; `_evidence/trackC-*.txt`; this report.

Shared files patched (small, not reformatted):
- `app/Providers/OrgProfileServiceProvider.php` binds `AddressPlaces` to `GeoAddressPlaces`.
- `app/Domain/Audit/Catalogue/Organization.php` three sister events.
- `app/Http/Controllers/Api/Organization/OrganizationProfileController.php` `show` (adds `registered_address_parts`, `logo_url` per sister) and `save` (six parts, in-place sisters). Nothing else.

### Front end (g2gv0)
Created:
- `components/domain/organization/organization-profile-model.ts` pure helpers (readAddress, addressText, readPhone, phoneProblem, postalCodeProblem, profileSavePayload, resolvePlace, sister form helpers).
- `registered-address-fields.tsx` six address boxes; `phone-number-field.tsx` code + digits; `sister-company-dialog.tsx` add/edit dialog with logo picker; `sister-company-card.tsx` card with named Edit/Remove icon buttons.
- `lib/organization/organization-profile-model.test.ts` (41 tests), `lib/organization/organization-information-screen.test.tsx` (24 tests).
Changed:
- `components/domain/organization/organization-information.tsx` rewritten: no `splitAddress`, no full-list resend, no structure preview, real notices.
- `components/domain/organization/organization-information-edit-panel.tsx` targeted edits: one Save + Cancel, new address/phone fields, validation that blocks Save, server refusal shown on the form, three no-effect boxes removed, logo picker is a label around the file box.
- `lib/organization/organization-information-custom-fields.test.tsx` the pinned test now pins the single `Save` button (see section 5).
Unchanged but in my list: `organization-profile-tabs.tsx` (read only; its Structure tab still renders, tested).
No scratch file remains in g2gv0 (**verified**: `git status` shows none).

## 3. Commands run and outcome (all **verified** unless marked)

Back end:
- `php -l` on every file above: no syntax errors (`trackC-lint-pint.txt`).
- `vendor/bin/pint --test` on my files: `{"tool":"pint","result":"passed"}`. The two shared files fail pint the same way with and without my patch (controller: `concat_space, not_operator_with_successor_space`; catalogue: `no_blank_lines_after_phpdoc`): pre-existing, not reformatted.
- `php vendor/bin/phpunit tests/Feature/OrgProfile --testdox`: `OK, but there were issues! Tests: 122, Assertions: 904, Deprecations: 2.` (the 2 are PHP 8.5 deprecations from `config/database.php`, pre-existing). (`trackC-backend-tests.txt`)
- `php vendor/bin/phpunit tests/Feature/OrgProfile/OrgProfileMariaDb101SafetyTest.php`: `OK (4 tests, 10 assertions)`. The wider `--filter MariaDb101SafetyTest` now matches other tracks' classes too: `Tests: 43, Assertions: 1564, Deprecations: 2, PHPUnit Deprecations: 22` (the 22 are not from my classes: my directory run shows none). (`trackC-mariadb101-safety.txt`)
- `php vendor/bin/phpunit tests/Unit/Audit`: `Tests: 107, Assertions: 2201, Failures: 1`. The one failure is `AuditScopeTest::test_every_change_route_of_the_application_lands_in_a_known_audit_module`, caused by Track A's `EmployeeRecord\EmergencyContactController` (module key `employee-record` not in `config/audit.php`). Not mine (OM-040). (`trackC-audit-unit.txt`)
- Route diff (earlier run, no route file changed since): before 3151, after 3166; ADDED 15 (my 3 + Track A's 12), REMOVED 0, MIDDLEWARE CHANGED 0, UNEXPECTED NEW 0. The `logo_url` addition adds no route (**read**).
- Back-end mutation proofs: 19 mutants, 19 CAUGHT, 0 NOT CAUGHT, each file restored byte for byte (md5). (`trackC-mutation-proofs.txt`)
- Scratch MariaDB 10.11.19 rehearsals of the migrations (`trackC-address-migration-scratch.txt`, `sidebar/rehearsal-0*.txt`): address migration `--pretend`, real run, repeat no-op, rollback dropping only the six columns; sidebar migration refuses without `ORG_SIDEBAR_ACCEPT_REVEALS=1` (exit 1), with it moved 11 rows, verify PASS, served-menu oracle 28/28 identical, rollback dump IDENTICAL to the original; clean path (no flags) DONE, verify PASS, oracle PASS, rollback IDENTICAL. Scratch stand-in tables dropped afterwards.

Front end (g2gv0):
- `npx eslint` on all 11 files (8 components/model, 3 tests): exit 0, no findings. (`trackC-frontend-eslint.txt`)
- `npx tsc --noEmit`: 14 errors, identical by file:line:column:code to `baseline-tsc-2026-12-23.txt`; 0 new; 0 in `components/domain/organization` or `lib/organization`. (`trackC-frontend-tsc.txt`)
- `node --import tsx --test`: model test `tests 41, pass 41, fail 0`; screen test `tests 24, pass 24, fail 0`; pinned custom-fields test `tests 1, pass 1, fail 0`; sanity: `lib/geo/geo-place-picker.test.tsx` 17/17, `geo-source-scan.test.ts` 11/11, `geo-model.test.ts` 28/28, `geo-service.test.ts` 8/8. (`trackC-frontend-tests.txt`)
- `node scripts/dead-controls.mjs`: default scan (talent/competency only) unchanged from the baseline, the same 2 findings in 139 files (`cm-assessment-workspace.tsx:622`, `cm-candidate-assessments.tsx:512`); `--self-test` passed; run on my 7 component files by name: `No dead controls. 7 files scanned.` Before my last change it flagged `organization-information-edit-panel.tsx:293` (a Button wrapping the logo file box, present at HEAD as well); fixed by drawing the picker as a label (section 5). (`trackC-frontend-dead-controls.txt`)
- Front-end mutation proofs: 19 mutants, 19 CAUGHT, 0 not caught (old positional address split, `sister_companies` back in the payload, line 2 dropped, India postal rule removed, place lookup off, own "+91" not stripped, empty phone/e-mail as lone icon, Edit button with no effect, remove without asking, server reason hidden, remove-logo flag never sent, card never draws the logo, wrong button name in the sentence, Add offered before a profile exists, second "Save Draft" button, refused Save shows nothing, file box back inside a button). One mutant ("Add offered before profile") was caught by the test file crashing after 4 tests rather than by a named assertion. (`trackC-frontend-mutation-proofs.txt`)
- Real old behaviour reproduced: the old `splitAddress` run on `'Shop 4, Sunrise Complex, Adajan Patiya, Surat, Gujarat'` gave `line1 Shop 4, line2 Sunrise Complex, city Adajan Patiya, state Surat, postal Gujarat` (the screenshot's shift). (`trackC-frontend-old-split-address.txt`)

## 4. What I could not verify

- Real data: live/dev addresses, phones, sister rows, and logo files were not read. How many saved addresses the parser reads cleanly on live is unknown. (**unverified**)
- The real sidebar rows on dev/live: the rehearsal used a stub built from the repo and the served-menu oracle (`displaySidebarMenu`). Role rights on live may differ (OM-036). (**unverified**)
- Logo addresses: `Storage::disk('digitalocean')->url()` was only exercised against `Storage::fake`; the live disk's URL form is **inferred** from the existing `logoUrl()` in the same controller (same disk and folder).
- No browser was opened (no screenshots, as instructed): layout and focus ring of the label-style logo picker are **inferred** from the classes and DOM tests, not seen.
- The MariaDB 10.1 (live) behaviour is covered by the static safety test and by running on 10.11 strict; it was never run on 10.1. (**unverified**)

## 5. Departures from the contract / brief, and why

1. **Pinned test `organization-information-custom-fields.test.tsx` changed on purpose.** The edit panel had two buttons, "Save Draft" and "Save & Publish", that ran the same function (nothing was ever kept as a draft). Contract 0.7 says a control with no effect is removed, so the panel now has one `Save` (and `Cancel`). The test now finds the button named `Save`, asserts it is the only button starting with "Save", and clicks it; the rest of the test (required custom field blocks the save, filled answer is sent) is unchanged. Result: `ℹ tests 1 / ℹ pass 1 / ℹ fail 0`. (Track B's run that saw "Save Draft is drawn" failing was made before this edit of the test landed or against the old test text; it passes now.)
2. **Removed three edit-panel boxes with no effect:** Company code, Company description, Alternate phone (the server stores none of them: `org_details` has no description or second phone, and company code was the same value as the registration number). Documented in a comment.
3. **Country select starts blank**, not defaulted: the server has no stored country for old rows, and an invented default would be wrong for non-Indian companies.
4. **Edit panel props changed (additive):** `dialCodes`, `saving`, `saveError`; `onSave` now also carries `phoneCountryCode`; `phone` is digits only and `country` is a two-letter code. Only `organization-information.tsx` uses the panel (**read**).
5. **Profile read:** `registered_address_parts` is returned both in `data` and inside `data.profile`, because the screen's service passes only `data.profile` on. `sister_companies` rows now also carry `logo_url`; the stored `logo` is still the bare file name. The `SisterCompanyController` item has the same shape (`row + logo_url`).
6. **Sister routes beyond the contract text:** logo validation (jpg, jpeg, png, webp, gif, 5 MB; SVG excluded), cleaned file names, 409 when the organisation has no profile row yet, 422 envelope `{status:0, message, errors}`.
7. **Probe "other tenant answers 404" on POST add:** add has no row id to probe. Tested instead that a `sub_institute_id` in body/query is ignored and that a person of an organisation without a profile gets 409.
8. **Old whole-list save** (`sister_companies` in `POST api/organization/profile`) is kept for old clients but now changes rows in place, matched by legal name (case/space ignored), keeps every column the list does not carry, and no longer consults `dependencies()` (which lists nothing today).
9. **Old-client text-only save:** the six columns are kept if the text is unchanged, else set to null, so parts never disagree with the text; the show path ignores columns that no longer join to the stored text.
10. **Sidebar migration extras:** before-image written first (dir overridable by `ORG_SIDEBAR_IMAGE_DIR`), refuses when a role would newly see a page unless `ORG_SIDEBAR_ACCEPT_REVEALS=1`, refuses when a role would lose an entry, folders kept and moved to the end (sort 900+, icon null), verification inside the transaction, `--pretend`-aware.
11. **Label-style logo picker** in the edit panel and the sister dialog (a `label` around the file box instead of a `Button` around it): one tab stop, no interactive content inside a button, focus ring via `has-[:focus-visible]`. Not in the brief; done because the old pattern gave keyboard users a button that did nothing.
12. The profile view's address card now shows six parts instead of "Full address" plus four cells; the "profile not complete" banner is one line; sentence case and the ledger rules applied on the touched screens.

## 6. Findings (OM numbers continue after OM-033; other tracks may have used the same numbers in parallel, the integrator should renumber)

- **OM-034 (high, for the integrator).** CONTRACT 10's premise is wrong for the emptied folders: in `displaySidebarMenu`/`buildMenuTree` a node with no child rows is served as a page, so the three folder rows would appear as dead entries. I kept the folders (sort 900+, icon null, status and rights unchanged) so nothing is lost, but they still render. A fold in `hooks/use-sidebar-navigation.ts` (outside my list) is needed to hide them; the brief's "front end needs no change for the menu" is inaccurate. (**read**, and the served-menu oracle in the rehearsal confirms the served shape: **verified**)
- **OM-035 (medium).** Process Builder's `ScopeCatalog` reads level-2 rows as sub-modules, so the folders must stay; flattening them would give 11 sub-modules instead of 3. (**read**)
- **OM-036 (medium).** Flattening can newly show a page to a role that holds View on the page and the module but not on its folder. The migration refuses unless `ORG_SIDEBAR_ACCEPT_REVEALS=1`; the real roles on live are **unverified**. Apply last, only on the owner's word, one host at a time, always with `--path` (and `--pretend` first); never plain `php artisan migrate`.
- **OM-037 (low).** `ApiError` in the front-end client drops the response `data`, so the names in a 409 reach the screen only through `message`. The server therefore puts them in the sentence. (**read**)
- **OM-038 (low).** `services/organization/index.ts` does not type `registered_address_parts`; I used a local type extension in `organization-profile-model.ts`. A one-line type change there is needed to remove it (outside my list).
- **OM-039 (pre-existing, medium).** The profile `show` exposes tax numbers (GSTIN, PAN) to any signed-in person of the organisation (E2). Not changed.
- **OM-040 (Track A, blocks a green audit test).** `config/audit.php` lacks the module key `employee-record`, which fails `AuditScopeTest` (section 3). (**verified**)
- **OM-041 (pre-existing, low).** `config/database.php` raises two PHP 8.5 deprecations in every test run; the repo as a whole is not pint-clean.
- **OM-042 (pre-existing, low).** The old edit-panel logo control was a focusable Button with a file box inside it (invalid nesting, a dead tab stop); `scripts/dead-controls.mjs` only scans talent and competency folders, so it never saw it. Fixed in my two files; other screens with the same pattern were not searched.
- **OM-043 (info).** After the session restart every working file in g2gv0 became CRLF (`core.autocrlf=true`, no `.gitattributes` there); `git diff` is clean of line-ending noise (e.g. the edit panel shows 149 insertions, 110 deletions, real changes only). hp_erp files are LF. Nothing for me to fix; mentioned because it broke my multi-line mutation patterns once (script fixed).
- **OM-044 (low).** `docs/client-presentation` quotes old labels and line numbers of this screen; stale, not mine.

## 7. Needs files outside my list (not edited)

`hooks/use-sidebar-navigation.ts` (fold of emptied folders), `config/audit.php` (Track A key), `services/organization/index.ts` (type of `registered_address_parts`), `services/organization/employee-record.ts` (left unchanged; my screen only uses `sisterCompanies.{add,update,remove}` and `options`).
