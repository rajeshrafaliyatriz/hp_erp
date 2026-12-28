# The interviewer programme in a real browser, on a real MariaDB (26 Dec 2026)

What was run, what it showed, what it found. Everything here happened on THIS computer: a local copy of the dev data, a clean checkout of the code, a throwaway application key. Nothing remote was written (live, dev and the company's file bucket were never touched; one read-only `SHOW CREATE TABLE` on live is named below). No real e-mail or message was sent.

Labels: **verified** = seen in this run; **read in source** = from the code, not run; **inferred** = a conclusion, not observed.

## 1. The rig

| Part | What it was |
|---|---|
| Database | The XAMPP MariaDB 10.4.32 of the earlier Talent runs (`127.0.0.1:3307`, database `hp_erp_e2e`, a copy of the dev data; tenant 6 had 48 applications, 22 interviews). Live is MariaDB 10.1.48: the DDL was written for it, and ran here on a newer server. |
| Back end | `php -S` (opcache on) from a clean checkout of `origin/Milan-2` plus my commits, a throwaway `APP_KEY`, mail to the `log` mailer, uploads to a local folder, the Communication floor `enforce`. |
| Front end | `next dev` on port 3080 from a private copy of the clean front-end checkout. Chromium through Playwright; two signed-in sessions made for the two logins the owner named on 21 Dec (an administrator and an employee, tenant 6, 3-hour tokens, deleted afterwards) and one NOT signed in (the guest). |
| Mail | Closed for every run except one. For the real send path the organisation's profile (the company's `smtp.gmail.com` on a copy of the dev data!) was first moved to a loopback sink on `127.0.0.1:2525` that keeps the message and delivers nowhere, the Communication floor was set to let only `@example.invalid` through, the gate was opened for that one run, then closed and the profile restored (`show` before and after: `smtp.gmail.com:587`, gate 0). |
| People | Synthetic: `Smoke Alpha` .. `Smoke Echo`, `.invalid` addresses, a one-page fake PDF. |

Tools: `tools/` (this folder): `smoke_env.sh`, `sapi.py`, `seed1..8.py`, `ui_*.cjs`, `local_mail_profile_smoke.php`, `smtp_sink_full.py`. They name the scratchpad of the day; read them as a recipe, adjust the paths.

## 2. The migrations on the clone (verified)

Applied in order: the earlier Talent ones the clone lacked (`2027_01_29_110000`, `130000`, `130100`, `140000`, `2027_02_03_100000`, `110000`), then ours: `090000`, `100000`, `110000`, `120000`, `140000` (data), `080000` (menu, last). **Each of ours was run twice** (its row in `migrations` deleted, then run again): no error, no duplicate.

| Before / after | Result |
|---|---|
| Rows | `talent_job_applications` 156, `talent_assessment_blueprints` 0, `talent_candidate_assessments` 0, `talent_interview_schedules` 71, `talent_evaluation_form` 64: **identical before and after** |
| Added, and nothing else | 5 verdict columns; round columns + the key swap `tab_tenant_jobrole_unique` to `tab_tenant_jobrole_round_unique` on the blueprints; 8 columns + `tca_round_attempt_uq` on the sittings; `mode`, `meeting_link`, `instructions` on the schedules; 5 columns + `tef_participant_uq` + `tef_interview_idx` on the scorecards; the new `talent_interview_interviewers` (4 keys, the access columns `ascii`) |
| Data | `g2g_notification_template` 40 to 42 rows, the same after the second run; the menu row `My Interviews` (id 520, parent 3, `/module/talent-management/my-interviews`) once, 12 rights rows on the clone's profiles, the same after the second run |

Evidence: `clone/clone_before_images.txt`, `clone/clone_after_images.txt` (SHOW CREATE TABLE and counts only, no row data), `clone/apply_clone_*.txt`.

## 3. The chain through the real routes (verified)

A role with a plan of two hand-written tests (Test 1 "Aptitude", pass mark 60 %; Test 2 "Reasoning", 70 %; five multiple-choice questions each), the candidates sitting through the PUBLIC routes.

- **A card is moved on by the rule only if it is already in Assessment.** The invitation does not move a card (the original rule of the code: `finaliseAndShortlist` moved only `status = Assessment`). HR drags the card first, as on the board.
- **Test sat with nothing answered**: 0 % against 60 %, "Not qualified", in the "Needs a decision" queue. Nothing rejects anybody.
- **E-mail off** (the real condition of the owner's second answer): Charlie passed Test 1 with 80 % (20 points over the bar); the rule could not send Test 2 ("Outbound email is disabled for this organisation") and said so in the server log; the candidate waited for a person ("Needs a decision", the button "Invite to test 2"). With the site address unreachable the same degrade, with the other reason. This is the design, seen.
- **A retake**: Alpha sat Test 1 again: attempt 2 passed with 100 %, attempt 1 was marked replaced and kept (the report and the results list show the current attempt only). HR sent Test 2 by hand (a copied link), Alpha passed it, and the rule recorded the verdict **Move to interview** (source "rule", reason "All tests passed") and the card moved to Interview Scheduled.
- **The real send path to the sink** (Delta): the invitation mail (to a `.invalid` address) read: "Hello Smoke, The next step in your application is a short assessment (Test 1 of 2). You can start it here: <link> This link is personal to you and expires on 2 Jan 2027. ..."; Delta passed Test 1 with 80 %; **the rule sent Test 2 by itself, by mail**, one message more in the sink; Delta passed it; verdict advance, card at Interview Scheduled.

## 4. The interviewers, the guest and HR (verified, API and browser)

- An interview with the employee on the panel, `mode` video, a meeting link and instructions; the employee's list and brief; the brief held none of the candidate's e-mail, mobile or expected salary (checked with the actual values); the scorecard: a draft saved by itself, a submit with five ratings, a recommendation and a comment; after it the page says it locks 24 hours after submitting.
- HR adds a guest (through the API and through the screen): "The details were not e-mailed. E-mail is not switched on for this organisation..." and the details are copied by hand. An employee asking for the passcode: 403.
- The public door: a wrong passcode answers the one sentence ("These details did not work, or the access has ended. Ask the hiring team for new ones."); the right one opens the brief (organisation, "Guest interviewer: <name>", access end date); no e-mail, mobile or salary; the others are a count only ("1 of 2 submitted" before the guest's own, "2 of 2" after; a guest never reads another scorecard).
- "Make new details": the OLD passcode answers 403 at once and the new one 200; "Switch off": 403.
- "Remind" with e-mail off: "E-mail is off for this organisation, so the reminder was not sent. Copy the details instead."
- The HR debrief: both scorecards side by side (criteria down, interviewers across), overall, comment, strengths, concerns, "Send back".
- The guest page: no sign-in shell, no AI helper, no call before "Open", `localStorage` empty, the session only in the tab's `sessionStorage`, "Close this page" empties it, a reload keeps the brief open without the passcode. Response headers of the page (dev server): `referrer-policy: no-referrer`, `x-robots-tag: noindex...`, `x-frame-options: DENY`, `frame-ancestors 'none'`, `nosniff`; the dev server overrides `cache-control` with its own `no-cache` (the production setting is pinned by `lib/share-kit/share-scans.test.ts`; a production build was not run, see 6).
- 390 px wide: the guest form and brief and My interviews do not scroll sideways.
- The resume link on the REAL storage adapter: with fake keys and a closed local port as the "bucket", `InterviewBrief::resumeLink` returned a presigned address of 300 seconds, path style, all `X-Amz-*` fields, and nothing of the stored public address. (On the clone's local disk the button says "The resume could not be opened. It may not be on file. Ask HR for it.": a local disk cannot sign. The check of the existence took 17 s here because the closed port makes the client retry.)

## 5. What it FOUND (5 real defects, all fixed with a test, 2 commits)

| # | Defect | Where it came from | Fix | Proof |
|---|---|---|---|---|
| 1 | **The list of exam templates was a 500**: `GET talent/assessment/blueprints` selects `s_user_jobrole.sector`, a column that table does not have on the clone, **the dev database, or live** (a read-only `SHOW CREATE TABLE s_user_jobrole` on live, 26 Dec 2026, 5,224 rows: `industries`, `department`, no `sector`). The screen read "No exam templates yet" and no plan card could be drawn. | Since the first version of the feature (`734556c1f`), not this work; the test world had given the table a `sector` column, which hid it. **Inferred for live**: the same query fails there too, so the templates screen of a host built like live has been showing "No exam templates yet". The live API itself was not called. | the column is asked for (`RecordSchema`), a host without it answers null | test fails with 500 on the old code, passes now (`TalentAssessmentRolesTest`) |
| 2 | "Sent to N candidates" counted a retake twice (5 for four people) | this work (wave 2) | count of different candidates | `TalentRoundInviteTest` |
| 3 | Every row of the Interviews tab read "Candidate" | the list endpoint never sent the name (before this work too) | `candidate_name`, one read | `InterviewScheduleFieldsTest` |
| 4 | An employee's panel left the guests out ("0 of 2 have submitted" under a panel of one) | this work (wave 3 added guests to the guest door only) | both doors list employees, then guests by name | `InterviewGuestBriefTest` |
| 5 | The guest page failed to hydrate on a reload (React "Hydration failed") | this work (wave 3) | first render is the form; a held session is noticed after mount | `interview-guest-page.test.tsx` (fails on the old page), two reloads in the browser, 0 page errors |

Commits: back end `aa9492b45`, front end `1f375d40` (hashes of the local branches; the integrated ones are in the hand-over).

## 6. Seen, NOT fixed (the owner's call; none blocks)

1. "Send the next test" still shows in a candidate's report after the LAST test is passed; pressing it gets the plain refusal "This candidate has already sat Reasoning test. Choose Retake...". Cleaner: hide it when no test is left (needs the plan size on the result).
2. "My interviews" lists an interview that ended this morning under "Upcoming" until midnight (it carries "Scorecard due"). The grouping is by day, by design.
3. After "Switch off" the Access details dialog still shows the dead link, ID and passcode and the buttons Copy all and Send e-mail (they cannot work). Cleaner: hide them and say "Make new details to switch it on again".

## 7. NOT covered by this run

A production `next build`; the guest's invitation e-mail through a real send (its wording is pinned by tests with a recording seam, never read from the sink); a competency test (the AI writes its paper: no model was called); the sweep (`talent:interview-sweep`) on real rows; real Vercel / live. After the live apply every one of these should be looked at once by a person (section 5 of `../DEPLOY-AND-APPLY.md`).

## 8. Files here

`images/` the screens (no passcode in any: the dialogs that show one were left out; the Interview ID filled into the phone form is a throwaway of the local copy and is not a secret by design, it is in the link), `clone/` the before / after images and apply logs, `tools/` the rig.

## 9. After the integration (verified)

The owner merged the other session's pull requests while this ran, so the commits were cherry-picked onto the new remote tips (no conflict) and the integrated back end was started again on the same copy of the dev data: `tools/check_integrated.py` ran 9 checks through the real routes and middleware and all passed (the guest door's one refusal; 401 without a token; the templates list 200 with both tests; the plan counts different candidates; the report of a candidate who passed both tests shows two rounds and the verdict advance; the interview list names the candidate; the employee's list and brief, the brief lists the guest on the panel; an employee asking for a passcode gets 403). The tokens were deleted, the servers stopped, the clone's mail profile and gate left as found.
