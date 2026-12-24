# Deploy notes: the Talent closure run of 24 Dec 2026

For whoever merges and deploys: two pull requests (back end `hp_erp` **#689**, branch `Milan-2`; front end `g2gv0` **#478**, branch `milan1`) and one database change that is **already applied on live**. Nothing here was deployed by the builders.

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
- **The job-role library** now accepts the token in the Authorization header as well; the front end still sends it in the address (the move to the header is the NEXT release, after this back end is live).

## 5. Facts read from the real data on 24 Dec (counts only, `_evidence/2026-12-24/closure-audit/cr1_facts_result.txt`, `cr1_panels_result.txt`)
- **7 of the 27 interview panels on live name a person who has been deleted** (dev: 7 of 33). After this deploy, scheduling with such a panel answers a sentence that names the person until HR removes them from the panel (the people picker no longer lists deleted people). Repairing the 7 panels in the database is a data change that needs the owner's word.
- **48 of the 48 postings on live that carry a "Hired" label have no accepted offer behind any of the labels** (hires from before the offer system): such a posting cannot be deleted until the label is corrected (the refusal says who).
- **No application on dev or live has a recruiter assigned** (284 of 284, 283 of 283): the recruiter half of the hire notice reaches nobody in practice; the manager named on the offer is told.
- Organisation 7 has 102 deleted people whose `status` is still 1.
- One half-deleted posting from the OLD delete exists on dev (none on live): a live posting whose applications are marked deleted.

## 6. Not done, on purpose
The owner's decisions (task ownership and the Task Management link for onboarding, Communicator channels, Process Builder, designation and grade on a posting, cancelling an interview, CTC on a hire, what a critical role is, bank and emergency fields, the policy list, HR's withdraw of an exit case, retention consent), the five legacy tables with no create migration (a shared-database change), recruitment events into Workflows, Field Settings entities, splitting the four 3,000-line screens, the token's move into the Authorization header of the job-role call (next release). The real test e-mail is still the owner's to send.
