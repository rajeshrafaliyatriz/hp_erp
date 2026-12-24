# Future Varsity employee onboarding into db3 - 14 Dec 2026

Evidence for DB-CHANGELOG row 111b. **No personal data in this folder** (the Excel report, the source data, the scripts and the rollback data with before-images are in the owner's own folder `Downloads\futur vercity emplooyees\_onboarding-2026-12-14\`).

What was done: the 9 Excel files turned out to be ONE workbook saved under 9 names (every sheet identical, hashed), so it was read once. 152 people were added to the 8 institutes of the Future Varsity group (tenants 17-25) with center, department, job role, department-history row and reporting manager; 17 existing NAEMD/Director rows got blanks filled; nothing was overwritten.

| File | What it shows |
|---|---|
| `row-counts-before-after.json` | rows per table before and after: tbluser +152, org_locations +9, hrms_departments +74, s_user_jobrole +113, s_mobility_transfers +152; school_setup, tbluserprofilemaster, group_admins, group_delegates unchanged. Delta equals the created ids. |
| `verification-after-apply.json` | orphan checks over the 8 institutes: 0 departments / centers / job roles pointing nowhere, 0 managers outside their institute, 0 reporting loops, 0 duplicate employee numbers, 0 people without a role. Per-institute counts. |
| `org-check-after.txt` | the app's own read-only `org:check --connection=live`: the only FAIL is 6 NAEMD rows that were already inconsistent before this run (R7); none from this run. |

Method (DB-RULES): dry run -> rehearsal of the real writes inside one transaction on db3 that was rolled back (190 people inside, 42 after = unchanged) -> apply one transaction per institute -> row-count delta check -> second dry run plans 0 new rows (idempotent). The rollback script was tested the same way (check mode, rolled back): it returns every table to its pre-import count.

Not sent: no email, no SMS, no invite (EmployeeFactory::issueInvite is never called). New people have a random password nobody knows. No `employee.hired` events were recorded (they are for hires, and would inflate "new hires" for people who joined years ago).
