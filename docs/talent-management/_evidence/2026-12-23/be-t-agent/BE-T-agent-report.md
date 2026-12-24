# BE-T: the final report of the agent that built it (23 Dec 2026, about 19:20 IST)

**Status of this text: the AGENT's claims. The lead (the session that delegated the work) has NOT re-read the diff, has NOT run mutants of his own and has NOT run the real routes with manager tokens.** What the lead did verify is in `README.md` of this folder. The agent worked on laptop 1 only: no browser, no dev server, no dev or live database, no local clone, no MariaDB 10.1 (proved on in-memory sqlite plus statement-shape tests).

A reporting manager or department head now reaches only their own team in the Performance centre and in Mobility's people lists. HR, the administrator, executives and auditors still reach everybody of their organisation. An ordinary employee still reaches only themself. A manager with no reports who heads no department sees only themself, with no fallback (the owner's rule).

## 1. Endpoints that gave a line manager other people's data, and what was done

Performance, all under `/api/performance`:

1. Reviews opened one by one: `GET reviews/{id}`, `GET reviews/{id}/narrative` and `GET reviews/{id}/explain` gave any review of the organisation. Now the review's person must be in the team, or the review must name the caller as its manager. Otherwise 403 "You can only open the records of the people in your team." The 404 for another organisation still comes first.
2. `PUT reviews/{id}` (manager rating, comments, status): same rule.
3. `POST reviews/{id}/advance`: same rule.
4. `POST reviews/{id}/reminder`: same rule.
5. `GET` and `POST reviews/{id}/notes` and `reviews/{id}/attachments`: same rule.
6. `PUT` and `DELETE notes/{id}` and `DELETE attachments/{id}` (any people manager could change anybody's): a manager who is not the author now needs the review's person in the team, or to be the review's named manager.
7. `POST goals` took `user_id_target` with no organisation check at all. `PUT` and `DELETE goals/{id}` were tenant-wide. Now the person must be in the team, another organisation is 404, and a goal cannot be attached to a review the caller does not reach. This also closed a hole found on the way: the old code let HR of one organisation create a goal for a person of another (201).
8. `GET activity` and `GET activity/filters` (feed and audit trail) gave the whole organisation, including pay-revision and bonus lines with their values. Now a manager gets the lines they wrote, the lines about reviews of the team or reviews naming them, and the lines about goals, appraisals, pay revisions and bonuses of team members. Lines about nobody (cycle launched, bulk actions) are dropped.
9. `GET overview` (KPI cards), `GET timeline`, `GET cycles`, `GET cycles/{id}` and `GET team-comparison` gave organisation-wide figures. Now they count the team. Coverage is measured against the people the figures are about, so it never reads above 100%. Calibration-meeting counts and cycle definitions stay organisation-level.
10. `GET filters` gave the employee picker (500 people), the managers, and the departments and job roles of all reviews. Now these come from the team.
11. `GET reviews`, `GET reviews/board` and `GET goals` (and its summary): since 21 Dec a line manager got only their OWN rows from these three. They now get the team's rows, and for reviews also the reviews that name them as manager. This is a widening inside what they already reach by id. It is the agent's main judgement call, easy to revert per list.

Mobility:

12. `GET mobility/filters`: the employee picker is now the team.
13. `GET mobility/promotions/{id}/readiness` gave anybody's competency gaps. Now it is the team only, with the same sentence.
14. `GET mobility/jobs` and `jobs/{id}` gave who holds a job and how many applied. Now a line manager gets that only for jobs that name them as hiring manager.

Deliberately unchanged:

- The appraisal, pay-revision and bonus lists. A line manager gets their own rows only, and showing the team's pay would be new exposure. **The owner should decide.**
- Every HR-gated write: cycles, bulk, delete, appraisals, pay, bonus, calibration.
- `send-to-manager`, saved views, and the Mobility lists of applications, transfers and promotions (own rows).

## 2. What changed, per file

- `app/Support/Performance/PerformanceTeam.php` (new) answers "whom does this person reach". The answer is everybody for HR-level roles, the team (reporting line down to 12 levels, plus headed departments with sub-departments down to 12 levels) for the two line roles, themself for anybody else. Same organisation only, any status, loops and 0 or NULL links harmless. Breadth-first in PHP, one query per level, nothing remembered between calls, no recursive or window SQL. A host without the department-head column answers "no department" (via the repo's own MariaDB 10.1 safe column check).
- `ResolvesPerformanceContext` (trait): `performanceSubject()` now asks the team question after the 404, new team helpers, and the list scope for line managers. `performanceReach()` was dropped as unused.
- Performance controllers: Review, Activity, Overview, Cycle and Goal carry rows 1 to 11 above.
- Mobility: `ResolvesMobilityContext` (team helper and hiring-side rule), `MobilityOverviewController`, `MobilityJobController` and `MobilityPromotionController` carry rows 12 to 14.
- `SubjectAuthority.php`: comment only. The old promise "narrows with no call-site changes" is replaced by an update note naming what is still tenant-wide.
- `routes/api.php` is untouched. No gate had to change for this rule (see section 6 for one gate to look at).

## 3. Guard, test and mutant table

53 mutants, all killed, every file restored byte for byte (sha256 checked each time). Where a mutant removed code, it was replaced by a comment, never by an empty string. The mutant definitions are in `mutants/BE-T-mutants.py`, the runner in `mutants/BE-T-mutate.py` and the results in `mutants/BE-T-mutation-results.txt`.

| Guard | Test | Mutants | Result |
|---|---|---|---|
| Team is the team, not the organisation | PerformanceTeamTest; matrix; lists | C1 team widened to null; R1 review opened/rated by role again | killed |
| Reporting-line depth cap | PerformanceTeamTest line of 13 | C2 | killed |
| Department-tree depth cap | PerformanceTeamTest tree of 14 | C3 | killed |
| Headed departments and sub-departments | PerformanceTeamTest | C4 rule removed, C5 sub-departments not followed | killed |
| Visited sets | PerformanceTeamTest loop query count | C6, C7 | killed |
| HR narrowed by mistake | class, lists, feed, Mobility | C8, L17, L18, B4 | killed |
| Same organisation, deleted departments, caller's own organisation | PerformanceTeamTest | C9 to C12, C14 | killed |
| Chunking, role decides | PerformanceTeamTest | C13, C15 | killed |
| Named-manager rule | matrix (review, notes, goal link), lists (list, board, feed) | R2, R7, L5, L9 | killed |
| Advance, reminder, notes, attachments, goals inside the team | matrix, 9 callers against 9 to 12 people on every route | R3 to R6, R8 to R11 | killed |
| 404 of another organisation first | matrix | R12, R13 | killed |
| Lists, board, goals, goals summary | TeamScopeListsTest | L1 to L4 | killed |
| Pay, appraisal and bonus lists not widened | lists | L16a, L16b, L16c | killed |
| Feed and audit trail | lists | L6 to L9 | killed |
| Figures, filters, comparison, timeline, cycles | lists | L10 to L15, L19 | killed |
| Mobility picker, readiness, hiring side | TeamScopeMobilityTest | B1 to B3 | killed |

Red first, on the old controllers (HEAD): lists and Mobility tests 29 of 61 failed (the rest are cases where nothing changes); matrix 6 of 9 failed (352, 108 and 117 answers differ from the table); class tests 24 of 24 errors, because the class did not exist; two later tests were shown red the same way (the goal into someone else's review, and the overview coverage); the loop and role-decides tests are proven by their mutants. The visited-set mutants would have been equivalent, since the depth cap and de-duplication give the same people; a query-count assertion makes them detectable.

## 4. Test counts, before then after (the agent's own runs on laptop 1's main tree)

| Suite | Before | After |
|---|---|---|
| tests/Feature/Performance | 233 tests, 2133 assertions | 330 tests, 3211 assertions (97 new) |
| tests/Feature/Talent | 451 tests, 3328 assertions | 451 tests, 3328 assertions |
| tests/Unit/Audit | 107 tests, 2195 assertions | 107 tests, 2195 assertions |
| MobilityApplicationSelfServiceRouteTest and the four route-security files | 10 tests, 40 assertions | 10 tests, 40 assertions |
| Related suites that also read the changed code (Fields goal and appraisal, goal trigger, menu rights, rating-scale and grades, graph isolation) | 162 tests, 1282 assertions | 162 tests, 1282 assertions |
| Repo-wide scanners (parse, byte-order mark, schema change, MariaDB 10.1 safety, security regression) | not measured | 42 tests, 1009 assertions, green |

The Performance folder now takes about 3m48s instead of about 1m07s. The real-route matrix is the cost, with 1,080 real requests in its review loop.

## 5. Existing tests the agent had to amend (fixtures only)

Each of these pinned the old organisation-wide reach, so the person was put inside the manager's team. The meaning of each test is kept.

- `EmployeeNoDirectoryTest` (CRLF kept): the manager picker test is rewritten and renamed. HR gets everybody, the manager gets herself and her two reports.
- `ManagerCannotRateOwnReviewTest`, `OwnGoalManagerSideTest` (2 tests), `OwnReviewMaskEveryPathTest`, `OwnReviewNotesAndAttachmentsTest` (2 tests), `ReviewRowSelfReviewFieldsTest`, `SelfReviewWindowTest`, `SubjectManagerOwnReviewNotesTest` (3 data sets), `TeamComparisonSmallGroupTest`: one reporting-line update line each.
- `MobilityPromotionReadinessAccessTest`: two lines in setUp, and one test renamed to say "people they reach".
- `tests/Feature/Fields/FieldPerformanceGoalTest` (outside the Performance folder): one column and one line, because its manager created a goal for a stranger.

## 6. What the agent could not do, and what it saw and did not fix

Could not do: no browser, dev server, dev or live database, or local clone (by the rules); no MariaDB 10.1 run. **The real-route check with manager tokens is the lead's.**

Seen and not fixed:

- **`advance` gate:** its gate (`profile:admin,hr,manager`) does not admit department heads, though `reminder` and goals do. The comment above `reminder` says it "matches advance", which is not true. If department heads should move their department's reviews, that gate (`routes/api.php`, the `performance/reviews/{id}/advance` line) needs `subject:people_managers`. **A decision for the owner.**
- **Employees:** an ordinary employee still receives organisation-wide counts from overview, timeline and cycles. The Mobility overview gives every signed-in person organisation-wide counts, including succession counts. The skill-impact route of a transfer is open to the whole tenant (counts only).
- **HR-only stores:** the appraisal, pay and bonus stores (HR-gated) accept a `user_id_target` of another organisation.
- **Named-manager side effects:** a manager named on a review of an outsider sees that review's linked goals through narrative, and that outsider's name in the feed lines about the review. The filter's "managers" list can contain people outside the team when they are named on a team review.
- **Still tenant-wide for line managers (next slices):** Competency (employee-profile writes via `profile:admin,hr,manager`, development plans and assessments via `people_managers`, and certifications, command centre, approvals and assessment cycles via `record_readers`); Task Management (many controllers and the deadline-extension service); Documents' `DocumentAccess`; the Audit viewer; the Reports' task visibility.
- **Front-end:** line-manager lists now return more rows than before, and a new 403 sentence exists.
- **Route table:** the matrix has a route-table test, so a new `/api/performance` route fails it until someone adds a line saying what the route does about people.
- **Test environment:** sqlite silently treats a missing column in a where-in as no match. MariaDB would answer 500.

## 7. Files (repository-relative)

Added: `app/Support/Performance/PerformanceTeam.php`; `tests/Feature/Performance/TeamScopeWorldTestCase.php` (new base class, extends OwnReviewWorldTestCase, which is untouched), `PerformanceTeamTest.php`, `TeamScopeRouteMatrixTest.php`, `TeamScopeListsTest.php`, `TeamScopeMobilityTest.php`.

Changed, production: `app/Http/Controllers/Api/Performance/Concerns/ResolvesPerformanceContext.php`, `PerformanceReviewController.php`, `PerformanceActivityController.php`, `PerformanceOverviewController.php`, `PerformanceCycleController.php`, `PerformanceGoalController.php`; `app/Http/Controllers/Api/Mobility/Concerns/ResolvesMobilityContext.php`, `MobilityOverviewController.php`, `MobilityJobController.php`, `MobilityPromotionController.php`; `app/Support/SubjectAuthority.php` (comment only).

Changed, tests (fixtures only): the ten files of section 5 under `tests/Feature/Performance/` and `tests/Feature/Fields/FieldPerformanceGoalTest.php`.
