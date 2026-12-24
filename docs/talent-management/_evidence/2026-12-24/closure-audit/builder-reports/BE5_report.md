# BE-5 report (24 Dec 2026, evening): the three things the owner told the lead to decide and finish

Finished 15:47 IST, started 15:20 (inside the 30-minute box). No git write command, no migration, no schema change, no agent, no server, no route change, nothing in g2gv0. All three items are closed and every test folder asked for is green.

## 1. Items closed

### Item 1: an offer is valid for 14 days

Rule built: the offer's last day (`talent_offers.expires_at`, a DATE, inclusive) is written when the offer becomes `sent`: today + 14 days, or HR's own value; a value set earlier is never overwritten; existing offers keep NULL = no expiry (no back-fill). A SENT offer whose last day is before today is `expired` IN EFFECT, worked out when it is read (`OfferStatus::effective`), nothing stored, no sweep.

| What changed (file:line) | Test that pins it | Mutant | Result |
|---|---|---|---|
| `OfferStatus.php:62` `VALID_DAYS = 14`; `:74` `lastDayFor()`; `TalentOfferController.php:430` the send (`sendOfferLetter`, the only writer of `sent`) writes it when empty | `test_an_offer_that_is_sent_is_valid_until_the_end_of_the_day_14_days_later` (22 Dec send -> 5 Jan 2027) | M01 13 days; M08 the write replaced by a comment | killed, killed |
| `OfferStatus.php:87` `requestedLastDay()`; `TalentOfferController.php:150` checks `expires_at` (date) or `valid_days` (1 to 90) BEFORE anything is written, plain 422 sentences; `:203` HR's value is stored on the draft so an offer held for sign-off keeps it | `test_hr_can_choose_the_last_day_with_a_date_or_a_number_of_days` (8 cases incl. both boundaries), `test_a_value_that_is_in_the_past_too_far_ahead_or_not_a_value_is_a_plain_422_and_nothing_is_written` (8 refusals; no offer row, candidate does not move) | M05 90 -> 91; M06 a year -> two; M07 past check off; M10 the refusal off; M11 value not stored | all killed |
| `TalentOfferController.php:429` a value HR set earlier is kept | `test_a_last_day_hr_set_earlier_is_never_overwritten_by_the_send` | M09 `if (true)` | killed (2 red) |
| `OfferStatus.php:131-146` `isPastItsLastDay()`, `effective()` (only a SENT offer, inclusive: the last day itself is open) | `test_the_helper_calls_only_a_sent_offer_past_its_last_day_expired` | M02 `<` -> `<=`; M04 draft also runs out | killed (7 red), killed |
| `TalentOfferController.php:641` the offers list shows `expired` (an accepted offer stays `accepted`; a draft is not out) | `test_the_offers_list_shows_a_sent_offer_past_its_last_day_as_expired` | M12 list shows stored status | killed |
| `OfferAcceptanceService.php:54` `accept()` refuses with the existing sentence "This offer is expired and can no longer be accepted." (staff and candidate) | `test_the_offer_can_be_accepted_on_its_last_day_and_not_the_day_after` (clock frozen 23:59:59 / 00:00:01), `test_hr_pressing_accept_for_the_candidate_is_refused_after_the_last_day`, `test_an_offer_from_before_the_rule_with_no_last_day_is_accepted_whenever` | M14 helper not used in accept | killed (3 red) |
| `OfferAcceptanceService.php:235` `decline()` refused too ("This offer was valid until 21 Dec 2026 and can no longer be answered."): nobody can answer it | `test_declining_is_closed_after_the_last_day_too_nobody_can_answer_it` | M15 | killed |
| `OfferResponseController.php:81` page answers 410 "This offer is no longer open."; `respond` refuses through the service (422, link not burned); an offer ACCEPTED in time keeps its page (`already_decided`) | `test_the_candidates_page_and_answer_follow_the_last_day`, `test_the_candidate_can_still_accept_on_the_last_day_through_the_link`, `test_an_offer_hr_accepted_for_the_candidate_still_shows_what_was_decided_after_its_last_day`, `test_an_offer_with_no_last_day_keeps_its_page_open` | M16 page ignores the date; M17 no exemption for an accepted offer | killed, killed |
| `CareersController.php:424` (`track` only): an offer that ran out is not announced; an answered one still is | `test_the_tracking_page_does_not_announce_an_offer_that_ran_out` | M18; M03 (`>=` -> `>` in the SQL twin `whereStillValid`) | killed, killed |
| `talent_jobpostingcontroller.php:1133` (`unansweredSentOffers` only): an unanswered offer past its date no longer blocks the delete | `test_an_unanswered_offer_past_its_last_day_no_longer_blocks_the_delete_of_its_requisition` (also: last-day and NULL offers still block) | M19 | killed |
| `TalentOfferController.php:865` `candidateLink`: no link for an offer that ran out (extra, same rule) | `test_hr_cannot_hand_over_a_link_to_an_offer_past_its_last_day` | M13 | killed (by a mock error: the code went on to mint) |

### Item 2: HR's bulk advance tells the manager (CR1-8)

`PerformanceReviewController::bulk()` (`:1285-1385`): for every review that really moves self_review -> manager_review it reads the trail before the move and calls BE-2's `recordSelfReviewMoved('performance.self_review_passed_on', ...)` after the save, in the same transaction, actor = the person who pressed (`:1306-1307`, `:1359-1361`). THE TRAP: when at least one such event was recorded, `bulk()` also writes `performance.reviews_bulk` itself (`:1369-1379`) with the type and the three facts the floor writes (area, path, method). A bulk that recorded no typed event is left to the floor.

| Rule | Test (`ClosureBe5BulkAdvanceTest`) | Mutant | Result |
|---|---|---|---|
| three reviews (self_review, manager_review, completed): exactly ONE event, ONE notice to the manager named on the review ("Asha Test's self-review is with you"), the actor is HR, change rows say Self review -> Manager review | `test_a_bulk_advance_of_three_reviews_records_one_event_and_tells_the_right_manager_once` | M20 event not recorded; M25 trail not read before the move | killed (4 red), killed |
| only self_review -> manager_review records (not a move between other stages, not a skip, not "back" to the manager stage) | `..._records_one_event...`, `test_a_review_that_comes_back_to_the_manager_stage_or_is_already_there_records_nothing`, `test_only_the_advance_action_records_the_event` | M21 every move records | killed (5 red) |
| a whole cycle tells each review's own manager (named manager; reporting manager when none) | `test_a_whole_cycle_of_self_reviews_tells_each_manager_of_each_review` | M20 | killed |
| move and line commit together (fail-closed type, event store dropped: nobody moves, including the other review of the same request) | `test_the_move_and_its_line_succeed_or_fail_together_in_the_bulk_too` | M20 | killed |
| the bulk line is still written ONCE through the real floor (floor silent, 2 events in all, no http.change) | `test_a_bulk_advance_that_records_the_event_still_writes_the_one_bulk_line` | M22 line not written; M24 wrong actor | killed, killed |
| the controller's line equals the floor's line column for column (type, module, sub_module, tier, entity, subject_label, summary, actor, quality) and in `with` (area, path, method) | `test_the_bulk_line_the_controller_writes_is_the_line_the_floor_would_have_written` | M22, M24 | killed |
| no typed event -> the controller writes no bulk line (the floor does) | `test_a_bulk_advance_with_no_typed_event_leaves_the_bulk_line_to_the_floor` | M23 written unconditionally | killed |

### Item 3: the public assessment link after a delete (CR1-12)

`CandidateAssessmentResponseController`: `show` (`:65`), `saveAnswer` (`:144`), `submit` (`:227`) answer 410 "This assessment is no longer open." (`gone('closed')`, `:364`) when `isClosed()` (`:377`) finds the application deleted or gone, or its requisition deleted (both looked up inside the sitting's own organisation; an application with no requisition is not shut out). Earlier answers are not touched.

| Rule | Test (`ClosureBe5AssessmentLinkTest`, a small world of its own) | Mutant | Result |
|---|---|---|---|
| open, answer, resume and submit work while the application is live | `test_the_paper_is_opened_answered_resumed_and_submitted_while_the_application_is_live` | (pin) | green before and after |
| after the application is deleted: all three refused, saved answers and the sitting row byte-identical | `test_after_the_application_is_deleted_the_paper_cannot_be_opened_answered_or_submitted_and_earlier_answers_stay_as_they_were` | M26 show guard; M27 saveAnswer guard; M28 submit guard (each a comment); M29 deleted application not checked | all killed |
| after the requisition is deleted (application row live): all three refused | `test_after_the_requisition_is_deleted_the_paper_is_closed_too` | M30 requisition check off | killed |
| application gone altogether | `test_an_application_that_is_gone_altogether_leaves_nothing_behind_the_link` | M26-M28 | killed |
| words | all of the above assert the sentence and that nothing of the paper is in the body | M31 other words | killed |
| no requisition, and the other refusals keep their own words | `test_a_candidate_whose_application_has_no_requisition_is_not_shut_out`, `test_the_other_refusals_keep_their_own_words` | (pins) | green before and after |

Mutation run: `scratchpad\be5\BE5_mutants.py`, output `scratchpad\be5\BE5_mutants_output.txt`: 31 mutants, 31 killed, 0 survived, every file restored and its sha256 compared (31 x `restored=True`). A deletion was a comment, never an empty string.

## Red first: honest account
- Item 1 on unchanged code: 14 of 18 red (2 errors, 12 failures). Four tests were green on old code by design (they pin what must NOT change): never-sent draft has no last day; NULL offer accepted whenever; accept on the last day through the link; NULL offer page stays open.
- Four send-path tests were first red for a harness reason (the platform mailer is typed with the concrete class, so `Mail::fake()` cannot stand in; the reflection call needed a token). After fixing the harness I saw three of them red for the right reason (`expires_at` empty; 200 instead of 422). `test_a_last_day_hr_set_earlier_is_never_overwritten_by_the_send` was NOT seen red for the right reason on old code (harness fix, then code); its sensitivity is shown by mutant M09 (2 red).
- Item 2 on unchanged controller: 5 of 9 red (no event, floor wrote its line instead); 4 pins green by design. Item 3: 3 of 6 red; 3 pins green.

## 2. Items NOT closed
None of the three. One thing the brief expected that the code does not do: **`candidateLink` does not turn a draft into `sent`** (read in source: `sendOfferLetter` is the only writer of `sent`, on a successful e-mail). So an offer on an organisation whose e-mail gate is closed stays `draft` for ever, HR hands the link over by hand, and that offer has NO clock (its candidate link still dies after its own 14 days, but HR's own Accept works for ever). I did not make the hand-over count as "sent": that changes what `sent` means in the offers list, the tracking page, the delete guard and the dashboards. Needs the lead's or the owner's word. HR's own last day (`expires_at` / `valid_days`) is accepted on the create-and-send action (`POST talent-offers`) only; `candidateLink` and `decideOffer` do not read it.

## 3. Files
Changed (app, all in the brief's list): `app/Services/Talent/OfferStatus.php` (+106, -2), `app/Http/Controllers/talent/TalentOfferController.php`, `app/Services/Talent/OfferAcceptanceService.php`, `app/Http/Controllers/talent/OfferResponseController.php`, `app/Http/Controllers/talent/CareersController.php` (`track` only), `app/Http/Controllers/talent/talent_jobpostingcontroller.php` (`unansweredSentOffers` only), `app/Http/Controllers/Api/Performance/PerformanceReviewController.php` (`bulk()` only), `app/Http/Controllers/talent/CandidateAssessmentResponseController.php`.
Added: `tests/Feature/Talent/ClosureBe5OfferValidityTest.php` (18 tests, 183 assertions), `tests/Feature/Talent/ClosureBe5BulkAdvanceTest.php` (9, 85), `tests/Feature/Talent/ClosureBe5AssessmentLinkTest.php` (6, 80).
**ONE FILE OUTSIDE THE LIST (lead: veto or keep):** `tests/Support/BuildsHiringStagesWorld.php` +2 lines (a `date('expires_at')` column on its hand-built `talent_offers`, which is in the create migration). Without it the six tests of `HiringStagesReadersTest` failed with "no such column talent_offers.expires_at", because the tracking page now reads that column. The file had no uncommitted edits of another session; no existing test file was edited.
All files keep their own line endings (all LF, checked with Python bytes against `git show HEAD:`).

Counts after the change: `tests/Feature/Talent` OK 710 tests / 5442 assertions (was 710 / 5418 with 6 failures in HiringStagesReadersTest before the one-line world fix; 677 tests before my 33); `tests/Feature/Performance` OK 502 / 4639; `tests/Unit/Audit` OK 123 / 2572; `tests/Unit/Events` OK 5 / 51. Also run, all OK: `OfferAcceptanceManagerTest` 15/45, `TalentAcquisitionRouteSecurityTest` 4/10, `ShiftSchedule/HireIntegrationTest` 11/62, `OnboardingStepWithReactorTest` 18/124, `EmployeeFactoryEmployeeNumberTest` 10/18, `Unit/MasterSetup/WiringLedgerHiringStagesTest` 16/783, `GroupZSourceGuardTest` 6/21, `SendSiteBaselineScanTest` 3/18.

How I checked: PHPUnit on in-memory sqlite, clock frozen (22 Dec 2026 10:00 UTC for item 1, 24 Dec for item 2), the real controllers and services; the hire used the real `EmployeeFactory::findByEmail` with a double for `create` and `issueInvite` (as BE-2 does); the letter step ran with dompdf, the link service and the mailer replaced (nothing rendered, stored or sent). Not run: a browser, any HTTP, any real database.

## 4. Seen and not fixed
- Readers outside my file list that still read the STORED `sent`: `talent_jobapplication::hasOpenOffer()` (an offer that ran out still counts as open, so it can still block moving or rejecting a candidate there), `TalentDashboardController.php:283,439-443` ("extended and not answered" counts it), `RecruitmentFunnelDetector.php:126` (already reads `expires_at < ...` for sent offers: it will start returning rows now that the date is written; probably intended, worth a look).
- `reject()` (HR withdrawing an offer) is deliberately unchanged: HR can still reject a sent offer that ran out, because its stored status is still `sent`.
- Bulk advance still does not stamp `self_submitted_at` when it moves a self-review on (CR1-8 mentions it; the brief asked only for the event).
- `talent_offers.expires_at` exists on dev and live: read in source (create migration; the offer-template world's SHOW COLUMNS comment of 22 Dec). I did not re-check it against the databases (rule: no real database).
- `tests/Security/DirectCallers/GroupZSitesTest.php` (outside the four folders): 58 of 103 tests error with `MissingAppKeyException: No application encryption key has been specified` at the HTTP kernel, before any of my code; environment, not caused by this change (I could not run it on the old code: no stash allowed).
- A candidate link (14 days) and an offer's last day (14 days after the send) are two clocks: a link re-issued late can outlive the offer; the page and the answer both check the offer's date, so it cannot be used after the last day.
