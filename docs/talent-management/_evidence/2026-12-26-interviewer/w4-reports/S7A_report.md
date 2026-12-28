# S7a report (builder A, wave 4): the composite, the ranking, the comparison and the CSV

Written at the owner's SAFE STOP, 26 Dec 2026. Nothing was committed, pushed, migrated or run against a real database. I edited only `D:\dev\w1-scratch\hp_erp` and `D:\dev\w1-scratch\g2gv0`.

## 0. The state in one paragraph

BACK END: finished and tested (5 test files green, every PHP file passes `php -l`). FRONT END: every file of the brief is written and ESLint-clean, but the front end has NOT been type-checked (`tsc` not run), and its own test file `lib/talent/assessment-ranking.test.tsx` was NOT STARTED. The 4 existing front-end test files that mount the edited screen WERE re-run after my 10-line edit of `cm-candidate-assessments.tsx` and are green (43 tests, see the FRONT END part of section 1), so the tree breaks nothing that existed. No half-done edit is left in any file.

## 1. Per file

### BACK END (`D:\dev\w1-scratch\hp_erp`)

FINISHED AND TESTED
- `app/Services/Talent/CandidateComposite.php` (NEW, 278 lines). The pure rule `of($rounds, $plan)`, `planOf($jobroleId, $tenantId)` (the plan's names), `decided()`, `reasonOf()`, `number()`. Tested by `CandidateCompositeTest`.
- `app/Services/Talent/CandidateRanking.php` (NEW, 792 lines). `ranking($jobId, $tenantId)` and `compare($ids, $tenantId)`. Reads a posting in 7 data queries whatever the number of candidates (the pack's rules for the current attempt, the pass mark, the band and the test name are COPIED, because the pack is not my file; a parity test fails if they ever differ). Tested by `CandidateRankingTest`.
- `app/Http/Controllers/Api/Talent/CandidateRankingController.php` (NEW, 125 lines). `ranking()` and `compare()`. Tested through the real routes, gate and tokens.
- `routes/talent_assessment.php` lines 62-70: my block `// ---- BEGIN ... slice S7A ----` / `// ---- END ... ----` with the two GET routes, `profile:admin,hr,recruiter`. I used fully qualified controller names so I did not touch the shared `use` lines. (The blocks of S8B and S7B-BE below mine are the other builders'.)
- `app/Services/Talent/CandidatePack.php` line 173 (a 5-line hunk inside `for()`, after `$assessment = ...`): `if ($hr) { $assessment['composite'] = CandidateComposite::of(...) }`. HR only. The interviewer audience is unchanged (the allow-list was not touched; asserted by sentinel scans).
- `tests/Feature/Talent/CandidatePackTest.php` (EXISTING file, 2 assertions changed, lines 589-591 and 791). Both asserted that the composite did NOT exist yet ("the composite is slice S7" and an exact-keys check of an HR pack with no test). This slice adds the composite on purpose, so they now assert that it is there (and has no figure when nothing was sat). The interviewer-side assertions in that file are untouched and green. PLEASE LOOK AT THESE TWO HUNKS: they are the only edits I made to an existing test.
- `tests/Support/BuildsTalentRankingWorld.php` (NEW, 105 lines): my own support trait on top of `BuildsTalentRoundsWorld` (no existing kit was edited).
- `tests/Feature/Talent/CandidateCompositeTest.php` (NEW, 345 lines, 20 tests).
- `tests/Feature/Talent/CandidateRankingTest.php` (NEW, 852 lines, 31 tests).
- `config/menu_rights_enforcement.php`: NO CHANGE NEEDED. There is no `api/talent/assessment/*` rule, and none is needed: `App\Support\MenuRightsEnforcement` returns early for a safe method (`isMethodSafe()`), so it judges writes only, and both new routes are GET reads. For the same reason there is no audit declaration (nothing is written).

WRITTEN BUT NOT TESTED: none in the back end.
HALF-DONE: none.
NOT STARTED: none.

Commands run (each from `cd /d/dev/w1-scratch/hp_erp`, with `export APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"`, one process at a time) and results:

| Command | Result |
|---|---|
| `php -d memory_limit=1G vendor/phpunit/phpunit/phpunit tests/Feature/Talent/CandidateCompositeTest.php --no-coverage --colors=never` | OK (20 tests, 136 assertions) |
| the same for `tests/Feature/Talent/CandidateRankingTest.php` | OK (31 tests, 457 assertions) |
| the same for `tests/Feature/Talent/CandidatePackTest.php` (after my 2 assertion edits) | OK (37 tests, 586 assertions) |
| the same for `tests/Feature/Talent/CandidateReportRoutesTest.php` | OK (12 tests, 119 assertions) |
| the same for `tests/Feature/Talent/MyInterviewsTest.php` | OK (60 tests, 501 assertions) |
| `php -l` on all 9 PHP files I created or changed | no syntax errors |

Not run (outside my brief, so I did not): any other test file, in particular the ones that read the pack (`MyInterviewsAssessmentTest`, `TalentRoundChainTest`, `ShortlistVerdictTest`, `InterviewGuestBriefTest`, `CandidatePackScorecardCountTest`) and the route-scanning tests. The only existing assertions I know of that looked at the exact keys of an HR assessment block were the two in `CandidatePackTest` (found by grep over `tests/Feature/Talent`).

What the tests prove (the numbers are worked out by hand in the test headers):
- The formula on 0, 1, 2 and 3 decided rounds (the brief's example `(Aptitude 80% x 1 + Reasoning 100% x 2) / 3 = 93.3%` is an exact assertion); weights 0, 1 and 0.5; every weight 0 is null; a negative weight counts as 0.
- A missing round is listed with its reason (`not_sent`, `in_progress`, `awaiting_marks`, `no_result`) and is never counted as 0 or guessed; `complete` only when every plan test is decided (a failed test is decided); a superseded attempt is ignored; the weight is the one frozen on the sitting.
- Ranking: a tie reads 1, 1, 3; Farid (both tests failed, complete) is ranked 4th; the incomplete ones come after, alphabetical, with `rank: null`; one posting only; a deleted candidate and one with no sitting are not listed; another organisation's posting, a missing one and a deleted one are the same 404; no `job_id` or a strange one is a plain 422; the list is cut at 500 with `truncated: true` while the numbers are over all 501.
- The ranking AGREES WITH THE PACK: for 8 candidates (one with a retake, one legacy sitting with no test number, one waiting for a mark) each row's composite and each round's name, state, band, qualified, percent, pass mark, weight and attempt equal what `CandidatePack::for(... HR)` says.
- Compare: two to five of ONE posting in the order of the ranking, rank "as in the ranking of that posting" (Chitra is 3rd, not 2nd), competencies as one union list with the same order for every candidate and `level: null` where not measured, the interview side as counts only (and the same `scorecards_in` as the pack's `scorecards.count`), on a host that keeps every feedback row and on one that knows who wrote a scorecard. Refused: one id, the same id twice, six or eight ids, a word, a decimal, 0, a negative, an empty entry (all one 422 sentence); ids of two postings (422, another sentence); a missing, deleted or other-organisation id (one 404 body).
- The gate: no token 401, an employee 403, administrator / HR / recruiter 200, both routes; reading writes nothing and leaks no e-mail, mobile, salary, resume address or token hash.
- The interviewer's pack for a candidate who HAS a composite and a rank: still exactly `rounds_total, complete, rounds`; a sentinel scan finds none of `composite`, `formula`, `rank`, `tied`, `parts`, `missing`, `percent`, `weight`, `93.3`.
- Queries: for 3, 30 and 120 candidates the ranking makes the SAME number of queries (98 on this sqlite: 7 data queries + 91 `RecordSchema` schema probes, which sqlite asks every time and MariaDB memoizes per process). The test asserts equality between 3 and 30 candidates, through the service and through the route, and a bound of 120.
- A host without the round columns (the rounds migration rolled back) and a host without the shortlist columns (`verdict: null`) answer 200 with what they have.

### FRONT END (`D:\dev\w1-scratch\g2gv0`)

NOTE ON LINE ENDINGS: the contract says the front-end files are LF, but in this tree `types/recruitment.ts`, `services/talent/recruitment.ts` and `components/domain/competency/cm-candidate-assessments.tsx` are CRLF in the working tree (`git ls-files --eol`: `i/lf w/crlf`). I edited them with a small Node script (`...\scratchpad\w4\S7A\S7A_apply_edits.js`) that keeps CRLF and refuses an anchor that is not unique; after each edit the count of bare LF was 0 (checked by bytes). The three NEW front-end files are LF.

TESTED (EXISTING tests, re-run after my edit of the screen; `cd /d/dev/w1-scratch/g2gv0`, `node --import tsx --test <files>`):
- `lib/talent/finish-r2-assessment-screen.test.tsx`: 15 pass, 0 fail.
- `lib/talent/rounds-plan.test.tsx`, `lib/talent/rounds-results.test.tsx`, `lib/competency/cmB-candidate-assessments-home.test.tsx` (run together): 28 pass, 0 fail.
That proves the third pill and the conditional count did not disturb the Results and Exam templates views. It does NOT prove anything about the new Ranking view itself, which has no test yet.

WRITTEN, ESLint CLEAN (`node node_modules/eslint/bin/eslint.js` on all six files printed nothing), BUT NOT TYPE-CHECKED AND NOT TESTED (the new view, its dialog, the pure lib, the service methods and the types):
- `lib/talent/assessment-ranking.ts` (NEW, 186 lines). Pure parts: the words (`missingReasonText`, `completeText`, `rankText`, `compositeText`, `testCellText`, `verdictText`, `levelText`, `interviewCountText`, `recommendationsText`), `compareState(ticked)` (2 to 5, with the reason sentence), `formulaLine`, the CSV (`csvFigure`, `rankingCsvColumns(tests, position)`, `rankingCsv(data)`), `cleanFileWord`, `rankingFileName(title, date)` = `ranking-<posting title>-<YYYY-MM-DD>.csv`. Nothing in it computes a figure; it reuses the report's band, decision and percent words from `candidate-report-format.ts` (not duplicated). The CSV goes through `toCsv` / `downloadCsv` of `lib/export-csv.ts`, so every cell, header included, is made safe against a leading `=`, `+`, `-`, `@`; columns are Rank, Candidate, Position, each test's percent, Composite, Complete, Decision (blank, never 0, when the server sent no figure; no e-mail, mobile or salary).
- `components/domain/talent/recruitment/assessment-ranking.tsx` (NEW, 330 lines). The view: a posting picker, Compare (enabled with 2 to 5 ticks, the reason in text beside it), Export CSV, the table (tick, Rank, Candidate, Composite, one column per test with the percent and a small band mark, Complete or `Missing: Reasoning (not sent yet)`, Decision), the formula line of the chosen row (press a composite) or the general sentence, and the note "A candidate with a test still to do is listed but not ranked." Its own loading, error (with Try again; a refusal has none), empty and "not available" states in a `Panel`.
- `components/domain/talent/recruitment/assessment-compare-dialog.tsx` (NEW, 239 lines). The dialog (the app's `Dialog`, focus returned by `hooks/use-return-focus`): candidates across; composite and rank ("2 of 7"), each test with pass mark and band mark, each competency (`Level 3 (1 below 4)` / `Not measured`), the decision, the interviews as counts. Asks the server itself when opened; own loading and error with the server's sentence and Try again. Also exports `BandMark` and `TestCell` (used by the table).
- `services/talent/recruitment.ts`: line 20 (one import, marked `// slice S7A`) and lines 639-661 (my block `// ---- BEGIN slice S7A ... END slice S7A ----` inside `recruitmentService`): `getAssessmentRanking(jobId)` (a 404 answers `null` = "not available here"; anything else is thrown) and `compareAssessmentCandidates(ids)` (the server's own sentence is thrown on a refusal).
- `types/recruitment.ts` lines 935-1050: my block `// ---- BEGIN slice S7A ... END slice S7A ----` (CompositeApi, RankingRowApi, RankingTestApi, AssessmentRankingApi, CompareCandidateApi, AssessmentComparisonApi and the pieces). I did NOT touch `CandidateReportApi` (an existing interface): the HR report's `assessment` type has no `composite` yet.
- `components/domain/competency/cm-candidate-assessments.tsx` (10 lines changed: 7 inserted, 3 replaced): the import (line 46), the state type (line 201: `'results' | 'templates' | 'ranking'`), the third pill between Results and Exam templates (line 518, it has no count, so the count `<span>` is now `{count !== null && ...}`), and the mount (lines 539-541: `{view === 'ranking' ? (<AssessmentRanking />) : view === 'results' ? (` ... the rest of the ternary is unchanged).

HALF-DONE: none.

NOT STARTED:
- `lib/talent/assessment-ranking.test.tsx` (brief item 10).
- the scoped `tsc` (once, at the end; read only errors in my files; the 13 known errors in other files are the baseline).

## 2. What I decided where the brief left room (say if you disagree)

1. "Decided" = the pack's own word: a round whose band is not `pending` (graded against its pass mark) and that has a percent. A paper waiting for a mark, a test in progress and a test never sent are not decided. A part whose partial percent exists (a submitted paper) is NOT a part.
2. The composite's `complete` is NOT the pack's `assessment.complete`. The pack's asks "passed every test"; the composite's asks "every test of the plan DECIDED" (a failed test is decided, so the candidate is ranked below the others). Two words, one place each; the composite's docblock says so.
3. A decided round the plan no longer has (a paused or removed test) still counts as a part and never blocks `complete`; an undecided one of those is not listed under `missing`. A role with no plan waits for every test the candidate sat.
4. Ties are decided on the two-decimal composite a screen shows; inside a tie the names are alphabetical; the incomplete candidates are alphabetical after the ranked ones (a partial composite is shown, never ranked). A candidate who is complete but has no figure (every weight 0) has no rank either.
5. `rows` is cut at 500 but `total`, `summary` and every rank are over everyone (`truncated: true` says so).
6. Compare answers the candidates in the order of the ranking. Interview `count` = interviews that are not cancelled (and not deleted); `scorecards_in` = `InterviewScorecardStats::block()['count']` (the pack's own number); `recommendations` counts the four words only (`hire` / `maybe` / `no-hire` of the old rows are in `scorecards_in` and in none of the four).
7. When one competency was measured by more than one of a candidate's tests, the test that measured it on more items counts (the later test when equal).
8. The posting picker on the front end lists ALL postings (`recruitmentService.getJobs()`), sorted by title with the department: the brief says "the postings that have a plan", but no existing endpoint maps a posting to its job role on the front end (`JobPostingApi` has no `jobrole_id`; the results report's `jobs` is `{id, title}` only). The server answers a posting with no plan and no sitting with an empty list and an empty `tests`, and the view says so in words. A cheap upgrade later: let the ranking route (or the results report's `jobs`) say how many tests and candidates each posting has.

## 3. Seen and not fixed

- The front-end working tree is CRLF although the contract says LF (see above). Python is not usable in this shell (the Windows Store shim answers), so I checked bytes with node (`...\scratchpad\w4\S7A\S7A_bytes.js <files>`).
- Another builder's blocks are in the same files now (S8B's resume link and S7B-BE's timer routes in `routes/talent_assessment.php`; `CandidateAssessmentResponseController`, `InterviewBrief`, `RoundSchema` changed in the back end). I did not touch them; my tests ran with them present.
- JSON: a whole-number float travels without its `.0` (`80`, not `80.0`), as everywhere in this API. The tests compare through `json_encode` for that reason (`null` stays distinct from 0).
- `CandidateReportApi` (front end) has no `composite` key and the HR report screen does not show the composite: not in this brief.
- Two throwaway tests live ONLY in my scratch folder (not in the repository): `...\scratchpad\w4\S7A\S7ADumpJsonTest.php` (writes the JSON below) and `S7ACountQueriesTest.php` (counted the queries). They can be run by path with PHPUnit if somebody wants the numbers again.

## 4. For the next person, in this order

1. (DONE at the safe stop, nothing to do unless you change the screen again.) The four existing files that mount the edited screen are green: `lib/talent/finish-r2-assessment-screen.test.tsx` (15), `lib/talent/rounds-plan.test.tsx`, `lib/talent/rounds-results.test.tsx` and `lib/competency/cmB-candidate-assessments-home.test.tsx` (28 together). I did not run the other `cmB-*` files.
2. Write `lib/talent/assessment-ranking.test.tsx`: the harness is `lib/screen-access/harness.ts` plus `lib/scaffolds/dom-test-kit.ts` (see `lib/talent/finish-r2-assessment-screen.test.tsx` for the pattern: `require` the component inside the test, `mock.method(recruitmentService, 'getJobs' | 'getAssessmentRanking' | 'compareAssessmentCandidates', ...)`, the app's `Select` is a `role="combobox"` button with `[role="option"]` items in a portal). Planned cases from the brief: the view lists, ranks, ties and an incomplete row with no rank; Compare disabled with its reason (0, 1, 6 ticks) and enabled at 2 to 5; the dialog (ids passed in table order, the server's sentence on a refusal, Try again, focus back on Compare); the CSV text of a small table including a candidate whose name starts with `=` (use `rankingCsv(data)` and `rankingCsvColumns` directly; the file name with `rankingFileName`); an unavailable (null) answer; the mount through `CmCandidateAssessments` by pressing the Ranking pill.
3. `node node_modules/eslint/bin/eslint.js` on the new test; then the scoped `node node_modules/typescript/bin/tsc --noEmit -p .` once (about 3 minutes) and read only the errors in my files.

## 5. The exact JSON of the two new routes

Both answer `{status: 1, data: {...}}`; an error is `{status: 0, message, data: null}`. Both are `GET`, behind `profile:admin,hr,recruiter` (no token 401, an employee 403). The numbers below are what the routes really answered in a throwaway test with three candidates: Anna (80 and 100), Bella (100 and 90, decision Hold) and Dev (95, and the second test sent but not started), the plan Aptitude (weight 1) and Reasoning (weight 2), each pass mark 60; Anna has two interviews (one cancelled) and three scorecards (Strong yes, Yes, No) and two competencies measured; Bella one. (The files are `S7A_ranking.json`, `S7A_compare.json`, `S7A_empty.json`, `S7A_errors.json` in the same scratch folder.)

Rules of the fields: `rank` is null for a candidate who is not complete; `tied` is true when another candidate shares the rank; `composite.percent` is null (never 0) when nothing is decided, and is a PARTIAL figure when `complete` is false (the screen marks it "so far"); `composite.missing[].reason` is one of `not_sent`, `in_progress`, `awaiting_marks`, `no_result`; `rounds` holds only the tests the candidate was sent (a test that was not sent is in `composite.missing`); `verdict` is null on a host without the decision columns; `tests` is the plan (`in_plan: true`) plus any test candidates sat that the plan no longer has (`in_plan: false`); in the comparison `competencies` is the same list in the same order for every candidate, `level`/`gap` null when not measured; `rows` is cut at `limit` (500).

Errors: ranking without `job_id` or with a strange one: 422 `Choose a job posting.`; a posting of another organisation, a missing or a deleted one: 404 `Job posting not found.`. Compare: not two to five distinct ids (or a value that is not an id): 422 `Choose two to five candidates to compare.`; ids of two postings (or one with no posting): 422 `Only candidates who applied for the same job posting can be compared.`; a missing, deleted or other-organisation id: 404 `Application not found.`

### GET /api/talent/assessment/ranking?job_id=1 (three candidates)

```json
{
    "status": 1,
    "data": {
        "job": {
            "id": 1,
            "title": "Accountant",
            "jobrole_id": 101
        },
        "tests": [
            {
                "round_no": 1,
                "name": "Aptitude",
                "weight": 1,
                "pass_percent": 60,
                "in_plan": true
            },
            {
                "round_no": 2,
                "name": "Reasoning",
                "weight": 2,
                "pass_percent": 60,
                "in_plan": true
            }
        ],
        "rows": [
            {
                "application_id": 1,
                "candidate": "Anna Aardvark",
                "status": "Assessment",
                "stage": "Assessment",
                "rank": 1,
                "tied": true,
                "composite": {
                    "percent": 93.33,
                    "complete": true,
                    "parts": [
                        {
                            "round_no": 1,
                            "name": "Aptitude",
                            "percent": 80,
                            "weight": 1
                        },
                        {
                            "round_no": 2,
                            "name": "Reasoning",
                            "percent": 100,
                            "weight": 2
                        }
                    ],
                    "missing": [],
                    "formula": "(Aptitude 80% x 1 + Reasoning 100% x 2) / 3 = 93.3%"
                },
                "rounds": [
                    {
                        "round_no": 1,
                        "name": "Aptitude",
                        "state": "graded",
                        "band": "strong",
                        "qualified": true,
                        "percent": 80,
                        "pass_percent": 60,
                        "weight": 1,
                        "attempt_no": 1
                    },
                    {
                        "round_no": 2,
                        "name": "Reasoning",
                        "state": "graded",
                        "band": "strong",
                        "qualified": true,
                        "percent": 100,
                        "pass_percent": 60,
                        "weight": 2,
                        "attempt_no": 1
                    }
                ],
                "verdict": {
                    "value": null,
                    "label": "No decision yet"
                }
            },
            {
                "application_id": 2,
                "candidate": "Bella Bishop",
                "status": "Assessment",
                "stage": "Assessment",
                "rank": 1,
                "tied": true,
                "composite": {
                    "percent": 93.33,
                    "complete": true,
                    "parts": [
                        {
                            "round_no": 1,
                            "name": "Aptitude",
                            "percent": 100,
                            "weight": 1
                        },
                        {
                            "round_no": 2,
                            "name": "Reasoning",
                            "percent": 90,
                            "weight": 2
                        }
                    ],
                    "missing": [],
                    "formula": "(Aptitude 100% x 1 + Reasoning 90% x 2) / 3 = 93.3%"
                },
                "rounds": [
                    {
                        "round_no": 1,
                        "name": "Aptitude",
                        "state": "graded",
                        "band": "strong",
                        "qualified": true,
                        "percent": 100,
                        "pass_percent": 60,
                        "weight": 1,
                        "attempt_no": 1
                    },
                    {
                        "round_no": 2,
                        "name": "Reasoning",
                        "state": "graded",
                        "band": "strong",
                        "qualified": true,
                        "percent": 90,
                        "pass_percent": 60,
                        "weight": 2,
                        "attempt_no": 1
                    }
                ],
                "verdict": {
                    "value": "hold",
                    "label": "Hold"
                }
            },
            {
                "application_id": 3,
                "candidate": "Dev Dutta",
                "status": "Assessment",
                "stage": "Assessment",
                "rank": null,
                "tied": false,
                "composite": {
                    "percent": 95,
                    "complete": false,
                    "parts": [
                        {
                            "round_no": 1,
                            "name": "Aptitude",
                            "percent": 95,
                            "weight": 1
                        }
                    ],
                    "missing": [
                        {
                            "round_no": 2,
                            "name": "Reasoning",
                            "reason": "in_progress"
                        }
                    ],
                    "formula": "(Aptitude 95% x 1) / 1 = 95%"
                },
                "rounds": [
                    {
                        "round_no": 1,
                        "name": "Aptitude",
                        "state": "graded",
                        "band": "strong",
                        "qualified": true,
                        "percent": 95,
                        "pass_percent": 60,
                        "weight": 1,
                        "attempt_no": 1
                    },
                    {
                        "round_no": 2,
                        "name": "Reasoning",
                        "state": "invited",
                        "band": "pending",
                        "qualified": null,
                        "percent": null,
                        "pass_percent": 60,
                        "weight": 2,
                        "attempt_no": 1
                    }
                ],
                "verdict": {
                    "value": null,
                    "label": "No decision yet"
                }
            }
        ],
        "summary": {
            "candidates": 3,
            "ranked": 2,
            "not_ranked": 1
        },
        "total": 3,
        "limit": 500,
        "truncated": false
    }
}
```

### GET /api/talent/assessment/compare?ids=3,1,2 (the same three; answered best rank first)

```json
{
    "status": 1,
    "data": {
        "job": {
            "id": 1,
            "title": "Accountant",
            "jobrole_id": 101
        },
        "tests": [
            {
                "round_no": 1,
                "name": "Aptitude",
                "weight": 1,
                "pass_percent": 60,
                "in_plan": true
            },
            {
                "round_no": 2,
                "name": "Reasoning",
                "weight": 2,
                "pass_percent": 60,
                "in_plan": true
            }
        ],
        "candidates": [
            {
                "application_id": 1,
                "candidate": "Anna Aardvark",
                "status": "Assessment",
                "stage": "Assessment",
                "rank": 1,
                "tied": true,
                "composite": {
                    "percent": 93.33,
                    "complete": true,
                    "parts": [
                        {
                            "round_no": 1,
                            "name": "Aptitude",
                            "percent": 80,
                            "weight": 1
                        },
                        {
                            "round_no": 2,
                            "name": "Reasoning",
                            "percent": 100,
                            "weight": 2
                        }
                    ],
                    "missing": [],
                    "formula": "(Aptitude 80% x 1 + Reasoning 100% x 2) / 3 = 93.3%"
                },
                "rounds": [
                    {
                        "round_no": 1,
                        "name": "Aptitude",
                        "state": "graded",
                        "band": "strong",
                        "qualified": true,
                        "percent": 80,
                        "pass_percent": 60,
                        "weight": 1,
                        "attempt_no": 1
                    },
                    {
                        "round_no": 2,
                        "name": "Reasoning",
                        "state": "graded",
                        "band": "strong",
                        "qualified": true,
                        "percent": 100,
                        "pass_percent": 60,
                        "weight": 2,
                        "attempt_no": 1
                    }
                ],
                "verdict": {
                    "value": null,
                    "label": "No decision yet"
                },
                "competencies": [
                    {
                        "competency_id": 501,
                        "name": "General Ledger",
                        "required_level": 4,
                        "level": 4,
                        "gap": 0,
                        "mandatory": true
                    },
                    {
                        "competency_id": 502,
                        "name": "Financial Reporting",
                        "required_level": 3,
                        "level": 3,
                        "gap": 0,
                        "mandatory": false
                    }
                ],
                "interviews": {
                    "count": 2,
                    "scorecards_in": 3,
                    "recommendations": {
                        "strong_yes": 1,
                        "yes": 1,
                        "no": 1,
                        "strong_no": 0
                    }
                }
            },
            {
                "application_id": 2,
                "candidate": "Bella Bishop",
                "status": "Assessment",
                "stage": "Assessment",
                "rank": 1,
                "tied": true,
                "composite": {
                    "percent": 93.33,
                    "complete": true,
                    "parts": [
                        {
                            "round_no": 1,
                            "name": "Aptitude",
                            "percent": 100,
                            "weight": 1
                        },
                        {
                            "round_no": 2,
                            "name": "Reasoning",
                            "percent": 90,
                            "weight": 2
                        }
                    ],
                    "missing": [],
                    "formula": "(Aptitude 100% x 1 + Reasoning 90% x 2) / 3 = 93.3%"
                },
                "rounds": [
                    {
                        "round_no": 1,
                        "name": "Aptitude",
                        "state": "graded",
                        "band": "strong",
                        "qualified": true,
                        "percent": 100,
                        "pass_percent": 60,
                        "weight": 1,
                        "attempt_no": 1
                    },
                    {
                        "round_no": 2,
                        "name": "Reasoning",
                        "state": "graded",
                        "band": "strong",
                        "qualified": true,
                        "percent": 90,
                        "pass_percent": 60,
                        "weight": 2,
                        "attempt_no": 1
                    }
                ],
                "verdict": {
                    "value": "hold",
                    "label": "Hold"
                },
                "competencies": [
                    {
                        "competency_id": 501,
                        "name": "General Ledger",
                        "required_level": 4,
                        "level": 3,
                        "gap": 1,
                        "mandatory": true
                    },
                    {
                        "competency_id": 502,
                        "name": "Financial Reporting",
                        "required_level": 3,
                        "level": null,
                        "gap": null,
                        "mandatory": false
                    }
                ],
                "interviews": {
                    "count": 0,
                    "scorecards_in": 0,
                    "recommendations": {
                        "strong_yes": 0,
                        "yes": 0,
                        "no": 0,
                        "strong_no": 0
                    }
                }
            },
            {
                "application_id": 3,
                "candidate": "Dev Dutta",
                "status": "Assessment",
                "stage": "Assessment",
                "rank": null,
                "tied": false,
                "composite": {
                    "percent": 95,
                    "complete": false,
                    "parts": [
                        {
                            "round_no": 1,
                            "name": "Aptitude",
                            "percent": 95,
                            "weight": 1
                        }
                    ],
                    "missing": [
                        {
                            "round_no": 2,
                            "name": "Reasoning",
                            "reason": "in_progress"
                        }
                    ],
                    "formula": "(Aptitude 95% x 1) / 1 = 95%"
                },
                "rounds": [
                    {
                        "round_no": 1,
                        "name": "Aptitude",
                        "state": "graded",
                        "band": "strong",
                        "qualified": true,
                        "percent": 95,
                        "pass_percent": 60,
                        "weight": 1,
                        "attempt_no": 1
                    },
                    {
                        "round_no": 2,
                        "name": "Reasoning",
                        "state": "invited",
                        "band": "pending",
                        "qualified": null,
                        "percent": null,
                        "pass_percent": 60,
                        "weight": 2,
                        "attempt_no": 1
                    }
                ],
                "verdict": {
                    "value": null,
                    "label": "No decision yet"
                },
                "competencies": [
                    {
                        "competency_id": 501,
                        "name": "General Ledger",
                        "required_level": 4,
                        "level": null,
                        "gap": null,
                        "mandatory": true
                    },
                    {
                        "competency_id": 502,
                        "name": "Financial Reporting",
                        "required_level": 3,
                        "level": null,
                        "gap": null,
                        "mandatory": false
                    }
                ],
                "interviews": {
                    "count": 0,
                    "scorecards_in": 0,
                    "recommendations": {
                        "strong_yes": 0,
                        "yes": 0,
                        "no": 0,
                        "strong_no": 0
                    }
                }
            }
        ],
        "ranked": 2
    }
}
```

### GET /api/talent/assessment/ranking?job_id=3 (a posting nobody sat a test for: an empty list and the plan, not an error)

```json
{
    "status": 1,
    "data": {
        "job": {
            "id": 3,
            "title": "Quiet posting",
            "jobrole_id": 101
        },
        "tests": [
            {
                "round_no": 1,
                "name": "Aptitude",
                "weight": 1,
                "pass_percent": 60,
                "in_plan": true
            },
            {
                "round_no": 2,
                "name": "Reasoning",
                "weight": 2,
                "pass_percent": 60,
                "in_plan": true
            }
        ],
        "rows": [],
        "summary": {
            "candidates": 0,
            "ranked": 0,
            "not_ranked": 0
        },
        "total": 0,
        "limit": 500,
        "truncated": false
    }
}
```

### The two refusals worth seeing

```json
{
    "one id": [
        422,
        {
            "status": 0,
            "message": "Choose two to five candidates to compare.",
            "data": null
        }
    ],
    "missing id": [
        404,
        {
            "status": 0,
            "message": "Application not found.",
            "data": null
        }
    ]
}
```
