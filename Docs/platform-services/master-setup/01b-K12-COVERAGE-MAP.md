# K12 Master Setup -> our Master Setup: a coverage map (21 Dec 2026)

Source: explorer report `_evidence/explorers/01-k12-master-setup-reference.md` (agent-read; the file:line cites inside it were not all re-opened by me). The two K12 projects are `C:/Users/MILAN/Downloads/next_lms_erp` (Laravel) and `C:/Users/MILAN/Downloads/lms_k12` (Next.js).

## What "Master Setup" is in K12

A **navigation category** (one of ten fixed tabs per module: onboarding, process-builder, master-setup, operations, reports ...), whose members are existing menu rows typed `MASTER`. Visibility is applied once on the server (menu status, tenant list, group or individual right) and a profile can hide a tab (`module_category_rights`). The settings behind it are **one table per screen** (`fees_config_master`, `grade_master_data`, `inventory_master_setup`, `master_setup_select` ...), with no typed store, no effective dates and no history beyond a generic audit log.

## What we borrowed, and what we did not

| K12 idea | Ours |
|---|---|
| Navigation held as data; a module's own slice | Same idea, simpler: ONE page and ONE API; `?module=` filters it (central page = nine-grid, module slice = down-arrow strip). Registry in code, not rows |
| Server-side visibility, applied once; per-role tab hide | `MasterSetupRights` re-asks per area after the route gate; Role & Permissions holds the rows; an area nobody may open is invisible |
| Auto-discovery of unmapped menus | **Not borrowed**: an area appears only when it is declared AND every reader it names exists ("whole or absent") |
| Onboarding derives "master setup done" from a proof table | Borrowed in spirit: the status chip is derived (Not set up / Scheduled / Customised / Live), never stored by hand |
| Generic append-only audit log with old and new values | Same, through the existing `Audit::event()`; the change is written as the policy's own sentences |
| Global template + tenant override for field config (`master_fields`, `master_fields_institute`) | Already built in Field Settings (offered fields, per-organisation on/off): a HUB link, not copied |
| One table per setting; wide rows keyed by tenant + year; settings the calculation ignores (late fee master commented out; `carry_forward`; approval workflow rows) | **Rejected, and the reason Master Setup exists**: one version table; every setting names its reader; a test fails if a setting has none |
| No effective dates, year as the only dimension | Effective-dated, append-only versions; scope levels (organisation, department, category, person) |
| Leave tables without a tenant column (188 of 827 K12 tables) | Every new table has a tenant column in every index; foreign ids refused as "not found" |

## Section by section

| K12 Master Setup section | Ours | Why |
|---|---|---|
| **HRMS masters:** Leave Type Master | HUB: Leave types and holidays (existing Leave Configuration), with the new Leave policy next to it | It already has a good editor; the policy is the part that was missing (accrual, carry-forward, runs-out) |
| HRMS: Payroll Type (pay heads) | HUB (existing payroll heads screen) | Pay heads are structure, not policy; statutory rules are deferred (MS-015) |
| HRMS: Designation | B14 (grade and designation master) | Needed by "notice by grade" and "probation by grade" |
| HRMS: Import Leave, Bio Matrix | Not applicable | Data import and a device mapping: tools, not policy; the legacy import is broken (MS-050) |
| **Fees masters** (late fee, bank, fee heads, break-off, circular, receipt book, config, additional mapping, new title, update break-off): 10 items | Not applicable | School fee collection; this product has no fee module. The nearest policies are CRM quote / invoice terms (MSR-111..113) and numbering series (B7), already in the Stage B list |
| **Inventory masters** (master setups, item categories and sub-categories, items, taxes, vendors) | Not applicable | No inventory module. Taxes -> CRM tax rates (Field Settings hub) and tax mode (B11); vendors were removed from the product on 26 Nov |
| **Teach / Learn masters** (LMS Global Mapping, Leader Board Master) | B4 learning defaults, partly | Pass mark, attempts, reminder windows, certificate defaults, the streak goal; "global mapping" is a school class mapping: not applicable |
| **Grade master** (`grade_master_data`: title, break-off, grade point, per year) | B3 capability scale and bands; B5 performance rating scale | The same shape (named bands with cut-offs) used for people, not pupils |
| `master_setup_select` (editable dropdown lists: type, field name, value) | B13 shared lists through Field Settings picklists | Field Settings already owns picklists; one editor |
| Exam / result configuration | Not applicable | Education only |
| Module category bar: ten fixed categories incl. Workflow, Scheduler, Audit Trail, Knowledge Graph | Not applicable | These are our own Platform Services entries already (Workflows, Schedules, Audit Log) |

## What K12 teaches us to watch for (found in its own audits)

- Leave was configured but **not enforced**: the carry-forward flag, the approval-workflow rows and the role permissions are stored and never read (our `carry_forward` has the same history). Our answer: a setting with no reader cannot be added.
- Master data **ignored by the calculation** (the late-fee master is commented out of the collection code). Our answer: the flip-and-observe test per setting.
- A route (`/api/master-menu-rights`) once had **no authentication** per K12's own journey doc, and the numeric menu ids were hard-coded in several places. Our answer: rights by access link, never by id; token-only identity.
- Keys and dates stored as text (`hrms_leave_allocation.employee_id`, `year` as `text(15)` in K12). Ours are typed and tenant-scoped.
