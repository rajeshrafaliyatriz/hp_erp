# Typed audit events for the Talent routes built on 21-23 Dec 2026

**STATUS, 23 Dec 2026 afternoon: IMPLEMENTED (owner: "ok aa pen kri nakh"), additive only, in the six catalogue and route files below, and proved on the real routes.** See "What was built" at the end;
the table that follows is the PREPARED one of the morning, kept as it was so the differences can be read against it.

Prepared 23 Dec 2026 (morning). The Audit session owns `app/Domain/Audit/Catalogue/*` and `app/Domain/Audit/Routes/*`; nothing in them had been changed when this table was written. Until the
afternoon every write below was recorded only by the generic floor (`http.change`: who, which route, when). A typed event gives the same write words a person can read ("Asha submitted her resignation").
[verified: `grep` of `app/Domain/Audit` for these routes found nothing, 23 Dec 2026 morning]

The format is the one the catalogue already uses: a row in `Routes/<Module>.php` (`'POST api/<uri>' => ['type' => 'module.event']`) and the event in `Catalogue/<Module>.php`
(`module`, `sub_module`, `tier`, `subject`, `label`, `summary`, optional `fields`, `changes => false` where the change is a count, not a field).

| Route | Suggested type | Module / sub-module / subject | Summary (`{actor}` does ...) | What must NOT be stored |
|---|---|---|---|---|
| `POST api/talent/applications/bulk/recruiter` | `recruitment.applications_recruiter_assigned` | recruitment / Applications / `job_application` | assigned a recruiter to several candidates at once (`changes => false`; detail: how many, which recruiter) | |
| `POST api/talent/applications/bulk/tags` | `recruitment.applications_tags_changed` | same | changed the tags of several candidates at once (`changes => false`; detail: tags added and removed, how many) | |
| `POST api/talent/applications/bulk/email` | `recruitment.applications_bulk_emailed` | same, tier `people` (it reaches candidates) | sent an e-mail to several candidates at once (`changes => false`; detail: `batch_id`, how many sent / failed / not sent, the subject) | the message text and every address |
| `POST api/talent/admin/offer-templates` | `recruitment.offer_template_created` | recruitment / Offer templates / `offer_template` | created the offer letter template {subject} (fields: `title`, `status`) | the letter text is a field shown as "changed", not as a value |
| `PUT api/talent/admin/offer-templates/{id}` | `recruitment.offer_template_updated` | same | changed the offer letter template {subject} (fields: `title`, `body` as "changed") | the letter text |
| `POST api/talent/admin/offer-templates/{id}/archive` | `recruitment.offer_template_archived` | same | archived the offer letter template {subject} (`changes => false`) | |
| `POST api/talent/admin/offer-templates/{id}/restore` | `recruitment.offer_template_restored` | same | restored the offer letter template {subject} (`changes => false`) | |
| `POST api/me/talent/onboarding/tasks/{id}/complete` | `onboarding.task_completed_by_employee` | onboarding / Tasks / the task | completed their own onboarding task {subject} (the actor is the subject) | |
| `POST api/me/talent/exit/resign` | `offboarding.resignation_submitted_by_employee` | offboarding / Cases / `offboarding_case`, tier `people` | submitted their resignation (fields: last working day, reason) | the notes box |
| `POST api/me/talent/exit/withdraw` | `offboarding.resignation_withdrawn_by_employee` | same | withdrew their resignation (`changes => false`) | |

Not routes that write, so no event: `POST api/talent/admin/offer-templates/preview` (makes a preview, saves nothing), every `GET`.

Two things the Audit session may want to know before it decides:

1. The employee routes under `me/talent/*` have no role gate by design (the token owner is the only subject), so the "actor" and the "subject" of those events are always the same person.
   An auditor reading the log can then tell a resignation the employee typed from one HR recorded for them (`api/offboarding/*`, already catalogued under `Offboarding.php`).
2. A withdrawn resignation is `cancelled` on the case and is left out of HR's own lists. The audit entry is therefore the only place HR can still see that the resignation was ever made:
   that is the reason `resignation_withdrawn_by_employee` should exist, and the reason the withdraw screen no longer promises that "HR keeps the record in their history".

## What was built (23 Dec 2026, afternoon) [verified]

Track AU (one agent, then re-run and extended by me). Six files, additive only (78 lines added, none removed): `app/Domain/Audit/Catalogue/{Recruitment,Offboarding,Onboarding}.php` and `app/Domain/Audit/Routes/{Recruitment,Offboarding,Onboarding}.php`;
one new test file `tests/Unit/Audit/AuditTalentNewRoutesTest.php` (21 tests, 533 assertions: the REAL floor on the REAL route objects with real tokens on in-memory sqlite, a sentinel text in the request AND in the row each time,
so that "absent" means something). All ten routes write their typed event INSTEAD of the generic `http.change` line.

**Differences from the prepared table above, and why**
- **Tier is `business` for all ten.** `people` is not a tier the Audit system knows (only `security`, `business`, `activity`). Proved by a run: with `people` an HR manager's list shows the resignation but NOT the withdrawal, which is the only reason that event exists.
- Sub-module of the two exit events is "Exit cases" (the existing HR name), not "Cases".
- Wording: the recruiter sentence says "changed the recruiter" (the same route also takes one away); the e-mail sentence says "asked for an e-mail to be sent", not "sent": the floor cannot see whether the mail gate or the mail server let it out (the same rule as `talent.assessment_invited`).
- The letter text of a template is the column `html_content` (the API calls it `body`): classified `changed_only`, so the log says THAT it changed and never what it said. Archive and restore record the status before and after (Active / Archived) instead of "no changes"; the order in the list is also tracked, because a declared route whose request changes no tracked column writes nothing, not even the generic line, so an order-only change would otherwise vanish.
- Resign is declared with the case table (so the last working day and the reason are stored; the notes box is never stored: its column is not named by any field); withdraw is type only.
- `POST api/talent/admin/offer-templates/preview` is deliberately NOT declared (it saves nothing).

**What the controller adds (mine, after the AU track): the "detail" of the three bulk events.** The floor reads neither the request nor the answer, so the prepared table's detail (how many, which recruiter, the subject) needed a hand-over. `BulkApplicationController` now hands the floor one plain phrase and counts (request attribute `audit.floor.with`: `detail`, `candidates`, `skipped`, `sent`, `not_sent`, `failed`): "(recruiter <name>: 2 candidates)", "(recruiter removed: 2 candidates)", "(2 candidates: adding 1 tag, removing 1 tag)", `(subject "...": 2 sent, 1 not sent, 0 failed)`, "nothing sent, the organisation's e-mail is switched off", and ", stopped early with N not tried". Never a candidate, a recipient, an address, a tag's name or the message: an address typed into the subject line is replaced by "(address left out)". A batch answered from its record (`replayed`) writes nothing, whatever is handed. 13 tests in `tests/Feature/Talent/BulkAuditHandOverTest.php`; 16 valid mutants all killed.

**Checked three ways**
1. `tests/Unit/Audit`: **86 tests / 1,656 assertions before, 107 / 2,195 after** (re-run by me; the numbers did not drop; AU's 22 mutants all killed, files restored byte for byte).
2. The real HTTP stack of the local clone (MariaDB 10.4): 18 calls as the Admin and the Employee wrote exactly the 13 expected events, **0 generic `http.change`, 0 leaks** of five sentinel texts and of two candidates' names and addresses; the no-change saves, the second archive, the second task press, the preview and the replayed e-mail batch wrote nothing. Evidence: `_evidence/2026-12-23/audit-real-routes/`; the clone was put back afterwards.
3. Live 10.1 is not involved (the audit store's own migrations are the Audit session's).

**Seen, not fixed.** A withdrawal is filed under the case id the answer carries when the path has none; if the answer carries an OLDER closed case that is still on the person's page, the withdrawal is filed under that case (the person, the time and the words are still right). It did not occur on the real run (the person had an older cancelled case and the answer carried none); a declaration cannot prevent it.

## What was added on 24 Dec 2026 (closure run, track BE-2) [verified: `tests/Unit/Audit/AuditTalentClosureRoutesTest` 16 tests, `tests/Feature/Talent/ClosureBe2OfferAnswerAuditTest` 12 tests, 29 mutants of which 28 killed and 1 equivalent]

Eight staff writes of the hiring side had left only the coverage floor's generic line ("made a change in Recruitment"). Each is now declared against its own typed event, the way the routes of 23 Dec were (`Domain/Audit/Routes/Recruitment.php`, `Catalogue/Recruitment.php`); a sentinel in the request and in the row proves in every test that what must not be stored is not stored:

| Route | Typed event | What the line says / never stores |
|---|---|---|
| `POST talent-offers/{id}/candidate-link` | `recruitment.offer_link_issued` | "issued" (not "e-mailed"); never the link and never the candidate's address |
| `PUT interview-schedules` (the form's update) | `recruitment.interview_updated` | who and when; the record is named in the body, so the floor reads no values |
| `POST/PUT/DELETE interview-panel/*` | `recruitment.interview_panel_created / _updated / _removed` | the name and status in words; the description and the list of people only as "changed" |
| `POST talent-screening-results` | `recruitment.screening_result_saved` | five numbers and ratings; never skill gaps, strengths, the recommendation or the model's analysis |
| `POST/PUT/DELETE talent/resume-screenings` | `recruitment.resume_screening_created / _updated / _removed` | the score; keywords and comments only as "changed" |

**The candidate's own answer on the public offer link** (`OfferResponseController::respond`, a route with no token of the staff and so invisible to the floor) writes `recruitment.offer_accepted_by_candidate` / `recruitment.offer_declined_by_candidate` itself (`auditAnswer()`): "Asha Patel accepted the offer for Full Stack Developer using the link they were sent". The detail is the candidate's NAME only (no address, no phone, no typed note); the organisation comes from the link's row, never from the request; one line per answer (a re-sent link replay is the same line); a refused answer writes nothing; a failing audit write never changes what the candidate is told. The actor column reads "Someone who was not signed in" (the module has no way to put a name there: `AuditEntry` knows only `anonymous()`); the name is in the sentence. **The request context (the caller's IP address and browser) is kept in the line's metadata like for every anonymous line of the module (the failed sign-in does the same), for security tracing; the cold reviewer's finding CR1-5 asked that this be written down: it is a deliberate property of the module, not of this route.**

**Self-reviews.** `performance.self_review_sent` (the person's own "Send to my manager") and the new `performance.self_review_passed_on` (HR or a department head moves a review from the self-review stage to the manager's: `advance`, and, since BE-4, the bulk action) are recorded through `EventRecorder` in the SAME transaction as the move. Each is both the notice's trigger (the manager is told in the app) and the typed Audit line: a second, separate event would have silenced the floor's richer line (any recorded event marks the request as recorded). A probe on the real floor, with the recording off and on, compared every audit column and every change row of `send-to-manager`: identical (only the floor's payload "with" block of area, path and method is absent). Nothing the person wrote and no rating is ever in an event or a notice.
