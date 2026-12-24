# Field-lineage matrix: what a valid employee needs, where it is first captured, and how often a person types it again (Talent Management, 24 Dec 2026)

The plan asked for one table: for every field a valid employee needs, the stage where it is first captured, the column it is stored in, where it is shown, and **how many times a person retypes it** (the target is zero for anything the system already knows; the outside yardstick is WCAG 2.2 SC 3.3.7, Redundant Entry).

**What a valid employee is** [read in source]: the Add Employee form (`POST /api/employees-management`, rules in `EmployeeDirectoryController::rules()`) needs a first name, a last name, an e-mail (unique across ALL organisations) and a user profile, plus a work centre when the organisation has centres. Everything else is optional. The creator is `EmployeeFactory::create()`; a hire (an accepted offer) goes through the same factory from `OfferAcceptanceService::accept()`.

Tags: **[read]** read in the code named in the row; **[verified]** proved by a test or a run on the record of this task.

| Field of the employee | First captured | Stored in | Carried by the hire? | Written later by | Retyped |
|---|---|---|---|---|---|
| First, middle, last name | the candidate's application (public careers page or HR "Candidate Apply") | `talent_job_applications` and `talent_candidates`, then `tbluser.first_name`, `middle_name`, `last_name` | **yes**, copied [read `OfferAcceptanceService.php:122-125`] | the Employee Directory | 0 |
| E-mail | the application | `.email`, then `tbluser.email` (globally unique: a clash answers "already in use by another account") | **yes** [read; 1062 handled] | - | 0 |
| Mobile | the application | `.mobile`, then `tbluser.mobile` | **yes** [read] | the Directory | 0 |
| Department | the job posting (the organisation's own department list) | `talent_job_postings.department_id`, then `tbluser.department_id` and an arrival row in `s_mobility_transfers` | **yes** [read] | the Directory, Mobility | 0 |
| Job role | the job posting (`jobrole_id` of the organisation's own list `s_user_jobrole`; the exact title only as a fallback for old postings) | `tbluser.allocated_standards` and `tbluser.jobtitle_id` from one value; the event `employee.role_assigned` assigns the role's mandatory learning | **yes**; NULL when it does not resolve (never the title text: an empty role is visibly missing) [read; the tests of 21 Dec] | the Directory | 0 when the posting names a role |
| Profile (rights) | the organisation's profile list | `tbluser.user_profile_id` | **yes**: the organisation's Employee profile (`role_key = employee`); the hire is refused in plain words if there is none [read] | the Directory | 0 |
| Joining date | the offer (`start_date`) | `talent_offers.start_date`, then `tbluser.joined_date` | **yes** [read] | - | 0 |
| Reporting manager | the offer (`reportmanager`) or the posting's hiring manager, re-checked for the organisation | `tbluser.reporting_manager_id` | **yes**; NULL when nobody usable was named [read `hiringManagerId()`] | HR | 0 |
| Work centre | the department's centre (`DepartmentCenterRules::centerOf`) | `tbluser.location_id` and the arrival row | **yes, best effort**: rule R8 ("a new employee must have a centre") is deliberately NOT enforced on a hire, because accepting an offer must never fail over it [read] | the Directory | 0 when the department has a centre; otherwise HR picks one |
| Employee number | generated | `tbluser.employee_no` (`EmployeeNumbering::forTenant`) | **yes**, generated, never typed [read `EmployeeFactory`] | - | 0 |
| Login | generated | `tbluser.password` (random) and an invite link issued at acceptance (owner decision D3) | **yes** | the employee sets their own | 0 |
| First week of work | the offer's punch-in and punch-out times (optional) | the roster (`RosterWriter::forHire`), else the department's default shift; never invented | **partly**: a roster, not `tbluser.shift_id` | Schedules | HR sets it when the offer has no times |
| Gender, date of birth | **not captured before the hire** | `tbluser.gender`, `tbluser.birthdate` | no | the Directory drawer or the employee's own onboarding | typed once |
| Address, city, state, pincode | the candidate only gives `current_location` (free text) | `tbluser.address`, `address_2`, `city`, `state`, `pincode` | no | the Directory / onboarding | typed once |
| Qualification, total experience | the application (`education`, `experience`: free text) | `tbluser.qualification`; `tbluser.total_experience` is a NUMBER of years ("5", "2.5") | no (text against a number) | the Directory | typed once |
| Bank, PAN, Aadhaar, PF, ESIC, UAN | **not captured before the hire** | `tbluser.*` only: the onboarding migration says the Payroll Setup workstream must not keep a second copy [read `2026_09_04_130000_create_onboarding_capture_tables.php`] | no | onboarding "Payroll Setup" / the Directory | typed once |
| Salary / CTC | the offer (`salary`) | `talent_offers.salary` only; there is no employee column for it (pay revisions live in Performance > Compensation) | no | HR in Compensation | typed once there |
| Employment type, work mode, skills, certifications, expected salary | the candidate / the posting | `talent_job_applications.*`, `talent_job_postings.*` | no: no employee column for them | - | not employee fields |
| Assets issued, benefits, policy acknowledgements | the onboarding journey | `talent_onboarding_assets`, benefits and acknowledgement tables (one home each) | n/a | onboarding | typed once, in onboarding |
| Documents (offer letter, ID, certificates) | the onboarding journey | `talent_onboarding_documents`; the offer letter is filed as a verified document at acceptance | n/a | onboarding | 0 for the letter |

## What this says

- **Nothing the system already knows is retyped on the hire path** (rows 1-10 are copied or generated): the retyping that the plan counted on 19 Dec (the onboarding "New journey" sheet re-typed eight offer-owned fields, T-B7) was closed on 21 Dec: those fields are read-only from the offer [read in the progress file, "FRONTEND TRACKS F1 + F2"].
- **What is typed once, by a person, after the hire** is exactly what the company did not know before it: gender, date of birth, address, qualification and experience as a number, and the payroll identifiers. The one exception is information that exists in a different FORM on each side: the candidate's education and experience (free text) and the employee's qualification and experience (a number), which HR types again (gap 2 below).
- **Three gaps remain, all small:** (1) the work centre is best effort on a hire (R8 not enforced); (2) experience and education are free text on the candidate and a number and a text on the employee, so they are not carried; (3) onboarding has no "create or link the employee" action for a journey that was started by hand (T-B1: one journey on dev and one on live have no employee, `_evidence/2026-12-24/plan-artefacts/data_sweep_result.txt`).
