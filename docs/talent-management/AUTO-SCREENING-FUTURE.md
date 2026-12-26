# Auto-screening of public applications: a place kept for the future (22 Dec 2026)

**Owner decision (22 Dec, in his words: "rakhvano che, ek jagya future ma jarur padi hoi to kaam lage"): do NOT build it now. Keep a place, so that if it is needed later the work starts from here.** Nothing in the product screens a candidate automatically today, and no code calls an AI provider on an application. This file is the whole "place": where it would plug in, what already exists, and what has to be decided first.

## What exists today [read in source, 22 Dec]
- `talent_screening_results` (model `talent_screening_results`, route `POST talent-screening-results`, `GET talent-screening-results/candidate/{id}`): the result of a screening run for one candidate (competency match, cultural fit, predicted success, overall fit score, ranking score, skill gaps, strengths, recommendation, `deepseek_analysis`). It is written when a person on the HR side runs a screening from the candidate screen, never by the system on its own.
- `ResumeScreeningController` (`talent/resume-screenings`): a reviewer's own manual resume review (reviewer name, notes). Separate from the table above.
- The public application path: `CareersController::apply()` stores the application, mints the candidate's tracking link (`ApplicationTrackingService`) and sends the confirmation e-mail when the organisation's mail gate allows it. Every application from the careers page goes through it; HR's own "Candidate Apply" form goes through `POST /job-applications`.

## Where it would plug in
Right after `CareersController::apply()` has saved the application (and nowhere in the browser): a queued job on the server that is only dispatched when the organisation has switched it on. Writing its output into `talent_screening_results` keeps the existing candidate screen working with no change.

## What must be decided before anyone builds it (explain each to the owner in simple Gujarati with an example, then record the answer here)
1. **Switch:** per organisation, default OFF, switched by an administrator (a column on the organisation's settings or a Master Setup control). Administration > Configuration was retired on 25 Dec 2026 (Administration keeps only the Hiring team and Templates; see ADMINISTRATION-SLIMMED-2026-12-25.md), so the future switch's home is Master Setup.
2. **Consent:** a sentence on the public application form that tells the candidate their application may be read by an automatic tool, stored with the time and the wording's version. No consent, no screening.
3. **Cost cap:** a monthly limit per organisation and a limit per run; when the cap is reached the application is simply not screened and HR sees "not screened (limit reached)".
4. **Human review:** the score is a suggestion shown with its reasons; it never rejects, moves a stage or e-mails a candidate by itself; a person decides.
5. **Data kept and deleted:** how long the analysis is kept and how a candidate's data is deleted on request (India's DPDP Rules 2025: read the official text, not a summary).
6. **Provider and privacy:** which model (see the memory note on the DeepSeek model and budget, which must be re-verified), and only the text that is needed is sent (no photo, no contact details).
7. **Records:** a table of runs (who or what ran it, when, tokens and cost, result) and tests that never call the provider.

## Not built (so nobody assumes otherwise)
No switch, no consent text, no job, no cost cap, no run table, no provider call. The build order item 5 is closed as "kept for the future" by this file.
