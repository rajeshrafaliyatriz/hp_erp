# WIP: "a manager sees only their own team" (track BE-T), saved as a patch on 23 Dec 2026 (evening): built and tested, NOT reviewed by the lead, NOT part of any code in this pull request

**What this is.** The work of ONE agent on laptop 1 (track BE-T of `../SEND-TO-MANAGER-AND-TEAM-SCOPE-CONTRACT.md`), kept as a patch FILE so that nothing is lost when laptop 1 is closed. It sits in `docs/` on purpose: nothing in `app/` or `tests/` changes, so merging the pull request that carries this folder deploys nothing and changes no behaviour. **Delete this folder in the same commit that lands the real code.**

**The owner's rule (23 Dec evening: "team nu").** A reporting manager or a department head reaches only the people of their own team (themself, everybody below them in the reporting line, the members of the departments they head and their sub-departments, and the reviews that name them as the manager). HR, the administrator, executives and auditors still reach everybody of their organisation. On live 8 of 36 line managers (6 of 14 in organisation 7, 2 of 3 in organisation 18) have NO team under this definition and will see an empty list until HR records their reporting line or the department they head: do not invent a fallback.

## What is in this folder

| File | What it is |
|---|---|
| `BE-T-team-scope-WIP-2026-12-23.patch` | the work: 28 files (6 new, 11 production, 11 test files), 170 KB, made with `git diff --cached --binary` against a private index |
| `BE-T-team-scope-WIP-files.txt` | the 28 paths |
| `BE-T-agent-report.md` | the agent's final report: the 14 endpoint groups that gave a line manager other people's data and what was done to each, what was deliberately left alone, what it saw and did not fix, its test numbers. **Its claims, not the lead's.** |
| `mutants/` | the 53 mutants the agent wrote and ran (`BE-T-mutants.py`), the runner (`BE-T-mutate.py`: it holds laptop 1's absolute paths in `REPO` and `SCRATCH`, change them) and the results (`BE-T-mutation-results.txt`: all KILLED, each file restored byte for byte) |
| `.gitattributes` | `*.patch -text`: the patch holds both LF and CRLF lines and must not be converted on checkout |

## What was verified (and by whom)

**By the lead, 23 Dec about 19:20 IST (verified, run by him):** the patch applied to a CLEAN checkout of `origin/Milan-2` at `671ee4994` (the push of 23 Dec 19:05 IST), in a scratch worktree with nothing else changed, and there `tests/Feature/Performance` gave **330 tests, 3,211 assertions, OK** (1m18s) and `tests/Feature/Fields/FieldPerformanceGoalTest.php` gave 5 tests, 54 assertions, OK. Two things this clean-tree check found, both dealt with:
1. The first snapshot of the work had been taken while the agent was running its mutants: mutant B3 ("the hiring side of a job") was active, and the clean-tree run failed on exactly that test (`TeamScopeMobilityTest`). The second snapshot, taken after the agent had stopped, is the one in this folder. Lesson kept: a snapshot of work in progress is proven unmutated only by a green run on a clean tree.
2. `TeamScopeRouteMatrixTest` depended on the `.env` of the machine: the route `reviews/{id}/explain` builds the graph retriever, `Neo4jService` throws when `NEO4J_URI` is empty (`Neo4jTargetGuard`), and a clean checkout has no such value, so every `explain` answer was 500. **The lead added two lines to `TeamScopeWorldTestCase::setUp()`** (`config(['neo4j.uri' => 'bolt://127.0.0.1:7687', 'neo4j.expected_port' => 7687])`; nothing listens there) and the folder is green without any NEO4J variable. These two lines are the only change in the patch that is not the agent's.

**By the agent, 23 Dec 19:00 to 19:15 IST, on laptop 1's main tree (its own runs; NOT re-run by the lead):** `tests/Feature/Talent` 451 tests / 3,328 assertions OK; `tests/Unit/Audit` 107 / 2,195 OK; the Mobility self-service test and the four route-security files 10 / 40 OK; the related suites that read the changed code (Fields goal and appraisal, goal trigger, menu rights, rating scale and grades, graph isolation) 162 / 1,282 OK; the repo-wide scanners (parse, byte-order mark, schema change, MariaDB 10.1 safety, security regression) 42 / 1,009 OK; 53 mutants, all killed. Before the patch: Performance 233 tests / 2,133 assertions.

**NOT done by anybody (the work that remains before this can land):**
- the lead has not read the diff file by file against the contract ("where it applies" list) or looked for endpoints the agent missed;
- no mutants written by the lead himself (the agent's 53 are the agent's: they test what the agent thought of);
- no run of the routes on the REAL HTTP stack with REAL manager tokens (the local clone's organisation 7 has 14 line managers; the agent proved everything on in-memory sqlite only, and sqlite silently treats a missing column in a where-in as "no match" where MariaDB answers 500);
- no MariaDB 10.1 run (the code is written without CTEs, JSON or window functions, and `PerformanceTeam` checks the department-head column with the repo's own safe check, but nobody ran it there);
- no cold reviewer;
- the documents (progress file section, guide) for this slice;
- the front end: line-manager lists now return more rows than before (the team's, not only their own) and there is a new 403 sentence, "You can only open the records of the people in your team."

## Decisions the owner still has to make (simple Gujarati, ONE at a time, with an example and a recommendation)

1. **Pay for a team.** A line manager still gets only their OWN appraisal, pay-revision and bonus rows; the team's pay was left alone on purpose because showing it would be new exposure. Should a manager see the team's appraisals, and the pay and bonus of the team? (Recommendation: appraisals yes, pay and bonus no, they stay with HR.) **Check this first, because it contradicts the choice made for the lists:** the activity feed (`PerformanceActivityController`, the block under the comment that starts "AU-016") now gives a line manager the entries about the pay revisions and bonuses of team members; whether those entries carry the AMOUNTS is not verified (read in source only): if they do, the feed shows the team's pay while the lists do not, and the feed must drop those entries (or the owner decides otherwise).
2. **Department heads and "advance".** The route that moves a review to its next stage admits `admin, hr, manager` but not department heads, while reminders and goals do. Should a department head move their department's reviews? (Needs `subject:people_managers` on that route.)
3. **The three lists that grew.** Since 21 Dec a line manager got only their OWN rows from reviews, the review board and goals; the agent made them show the team's rows (and the reviews naming them as manager). That is what "team nu" means, but it is a widening: confirm.

## How to continue (laptop 2, or laptop 1 once the owner says so)

1. `git fetch`, `git checkout Milan-2`, `git pull --ff-only`. Do NOT create a branch.
2. `git apply --check docs/talent-management/_wip/BE-T-team-scope-WIP-2026-12-23.patch` on a clean tree, then `git apply` (it lands as uncommitted changes in the working tree; it applies to the tree this folder was committed on, because the patch touches only `app/` and `tests/`). If git complains about whitespace, `git apply --ignore-whitespace` and then check that `git diff --stat` shows the 28 files of `BE-T-team-scope-WIP-files.txt`.
3. Prove it before you believe it: `php vendor/phpunit/phpunit/phpunit -c phpunit.xml tests/Feature/Performance` (330 tests, about 1 to 4 minutes), then `tests/Feature/Talent`, `tests/Unit/Audit`, `tests/Feature/Fields/FieldPerformanceGoalTest.php`, the Mobility files and the route-security files, and compare with the numbers above.
4. Read every changed file against the contract's list "where it applies", looking for the endpoints the agent may have missed; the agent's list of what it left alone on purpose and what it saw and did not fix is in `BE-T-agent-report.md`, section 6.
5. Write your own valid mutants (the team widened to the organisation, the depth cap removed, the department rule removed, the named-manager rule removed, HR narrowed by mistake, the 404-before-403 order), then run the matrix on the real HTTP stack of a local clone with real manager tokens, then ONE cold reviewer agent told to falsify (matrix: HR, executive, auditor, line manager with a team, line manager with NO team, ordinary employee, other organisation).
6. Ask the owner the three decisions above (one at a time), then commit explicit paths, push to `Milan-2`, open the pull request, and **delete this `_wip` folder in that commit**. The next slices after Performance and Mobility are the other modules that use `SubjectAuthority::PEOPLE_MANAGERS` by role: Competency, Documents, the Audit viewer and Task Management.
