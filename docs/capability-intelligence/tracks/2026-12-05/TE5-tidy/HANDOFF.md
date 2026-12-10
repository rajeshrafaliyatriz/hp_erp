# Track TE5 - data-tidy PROPOSALS (read-only) - HANDOFF

STATUS: DONE (Mon 7 Dec 2026, evening). One deliverable: `TE5-PROPOSALS.md` (144 lines, ASCII, LF). Nothing else created or edited in the repositories.

## What was done
- Read CONTRACT section 1 and the TE5 brief, DB-RULES, DEC10 / DEC19, GAP1 / GAP3 / GAP16, point 21, 01-TENANT-6, and the hand-backs of Tracks E, O, Q, S, W.
- Measured every item with SELECT / SHOW only, through `php Docs/capability-intelligence/_evidence/2026-12-04/q.php mysql|live php://stdin` (dev and live, each labelled). The SQL files were scratch (session scratchpad, not in the repo); the exact SELECTs are quoted in the document.
- Read the real mechanisms in source: rating readers (22 files), `RatingWriter`, `EngineRules`, `ScanCertificationExpiry::correctStatus`, `PlanApproval`, `CompetencyNames`, `EmployeeNumbering` (signature only), `CapabilityTaxonomySeedCommand` (as the model for dry run / apply / rollback).
- No row written, no server, no token, no HTTP call, no test run, no agent started, no git write. No writing script created; the proposed commands exist only as text in the document.

## Corrections to the brief (all in the document, plain words first)
1. Credentials: 167 are lapsed = 62 already `expired` + 104 still `valid` + 1 revoked (dev = live). The brief's "62 still marked valid" was the already-expired count.
2. "93 and 26": requirement rows on soft-deleted competencies of ANOTHER organisation, DEV only (t7 93 rows / 81 roles, t15 26 rows / 12 roles); live 0.
3. The 14 Oct fixture (24 ratings by user 325) exists on live only; dev t6 has none (98 ratings vs live 126).
4. No honest source exists for the 11 people's employee number, joining date or experience.
5. Item 6 trap: a re-link of organisation 1's 158 mappable plans would still be NAMED from the wrong skill (`CompetencyNames` rule 3 decides by age; all 158 new numbers are also skill numbers). Recommendation: leave.
6. Item 1 has no flag column today; it needs a draft migration, one shared reader scope over about ten readers, and a `RatingWriter` change (clear the flag on a real re-rating).

## Honest limits
- Numbers copied from hand-backs (not re-measured): the engine effect of item 1 (gap rows 9 -> 2, 01-TENANT-6, 4 Dec), W-fo11's "organisation X N of N" requirement counts, E-pl1's seeder reference.
- Not seen in a browser: the plan Approve / Reject route (read in source and service only).
- Inferred, labelled so: the 25 plans being seed data (identical 11:42:17 time of day), the scheduler not running, leave routing to another organisation's login.

## REQUESTS (files I do not own): none.
## OPEN QUESTIONS (the owner's): listed at the end of `TE5-PROPOSALS.md`.
