# Screens B - source audit summary (My Learning incl. course quiz; Assignments)

Method: source read only (front end g2gv0, back end hp_erp). No database, server, browser or test was run. 62 new findings are in `screens-B.json`, each with file and line evidence; 59 are "read in source", 3 "inferred".

## Counts

Per screen: **Assignments 30**; **My Learning 32** (player 19, course quiz page 13).
Priority: P0 3, P1 8, P2 44, P3 7.

Per category (Assignments / My Learning):

| Category | Assignments | My Learning |
|---|---|---|
| Functional Bug | 12 | 16 |
| Synchronization Issue | 5 | 1 |
| Backend Gap | 4 | 4 |
| Workflow Gap | 2 | 3 |
| UI/UX Issue | 1 | 6 |
| Feature Gap | 2 | 1 |
| Frontend Gap | 2 | 1 |
| Dead Component | 1 | 0 |
| Integration Gap | 1 | 0 |

P0: the CSV import and the status-write routes accept any signed-in user; the course discussions have no organisation check.

## Reconfirmed (not re-filed)

LMS-003, LMS-020, LMS-021, LMS-022, LMS-023, LMS-024, LMS-026, LMS-027, LMS-033, LMS-035, LMS-036, LMS-037, LMS-040, LMS-054, LMS-059. Where a new finding extends one of these (LMS-021, -035, -036, -037, -059) its text says so.

## Could not tell from source

- Whether `role_key` is filled on each host, which decides who passes `guardLmsProfile(['admin','hr'])` (review, certificate scope=all, discussion moderation).
- How many courses have `sequential_unlock` on, and how many contain hidden (`show_hide = 0`) lessons; this sets the reach of the lock and hidden-lesson findings.
- Whether any live question paper has written or unflagged questions (reach of the stuck "awaiting review" attempts) and the default of `result_show_ans`.
- Whether `lms_quiz_response` has a unique key (effect of a double submit).
- Every UI finding (chips, locks, redirects, dialogs) is from code, not from a browser run.
- Whether lesson files on the storage bucket are public, which decides what the missing enrolment check really exposes.
- Whether the daily sweep and the event reactors actually run on each host (LMS-031).

Not read: `course-authoring.tsx` (dead, LMS-020), the sales-training and client-presentation lesson players, `LmsCourseEnrollController`, `LmsReportController`.
