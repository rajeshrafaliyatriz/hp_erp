# Closure register: every numbered item of the Talent Management plan, judged from the CURRENT code (24 Dec 2026)

Three read-only auditors (A: front end of Recruitment, Careers, Dashboard, Administration; B: front end of Onboarding, Offboarding, Mobility, Performance, Add Employee; C: the hire spine and the integrations on the back end) judged every item from the code as it is today, not from the progress notes, and ran the tests that exist. Their full reports, with file and line for every row, are next to this file in `../closure-audit/` (`CLO_A_report.md`, `CLO_B_report.md`, `CLO_C_report.md`). Tags: **FIXED** (the code does what the item asked), **PARTIAL** (part of it is done), **OPEN** (not done), **NEEDS-OWNER** (cannot be built without the owner's decision). "No test" in a report means the auditor found no test that exercises that code.

## The count (104 rows)

| Group | Rows | FIXED | PARTIAL | OPEN | NEEDS-OWNER |
|---|---|---|---|---|---|
| T-A: Recruitment, Careers, Dashboard, Administration (front end) | 41 | 32 | 3 | 4 | 2 |
| T-B: Onboarding, Offboarding, Mobility, Performance, Add Employee (front end) | 30 | 15 | 9 | 3 | 3 |
| T-C: hire spine (back end) | 26 | 11 | 8 | 5 | 2 |
| Integrations (Audit, Communication, Task Management, Field Settings, Process Builder, centres, Workflows) | 7 | 0 | 2 | 2 | 3 |
| **Total** | **104** | **58** | **22** | **14** | **10** |

Fully closed: 58 of 104 (56%). If a PARTIAL counts as half: 69 of 104 (66%). Weighted by the size of the whole plan (audit, design, back end, front end, the owner's own builds, BE-T, proof, artefacts, integrations, leftovers, the owner's steps) the honest figure at 12:30 IST on 24 Dec was **about 68% done, 32% left**. The 78% given at 12:15 was an estimate made before this audit and was about ten points too high: the audit found a real production defect (deleting a job posting fails with a server error after half-deleting its applications), 22 partial items and an integration layer that is mostly not built.

## What is already FIXED (58): IDs only, evidence in the three reports
- T-A (32): 1, 2, 3, 4, 5, 6, 8, 9, 10, 11, 12, 13, 15, 16, 17, 18, 19, 20, 22, 23, 24, 25, 27, 29, 30, 31, 32, 34, 35, 36, 37, 41
- T-B (15): 2, 3, 4, 5, 6, 9, 13, 14, 15, 17, 18, 20, 26, 29, and 21 (the Close and Force close confirmations)
- T-C (11): 1, 2, 3, 6, 7, 8, 9, 11, 17, 18, 20 (of which T-C2, 3, 6, 7, 17, 18, 20 have no test at the controller level)

## What is NOT closed (46 rows) and who takes it

Track names: **BE-1** recruitment spine, **BE-2** hire / onboarding / notifications / audit, **FE-1** small front-end items, **BE-3 + FE-2** the Performance, Offboarding, Mobility and Onboarding pairs (started when a builder slot frees up), **owner** needs his decision, **later** too big for today or needs a shared-database change with his word.

| ID | Status | What is left | Track |
|---|---|---|---|
| T-C19 + T-C22a | OPEN | Deleting a posting returns a server error (updates `talent_offers.deleted_at`, a column that does not exist), half-deletes first, never checks for hires; the application lists show deleted rows | BE-1 (first) |
| T-C4 | PARTIAL | A new application can be created as Hired or Offered; an interview decision can pull an Offered candidate back | BE-1 |
| T-C13 | PARTIAL | `updated_by` of an interview edit is taken from the request body (two places) | BE-1 |
| T-C14 | OPEN | `interviewer_id` is not checked against the organisation; nobody is told about the interview | BE-1 (the check), owner (who is told, how) |
| T-C26 | OPEN | The candidate's applications are filtered by creator, not by candidate | BE-1 |
| T-C24 | PARTIAL | The creator of an offer can approve it; the requisition rules have no test | BE-1 |
| T-C10 | PARTIAL | An existing e-mail is adopted even when the account is deleted or disabled | BE-2 (+ one line in `OfferAcceptanceService` by the lead) |
| T-C23 | PARTIAL | The generic "new journey" has no duplicate check; stage and status accept any word | BE-2 (the stage-to-stage rules are the owner's) |
| T-C16 | OPEN | "The team has been notified" is not true: nothing notifies anyone of a hire | BE-2 |
| I1 | PARTIAL | Five staff routes and the candidate's own answer write no typed Audit event | BE-2 |
| T-B8 | PARTIAL | The accepted-offer picker shows the candidate's home city as "Work location" | BE-2 |
| T-A38, T-A28, T-A26, T-A39, T-A33, T-A40, T-A21 | OPEN / PARTIAL | UTC "today"; "Laravel session" wording; a blocking alert; a silent screening failure; a hidden-menu link; an effect dependency; a token in a URL | FE-1 |
| T-A32, T-A19, T-A15 (residuals) | FIXED with a leftover | Draft missing in the create form; a stale script; icon buttons without a name; the "Cancelled" interview filter that can never match | FE-1 |
| T-B12, T-B27, T-B7, T-B21 (residual), T-B28 (crumbs) | OPEN / PARTIAL | Gender pre-set to Male; three dead labels and a print called Export; Position as free text; calibration lock without a question; a crumb that is a button | FE-1 |
| T-B22 (nine-box names), T-B25 (bands), T-B19(b), T-B16, T-B11 test, I6 test | PARTIAL / OPEN | Names printed as "Employee 12"; calibration bands not checked to sum to 100; a successor who already holds the role; HR's withdraw removes the case from every list; no test for the centre of a hire | BE-3 + FE-2 |
| T-B1, T-B28 (deep link), T-B30 (14 native date inputs) | OPEN / PARTIAL | No way to link or create the employee of a hand-made journey; "View employee profile" opens the list; native date pickers in Performance | FE-2 |
| T-C5 | PARTIAL | Candidate-side acceptance tells HR nothing (with T-C16); the account being active before the start date is the owner's decision D3, FINAL | BE-2 (with T-C16) |
| T-C12 | PARTIAL | The hire does not apply the required-custom-field check; which offer fields a hire must carry is the owner's | owner |
| T-C15 | PARTIAL | The journey's free-text location shows before the employee's real centre | owner (which wins) |
| T-C21 + I3 | NEEDS-OWNER | Onboarding tasks have no owner and no link to Task Management | owner |
| T-C25 | NEEDS-OWNER | An offer never expires (only its link does) | owner |
| I2 | NEEDS-OWNER | Four mail send sites bypass the Communicator; no SMS / WhatsApp / in-app for offers, interviews, hires | owner |
| I5 | NEEDS-OWNER | No Talent step is a Process Builder process | owner |
| I4 | OPEN | Field Settings has no recruitment entities | owner (which entities) |
| T-A7 | NEEDS-OWNER | Designation and grade on a posting (a new column) | owner |
| T-A14 | NEEDS-OWNER | Cancelling an interview (a rule and a status) | owner |
| T-B10 | NEEDS-OWNER | CTC and employment type on the hire (privacy) | owner |
| T-B19(a) | NEEDS-OWNER | What a "critical role" is | owner |
| T-B23 | PARTIAL | Bank account, IFSC, emergency contact: where they are captured | owner |
| T-B24 | NEEDS-OWNER | The list of policies in onboarding is hard-coded | owner |
| T-C22b | OPEN | Five legacy tables have no create migration (a shared-database change) | later (his word) |
| I7 | OPEN | Recruitment events (stage change, interview, offer, requisition) are not emitted into Workflows | later |
| T-B30 (split of the four huge files, merge of the two job forms) | PARTIAL | Four files of 2,500 to 3,300 lines | later |

## Seen on the way (not numbered)
Employee pickers are cut at 500 people by first name (`OnboardingOverviewController`, `OffboardingController`, `PerformanceOverviewController`); `MobilitySuccessionController` takes `successor_user_id` as a bare integer; raw `created_at` / `updated_at` / `start_date` strings in the job details of `recruitment-action-drawer.tsx` (the file is held by another session); `scripts/offer-defaults.test.mjs` fails its last check.

## Result of the 24 Dec afternoon run (14:45 IST): 82 of 104 rows fully closed; evening addendum: 83 (T-C25 decided and built by the lead, see the end of this section)

Six builders (BE-1, BE-2, BE-3, BE-4, FE-1, FE-2), one cold reviewer (12 findings, `../closure-audit/CR1-DISPOSITION.md`) and the lead's own follow-ups closed the rows below. Every row has a test that failed first and valid mutants (BE-1 112, BE-2 87, BE-3 93, FE-1 38, FE-2 81, plus the lead's own); the clean-checkout runs, the real-HTTP run on the local clone (36 of 36) and the one database change (three notification-template rows, applied on live) are in `../closure-audit/`.

| Count | FIXED | PARTIAL | OPEN | NEEDS-OWNER |
|---|---|---|---|---|
| Before (12:25) | 58 | 22 | 14 | 10 |
| After (14:45) | **82** | **10** | **2** | **10** |

**Closed today:** T-C4, T-C5 (the notice), T-C10, T-C13, T-C16, T-C19, T-C23, T-C24, T-C26 (back end); the seven "fixed but untested" rows T-C2, 3, 6, 7, 17, 18, 20 now have controller-level tests; I1 (typed Audit events for the staff writes and the candidate's own answer); T-A26, T-A28, T-A33, T-A38, T-A39, T-A40 and the residuals of T-A15, T-A19, T-A32 and the "Cancelled" filter; T-B1, T-B7, T-B8, T-B11, T-B12, T-B22, T-B25, T-B27 and, with them, the red-tint contrast item and the other leftovers of the "seen, not fixed" list that could be fixed without the owner (an interview panel could be changed or deleted across organisations; the onboarding picker could show another organisation's candidate; the job-role library did not accept the bearer; the public offer page said the team had been notified after a decline).

**Still PARTIAL (10):** T-C12 (custom-field check on a hire: the owner names the fields), T-C14 (the notice to the interview panel: the owner), T-C15 (which location wins on the journey: the owner), T-C22 (the five legacy tables' create migrations: a shared-database change), I6 (rule R8: the owner), T-A21 (the token in the address of the job-role call: step 2 is the next release, after this back end is live), T-B16 (HR's withdraw: the owner), T-B23 (bank and emergency fields: the owner), T-B28 (the profile deep link: the Directory is being rebuilt by another session), T-B30 (the four 3,000-line files: not today).
**Still OPEN (2):** I4 (Field Settings entities), I7 (recruitment events into Workflows).
**NEEDS-OWNER (10 at 14:45, 9 after the evening addendum):** T-C21 + I3, T-C25, I2, I5, T-A7, T-A14, T-B10, T-B19(a), T-B24.

**Evening addendum (15:50 IST): T-C25 is FIXED.** The owner told the lead to decide: an offer is valid for 14 days from the day it is sent (HR may choose another day), worked out when read, no sweep, no back-fill (BE-5: 18 tests, 14 + 31 mutants killed). The count is now 83 closed, 9 waiting for the owner. Also done in the evening: HR's bulk advance tells the managers (CR1-8) and the public assessment link closes with a deleted requisition (CR1-12).

**Finish-run addendum (24 Dec, later evening; the owner approved every open question, the lead decided, no testing campaigns; details in `DEPLOY-NOTES-2026-12-24.md` section 7).** BUILT and covered by the builders' scoped tests (not by a browser or the whole suite): T-C21 + I3 (D1: onboarding task owners and the Task Management link), T-A7 (D4: grade and designation on a posting), T-A14 (D2: cancel an interview), T-B10 (D6: employment type, designation, grade and the CTC a hire carries; **no row in payroll's employee_salary_structures, on purpose**), T-B19(a) (D5: critical roles), T-B24 (D8: policies from the Document Library), T-C15 (D16: the centre first), T-C22b (D12: baseline create migrations), I7 (D11: recruitment events), I4 (D15: Field Settings entity for interviews), T-B16 (D3: HR's withdraw of an exit), and the consent filter (D7, read only). That is 12 more rows closed: **95 of 104**. Still open on purpose: I2 (four mail send sites through the Communicator) and I5 (Process Builder), T-B23 (bank and emergency fields: emergency contacts exist in the Employee Directory), T-C12 and T-C14 (the owner names the fields and who is told), and the browser proof of everything.

## Result column (filled in as each track lands, with the test that pins it)
See the progress file, section "24 DEC (afternoon): THE WHOLE PLAN, HOW MUCH IS DONE, AND TODAY'S COMPLETION RUN".
