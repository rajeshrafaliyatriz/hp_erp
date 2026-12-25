# Track C3 (W11, "Products & Projects" tab): handover at the safe stop, 25 Dec 2026 about 18:41

Written when the coordinator asked everybody to stop. Nothing is committed, staged or pushed by me. No real database host was touched (PHPUnit sqlite only). Nothing sent any message.
Tags: verified = I ran it and saw it; read in source = read in the code only; inferred = reasoned, not run.

## (a) What is done, partly done, not started

| Part of W11 | State |
|---|---|
| Delivery-project unlink guard, Organization side (`CrmOrganizationController::unlinkProject`, 422 with a sentence, nothing written) | DONE, verified. `UnlinkDeliveryProjectTest` 7 tests / 106 assertions green. Mutations: 4 of 4 killed. |
| Delivery-project unlink guard, Opportunity side (new route) | DONE, verified. `UnlinkOpportunityProjectTest` 15 / 282 green. Mutations killed: guard removed, tenant filter, deleted filter, table guard, not-linked check, writes-the-organization-too. |
| Three new opportunity routes `GET opportunities/{id}/projects/options`, `POST opportunities/{id}/projects`, `DELETE opportunities/{id}/projects/{projectId}` (`platformright:/module/crm/sales/opportunities,view|edit`) + methods in `CrmOpportunityController` + audit declarations/catalogue | DONE, verified. Rules: same tenant, not archived, not held by another (live) opportunity, project's organization null or equal to the deal's, writes only `crm_opportunity_id`/`updated_by`/`updated_at`, replay answers `replayed:true`, UPDATE is guarded against a concurrent change. New tests: Options 13/232, Link 23/451, Unlink 15/282, Audit 5/120, ListUnchanged (golden of the existing `GET opportunities/{id}/projects`) 3/53. |
| Backend mutation proofs | PARTLY. 17 of 36 run, ALL 17 KILLED (log: `mutations-be-PARTIAL-17-of-36.txt`). Mutation 18 (`be-opp-link-update-guard-on-the-organization-removed`) was running when I stopped the runner: result UNKNOWN. 19 NOT RUN (labels in section "Remaining"). |
| Organization page: one "Products & Projects" tab (id stays `products`), no `projects` tab, "Other projects" section in the PAGE (also with no products, also when products cannot be read), delivery projects excluded, `?tab=projects` maps to `products`, helper `openTab` updated, Tickets tab of C1 kept | DONE, verified. `org-projects-link.test.tsx` 20 tests (13 old unchanged + 7 new) and `detail-tabs.test.ts` 8 (6 old + 2 new): 28 pass. tsc/eslint clean on these files. |
| Frontend mutation proofs (alias, exclusion, "no flash" gating, label) | NOT STARTED. |
| Opportunity page: one "Products & Projects" tab = Sub-products section + "Projects" section (`CrmProjectsTab` with link/unlink, rights from the Opportunities row `can_edit`, delivery rows marked "Delivery project" with no Unlink) | PARTLY. Page code is written, tsc clean, eslint clean, but it has NEVER been run in the fake DOM since the edit (inferred to work, unverified). |
| Tests for the Opportunity page | NOT STARTED, and 4 existing test files are now STALE (they will fail until edited, see "Remaining"). |
| Docblock of `crm-projects-tab.tsx` (said a project belongs to an organization only) | DONE. The test `opportunity-projects-tab.test.tsx` that said the same is NOT updated. |

## (b) Files added, changed, deleted (mine only)

hp_erp, ADDED:
- `tests/Feature/OpportunityProjects/OpportunityProjectsWorld.php` (trait, not a test)
- `tests/Feature/OpportunityProjects/OpportunityProjectOptionsTest.php`
- `tests/Feature/OpportunityProjects/LinkOpportunityProjectTest.php`
- `tests/Feature/OpportunityProjects/UnlinkOpportunityProjectTest.php`
- `tests/Feature/OpportunityProjects/OpportunityProjectAuditTest.php`
- `tests/Feature/OpportunityProjects/OpportunityProjectsListUnchangedTest.php`
- `tests/Feature/OrganizationProjects/UnlinkDeliveryProjectTest.php`
- `Docs/agentic-crm/_evidence/chain-c3-2026-12-25/` (this folder: evidence + `tools/` with the mutation runner)

hp_erp, CHANGED (additive only, no line removed):
- `app/Http/Controllers/Api/Crm/CrmOrganizationController.php` (+16: guard in `unlinkProject`, private `isDeliveryProject`, docblock)
- `app/Http/Controllers/Api/Crm/CrmOpportunityController.php` (+233: `projectOptions`, `linkProject`, `unlinkProject`, private `isDeliveryProject`, `tenantProject`, `organizationRow`, `projectLinkRow`, `alreadyLinkedAnswer`, `handToAuditFloor`; inserted before `commentsTable()`; Track A's lines untouched)
- `app/Domain/Audit/Routes/Crm.php` (+4: two declarations and their comment)
- `app/Domain/Audit/Catalogue/Crm.php` (+3: types `crm.opportunity.project_linked`, `crm.opportunity.project_unlinked`)
- `routes/api.php` (shared, +5 lines)
- `tests/Feature/OrganizationProjects/OrganizationProjectsWorld.php` (+36: imports, `createCustomerProductsTable`, `customerProduct`, `tearDownOrganizationProjectsWorld`)

g2gv0, ADDED: none.

g2gv0, CHANGED:
- `components/domain/crm/crm-projects-tab.tsx` (prop `owner: {kind, id}` replaces `organizationId`; new prop `deliveryProjectIds`; docblock; `ProjectOwner` type; `other_organization` on the option type)
- `components/domain/crm/crm-project-link-picker.tsx` (takes `owner`; exported `projectCalls(kind)` picks the organization's or the deal's calls; new option state `elsewhere` = "Belongs to <organization>")
- `components/domain/crm/organization-detail-page.tsx` (tab merge; keeps C1's Tickets tab, `ticketRights`, `ticketsFilter`, the `OpenProductTicketsContext.Provider` and `setTicketsFilter(null)` in the tab click)
- `components/domain/crm/opportunity-detail-page.tsx` (tab merge; keeps Track A's `OpportunitySourceFields`)
- `components/domain/customer-products/organization-products-tab.tsx` (optional prop `onProducts`, +11 lines)
- `lib/org-accounts/detail-tabs.ts` (label, `projects` tab removed, alias) and `lib/org-accounts/detail-tabs.test.ts`
- `lib/crm/org-projects-kit.ts` (customer-products fake, `search` option, `openTab` clicks `products`) and `lib/crm/org-projects-link.test.tsx` (+7 tests)
- `services/crm/index.ts` (shared, +15 lines)

Deleted: none. `types/crm.ts`: NOT touched (`LinkedProjectOption` lives in `crm-projects-tab.tsx`).

## (c) Shared-file edits and where the baseline copies are

Baseline copies (byte for byte, taken BEFORE my first edit; unchanged since): `C:\Users\MILAN\AppData\Local\Temp\claude\c--Users-MILAN-Downloads-hp-erp\3e74afa1-f290-4cab-8754-5a548eebbe41\scratchpad\c3\baseline\hp_erp\...` and `...\baseline\g2gv0\...` (same relative paths). `diff <baseline copy> <file>` is exactly my hunk, with ONE exception:
- `routes/api.php`: the Talent session edited this file between my first copy and my edit, so that first copy is stale. Use `...\baseline\hp_erp\routes\api.php.just-before-my-edit` (the file as it was at the moment of my edit, minus my 5 lines): `diff` against it gives exactly +5 / -0. My lines: after the existing line `Route::get('opportunities/{id}/projects', [$crmOpportunity, 'projects'])->whereNumber('id')->middleware("platformright:{$oppLink},view");` (now about line 4587) I added 2 comment lines and 3 routes (`projects/options` GET view, `projects` POST edit, `projects/{projectId}` DELETE edit). Edited with the Edit tool, single-line anchor.
- `services/crm/index.ts`: anchor = the line `apiClient.delete<{ status: number; message: string; data: { id: number | string } }>(`/crm/organizations/${id}/projects/${projectId}`, baseParams(context)),`; after it I added a comment block and `getOpportunityProjectOptions`, `linkOpportunityProject`, `unlinkOpportunityProject`.
- `app/Domain/Audit/Routes/Crm.php`: after the line `'DELETE api/crm/opportunities/{id}/products/{rowId}' => ...product_removed'],`. `app/Domain/Audit/Catalogue/Crm.php`: after the line `'crm.opportunity.product_removed' => ...`.
- `lib/org-accounts/detail-tabs.ts`: C1's `tickets` tab is kept.

## (d) Test commands and last results (all run on 25 Dec 2026 between 18:00 and 18:41)

Backend, one file per call: `bash D:/g2g-wpa1-work/phpunit-lock.sh <file>`
- New: OpportunityProjectOptionsTest OK (13 tests, 232 assertions); LinkOpportunityProjectTest OK (23, 451); UnlinkOpportunityProjectTest OK (15, 282); OpportunityProjectAuditTest OK (5, 120); OpportunityProjectsListUnchangedTest OK (3, 53); OrganizationProjects/UnlinkDeliveryProjectTest OK (7, 106).
- Edited-neighbour counts before = after (identical): UnlinkProjectTest 6/104, ProjectLinkAuditTest 5/107, ProjectsListUnchangedTest 3/47, ProjectLinkRightsTest 6/99, ProjectTenantIsolationTest 6/105, Unit/Audit/AuditRouteDeclarationTest 25/100. Other neighbours after: CrmFullLifecycleGoldenPathTest 1/59, CrmOrganizationPeopleIncludeTest 11/144, OpportunityWonTest 19/123, OpportunityLinkBackfillTest 12/88.
- `php -l` clean on all 13 PHP files I changed or added (re-run at the stop).
- NOT re-run after the runner was stopped: I did not repeat the six new backend files; instead both controllers were restored from the scratchpad copies and compared with `cmp` (identical; all saved copies of each target were byte-identical to each other), and the audit/route lines were read back.

Frontend, from `C:\Users\MILAN\Downloads\g2gv0`: `node --import tsx --test <files>`
- `lib/crm/org-projects-link.test.tsx` + `lib/org-accounts/detail-tabs.test.ts`: 28 tests, 28 pass (before: 13 + 6).
- `lib/task/project-design-rules.test.ts` + `lib/crm/organization-tickets-tab.test.tsx`: 23 pass (13 + 10, same as before my edits).
- `node node_modules/typescript/bin/tsc --noEmit -p .`: 27 error lines at the start, 21 at the end; none in any file I touched (the 6 that went away are another session's `hiring-team-panel.tsx`). Files: `tsc-start.txt`, `tsc-end.txt`.
- `node node_modules/eslint/bin/eslint.js` on my 10 touched frontend files: exit 0, no output.

## (e) Known broken or unverified

- STALE TESTS (they fail until edited; inferred, not run): `lib/opportunities/opportunity-detail.test.tsx` (the list `TABS_AS_ALWAYS` must become `Details, AI Deal Coach & MEDDPICC, Contacts, Products & Projects, Quotes, Stage History, Schedule, Comments, Documents, Emails`); `lib/opportunities/opportunity-projects-tab.test.tsx` (clicks the old "Projects" tab and asserts there is no Link/Unlink: needs a rewrite); `lib/crm/opportunity-suggested-value.test.tsx` line 33 (`withText('Sub-products')` must click `Products & Projects`); `lib/product-picker/consumer-forms.test.tsx` lines 59 and 81 (same click; this file is NOT in the brief's list but the rename breaks it).
- The Opportunity page code has not been executed since the edit.
- Mutation 18 result unknown; mutations 19-36 not run; no frontend mutation proofs.
- Everything ran on sqlite only. The new SQL (`CASE WHEN ... NOT (org.id IS NOT NULL AND org.id <> ?)`, left joins, `Schema::hasTable`) is standard and was read against MariaDB 10.1 rules but NOT run on MariaDB.
- No browser check. No Gujarati/other wording review of the sentences.

## Design decisions and deviations from the brief (and why)

1. Extra rule (not in the brief): linking a delivery project that is not already on this deal is refused (422). Without it a person could link one and then never unlink it (the guard refuses). One block in `linkProject` plus one test; remove both to drop it.
2. The delivery projects of a deal are found with `customerProductsService.list({organizationId: deal.organizationId})` because `GET crm/customer-products` has no opportunity filter (not my file). A 403 or any failure gives an empty set: no markers, no error text; the server still refuses the unlink.
3. `OrganizationProductsTab` got an optional `onProducts` callback so the page learns the delivery projects with ONE request; "Other projects" draws nothing until the products have answered (no flash of delivery rows with an Unlink).
4. Both controllers guard with `Schema::hasTable('crm_customer_products')`, so a host without that table behaves as before (the older organization tests run without the table).
5. Options of a deal carry `other_organization` (null or `{id,name}`); the organization options answer is unchanged. `GET organizations/{id}/projects` and `GET opportunities/{id}/projects` are unchanged (golden tests).
6. Project ids are compared as strings in the page and the tab (`String(project.id)`): the existing test server sends numbers; the real server sends strings.

## Remaining, in this order

1. Edit the 4 stale test files above (one-line label changes in three of them; rewrite `opportunity-projects-tab.test.tsx`).
2. Write the Opportunity tests (model them on `lib/crm/org-projects-kit.ts`): tab name and both sections; Link/Unlink only with `can_edit` on the Opportunities row (an Organizations editor gets none, a viewer gets none); POST/DELETE addresses and `project_id` as a number; the picker shows "Linked to <deal>" and "Belongs to <organization>" and cannot choose them; delivery rows from `customer-products` say "Delivery project" and have no Unlink; 403 on customer-products gives no marker and no error; no customer-products call when the deal has no organization.
3. Frontend mutation proofs: `?tab=projects` alias in `detail-tabs.ts`; the `otherProjects` filter and the `products === undefined` gating in `organization-detail-page.tsx`; `delivers()` in `crm-projects-tab.tsx`; the Opportunities-row rights; `elsewhere` in the picker. Runner: `tools/mutate.py` (it saves a copy outside the repo, restores in `finally`, runs `node --import tsx --test`; set `"runner": "node"` in the spec; it converts line endings for the CRLF frontend files).
4. Run the 19 backend mutations not run. FIRST copy `tools/mutate.py` and `tools/build_spec_be.py` to a folder OUTSIDE both repo trees (the runner keeps its pre-mutation copies in a `mutation/` folder next to itself, and those must never be inside a repo). From that folder: `python -I build_spec_be.py spec_rest.json be-opp-link-update-guard-on-the-organization be-opp-link-archived be-opp-project-lookup-unscoped be-opp-link-writes-the-organization-too be-opp-audit-fact-link be-opp-options be-audit- be-route-` then `python -I mutate.py spec_rest.json <output file>`. The runner proves each test file green first, restores each file in `finally`, and `routes/api.php` is restored by undoing only the replaced text so another session's concurrent edits are never overwritten. Do not run it while another session needs those files. Never kill it mid-run: if it must stop, restore each target from the newest `mutation/<label>.orig` of that target and `cmp` (that is what I did at this stop).
5. Re-run `tsc` and eslint once at the end; update `Docs/agentic-crm/00-PROGRESS.md`; the caller commits (backend first).
6. No database step: W11 is code only (no migration, no data change).
