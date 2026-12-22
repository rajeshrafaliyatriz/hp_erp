# Method notes: where this audit was wrong before it was right

Kept because the earlier LMS audit did the same and it is what makes a clean number believable. Date 2026-12-09.

| What I first believed | What corrected it | Effect |
|---|---|---|
| The front-end survey said the LMS has no "Mark as complete" button (LMS-021). | I read `learning-delivery-workspace.tsx` L1369: a lesson-level "Mark as complete" exists; only the COURSE-level control is missing. | LMS-021 rewritten and downgraded P1 to P2. |
| The route-vs-client diff first listed 12 back-end-only routes. | A grep of the whole front end found callers for 10 of them in other service files and URL builders (`services/competency/*`, certificate download, simulation asset fetch). | Only 2 routes are truly unused (LMS-013). The script scans `services/lms` only; the grep is the second step and is recorded in the register. |
| The diff first reported 8 front-end calls with no route. | All 8 were my extractor failing to resolve a constant that is built from another constant (`ALERTS = \`${BASE}/...\``) and a call that passes `BASE` bare. | Extractor fixed; result 0 front-end-only. Then I seeded 3 fake calls in a scratch file and the diff caught 3 of 3. |
| My first search for LMS routes behind `anyaccess` returned 0. | `route:list --json` prints the middleware class name (`App\Http\Middleware\RequireAnyAccess:...`), not the alias. | Search fixed; 19 LMS routes listed, which is how LMS-034 was found. |
| The first Course Builder probe returned HTTP 500 for both the employee and the administrator. | My fake `sub_std_map` table lacked columns. The 500 came after the gate, so it already showed the gate had let the employee through, but I did not accept a 500 as proof. | I completed the fake schema from `db-live-schema.sql`: employee 201 and 200, control 403. |
| The first enrolment probe showed DELETE returning 404, as if delete were safe. | `destroy()` takes the COURSE id in the URL and the learner in the body; I had sent the enrolment id. | Probe corrected: DELETE by course id returned 200. Without reading the controller I would have recorded a false negative. |
| Static scanner: 6 "no-handler" hits. | I read each: all six are `<a href><Button>` working links. | Reported as 0 true dead controls and a separate UI/UX nit (LMS-033), not as 6 dead buttons. Its `--self-test` had been run first so that "0" means something. |
| "Event reactors have not run" looked certain after one query. | Events of types no consumer handles have no delivery row by design, so absence proves nothing. I listed every event type since 25 Oct, including types with known consumers (`employee.hired`, `employee.role_assigned`, `department.changed`), all with zero deliveries; and counted totals (1,034 live, 391 dev, 0 delivered). | LMS-031 stated as a measured stall with the cause (no cron vs failing command) left `unverified`. |
| Course count with an assessment: I almost reported "93% of courses cannot certify" from a count of papers. | The gate needs a visible paper, live questions and a pass mark; I replicated all four conditions set-wise. | LMS-040 states 4 of 55 (live) valid, with the reason split (48 no paper, 2 no pass mark, 1 other organisation). |

## What the audit still cannot claim
- No browser run as an Employee, so what the learner SEES on Course Builder and Governance (LMS-006) is read in source, not observed.
- Probes ran on in-memory SQLite with hand-built tables; the guard code is the real code, the data is not. They prove the code path, not the live data.
- Usage ranking of screens is impossible with the log that exists (LMS-011).
- Udemy facts are search excerpts (its sites refused the fetch tool); every other provider claim is tagged.
- The blind second auditor sampled 3 of 10 screens by reading source only; it can confirm or contradict source-level findings, not the database findings.

## Recall of this audit, measured by the blind second auditor (2026-12-09)
Sample: 3 of 10 screens (Sessions & Calendar, Certifications & Records, Capability Gap Inbox), chosen by seeded random 20261209, audited from source by an agent that was told not to read any earlier audit.
- The blind auditor reported 33 findings. I had 6 screen-level findings on those screens before I saw its report (LMS-022 part, 026 part, 027, 030, 033, 039). It independently found 4 of my 6 (LMS-027, 030, 039, 022 part) and missed 2 (the silent failures in use-sessions, the button inside a link).
- Of the 35 distinct source-level issues on those screens I had 6: **my recall on per-screen source defects was about 17%; the blind auditor's was about 94%.** Four P1 claims of the blind auditor were checked by me against the source and all four hold (attendees endpoint without a role check; cancel without a tenant predicate; delete and cancel erase 'attended'; /enrolled_courses trusting user_id).
- Reading: my strengths were cross-cutting and data-level (database invariants, rights rows, probes, the stalled event pipeline); my weakness was depth per screen. The remaining screens were therefore given to three per-screen source auditors (`phase1/screens-A/B/C`), told to skip anything already in the register.
- The seeded-defect check covers only the mechanical instruments: 3 of 3 planted front-end calls with no route were caught by the route diff; the dead-control scanner's own `--self-test` fires all 6 rules.
