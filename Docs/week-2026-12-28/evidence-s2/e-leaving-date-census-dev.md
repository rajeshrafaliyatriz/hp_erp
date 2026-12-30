# E: who would the new gate act on? (dev, 2026-12-30 06:33 UTC)

A leaver = status 1, not deleted, and a leaving date (`terminated_date`) that is a real date earlier than today (2026-12-30).
A zero date (`0000-00-00`) or an empty value is NO leaving date. "With an exit case" = the person has a live exit case in `talent_offboarding_cases`, not withdrawn.

| organisation | active people | no date | zero date | date in the future | **date in the past (the gate acts)** |
|---|---|---|---|---|---|
| 1 | 5 | 5 | 0 | 0 | 0 |
| 2 | 44 | 44 | 0 | 0 | 0 |
| 3 | 108 | 8 | 100 | 0 | 0 |
| 4 | 2 | 2 | 0 | 0 | 0 |
| 5 | 2 | 2 | 0 | 0 | 0 |
| 6 | 11 | 11 | 0 | 0 | 0 |
| 7 | 94 | 94 | 0 | 0 | 0 |
| 8 | 2 | 2 | 0 | 0 | 0 |
| 9 | 1 | 1 | 0 | 0 | 0 |
| 10 | 1 | 1 | 0 | 0 | 0 |
| 13 | 7 | 7 | 0 | 0 | 0 |
| 14 | 1 | 1 | 0 | 0 | 0 |
| 15 | 19 | 19 | 0 | 0 | 0 |
| 16 | 1 | 1 | 0 | 0 | 0 |
| 17 | 1 | 1 | 0 | 0 | 0 |
| 18 | 1 | 1 | 0 | 0 | 0 |
| 19 | 7 | 7 | 0 | 0 | 0 |
| 20 | 7 | 7 | 0 | 0 | 0 |
| 21 | 7 | 7 | 0 | 0 | 0 |
| 22 | 24 | 24 | 0 | 0 | 0 |
| 99201 | 7 | 7 | 0 | 0 | 0 |
| 99202 | 2 | 2 | 0 | 0 | 0 |
| 99501 | 6 | 6 | 0 | 0 | 0 |
| 99502 | 2 | 2 | 0 | 0 | 0 |
| 99503 | 2 | 2 | 0 | 0 | 0 |
| 99504 | 2 | 2 | 0 | 0 | 0 |
| 99601 | 7 | 7 | 0 | 0 | 0 |
| 99602 | 4 | 4 | 0 | 0 | 0 |
| 99603 | 3 | 3 | 0 | 0 | 0 |
| 99604 | 3 | 3 | 0 | 0 | 0 |
| 99605 | 6 | 6 | 0 | 0 | 0 |
| 99606 | 5 | 5 | 0 | 0 | 0 |
| 99610 | 40 | 40 | 0 | 0 | 0 |
| **all** | 434 | 334 | 100 | 0 | 0 |

Switched off by hand (status 0, not deleted, not a group delegate): the gate already refused these on most routes; it now refuses them on every route.

| organisation | people |
|---|---|
| 1 | 1 |
| 6 | 10 |
| 19 | 5 |
| 20 | 7 |
| 99201 | 1 |

Read-only: yes (session is READ ONLY)
