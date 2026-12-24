# Evidence so far (23 Dec 2026)

Where each fact comes from: **verified** = I read the line or ran the command myself. **agent-read** = an agent read it and I have not re-checked it. **inferred** = from a comment, a name or an absence. **unverified** = needs the database or a running app.

**No database and no `.env` on this PC.** Every row count below is quoted from a code comment and is inferred at best. The failing-request evidence and the no-op save diff (plan step 1b) need the owner's read-only dev login, which has been asked for and not yet given.

Full detail: `_evidence/E2-backend-crosswalk.md` (back end, 348 lines), `_evidence/E1-drawer-inventory.md` (front end, written by the drawer agent), `_evidence/label-census.txt`.

## What I re-checked myself in the source

| Claim of the back-end agent | Result |
|---|---|
| The legacy edit endpoint the drawer calls crashes for an employee with no job role: `tbluserController.php:1346` reads `$assignedJobrole->jobrole` outside the `if (isset($assignedJobrole))` that closes near line 1322 | **verified** (read lines 1135-1140 and 1318-1350) |
| The directory save drops any key outside `WRITABLE` and still answers 200 | **verified** (`writableFrom`, `EmployeeDirectoryController.php:1836-1858`: loops over `WRITABLE` only) |
| Every save of the Organisation Profile deletes and re-inserts the sister companies, and a sister's logo is saved only when a new file is sent, so a normal save wipes the logos | **verified** (`OrganizationProfileController.php:326-353`, `storeLogo :393-405`). This matches the screenshot: the two sister cards show initials, not logos. |
| Not one design skill installed with a script, hook or `allowed-tools` line; the Vercel file equals the pinned hash | **verified** (re-ran the hash and a file scan) |

## The nine premises

| # | Premise | Verdict | Evidence |
|---|---|---|---|
| A1 | Sales geography has Country, State, City, PIN | **Partly.** State, city and zone exist as global tables. Country is a file list (250 countries, no dial codes), open to admin, hr and manager only. **No PIN data anywhere.** `tbluser` has no country column. | E2 section 1 (agent-read, with file and line) |
| A2 | Emergency contact not implemented properly | **True.** No table or column. The only trace is the tenant custom field "Emergency Contact Number" (screenshot, note 6). | E2 section 3 |
| A3 | Reporting method and manager are connected | **Partly.** The manager is read by leave, expense, travel, offboarding, team scope and others. **The method has no reader and no list.** The manager picker lists only active people (the plan said the opposite). The comment "written by nothing" is stale: two writers exist. | E2 section 4 |
| A4 | Job role, critical work function, responsibility, task | **Partly.** Responsibility is one free-text column on the job role. Critical work function and task are plain text on the task row. No foreign keys. The "0 of 91,539" fill figure is contradicted by a later comment (id on 85,173; name only on 6,364); both are inferred. | E2 section 9.2 |
| A5 | Level of Responsibility | **Mostly true, and worse.** The table has about 112 rows (one per attribute), not 7. A person's level is stored as a row id in `subject_ids`. The API hides the row ids. The create, update and delete routes exist but their controller has only `index`. Nothing in the capability code reads the level. | E2 section 9.1 |
| A6 | Upload Documents already uses the Document Library | **True, with four gaps:** the typed title is ignored (the file name is used); the list shows the Library's index copies of LMS and competency certificates; the routes are HR-only while the Library lets other elevated roles read; the legacy upload still writes a frozen table. | E2 section 6 |
| A7 | Certificates tab reads only `lms_certificates` | **True in every part:** tenant-filtered (NULL-tenant rows lost), credentials never queried, a manager or auditor silently gets only their own. | E2 section 7 |
| A8 | Competencies and Capability Progress overlap | **Partly.** The shared walk is real. The Competency tab's endpoint (`kasba-rating`) does not call the roll-up; the disagreement is between `capability-progress` and the gap report. | E2 section 9.3 |
| A9 | Design skills | **Done.** Unslop, Vercel web-design-guidelines and impeccable installed from pinned commits, text only. Upstream moved on for all three; nothing unsafe; staying pinned. | `_evidence/design-skills-install.md` (verified) |

## Findings the plan did not have (the build must deal with each)

1. The drawer still calls the crashing legacy edit endpoint. Four tabs depend on it.
2. `GET /api/employees-management/{id}` needs only a valid token and returns address, mobile, birth date and bank names with no redaction. The list redacts; the single read does not. Adding emergency contacts to it before fixing that would make it worse.
3. The directory save and the reporting-line screen both write the manager but emit different audit events, so a manager change made in the drawer never reaches the graph projection.
4. History has five sources, not one: audit events, department transfers, designation changes (`org_designation`), reporting-line events and shift events. A department move through the save appears twice.
5. The audit classifier stores `address`, `pincode`, `city`, `state` and `birthdate` **in full** unless the catalogue says "changed only". Address edits are not recorded at all today.
6. Master Setup cannot hold the emergency-contact relationship list (it is a policy store, every setting needs a named reader). The choice is a fixed list in code or a small lookup table.
7. Every sister-company logo is wiped on every profile save.
8. The Organisation Profile "Registered address" is one comma-joined string that is split back by position (`organization-information.tsx` `splitAddress`); a comma inside a line, or a blank line 2, shifts every later field. This is the State "Surat" and Postal code "Gujarat" the reviewer's screenshot shows.
9. Other places that read the same address string: Onboarding proof, the offer letter's company address, the AI organisation source. A structured fix must keep writing the joined string.

## Not verified (needs the database or a running app)

Row counts of every kind; the current Organisation rows of the sidebar on dev and live and whether the 22 Dec retire migration has run on each; whether `geo:import` has been run on live; which `reporting_method` words are stored; the no-op save diff; every failing request of plan step 1b.
