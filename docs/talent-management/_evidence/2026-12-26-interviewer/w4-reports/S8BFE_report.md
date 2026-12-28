# S8BFE report (builder D-FE, wave 4, 28 Dec 2026): the resume helper (S8b front end) and the missing test of the ranking screen (S7a front end)

Tree edited: ONLY `D:\dev\w1-scratch\g2gv0` (HEAD 234b1efc, working tree). No git write command, no migrate / server / browser / network / database. The back end (`D:\dev\w1-scratch\hp_erp`, 43548cb15) was only read.
Two jobs, both finished. 4 real defects of the ranking screen were found and left as they are (tests marked `todo`, section 4). Nothing is half-done.

## 1. JOB 1: the resume helper

| Item | What changed (file:line) | The test |
|---|---|---|
| The helper (NEW) | `components/domain/talent/recruitment/open-application-resume.ts` (176 lines): `RESUME_NOT_OPENED` (line 26), `RESUME_TAB_REFUSED` (29), `resolveApplicationResume` (73), `openApplicationResume` (101), `downloadApplicationResume` (128), the hook `useApplicationResume` (154: holds the buttons while a press is answered, and keeps the sentence tagged with the button it belongs to) | `lib/talent/open-application-resume.test.tsx` (NEW, 47 tests) |
| The service call | `services/talent/recruitment.ts` line 21 (one import, marked `// slice S8B`) and lines 665-686 (block `BEGIN/END slice S8B`): `getApplicationResumeLink(applicationId)` = `GET /talent/applications/{id}/resume-link`, throws on any failure and on a url that is not http(s) | same file, section "the call" |
| The types | `types/recruitment.ts` lines 1052-1064 (block `slice S8B`): `ApplicationResumeLinkApi {url, expires_at, file_name}` | same |
| Consumer 1: the candidate drawer | `candidate-detail-panel.tsx`: import 39, hook 101, `resumeTarget` + `downloadResume` 159-164, the file-name icon "Open resume" 263, sentence under the resume row 273, "View Resume" / "Download Resume" 421-424 (+ sentence under the buttons 424) | the drawer section (5 tests) |
| Consumer 2: the Candidates row menu | `recruitment-center.tsx`: import 79, `openResume` 456-460 (failure goes into the existing `notice` dialog: title "The resume was not opened", the one sentence), menu item 1222 | the row-menu section (4 tests, through the real Recruitment screen and `recruitment-bulk-kit`) |
| Consumer 3: the candidate profile | `talent-profile-view.tsx`: import 17, hook 91, `resumeTarget` 118, header sentence 200, "Résumé" button 209, Documents "Open" 394 + sentence 404 | the profile section (4 tests) |
| `candidate-application-form.tsx` | NOT changed: it only uploads (`grep -rn "window.open" ... resume` finds nothing else) | a source scan in the test file (all of `components/` and `app/`) |

How it behaves (the order, as the test pins it):
1. A blank tab is opened INSIDE the press (`openBlankTab`, reused from `components/domain/talent/interviews/open-resume.ts`, not copied), before the server answers.
2. The signed address is asked for; when it comes, the tab is sent to it. The stored address is not touched.
3. When the call fails for ANY reason (older server 404 "route could not be found", the server's own 404s "The resume could not be opened. It may not be on file." and "Application not found.", 403, 500, a dropped connection, an answer that is not a web address) the tab is sent to the STORED address, exactly as before.
4. When there is neither, the empty tab is CLOSED and ONE sentence is said: "The resume could not be opened. It may not be on file." (the same words as the real route's 404; never the older server's words, never an address).
5. Only http / https is ever opened, signed or stored. A browser that refuses the tab: "Your browser did not open a new tab. Allow pop-ups for this site, then press the button again." A person who closed the tab meanwhile: nothing is sent, nothing is said.
6. "Download Resume" (drawer) also asks for the signed address (it would break on a private file otherwise) and then saves it with the same link-click as before; no tab. The cross-origin `download` attribute is ignored by browsers, which is today's behaviour; I did not change it.

Deliberate small additions the brief did not list (say if you disagree): (a) the buttons are disabled while a press is being answered (a double press cannot open two tabs or write two audit lines; the file-name icon got `disabled:opacity-50`); (b) a stored value that is not an absolute http(s) address (for example `see attachment`, a relative path, `javascript:`) is no longer opened and gets the sentence instead; today it would have been passed to `window.open`; (c) the `<p role="alert">` sentences are drawn only after a failure, so layout and words are unchanged otherwise.

## 2. JOB 2: the test of the ranking screen

Files (all NEW, all LF):
- `lib/talent/assessment-ranking.test.tsx` (66 tests): the screen, the compare dialog and the file, in the harness (manner of `candidate-report.test.tsx`), real `fetch`-level fake server.
- `lib/talent/assessment-ranking-logic.test.ts` (59 tests): the pure functions of `lib/talent/assessment-ranking.ts`, one by one.
- `lib/talent/assessment-ranking-kit.ts`: the four JSON blocks of `w4-reports/S7A_report.md` section 5, copied VERBATIM by a script (parsed and written back with 2 spaces; the generator is `scratchpad\w4\s8bfe\s8bfe_make_kit.js`). A test that needs another shape clones one and changes it in one place.

What is pinned (every item of the brief, each against the exact JSON): the "Ranking" pill between Results and Exam templates, nothing asked until opened, one `GET talent/assessment/ranking?job_id=1` per chosen posting (and a late answer for a posting that was left is thrown away); the table (rank, "tied", dash + sr-only "Not ranked", composite "93.3%" / "84.5%" / "95% so far" / "No result yet" and never 0, each test with a band mark in words and an icon, "Not sent yet", "Waiting for marks", "Not started", "Complete" / "Missing: Reasoning (not finished)", the decision, ranks 1, 1, 3); a composite pressed shows the server's formula, again hides it; Compare off with 0, 1 and 6 or 7 ticks with the sentence beside it (`aria-describedby`), on with 2 to 5; Compare calls `GET talent/assessment/compare?ids=1,2` in table order; the dialog (composite + formula, "1 (tied) of 2", "Not ranked" with no "of N", each test with its pass mark, "Level 4 (meets 4)", "Level 3 (1 below 4)", "Not measured", interviews as counts, sentinels for e-mail / mobile / salary / scorecard text never drawn, focus back on Compare); Export CSV (the exact text, `ranking-accountant-2026-12-28.csv` with the clock held, no e-mail / mobile / salary even when the row carries them, `= + - @` made safe, empty cells never 0, off with no rows); each block fails alone (postings list: server sentence + Try again + picker off; ranking: sentence + Try again then the table, 403 with no Try again, 404 "The ranking is not available for this posting." with no alert; comparison: sentence in the dialog + Try again, the table behind unharmed); the "Showing the first 500 of 520 candidates" note; no "score", "reject" or "!" in the page.

## 3. The commands and their results

All with `cd /d/dev/w1-scratch/g2gv0`, one process at a time:
- `node --import tsx --test lib/talent/open-application-resume.test.tsx`: 47 tests, 47 pass.
- `node --import tsx --test lib/talent/assessment-ranking.test.tsx`: 66 tests, 63 pass, 0 fail, 3 todo (defects, section 4).
- `node --import tsx --test lib/talent/assessment-ranking-logic.test.ts`: 59 tests, 58 pass, 0 fail, 1 todo.
- Existing tests of the screens I touched, all green: batch A (`candidate-report`, `candidate-report-row-action`, `closure-fe1-recruitment-screen`, `finish-ui-t1-recruitment-default`, `lib/talent-recruitment-screen`, `focus-return`, `recruitment-a11y`, `closure-fe2-red-tint`, `closure-fe1-recruitment-logic`): 70 pass. Batch B (`finish-fe3a-candidate-link`, `-consent`, `-interview-cancel`, `my-interviews`, `interview-guest-page`, `finish-r2-filters-f1b`, `phone-layout`, 5 `recruitment-bulk-*`, 2 `recruitment-hiring-stages*`, `interview-access-dialog`, `interview-tab-guests`, `interview-tab-scorecards`): 320 pass. `lib/competency/cmB-candidate-assessments-home` passes; `lib/platform/registry-onboarding.test.tsx` has its 2 KNOWN red tests (baseline, not mine).
- ESLint (`node node_modules/eslint/bin/eslint.js`) on every file I changed or made, including the three shared files: clean.
- `node node_modules/typescript/bin/tsc --noEmit -p .` ran TWICE (it took under a minute): the first showed 2 errors in my resume test (an `assert.rejects(..., undefined, ...)` and an array narrowed to `never[]` by `assert.deepEqual`), fixed; the second: 15 errors, none in my files: the 13 baseline ones plus 2 in `lib/talent/assessment-timer-page.test.tsx` (B2's file: `deadline_at` on a union type, lines 105).
- Line endings: `candidate-detail-panel.tsx`, `recruitment-center.tsx`, `talent-profile-view.tsx`, `services/talent/recruitment.ts`, `types/recruitment.ts` are CRLF in this tree and stay CRLF (0 bare LF, checked by bytes with `scratchpad\w4\s8bfe\s8bfe_bytes.js`); my 5 new files are LF.

## 4. DEFECTS OF THE RANKING SCREEN found by the tests and NOT fixed (the lead decides)

Each has a test marked `{ todo: ... }`: it runs in every run, shows as `# TODO`, and does not turn the run red. When the screen is fixed, delete the `todo` option.
1. `lib/talent/assessment-ranking.ts:48` `missingReasonText` uses `reason in MISSING_REASON_WORDS`; `in` also finds inherited names, so a reason `toString` / `constructor` comes back as a function, not "no result". The server only sends 4 codes, so nothing shows today. Fix: `Object.hasOwn(MISSING_REASON_WORDS, reason)`. Test: `assessment-ranking-logic.test.ts` "reads a reason that is a name every object has".
2. `components/domain/talent/recruitment/assessment-ranking.tsx:159-164`: the postings block always draws Try again, also for a 403 (the file's own header and the ranking block, line 224, say a refusal has no Try again). Test: "says a refusal (403) once, with no Try again, which would only repeat it".
3. `components/domain/talent/recruitment/assessment-compare-dialog.tsx:91-93 and 122-127`: the dialog keeps only the message of a failure, not that it was a 403, and always draws Try again. Test: "says a refusal (403) once, with no Try again" in "the comparison fails on its own".
4. `assessment-ranking.tsx:93, 121, 126`: the key of an answer is `${jobId}#${attempt}`, so choosing the SAME posting again (A, then B, then A) brings the old ticks back on a freshly read table; an id no longer in the list still counts towards the two to five and the server would answer 422. Test: "does not bring the ticks of a posting back when it is chosen again later".

A wording point, not a defect: the brief says the partial composite reads "62%, so far"; the screen says "62% so far" (no comma; `lib/talent/assessment-ranking.ts:74`). I pinned what the screen does (`assessment-ranking-logic.test.ts` "marks a candidate with a test still to do", and the `... so far` cells in `assessment-ranking.test.tsx`). If the comma is wanted it is one character plus those assertions.

## 5. Not done, not run, and what I saw and did not fix

- NOT RUN: any mutant of the screens or of the helper (I changed no committed screen, to keep other builders' runs clean; my tests' bite is shown by the 4 `todo` tests failing for the right reasons, and by the exact-text assertions); the whole test suite; a browser (nothing was seen in a real browser: the resume tabs and the pop-up blocker behave as the interviewer's helper does, but that is not proven here); `lib/talent/finish-r2-assessment-screen`, `rounds-plan`, `rounds-results` (they test `cm-candidate-assessments.tsx`, which I did not touch and B2 does).
- NOT DONE: nothing of the two jobs. `candidate-application-form.tsx` needed no change.
- The ranking test mounts the parent screen (`CmCandidateAssessments`) with its own service calls replaced by `mock.method`, as `finish-r2-assessment-screen.test.tsx` does; only the Ranking view's calls go through the fake `fetch`.
- The HR report's resume address: `CandidatePack` (HR audience) still returns the stored PUBLIC `resume.url` (S8B report, point 1). No front-end screen reads it (`CandidateReportApi` does not even model it), so nothing needs to change here; the three screens use the signed link.
- The route's audit line `candidate_resume_opened` is written for every address the server hands out; the helper asks once per press (the test pins that), so one press is one line.
- Fallback caveat to know: a 403 or a server error from the link route also falls back to the STORED address (the brief says "if the call fails"). Once files are private the stored address is refused by the store, so the person would see the store's own error page in the tab; the sentence is said only when there is no usable stored address at all.

## 6. Files

Created (LF): `components/domain/talent/recruitment/open-application-resume.ts`; `lib/talent/open-application-resume.test.tsx`; `lib/talent/assessment-ranking.test.tsx`; `lib/talent/assessment-ranking-logic.test.ts`; `lib/talent/assessment-ranking-kit.ts`.
Changed (CRLF kept; my hunks only): `components/domain/talent/recruitment/candidate-detail-panel.tsx`; `components/domain/talent/recruitment/recruitment-center.tsx`; `components/domain/talent/profile/talent-profile-view.tsx`; `services/talent/recruitment.ts` (import line + block S8B); `types/recruitment.ts` (block S8B).
Deleted: none (a throwaway `lib/talent/s8bfe-debug.test.tsx` I made to read one answer was removed again).
Scratch (all prefixed `s8bfe_`): `scratchpad\w4\s8bfe\` holds the byte checker, the kit generator, a replace script and the raw outputs of every run listed above.
