# Screens A summary (Dashboard, Catalog, Reports)

Source read only. 63 new findings in `screens-A.json` (P0 1, P1 7, P2 42, P3 13).

## Counts per screen

| Screen | Findings |
|---|---|
| Learning Dashboard (incl. one token-in-URL finding covering all three) | 32 |
| Learning Catalog (10 of these are Build with AI) | 22 |
| LMS Reports | 9 |

## Counts per category

| Category | Dash | Cat | Rep | Total |
|---|---|---|---|---|
| Functional Bug | 9 | 3 | 4 | 16 |
| Synchronization Issue | 7 | 2 | 2 | 11 |
| UI/UX Issue | 3 | 6 | 1 | 10 |
| Backend Gap | 4 | 3 | 0 | 7 |
| Frontend Gap | 2 | 3 | 0 | 5 |
| Workflow Gap | 2 | 2 | 0 | 4 |
| Feature Gap | 1 | 1 | 2 | 4 |
| Integration Gap | 2 | 1 | 0 | 3 |
| Dead Component | 1 | 1 | 0 | 2 |
| Navigation Issue | 1 | 0 | 0 | 1 |

## Reconfirmed register ids

LMS-001, 003 (correction: the Dashboard does expose a Mark as completed control), 004, 005, 022, 023, 024, 026, 027, 033, 034, 038, 039, 054. Related, not duplicated: 052 (CSV, other screens), 059 (token in URL, PDF only).

## Could not tell from source

- Whether the live `lms_course_enroll` has `updated_by` or `deleted_by` columns (the migration has none; audit finding is inferred).
- Whether any other screen (Governance, Course Builder, Approval Queue) can promote a pending `lms_course_enroll` row.
- Whether the Gamma `export_url` is a PDF or a deck, and whether it expires.
- Whether `question_title` holds HTML (it would print as raw tags in Question-wise).
- Whether `chapter_master` has `deleted_at` (chapter count in the details sheet).
- Whether the Manage table keeps selected ids across pages (bulk delete count).
- Whether `lms_achievements` rows use criteria types beyond the three handled.
- Whether `competencyGapFor` enforces the tenant on a caller-supplied `jobrole_id`.
- Whether `question_paper` holds non-course papers that Quiz Progress would list.
- The size of the largest tenant, which sets the real cost of the peer-comparison loop.
- Timezone effect on due dates (date-only strings parsed as UTC); noted, not reported.
- Which profiles hold the menu rights to each screen (no database read).
