# Five-people unaided test: kit (goal cards, observer script, result table)

Protocol: `PLAN-APPROVED-2026-12-15.md` Part 7 item 10. Five HR or office people who use the Employee Directory but have NEVER opened Field settings, none from this build; one more person with a platform-owner login for card T2. They get the goal cards only, never the Gujarati guide (the guide tests the guide, not the screen). The owner supplies the people. **This test has NOT been run.**

## Before each session (observer, 5 minutes)
Sign the person in as an Administrator of a sentinel organisation (see `_evidence/e2e/fs_e2e_tokens.php`; tokens last 3 hours; never show the token). Remove fields left by the last person (Field settings > hide, or use a fresh organisation). Start the screen recording. Say only: "Please think aloud. I cannot help; if you get stuck, do what you would do at work."

## Goal cards (hand over one at a time, read aloud once)
- **T0 (5 seconds):** look at the opening screen of Field settings, then it is hidden. Ask: "What is this for? Which form does it change?" and "Where would you go to make Add employee ask for one more detail?"
- **T1:** "Add employee must ask for an Emergency Contact Number. Do it, then check that it worked."
- **T2 (platform-owner login):** "Make that question compulsory and offer it to every organisation." Probe afterwards: "Who sees it now?"
- **T3:** "Stop it showing on the form, but keep what people already typed."

## Observer rules
Do not answer questions, do not point, do not say "good". After 90 seconds without progress, rescue and mark it. Record every: request for help (a question, "is this right?", 30 seconds idle, leaving to look something up, a rescue), wrong click, the first click, and any critical error. A critical error is a wider scope than asked (T1: anything but this organisation only), a lost answer, or a field that is not on Add employee.

## Pass rule
T1 and T3: 4 of 5 finish with no request for help and no critical error. T2: 4 of 5 with at most one request. T0: 4 of 5 say "extra questions on a form" and name the form. Any critical error fails the round. Every request for help is a defect: fix, then repeat with five fresh people.

## How the database judges T1 / T2 / T3 (observer runs these read-only after the session)
T1: one active definition for `tbluser`, the label as typed, type Phone number or Short text (Number is logged: it drops a leading 0), scope this organisation, not required. T2: required = 1 and scope platform with no `common_to_all` (an offered field). T3: the definition is hidden (not deleted) and its answers still exist in `g2g_custom_field_values`.

## Result table (copy one row per person and card)
| person | card | done (Y/N) | seconds | requests for help | wrong clicks | first click | critical error | ease 1-7 | their words for "scope" and "hide" |
|---|---|---|---|---|---|---|---|---|---|
| P1 | T0 | | | | | | | | |
| P1 | T1 | | | | | | | | |
| P1 | T3 | | | | | | | | |
| P2 | T0 | | | | | | | | |
