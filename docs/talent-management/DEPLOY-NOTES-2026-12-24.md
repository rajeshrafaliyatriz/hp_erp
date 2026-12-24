# Deploy notes: the Talent closure run of 24 Dec 2026

For whoever merges and deploys: two pull requests (back end `hp_erp` **#689**, branch `Milan-2`; front end `g2gv0` **#478**, branch `milan1`) and one database change that is **already applied on live**. Nothing here was deployed by the builders. (Both were merged at 15:34 / 15:06 IST, with the evening's #692 and #481 at 16:09 / 16:10. **The finish run of the later evening is section 7**, in a NEW pair of pull requests from the same two branches.)

## 1. What to merge, and in which order
The two pull requests are independent: the front end works with the old back end and the back end with the old front end. Merge both; deploy the back end first if you can (the new refusals, notices and names appear with it; the new front-end screens show them).

## 2. The database: one migration, applied on LIVE (db3, 128.199.17.97) at 14:27 IST on 24 Dec 2026 with the owner's word
- `database/migrations/2027_01_27_100000_add_talent_hire_and_review_notification_templates.php`: three in-app rows in `g2g_notification_template` (`employee.hired`, `performance.self_review_sent`, `performance.self_review_passed_on`), `updateOrInsert`, no schema change, MariaDB 10.1 safe. The table went from 37 to 40 rows; the migration is recorded (batch 581). Evidence: `_evidence/2026-12-24/closure-audit/live_apply_result.txt` (before, apply, read back), `template_state_result.txt` (the table's columns and unique key on dev and live).
- **Undo:** `php artisan migrate:rollback --path=database/migrations/2027_01_27_100000_add_talent_hire_and_review_notification_templates.php --database=live --force` (its `down()` deletes only those three rows), or `DELETE FROM g2g_notification_template WHERE channel='inapp' AND locale='en' AND event_type IN ('employee.hired','performance.self_review_sent','performance.self_review_passed_on')`.
- **Dev (202.47.117.220) does NOT have it yet.** To apply: `php artisan migrate --path=database/migrations/2027_01_27_100000_add_talent_hire_and_review_notification_templates.php --force` (the dispatcher marks an event "delivered" even when its template is missing, so a hire on a host without these rows is never announced).
- No other schema or data change was made on any shared database today.

## 3. After the back end is deployed
1. Run `php artisan events:react --dry-run` once: it prints, per organisation, what would be told. Live has no `employee.hired` or self-review event in the last 7 days (the dispatcher skips older ones), dev has 12 `employee.hired` from the last days (their managers will be told once).
2. Nothing else: the notices are in-app only (no e-mail row is seeded on purpose).

## 4. What people will notice (so it is not reported as a bug)
- **Deleting a job posting** used to fail with a server error after half-deleting its applications; it now works in one transaction, refuses with a plain sentence that names the hired people when anybody was hired through it, and refuses while an offer was SENT and not answered. A deleted posting disappears from the Requisitions tab, the dashboard and the team overview.
- **A new application can only start** as Pending Review, Under Review, Shortlisted or Assessment; an interview decision can no longer pull an Offered candidate back; the person who created an offer cannot approve it (unless they are the administrator).
- **Interviews:** the interviewers must be people of the organisation who are not deleted (see the data facts below), `updated_by` is the signed-in person.
- **A hire** tells the new employee's reporting manager (named on the offer) and the application's recruiter, in the app; a self-review sent to a manager tells that manager. An existing but DISABLED account for the candidate's e-mail now stops the acceptance with a plain 422 instead of linking the candidate to a dead login.
- **Journeys:** the generic "New journey" refuses a person or an offer that already has one, and a person who is not in the organisation.
- **Performance:** calibration shares must add up to 100; an Employee no longer gets the organisation's pay and bonus counts; an attachment reference must be a file the server itself stored.
- **An offer is valid for 14 days** (the owner told the lead to decide: 24 Dec evening). The day it is SENT, `talent_offers.expires_at` is written as that day + 14 days (HR can send `expires_at` as a date or `valid_days` 1 to 90 on the create-and-send action); that is the last day it can be accepted or declined. After it, the offers list shows the offer as `expired`, the candidate's page says "This offer is no longer open.", HR's Accept is refused, and an unanswered expired offer no longer blocks deleting its requisition. Worked out when read: no sweep, no stored status change, no back-fill: offers that already exist keep no end date. **Limit:** an offer handed over by the candidate link while the organisation's e-mail is closed stays `draft` (only a mailed offer becomes `sent`), so it has no clock of its own (its link still dies after 14 days).
- **HR's bulk "advance"** of reviews from the self-review stage now tells each review's manager (same notice as the single advance), and the audit trail keeps the one "bulk action" line as well. **The public assessment link** is closed once its application or requisition is deleted.
- **The job-role library** now accepts the token in the Authorization header as well. The front end of the finish run (section 7) sends it there; a back end that does not read the header yet answers 401 and the call is retried once in the old form, so the order of the two deploys does not matter.

## 5. Facts read from the real data on 24 Dec (counts only, `_evidence/2026-12-24/closure-audit/cr1_facts_result.txt`, `cr1_panels_result.txt`)
- **7 of the 27 interview panels on live name a person who has been deleted** (dev: 7 of 33). After this deploy, scheduling with such a panel answers a sentence that names the person until HR removes them from the panel (the people picker no longer lists deleted people). Repairing the 7 panels in the database is a data change that needs the owner's word.
- **48 of the 48 postings on live that carry a "Hired" label have no accepted offer behind any of the labels** (hires from before the offer system): such a posting cannot be deleted until the label is corrected (the refusal says who).
- **No application on dev or live has a recruiter assigned** (284 of 284, 283 of 283): the recruiter half of the hire notice reaches nobody in practice; the manager named on the offer is told.
- Organisation 7 has 102 deleted people whose `status` is still 1.
- One half-deleted posting from the OLD delete exists on dev (none on live): a live posting whose applications are marked deleted.

## 6. Not done, on purpose
(Sections 1 to 5 describe the closure run of the day. Most of what this section listed at 14:45 was decided by the lead and built in the finish run: see section 7.) Still not built: the four mail send sites through the Communicator and Process Builder steps (they change how e-mail is sent, with no way to check it), bank and emergency fields (emergency contacts exist in the Employee Directory), splitting the four 3,000-line screens, a browser walk-through of any of it. The real test e-mail is still the owner's to send.

## 7. The finish run (later evening of 24 Dec, after the owner's "badhu kri nakh have")

The day's earlier pull requests are merged (back end #689 and #692, front end #478 and #481, the last two at 16:09 and 16:10 IST). The finish run travels in a NEW pair from the same two branches (`Milan-2`, `milan1`; numbers in 7.5). The owner asked for NO testing campaigns: what is claimed here was checked by the builders' own scoped tests and by reading the real database; nothing was clicked in a browser and the whole back-end suite was not run.

### 7.1 The database: seven more additive migrations, APPLIED on LIVE (db3, 128.199.17.97, MariaDB 10.1.48) between 16:55 and 17:12 IST with the owner's word ("database db3 ma live kr")
Each file was rehearsed first on a scratch copy of its table on the live server (`zz_probe_<table>`, structure only, dropped again), then applied alone with `migrate --path=<file> --database=live`, with before and after images and a read-back. Evidence in `_evidence/2026-12-24/finish/`: `rehearse_live.php`, `rehearsal_*.txt`, `apply_live.py`, `live_apply_*.txt`, `live_readback_wave1.txt`, `live_readback_wave2_be8b.txt`.

| File (database/migrations/) | What it does | Live batch |
|---|---|---|
| 2027_01_29_110000_add_cancel_columns_and_cancelled_status_to_talent_interview_schedules | cancel_reason, cancelled_by, cancelled_at; the word `Cancelled` appended to the status ENUM (the 3 Scheduled and 141 Completed interviews are untouched) | 582 |
| 2027_01_29_110100_add_withdrawal_columns_to_talent_offboarding_cases | withdrawn_by, withdrawn_at, withdraw_note | 583 |
| 2027_01_29_121000_add_task_id_to_talent_onboarding_tasks | task_id and the index onb_task_task_idx | 584 |
| 2027_01_29_130000_add_designation_and_grade_to_talent_job_postings | designation_id, grade_id: VARCHAR(30) CODES of a Master Setup ladder step | 585 |
| 2027_01_29_130100_add_is_critical_to_s_user_jobrole | is_critical (all 5,221 roles read 0) | 586 |
| 2027_01_29_140000_add_employment_type_to_tbluser | employment_type VARCHAR(40) (591 people, all empty) | 587 |
| 2027_01_29_140100_create_hrms_employee_ctc_table | the CTC a hire carries (HR only; unique per offer) | 588 |
| 2025_12_27_120000 to 120004 (five baselines) | create the five legacy talent tables ONLY where they are missing: they do nothing on live and dev and record themselves when a plain migrate runs | not run |

Undo: each file's `down()` (the status ENUM is never shrunk again). **Dev (202.47.117.220) has none of them**: `php artisan migrate --path=<file> --force` for each. The code writes a new column only where it exists, so a host that lacks them keeps working, with one exception: on dev (strict mode) a cancelled interview is refused until the first file has run there.

### 7.2 What changes after the back end is pulled on the server
- **Interviews:** HR (administrator, hr_manager, hr_executive, recruiter) can cancel a Scheduled interview that has not started, with a reason of 3 to 500 characters; the candidate goes back to Shortlisted only when no other live interview remains. A cancelled interview counts nowhere as scheduled (dashboards, funnel, the candidate board), takes no hiring decision and no feedback, and cannot be edited back to a live status. Typed audit line `recruitment.interview_cancelled` (never the reason).
- **Exits:** HR's "delete" of an exit case is now a **withdraw**: status `Withdrawn` (who, when, an optional note), the case stays in the lists with its own filter, every further write on it is refused with "This exit was withdrawn.", a Closed exit cannot be withdrawn. The employee's own withdraw is unchanged and also reads "Withdrawn" in HR's filter.
- **Offers:** making the candidate link for a DRAFT offer marks it **sent** and starts its 14 days (a draft whose chosen last day has already passed is refused).
- **Onboarding tasks** get an owner when a journey starts: IT tasks the head of the IT department, the two manager tasks the new person's reporting manager (else the journey's manager), every other task the HR person who started the journey (for a journey the system started: the HR person who made the offer). Each owned task is also a task in Task Management for that person (due on the joining date plus the task's offset); finishing it on either side finishes it on the other. **On live only 1 of the 9 IT-named departments has a head set, so most IT tasks will still read "No owner yet" until department heads are filled in.** The journey's policies come from the Document Library (organisation visibility), the six standard ones when there are none; its location shows the employee's work centre first.
- **Postings** can carry a grade and a designation (a step of the organisation's Master Setup ladder). **Mobility:** HR marks critical roles (`PUT /api/mobility/jobroles/{id}/critical`) and the "Add successor" list then offers only those.
- **A hire** now also writes, for a person the acceptance CREATED (never an adopted existing employee): the employment type of the requisition on the employee, the designation and grade words on `org_designation`, and the CTC the offer carried in `hrms_employee_ctc` (HR only; "12 LPA", ranges and "negotiable" are kept as the offer's own words, never guessed into a number). **Nothing is written into payroll's `employee_salary_structures`**: HR still sets the pay heads on Payroll > Salary Structure, and that page (when one person is chosen) and the employee's drawer now show what the hire carries. Read: `GET /api/employees-management/{id}/hire-terms` (HR only).
- **Consent:** the candidates board and table take `consent=not_recorded|recorded` and report how many people have none recorded. Nothing is written, defaulted or sent.
- **Interview questions:** an organisation can add its own questions to interview schedules (Field Settings entity `talent_interview_schedules`).
- **Workflows:** seven recruitment events (stage changed, interview scheduled and cancelled, offer sent, accepted and declined, requisition decided) are recorded through the audit layer and offered as workflow triggers (ids and plain words only, no names, no money). Nobody is notified by them.

### 7.3 Deploy order
The migrations are already applied on live, so nothing is run there: **pull the back end on the server, then the front end** (the front end can go first, but its new buttons then show the server's own refusal until the back end is there; the job-role token retry makes the order safe for that call). `OnboardingTaskLinker::backfill` was NOT run: only NEW journeys get owners. A preview for the journeys open today is `app(\App\Services\Talent\OnboardingTaskLinker::class)->backfill(<tenant>, null, false)` (it writes nothing).

### 7.4 Seen, not fixed
`OffboardingController::update` (PUT) takes any status word, so a hand-made request could write `Withdrawn` without the audit line; `OfferApprovalWorkflow` reads "6-8 LPA" as 68 in an approval condition; the Add Employee form cannot set the employment type; the five baseline migrations were proved one by one, not as a whole fresh-install chain (that needs a MariaDB with the JSON type); Payroll's own screens do not read the hire CTC; the two Employee Directory allow-lists do not carry `employment_type`.

### 7.5 The pull requests of the finish run
(filled in when they are opened: see the progress file.)
