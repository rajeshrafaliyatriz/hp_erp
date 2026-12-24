# Transition table: status x who may trigger x precondition x rows written x event (Talent Management, 24 Dec 2026)

The plan asked for the lifecycle as ONE table, so that "working" is checkable: every legal move is a row, every other move is refused by the server and has a test. This is the table for the **recruitment spine** and the **Performance review**, read from the code that enforces it (tags: **[read]** read in the file named; **[verified]** a test or a run on the record of this task). The onboarding journey, the offboarding case and the Mobility transfer and promotion are listed at the end as NOT written here yet.

## 1. Job posting (`talent_job_postings.status`, ENUM Active / Draft / Closed / Inactive / Requested) [read `talent_jobpostingcontroller.php`]

| From | To | Who | Precondition | What is written | Refused otherwise |
|---|---|---|---|---|---|
| (new) | Draft, Active, Inactive | HR, administrator, recruiter (`profile` gate) | the form is valid; the client may only send `active`, `inactive` or `draft` (`Requested` is never chosen by a client) | the posting; `requested_by` from the token, never from the body | any other word: 422 (it used to be a 500) |
| (new) | **Requested** | the same callers, when an approval chain is configured for the organisation | steps exist for the chain | the posting with a real requester | - |
| Requested | Active | the approver of the current step: the administrator for any requisition; a department head only for THEIR OWN department; nobody but the administrator approves a requisition they raised themselves (decision D4) | the last step is decided "approved" | `status = Active` ("the posting is now live") | a step already decided by somebody else: 409 |
| Requested | Requested (stays) | the same | the decision is "rejected" | nothing: the posting stays `Requested` ("it was not published"; there is no `Rejected` member of the enum) | - |
| Requested | anything | `PUT` status | - | - | refused: the approval is the only way out of `Requested` |
| Active, Inactive, Draft | Active, Inactive, Draft, Closed | HR | - | the status | any other word: 422 |
| any | deleted (soft) | HR | - | `deleted_at`; accepted offers, applications and journeys behind it are NOT touched (T-C19: orphans are possible; see the closure register) | - |

## 2. Application (`talent_job_applications.status`: Pending Review, Under Review, Shortlisted, Assessment, Interview Scheduled, Offered, Hired, Rejected, Completed) [read `talent_jobapplication.php`, verified by `ApplicationLifecycleTest`]

Two rules decide every move (`statusChangeRefusal($target)` for a person's move, `advanceTo($target)` for the system's move):

- **`statusChangeRefusal`** (used by `PUT /job-applications/{id}` and `POST /job-applications/{id}/status`, and so by the board drag and the stage select): the same status is a no-op; **a Hired application with an accepted offer is frozen** ("the application can no longer be moved"); **`Hired` only when an accepted offer exists** ("choose Accept offer on the offer"); **`Offered` only when an open (draft or sent) offer exists** ("create the offer first"). A legacy `Hired` with no accepted offer is NOT frozen (HR can correct it).
- **`advanceTo`**: forward only along `Pending Review < Under Review < Shortlisted < Assessment < Interview Scheduled < Completed < Offered < Hired`, never out of `Rejected`, as a compare-and-set (`WHERE status = <the status that was read>`), so a reject made a moment earlier is never overwritten.

| Move | Triggered by | Who | Precondition | Rows written / events |
|---|---|---|---|---|
| Pending Review -> Under Review -> Shortlisted -> Assessment | HR on the board or the stage select | HR, recruiter | `statusChangeRefusal` passes | the application row |
| any -> **Offered** | creating an offer (system `advanceTo`) | HR | no accepted offer, the candidate is not Rejected | the offer row; earlier OPEN offers are marked `expired` (superseded, rows and letters kept; they used to be deleted and the cascade removed an acceptance) |
| any -> **Interview Scheduled** | scheduling an interview (`advanceTo`) | HR, recruiter | the candidate is not Rejected (T-C20) | the interview schedule |
| any -> **Completed** | saving interview feedback (`advanceTo`) | the panel | the feedback is the interviewer's own (authorisation fix 21 Dec) | the evaluation; an Offered or Hired application is never pulled back to Completed |
| Offered -> **Hired** | accepting the offer (`OfferAcceptanceService::accept`) | HR (any day), or the candidate through the one-time link | an open offer, not expired, not rejected; the candidate is not Rejected; the candidate has an e-mail; the organisation has an Employee profile | the acceptance row (`decision = accepted`), the employee (`EmployeeFactory`: `tbluser`, an arrival row in `s_mobility_transfers`, events `employee.hired` and `employee.role_assigned`, the invite link), the first-week roster, the offer letter filed as a document; the application becomes Hired |
| any -> **Rejected** | HR rejects | HR | a Hired application with an accepted offer is frozen: 422 | the application row |
| Hired (with an accepted offer) -> anything | - | nobody | - | refused (422) |
| any -> Hired by hand (board drag or POST) | - | nobody | there is no accepted offer | refused (422); "Hiring decision = Hired" on an interview now records the decision on the evaluation only |

## 3. Offer (`talent_offers.status`: draft, sent, rejected, expired; acceptance lives in `talent_offer_acceptances.decision`, never in the offer's own status) [read `TalentOfferController.php`, `OfferAcceptanceService.php`]

| Move | Who | Precondition | What is written | Refused otherwise |
|---|---|---|---|---|
| (new) -> draft | HR | the application and the job belong to the caller's organisation and to each other; the manager named belongs to it; the candidate is not Rejected and has not already accepted | the offer; the application becomes Offered; earlier OPEN offers -> `expired` | 422 / 404 in plain words |
| draft -> sent | HR (send, or "candidate link") | the offer is not rejected or expired; **a draft awaiting approval cannot be mailed or accepted early** (T-C2) | `status = sent`, `sent_at`, the one-time token (hashed), the e-mail through the mail gate | 422 |
| sent / draft -> **accepted** (an acceptance row) | HR (any day), the candidate (token) | not expired, not rejected, not already decided | see section 2, "Offered -> Hired" | an expired or superseded offer: 422 "expired"; a second decision: idempotent answer |
| sent / draft -> **rejected** | the candidate (decline), HR (reject) | **an offer that was ACCEPTED cannot be rejected** (T-C6) | `status = rejected`, `rejected_at`; the application becomes Rejected only when no acceptance exists | 422 |
| draft / sent -> **expired** | the system when a newer offer supersedes it | - | `status = expired` | accepting it: 422 |
| sent -> expired by date | **nothing yet**: `expires_at` is stored and honoured at acceptance, but no sweep sets the status (T-C25, see the closure register) | - | - | - |

## 4. Performance review (`s_performance_reviews.stage`: self_review, manager_review, calibration, final_review, completed) [read `PerformanceReview.php`, `PerformanceReviewController.php`; verified by the Performance folder, 343 tests]

| Move | Who | Precondition | What is written |
|---|---|---|---|
| (cycle launch) -> self_review | HR, administrator (`profile:admin,hr`) | an active cycle | the reviews of the cycle |
| self_review -> manager_review | the PERSON the review is about ("Send to my manager": `POST .../send-to-manager`, idempotent, nothing saved is a 422) or a manager/HR (`POST .../advance`) | the review is theirs; not an `advance` of their own review (refused: "You may not move your own review along") | the stage, the typed Audit event `performance.self_review_sent` |
| manager_review -> calibration -> final_review -> completed | administrator, HR manager, HR executive, a reporting manager or department head **of the person's team** (`subject:people_managers` since 24 Dec; the team rule `PerformanceTeam`), or the manager named on the review | the review is in their reach (403 "You can only open the records of the people in your team." otherwise; another organisation's id is a 404 first); not their own review | the stage, the activity log |
| while self_review | the person writes their own rating and comments; from manager_review on the self fields are closed to them (HR, administrator keep every key; an executive and an auditor have none) | the self-review window | - |

## 5. Not written here yet

The onboarding journey (`stage`, `status`, probation confirmation), the offboarding case (`status`, clearance, F&F), and the Mobility transfer and promotion (`Pending`, `Approved`, `Completed`, `Rejected`) have rules in their controllers and tests (the progress file, milestone 2 and 3, names them) but their rows are NOT in this table yet: the closure register of 24 Dec (`CLOSURE-REGISTER.md`) lists them as open work.
